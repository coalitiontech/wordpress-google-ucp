<?php
/**
 * The checkout keeps working with other plugins' WooCommerce hooks (tracking, caching and
 * checkout plugins call standard cart, customer and session methods during our requests), and an
 * error thrown by one of them never becomes HTTP 500 or an unknown payment: the request answers a
 * UCP error, /complete reconciles the payment at once, and the error is listed on the Overview
 * with the plugin's name. A store with PixelYourSite crashed every checkout create with "Call to
 * undefined method MemorySession::save_data()".
 *
 * Runs against the offline Stripe stubs (tests/phpunit/stubs).
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Admin\Diagnostics;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\SessionManager;
use Coalition\GoogleUCP\ThirdPartyErrors;

class Test_Third_Party_Compat extends Cucp_Test_Case {

	/**
	 * Hook name => times run.
	 *
	 * @var array<string, int>
	 */
	private array $ran = [];

	/**
	 * Cookies WooCommerce tried to set.
	 *
	 * @var string[]
	 */
	private array $cookies = [];

	/**
	 * Queries on WooCommerce's sessions table.
	 *
	 * @var string[]
	 */
	private array $session_queries = [];

	/**
	 * Temporary plugins folder holding the fake third-party plugin.
	 *
	 * @var string
	 */
	private string $fake_root = '';

	/**
	 * WC()->session before the test (null on REST requests).
	 *
	 * @var mixed
	 */
	private $previous_session;

	public function set_up(): void {
		parent::set_up();
		if ( ! property_exists( 'WC_Stripe_API', 'calls' ) ) {
			$this->markTestSkipped( 'Needs the Stripe stubs.' );
		}
		WC_Stripe_API::reset();
		WC_Stripe_Helper::$connected = true;
		delete_option( ThirdPartyErrors::OPTION );
		$this->ran             = [];
		$this->cookies         = [];
		$this->session_queries = [];
		add_filter( 'woocommerce_set_cookie_enabled', [ $this, 'record_cookie' ], 10, 2 );
		add_filter( 'query', [ $this, 'record_query' ] );

		// A REST request has no WooCommerce session.
		$this->previous_session = WC()->session;
		WC()->session           = null;

		// A fake "Fake Tracker" plugin in its own plugins folder, whose code throws like the real
		// PixelYourSite did (a method the session object does not have). One folder per run: the
		// function is loaded once per process.
		$root = get_temp_dir() . 'cucp-fake-plugins';
		wp_mkdir_p( $root . '/fake-tracker' );
		if ( ! function_exists( 'cucp_fake_tracker_track' ) ) {
			file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				$root . '/fake-tracker/fake-tracker.php',
				"<?php\n/**\n * Plugin Name: Fake Tracker\n */\nfunction cucp_fake_tracker_track() {\n\t( new stdClass() )->save_data();\n}\n"
			);
			require $root . '/fake-tracker/fake-tracker.php';
		}
		$this->fake_root = $root; // As configured; files are reported by their real path.
		add_filter( 'cucp_third_party_roots', [ $this, 'fake_roots' ] );
	}

	public function tear_down(): void {
		remove_filter( 'woocommerce_set_cookie_enabled', [ $this, 'record_cookie' ], 10 );
		remove_filter( 'query', [ $this, 'record_query' ] );
		remove_filter( 'cucp_third_party_roots', [ $this, 'fake_roots' ] );
		WC()->session = $this->previous_session;
		if ( property_exists( 'WC_Stripe_API', 'calls' ) ) {
			WC_Stripe_API::reset();
		}
		parent::tear_down();
	}

	public static function tear_down_after_class(): void {
		$root = get_temp_dir() . 'cucp-fake-plugins';
		if ( is_file( $root . '/fake-tracker/fake-tracker.php' ) ) {
			wp_delete_file( $root . '/fake-tracker/fake-tracker.php' );
			rmdir( $root . '/fake-tracker' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			rmdir( $root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		parent::tear_down_after_class();
	}

	public function record_cookie( $enabled, $name ) {
		$this->cookies[] = (string) $name;
		return $enabled;
	}

	public function record_query( $query ) {
		if ( str_contains( (string) $query, 'woocommerce_sessions' ) ) {
			$this->session_queries[] = (string) $query;
		}
		return $query;
	}

	public function fake_roots( array $roots ): array {
		$roots['plugin'] = $this->fake_root;
		return $roots;
	}

	/** A hook callback that counts its runs. */
	private function on( string $hook, callable $callback, int $args = 1, int $priority = 10 ): void {
		add_action(
			$hook,
			function ( ...$params ) use ( $hook, $callback ) {
				$this->ran[ $hook ] = ( $this->ran[ $hook ] ?? 0 ) + 1;
				$callback( ...$params );
			},
			$priority,
			$args
		);
	}

	private function checkout_body( WC_Product $product ): array {
		return [
			'line_items' => [
				[
					'item'     => [ 'id' => (string) $product->get_id() ],
					'quantity' => 1,
				],
			],
			'buyer'      => [ 'email' => 'buyer@example.com' ],
		];
	}

	private function complete( string $session_id, string $tok = 'tok_visa' ): WP_REST_Response {
		$token = (string) wp_json_encode( [ 'id' => $tok, 'object' => 'token' ] );
		return $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $session_id . '/complete', $this->complete_body( 'gpay', $token ) );
	}

	private function status( string $session_id ): string {
		return (string) Plugin::instance()->session_manager->get_session( $session_id )['status'];
	}

	private function queued( int $order_id, string $type ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cucp_webhook_logs WHERE wc_order_id = %d AND event_type = %s", $order_id, $type ) );
	}

	public function test_the_checkout_works_with_hooks_that_tracking_caching_and_checkout_plugins_use(): void {
		// What tracking, caching and checkout plugins do in these hooks: standard WooCommerce calls.
		$this->on(
			'woocommerce_add_to_cart',
			static function () {
				WC()->session->set( 'tracker_added', 1 );
				WC()->session->save_data();
				WC()->session->set_customer_session_cookie( true );
				WC()->session->get_customer_id();
				WC()->session->has_session();
				WC()->session->get_session_cookie();
				WC()->cart->get_cart_contents_count();
				WC()->cart->get_cart_hash();
				WC()->customer->get_billing_email();
				WC()->customer->save();
			}
		);
		$this->on(
			'woocommerce_before_calculate_totals',
			static function ( $cart ) {
				$cart->get_cart();
				WC()->session->get( 'chosen_shipping_methods' );
			}
		);
		$this->on(
			'woocommerce_after_calculate_totals',
			static function ( $cart ) {
				WC()->session->set( 'tracker_total', $cart->get_total( 'edit' ) );
				WC()->session->save_data();
				WC()->cart->get_cart_contents_total();
			}
		);
		$this->on( 'woocommerce_cart_updated', static fn() => WC()->session->save_data() );
		$this->on( 'woocommerce_set_cart_cookies', static fn() => WC()->session->save_data() );
		$this->on(
			'woocommerce_new_order',
			static function ( $order_id ) {
				WC()->session->get_customer_id();
				WC()->session->set( 'tracker_order', $order_id );
				WC()->session->save_data();
			}
		);
		$this->on(
			'woocommerce_payment_complete',
			static function ( $order_id ) {
				WC()->session->set( 'tracker_purchase', $order_id );
				WC()->session->save_data();
				WC()->session->get_customer_unique_id();
			},
			1,
			5
		);
		$this->on( 'woocommerce_order_status_processing', static fn() => WC()->session->get( 'tracker_purchase' ) );

		$product = $this->create_virtual_product();
		$created = $this->rest( 'POST', '/ucp/v1/checkout-sessions', $this->checkout_body( $product ) );
		$this->assertSame( 201, $created->get_status() );
		$id = (string) $created->get_data()['id'];
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, $created->get_data()['status'] );

		$this->assertSame( 200, $this->rest( 'GET', '/ucp/v1/checkout-sessions/' . $id )->get_status() );
		$this->assertSame( 200, $this->rest( 'PUT', '/ucp/v1/checkout-sessions/' . $id, $this->checkout_body( $product ) )->get_status() );
		$completed = $this->complete( $id );

		$this->assertSame( 200, $completed->get_status() );
		$this->assertSame( 'completed', $completed->get_data()['status'] );
		$order = wc_get_order( (int) $completed->get_data()['order']['id'] );
		$this->assertTrue( $order->is_paid() );
		$this->assertCount( 1, WC_Stripe_API::confirms() );
		foreach ( [ 'woocommerce_add_to_cart', 'woocommerce_before_calculate_totals', 'woocommerce_after_calculate_totals', 'woocommerce_new_order', 'woocommerce_payment_complete', 'woocommerce_order_status_processing' ] as $hook ) {
			$this->assertGreaterThan( 0, $this->ran[ $hook ] ?? 0, $hook . ' ran.' );
		}
		$this->assertSame( [], ThirdPartyErrors::recent(), 'No errors.' );
		$this->assertSame( [], $this->cookies, 'No cookie was set.' );
		$this->assertSame( [], $this->session_queries, 'WooCommerce sessions are never read or written.' );
		$this->assertNull( WC()->session, 'The request session is removed afterwards.' );
	}

	public function test_an_error_from_another_plugin_answers_a_ucp_error_and_is_listed_on_the_overview(): void {
		$this->on( 'woocommerce_add_to_cart', static fn() => cucp_fake_tracker_track() );
		$product = $this->create_virtual_product();

		$response = $this->rest( 'POST', '/ucp/v1/checkout-sessions', $this->checkout_body( $product ) );

		$this->assertSame( 503, $response->get_status(), 'Temporary unavailability (UCP protocol error), not 500.' );
		$this->assertSame( 'service_unavailable', $response->as_error()->get_error_code() );
		$recent = ThirdPartyErrors::recent();
		$this->assertCount( 1, $recent );
		$this->assertSame( 'plugin', $recent[0]['kind'] );
		$this->assertSame( 'Fake Tracker', $recent[0]['name'] );
		$this->assertSame( 'fake-tracker/fake-tracker.php', $recent[0]['file'] );
		$this->assertSame( 6, $recent[0]['line'] );
		$this->assertSame( 'create', $recent[0]['context'] );
		$this->assertStringContainsString( 'save_data', $recent[0]['message'] );

		$check = Diagnostics::third_party_errors_check();
		$this->assertSame( 'warning', $check['status'] );
		$this->assertStringContainsString( 'Fake Tracker', $check['message'] );
		$this->assertStringContainsString( 'fake-tracker/fake-tracker.php:6', $check['message'] );
		$this->assertNull( WC()->session );

		// The plugin is fixed: the same request works.
		remove_all_actions( 'woocommerce_add_to_cart', 10 );
		$this->assertSame( 201, $this->rest( 'POST', '/ucp/v1/checkout-sessions', $this->checkout_body( $product ) )->get_status() );
	}

	public function test_an_error_after_the_charge_completes_the_checkout_without_a_second_charge(): void {
		// Another plugin breaks inside woocommerce_payment_complete, before our order-created event.
		$this->on( 'woocommerce_payment_complete', static fn() => cucp_fake_tracker_track(), 1, 5 );
		$session = $this->create_ready_session();
		$id      = $session['id'];

		$response = $this->complete( $id );

		$this->assertSame( 200, $response->get_status(), 'Payment outcomes are HTTP 200.' );
		$this->assertSame( 'completed', $response->get_data()['status'], 'Reconciled at once: paid.' );
		$this->assertSame( SessionManager::STATUS_COMPLETED, $this->status( $id ) );
		$this->assertCount( 1, WC_Stripe_API::confirms(), 'Charged once.' );
		$order = wc_get_order( (int) $response->get_data()['order']['id'] );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( 1, $this->queued( $order->get_id(), 'order_created' ), 'Google still gets the order, once.' );
		$this->assertSame( 'complete', ThirdPartyErrors::recent()[0]['context'] );
		$this->assertSame( 'Fake Tracker', ThirdPartyErrors::recent()[0]['name'] );

		// A retry is answered from the completed checkout: no second charge.
		$this->assertSame( 'completed', $this->complete( $id )->get_data()['status'] );
		$this->assertCount( 1, WC_Stripe_API::confirms() );
	}

	public function test_an_error_before_the_charge_releases_the_checkout_for_a_safe_retry(): void {
		// Another plugin breaks while our order is created, before any charge.
		$this->on( 'woocommerce_new_order', static fn() => cucp_fake_tracker_track() );
		$session = $this->create_ready_session();
		$id      = $session['id'];

		$response = $this->complete( $id );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'success', $data['ucp']['status'] ?? '' );
		$this->assertSame( $id, $data['id'] ?? '', 'The checkout comes back with the message.' );
		$this->assertSame( 'payment_failed', $data['messages'][0]['code'] );
		$this->assertSame( 'recoverable', $data['messages'][0]['severity'], 'Nothing was charged: the buyer can try again.' );
		$this->assertSame( [], WC_Stripe_API::confirms(), 'Nothing charged.' );
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, $this->status( $id ), 'Not locked.' );

		remove_all_actions( 'woocommerce_new_order', 10 );
		$this->assertSame( 'completed', $this->complete( $id )->get_data()['status'] );
		$this->assertCount( 1, WC_Stripe_API::confirms() );
	}

	public function test_the_sweep_survives_an_error_and_completes_the_checkout_later(): void {
		$session = $this->create_ready_session();
		$id      = $session['id'];
		// The charge goes through but its answer is lost: the session stays claimed.
		WC_Stripe_API::$throw_after_charge = true;
		$this->complete( $id );
		WC_Stripe_API::$throw_after_charge = false;
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'status' => SessionManager::STATUS_COMPLETE_IN_PROGRESS, 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() - 5 ) ], [ 'session_id' => $id ] );
		delete_option( ThirdPartyErrors::OPTION );
		$this->on( 'woocommerce_payment_complete', static fn() => cucp_fake_tracker_track(), 1, 5 );

		$counts = Plugin::instance()->session_manager->sweep();

		$this->assertSame( 1, $counts['error'] ?? 0, 'Logged and counted; the sweep goes on.' );
		$this->assertSame( 'sweep', ThirdPartyErrors::recent()[0]['context'] );

		remove_all_actions( 'woocommerce_payment_complete', 5 );
		$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() - 5 ) ], [ 'session_id' => $id ] );
		$this->assertSame( 1, Plugin::instance()->session_manager->sweep()['completed'] ?? 0 );
		$this->assertSame( SessionManager::STATUS_COMPLETED, $this->status( $id ) );
		$this->assertCount( 1, WC_Stripe_API::confirms(), 'Never charged again.' );
	}

	public function test_the_throwaway_cart_never_sets_cookies_or_writes_the_persistent_cart(): void {
		// A logged-in user (an admin testing in the browser) must not get our cart saved to them.
		$user = self::factory()->user->create();
		wp_set_current_user( $user );
		$this->on( 'woocommerce_add_to_cart', static fn() => WC()->cart->get_cart_hash() );
		$product = $this->create_virtual_product();

		$this->assertSame( 201, $this->rest( 'POST', '/ucp/v1/checkout-sessions', $this->checkout_body( $product ) )->get_status() );

		$this->assertSame( [], $this->cookies, 'No cart cookies.' );
		$this->assertSame( '', get_user_meta( $user, '_woocommerce_persistent_cart_' . get_current_blog_id(), true ), 'No persistent cart written.' );
		$this->assertSame( [], $this->session_queries );
	}
}
