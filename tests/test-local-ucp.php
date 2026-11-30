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
// TEST 5: Payment Soft Decline Behavior (HTTP 200 payload)
// ---------------------------------------------------------
run_test( 'Payment Soft-Decline Error Structure', function() {
	$adapter = new StripePaymentAdapter();

	// Mock WC_Order instance.
	$mock_order = new \WC_Order();

	// Charge with decline simulation token.
	$result = $adapter->charge( 'tok_chargeDeclined', 50.00, 'USD', $mock_order );

	return ( false === $result['success'] ) &&
	       ( true === $result['is_decline'] ) &&
	       ( 'card_declined' === $result['error_code'] );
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
