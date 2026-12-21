<?php
/**
 * Step 11: settings tabs on the Settings API (one option group per tab), migration from the
 * single legacy option, per-tab sanitizing.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Admin\Diagnostics;
use Coalition\GoogleUCP\Admin\Settings;
use Coalition\GoogleUCP\Options;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\ProductIds;
use Coalition\GoogleUCP\SupplementaryFeed;

class Test_Settings extends Cucp_Test_Case {

	/**
	 * Settings page with its option groups registered.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	public function set_up(): void {
		parent::set_up();
		$user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $user )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $user );
		$this->settings = new Settings();
		$this->settings->register_settings();
		global $wp_settings_errors;
		$wp_settings_errors = [];
	}

	public function tear_down(): void {
		$_POST    = [];
		$_REQUEST = [];
		unset( $_GET['tab'] );
		parent::tear_down();
	}

	/**
	 * Save a tab the way options.php does (option_page posted, then update_option).
	 *
	 * @param string $group Option group.
	 * @param array  $input Posted fields.
	 */
	private function save_tab( string $group, array $input ): void {
		$_POST = [ 'option_page' => $group ];
		update_option( $group, $input );
		$_POST = [];
	}

	/**
	 * Codes of the admin notices raised.
	 *
	 * @return string[]
	 */
	private function notice_codes(): array {
		return wp_list_pluck( get_settings_errors( 'cucp_messages' ), 'code' );
	}

	public function test_legacy_single_option_is_split_into_tab_options_once(): void {
		foreach ( array_keys( Options::GROUPS ) as $group ) {
			delete_option( $group );
		}
		delete_option( Options::VERSION_OPTION );
		WC_Stripe_Mode::$test = false; // Production needs Stripe live.
		$legacy = [
			'environment'         => 'production',
			'partner_id'          => 'P-42',
			'product_id_mapping'  => 'sku',
			'excluded_categories' => [ 5 ],
			'privacy_policy_url'  => 'https://shop.example/privacy',
			'sandbox_mode'        => 'no',
			'webhook_retry_hours' => 7,
			'feed_enabled'        => 'yes',
			'debug_logging'       => 'no',
			'unknown_key'         => 'dropped',
		];
		update_option( Options::LEGACY_OPTION, $legacy );

		Options::maybe_migrate();

		$this->assertSame( 'P-42', get_option( 'cucp_general' )['partner_id'] );
		$this->assertSame( 'production', Options::get( 'environment' ) );
		$this->assertSame( '{sku}', ProductIds::format(), 'Legacy "sku" mapping keeps SKU ids.' );
		$this->assertSame( [ 5 ], Options::get( 'excluded_categories' ) );
		$this->assertSame( 'https://shop.example/privacy', get_option( 'cucp_checkout' )['privacy_policy_url'] );
		$this->assertSame( 7, get_option( 'cucp_webhooks' )['webhook_retry_hours'] );
		$this->assertSame( 'yes', get_option( 'cucp_feed' )['feed_enabled'] );
		$this->assertSame( 'no', get_option( 'cucp_logs' )['debug_logging'] );
		$this->assertArrayNotHasKey( 'unknown_key', Options::all() );
		$this->assertSame( $legacy, get_option( Options::LEGACY_OPTION ), 'Legacy option kept for rollback.' );
		$this->assertSame( Options::VERSION, (int) get_option( Options::VERSION_OPTION ) );

		update_option( 'cucp_general', [ 'partner_id' => 'changed later' ] );
		Options::maybe_migrate();
		$this->assertSame( 'changed later', Options::get( 'partner_id' ), 'Runs once.' );
	}

	public function test_saving_one_tab_never_touches_another(): void {
		$this->set_settings( [ 'partner_id' => 'P1', 'privacy_policy_url' => 'https://example.org/p', 'webhook_retry_hours' => 3, 'feed_enabled' => 'yes' ] );
		$before = [];
		foreach ( array_keys( Options::GROUPS ) as $group ) {
			$before[ $group ] = get_option( $group );
		}

		$this->save_tab( 'cucp_products', [ 'product_id_mapping' => 'format', 'item_id_format' => 'gla_{id}' ] );

		$this->assertSame( 'gla_{id}', Options::get( 'item_id_format' ) );
		foreach ( $before as $group => $values ) {
			if ( 'cucp_products' !== $group ) {
				$this->assertSame( $values, get_option( $group ), $group . ' unchanged.' );
			}
		}
	}

	public function test_products_tab_rejects_a_bad_format_and_unknown_types(): void {
		$this->set_settings( [ 'item_id_format' => '{id}' ] );
		$this->save_tab(
			'cucp_products',
			[
				'product_id_mapping'     => 'format',
				'item_id_format'         => 'gla_{nothing}',
				'excluded_product_types' => [ 'grouped', 'bogus' ],
				'excluded_categories'    => [ '7', 'x' ],
			]
		);

		$this->assertSame( '{id}', Options::get( 'item_id_format' ) );
		$this->assertSame( [ 'grouped' ], Options::get( 'excluded_product_types' ) );
		$this->assertSame( [ 7 ], Options::get( 'excluded_categories' ) );
		$this->assertContains( 'cucp_bad_format', $this->notice_codes() );
	}

	public function test_webhook_url_keeps_the_partner_placeholder_and_requires_https(): void {
		$this->save_tab( 'cucp_webhooks', [ 'webhook_url' => 'https://example.test/hook/{partner_id}/events', 'webhook_retry_hours' => '99' ] );
		$this->assertSame( 'https://example.test/hook/{partner_id}/events', Options::get( 'webhook_url' ) );
		$this->assertSame( 72, Options::get( 'webhook_retry_hours' ) );

		$this->save_tab( 'cucp_webhooks', [ 'webhook_url' => 'http://insecure.test/hook' ] );
		$this->assertSame( '', Options::get( 'webhook_url' ) );
		$this->assertContains( 'cucp_webhook_https', $this->notice_codes() );
	}

	public function test_sandbox_mode_is_refused_in_production_and_production_turns_it_off(): void {
		$this->require_staging();
		WC_Stripe_Mode::$test = false;
		$this->set_settings( [ 'environment' => 'production', 'sandbox_mode' => 'no' ] );
		$this->save_tab( 'cucp_payments', [ 'sandbox_mode' => 'yes', 'gpay_merchant_id' => 'BCR2' ] );
		$this->assertSame( 'no', Options::get( 'sandbox_mode' ) );
		$this->assertSame( 'BCR2', Options::get( 'gpay_merchant_id' ) );
		$this->assertContains( 'cucp_sandbox_blocked', $this->notice_codes() );

		WC_Stripe_Mode::$test = true;
		$this->set_settings( [ 'environment' => 'sandbox', 'sandbox_mode' => 'yes' ] );
		WC_Stripe_Mode::$test = false;
		$this->save_tab( 'cucp_general', [ 'environment' => 'production', 'partner_id' => 'P1' ] );
		$this->assertSame( 'production', Options::get( 'environment' ) );
		$this->assertSame( 'no', Options::get( 'sandbox_mode' ) );
	}

	public function test_trusted_platform_hosts_are_normalized_on_save(): void {
		$this->save_tab( 'cucp_general', [ 'environment' => 'sandbox', 'agent_profile_hosts' => "Platform.Example, http://bad.example/x, *.b.example\n10.0.0.1 not_a_host" ] );
		$this->assertSame( 'platform.example, *.b.example', Options::get( 'agent_profile_hosts' ) );
	}

	public function test_fields_are_typed_clamped_and_unknown_keys_dropped(): void {
		$this->save_tab(
			'cucp_checkout',
			[
				'session_ttl_hours'     => '500',
				'complete_lock_timeout' => '5',
				'privacy_policy_url'    => 'javascript:alert(1)',
				'terms_of_service_url'  => 'https://example.org/terms',
				'injected'              => 'x',
			]
		);
		$checkout = get_option( 'cucp_checkout' );
		$this->assertSame( 72, $checkout['session_ttl_hours'] );
		$this->assertSame( 180, $checkout['complete_lock_timeout'] );
		$this->assertSame( '', $checkout['privacy_policy_url'] );
		$this->assertSame( 'https://example.org/terms', $checkout['terms_of_service_url'] );
		$this->assertArrayNotHasKey( 'injected', $checkout );

		$this->save_tab( 'cucp_general', [ 'environment' => 'staging', 'ucp_version' => '1999-01-01', 'partner_id' => '<b>P</b>' ] );
		$this->assertSame( 'sandbox', Options::get( 'environment' ), 'Unknown select value keeps the stored one.' );
		$this->assertSame( '2026-04-08', Options::get( 'ucp_version' ), 'Read-only.' );
		$this->assertSame( 'P', Options::get( 'partner_id' ) );

		$this->save_tab( 'cucp_logs', [ 'log_retention_days' => '0' ] );
		$this->assertSame( 'no', Options::get( 'debug_logging' ), 'Unchecked checkbox is "no".' );
		$this->assertSame( 1, Options::get( 'log_retention_days' ) );
	}

	public function test_saving_the_feed_tab_schedules_the_feed(): void {
		$this->set_settings( [ 'feed_enabled' => 'no' ] );
		$this->save_tab( 'cucp_feed', [ 'feed_enabled' => 'yes', 'feed_format' => 'xml', 'feed_interval_hours' => '12' ] );
		$this->assertTrue( SupplementaryFeed::settings()['enabled'] );
		$this->assertSame( 'xml', SupplementaryFeed::settings()['format'] );
		$this->assertTrue( as_has_scheduled_action( SupplementaryFeed::SCHEDULE_HOOK, [], 'cucp' ) );
	}

	public function test_every_tab_group_needs_manage_woocommerce(): void {
		foreach ( Settings::TAB_GROUPS as $group ) {
			$this->assertSame( 'manage_woocommerce', apply_filters( 'option_page_capability_' . $group, 'manage_options' ) );
			$this->assertArrayHasKey( $group, get_registered_settings() );
		}
	}

	public function test_every_tab_renders_and_settings_tabs_post_to_their_save_handler(): void {
		Plugin::instance()->diagnostics = new Diagnostics( Plugin::instance()->discovery, Plugin::instance()->auth );
		foreach ( array_keys( Settings::tabs() ) as $tab ) {
			$_GET['tab'] = $tab;
			ob_start();
			$this->settings->render_page();
			$html = (string) ob_get_clean();

			$this->assertStringContainsString( 'nav-tab-active', $html, $tab );
			foreach ( Settings::tabs() as $label ) {
				$this->assertStringContainsString( esc_html( $label ), $html );
			}
			if ( isset( \Coalition\GoogleUCP\Admin\Layout::TAB_SAVE_GROUPS[ $tab ] ) ) {
				$this->assertStringContainsString( 'action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"', $html, $tab );
				$this->assertStringContainsString( 'name="action" value="' . Settings::SAVE_ACTION . '"', $html, $tab );
				$this->assertStringContainsString( 'name="cucp_tab" value="' . $tab . '"', $html, $tab );
			}
		}

		$_GET['tab'] = 'diagnostics';
		ob_start();
		$this->settings->render_page();
		$this->assertStringContainsString( 'Health checks', (string) ob_get_clean(), 'Old Diagnostics links open the Overview.' );
	}

	public function test_secrets_are_not_in_any_settings_option(): void {
		Plugin::instance()->diagnostics = new Diagnostics( Plugin::instance()->discovery, Plugin::instance()->auth );
		\Coalition\GoogleUCP\Secrets::update( [ 'webhook_api_key' => \Coalition\GoogleUCP\Secrets::encrypt( 'AIzaSECRET9876' ) ] );
		$this->assertStringNotContainsString( 'AIza', (string) wp_json_encode( Options::all() ) );

		foreach ( array_keys( Settings::tabs() ) as $tab ) {
			$_GET['tab'] = $tab;
			ob_start();
			$this->settings->render_page();
			$html = (string) ob_get_clean();
			$this->assertStringNotContainsString( 'AIzaSECRET9876', $html, $tab );
			$this->assertStringNotContainsString( self::API_KEY, $html, $tab );
		}
	}

	public function test_capabilities_events_and_countries_are_sanitized(): void {
		// As the browser posts it: present markers for all three, no value for the unticked box.
		$this->save_tab( 'cucp_capabilities', [ 'cap_fulfillment' => 'yes', 'cap_order' => '', Settings::PRESENT_KEY => [ 'cap_fulfillment', 'cap_discount', 'cap_order' ] ] );
		$this->assertSame( [ 'cap_fulfillment' => 'yes', 'cap_discount' => 'no', 'cap_order' => 'no' ], get_option( 'cucp_capabilities' ) );
		$this->assertContains( 'cucp_order_off', $this->notice_codes(), 'Google requires order webhooks: the admin is warned.' );

		$this->save_tab( 'cucp_webhooks', [ 'webhook_events' => [ 'refund', 'order_created', 'bogus', 'dispute' ] ] );
		$this->assertSame( [ 'refund', 'dispute' ], get_option( 'cucp_webhooks' )['webhook_events'], 'Only optional events are stored.' );

		$this->save_tab( 'cucp_checkout', [ 'allowed_countries' => [ 'us', 'CA', 'XX', '<b>' ] ] );
		$this->assertSame( [ 'US', 'CA' ], get_option( 'cucp_checkout' )['allowed_countries'] );

		$this->save_tab( 'cucp_general', [ 'profile_cache_seconds' => '5' ] );
		$this->assertSame( 60, get_option( 'cucp_general' )['profile_cache_seconds'] );
	}

	public function test_a_field_missing_from_the_form_keeps_its_stored_value(): void {
		$this->set_settings(
			[
				'privacy_policy_url'   => 'https://example.org/privacy',
				'terms_of_service_url' => 'https://example.org/terms',
				'allowed_countries'    => [ 'US' ],
				'session_ttl_hours'    => 12,
				'webhook_url'          => 'https://hooks.example.org/{partner_id}',
				'webhook_events'       => [ 'refund' ],
				'exclusion_rules'      => [ 'used' => [ 'categories' => [ 3 ], 'tags' => [] ] ],
			]
		);

		// Each form posts only some of its group's fields.
		$this->save_tab( 'cucp_checkout', [ 'session_ttl_hours' => '6', Settings::PRESENT_KEY => [ 'session_ttl_hours' ] ] );
		$this->save_tab( 'cucp_webhooks', [ 'webhook_retry_hours' => '5' ] );
		$this->save_tab( 'cucp_products', [ 'item_id_format' => 'gla_{id}' ] );

		$checkout = get_option( 'cucp_checkout' );
		$this->assertSame( 6, $checkout['session_ttl_hours'], 'The submitted field changes.' );
		$this->assertSame( 'https://example.org/privacy', $checkout['privacy_policy_url'], 'URL not on the form is kept.' );
		$this->assertSame( 'https://example.org/terms', $checkout['terms_of_service_url'] );
		$this->assertSame( [ 'US' ], $checkout['allowed_countries'], 'Multi-select not on the form is kept.' );
		$this->assertSame( 'https://hooks.example.org/{partner_id}', get_option( 'cucp_webhooks' )['webhook_url'], 'Webhook URL not on the form is kept.' );
		$this->assertSame( [ 'refund' ], get_option( 'cucp_webhooks' )['webhook_events'] );
		$this->assertSame( 5, get_option( 'cucp_webhooks' )['webhook_retry_hours'] );
		$this->assertSame( 'gla_{id}', Options::get( 'item_id_format' ) );
		$this->assertSame( [ 'used' => [ 'categories' => [ 3 ], 'tags' => [] ] ], Options::get( 'exclusion_rules' ), 'Rules not on the form are kept.' );
		$this->assertSame( '2026-04-08', Options::get( 'ucp_version' ), 'Read-only field untouched.' );
	}

	public function test_an_unticked_checkbox_on_the_form_saves_as_off(): void {
		$this->set_settings( [ 'cap_fulfillment' => 'yes', 'cap_discount' => 'yes', 'cap_order' => 'yes', 'webhook_events' => [ 'refund', 'dispute' ], 'allowed_countries' => [ 'US' ] ] );

		// The browser posts the present markers but nothing for unticked boxes and empty selects.
		$this->save_tab( 'cucp_capabilities', [ 'cap_order' => 'yes', Settings::PRESENT_KEY => [ 'cap_fulfillment', 'cap_discount', 'cap_order' ] ] );
		$this->save_tab( 'cucp_webhooks', [ Settings::PRESENT_KEY => [ 'webhook_events' ] ] );
		$this->save_tab( 'cucp_checkout', [ Settings::PRESENT_KEY => [ 'allowed_countries' ] ] );

		$this->assertSame( 'no', Options::get( 'cap_fulfillment' ) );
		$this->assertSame( 'no', Options::get( 'cap_discount' ) );
		$this->assertSame( 'yes', Options::get( 'cap_order' ) );
		$this->assertSame( [], Options::get( 'webhook_events' ), 'All optional events unticked.' );
		$this->assertSame( [], Options::get( 'allowed_countries' ), 'Multi-select emptied.' );
	}

	public function test_a_checkbox_not_on_the_form_stays_unchanged(): void {
		$this->set_settings( [ 'cap_fulfillment' => 'no', 'cap_discount' => 'yes', 'cap_order' => 'yes', 'feed_enabled' => 'yes', 'feed_price' => 'no' ] );

		$this->save_tab( 'cucp_capabilities', [ 'cap_discount' => 'yes', Settings::PRESENT_KEY => [ 'cap_discount' ] ] );
		$this->save_tab( 'cucp_feed', [ 'feed_interval_hours' => '12', Settings::PRESENT_KEY => [ 'feed_interval_hours' ] ] );

		$this->assertSame( 'no', Options::get( 'cap_fulfillment' ), 'Stored off stays off.' );
		$this->assertSame( 'yes', Options::get( 'cap_order' ), 'Stored on stays on: order webhooks are not switched off.' );
		$this->assertSame( 'yes', Options::get( 'feed_enabled' ) );
		$this->assertSame( 'no', Options::get( 'feed_price' ) );
		$this->assertSame( 12, Options::get( 'feed_interval_hours' ) );
	}

	public function test_a_field_never_stored_and_not_submitted_stays_unstored(): void {
		delete_option( 'cucp_logs' );

		$this->save_tab( 'cucp_logs', [ 'log_retention_days' => '10' ] );

		$this->assertSame( [ 'log_retention_days' => 10 ], get_option( 'cucp_logs' ), 'Only the submitted key is written.' );
		$this->assertSame( Options::group_defaults( 'cucp_logs' )['debug_logging'], Options::value( 'debug_logging' ), 'Its default still applies.' );
	}

	public function test_every_rendered_field_carries_a_present_marker(): void {
		foreach ( Settings::fields() as $group => $fields ) {
			foreach ( $fields as $key => $field ) {
				ob_start();
				$this->settings->render_field(
					[
						'group' => $group,
						'key'   => $key,
						'field' => $field,
					]
				);
				$html = (string) ob_get_clean();
				if ( ! empty( $field['hidden'] ) ) {
					$this->assertSame( '', $html, "Hidden field $group [ $key ] renders nothing (no marker: saving keeps it)." );
					continue;
				}
				$this->assertStringContainsString( 'name="' . $group . '[' . Settings::PRESENT_KEY . '][]" value="' . $key . '"', $html, $group . '[' . $key . ']' );
			}
		}
	}
}
