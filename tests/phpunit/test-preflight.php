<?php
/**
 * Production pre-flight checks on the Overview tab (version 1.1.7).
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Admin\Diagnostics;
use Coalition\GoogleUCP\Admin\Preflight;
use Coalition\GoogleUCP\Admin\Settings;
use Coalition\GoogleUCP\Plugin;

class Test_Preflight extends Cucp_Test_Case {

	public function tear_down(): void {
		WC_Stripe_Mode::$test = true;
		delete_option( 'wp_rocket_settings' );
		delete_option( 'woocommerce_ship_to_countries' );
		delete_option( 'woocommerce_specific_ship_to_countries' );
		unset( $_GET['tab'] );
		parent::tear_down();
	}

	/**
	 * Settings for the Production environment (Stripe in live mode).
	 *
	 * @param array $overrides Settings to override.
	 */
	private function production( array $overrides = [] ): void {
		WC_Stripe_Mode::$test = false;
		$this->set_settings( array_merge( [ 'environment' => 'production' ], $overrides ) );
	}

	public function test_overview_lists_every_pre_flight_check(): void {
		$user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $user )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $user );
		Plugin::instance()->diagnostics = new Diagnostics( Plugin::instance()->discovery, Plugin::instance()->auth );

		$checks = Preflight::checks();
		$this->assertCount( 7, $checks );
		foreach ( $checks as $check ) {
			$this->assertContains( $check['status'], [ 'ok', 'warning', 'fail' ], $check['label'] );
			$this->assertNotSame( '', $check['message'], $check['label'] );
		}

		$_GET['tab'] = 'overview';
		ob_start();
		( new Settings() )->render_page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Production pre-flight', $html );
		foreach ( $checks as $check ) {
			$this->assertStringContainsString( esc_html( $check['label'] ), $html );
		}
		$this->assertStringContainsString( 'Health checks', $html, 'The health checks are still shown.' );
	}

	public function test_environment_must_be_production_with_stripe_live(): void {
		$this->set_settings( [ 'environment' => '' ] );
		$this->assertSame( 'fail', Preflight::environment_check()['status'] );

		$this->set_settings( [ 'environment' => 'sandbox' ] );
		$check = Preflight::environment_check();
		$this->assertSame( 'warning', $check['status'], 'Sandbox is not ready for Production yet.' );
		$this->assertStringContainsString( 'How to fix', $check['message'] );

		$this->production();
		$this->assertSame( 'ok', Preflight::environment_check()['status'] );

		WC_Stripe_Mode::$test = true;
		$check = Preflight::environment_check();
		$this->assertSame( 'fail', $check['status'], 'Production with Stripe in test mode.' );
		$this->assertStringContainsString( 'answer 503', $check['message'] );
	}

	public function test_google_pay_merchant_id_fails_in_production_when_empty(): void {
		$this->production( [ 'gpay_merchant_id' => '' ] );
		$rows = wp_list_pluck( Preflight::checks(), 'status', 'label' );
		$this->assertSame( 'fail', $rows['Google Pay merchant ID'] );

		$this->production();
		$rows = wp_list_pluck( Preflight::checks(), 'status', 'label' );
		$this->assertSame( 'ok', $rows['Google Pay merchant ID'] );
	}

	public function test_encryption_key_without_the_constant(): void {
		$this->assertFalse( defined( 'CUCP_ENCRYPTION_KEY' ), 'The test site does not define it.' );
		$this->production();
		$check = Preflight::encryption_key_check();
		$this->assertSame( 'warning', $check['status'] );
		$this->assertStringContainsString( 'CUCP_ENCRYPTION_KEY', $check['message'] );
		$this->assertStringContainsString( 'How to fix', $check['message'] );
		$this->assertStringNotContainsString( 'Fix before switching', $check['message'] );

		$this->set_settings( [ 'environment' => 'sandbox' ] );
		$check = Preflight::encryption_key_check();
		$this->assertSame( 'warning', $check['status'], 'Before Production every open item is a Notice.' );
		$this->assertStringContainsString( 'How to fix', $check['message'] );
		if ( defined( 'CUCP_STAGING_LOADED' ) ) {
			$this->assertStringContainsString( 'Fix before switching to Production', $check['message'] );
		} else {
			$this->assertStringNotContainsString( 'Fix before switching', $check['message'], 'The wording is in staging/.' );
		}
	}

	public function test_wp_rocket_not_active_passes(): void {
		$this->assertFalse( Preflight::wp_rocket_active() );
		$this->assertSame( 'ok', Preflight::wp_rocket_check()['status'] );
	}

	public function test_wp_rocket_rules_must_cover_the_profile_and_the_rest_api(): void {
		$paths = [ '/.well-known/ucp', '/wp-json/ucp/v1/checkout-sessions' ];

		update_option( 'wp_rocket_settings', [ 'cache_reject_uri' => [ '/.well-known/ucp', '/wp-json/ucp/(.*)' ] ] );
		$this->assertSame( [], Preflight::paths_not_matched( (string) Preflight::wp_rocket_reject_regex(), $paths ) );

		update_option( 'wp_rocket_settings', [ 'cache_reject_uri' => [ '/wp-json/(.*)' ] ] );
		$this->assertSame( [ '/.well-known/ucp' ], Preflight::paths_not_matched( (string) Preflight::wp_rocket_reject_regex(), $paths ) );

		update_option( 'wp_rocket_settings', [ 'cache_reject_uri' => [] ] );
		$this->assertSame( '', Preflight::wp_rocket_reject_regex() );
		$this->assertSame( $paths, Preflight::paths_not_matched( '', $paths ), 'No rules: nothing is excluded.' );

		$this->assertSame( [], Preflight::paths_not_matched( '/shop/\.well-known/ucp|/shop/wp-json/ucp/(.*)', $paths, '/shop' ), 'Subfolder site: rules carry the home path.' );
		$this->assertSame( $paths, Preflight::paths_not_matched( '([', $paths ), 'An invalid rule excludes nothing.' );
	}

	public function test_wp_cron_only_is_a_notice_and_overdue_events_are_counted(): void {
		$this->production();
		$saved = _get_cron_array();
		try {
			if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
				// The WordPress test suite defines DISABLE_WP_CRON: the server-cron branch is checked.
				_set_cron_array( [ time() + 600 => [ 'cucp_test_hook' => [ 'k' => [ 'schedule' => false, 'args' => [] ] ] ] ] );
				$this->assertSame( 'ok', Preflight::cron_check()['status'], 'Events on time.' );

				_set_cron_array( [ time() - 3600 => [ 'cucp_test_hook' => [ 'k' => [ 'schedule' => false, 'args' => [] ] ] ] ] );
				$check = Preflight::cron_check();
				$this->assertSame( 'warning', $check['status'], 'An event an hour late.' );
				$this->assertStringContainsString( 'does not seem to run', $check['message'] );
			} else {
				$check = Preflight::cron_check();
				$this->assertSame( 'warning', $check['status'] );
				$this->assertStringContainsString( 'DISABLE_WP_CRON', $check['message'] );
			}
		} finally {
			_set_cron_array( $saved );
		}

		$now   = 1_800_000_000;
		$crons = [
			$now - 3600 => [ 'hook_a' => [ 'k1' => [], 'k2' => [] ] ],
			$now - 60   => [ 'hook_b' => [ 'k3' => [] ] ],
			$now + 60   => [ 'hook_c' => [ 'k4' => [] ] ],
			'version'   => 2,
		];
		$this->assertSame( 2, Preflight::overdue_events( $crons, $now, Preflight::CRON_GRACE ) );
		$this->assertSame( 0, Preflight::overdue_events( [], $now, Preflight::CRON_GRACE ) );
	}

	public function test_ship_to_countries_must_be_the_united_states_only(): void {
		$this->production();
		update_option( 'woocommerce_ship_to_countries', 'all' );
		$check = Preflight::ship_to_check();
		$this->assertSame( 'warning', $check['status'], 'WooCommerce ships everywhere.' );
		$this->assertStringContainsString( 'Ship to countries', $check['message'] );

		update_option( 'woocommerce_ship_to_countries', 'specific' );
		update_option( 'woocommerce_specific_ship_to_countries', [ 'US' ] );
		$this->assertSame( [ 'US' ], Preflight::ship_to_countries() );
		$this->assertSame( 'ok', Preflight::ship_to_check()['status'] );

		update_option( 'woocommerce_ship_to_countries', 'all' );
		$this->production( [ 'allowed_countries' => [ 'US' ] ] );
		$this->assertSame( 'ok', Preflight::ship_to_check()['status'], 'The Checkout tab limits Google checkout to the US.' );

		$this->production( [ 'allowed_countries' => [ 'US', 'CA' ] ] );
		$check = Preflight::ship_to_check();
		$this->assertSame( 'warning', $check['status'] );
		$this->assertStringContainsString( 'CA, US', $check['message'] );
	}

	public function test_plugin_folder_must_be_wordpress_google_ucp(): void {
		$this->production();
		$this->assertSame( 'ok', Preflight::folder_check( 'wordpress-google-ucp/coalition-google-ucp.php' )['status'] );

		$check = Preflight::folder_check( 'wordpress-google-ucp-main/coalition-google-ucp.php' );
		$this->assertSame( 'warning', $check['status'] );
		$this->assertStringContainsString( 'wordpress-google-ucp-main', $check['message'] );
		$this->assertStringContainsString( 'Never delete the plugin', $check['message'] );
	}
}
