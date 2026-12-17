<?php
/**
 * Local Offline Verification Runner for Coalition Google UCP.
 *
 * Runs self-tests for Discovery, Auth/JWK, Session State Machine,
 * Payment Soft Decline, and Webhook Payloads without requiring live
 * external Google or Stripe APIs or live database connection.
 *
 * Usage:
 *   /opt/homebrew/opt/php@8.2/bin/php wp-content/plugins/coalition-google-ucp/tests/test-local-ucp.php
 *
 * @package Coalition\GoogleUCP
 */

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

// In-memory options storage for testing without live DB.
$GLOBALS['mock_options'] = [
	'cucp_settings' => [
		'environment'         => 'sandbox',
		'ucp_version'         => '2026-04-08',
		'partner_id'          => 'test_partner_123',
		'api_key'             => 'test_secret_bearer_key_456',
		'gpay_merchant_id'    => 'test_gpay_merchant_789',
		'product_id_mapping'  => 'id',
		'enable_cart'         => 'no',
		'enable_identity'     => 'no',
		'privacy_policy_url'  => 'https://example.local/privacy',
		'terms_of_service_url'=> 'https://example.local/terms',
		'debug_logging'       => 'yes',
	],
];

// Minimal WordPress & WooCommerce test polyfills.
function get_option( $k, $default = [] ) {
	return $GLOBALS['mock_options'][ $k ] ?? $default;
}
function update_option( $k, $v ) {
	$GLOBALS['mock_options'][ $k ] = $v;
	return true;
}
function current_time( $type ) {
	return gmdate( 'Y-m-d H:i:s' );
}
function add_action( $tag, $callback, $p = 10, $a = 1 ) {}
function add_filter( $tag, $callback, $p = 10, $a = 1 ) {}
function apply_filters( $tag, $val ) {
	return $val;
}
function add_rewrite_rule() {}
function add_rewrite_tag() {}
function rest_url( $path ) {
	return 'https://example.local/wp-json/' . $path;
}
function esc_url_raw( $url ) {
	return $url;
}
function esc_html( $str ) {
	return htmlspecialchars( (string) $str, ENT_QUOTES );
}
function sanitize_text_field( $str ) {
	return trim( strip_tags( (string) $str ) );
}
function get_privacy_policy_url() {
	return 'https://example.local/privacy';
}
function wc_get_page_permalink( $page ) {
	return 'https://example.local/terms';
}
function get_woocommerce_currency() {
	return 'USD';
}
function wc_tax_enabled() {
	return true;
}
function wc_prices_include_tax() {
	return false;
}
function wp_json_encode( $data, $flags = 0 ) {
	return json_encode( $data, $flags );
}
function get_transient( $k ) {
	return false;
}
function set_transient( $k, $v, $exp = 0 ) {
	return true;
}
function __ ( $text, $domain = 'default' ) {
	return $text;
}

if ( ! class_exists( 'WC_Order' ) ) {
	class WC_Order {
		public function get_order_number() {
			return '1001';
		}
		public function get_billing_email() {
			return 'buyer@example.com';
		}
	}
}

if ( ! class_exists( 'WC_Tax' ) ) {
	class WC_Tax {
		public static function find_rates( $args ) {
			return [ [ 'rate' => 8.25 ] ];
		}
	}
}

if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
	class WC_Shipping_Zones {
		public static function get_zones() {
			return [];
		}
		public static function get_zone_matching_package( $pkg ) {
			return new class {
				public function get_shipping_methods( $only_enabled = true ) {
					return [];
				}
			};
		}
	}
}

function do_action( $tag, ...$args ) {}
function is_wp_error( $thing ) {
	return false;
}
function sanitize_email( $str ) {
	return trim( (string) $str );
}

// Test double for a WooCommerce order: records what the plugin does to it.
$GLOBALS['orders_created'] = 0;
$GLOBALS['last_order']     = null;
class FakeWcOrder extends WC_Order {
	public array $meta  = [];
	public array $notes = [];
	public string $status = 'pending';
	public string $payment_title = '';
	public string $transaction_id = '';
	public function get_id() { return 777; }
	public function set_address( $a, $type = 'billing' ) {}
	public function set_currency( $c ) {}
	public function calculate_totals() {}
	public function set_payment_method( $m ) {}
	public function set_payment_method_title( $t ) { $this->payment_title = $t; }
	public function update_meta_data( $k, $v ) { $this->meta[ $k ] = $v; }
	public function save() {}
	public function update_status( $s, $note = '' ) { $this->status = $s; }
	public function payment_complete( $tx = '' ) { $this->status = 'processing'; $this->transaction_id = $tx; }
	public function add_order_note( $n ) { $this->notes[] = $n; }
	public function get_checkout_order_received_url() { return 'https://example.local/order-received/777/'; }
}
function wc_create_order() {
	$GLOBALS['orders_created']++;
	$GLOBALS['last_order'] = new FakeWcOrder();
	return $GLOBALS['last_order'];
}

// Logger that records instead of writing to the PHP error log.
// (Defined after the real Logger is loaded below.)

// Load plugin components.
require_once dirname( __DIR__ ) . '/includes/class-logger.php';
require_once dirname( __DIR__ ) . '/includes/class-auth.php';
require_once dirname( __DIR__ ) . '/includes/class-discovery.php';
require_once dirname( __DIR__ ) . '/includes/class-session-manager.php';
require_once dirname( __DIR__ ) . '/includes/class-payment-handler.php';

use Coalition\GoogleUCP\Auth;
use Coalition\GoogleUCP\Discovery;
use Coalition\GoogleUCP\SessionManager;
use Coalition\GoogleUCP\StripePaymentAdapter;
use Coalition\GoogleUCP\SimulatedPaymentAdapter;
use Coalition\GoogleUCP\PaymentHandler;
use Coalition\GoogleUCP\PaymentAdapterInterface;

class QuietLogger extends Coalition\GoogleUCP\Logger {
	public array $entries = [];
	public function log( string $level, string $message, array $context = [] ): void {
		$this->entries[] = [ $level, $message, $context ];
	}
}

/** Real-gateway stand-in: available and always succeeds. */
class FakeRealAdapter implements PaymentAdapterInterface {
	public int $charges = 0;
	public function get_id(): string { return 'stripe'; }
	public function is_available(): bool { return true; }
	public function charge( string $token, float $amount, string $currency, \WC_Order $order, array $extra_params = [] ): array {
		$this->charges++;
		return [ 'success' => true, 'transaction_id' => 'ch_real_1', 'error_code' => '', 'error_message' => '', 'is_decline' => false ];
	}
}

/** Gateway that is available but fails technically (no bank decision). */
class FakeBrokenAdapter extends FakeRealAdapter {
	public function charge( string $token, float $amount, string $currency, \WC_Order $order, array $extra_params = [] ): array {
		return [ 'success' => false, 'transaction_id' => '', 'error_code' => 'timeout', 'error_message' => 'gateway timeout', 'is_decline' => false ];
	}
}

function set_ucp_settings( array $overrides ): void {
	$base = $GLOBALS['mock_options']['cucp_settings'];
	unset( $base['sandbox_mode'] );
	$GLOBALS['mock_options']['cucp_settings'] = array_merge( $base, $overrides );
}

function sample_session( string $handler = 'stripe', string $token = 'tok_ok' ): array {
	return [
		'id'         => 'sess-1',
		'line_items' => [],
		'currency'   => 'USD',
		'totals'     => [ 'grand_total' => 50.00 ],
		'payment'    => [ 'instruments' => [ [ 'handler_id' => $handler, 'credential' => [ 'token' => $token ] ] ] ],
	];
}

/** Run /complete logic against a fresh handler; returns [ result, order-count ]. */
function complete_with( ?PaymentAdapterInterface $adapter, array $session, ?QuietLogger &$logger = null ): array {
	$GLOBALS['orders_created'] = 0;
	$GLOBALS['last_order']     = null;
	$logger  = new QuietLogger();
	$handler = new PaymentHandler( $logger );
	if ( $adapter ) {
		$handler->register_adapter( $adapter );
	}
	$result = $handler->process_payment_and_create_order( $session, [] );
	return [ $result, $GLOBALS['orders_created'] ];
}

function is_payment_failed_payload( array $r ): bool {
	return ! empty( $r['is_payment_error'] )
		&& 'error' === ( $r['payload']['ucp']['status'] ?? '' )
		&& 'payment_failed' === ( $r['payload']['messages'][0]['code'] ?? '' )
		&& 'unrecoverable' === ( $r['payload']['messages'][0]['severity'] ?? '' )
		&& 'error' === ( $r['payload']['messages'][0]['type'] ?? '' );
}

echo "\n" . str_repeat( '=', 65 ) . "\n";
echo "   COALITION GOOGLE UCP — LOCAL OFFLINE VERIFICATION RUNNER\n";
echo str_repeat( '=', 65 ) . "\n\n";

$tests_passed = 0;
$total_tests  = 0;

function run_test( string $label, callable $fn ) {
	global $tests_passed, $total_tests;
	$total_tests++;
	echo sprintf( '[TEST %02d] %-45s ... ', $total_tests, $label );
	try {
		$res = $fn();
		if ( true === $res || ( is_array( $res ) && ! empty( $res ) ) ) {
			echo "\033[32mPASS\033[0m\n";
			$tests_passed++;
		} else {
			echo "\033[31mFAIL\033[0m\n";
		}
	} catch ( \Throwable $e ) {
		echo "\033[31mERROR: " . $e->getMessage() . "\033[0m\n";
	}
}

// ---------------------------------------------------------
// TEST 1: RSA-2048 Keypair & Public JWK Generation
// ---------------------------------------------------------
run_test( 'RSA-2048 Keypair & JWK Generation', function() {
	$auth = new Auth();
	$generated = Auth::generate_and_save_keypair();
	$jwks = $auth->get_public_jwks();

	if ( ! $generated || empty( $jwks['keys'][0]['kid'] ) ) {
		return false;
	}
	$key = $jwks['keys'][0];
	return 'RSA' === $key['kty'] && 'RS256' === $key['alg'] && ! empty( $key['n'] ) && ! empty( $key['e'] );
} );

// ---------------------------------------------------------
// TEST 2: RS256 Payload Cryptographic Signing
// ---------------------------------------------------------
run_test( 'RS256 Payload Signature (X-UCP-Signature)', function() {
	$auth = new Auth();
	$payload = wp_json_encode( [ 'event' => 'ORDER_CREATED', 'timestamp' => time() ] );
	$signature = $auth->sign_payload( $payload );
	return ! empty( $signature ) && strlen( $signature ) > 200;
} );

// ---------------------------------------------------------
// TEST 3: Discovery Profile Schema Compliance
// ---------------------------------------------------------
run_test( 'Discovery Profile Schema (/.well-known/ucp)', function() {
	$auth = new Auth();
	$discovery = new Discovery( $auth );
	$profile = $discovery->get_profile_data();

	$has_version = ( '2026-04-08' === $profile['version'] );
	$has_caps    = in_array( 'checkout', $profile['capabilities'], true ) && in_array( 'order', $profile['capabilities'], true );
	$has_service = ( 'https://example.local/wp-json/ucp/v1' === $profile['service']['base_url'] );
	$has_gpay    = ( 'google_pay' === $profile['payment_handlers'][0]['id'] );
	$has_keys    = ! empty( $profile['keys']['keys'] );

	return $has_version && $has_caps && $has_service && $has_gpay && $has_keys;
} );

// ---------------------------------------------------------
// TEST 4: Session State Machine & Recalculation
// ---------------------------------------------------------
run_test( 'Session State Machine & Totals Logic', function() {
	$logger = new Coalition\GoogleUCP\Logger();
	$manager = new SessionManager( $logger );

	// 1. Initial items without shipping address -> status: incomplete
	$session_data = [
		'line_items' => [
			[ 'item_id' => '101', 'product_id' => 101, 'title' => 'T-Shirt', 'quantity' => 2, 'total_price' => 50.00, 'is_virtual' => false ],
		],
		'shipping_address' => null,
	];

	$recalc_1 = $manager->recalculate_session( $session_data );
	if ( SessionManager::STATUS_INCOMPLETE !== $recalc_1['status'] ) {
		return false;
	}

	// 2. Add shipping address & selected shipping -> status: ready_for_payment
	$recalc_1['shipping_address'] = [
		'postal_code' => '90210',
		'country'     => 'US',
		'state'       => 'CA',
	];
	$recalc_2 = $manager->recalculate_session( $recalc_1 );
	if ( SessionManager::STATUS_READY_FOR_PAYMENT !== $recalc_2['status'] ) {
		return false;
	}

	// 3. Attach payment credential token -> status: ready_for_complete
	$recalc_2['payment'] = [
		'instruments' => [
			[ 'credential' => [ 'token' => 'tok_test_sample_token' ] ],
		],
	];
	$recalc_3 = $manager->recalculate_session( $recalc_2 );
	return ( SessionManager::STATUS_READY_FOR_COMPLETE === $recalc_3['status'] );
} );

// ---------------------------------------------------------
// TEST 5: Stripe adapter never simulates a charge
// ---------------------------------------------------------
run_test( 'Stripe adapter: no gateway => unavailable, no mock', function() {
	$adapter = new StripePaymentAdapter();
	$result  = $adapter->charge( 'tok_ok', 50.00, 'USD', new \WC_Order() );
	$declined_token = $adapter->charge( 'tok_chargeDeclined', 50.00, 'USD', new \WC_Order() );

	return false === $adapter->is_available()
		&& false === $result['success'] && false === $result['is_decline'] && 'gateway_unavailable' === $result['error_code']
		&& '' === $result['transaction_id']
		&& 'gateway_unavailable' === $declined_token['error_code'];
} );

// ---------------------------------------------------------
// TEST 6: No gateway + sandbox mode OFF => payment_failed, no order
// ---------------------------------------------------------
run_test( 'No gateway, sandbox off => 200 payment_failed, no order', function() {
	set_ucp_settings( [ 'environment' => 'sandbox', 'sandbox_mode' => 'no' ] );
	[ $r, $orders ] = complete_with( null, sample_session(), $logger );
	$logged_error = ! empty( array_filter( $logger->entries, fn( $e ) => 'error' === $e[0] ) );
	$no_token_leak = ! str_contains( wp_json_encode( $logger->entries ), 'tok_ok' );
	return is_payment_failed_payload( $r ) && 0 === $orders && $logged_error && $no_token_leak
		&& ! isset( $r['order_id'] );
} );

// ---------------------------------------------------------
// TEST 7: Setting missing entirely (old installs) behaves as OFF
// ---------------------------------------------------------
run_test( 'sandbox_mode key absent => treated as off', function() {
	set_ucp_settings( [ 'environment' => 'sandbox' ] );
	[ $r, $orders ] = complete_with( null, sample_session() );
	return is_payment_failed_payload( $r ) && 0 === $orders && false === PaymentHandler::is_sandbox_mode_active();
} );

// ---------------------------------------------------------
// TEST 8: Agent cannot pick the simulated adapter via handler_id
// ---------------------------------------------------------
run_test( 'handler_id "simulated" is not selectable', function() {
	set_ucp_settings( [ 'environment' => 'sandbox', 'sandbox_mode' => 'no' ] );
	[ $r, $orders ] = complete_with( null, sample_session( 'simulated' ) );
	return is_payment_failed_payload( $r ) && 0 === $orders;
} );

// ---------------------------------------------------------
// TEST 9: Sandbox mode ON (sandbox env), no gateway => simulated success, flagged
// ---------------------------------------------------------
run_test( 'Sandbox on + no gateway => simulated, order flagged', function() {
	set_ucp_settings( [ 'environment' => 'sandbox', 'sandbox_mode' => 'yes' ] );
	[ $r, $orders ] = complete_with( null, sample_session(), $logger );
	$o = $GLOBALS['last_order'];
	return empty( $r['is_payment_error'] ) && 1 === $orders && 777 === $r['order_id']
		&& 'yes' === ( $o->meta['_cucp_simulated_payment'] ?? '' )
		&& 'simulated' === ( $o->meta['_cucp_payment_handler'] ?? '' )
		&& str_starts_with( $o->transaction_id, 'cucp_sim_' )
		&& str_contains( $o->payment_title, 'SIMULATED' )
		&& ! empty( array_filter( $o->notes, fn( $n ) => str_contains( $n, 'SIMULATED PAYMENT' ) ) )
		&& ! empty( array_filter( $logger->entries, fn( $e ) => 'warning' === $e[0] ) );
} );

// ---------------------------------------------------------
// TEST 10: Sandbox mode ON but Production => blocked
// ---------------------------------------------------------
run_test( 'Sandbox on + Production => blocked, payment_failed', function() {
	set_ucp_settings( [ 'environment' => 'production', 'sandbox_mode' => 'yes' ] );
	[ $r, $orders ] = complete_with( null, sample_session() );
	return false === PaymentHandler::is_sandbox_mode_active() && is_payment_failed_payload( $r ) && 0 === $orders;
} );

// ---------------------------------------------------------
// TEST 11: Simulated decline token => payment_declined (recoverable), HTTP-200 shape
// ---------------------------------------------------------
run_test( 'Sandbox decline token => payment_declined messages[]', function() {
	set_ucp_settings( [ 'environment' => 'sandbox', 'sandbox_mode' => 'yes' ] );
	[ $r, $orders ] = complete_with( null, sample_session( 'stripe', 'tok_chargeDeclined' ) );
	$m = $r['payload']['messages'][0] ?? [];
	return ! empty( $r['is_payment_error'] )
		&& 'error' === ( $r['payload']['ucp']['status'] ?? '' )
		&& 'payment_declined' === ( $m['code'] ?? '' ) && 'recoverable' === ( $m['severity'] ?? '' )
		&& '$.payment.instruments[0]' === ( $m['path'] ?? '' )
		&& ! isset( $r['payload']['error'] )
		&& 'failed' === $GLOBALS['last_order']->status;
} );

// ---------------------------------------------------------
// TEST 12: A real, available gateway is always used (even with sandbox mode on)
// ---------------------------------------------------------
run_test( 'Real gateway available => used, not simulated', function() {
	set_ucp_settings( [ 'environment' => 'sandbox', 'sandbox_mode' => 'yes' ] );
	$real = new FakeRealAdapter();
	[ $r, $orders ] = complete_with( $real, sample_session() );
	$o = $GLOBALS['last_order'];
	return empty( $r['is_payment_error'] ) && 1 === $real->charges && 1 === $orders
		&& 'ch_real_1' === $o->transaction_id
		&& ! isset( $o->meta['_cucp_simulated_payment'] )
		&& 'stripe' === ( $o->meta['_cucp_payment_handler'] ?? '' );
} );

// ---------------------------------------------------------
// TEST 13: Gateway technical failure (no bank decision) => payment_failed
// ---------------------------------------------------------
run_test( 'Gateway technical failure => payment_failed (not decline)', function() {
	set_ucp_settings( [ 'environment' => 'sandbox', 'sandbox_mode' => 'no' ] );
	[ $r, ] = complete_with( new FakeBrokenAdapter(), sample_session() );
	return is_payment_failed_payload( $r ) && ! str_contains( wp_json_encode( $r ), 'gateway timeout' );
} );

// ---------------------------------------------------------
// Summary Output
// ---------------------------------------------------------
echo "\n" . str_repeat( '-', 65 ) . "\n";
echo sprintf( "Results: %d of %d tests passed successfully (%d%%)\n", $tests_passed, $total_tests, ( $tests_passed / $total_tests ) * 100 );
echo str_repeat( '=', 65 ) . "\n\n";

if ( $tests_passed === $total_tests ) {
	echo "\033[32m✔ ALL LOCAL OFFLINE VERIFICATIONS COMPLETED SUCCESSFULLY!\033[0m\n\n";
	exit( 0 );
} else {
	echo "\033[31m✖ SOME TESTS FAILED.\033[0m\n\n";
	exit( 1 );
}
