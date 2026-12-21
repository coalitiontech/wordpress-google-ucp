<?php
/**
 * The production build: the plugin without staging/ (staging/production split, step 3).
 *
 * These tests run only with CUCP_TEST_NO_STAGING=1 (composer test:production); in the normal
 * run they skip. Checkout, complete with Stripe, order webhooks, settings save and the Overview
 * work as before; simulated payments are impossible whatever the stored sandbox_mode says.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Admin\Diagnostics;
use Coalition\GoogleUCP\Admin\Settings;
use Coalition\GoogleUCP\Options;
use Coalition\GoogleUCP\PaymentHandler;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\Secrets;
use Coalition\GoogleUCP\SessionManager;

class Test_Production_Build extends Cucp_Test_Case {

	public function set_up(): void {
		parent::set_up();
		$this->require_no_staging();
		if ( ! property_exists( 'WC_Stripe_API', 'calls' ) ) {
			$this->markTestSkipped( 'Needs the Stripe stubs.' );
		}
		WC_Stripe_API::reset();
		WC_Stripe_Mode::$test        = true;
		WC_Stripe_Helper::$connected = true;
	}

	public function tear_down(): void {
		if ( property_exists( 'WC_Stripe_API', 'calls' ) ) {
			WC_Stripe_API::reset();
		}
		$_POST = [];
		unset( $_GET['tab'] );
		parent::tear_down();
	}

	/**
	 * A Google Pay credential carrying a Stripe test token.
	 *
	 * @param string $tok Stripe test token.
	 * @return string
	 */
	private function gpay_token( string $tok = 'tok_visa' ): string {
		return (string) wp_json_encode( [ 'id' => $tok, 'object' => 'token', 'card' => [ 'last4' => '4242' ] ] );
	}

	/**
	 * Log in a shop manager and register the settings tabs.
	 */
	private function admin(): Settings {
		$user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $user )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $user );
		$settings = new Settings();
		$settings->register_settings();
		global $wp_settings_errors;
		$wp_settings_errors = [];
		return $settings;
	}

	public function test_staging_is_not_loaded(): void {
		$this->assertFalse( defined( 'CUCP_STAGING_LOADED' ) );
		$this->assertFalse( class_exists( 'Coalition\GoogleUCP\SimulatedPaymentAdapter' ) );
		$this->assertFalse( class_exists( 'Coalition\GoogleUCP\Staging\SandboxPayments' ) );
		$this->assertFalse( has_filter( 'cucp_sandbox_mode_active' ) );
		$this->assertFalse( has_filter( 'cucp_fallback_payment_adapter' ) );
		$this->assertFalse( has_action( 'cucp_before_payment_complete' ) );
	}

	public function test_checkout_complete_with_stripe_and_the_order_webhook_is_queued(): void {
		global $wpdb;
		$this->set_settings( [ 'partner_id' => '12345' ] );
		Secrets::update( [ 'webhook_api_key' => Secrets::encrypt( 'test-google-webhook-key' ) ] );
		$product = $this->create_virtual_product();

		// Create, then update with the buyer: ready for complete.
		$created = $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $product->get_id() ], 'quantity' => 1 ] ] ] );
		$this->assertContains( $created->get_status(), [ 200, 201 ] );
		$id      = (string) $created->get_data()['id'];
		$updated = $this->rest(
			'PUT',
			'/ucp/v1/checkout-sessions/' . $id,
			[
				'line_items' => [ [ 'item' => [ 'id' => (string) $product->get_id() ], 'quantity' => 1 ] ],
				'buyer'      => [ 'email' => 'buyer@example.com' ],
			]
		);
		$this->assertSame( 200, $updated->get_status() );
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, $updated->get_data()['status'] );

		// Complete: charged through Stripe (offline stubs), a real paid order.
		$data = $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $id . '/complete', $this->complete_body( 'gpay', $this->gpay_token() ) )->get_data();
		$this->assertSame( SessionManager::STATUS_COMPLETED, $data['status'] );
		$order = wc_get_order( (int) $data['order']['id'] );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( 'stripe', $order->get_payment_method() );
		$this->assertSame( '', (string) $order->get_meta( '_cucp_simulated_payment' ) );
		$this->assertStringNotContainsString( 'SIMULATED', $order->get_payment_method_title() );

		// The order-created webhook is queued for Google.
		$events = $wpdb->get_col( $wpdb->prepare( "SELECT event_id FROM {$wpdb->prefix}cucp_webhook_logs WHERE wc_order_id = %d", $order->get_id() ) );
		$this->assertContains( 'order_created_' . $order->get_id(), $events );
	}

	public function test_simulated_payment_is_impossible_even_with_sandbox_mode_stored_on(): void {
		// Every condition the staging build needs for a simulation: Sandbox, Stripe test mode,
		// sandbox_mode on, and no gateway to charge.
		$this->set_settings( [ 'environment' => 'sandbox', 'sandbox_mode' => 'yes' ] );
		WC_Stripe_Mode::$test        = true;
		WC_Stripe_Helper::$connected = false;
		$this->assertSame( 'yes', Options::get( 'sandbox_mode' ) );
		$this->assertFalse( PaymentHandler::is_sandbox_mode_active() );

		$before = $this->count_orders();
		foreach ( [ 'gpay', 'simulated' ] as $handler ) {
			$session = $this->create_ready_session();
			$data    = $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $session['id'] . '/complete', $this->complete_body( $handler, $this->gpay_token() ) )->get_data();
			$this->assertNotSame( SessionManager::STATUS_COMPLETED, $data['status'] ?? '', $handler );
			$this->assertNotEmpty( $data['messages'] ?? $data['code'] ?? null, $handler );
		}
		$this->assertSame( $before, $this->count_orders(), 'No order without a real charge.' );
		$this->assertCount( 0, WC_Stripe_API::$calls );
	}

	public function test_settings_have_no_sandbox_field_and_saving_keeps_the_stored_value(): void {
		$this->assertArrayNotHasKey( 'sandbox_mode', Settings::fields()['cucp_payments'] );
		$this->assertArrayHasKey( 'gpay_merchant_id', Settings::fields()['cucp_payments'] );

		$this->set_settings( [ 'sandbox_mode' => 'yes' ] ); // Stored before the tabs register.
		$this->admin();
		$this->assertSame( 'yes', get_option( 'cucp_payments' )['sandbox_mode'] );
		$_POST = [ 'option_page' => 'cucp_payments' ];
		update_option(
			'cucp_payments',
			[
				'gpay_merchant_id'    => 'BCR2-NEW',
				'sandbox_mode'        => 'no',
				Settings::PRESENT_KEY => [ 'gpay_merchant_id' ],
			]
		);
		$_POST = [];

		$this->assertSame( 'BCR2-NEW', Options::get( 'gpay_merchant_id' ) );
		$this->assertSame( 'yes', get_option( 'cucp_payments' )['sandbox_mode'], 'Kept as stored: no field, never changed.' );
		$this->assertArrayNotHasKey( Settings::PRESENT_KEY, get_option( 'cucp_payments' ) );
		$this->assertFalse( PaymentHandler::is_sandbox_mode_active(), 'And ignored.' );
		$this->assertNotContains( 'cucp_sandbox_blocked', wp_list_pluck( get_settings_errors( 'cucp_messages' ), 'code' ) );

		// Choosing Production does not touch it either (nothing reads it).
		WC_Stripe_Mode::$test = false;
		$_POST                = [ 'option_page' => 'cucp_general' ];
		update_option( 'cucp_general', [ 'environment' => 'production', 'partner_id' => 'P1' ] );
		$_POST = [];
		$this->assertSame( 'production', Options::get( 'environment' ) );
		$this->assertSame( 'yes', get_option( 'cucp_payments' )['sandbox_mode'] );
	}

	public function test_overview_and_payments_tab_render_without_staging_content(): void {
		$this->set_settings( [ 'sandbox_mode' => 'yes' ] );
		$settings                       = $this->admin();
		Plugin::instance()->diagnostics = new Diagnostics( Plugin::instance()->discovery, Plugin::instance()->auth );

		foreach ( [ 'overview', 'payments' ] as $tab ) {
			$_GET['tab'] = $tab;
			ob_start();
			$settings->render_page();
			$html = (string) ob_get_clean();

			$this->assertStringContainsString( 'nav-tab-active', $html, $tab );
			$this->assertStringNotContainsString( 'Fix before switching', $html, $tab );
			$this->assertStringNotContainsString( 'Simulated payments', $html, $tab );
			$this->assertStringNotContainsString( 'cucp_payments[sandbox_mode]', $html, $tab );
		}
		$_GET['tab'] = 'overview';
		ob_start();
		$settings->render_page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Production pre-flight', $html );
		$this->assertStringContainsString( 'Health checks', $html );

		$run    = new ReflectionMethod( Diagnostics::class, 'run_health_checks' );
		$labels = wp_list_pluck( $run->invoke( Plugin::instance()->diagnostics ), 'label' );
		$this->assertNotContains( 'Sandbox mode', $labels );

		// No sandbox admin notice either: nothing from staging/ is hooked.
		$this->assertFalse( has_action( 'admin_notices', [ 'Coalition\\GoogleUCP\\Staging\\SandboxAdmin', 'render_notice' ] ) );
		$this->assertFalse( has_action( 'cucp_payments_status_rows' ) );
		$this->assertFalse( has_filter( 'cucp_health_checks' ) );
		$this->assertFalse( has_filter( 'cucp_preflight_problem' ) );
	}
}
