<?php
/**
 * Review finding 8: no default environment, HTTPS outside localhost, simulated payments only in
 * sandbox with Stripe in test mode, and the Google Pay / Stripe mode mismatch is refused.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Admin\Settings;
use Coalition\GoogleUCP\Discovery;
use Coalition\GoogleUCP\Environment;
use Coalition\GoogleUCP\Options;
use Coalition\GoogleUCP\PaymentHandler;

class Test_Environment extends Cucp_Test_Case {

	/**
	 * Create a checkout session (the simplest authenticated UCP request).
	 *
	 * @return WP_REST_Response
	 */
	private function create(): WP_REST_Response {
		$product = $this->create_virtual_product();
		return $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $product->get_id() ], 'quantity' => 1 ] ] ] );
	}

	/**
	 * Codes of the admin notices raised.
	 *
	 * @return string[]
	 */
	private function notice_codes(): array {
		return wp_list_pluck( get_settings_errors( 'cucp_messages' ), 'code' );
	}

	/**
	 * Save a settings tab as options.php does.
	 *
	 * @param string $group Option group.
	 * @param array  $input Posted fields.
	 */
	private function save_tab( string $group, array $input ): void {
		$user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $user );
		( new Settings() )->register_settings();
		global $wp_settings_errors;
		$wp_settings_errors = [];
		$_POST              = [ 'option_page' => $group ];
		update_option( $group, array_merge( (array) get_option( $group, [] ), $input ) );
		$_POST = [];
	}

	public function test_there_is_no_default_environment_and_the_endpoints_wait_for_a_choice(): void {
		$this->assertSame( '', Options::defaults()['environment'] );
		$this->set_settings( [ 'environment' => '' ] );
		$this->assertSame( '', Environment::current() );

		$response = $this->create();
		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'cucp_environment_not_set', $response->get_data()['code'] );
		$this->assertFalse( PaymentHandler::is_sandbox_mode_active() );

		$this->set_settings( [ 'environment' => 'sandbox' ] );
		$this->assertSame( 201, $this->create()->get_status() );
	}

	public function test_a_mismatch_between_environment_and_stripe_mode_is_refused_at_runtime(): void {
		// Sandbox (Google Pay TEST) while Stripe is live.
		WC_Stripe_Mode::$test = false;
		Options::update( [ 'environment' => 'sandbox' ] );
		$this->assertTrue( Environment::mismatch() );
		$this->assertSame( 'cucp_environment_mismatch', $this->create()->get_data()['code'] );

		// Production (Google Pay PRODUCTION) while Stripe is in test mode.
		Options::update( [ 'environment' => 'production' ] );
		WC_Stripe_Mode::$test = true;
		$this->assertTrue( Environment::mismatch() );
		$response = $this->create();
		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'cucp_environment_mismatch', $response->get_data()['code'] );

		WC_Stripe_Mode::$test = false;
		$this->assertFalse( Environment::mismatch() );
		$this->assertSame( 201, $this->create()->get_status() );
	}

	public function test_saving_a_mismatched_or_empty_environment_is_refused(): void {
		WC_Stripe_Mode::$test = true;
		$this->set_settings( [ 'environment' => 'sandbox' ] );

		$this->save_tab( 'cucp_general', [ 'environment' => 'production' ] );
		$this->assertSame( 'sandbox', Options::get( 'environment' ), 'Stripe is in test mode: Production refused.' );
		$this->assertContains( 'cucp_environment_mismatch', $this->notice_codes() );

		$this->save_tab( 'cucp_general', [ 'environment' => '' ] );
		$this->assertContains( 'cucp_environment_required', $this->notice_codes() );

		WC_Stripe_Mode::$test = false;
		$this->set_settings( [ 'environment' => 'production' ] );
		$this->save_tab( 'cucp_general', [ 'environment' => 'sandbox' ] );
		$this->assertSame( 'production', Options::get( 'environment' ), 'Stripe is live: Sandbox refused.' );
		$this->assertContains( 'cucp_environment_mismatch', $this->notice_codes() );
	}

	public function test_simulated_payments_need_sandbox_and_stripe_test_mode(): void {
		$this->require_staging();
		WC_Stripe_Mode::$test = true;
		$this->set_settings( [ 'environment' => 'sandbox', 'sandbox_mode' => 'yes' ] );
		$this->assertTrue( PaymentHandler::is_sandbox_mode_active() );

		WC_Stripe_Mode::$test = false; // Stripe switched to live in its own settings.
		$this->assertFalse( PaymentHandler::is_sandbox_mode_active() );

		WC_Stripe_Mode::$test = true;
		$this->set_settings( [ 'environment' => '', 'sandbox_mode' => 'yes' ] );
		$this->assertFalse( PaymentHandler::is_sandbox_mode_active(), 'No environment chosen.' );

		// The switch cannot be saved on while Stripe is live.
		$this->set_settings( [ 'environment' => 'sandbox', 'sandbox_mode' => 'no' ] );
		WC_Stripe_Mode::$test = false;
		$this->save_tab( 'cucp_payments', [ 'sandbox_mode' => 'yes' ] );
		$this->assertSame( 'no', Options::get( 'sandbox_mode' ) );
		$this->assertContains( 'cucp_sandbox_blocked', $this->notice_codes() );
	}

	public function test_https_is_required_in_every_environment_except_localhost(): void {
		unset( $_SERVER['HTTPS'] );
		foreach ( [ 'sandbox' => true, 'production' => false ] as $environment => $stripe_test ) {
			WC_Stripe_Mode::$test = $stripe_test;
			$this->set_settings( [ 'environment' => $environment ] );
			$response = $this->create();
			$this->assertSame( 403, $response->get_status(), $environment );
			$this->assertSame( 'cucp_ssl_required', $response->get_data()['code'] );
		}

		WC_Stripe_Mode::$test = true;
		$this->set_settings( [ 'environment' => 'sandbox' ] );
		$local = static fn() => 'http://localhost:8080';
		add_filter( 'option_home', $local );
		$this->assertTrue( Environment::is_local_host() );
		$this->assertSame( 201, $this->create()->get_status(), 'HTTP allowed on localhost.' );
		remove_filter( 'option_home', $local );

		foreach ( [ 'http://127.0.0.1' => true, 'http://shop.localhost' => true, 'http://[::1]:8080' => true, 'http://localhost.example.com' => false, 'http://127.example.com' => false ] as $home => $expected ) {
			$filter = static fn() => $home;
			add_filter( 'option_home', $filter );
			$this->assertSame( $expected, Environment::is_local_host(), $home );
			remove_filter( 'option_home', $filter );
		}
	}

	public function test_google_pay_environment_follows_the_chosen_environment(): void {
		$this->set_settings( [ 'environment' => '' ] );
		$this->assertSame( 'TEST', $this->gpay_environment() );
		WC_Stripe_Mode::$test = false;
		$this->set_settings( [ 'environment' => 'production' ] );
		$this->assertSame( 'PRODUCTION', $this->gpay_environment() );
	}

	/**
	 * Google Pay environment published in the profile.
	 *
	 * @return string
	 */
	private function gpay_environment(): string {
		$json = (string) wp_json_encode( Discovery::get_payment_handlers() );
		preg_match( '/"environment":"([A-Z]+)"/', $json, $m );
		return $m[1] ?? '';
	}

	public function test_admin_notice_while_no_environment_is_chosen(): void {
		$user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $user )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $user );
		$this->set_settings( [ 'environment' => '' ] );
		ob_start();
		( new Settings() )->render_environment_notice();
		$this->assertStringContainsString( 'Google UCP is not ready.', (string) ob_get_clean() );

		$this->set_settings( [ 'environment' => 'sandbox' ] );
		ob_start();
		( new Settings() )->render_environment_notice();
		$this->assertSame( '', trim( (string) ob_get_clean() ) );
	}
}
