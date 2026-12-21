<?php
/**
 * Step 4 of the staging/production split: the dashboard layout (Overview · Setup ·
 * Products & feed · Orders & logs · Tools), one save handler per tab, old tab URLs, the
 * production lock on Order webhooks, the debug logging default and the staging build's
 * "Preview production view" toggle.
 *
 * Runs in both builds: tests that need staging/ (or its absence) skip in the other run.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Admin\Diagnostics;
use Coalition\GoogleUCP\Admin\Layout;
use Coalition\GoogleUCP\Admin\Settings;
use Coalition\GoogleUCP\Eligibility;
use Coalition\GoogleUCP\Options;
use Coalition\GoogleUCP\Plugin;

class Test_Dashboard_Layout extends Cucp_Test_Case {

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
		Plugin::instance()->diagnostics = new Diagnostics( Plugin::instance()->discovery, Plugin::instance()->auth );
		global $wp_settings_errors;
		$wp_settings_errors = [];
		$this->store_every_group();
	}

	public function tear_down(): void {
		$_GET     = [];
		$_POST    = [];
		$_REQUEST = [];
		unset( $_SERVER['REQUEST_METHOD'] );
		parent::tear_down();
	}

	/**
	 * Store every key of every group (test settings over the defaults), sanitized as saved.
	 */
	private function store_every_group(): void {
		foreach ( array_keys( Options::GROUPS ) as $group ) {
			// get_option() returns the registered default for an unstored group, so update_option()
			// would see no change and store nothing: delete, then add the full value.
			$value = (array) get_option( $group, [] ) + Options::group_defaults( $group );
			delete_option( $group );
			get_option( $group );
			add_option( $group, $value );
			global $wpdb;
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $group ) );
			$this->assertNotNull( $raw, "$group is stored." );
		}
	}

	/**
	 * Every stored settings group.
	 *
	 * @return array<string, mixed>
	 */
	private function groups(): array {
		$groups = [];
		foreach ( array_keys( Options::GROUPS ) as $group ) {
			$groups[ $group ] = get_option( $group );
		}
		return $groups;
	}

	/**
	 * Render the page on a tab.
	 *
	 * @param string $tab Tab slug.
	 * @param array  $get Extra query arguments.
	 * @return string
	 */
	private function render( string $tab, array $get = [] ): string {
		$_GET = [
			'page' => Settings::MENU_SLUG,
			'tab'  => $tab,
		] + $get;
		ob_start();
		$this->settings->render_page();
		return (string) ob_get_clean();
	}

	/**
	 * The tab's settings form.
	 *
	 * @param string $html Page.
	 * @return string
	 */
	private function form( string $html ): string {
		$at    = strpos( $html, 'class="cucp-settings-form"' );
		$this->assertNotFalse( $at, 'The tab has a settings form.' );
		$start = (int) strrpos( substr( $html, 0, (int) $at ), '<form' );
		$end   = (int) strpos( $html, '</form>', (int) $at );
		return substr( $html, $start, $end - $start + 7 );
	}

	/**
	 * What a browser posts when the form is submitted unchanged.
	 *
	 * @param string $form Form HTML.
	 * @return array
	 */
	private function post_from_form( string $form ): array {
		$doc = new DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?><html><body>' . $form . '</body></html>' );
		libxml_clear_errors();
		$pairs = [];
		foreach ( $doc->getElementsByTagName( 'input' ) as $input ) {
			$name = $input->getAttribute( 'name' );
			$type = strtolower( $input->getAttribute( 'type' ) );
			if ( '' === $name || $input->hasAttribute( 'disabled' ) || 'submit' === $type ) {
				continue;
			}
			if ( in_array( $type, [ 'checkbox', 'radio' ], true ) && ! $input->hasAttribute( 'checked' ) ) {
				continue;
			}
			$pairs[] = rawurlencode( $name ) . '=' . rawurlencode( $input->getAttribute( 'value' ) );
		}
		foreach ( $doc->getElementsByTagName( 'select' ) as $select ) {
			$name     = $select->getAttribute( 'name' );
			$options  = iterator_to_array( $select->getElementsByTagName( 'option' ) );
			$selected = array_filter( $options, static fn( $o ) => $o->hasAttribute( 'selected' ) );
			if ( ! $select->hasAttribute( 'multiple' ) && [] === $selected && [] !== $options ) {
				$selected = [ reset( $options ) ];
			}
			foreach ( $selected as $option ) {
				$pairs[] = rawurlencode( $name ) . '=' . rawurlencode( $option->getAttribute( 'value' ) );
			}
		}
		foreach ( $doc->getElementsByTagName( 'textarea' ) as $textarea ) {
			$pairs[] = rawurlencode( $textarea->getAttribute( 'name' ) ) . '=' . rawurlencode( (string) $textarea->nodeValue ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
		}
		parse_str( implode( '&', $pairs ), $post );
		return $post;
	}

	/**
	 * Fields named by the present markers of a form: "group.key".
	 *
	 * @param string $form Form HTML.
	 * @return string[]
	 */
	private function fields_on( string $form ): array {
		preg_match_all( '#name="(cucp_[a-z]+)\[_present\]\[\]" value="([a-z_]+)"#', $form, $m, PREG_SET_ORDER );
		return array_map( static fn( $found ) => $found[1] . '.' . $found[2], $m );
	}

	public function test_five_tabs_in_order(): void {
		$this->assertSame( [ 'overview', 'setup', 'products', 'orders', 'tools' ], array_keys( Settings::tabs() ) );
		$html = $this->render( 'overview' );
		$this->assertSame( 5, substr_count( $html, 'class="nav-tab ' ) );
		foreach ( [ 'Overview', 'Setup', 'Products &amp; feed', 'Orders &amp; logs', 'Tools' ] as $label ) {
			$this->assertStringContainsString( '>' . $label . '</a>', $html );
		}
	}

	public function test_every_field_is_on_exactly_one_tab_form(): void {
		$on = [];
		foreach ( array_keys( Layout::TAB_SAVE_GROUPS ) as $tab ) {
			$on = array_merge( $on, $this->fields_on( $this->form( $this->render( $tab ) ) ) );
		}
		$all = [];
		foreach ( Settings::fields() as $group => $fields ) {
			foreach ( $fields as $key => $field ) {
				if ( empty( $field['hidden'] ) ) {
					$all[] = $group . '.' . $key;
				}
			}
		}
		sort( $on );
		sort( $all );
		$this->assertSame( $all, $on, 'Every field once, in its tab form (Advanced included).' );
		$this->assertNotContains( 'cucp_products.exclusion_rules', $on, 'Hidden: on no form.' );
	}

	public function test_core_fields_are_open_and_advanced_fields_collapsed_in_the_same_form(): void {
		$expected = [
			'setup'    => [
				'core'     => [ 'cucp_general.environment', 'cucp_general.partner_id', 'cucp_payments.gpay_merchant_id', 'cucp_checkout.allowed_countries', 'cucp_checkout.privacy_policy_url', 'cucp_checkout.terms_of_service_url' ],
				'advanced' => [ 'cucp_general.ucp_version', 'cucp_general.profile_cache_seconds', 'cucp_general.agent_profile_check', 'cucp_general.agent_profile_hosts', 'cucp_general.idempotency_required', 'cucp_capabilities.cap_fulfillment', 'cucp_capabilities.cap_discount', 'cucp_capabilities.cap_order', 'cucp_checkout.session_ttl_hours', 'cucp_checkout.complete_lock_timeout', 'cucp_auth.oauth_token_lifetime', 'cucp_auth.signature_verification' ],
			],
			'products' => [
				'core'     => [ 'cucp_products.item_id_format', 'cucp_feed.feed_enabled' ],
				'advanced' => [ 'cucp_products.product_id_mapping', 'cucp_products.custom_meta_field', 'cucp_products.excluded_product_types', 'cucp_products.excluded_categories', 'cucp_feed.feed_format', 'cucp_feed.feed_variant_options', 'cucp_feed.feed_item_group', 'cucp_feed.feed_cart_eligibility', 'cucp_feed.feed_price', 'cucp_feed.feed_interval_hours' ],
			],
			'orders'   => [
				'core'     => [ 'cucp_webhooks.tracking_url_templates' ],
				'advanced' => [ 'cucp_webhooks.webhook_url', 'cucp_webhooks.webhook_retry_hours', 'cucp_webhooks.webhook_events', 'cucp_logs.debug_logging', 'cucp_logs.log_retention_days' ],
			],
		];
		foreach ( $expected as $tab => $parts ) {
			$form    = $this->form( $this->render( $tab ) );
			$start   = (int) strpos( $form, '<details class="cucp-advanced"' );
			$details = substr( $form, $start, (int) strpos( $form, '</details>', $start ) - $start );
			$this->assertGreaterThan( 0, $start, $tab );
			$this->assertStringNotContainsString( ' open', substr( $details, 0, (int) strpos( $details, '>' ) ), 'Collapsed.' );
			$advanced = $this->fields_on( $details );
			$core     = array_values( array_diff( $this->fields_on( $form ), $advanced ) );
			foreach ( $parts['advanced'] as $field ) {
				$this->assertContains( $field, $advanced, "$tab: $field is under Advanced." );
			}
			foreach ( $parts['core'] as $field ) {
				$this->assertContains( $field, $core, "$tab: $field is open." );
			}
		}
	}

	public function test_saving_each_tab_unchanged_keeps_every_setting(): void {
		$this->set_settings( [ 'agent_profile_hosts' => 'ucp.goog, pay.example', 'log_retention_days' => 12, 'item_id_format' => 'shop-{sku}', 'tracking_url_templates' => 'UPS | https://ups.example/t?n={tracking_number}' ] );
		$this->store_every_group();
		$before = $this->groups();
		foreach ( array_keys( Layout::TAB_SAVE_GROUPS ) as $tab ) {
			$post  = $this->post_from_form( $this->form( $this->render( $tab ) ) );
			$saved = $this->settings->save_tab( $tab, $post );
			$this->assertSame( array_values( array_filter( Layout::TAB_SAVE_GROUPS[ $tab ], static fn( $g ) => isset( $post[ $g ] ) ) ), $saved, $tab );
			$this->assertEqualsCanonicalizing( Layout::TAB_SAVE_GROUPS[ $tab ], $saved, "$tab posts every group it holds." );
		}
		$this->assertEquals( $before, $this->groups(), 'Saving every tab as rendered changes nothing (Advanced fields included).' );
	}

	public function test_setup_tab_saves_its_groups_and_keeps_the_rest(): void {
		$before = $this->groups();
		$saved  = $this->settings->save_tab(
			'setup',
			[
				'cucp_general'      => [
					'environment'        => 'sandbox',
					'partner_id'         => 'P-NEW',
					Settings::PRESENT_KEY => [ 'environment', 'partner_id' ],
				],
				'cucp_payments'     => [
					'gpay_merchant_id'   => 'BCR2-NEW',
					Settings::PRESENT_KEY => [ 'gpay_merchant_id' ],
				],
				'cucp_checkout'     => [
					'allowed_countries'  => [ 'US' ],
					Settings::PRESENT_KEY => [ 'allowed_countries' ],
				],
				'cucp_capabilities' => [ Settings::PRESENT_KEY => [ 'cap_discount' ] ],
				// Not a group of this tab: ignored.
				'cucp_products'     => [ 'item_id_format' => 'evil-{id}' ],
			]
		);

		$this->assertSame( [ 'cucp_payments', 'cucp_checkout', 'cucp_capabilities', 'cucp_general' ], $saved );
		$this->assertSame( 'P-NEW', Options::get( 'partner_id' ) );
		$this->assertSame( 'BCR2-NEW', Options::get( 'gpay_merchant_id' ) );
		$this->assertSame( [ 'US' ], Options::get( 'allowed_countries' ) );
		$this->assertSame( 'no', Options::get( 'cap_discount' ), 'An unticked box saves as off.' );
		// Fields of these groups that were not posted keep their stored value.
		$this->assertSame( $before['cucp_general']['agent_profile_hosts'], Options::get( 'agent_profile_hosts' ) );
		$this->assertSame( $before['cucp_capabilities']['cap_order'], Options::get( 'cap_order' ) );
		$this->assertSame( $before['cucp_checkout']['session_ttl_hours'], Options::get( 'session_ttl_hours' ) );
		$this->assertSame( $before['cucp_auth'], get_option( 'cucp_auth' ) );
		// Other tabs' groups are untouched.
		foreach ( [ 'cucp_products', 'cucp_feed', 'cucp_webhooks', 'cucp_logs' ] as $group ) {
			$this->assertSame( $before[ $group ], get_option( $group ), $group );
		}
	}

	public function test_products_tab_saves_its_groups_and_keeps_the_rest(): void {
		$before = $this->groups();
		$saved  = $this->settings->save_tab(
			'products',
			[
				'cucp_products' => [
					'item_id_format'     => 'shop-{id}',
					Settings::PRESENT_KEY => [ 'item_id_format', 'excluded_categories' ],
				],
				'cucp_feed'     => [
					'feed_interval_hours' => '12',
					Settings::PRESENT_KEY  => [ 'feed_interval_hours' ],
				],
				'cucp_general'  => [ 'partner_id' => 'NOT-HERE' ],
			]
		);

		$this->assertSame( [ 'cucp_products', 'cucp_feed' ], $saved );
		$this->assertSame( 'shop-{id}', Options::get( 'item_id_format' ) );
		$this->assertSame( [], Options::get( 'excluded_categories' ) );
		$this->assertSame( 12, Options::get( 'feed_interval_hours' ) );
		$this->assertSame( $before['cucp_products']['excluded_product_types'], Options::get( 'excluded_product_types' ) );
		$this->assertSame( $before['cucp_feed']['feed_enabled'], Options::get( 'feed_enabled' ) );
		foreach ( [ 'cucp_general', 'cucp_payments', 'cucp_checkout', 'cucp_capabilities', 'cucp_auth', 'cucp_webhooks', 'cucp_logs' ] as $group ) {
			$this->assertSame( $before[ $group ], get_option( $group ), $group );
		}
	}

	public function test_orders_tab_saves_its_groups_and_keeps_the_rest(): void {
		$before = $this->groups();
		$saved  = $this->settings->save_tab(
			'orders',
			[
				'cucp_webhooks' => [
					'tracking_url_templates' => "UPS | https://ups.example/t?n={tracking_number}\nbad line",
					Settings::PRESENT_KEY     => [ 'tracking_url_templates' ],
				],
				'cucp_logs'     => [
					'log_retention_days' => '9',
					Settings::PRESENT_KEY => [ 'log_retention_days', 'debug_logging' ],
				],
			]
		);

		$this->assertSame( [ 'cucp_webhooks', 'cucp_logs' ], $saved );
		$this->assertSame( 'UPS | https://ups.example/t?n={tracking_number}', Options::get( 'tracking_url_templates' ), 'Same validation as before.' );
		$this->assertContains( 'cucp_tracking_templates', wp_list_pluck( get_settings_errors( 'cucp_messages' ), 'code' ) );
		$this->assertSame( 9, Options::get( 'log_retention_days' ) );
		$this->assertSame( 'no', Options::get( 'debug_logging' ) );
		$this->assertSame( $before['cucp_webhooks']['webhook_events'], Options::get( 'webhook_events' ) );
		foreach ( [ 'cucp_general', 'cucp_payments', 'cucp_checkout', 'cucp_capabilities', 'cucp_auth', 'cucp_products', 'cucp_feed' ] as $group ) {
			$this->assertSame( $before[ $group ], get_option( $group ), $group );
		}
	}

	public function test_a_notice_raised_by_two_groups_of_one_tab_is_shown_once(): void {
		WC_Stripe_Mode::$test = false;
		$this->set_settings( [ 'environment' => 'production', 'gpay_merchant_id' => '' ] );
		$this->settings->save_tab(
			'setup',
			[
				'cucp_payments' => [ 'gpay_merchant_id' => '' ],
				'cucp_general'  => [
					'environment' => 'production',
					'partner_id'  => 'P1',
				],
			]
		);
		$codes = wp_list_pluck( get_settings_errors( 'cucp_messages' ), 'code' );
		$this->assertSame( 1, count( array_keys( $codes, 'cucp_missing_gpay_merchant', true ) ) );
	}

	public function test_save_handler_checks_the_nonce_and_returns_to_the_tab(): void {
		$referer = Settings::tab_url( 'orders' );
		$_POST   = [
			'action'           => Settings::SAVE_ACTION,
			'cucp_tab'         => 'orders',
			'_wpnonce'         => wp_create_nonce( Settings::SAVE_ACTION . '_orders' ),
			'_wp_http_referer' => wp_slash( wp_make_link_relative( $referer ) ),
			'cucp_logs'        => [
				'log_retention_days' => '7',
				Settings::PRESENT_KEY => [ 'log_retention_days' ],
			],
		];
		$_REQUEST = $_POST;
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new RuntimeException( esc_url_raw( (string) $location ) );
			}
		);
		try {
			$this->settings->handle_save_tab();
			$this->fail( 'Redirects back.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'tab=orders', $e->getMessage() );
			$this->assertStringContainsString( 'settings-updated=true', $e->getMessage() );
		}
		$this->assertSame( 7, Options::get( 'log_retention_days' ) );
		$this->assertContains( 'settings_updated', wp_list_pluck( (array) get_transient( 'settings_errors' ), 'code' ) );

		// A wrong nonce saves nothing.
		$_POST['_wpnonce']                       = 'bad';
		$_POST['cucp_logs']['log_retention_days'] = '3';
		$_REQUEST                                = $_POST;
		try {
			$this->settings->handle_save_tab();
			$this->fail( 'A wrong nonce is refused.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 7, Options::get( 'log_retention_days' ) );
		}
	}

	public function test_old_tab_urls_redirect_to_the_tab_that_holds_their_settings(): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$expected                  = [
			'general'      => 'setup',
			'capabilities' => 'setup',
			'checkout'     => 'setup',
			'payments'     => 'setup',
			'security'     => 'setup',
			'products'     => 'products',
			'feed'         => 'products',
			'webhooks'     => 'orders',
			'logs'         => 'orders',
			'diagnostics'  => 'overview',
		];
		foreach ( $expected as $old => $new ) {
			$_GET = [
				'page' => Settings::MENU_SLUG,
				'tab'  => $old,
			];
			if ( $old === $new ) {
				$this->assertNull( Settings::legacy_redirect_url(), "$old is a current tab." );
				continue;
			}
			$this->assertSame( Settings::tab_url( $new ), Settings::legacy_redirect_url(), $old );
		}

		// The log search is carried over.
		$_GET = [
			'page'        => Settings::MENU_SLUG,
			'tab'         => 'logs',
			'cucp_search' => 'order_created_12',
		];
		$this->assertSame( Settings::tab_url( 'orders' ) . '&cucp_search=order_created_12', Settings::legacy_redirect_url() );

		// The page's load hook redirects.
		$this->settings->register_admin_menu();
		$this->assertNotFalse( has_action( 'load-' . get_plugin_page_hookname( Settings::MENU_SLUG, 'woocommerce' ), [ $this->settings, 'maybe_redirect_legacy_tab' ] ) );
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new RuntimeException( esc_url_raw( (string) $location ) );
			}
		);
		$_GET = [
			'page' => Settings::MENU_SLUG,
			'tab'  => 'payments',
		];
		try {
			$this->settings->maybe_redirect_legacy_tab();
			$this->fail( 'Redirects.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( Settings::tab_url( 'setup' ), $e->getMessage() );
		}

		// A form posted to an old URL is not redirected (it is handled, then the new tab shows).
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->assertNull( Settings::legacy_redirect_url() );
		$this->assertStringContainsString( 'Google Pay merchant ID', $this->render( 'payments' ) );
	}

	public function test_moved_items_are_on_their_new_tabs(): void {
		$setup = $this->render( 'setup' );
		foreach ( [ 'API key (X-API-Key)', 'OAuth 2.0 (Authorization: Bearer)', 'Google webhook API key', 'Publishable key' ] as $text ) {
			$this->assertStringContainsString( $text, $setup );
		}
		$this->assertStringNotContainsString( 'Rotate signing key', $setup );

		$tools = $this->render( 'tools' );
		$this->assertStringContainsString( 'name="cucp_rotate_keys"', $tools, 'Signing key rotation is on Tools.' );
		$this->assertMatchesRegularExpression( '#name="cucp_rotate_keys"[^>]*onclick="return confirm\(#', $tools, 'With a confirm dialog.' );

		$orders = $this->render( 'orders' );
		$this->assertStringContainsString( 'Order webhook deliveries', $orders );
		$this->assertStringContainsString( 'Recent checkout sessions', $orders, 'Kept in production (decision 11).' );

		$this->set_settings( [ 'feed_enabled' => 'yes' ] );
		$products = $this->render( 'products' );
		$this->assertStringContainsString( 'Generate feed now', $products );
		$at = (int) strpos( $products, 'id="cucp-advanced-feed-url"' );
		$this->assertGreaterThan( 0, $at );
		$this->assertGreaterThan( $at, (int) strpos( $products, 'value="rotate"' ), 'New feed URL is under Advanced.' );
	}

	public function test_production_build_locks_order_webhooks_on(): void {
		$this->require_no_staging();
		$this->assertSame( 'production', Settings::view() );
		$this->set_settings( [ 'cap_order' => 'no' ] );
		$this->store_every_group();

		$form = $this->form( $this->render( 'setup' ) );
		$this->assertDoesNotMatchRegularExpression( '#type="checkbox"[^>]*name="cucp_capabilities\[cap_order\]"#', $form, 'No switch.' );
		$this->assertStringContainsString( 'name="cucp_capabilities[cap_order]" value="yes"', $form );
		$this->assertStringContainsString( 'Save this tab to turn it back on', $form );

		$this->settings->save_tab( 'setup', $this->post_from_form( $form ) );
		$this->assertSame( 'yes', Options::get( 'cap_order' ) );
		$this->assertStringContainsString( 'Always on', $this->form( $this->render( 'setup' ) ) );
	}

	public function test_staging_build_keeps_the_order_webhooks_switch(): void {
		$this->require_staging();
		$this->set_settings( [ 'cap_order' => 'no' ] );
		$this->store_every_group();
		$form = $this->form( $this->render( 'setup' ) );
		$this->assertMatchesRegularExpression( '#type="checkbox" id="cucp_capabilities_cap_order" name="cucp_capabilities\[cap_order\]"#', $form );
		$this->settings->save_tab( 'setup', $this->post_from_form( $form ) );
		$this->assertSame( 'no', Options::get( 'cap_order' ), 'Switchable in staging.' );
	}

	public function test_debug_logging_is_off_by_default_in_production_with_a_health_notice_when_on(): void {
		$run = new ReflectionMethod( Diagnostics::class, 'run_health_checks' );
		if ( defined( 'CUCP_STAGING_LOADED' ) ) {
			$this->assertSame( 'yes', Options::group_defaults( 'cucp_logs' )['debug_logging'], 'Staging keeps it on by default.' );
			$this->assertNotContains( 'Debug logging', wp_list_pluck( $run->invoke( Plugin::instance()->diagnostics ), 'label' ) );
			return;
		}
		$this->assertSame( 'no', Options::group_defaults( 'cucp_logs' )['debug_logging'] );
		$this->assertSame( 'no', Options::defaults()['debug_logging'] );

		$this->set_settings( [ 'debug_logging' => 'yes' ] );
		$rows = wp_list_pluck( $run->invoke( Plugin::instance()->diagnostics ), 'status', 'label' );
		$this->assertSame( 'warning', $rows['Debug logging'] );

		$this->set_settings( [ 'debug_logging' => 'no' ] );
		$rows = wp_list_pluck( $run->invoke( Plugin::instance()->diagnostics ), 'status', 'label' );
		$this->assertSame( 'ok', $rows['Debug logging'] );
	}

	public function test_preview_toggle_changes_nothing_stored(): void {
		$this->require_staging();
		global $wpdb;
		$this->set_settings( [ 'sandbox_mode' => 'yes', 'cap_order' => 'no' ] );
		$this->store_every_group();

		// Staging view: the toggle, and the staging items.
		$staging = $this->render( 'setup' );
		$this->assertSame( 'staging', Settings::view() );
		$this->assertStringContainsString( 'Preview production view', $staging );
		$this->assertStringContainsString( 'name="cucp_payments[sandbox_mode]"', $staging );
		$this->assertStringContainsString( 'Simulated payments', $staging );
		foreach ( array_keys( Settings::tabs() ) as $tab ) {
			$this->render( $tab ); // Creates what a first visit creates (e.g. the signing key).
		}

		$snapshot = static fn() => [
			$wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'cucp%' ORDER BY option_name", ARRAY_A ),
			get_user_meta( get_current_user_id() ),
		];
		$before   = $snapshot();
		$preview  = [ Settings::PREVIEW_ARG => '1' ];
		foreach ( array_keys( Settings::tabs() ) as $tab ) {
			$html = $this->render( $tab, $preview );
			$this->assertSame( 'preview', Settings::view(), $tab );
			$this->assertStringContainsString( 'Previewing the production view', $html, $tab );
			$this->assertStringContainsString( 'Back to the staging view', $html, $tab );
			$this->assertStringNotContainsString( 'cucp_payments[sandbox_mode]', $html, $tab );
			$this->assertStringNotContainsString( 'Simulated payments', $html, $tab );
			$this->assertStringNotContainsString( 'Fix before switching', $html, $tab );
			$this->assertStringContainsString( 'tab=' . $tab . '&#038;' . Settings::PREVIEW_ARG . '=1', $html, 'Tab links stay in the preview.' );
		}
		$this->assertEquals( $before, $snapshot(), 'Viewing the preview stores nothing.' );
		$this->assertSame( 'sandbox', Options::get( 'environment' ) );

		// Saving a tab from the preview keeps the hidden staging items as they are.
		$form = $this->form( $this->render( 'setup', $preview ) );
		$this->assertStringNotContainsString( 'name="cucp_capabilities[cap_order]"', $form, 'The lock is shown, not posted.' );
		$this->settings->save_tab( 'setup', $this->post_from_form( $form ) );
		$this->assertSame( 'yes', Options::get( 'sandbox_mode' ) );
		$this->assertSame( 'no', Options::get( 'cap_order' ) );
		$this->assertEquals( $before[0], $snapshot()[0] );
	}

	public function test_sandbox_notice_is_hidden_in_the_preview_only(): void {
		$this->require_staging();
		$this->set_settings( [ 'sandbox_mode' => 'yes' ] );
		$notice = static function (): string {
			ob_start();
			\Coalition\GoogleUCP\Staging\SandboxAdmin::render_notice();
			return (string) ob_get_clean();
		};

		$_GET = [ 'page' => Settings::MENU_SLUG ];
		$this->assertStringContainsString( 'Google UCP', $notice(), 'Staging view: the notice shows.' );

		$_GET[ Settings::PREVIEW_ARG ] = '1';
		$this->assertSame( '', $notice(), 'Preview: hidden.' );
		$this->assertSame( 'yes', Options::get( 'sandbox_mode' ), 'Hiding it changes nothing stored.' );
	}

	public function test_google_rules_are_not_rendered_but_listed_kept_and_applied(): void {
		$cat   = self::factory()->term->create( [ 'taxonomy' => 'product_cat', 'name' => 'Clearance' ] );
		$tag   = self::factory()->term->create( [ 'taxonomy' => 'product_tag', 'name' => 'Second-hand' ] );
		$rules = [ 'used' => [ 'categories' => [ $cat ], 'tags' => [ $tag ] ] ];

		// None stored: no line, no field.
		$html = $this->render( 'products' );
		$this->assertStringNotContainsString( 'cucp_products[exclusion_rules]', $html );
		$this->assertStringNotContainsString( 'Ineligible categories (Google)', $html );
		$this->assertStringNotContainsString( 'Google rules active', $html );

		$this->set_settings( [ 'exclusion_rules' => $rules ] );
		$this->store_every_group();
		$html   = $this->render( 'products' );
		$labels = Eligibility::exclusion_reasons();
		$this->assertStringNotContainsString( 'cucp_products[exclusion_rules]', $html, 'Not rendered.' );
		$this->assertSame( 1, substr_count( $html, 'Google rules active:' ), 'One line.' );
		$this->assertStringContainsString( esc_html( 'Google rules active: ' . $labels['used'] . ': Clearance (category), Second-hand (tag)' ), $html );

		// Saving the tab as rendered keeps the rules.
		$this->settings->save_tab( 'products', $this->post_from_form( $this->form( $html ) ) );
		$this->assertSame( $rules, Options::get( 'exclusion_rules' ) );

		// They still apply.
		$product = $this->create_virtual_product();
		wp_set_object_terms( $product->get_id(), [ $cat ], 'product_cat' );
		$this->assertSame( 'restricted:used', Eligibility::reason( wc_get_product( $product->get_id() ) ) );
	}
}
