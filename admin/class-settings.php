<?php
/**
 * Google UCP admin page (WooCommerce > Google UCP).
 *
 * Tabs: Overview · Setup · Products & feed · Orders & logs · Tools (see Layout). Rarely changed
 * settings sit in a collapsed "Advanced" section of their tab, still inside the tab's form.
 *
 * Settings are stored per option group (`cucp_general`, `cucp_products`, ...; see
 * Options::GROUPS), each registered with the Settings API and its sanitize callback. A tab's
 * form can hold fields of several groups: it posts to admin-post.php (handle_save_tab()), which
 * checks the nonce and the capability (manage_woocommerce) and saves each group separately with
 * update_option(), so each group's own sanitize callback runs. Secrets (API keys) and one-off
 * actions (rotate, rebuild, release) use their own forms with their own nonces and are never
 * stored in these options.
 *
 * @package Coalition\GoogleUCP\Admin
 */

namespace Coalition\GoogleUCP\Admin;

use Coalition\GoogleUCP\AgentProfile;
use Coalition\GoogleUCP\Auth;
use Coalition\GoogleUCP\Discovery;
use Coalition\GoogleUCP\Eligibility;
use Coalition\GoogleUCP\Environment;
use Coalition\GoogleUCP\OAuth;
use Coalition\GoogleUCP\Options;
use Coalition\GoogleUCP\OrderWebhooks;
use Coalition\GoogleUCP\PaymentHandler;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\ProductIds;
use Coalition\GoogleUCP\Retention;
use Coalition\GoogleUCP\Secrets;
use Coalition\GoogleUCP\SessionManager;
use Coalition\GoogleUCP\StripePaymentAdapter;
use Coalition\GoogleUCP\SupplementaryFeed;

defined( 'ABSPATH' ) || exit;

/**
 * Admin page.
 */
class Settings {

	public const MENU_SLUG = 'cucp-settings';

	/**
	 * Legacy single option (read only by the migration; see Options).
	 *
	 * @deprecated Options per tab since options version 1.
	 */
	public const OPTION_NAME = Options::LEGACY_OPTION;

	private const GOOGLE_DOCS = 'https://developers.google.com/merchant/ucp/';

	/**
	 * Hidden form key listing the fields a form rendered (`<group>[_present][]`). Checkboxes,
	 * checkbox lists and multi-selects post nothing when empty; the marker tells sanitize() that
	 * such a field was on the form (so it saves as off/empty) rather than absent (kept as stored).
	 */
	public const PRESENT_KEY = '_present';

	/**
	 * Action of the tab forms on admin-post.php (nonce action: SAVE_ACTION . '_' . tab).
	 */
	public const SAVE_ACTION = 'cucp_save_tab';

	/**
	 * Query argument of the staging build's "Preview production view" (view only; never stored).
	 */
	public const PREVIEW_ARG = 'cucp_preview';

	/**
	 * Option groups registered with the Settings API, by the slug of the tab that held each one
	 * in earlier versions (old tab URLs redirect: see Layout::LEGACY_TABS).
	 */
	public const TAB_GROUPS = [
		'general'      => 'cucp_general',
		'capabilities' => 'cucp_capabilities',
		'products'     => 'cucp_products',
		'checkout'     => 'cucp_checkout',
		'payments'     => 'cucp_payments',
		'security'     => 'cucp_auth',
		'webhooks'     => 'cucp_webhooks',
		'feed'         => 'cucp_feed',
		'logs'         => 'cucp_logs',
	];

	/**
	 * A newly generated API key, shown once on this request only. Never stored in plain text.
	 *
	 * @var string
	 */
	private string $new_api_key = '';

	/**
	 * A newly generated OAuth client, shown once on this request only (client_id, client_secret).
	 *
	 * @var array<string, string>
	 */
	private array $new_oauth_client = [];

	/**
	 * Option groups being saved by a tab form in this request (save notices are shown for them).
	 *
	 * @var string[]
	 */
	private static array $saving_groups = [];

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_menu', [ $this, 'register_admin_menu' ], 99 );
		add_action( 'admin_init', [ $this, 'register_settings' ] );
		add_action( 'admin_init', [ $this, 'handle_form_actions' ] );
		add_action( 'admin_post_' . self::SAVE_ACTION, [ $this, 'handle_save_tab' ] );
		add_action( 'admin_notices', [ $this, 'render_environment_notice' ] );
	}

	/**
	 * Tabs in display order: slug => label.
	 *
	 * @return array<string, string>
	 */
	public static function tabs(): array {
		return Layout::tabs();
	}

	/**
	 * Dashboard view: 'production' (the production build), 'staging' (the staging build), or
	 * 'preview' (the staging build showing the production view). Set by the staging/ add-on
	 * through the internal cucp_admin_view filter.
	 *
	 * @return string
	 */
	public static function view(): string {
		/**
		 * Filter the dashboard view (internal: used by the staging/ add-on).
		 *
		 * @param string $view production, staging or preview.
		 */
		$view = apply_filters( 'cucp_admin_view', 'production' );
		return in_array( $view, [ 'production', 'staging', 'preview' ], true ) ? (string) $view : 'production';
	}

	/**
	 * Whether staging-only items are shown (the staging build, outside the preview).
	 *
	 * @return bool
	 */
	public static function shows_staging_items(): bool {
		return 'staging' === self::view();
	}

	/**
	 * URL of a tab (keeps the production preview on while it is on).
	 *
	 * @param string $tab Tab slug.
	 * @return string
	 */
	public static function tab_url( string $tab ): string {
		$url = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=' . $tab );
		return 'preview' === self::view() ? $url . '&' . self::PREVIEW_ARG . '=1' : $url;
	}

	/**
	 * Field definitions per option group: key => label, type, help, reference link, limits.
	 *
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public static function fields(): array {
		$docs   = self::GOOGLE_DOCS;
		$fields = [
			'cucp_general'  => [
				'environment' => [
					'label'   => __( 'Environment', 'coalition-google-ucp' ),
					'type'    => 'select',
					'options' => [
						''           => __( '— Choose an environment —', 'coalition-google-ucp' ),
						'sandbox'    => __( 'Sandbox (Google Pay TEST, Stripe test mode)', 'coalition-google-ucp' ),
						'production' => __( 'Production (Google Pay PRODUCTION, Stripe live mode)', 'coalition-google-ucp' ),
					],
					'help'    => __( 'Required: the UCP endpoints answer 503 until you choose. It must match the WooCommerce Stripe Gateway mode (sandbox = test, production = live); a mismatch is refused. HTTPS is required in both, except on localhost.', 'coalition-google-ucp' ),
					'ref'     => $docs . 'guides/overview/native-checkout',
				],
				'partner_id'  => [
					'label'       => __( 'Merchant Center account ID', 'coalition-google-ucp' ),
					'type'        => 'text',
					'placeholder' => '123456789',
					'help'        => __( 'Your Google Merchant Center account (partner) ID. Used in the order webhook URL.', 'coalition-google-ucp' ),
					'ref'         => $docs . 'guides/merchant-center/integration',
				],
				'ucp_version' => [
					'label'    => __( 'UCP version', 'coalition-google-ucp' ),
					'type'     => 'text',
					'readonly' => true,
					'help'     => __( 'Protocol version this plugin implements and advertises in /.well-known/ucp. Changes with plugin updates, not here.', 'coalition-google-ucp' ),
					'ref'      => $docs . 'implementation/2026-04-08/publish-profile',
				],
				'profile_cache_seconds' => [
					'label' => __( 'Profile cache (seconds)', 'coalition-google-ucp' ),
					'type'  => 'number',
					'min'   => 60,
					'max'   => DAY_IN_SECONDS,
					'help'  => __( 'Cache-Control max-age of /.well-known/ucp. Platforms may keep the profile this long, so capability changes and key rotations reach them after at most this time. UCP requires at least 60. Default 3600.', 'coalition-google-ucp' ),
					'ref'   => 'https://ucp.dev/2026-04-08/specification/overview/',
				],
				'agent_profile_check'   => [
					'label'   => __( 'Platform version check', 'coalition-google-ucp' ),
					'type'    => 'select',
					'options' => [
						'when_sent' => __( 'Check the platform profile when the UCP-Agent header is sent (recommended)', 'coalition-google-ucp' ),
						'required'  => __( 'Require the UCP-Agent header on every request', 'coalition-google-ucp' ),
						'off'       => __( 'Off (do not fetch platform profiles)', 'coalition-google-ucp' ),
					],
					'help'    => __( 'The platform profile named in UCP-Agent is fetched (cached for its max-age, at least 60 s) and its ucp.version must be one this store supports; otherwise the request gets 422 version_unsupported. HTTPS only in Production. Google does not document the UCP-Agent value it sends, so "Require" may block Google: test in Sandbox first.', 'coalition-google-ucp' ),
					'ref'     => 'https://ucp.dev/2026-04-08/specification/overview/',
				],
				'agent_profile_hosts'   => [
					'label' => __( 'Trusted platform hosts', 'coalition-google-ucp' ),
					'type'  => 'text',
					'help'  => __( 'Platform profiles are only fetched over HTTPS from these hosts (comma separated; "*.example.com" allows any subdomain), and never from private or local addresses. A profile on another host gets 400 invalid_profile_url. Default: ucp.goog (where Google publishes its profiles), google.com and googleapis.com with subdomains. Confirm Google\'s profile host before launch.', 'coalition-google-ucp' ),
					'ref'   => 'https://ucp.dev/2026-04-08/specification/overview/',
				],
				'idempotency_required'  => [
					'label'    => __( 'Require Idempotency-Key', 'coalition-google-ucp' ),
					'type'     => 'checkbox',
					'checkbox' => __( 'Reject create, update, complete and cancel requests without an Idempotency-Key header (400)', 'coalition-google-ucp' ),
					'help'     => __( 'The UCP spec requires the header on POST and PUT. Requests without it are always logged; while this is off they still run. Turn it on once the logs show Google always sends it.', 'coalition-google-ucp' ),
					'ref'      => 'https://ucp.dev/2026-04-08/specification/checkout-rest/',
				],
			],
			'cucp_auth'         => [
				'oauth_token_lifetime' => [
					'label' => __( 'Access token lifetime (seconds)', 'coalition-google-ucp' ),
					'type'  => 'number',
					'min'   => 300,
					'max'   => DAY_IN_SECONDS,
					'help'  => __( 'How long an OAuth access token issued to Google stays valid (expires_in). Google requests a new one when it expires. Default 3600.', 'coalition-google-ucp' ),
					'ref'   => $docs . 'guides/overview/authentication',
				],
				'signature_verification' => [
					'label'   => __( 'Request signature verification', 'coalition-google-ucp' ),
					'type'    => 'select',
					'options' => [
						'off'          => __( 'Off (default): signatures are not checked', 'coalition-google-ucp' ),
						'when_present' => __( 'Verify when present: reject invalid signatures, allow unsigned requests', 'coalition-google-ucp' ),
						'required'     => __( 'Required: reject unsigned requests too', 'coalition-google-ucp' ),
					],
					'help'    => __( 'Google can sign its requests (RFC 9421 HTTP Message Signatures, ES256). The keys come from the platform profile named in the UCP-Agent header, fetched only from the trusted platform hosts (Setup tab, Advanced); every key in the profile is trusted and cached for the profile\'s Cache-Control max-age (at most 24 hours). An unknown key or a failed check re-fetches the profile once before the request is rejected. This is checked in addition to the API key or OAuth token: a request must pass both. Try "Verify when present" first and check the result on the Overview tab before choosing "Required".', 'coalition-google-ucp' ),
					'ref'     => 'https://ucp.dev/2026-04-08/specification/signatures/',
				],
			],
			'cucp_capabilities' => [
				'cap_fulfillment' => [
					'label'    => __( 'Fulfillment', 'coalition-google-ucp' ),
					'type'     => 'checkbox',
					'checkbox' => __( 'Advertise dev.ucp.shopping.fulfillment (shipping and delivery options from WooCommerce)', 'coalition-google-ucp' ),
					'help'     => __( 'When off, no shipping address can be collected: products that need shipping become ineligible (item_ineligible, and ineligible in the feed). Only virtual and downloadable products can be bought.', 'coalition-google-ucp' ),
					'ref'      => 'https://ucp.dev/2026-04-08/specification/fulfillment/',
				],
				'cap_discount'    => [
					'label'    => __( 'Discounts', 'coalition-google-ucp' ),
					'type'     => 'checkbox',
					'checkbox' => __( 'Advertise dev.ucp.shopping.discount (promo codes validated as WooCommerce coupons)', 'coalition-google-ucp' ),
					'help'     => __( 'When off, promo codes sent by the platform are ignored.', 'coalition-google-ucp' ),
					'ref'      => $docs . 'guides/overview/promo-codes',
				],
				'cap_order'       => [
					'label'    => __( 'Order webhooks', 'coalition-google-ucp' ),
					'type'     => 'checkbox',
					'checkbox' => __( 'Advertise dev.ucp.shopping.order and send order updates to Google', 'coalition-google-ucp' ),
					'help'     => __( 'Google requires order updates after checkout (order created, shipped, delivered). Turn off only for testing. Which optional events are sent is set on the Orders & logs tab (Advanced).', 'coalition-google-ucp' ),
					'ref'      => $docs . 'guides/overview/order-lifecycle',
					// Production build: locked on, shown as status only (decision 3).
					'locked'   => true,
				],
			],
			'cucp_products' => [
				'product_id_mapping'     => [
					'label'   => __( 'ID source', 'coalition-google-ucp' ),
					'type'    => 'select',
					'options' => [
						'format'      => __( 'ID format (template)', 'coalition-google-ucp' ),
						'custom_meta' => __( 'Custom product meta key', 'coalition-google-ucp' ),
					],
					'help'    => __( 'Google sends the Merchant Center item id in checkout requests. It must be exactly the id your Merchant Center feed uses for the product or variation. The supplementary feed uses the same ids.', 'coalition-google-ucp' ),
					'ref'     => $docs . 'guides/merchant-center/integration',
				],
				'item_id_format'         => [
					'label' => __( 'ID format', 'coalition-google-ucp' ),
					'type'  => 'text',
					'class' => 'regular-text code',
					'help'  => __( 'Placeholders: {id} (product or variation ID), {parent_id}, {sku}, {parent_sku}. Must contain {id} or {sku}. Examples: {id} · {sku} · woocommerce_gpf_{id} · gla_{id} · {parent_id}_{id}. Default {id}.', 'coalition-google-ucp' ),
				],
				'custom_meta_field'      => [
					'label'       => __( 'Custom meta key', 'coalition-google-ucp' ),
					'type'        => 'text',
					'class'       => 'regular-text code',
					'placeholder' => '_gmc_offer_id',
					'help'        => __( 'Only for "Custom product meta key": the meta key on products and variations that holds the Merchant Center id.', 'coalition-google-ucp' ),
				],
				'excluded_product_types' => [
					'label' => __( 'Excluded product types', 'coalition-google-ucp' ),
					'type'  => 'product_types',
					'help'  => __( 'Products of these types get the item_ineligible error and are marked ineligible in the feed. Variable parents and "any attribute" variations are never eligible (Google sends a specific variation). A single product can be excluded on its edit screen.', 'coalition-google-ucp' ),
					'ref'   => $docs . 'guides/overview/error-codes',
				],
				'excluded_categories'    => [
					'label' => __( 'Excluded categories', 'coalition-google-ucp' ),
					'type'  => 'product_categories',
					'help'  => __( 'Use this to exclude a whole category: its products get the item_ineligible error and are marked ineligible in the feed. Ctrl/Cmd-click to select several.', 'coalition-google-ucp' ),
				],
				// Google's ineligible categories per category and tag. Not on any form (hidden):
				// stored rules keep working and are kept when the tab is saved; the tab lists them
				// ("Google rules active"). A whole category is excluded with Excluded categories.
				'exclusion_rules'        => [
					'label'  => __( 'Ineligible categories (Google)', 'coalition-google-ucp' ),
					'type'   => 'exclusion_rules',
					'hidden' => true,
				],
			],
			'cucp_checkout' => [
				'session_ttl_hours'     => [
					'label' => __( 'Session lifetime (hours)', 'coalition-google-ucp' ),
					'type'  => 'number',
					'min'   => 1,
					'max'   => 72,
					'help'  => __( 'Hours before an uncompleted checkout session expires (default 24).', 'coalition-google-ucp' ),
					'ref'   => $docs . 'implementation/2026-04-08/native-checkout-api',
				],
				'complete_lock_timeout' => [
					'label' => __( 'Complete lock timeout (seconds)', 'coalition-google-ucp' ),
					'type'  => 'number',
					'min'   => SessionManager::MIN_LOCK_TIMEOUT,
					'max'   => 3600,
					'help'  => __( 'While a payment runs, the session is locked so it cannot be charged twice. If the request crashes or the payment outcome is unknown (gateway timeout), the payment is checked with Stripe after this time: paid sessions are completed, unpaid ones released for a retry. Minimum and default 180 s (longer than Stripe\'s 70 s request timeout plus its search delay).', 'coalition-google-ucp' ),
				],
				'privacy_policy_url'    => [
					'label' => __( 'Privacy policy URL', 'coalition-google-ucp' ),
					'type'  => 'url',
					'help'  => __( 'Sent as a link on every checkout session; Google shows it to the buyer. Empty: the WordPress privacy page.', 'coalition-google-ucp' ),
					'ref'   => $docs . 'guides/overview/native-checkout',
				],
				'terms_of_service_url'  => [
					'label' => __( 'Terms of service URL', 'coalition-google-ucp' ),
					'type'  => 'url',
					'help'  => __( 'Sent as a link on every checkout session. Empty: the WooCommerce terms page.', 'coalition-google-ucp' ),
				],
				'allowed_countries'     => [
					'label' => __( 'Ship to countries', 'coalition-google-ucp' ),
					'type'  => 'countries',
					'help'  => __( 'Destinations Google checkout accepts. Other countries get address_undeliverable. None selected: the countries WooCommerce ships to (WooCommerce > Settings > General). Ctrl/Cmd-click to select several.', 'coalition-google-ucp' ),
					'ref'   => $docs . 'guides/overview/error-codes',
				],
			],
			'cucp_payments' => [
				'gpay_merchant_id' => [
					'label' => __( 'Google Pay merchant ID', 'coalition-google-ucp' ),
					'type'  => 'text',
					'help'  => __( 'From the Google Pay & Wallet Console. Published in the Google Pay handler of /.well-known/ucp. Required in Production (optional and ignored in TEST): the Overview shows a failed check while it is missing.', 'coalition-google-ucp' ),
					'ref'   => 'https://developers.google.com/pay/api/web/guides/test-and-deploy/request-prod-access',
				],
			],
			'cucp_webhooks' => [
				'webhook_url'          => [
					'label'       => __( 'Order webhook URL', 'coalition-google-ucp' ),
					'type'        => 'url',
					'placeholder' => OrderWebhooks::DEFAULT_URL,
					'help'        => __( 'Leave empty for Google\'s endpoint. {partner_id} is replaced with the Merchant Center account ID (Setup tab). HTTPS only.', 'coalition-google-ucp' ),
					'ref'         => $docs . 'implementation/2026-04-08/order-lifecycle',
				],
				'webhook_retry_hours'  => [
					'label' => __( 'Retry for (hours)', 'coalition-google-ucp' ),
					'type'  => 'number',
					'min'   => 1,
					'max'   => 72,
					'help'  => __( 'Undelivered events are kept and retried until this long after they were queued: timeouts, 408, 429 and 5xx, and also while the partner ID or API key is missing. The delay doubles from 30 s up to one hour. Other 4xx are not retried. Events of one order are sent in order. Failures are shown on the Overview tab. Default 24.', 'coalition-google-ucp' ),
				],
				'webhook_events'       => [
					'label' => __( 'Events', 'coalition-google-ucp' ),
					'type'  => 'events',
					'help'  => __( 'Order created, shipped and delivered are required by Google and always sent while order webhooks are on (Setup tab, Advanced). Cancellations, refunds, returns and disputes are recommended.', 'coalition-google-ucp' ),
					'ref'   => $docs . 'guides/overview/order-lifecycle',
				],
				'tracking_url_templates' => [
					'label' => __( 'Tracking URL per carrier', 'coalition-google-ucp' ),
					'type'  => 'textarea',
					'help'  => __( 'Google requires tracking_number and tracking_url on shipped events. One carrier per line: "Carrier | https://...{tracking_number}...". Used when the order has a tracking number but no tracking link: the link from WooCommerce Shipment Tracking (custom link, or the provider link it builds) comes first. Carrier names match the Shipment Tracking provider, ignoring case, spaces and dashes. HTTPS only.', 'coalition-google-ucp' ),
					'ref'   => $docs . 'guides/overview/order-lifecycle',
				],
			],
			'cucp_feed'     => [
				'feed_enabled'         => [
					'label'    => __( 'Feed', 'coalition-google-ucp' ),
					'type'     => 'checkbox',
					'checkbox' => __( 'Generate the supplementary feed', 'coalition-google-ucp' ),
					'help'     => __( 'Marks each product and variation as eligible or not for Google checkout with native_commerce(checkout_eligibility), keyed by the item ids of the Products tab. Without it no product is eligible. Google replaces the whole native_commerce group on every upload, so each row always carries both checkout_eligibility and cart_eligibility.', 'coalition-google-ucp' ),
					'ref'      => $docs . 'guides/overview/merchant-center',
				],
				'feed_format'          => [
					'label'   => __( 'Format', 'coalition-google-ucp' ),
					'type'    => 'select',
					'options' => [
						'tsv' => 'TSV',
						'xml' => 'XML',
					],
				],
				'feed_variant_options' => [
					'label'    => __( 'variant_option', 'coalition-google-ucp' ),
					'type'     => 'checkbox',
					'checkbox' => __( 'Send variant_option for variations (recommended with item_group_id from your main feed)', 'coalition-google-ucp' ),
					'ref'      => 'https://support.google.com/merchants/answer/17251586',
				],
				'feed_item_group'      => [
					'label'    => __( 'item_group_id / item_group_title', 'coalition-google-ucp' ),
					'type'     => 'checkbox',
					'checkbox' => __( 'Send item_group_id and item_group_title for variations', 'coalition-google-ucp' ),
					'help'     => __( 'item_group_id is the variable product\'s id in the item-id format of the Products tab (e.g. woocommerce_gpf_12); item_group_title is its name. Values here override your main feed: if the main feed uses another group id, change it with the cucp_feed_item_group_id filter or switch this off.', 'coalition-google-ucp' ),
					'ref'      => 'https://support.google.com/merchants/answer/17085146',
				],
				'feed_cart_eligibility' => [
					'label'   => __( 'cart_eligibility', 'coalition-google-ucp' ),
					'type'    => 'select',
					'options' => [
						'true'     => __( 'true for every item (Google\'s default)', 'coalition-google-ucp' ),
						'checkout' => __( 'Same as checkout_eligibility', 'coalition-google-ucp' ),
						'false'    => __( 'false for every item (opt out of cart transfer)', 'coalition-google-ucp' ),
					],
					'help'    => __( 'Cart transfer on Google surfaces. Sent on every row because the native_commerce group is replaced as a whole; a value set in your main feed would otherwise be erased.', 'coalition-google-ucp' ),
					'ref'     => 'https://developers.google.com/merchant/ucp/guides/overview/merchant-center',
				],
				'feed_price'           => [
					'label'    => __( 'Prices', 'coalition-google-ucp' ),
					'type'     => 'checkbox',
					'checkbox' => __( 'Send price, sale_price and availability (only if your main feed does not send fresh prices; values here override it)', 'coalition-google-ucp' ),
				],
				'feed_interval_hours'  => [
					'label' => __( 'Rebuild every (hours)', 'coalition-google-ucp' ),
					'type'  => 'number',
					'min'   => 1,
					'max'   => 168,
					'help'  => __( 'Merchant Center fetches once a day by default; set its fetch time after a rebuild.', 'coalition-google-ucp' ),
				],
			],
			'cucp_logs'     => [
				'debug_logging'      => [
					'label'    => __( 'Debug logging', 'coalition-google-ucp' ),
					'type'     => 'checkbox',
					'checkbox' => __( 'Write debug entries to the WooCommerce log (source coalition-google-ucp)', 'coalition-google-ucp' ),
					'help'     => __( 'Log entries never contain names, emails, phone numbers, addresses, payment tokens or keys: they are masked before writing. View them under WooCommerce > Status > Logs.', 'coalition-google-ucp' ),
				],
				'log_retention_days' => [
					'label' => __( 'Data retention (days)', 'coalition-google-ucp' ),
					'type'  => 'number',
					'min'   => Retention::MIN_DAYS,
					'max'   => Retention::MAX_DAYS,
					'help'  => __( 'Webhook delivery logs and expired checkout sessions older than this are deleted daily (default 30). Orders are not affected. The WooCommerce log files follow WooCommerce\'s own retention (WooCommerce > Status > Logs > Settings).', 'coalition-google-ucp' ),
				],
			],
		];

		/**
		 * Filter the settings field definitions (internal: the staging/ add-on adds its fields).
		 *
		 * @param array $fields Field definitions per option group.
		 */
		return (array) apply_filters( 'cucp_settings_fields', $fields );
	}

	/**
	 * Register one option group per settings tab, with sections and fields.
	 */
	public function register_settings(): void {
		foreach ( self::TAB_GROUPS as $group ) {
			register_setting(
				$group,
				$group,
				[
					'type'              => 'array',
					'default'           => Options::group_defaults( $group ),
					'sanitize_callback' => fn( $input ) => $this->sanitize( $group, $input ),
					'show_in_rest'      => false,
				]
			);
			add_filter( 'option_page_capability_' . $group, static fn() => 'manage_woocommerce' );
		}

		// Rebuild the feed when its settings or the item ids change.
		add_action( 'update_option_cucp_feed', [ $this, 'after_feed_settings_saved' ] );
		add_action( 'add_option_cucp_feed', [ $this, 'after_feed_settings_saved' ] );
		add_action( 'update_option_cucp_products', [ $this, 'after_product_settings_saved' ] );
		// Fulfillment on/off changes which products are eligible.
		add_action( 'update_option_cucp_capabilities', [ $this, 'after_product_settings_saved' ] );
		add_action( 'add_option_cucp_capabilities', [ $this, 'after_product_settings_saved' ] );
	}

	/**
	 * Whether this request saves a group from a form: a tab form (save_tab()) or options.php
	 * (notices only then).
	 *
	 * @param string $group Option group.
	 * @return bool
	 */
	private static function is_saving( string $group ): bool {
		if ( in_array( $group, self::$saving_groups, true ) ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php verified the nonce.
		return isset( $_POST['option_page'] ) && sanitize_key( wp_unslash( $_POST['option_page'] ) ) === $group;
	}

	/**
	 * Notice text: Production without a Google Pay merchant ID.
	 *
	 * @return string
	 */
	private static function missing_merchant_id_text(): string {
		return __( 'The Google Pay merchant ID is missing (Setup tab). Google Pay requires it in the PRODUCTION environment: buyers cannot pay until it is set.', 'coalition-google-ucp' );
	}

	/**
	 * Add an admin notice, only while the group is being saved from its form.
	 *
	 * @param string $group Option group.
	 * @param string $code  Code.
	 * @param string $text  Text.
	 * @param string $type  error|warning|updated.
	 */
	public static function notice( string $group, string $code, string $text, string $type ): void {
		if ( ! self::is_saving( $group ) || ! function_exists( 'add_settings_error' ) ) {
			return;
		}
		// One tab form saves several groups: the same notice is shown once.
		if ( in_array( $code, wp_list_pluck( get_settings_errors( 'cucp_messages' ), 'code' ), true ) ) {
			return;
		}
		add_settings_error( 'cucp_messages', $code, $text, $type );
	}

	/**
	 * Whether a field was submitted: its key is in the input, or the form's present marker
	 * names it (an unticked checkbox or an empty multi-select posts no value of its own).
	 *
	 * @param string $key   Field key.
	 * @param array  $input Submitted values.
	 * @return bool
	 */
	private static function was_submitted( string $key, array $input ): bool {
		if ( array_key_exists( $key, $input ) ) {
			return true;
		}
		$present = $input[ self::PRESENT_KEY ] ?? [];
		return is_array( $present ) && in_array( $key, array_map( 'strval', $present ), true );
	}

	/**
	 * Sanitize callback of every group: known keys only, by field type, then group rules.
	 *
	 * Only submitted fields change (see was_submitted()). A field that was not submitted keeps
	 * its stored value; one that was never stored stays unstored, so readers keep its default.
	 *
	 * @param string $group Option group.
	 * @param mixed  $input Submitted (or programmatically saved) values.
	 * @return array
	 */
	public function sanitize( string $group, $input ): array {
		$input    = is_array( $input ) ? $input : [];
		$current  = get_option( $group, [] );
		$current  = is_array( $current ) ? $current : [];
		$defaults = Options::group_defaults( $group );
		$clean    = [];
		$unstored = [];

		foreach ( self::fields()[ $group ] ?? [] as $key => $field ) {
			if ( empty( $field['readonly'] ) && ! self::was_submitted( $key, $input ) ) {
				// Not on the form: keep what is stored. The group rules below still see a value.
				if ( array_key_exists( $key, $current ) ) {
					$clean[ $key ] = $current[ $key ];
				} else {
					$clean[ $key ] = $defaults[ $key ] ?? '';
					$unstored[]    = $key;
				}
				continue;
			}
			$value = $input[ $key ] ?? null;
			switch ( $field['type'] ) {
				case 'checkbox':
					$clean[ $key ] = ! empty( $value ) && 'no' !== $value ? 'yes' : 'no';
					break;
				case 'number':
					$number        = null === $value || '' === $value ? (int) ( $current[ $key ] ?? $defaults[ $key ] ) : (int) $value;
					$clean[ $key ] = max( (int) $field['min'], min( (int) $field['max'], $number ) );
					break;
				case 'select':
					$value         = sanitize_key( (string) $value );
					$clean[ $key ] = array_key_exists( $value, $field['options'] ) ? $value : (string) ( $current[ $key ] ?? $defaults[ $key ] );
					break;
				case 'url':
					$clean[ $key ] = esc_url_raw( trim( (string) $value ) );
					break;
				case 'textarea':
					$clean[ $key ] = null === $value ? (string) ( $current[ $key ] ?? $defaults[ $key ] ) : sanitize_textarea_field( (string) $value );
					break;
				case 'product_types':
					$types         = array_map( 'sanitize_key', array_map( 'strval', (array) $value ) );
					$clean[ $key ] = array_values( array_intersect( $types, array_keys( Eligibility::known_types() ) ) );
					break;
				case 'product_categories':
					$clean[ $key ] = array_values( array_filter( array_map( 'absint', (array) $value ) ) );
					break;
				case 'exclusion_rules':
					$clean[ $key ] = self::sanitize_exclusion_rules( $value );
					break;
				case 'countries':
					$codes         = array_map( 'strtoupper', array_map( 'sanitize_key', array_map( 'strval', (array) $value ) ) );
					$clean[ $key ] = array_values( array_intersect( $codes, array_keys( WC()->countries->get_countries() ) ) );
					break;
				case 'events':
					$events        = array_map( 'sanitize_key', array_map( 'strval', (array) $value ) );
					$clean[ $key ] = array_values( array_intersect( OrderWebhooks::OPTIONAL_EVENTS, $events ) );
					break;
				default:
					$clean[ $key ] = ! empty( $field['readonly'] ) ? (string) ( $defaults[ $key ] ?? '' ) : sanitize_text_field( (string) $value );
			}
		}

		switch ( $group ) {
			case 'cucp_general':
				$clean = $this->sanitize_general( $clean, $current );
				break;
			case 'cucp_products':
				$clean = $this->sanitize_products( $clean, $current );
				break;
			case 'cucp_capabilities':
				if ( 'no' === $clean['cap_order'] ) {
					self::notice( $group, 'cucp_order_off', __( 'Order webhooks are off. Google requires order updates after checkout; turn them back on before going live.', 'coalition-google-ucp' ), 'warning' );
				}
				break;
			case 'cucp_payments':
				if ( '' === trim( (string) $clean['gpay_merchant_id'] ) && Environment::is_production() ) {
					self::notice( $group, 'cucp_missing_gpay_merchant', self::missing_merchant_id_text(), 'warning' );
				}
				break;
			case 'cucp_webhooks':
				// HTTPS only. esc_url_raw() drops "{" and "}", so the placeholder is encoded around it.
				// Only when submitted: a stored URL that is not on the form is kept as it is.
				if ( self::was_submitted( 'webhook_url', $input ) ) {
					$raw                  = str_replace( [ '{partner_id}', '%7Bpartner_id%7D', '%7bpartner_id%7d' ], '%7Bpartner_id%7D', trim( (string) ( $input['webhook_url'] ?? '' ) ) );
					$clean['webhook_url'] = str_replace( '%7Bpartner_id%7D', '{partner_id}', esc_url_raw( $raw, [ 'https' ] ) );
					if ( '' !== trim( (string) ( $input['webhook_url'] ?? '' ) ) && '' === $clean['webhook_url'] ) {
						self::notice( $group, 'cucp_webhook_https', __( 'The webhook URL must use HTTPS. Google\'s endpoint is used.', 'coalition-google-ucp' ), 'error' );
					}
				}
				// Keep only well-formed "Carrier | https://...{tracking_number}..." lines.
				[ $templates, $dropped ]         = OrderWebhooks::parse_tracking_templates( (string) $clean['tracking_url_templates'] );
				$clean['tracking_url_templates'] = implode( "\n", array_map( static fn( $t ) => $t['carrier'] . ' | ' . $t['url'], $templates ) );
				if ( $dropped > 0 ) {
					/* translators: %d: number of lines. */
					self::notice( $group, 'cucp_tracking_templates', sprintf( __( '%d tracking URL line(s) were ignored: each line needs a carrier, "|", and an HTTPS URL containing {tracking_number}.', 'coalition-google-ucp' ), $dropped ), 'error' );
				}
				break;
		}

		// Stored keys of this group without a field here (e.g. sandbox_mode when staging/ is not
		// loaded) are kept as they are: never changed, never read by core.
		foreach ( array_keys( $defaults ) as $key ) {
			if ( ! array_key_exists( $key, $clean ) && array_key_exists( $key, $current ) ) {
				$clean[ $key ] = $current[ $key ];
			}
		}

		// Fields that were neither submitted nor stored stay unstored (their default applies).
		foreach ( $unstored as $key ) {
			unset( $clean[ $key ] );
		}

		/**
		 * Filter the sanitized values of a settings tab.
		 *
		 * @param array  $clean Sanitized values.
		 * @param string $group Option group (cucp_general, cucp_products, ...).
		 * @param array  $input Submitted values.
		 */
		return (array) apply_filters( 'cucp_sanitize_settings', $clean, $group, $input );
	}

	/**
	 * Setup tab rules: an environment must be chosen and match the Stripe mode (else the stored
	 * one is kept); Production runs pre-flight checks.
	 *
	 * @param array $clean   Sanitized values.
	 * @param array $current Stored values.
	 * @return array
	 */
	private function sanitize_general( array $clean, array $current ): array {
		$clean['agent_profile_hosts'] = implode( ', ', AgentProfile::parse_hosts( (string) $clean['agent_profile_hosts'] ) );
		$previous                     = (string) ( $current['environment'] ?? '' );
		if ( '' === $clean['environment'] ) {
			self::notice( 'cucp_general', 'cucp_environment_required', __( 'Choose an environment (Sandbox or Production). The UCP endpoints stay off until you do.', 'coalition-google-ucp' ), 'error' );
		} elseif ( Environment::mismatch( $clean['environment'] ) ) {
			self::notice( 'cucp_general', 'cucp_environment_mismatch', Environment::mismatch_message( $clean['environment'] ) . ' ' . __( 'The environment was not changed.', 'coalition-google-ucp' ), 'error' );
			$clean['environment'] = $previous;
		}
		if ( ! Environment::https_ok() ) {
			self::notice( 'cucp_general', 'cucp_no_ssl', __( 'The site is not using HTTPS. UCP requests are rejected except on localhost.', 'coalition-google-ucp' ), 'error' );
		}
		if ( 'production' !== $clean['environment'] ) {
			return $clean;
		}
		if ( '' === trim( (string) Options::get( 'gpay_merchant_id', '' ) ) ) {
			self::notice( 'cucp_general', 'cucp_missing_gpay_merchant', self::missing_merchant_id_text(), 'warning' );
		}
		if ( '' === $clean['partner_id'] ) {
			self::notice( 'cucp_general', 'cucp_missing_partner', __( 'The Merchant Center account ID is missing; order webhooks cannot be sent.', 'coalition-google-ucp' ), 'warning' );
		}
		return $clean;
	}

	/**
	 * Products tab rules: a valid id format (else the previous one is kept).
	 *
	 * @param array $clean   Sanitized values.
	 * @param array $current Stored values.
	 * @return array
	 */
	private function sanitize_products( array $clean, array $current ): array {
		$format = trim( (string) $clean['item_id_format'] );
		if ( '' === $format ) {
			$format = ProductIds::DEFAULT_FORMAT;
		}
		if ( ! ProductIds::is_valid_format( $format ) ) {
			self::notice( 'cucp_products', 'cucp_bad_format', __( 'The item ID format must contain {id} or {sku}. The previous format was kept.', 'coalition-google-ucp' ), 'error' );
			$format = (string) ( $current['item_id_format'] ?? ProductIds::DEFAULT_FORMAT );
		}
		$clean['item_id_format']    = $format;
		$clean['custom_meta_field'] = sanitize_key( (string) $clean['custom_meta_field'] );
		if ( 'custom_meta' === $clean['product_id_mapping'] && '' === $clean['custom_meta_field'] ) {
			self::notice( 'cucp_products', 'cucp_no_meta', __( 'Custom meta mode needs a meta key; the ID format is used until one is set.', 'coalition-google-ucp' ), 'warning' );
		}
		return $clean;
	}

	/**
	 * Feed settings saved: (re)schedule and rebuild.
	 */
	public function after_feed_settings_saved(): void {
		SupplementaryFeed::reschedule();
		$this->start_feed_build();
	}

	/**
	 * Item ids or eligibility changed: rebuild the feed so it uses the same ids.
	 */
	public function after_product_settings_saved(): void {
		$this->start_feed_build();
	}

	/**
	 * Render one field. A hidden field renders nothing (not even its present marker), so saving
	 * keeps its stored value.
	 *
	 * @param array $args group, key, field.
	 */
	public function render_field( array $args ): void {
		$group = (string) $args['group'];
		$key   = (string) $args['key'];
		$field = (array) $args['field'];
		if ( ! empty( $field['hidden'] ) ) {
			return;
		}
		$id    = $group . '_' . $key;
		$name  = $group . '[' . $key . ']';
		$value = Options::get( $key, Options::group_defaults( $group )[ $key ] ?? '' );

		// Present marker: this field is on the form, so saving it empty (unticked) means off.
		echo '<input type="hidden" name="' . esc_attr( $group . '[' . self::PRESENT_KEY . '][]' ) . '" value="' . esc_attr( $key ) . '" />';

		switch ( $field['type'] ) {
			case 'select':
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
				foreach ( $field['options'] as $option => $label ) {
					echo '<option value="' . esc_attr( (string) $option ) . '"' . selected( (string) $value, (string) $option, false ) . '>' . esc_html( (string) $label ) . '</option>';
				}
				echo '</select>';
				break;
			case 'checkbox':
				echo '<label><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="yes"' . checked( 'yes', (string) $value, false ) . ' /> ' . esc_html( (string) ( $field['checkbox'] ?? '' ) ) . '</label>';
				break;
			case 'textarea':
				echo '<textarea class="large-text code" rows="5" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">' . esc_textarea( (string) $value ) . '</textarea>';
				break;
			case 'number':
				echo '<input type="number" class="small-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" min="' . esc_attr( (string) $field['min'] ) . '" max="' . esc_attr( (string) $field['max'] ) . '" value="' . esc_attr( (string) $value ) . '" />';
				break;
			case 'product_types':
				echo '<fieldset>';
				foreach ( Eligibility::known_types() as $type => $label ) {
					if ( 'variable' === $type ) {
						continue;
					}
					echo '<label style="display: inline-block; min-width: 220px;"><input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( (string) $type ) . '"' . checked( in_array( (string) $type, (array) $value, true ), true, false ) . ' /> ' . esc_html( (string) $label ) . ' <code>' . esc_html( (string) $type ) . '</code></label>';
				}
				echo '</fieldset>';
				break;
			case 'product_categories':
				$terms = get_terms(
					[
						'taxonomy'   => 'product_cat',
						'hide_empty' => false,
					]
				);
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '[]" multiple size="8" style="min-width: 320px;">';
				foreach ( is_array( $terms ) ? $terms : [] as $term ) {
					echo '<option value="' . esc_attr( (string) $term->term_id ) . '"' . selected( in_array( (int) $term->term_id, array_map( 'intval', (array) $value ), true ), true, false ) . '>' . esc_html( $term->name ) . '</option>';
				}
				echo '</select>';
				break;
			case 'countries':
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '[]" multiple size="8" style="min-width: 320px;">';
				foreach ( WC()->countries->get_countries() as $code => $country ) {
					echo '<option value="' . esc_attr( (string) $code ) . '"' . selected( in_array( (string) $code, array_map( 'strval', (array) $value ), true ), true, false ) . '>' . esc_html( (string) $country ) . '</option>';
				}
				echo '</select>';
				break;
			case 'events':
				$labels = [
					'order_created' => __( 'Order created', 'coalition-google-ucp' ),
					'shipped'       => __( 'Shipped', 'coalition-google-ucp' ),
					'delivered'     => __( 'Delivered', 'coalition-google-ucp' ),
					'cancellation'  => __( 'Canceled', 'coalition-google-ucp' ),
					'refund'        => __( 'Refund', 'coalition-google-ucp' ),
					'return'        => __( 'Return', 'coalition-google-ucp' ),
					'dispute'       => __( 'Dispute', 'coalition-google-ucp' ),
				];
				echo '<fieldset>';
				foreach ( OrderWebhooks::MANDATORY_EVENTS as $event ) {
					echo '<label style="display: inline-block; min-width: 160px;"><input type="checkbox" checked disabled /> ' . esc_html( $labels[ $event ] ) . ' <em>(' . esc_html__( 'required', 'coalition-google-ucp' ) . ')</em></label>';
				}
				echo '<br />';
				foreach ( OrderWebhooks::OPTIONAL_EVENTS as $event ) {
					echo '<label style="display: inline-block; min-width: 160px;"><input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( $event ) . '"' . checked( in_array( $event, (array) $value, true ), true, false ) . ' /> ' . esc_html( $labels[ $event ] ) . '</label>';
				}
				echo '</fieldset>';
				break;
			default:
				$type     = 'url' === $field['type'] ? 'url' : 'text';
				$class    = (string) ( $field['class'] ?? ( 'url' === $type ? 'large-text' : 'regular-text' ) );
				$readonly = ! empty( $field['readonly'] ) ? ' readonly' : '';
				echo '<input type="' . esc_attr( $type ) . '" class="' . esc_attr( $class ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" placeholder="' . esc_attr( (string) ( $field['placeholder'] ?? '' ) ) . '"' . esc_attr( $readonly ) . ' />';
		}

		if ( ! empty( $field['help'] ) || ! empty( $field['ref'] ) ) {
			echo '<p class="description">' . esc_html( (string) ( $field['help'] ?? '' ) );
			if ( ! empty( $field['ref'] ) ) {
				echo ' <a href="' . esc_url( (string) $field['ref'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Reference', 'coalition-google-ucp' ) . '</a>';
			}
			echo '</p>';
		}
	}

	/**
	 * Error on every admin screen while no environment is chosen or it conflicts with Stripe.
	 */
	public function render_environment_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$environment = Environment::current();
		if ( '' === $environment ) {
			$text = __( 'Choose Sandbox or Production on the Setup tab. Until then the UCP endpoints answer 503.', 'coalition-google-ucp' );
		} elseif ( Environment::mismatch() ) {
			$text = Environment::mismatch_message( $environment ) . ' ' . __( 'Until then the UCP endpoints answer 503.', 'coalition-google-ucp' );
		} else {
			return;
		}
		?>
		<div class="notice notice-error">
			<p><strong><?php esc_html_e( 'Google UCP is not ready.', 'coalition-google-ucp' ); ?></strong>
			<?php echo esc_html( $text ); ?>
			<a href="<?php echo esc_url( self::tab_url( 'setup' ) ); ?>"><?php esc_html_e( 'Setup', 'coalition-google-ucp' ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * Register submenu under WooCommerce menu.
	 */
	public function register_admin_menu(): void {
		$hook = add_submenu_page(
			'woocommerce',
			__( 'Google UCP Settings', 'coalition-google-ucp' ),
			__( 'Google UCP', 'coalition-google-ucp' ),
			'manage_woocommerce',
			self::MENU_SLUG,
			[ $this, 'render_page' ]
		);
		if ( is_string( $hook ) && '' !== $hook ) {
			add_action( 'load-' . $hook, [ $this, 'maybe_redirect_legacy_tab' ] );
		}
	}

	/**
	 * Old tab URLs (?tab=general, ?tab=payments, ...) open the tab that holds those settings now.
	 */
	public function maybe_redirect_legacy_tab(): void {
		$target = self::legacy_redirect_url();
		if ( null !== $target ) {
			wp_safe_redirect( $target );
			exit;
		}
	}

	/**
	 * Where an old tab URL of this request redirects to (null when it is not one). GET only, so a
	 * form posted to an old URL is still handled; only the log search is carried over.
	 *
	 * @return string|null
	 */
	public static function legacy_redirect_url(): ?string {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- navigation only.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		if ( 'GET' !== $method || ! isset( Layout::LEGACY_TABS[ $tab ] ) ) {
			return null;
		}
		$url = self::tab_url( Layout::LEGACY_TABS[ $tab ] );
		if ( isset( $_GET['cucp_search'] ) && '' !== $_GET['cucp_search'] ) {
			$url = add_query_arg( 'cucp_search', rawurlencode( sanitize_text_field( wp_unslash( $_GET['cucp_search'] ) ) ), $url );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return $url;
	}

	/**
	 * Save a tab form (admin-post.php): capability, nonce, then save_tab(), then back to the
	 * tab with the save notices, as options.php does.
	 */
	public function handle_save_tab(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage these settings.', 'coalition-google-ucp' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce of this tab is checked below.
		$tab = isset( $_POST['cucp_tab'] ) ? sanitize_key( wp_unslash( $_POST['cucp_tab'] ) ) : '';
		if ( ! isset( Layout::TAB_SAVE_GROUPS[ $tab ] ) ) {
			wp_die( esc_html__( 'Unknown settings tab.', 'coalition-google-ucp' ), 400 );
		}
		check_admin_referer( self::SAVE_ACTION . '_' . $tab );

		// Each group's values are sanitized by its Settings API sanitize callback (sanitize()).
		$this->save_tab( $tab, (array) wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( ! count( get_settings_errors() ) ) {
			add_settings_error( 'general', 'settings_updated', __( 'Settings saved.', 'coalition-google-ucp' ), 'success' );
		}
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		$back = wp_get_referer();
		wp_safe_redirect( add_query_arg( 'settings-updated', 'true', false !== $back ? $back : self::tab_url( $tab ) ) );
		exit;
	}

	/**
	 * Save the option groups of a tab from posted values: each group separately, in
	 * Layout::TAB_SAVE_GROUPS order, through update_option() (so its sanitize callback runs:
	 * only submitted fields change, the present markers apply). Groups not posted are left
	 * alone.
	 *
	 * @param string $tab  Tab slug.
	 * @param array  $post Posted values (unslashed): group => values.
	 * @return string[] The groups saved.
	 */
	public function save_tab( string $tab, array $post ): array {
		if ( ! isset( get_registered_settings()['cucp_general'] ) ) {
			$this->register_settings();
		}
		$saved               = [];
		self::$saving_groups = Layout::TAB_SAVE_GROUPS[ $tab ] ?? [];
		try {
			foreach ( self::$saving_groups as $group ) {
				if ( isset( $post[ $group ] ) && is_array( $post[ $group ] ) ) {
					update_option( $group, $post[ $group ] );
					$saved[] = $group;
				}
			}
		} finally {
			self::$saving_groups = [];
		}
		return $saved;
	}

	/**
	 * Handle the one-off admin actions (secrets, key rotation, feed). Settings are saved by
	 * options.php through the Settings API.
	 */
	public function handle_form_actions(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// Overview: Merchant Center checklist (manual items).
		MerchantCenterChecklist::handle_post();

		// Supplementary feed: generate now / new secret URL.
		if ( isset( $_POST['cucp_feed_action'] ) ) {
			check_admin_referer( 'cucp_feed_action', 'cucp_feed_nonce' );
			if ( 'rotate' === sanitize_key( wp_unslash( $_POST['cucp_feed_action'] ) ) ) {
				SupplementaryFeed::rotate_token();
				add_settings_error( 'cucp_messages', 'cucp_feed_rotated', __( 'New feed URL created. Update the fetch URL in Merchant Center; the old URL no longer works.', 'coalition-google-ucp' ), 'warning' );
			}
			$this->start_feed_build();
			add_settings_error( 'cucp_messages', 'cucp_feed_build', __( 'Feed generation started (runs in the background through Action Scheduler).', 'coalition-google-ucp' ), 'updated' );
		}

		// Generate / rotate the inbound API key. The key is shown once, then only its hash is kept.
		if ( isset( $_POST['cucp_generate_api_key'] ) && check_admin_referer( 'cucp_security_action', 'cucp_security_nonce' ) ) {
			if ( Secrets::api_key_from_constant() ) {
				add_settings_error( 'cucp_messages', 'cucp_key_constant', __( 'The API key is defined in wp-config.php (CUCP_API_KEY). Change it there.', 'coalition-google-ucp' ), 'error' );
			} else {
				$this->new_api_key = Secrets::rotate_api_key();
				add_settings_error( 'cucp_messages', 'cucp_key_generated', __( 'New API key generated. Copy it now: it will not be shown again. The previous key stops working immediately.', 'coalition-google-ucp' ), 'updated' );
			}
		}

		// OAuth 2.0 client (Setup tab): the secret is shown once, then only its hash is kept.
		if ( isset( $_POST['cucp_oauth_action'] ) ) {
			check_admin_referer( 'cucp_oauth_action', 'cucp_oauth_nonce' );
			if ( OAuth::client_from_constants() ) {
				add_settings_error( 'cucp_messages', 'cucp_oauth_constant', __( 'The OAuth client is defined in wp-config.php (CUCP_OAUTH_CLIENT_ID, CUCP_OAUTH_CLIENT_SECRET). Change it there.', 'coalition-google-ucp' ), 'error' );
			} elseif ( 'remove' === sanitize_key( wp_unslash( $_POST['cucp_oauth_action'] ) ) ) {
				OAuth::remove_client();
				add_settings_error( 'cucp_messages', 'cucp_oauth_removed', __( 'OAuth client removed. Its access tokens no longer work.', 'coalition-google-ucp' ), 'updated' );
			} else {
				$this->new_oauth_client = OAuth::rotate_client();
				add_settings_error( 'cucp_messages', 'cucp_oauth_generated', __( 'New OAuth client secret generated. Copy it now: it will not be shown again. The previous secret and all access tokens stop working immediately.', 'coalition-google-ucp' ), 'updated' );
			}
		}

		// Google order-webhook API key (Orders & logs tab): stored encrypted, never shown again.
		if ( isset( $_POST['cucp_save_webhook_key'] ) ) {
			check_admin_referer( 'cucp_webhook_key_action', 'cucp_webhook_key_nonce' );
			$webhook_key = sanitize_text_field( wp_unslash( $_POST['cucp_webhook_api_key'] ?? '' ) );
			if ( '' === $webhook_key ) {
				Secrets::update(
					[
						'webhook_api_key'       => '',
						'webhook_api_key_last4' => '',
					]
				);
				add_settings_error( 'cucp_messages', 'cucp_webhook_key', __( 'Google webhook API key removed.', 'coalition-google-ucp' ), 'updated' );
			} else {
				Secrets::update(
					[
						'webhook_api_key'       => Secrets::encrypt( $webhook_key ),
						'webhook_api_key_last4' => substr( $webhook_key, -4 ),
					]
				);
				add_settings_error( 'cucp_messages', 'cucp_webhook_key', __( 'Google webhook API key saved (encrypted).', 'coalition-google-ucp' ), 'updated' );
			}
		}

		// Signing key rotation.
		if ( isset( $_POST['cucp_rotate_keys'] ) && check_admin_referer( 'cucp_rotate_keys_action', 'cucp_rotate_keys_nonce' ) ) {
			if ( Auth::generate_and_save_keypair() ) {
				add_settings_error( 'cucp_messages', 'cucp_rotated', __( 'New ES256 signing key created. The previous key stays published for 7 days.', 'coalition-google-ucp' ), 'updated' );
			} else {
				add_settings_error( 'cucp_messages', 'cucp_rotate_failed', __( 'Failed to rotate keys. Please check OpenSSL support on your server.', 'coalition-google-ucp' ), 'error' );
			}
		}
	}

	/**
	 * Active tab from the URL (older tab names are mapped).
	 *
	 * @return string
	 */
	private static function active_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		$tab = Layout::current_tab( $tab );
		return array_key_exists( $tab, self::tabs() ) ? $tab : 'overview';
	}

	/**
	 * Render the admin page.
	 */
	public function render_page(): void {
		$active_tab = self::active_tab();
		$is_prod    = Environment::is_production();
		$env_label  = '' === Environment::current() ? __( 'Environment not set', 'coalition-google-ucp' ) : ( $is_prod ? __( 'Production', 'coalition-google-ucp' ) : __( 'Sandbox', 'coalition-google-ucp' ) );
		?>
		<div class="wrap cucp-admin-wrap">
			<h1 style="display: flex; align-items: center; gap: 10px;">
				<?php esc_html_e( 'Google Universal Commerce Protocol (UCP)', 'coalition-google-ucp' ); ?>
				<span style="background: <?php echo esc_attr( '' === Environment::current() ? '#dc3232' : ( $is_prod ? '#46b450' : '#dba617' ) ); ?>; color: #fff; padding: 3px 10px; border-radius: 4px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;">
					<?php echo esc_html( $env_label ); ?>
				</span>
			</h1>

			<?php settings_errors(); ?>

			<?php
			/**
			 * Above the tabs (internal: the staging/ add-on prints its "Preview production view"
			 * toggle here).
			 *
			 * @param string $active_tab Active tab slug.
			 */
			do_action( 'cucp_admin_before_tabs', $active_tab );
			?>

			<nav class="nav-tab-wrapper">
				<?php foreach ( self::tabs() as $tab => $label ) : ?>
					<a href="<?php echo esc_url( self::tab_url( $tab ) ); ?>" class="nav-tab <?php echo $tab === $active_tab ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<div class="tab-content" style="margin-top: 20px;">
				<?php
				$method = 'render_' . $active_tab . '_tab';
				if ( method_exists( $this, $method ) ) {
					$this->{$method}();
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * A tab's settings form: its core sections, then its Advanced sections collapsed (still in
	 * the form, so saving keeps them). Posts to admin-post.php (handle_save_tab()).
	 *
	 * @param string $tab Tab slug.
	 */
	private function render_tab_form( string $tab ): void {
		$sections = Layout::sections( $tab );
		$core     = array_filter( $sections, static fn( $section ) => ! $section['advanced'] );
		$advanced = array_filter( $sections, static fn( $section ) => $section['advanced'] );
		$count    = 0;
		foreach ( $advanced as $section ) {
			$count += count( $this->visible_fields( $section ) );
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cucp-settings-form">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>" />
			<input type="hidden" name="cucp_tab" value="<?php echo esc_attr( $tab ); ?>" />
			<?php wp_nonce_field( self::SAVE_ACTION . '_' . $tab ); ?>
			<?php
			foreach ( $core as $section ) {
				$this->render_section( $section, 'h2' );
			}
			?>
			<?php if ( [] !== $advanced ) : ?>
				<details class="cucp-advanced" id="<?php echo esc_attr( 'cucp-advanced-' . $tab ); ?>" style="margin: 24px 0 8px; max-width: 1100px; padding: 0 16px; background: #fff; border: 1px solid #c3c4c7;">
					<summary style="cursor: pointer; padding: 12px 0; font-size: 14px;">
						<strong><?php esc_html_e( 'Advanced', 'coalition-google-ucp' ); ?></strong>
						<span class="description">
							<?php
							/* translators: %d: number of settings. */
							echo esc_html( sprintf( _n( '%d setting; the defaults suit most stores.', '%d settings; the defaults suit most stores.', $count, 'coalition-google-ucp' ), $count ) );
							?>
						</span>
					</summary>
					<?php
					foreach ( $advanced as $section ) {
						$this->render_section( $section, 'h3' );
					}
					?>
				</details>
			<?php endif; ?>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Fields of a section that are shown: staging-only fields only while staging items are shown,
	 * and never a hidden field (a field that is not shown is not posted, so saving keeps its
	 * stored value).
	 *
	 * @param array $section Section (Layout::sections()).
	 * @return array<int, array{0: string, 1: string, 2: array}> [group, key, field definition].
	 */
	private function visible_fields( array $section ): array {
		$fields  = self::fields();
		$visible = [];
		foreach ( $section['fields'] as [ $group, $key ] ) {
			$field = $fields[ $group ][ $key ] ?? null;
			if ( ! is_array( $field ) || ! empty( $field['hidden'] ) || ( ! empty( $field['staging'] ) && ! self::shows_staging_items() ) ) {
				continue;
			}
			$visible[] = [ $group, $key, $field ];
		}
		return $visible;
	}

	/**
	 * One section of a tab form: heading, its read-only block, its fields.
	 *
	 * @param array  $section Section (Layout::sections()).
	 * @param string $heading h2 or h3.
	 */
	private function render_section( array $section, string $heading ): void {
		$fields = $this->visible_fields( $section );
		if ( [] === $fields && empty( $section['block'] ) ) {
			return;
		}
		$tag = 'h3' === $heading ? 'h3' : 'h2';
		echo '<' . esc_attr( $tag ) . ' id="' . esc_attr( 'cucp-section-' . $section['id'] ) . '">' . esc_html( (string) $section['title'] ) . '</' . esc_attr( $tag ) . '>';
		if ( ! empty( $section['block'] ) ) {
			$this->render_block( (string) $section['block'] );
		}
		if ( [] === $fields ) {
			return;
		}
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $fields as [ $group, $key, $field ] ) {
			$label_for = in_array( $field['type'], [ 'checkbox', 'product_types', 'events' ], true ) || ( ! empty( $field['locked'] ) && ! self::shows_staging_items() ) ? '' : $group . '_' . $key;
			echo '<tr><th scope="row">';
			if ( '' === $label_for ) {
				echo esc_html( (string) $field['label'] );
			} else {
				echo '<label for="' . esc_attr( $label_for ) . '">' . esc_html( (string) $field['label'] ) . '</label>';
			}
			echo '</th><td>';
			if ( ! empty( $field['locked'] ) && ! self::shows_staging_items() ) {
				$this->render_locked_field( $group, $key, $field );
			} else {
				$this->render_field(
					[
						'group' => $group,
						'key'   => $key,
						'field' => $field,
					]
				);
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * A switch that the production build keeps on (Order webhooks, decision 3): its status only.
	 * In the production build the form posts "yes", so saving the tab turns it back on if it
	 * was off. The production preview of the staging build posts nothing (view only).
	 *
	 * @param string $group Option group.
	 * @param string $key   Key.
	 * @param array  $field Field definition.
	 */
	private function render_locked_field( string $group, string $key, array $field ): void {
		$on = 'yes' === (string) Options::value( $key );
		if ( 'production' === self::view() ) {
			echo '<input type="hidden" name="' . esc_attr( $group . '[' . self::PRESENT_KEY . '][]' ) . '" value="' . esc_attr( $key ) . '" />';
			echo '<input type="hidden" name="' . esc_attr( $group . '[' . $key . ']' ) . '" value="yes" />';
		}
		echo '<p><strong>' . ( $on ? esc_html__( 'On', 'coalition-google-ucp' ) : esc_html__( 'Off', 'coalition-google-ucp' ) ) . '</strong> ';
		if ( $on ) {
			esc_html_e( 'Always on: Google requires order updates after checkout.', 'coalition-google-ucp' );
		} elseif ( 'production' === self::view() ) {
			esc_html_e( 'Google requires order updates after checkout. Save this tab to turn it back on.', 'coalition-google-ucp' );
		} else {
			esc_html_e( 'Google requires order updates after checkout. The production build keeps it on.', 'coalition-google-ucp' );
		}
		echo '</p>';
		if ( ! empty( $field['ref'] ) ) {
			echo '<p class="description"><a href="' . esc_url( (string) $field['ref'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Reference', 'coalition-google-ucp' ) . '</a></p>';
		}
	}

	/**
	 * A read-only block at the top of a form section.
	 *
	 * @param string $block Block name (Layout::sections()).
	 */
	private function render_block( string $block ): void {
		switch ( $block ) {
			case 'payment_status':
				$this->render_payment_status();
				break;
			case 'capabilities_table':
				$this->render_capabilities_table();
				break;
			case 'webhook_endpoint':
				$this->render_webhook_endpoint();
				break;
			case 'google_rules':
				$this->render_google_rules();
				break;
		}
	}

	/**
	 * Products & feed: one line listing the stored Google ineligible-category rules (the setting is
	 * no longer on the form; stored rules still apply). Nothing when none are stored.
	 */
	private function render_google_rules(): void {
		$line = self::google_rules_summary( Eligibility::exclusion_rules() );
		if ( '' !== $line ) {
			/* translators: %s: rules, e.g. "Used: Clearance (category), Second-hand (tag)". */
			echo '<p class="cucp-google-rules">' . esc_html( sprintf( __( 'Google rules active: %s', 'coalition-google-ucp' ), $line ) ) . '</p>';
		}
	}

	/**
	 * Stored Google ineligible-category rules as text: "Reason: Term (category), Term (tag); ...".
	 * Unknown reasons are skipped (Eligibility ignores them too); a deleted term shows its id.
	 *
	 * @param array $rules Rules (Eligibility::exclusion_rules()).
	 * @return string Empty when no rule applies.
	 */
	public static function google_rules_summary( array $rules ): string {
		$known = Eligibility::exclusion_reasons();
		$parts = [];
		foreach ( $rules as $reason => $rule ) {
			if ( ! isset( $known[ (string) $reason ] ) || ! is_array( $rule ) ) {
				continue;
			}
			$terms = [];
			foreach ( [ 'categories' => [ 'product_cat', __( 'category', 'coalition-google-ucp' ) ], 'tags' => [ 'product_tag', __( 'tag', 'coalition-google-ucp' ) ] ] as $kind => [ $taxonomy, $label ] ) {
				foreach ( array_map( 'intval', (array) ( $rule[ $kind ] ?? [] ) ) as $id ) {
					$term    = get_term( $id, $taxonomy );
					$name    = $term instanceof \WP_Term ? $term->name : '#' . $id;
					$terms[] = $name . ' (' . $label . ')';
				}
			}
			if ( $terms ) {
				$parts[] = $known[ (string) $reason ] . ': ' . implode( ', ', $terms );
			}
		}
		return implode( '; ', $parts );
	}

	/**
	 * The Diagnostics helper (admin only).
	 *
	 * @return Diagnostics|null
	 */
	private function diagnostics(): ?Diagnostics {
		$plugin = Plugin::instance();
		return $plugin->diagnostics instanceof Diagnostics ? $plugin->diagnostics : null;
	}

	/**
	 * Overview: what Google sees and what still needs attention.
	 */
	private function render_overview_tab(): void {
		?>
		<p class="description">
			<?php esc_html_e( 'Google AI Mode and Gemini buy from this store through the Universal Commerce Protocol: they read the profile at /.well-known/ucp, create and complete checkout sessions through the REST API, and receive order updates by webhook. The store stays the merchant of record.', 'coalition-google-ucp' ); ?>
			<a href="<?php echo esc_url( self::GOOGLE_DOCS ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Google: UCP overview', 'coalition-google-ucp' ); ?></a>
		</p>
		<p>
			<a href="<?php echo esc_url( home_url( '/.well-known/ucp' ) ); ?>" target="_blank" rel="noopener noreferrer" class="button"><?php esc_html_e( 'Open /.well-known/ucp', 'coalition-google-ucp' ); ?></a>
		</p>
		<?php
		$problems = OrderWebhooks::delivery_problems();
		if ( $problems['failed'] > 0 || $problems['retrying'] > 0 ) :
			?>
			<div class="notice <?php echo $problems['failed'] > 0 ? 'notice-error' : 'notice-warning'; ?> inline">
				<p>
					<strong><?php esc_html_e( 'Order webhooks to Google are failing.', 'coalition-google-ucp' ); ?></strong>
					<?php
					/* translators: 1: failed events, 2: days, 3: events being retried. */
					echo esc_html( sprintf( __( '%1$d event(s) failed in the last %2$d days; %3$d are being retried.', 'coalition-google-ucp' ), $problems['failed'], OrderWebhooks::ALERT_DAYS, $problems['retrying'] ) );
					?>
					<a href="<?php echo esc_url( self::tab_url( 'orders' ) ); ?>"><?php esc_html_e( 'View webhook logs', 'coalition-google-ucp' ); ?></a>
				</p>
			</div>
		<?php endif; ?>
		<?php
		$charged = PaymentHandler::charged_after_release_orders();
		if ( [] !== $charged ) :
			?>
			<div class="notice notice-error inline">
				<p>
					<strong><?php esc_html_e( 'A buyer may have been charged with no paid order.', 'coalition-google-ucp' ); ?></strong>
					<?php esc_html_e( 'These orders have a Stripe payment that succeeded after their checkout was released, so they were not marked paid. A new attempt for the same checkout links the payment instead of charging again; if none comes, refund it in Stripe and use the order action "payment after release handled" to hide this alert:', 'coalition-google-ucp' ); ?>
					<?php echo wp_kses_post( implode( ', ', array_map( [ self::class, 'order_link' ], $charged ) ) ); ?>
				</p>
			</div>
			<?php
		endif;
		$unlinked = array_keys( array_filter( SessionManager::needs_merchant(), static fn( $reason ) => 'paid_without_order' === $reason ) );
		if ( [] !== $unlinked ) :
			?>
			<div class="notice notice-error inline">
				<p>
					<strong><?php esc_html_e( 'A buyer was charged and has no order.', 'coalition-google-ucp' ); ?></strong>
					<?php esc_html_e( 'A payment for these checkouts went through, but their order was deleted and could not be re-created safely. The checkouts stay locked until you act: re-create the order and link the payment, or refund it in Stripe, then release the session on the Tools tab. Checkouts:', 'coalition-google-ucp' ); ?>
					<code><?php echo esc_html( implode( ', ', $unlinked ) ); ?></code>
				</p>
			</div>
			<?php
		endif;
		$untracked = OrderWebhooks::shipped_without_tracking();
		if ( [] !== $untracked ) :
			?>
			<div class="notice notice-warning inline">
				<p>
					<strong><?php esc_html_e( 'Shipped orders were sent to Google without tracking.', 'coalition-google-ucp' ); ?></strong>
					<?php esc_html_e( 'Google requires a tracking number and URL on shipped events (it uses them to group items on "My orders"). Add tracking with WooCommerce Shipment Tracking or a carrier URL template (Orders & logs tab), then use the order action "Google UCP: send shipped again with tracking". Last 30 days:', 'coalition-google-ucp' ); ?>
					<?php
					$links = array_map( [ self::class, 'order_link' ], $untracked );
					echo wp_kses_post( implode( ', ', $links ) );
					?>
				</p>
			</div>
		<?php endif; ?>
		<h2><?php esc_html_e( 'Production pre-flight', 'coalition-google-ucp' ); ?></h2>
		<p class="description" style="max-width: 900px;">
			<?php esc_html_e( 'The setup to finish before you choose Production on the Setup tab. In Production, Fail means Google checkout does not work and Notice means it works less reliably or less safely. In Sandbox every open item is a Notice. Step by step: docs/production-checklist.md in the plugin repository.', 'coalition-google-ucp' ); ?>
		</p>
		<?php Diagnostics::render_checks_table( Preflight::checks() ); ?>
		<h2><?php esc_html_e( 'Health checks', 'coalition-google-ucp' ); ?></h2>
		<?php
		MerchantCenterChecklist::render();
		$diagnostics = $this->diagnostics();
		if ( $diagnostics ) {
			$diagnostics->render_health_checks();
		}
	}

	/**
	 * Link to an order's edit screen (HPOS or posts), for admin notices.
	 *
	 * @param int $order_id Order id.
	 * @return string HTML.
	 */
	public static function order_link( int $order_id ): string {
		$order = wc_get_order( $order_id );
		$url   = $order instanceof \WC_Order ? $order->get_edit_order_url() : '';
		return '' === $url ? '#' . esc_html( (string) $order_id ) : '<a href="' . esc_url( $url ) . '">#' . esc_html( (string) $order_id ) . '</a>';
	}

	/**
	 * Setup: environment, account, payments, checkout (Advanced: protocol, capabilities, sessions,
	 * security settings), then Google's credentials (API key, OAuth, webhook API key).
	 */
	private function render_setup_tab(): void {
		$this->render_tab_form( 'setup' );
		?>
		<hr style="margin: 30px 0;" />
		<?php
		$this->render_api_key_section();
		?>
		<hr style="margin: 30px 0;" />
		<?php
		$this->render_oauth_section();
		?>
		<hr style="margin: 30px 0;" />
		<?php
		$this->render_webhook_key_section();
	}

	/**
	 * Capabilities advertised in the profile (Setup tab, Advanced).
	 */
	private function render_capabilities_table(): void {
		$on   = [
			'dev.ucp.shopping.checkout'    => true,
			'dev.ucp.shopping.fulfillment' => Options::enabled( 'cap_fulfillment' ),
			'dev.ucp.shopping.discount'    => Options::enabled( 'cap_discount' ),
			'dev.ucp.shopping.order'       => Options::enabled( 'cap_order' ),
		];
		$rows = [
			'dev.ucp.shopping.checkout'    => [ __( 'Native checkout: create, update, complete and cancel sessions.', 'coalition-google-ucp' ), 'https://ucp.dev/2026-04-08/specification/checkout/' ],
			'dev.ucp.shopping.fulfillment' => [ __( 'Shipping and digital delivery options with WooCommerce rates.', 'coalition-google-ucp' ), 'https://ucp.dev/2026-04-08/specification/fulfillment/' ],
			'dev.ucp.shopping.discount'    => [ __( 'Promo codes validated by WooCommerce coupons.', 'coalition-google-ucp' ), self::GOOGLE_DOCS . 'guides/overview/promo-codes' ],
			'dev.ucp.shopping.order'       => [ __( 'Order lifecycle webhooks to Google (created, shipped, delivered, canceled, refunds).', 'coalition-google-ucp' ), self::GOOGLE_DOCS . 'implementation/2026-04-08/order-lifecycle' ],
		];
		?>
		<p class="description"><?php esc_html_e( 'Advertised in /.well-known/ucp for UCP version', 'coalition-google-ucp' ); ?> <code><?php echo esc_html( Discovery::UCP_VERSION ); ?></code>. <?php esc_html_e( 'Cart, catalog, identity linking, loyalty, MCP and A2A are not supported (Google UCP checkout only).', 'coalition-google-ucp' ); ?></p>
		<table class="widefat striped" style="max-width: 900px;">
			<thead><tr>
				<th><?php esc_html_e( 'Capability', 'coalition-google-ucp' ); ?></th>
				<th><?php esc_html_e( 'Advertised', 'coalition-google-ucp' ); ?></th>
				<th><?php esc_html_e( 'What it does', 'coalition-google-ucp' ); ?></th>
				<th><?php esc_html_e( 'Reference', 'coalition-google-ucp' ); ?></th>
			</tr></thead>
			<tbody>
				<?php foreach ( $rows as $name => [ $text, $url ] ) : ?>
					<tr>
						<td><code><?php echo esc_html( $name ); ?></code></td>
						<td><?php echo 'dev.ucp.shopping.checkout' === $name ? esc_html__( 'Always', 'coalition-google-ucp' ) : ( $on[ $name ] ? esc_html__( 'Yes', 'coalition-google-ucp' ) : esc_html__( 'No', 'coalition-google-ucp' ) ); ?></td>
						<td><?php echo esc_html( $text ); ?></td>
						<td><a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Spec', 'coalition-google-ucp' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Products & feed: item ids and eligibility, the feed (Advanced: id source, exclusions, feed
	 * contents), the id preview, then the feed URL and its actions.
	 */
	private function render_products_tab(): void {
		$this->render_tab_form( 'products' );
		$this->render_id_preview();
		$this->render_feed_status();
	}

	/**
	 * Payment gateway status (Setup tab, read-only).
	 */
	private function render_payment_status(): void {
		$stripe = ( new StripePaymentAdapter() )->is_available();
		$pk     = StripePaymentAdapter::publishable_key();
		?>
		<p class="description"><?php esc_html_e( 'Google Pay tokens are charged through the WooCommerce Stripe Gateway plugin (its keys and test/live mode are set in WooCommerce > Settings > Payments > Stripe).', 'coalition-google-ucp' ); ?></p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Stripe', 'coalition-google-ucp' ); ?></th>
				<td>
					<?php
					if ( ! $stripe ) {
						echo '<strong style="color: #b32d2e;">' . esc_html__( 'Not active or not connected: Google Pay payments cannot be charged.', 'coalition-google-ucp' ) . '</strong>';
					} elseif ( class_exists( '\WC_Stripe_Mode' ) && \WC_Stripe_Mode::is_test() ) {
						esc_html_e( 'Connected in TEST mode.', 'coalition-google-ucp' );
					} else {
						esc_html_e( 'Connected in LIVE mode.', 'coalition-google-ucp' );
					}
					?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Publishable key', 'coalition-google-ucp' ); ?></th>
				<td><?php echo '' !== $pk ? '<code>' . esc_html( substr( $pk, 0, 8 ) . '…' . substr( $pk, -4 ) ) . '</code>' : esc_html__( 'None', 'coalition-google-ucp' ); ?></td>
			</tr>
			<?php
			/**
			 * Extra rows in the gateway status table (internal: the staging/ add-on adds its
			 * simulated payments row here).
			 */
			do_action( 'cucp_payments_status_rows' );
			?>
		</table>
		<?php
	}

	/**
	 * Inbound API key (Setup tab). Secrets are never printed, except a new API key once, right
	 * after it is generated.
	 */
	private function render_api_key_section(): void {
		$from_constant = Secrets::api_key_from_constant();
		$has_key       = Secrets::has_api_key();
		$last4         = (string) Secrets::get( 'api_key_last4', '' );
		$created       = (string) Secrets::get( 'api_key_created', '' );
		?>
		<?php if ( Secrets::key_changed() ) : ?>
			<div class="notice notice-error inline"><p>
				<?php esc_html_e( 'The encryption key changed (CUCP_ENCRYPTION_KEY or the WordPress salts). Stored secrets can no longer be read or verified: generate a new API key and update it in Google Merchant Center.', 'coalition-google-ucp' ); ?>
			</p></div>
		<?php endif; ?>

		<h2 id="cucp-section-api-key"><?php esc_html_e( 'API key (X-API-Key)', 'coalition-google-ucp' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Google sends this shared secret in the X-API-Key header of every UCP request. Give it to Google in Merchant Center. Only a hash is stored, so the key cannot be shown again after it is generated.', 'coalition-google-ucp' ); ?>
			<a href="<?php echo esc_url( self::GOOGLE_DOCS . 'guides/overview/authentication' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Google: authentication', 'coalition-google-ucp' ); ?></a>
		</p>

		<?php if ( '' !== $this->new_api_key ) : ?>
			<div class="notice notice-warning inline" style="padding: 12px;">
				<p><strong><?php esc_html_e( 'Your new API key (shown once):', 'coalition-google-ucp' ); ?></strong></p>
				<input type="text" readonly class="large-text code" value="<?php echo esc_attr( $this->new_api_key ); ?>" onclick="this.select();" autocomplete="off" />
			</div>
		<?php endif; ?>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Status', 'coalition-google-ucp' ); ?></th>
				<td>
					<?php if ( Secrets::api_key_constant_too_short() ) : ?>
						<strong style="color: #b32d2e;">
							<?php
							/* translators: %d: minimum length. */
							echo esc_html( sprintf( __( 'CUCP_API_KEY in wp-config.php is shorter than %d characters and is refused: requests with an API key are rejected until you set a longer one.', 'coalition-google-ucp' ), Secrets::MIN_API_KEY_LENGTH ) );
							?>
						</strong>
					<?php elseif ( $from_constant ) : ?>
						<?php esc_html_e( 'Defined in wp-config.php (CUCP_API_KEY).', 'coalition-google-ucp' ); ?>
					<?php elseif ( $has_key ) : ?>
						<?php
						/* translators: 1: last 4 characters of the key, 2: creation date. */
						printf( esc_html__( 'Configured: key ending in %1$s, created %2$s.', 'coalition-google-ucp' ), '<code>' . esc_html( $last4 ) . '</code>', esc_html( $created ) );
						?>
					<?php else : ?>
						<?php if ( OAuth::is_configured() ) : ?>
							<?php esc_html_e( 'Not set. Only OAuth access tokens are accepted.', 'coalition-google-ucp' ); ?>
						<?php else : ?>
							<strong style="color: #b32d2e;"><?php esc_html_e( 'Not set. All UCP requests are rejected until you generate a key or create an OAuth client.', 'coalition-google-ucp' ); ?></strong>
						<?php endif; ?>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Encryption key', 'coalition-google-ucp' ); ?></th>
				<td>
					<?php if ( Secrets::uses_dedicated_key() ) : ?>
						<?php esc_html_e( 'CUCP_ENCRYPTION_KEY (wp-config.php).', 'coalition-google-ucp' ); ?>
					<?php else : ?>
						<?php esc_html_e( 'Derived from the WordPress salts. For a key you control, define CUCP_ENCRYPTION_KEY (at least 32 characters) in wp-config.php.', 'coalition-google-ucp' ); ?>
					<?php endif; ?>
				</td>
			</tr>
		</table>

		<?php if ( ! $from_constant ) : ?>
			<form method="post" action="<?php echo esc_url( self::tab_url( 'setup' ) ); ?>">
				<?php wp_nonce_field( 'cucp_security_action', 'cucp_security_nonce' ); ?>
				<?php
				submit_button(
					$has_key ? __( 'Rotate API key', 'coalition-google-ucp' ) : __( 'Generate API key', 'coalition-google-ucp' ),
					'secondary',
					'cucp_generate_api_key',
					false,
					[ 'onclick' => "return confirm('" . esc_js( __( 'Generate a new API key? The current key stops working immediately; update it in Google Merchant Center.', 'coalition-google-ucp' ) ) . "');" ]
				);
				?>
			</form>
		<?php endif; ?>
		<?php
	}

	/**
	 * Signing key (Tools tab): active key and rotation, with a confirm dialog.
	 */
	private function render_signing_key_section(): void {
		?>
		<h2 id="cucp-section-signing-key"><?php esc_html_e( 'Signing key (ES256)', 'coalition-google-ucp' ); ?></h2>
		<?php
		Auth::ensure_keys();
		$key_info = Auth::get_active_key_info();
		?>
		<p class="description">
			<?php esc_html_e( 'EC P-256 key used to sign order webhooks. Its public part is published in /.well-known/ucp (signing_keys). The private key is stored encrypted and is never shown. After rotation the previous key stays published for 7 days.', 'coalition-google-ucp' ); ?>
			<a href="https://ucp.dev/2026-04-08/specification/signatures/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'UCP: signatures', 'coalition-google-ucp' ); ?></a>
		</p>
		<p>
			<strong><?php esc_html_e( 'Active key ID (kid):', 'coalition-google-ucp' ); ?></strong>
			<?php if ( null === $key_info ) : ?>
				<strong style="color: #b32d2e;"><?php esc_html_e( 'None (key generation failed; check OpenSSL support).', 'coalition-google-ucp' ); ?></strong>
			<?php else : ?>
				<code><?php echo esc_html( $key_info['kid'] ); ?></code>
				<span style="color: #646970; margin-left: 10px;">
					<?php
					/* translators: %s: date. */
					printf( esc_html__( '(created %s)', 'coalition-google-ucp' ), esc_html( gmdate( 'Y-m-d H:i', $key_info['created_at'] ) . ' UTC' ) );
					?>
				</span>
			<?php endif; ?>
		</p>
		<form method="post" action="<?php echo esc_url( self::tab_url( 'tools' ) ); ?>">
			<?php wp_nonce_field( 'cucp_rotate_keys_action', 'cucp_rotate_keys_nonce' ); ?>
			<?php submit_button( __( 'Rotate signing key', 'coalition-google-ucp' ), 'secondary', 'cucp_rotate_keys', false, [ 'onclick' => "return confirm('" . esc_js( __( 'Create a new signing key? The current key stays published for 7 days.', 'coalition-google-ucp' ) ) . "');" ] ); ?>
		</form>
		<?php
	}

	/**
	 * Setup tab: OAuth 2.0 client credentials for Google (token endpoint, client id, secret).
	 */
	private function render_oauth_section(): void {
		$from_constants = OAuth::client_from_constants();
		$client_id      = OAuth::client_id();
		$last4          = (string) Secrets::get( 'oauth_client_last4', '' );
		$created        = (string) Secrets::get( 'oauth_client_created', '' );
		?>
		<h2 id="cucp-section-oauth"><?php esc_html_e( 'OAuth 2.0 (Authorization: Bearer)', 'coalition-google-ucp' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Google recommends OAuth 2.0: it gets an access token from the token endpoint below with the client id and secret (client credentials grant), then sends "Authorization: Bearer <token>" on every UCP request. Give Google the token endpoint, client id and client secret in Merchant Center. The API key above keeps working; either credential is accepted. Only a hash of the secret and of each token is stored.', 'coalition-google-ucp' ); ?>
			<a href="<?php echo esc_url( self::GOOGLE_DOCS . 'guides/overview/authentication' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Google: authentication', 'coalition-google-ucp' ); ?></a>
		</p>

		<?php if ( [] !== $this->new_oauth_client ) : ?>
			<div class="notice notice-warning inline" style="padding: 12px;">
				<p><strong><?php esc_html_e( 'Your OAuth client secret (shown once):', 'coalition-google-ucp' ); ?></strong></p>
				<input type="text" readonly class="large-text code" value="<?php echo esc_attr( $this->new_oauth_client['client_secret'] ); ?>" onclick="this.select();" autocomplete="off" />
			</div>
		<?php endif; ?>

		<?php if ( OAuth::constants_invalid() ) : ?>
			<div class="notice notice-error inline"><p>
				<?php
				/* translators: %d: minimum length. */
				echo esc_html( sprintf( __( 'CUCP_OAUTH_CLIENT_ID and CUCP_OAUTH_CLIENT_SECRET must both be set in wp-config.php, and the secret must be at least %d characters. They are ignored until then.', 'coalition-google-ucp' ), OAuth::MIN_SECRET_LENGTH ) );
				?>
			</p></div>
		<?php endif; ?>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Token endpoint', 'coalition-google-ucp' ); ?></th>
				<td><code><?php echo esc_html( OAuth::token_url() ); ?></code></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Client ID', 'coalition-google-ucp' ); ?></th>
				<td>
					<?php if ( '' !== $client_id ) : ?>
						<code><?php echo esc_html( $client_id ); ?></code>
					<?php else : ?>
						<?php esc_html_e( 'Not set (OAuth is off; only the API key is accepted).', 'coalition-google-ucp' ); ?>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Client secret', 'coalition-google-ucp' ); ?></th>
				<td>
					<?php if ( $from_constants ) : ?>
						<?php esc_html_e( 'Defined in wp-config.php (CUCP_OAUTH_CLIENT_SECRET).', 'coalition-google-ucp' ); ?>
					<?php elseif ( '' !== $client_id ) : ?>
						<?php
						/* translators: 1: last 4 characters of the secret, 2: creation date. */
						printf( esc_html__( 'Secret ending in %1$s, created %2$s.', 'coalition-google-ucp' ), '<code>' . esc_html( $last4 ) . '</code>', esc_html( $created ) );
						?>
					<?php endif; ?>
				</td>
			</tr>
		</table>

		<?php if ( ! $from_constants ) : ?>
			<form method="post" action="<?php echo esc_url( self::tab_url( 'setup' ) ); ?>" style="display: inline-block;">
				<?php wp_nonce_field( 'cucp_oauth_action', 'cucp_oauth_nonce' ); ?>
				<input type="hidden" name="cucp_oauth_action" value="rotate" />
				<?php submit_button( '' !== $client_id ? __( 'Rotate client secret', 'coalition-google-ucp' ) : __( 'Create OAuth client', 'coalition-google-ucp' ), 'secondary', 'cucp_oauth_submit', false, [ 'onclick' => "return confirm('" . esc_js( __( 'Create a new client secret? The current secret and all access tokens stop working immediately; update the secret in Google Merchant Center.', 'coalition-google-ucp' ) ) . "');" ] ); ?>
			</form>
			<?php if ( '' !== $client_id ) : ?>
				<form method="post" action="<?php echo esc_url( self::tab_url( 'setup' ) ); ?>" style="display: inline-block; margin-left: 8px;">
					<?php wp_nonce_field( 'cucp_oauth_action', 'cucp_oauth_nonce' ); ?>
					<input type="hidden" name="cucp_oauth_action" value="remove" />
					<?php submit_button( __( 'Remove OAuth client', 'coalition-google-ucp' ), 'delete', 'cucp_oauth_remove', false, [ 'onclick' => "return confirm('" . esc_js( __( 'Remove the OAuth client? Google requests with access tokens stop working.', 'coalition-google-ucp' ) ) . "');" ] ); ?>
				</form>
			<?php endif; ?>
		<?php endif; ?>
		<?php
	}

	/**
	 * Order webhook endpoint (Orders & logs tab, read-only).
	 */
	private function render_webhook_endpoint(): void {
		$endpoint = OrderWebhooks::endpoint();
		?>
		<p class="description">
			<?php esc_html_e( 'Order events (created, shipped, delivered, canceled, refunds) are sent to Google with the full order, signed with the ES256 key (Tools tab), through Action Scheduler. Delivery logs are below.', 'coalition-google-ucp' ); ?>
		</p>
		<p><strong><?php esc_html_e( 'Endpoint:', 'coalition-google-ucp' ); ?></strong>
			<?php echo '' !== $endpoint ? '<code>' . esc_html( $endpoint ) . '</code>' : esc_html__( 'Not configured: set the Merchant Center account ID on the Setup tab.', 'coalition-google-ucp' ); ?>
		</p>
		<?php
	}

	/**
	 * Google webhook API key (Setup tab): its own form; stored encrypted, never shown again.
	 */
	private function render_webhook_key_section(): void {
		$webhook_last4    = (string) Secrets::get( 'webhook_api_key_last4', '' );
		$webhook_constant = defined( 'CUCP_WEBHOOK_API_KEY' ) && '' !== (string) constant( 'CUCP_WEBHOOK_API_KEY' );
		?>
		<h2 id="cucp-section-webhook-key"><?php esc_html_e( 'Google webhook API key', 'coalition-google-ucp' ); ?></h2>
		<p class="description"><?php esc_html_e( 'The API key Google gives you at onboarding for posting order webhooks. Sent in the X-Goog-Api-Key header. Stored encrypted; it can be replaced but not shown.', 'coalition-google-ucp' ); ?></p>
		<?php if ( $webhook_constant ) : ?>
			<p><?php esc_html_e( 'Defined in wp-config.php (CUCP_WEBHOOK_API_KEY).', 'coalition-google-ucp' ); ?></p>
		<?php else : ?>
			<form method="post" action="<?php echo esc_url( self::tab_url( 'setup' ) ); ?>">
				<?php wp_nonce_field( 'cucp_webhook_key_action', 'cucp_webhook_key_nonce' ); ?>
				<p>
					<?php
					if ( '' !== $webhook_last4 ) {
						/* translators: %s: last four characters. */
						echo esc_html( sprintf( __( 'Set (ends in %s).', 'coalition-google-ucp' ), $webhook_last4 ) );
					} else {
						esc_html_e( 'Not set: order webhooks are queued but not sent.', 'coalition-google-ucp' );
					}
					?>
				</p>
				<input type="password" name="cucp_webhook_api_key" class="regular-text" autocomplete="off" value="" placeholder="<?php esc_attr_e( 'New key (empty = remove)', 'coalition-google-ucp' ); ?>" />
				<?php submit_button( __( 'Save webhook API key', 'coalition-google-ucp' ), 'secondary', 'cucp_save_webhook_key', false ); ?>
			</form>
		<?php endif; ?>
		<?php
	}

	/**
	 * Merchant Center feed (Products & feed tab): how to add it, the fetch URL, last build,
	 * Generate feed now; New feed URL under Advanced (decision 7).
	 */
	private function render_feed_status(): void {
		$feed  = SupplementaryFeed::settings();
		$state = SupplementaryFeed::state();
		?>
		<hr style="margin: 30px 0;" />
		<h2 id="cucp-section-feed-url"><?php esc_html_e( 'Merchant Center supplementary feed', 'coalition-google-ucp' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'In Merchant Center: turn on the "Advanced data source management" add-on, add a supplemental data source, choose scheduled fetch with the URL below, and link it to your main product data source (same feed label and language).', 'coalition-google-ucp' ); ?>
			<a href="<?php echo esc_url( self::GOOGLE_DOCS . 'guides/overview/merchant-center' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Google: Merchant Center setup', 'coalition-google-ucp' ); ?></a>
		</p>
		<?php if ( ! $feed['enabled'] ) : ?>
			<p><?php esc_html_e( 'The feed is off. Turn it on above and save to get its fetch URL.', 'coalition-google-ucp' ); ?></p>
			<?php
			return;
		endif;
		?>
		<h3><?php esc_html_e( 'Fetch URL (secret)', 'coalition-google-ucp' ); ?></h3>
		<input type="text" readonly class="large-text code" value="<?php echo esc_attr( SupplementaryFeed::url() ); ?>" onclick="this.select();" />
		<p class="description">
			<?php
			if ( ! empty( $state['built_at'] ) ) {
				/* translators: 1: date, 2: rows, 3: eligible rows. */
				echo esc_html( sprintf( __( 'Last built %1$s: %2$d items, %3$d eligible.', 'coalition-google-ucp' ), wp_date( 'Y-m-d H:i', (int) $state['built_at'] ), (int) ( $state['rows'] ?? 0 ), (int) ( $state['eligible'] ?? 0 ) ) );
			} else {
				esc_html_e( 'Not built yet.', 'coalition-google-ucp' );
			}
			?>
		</p>
		<form method="post" action="<?php echo esc_url( self::tab_url( 'products' ) ); ?>" style="display: inline-block; margin-right: 8px;">
			<?php wp_nonce_field( 'cucp_feed_action', 'cucp_feed_nonce' ); ?>
			<button type="submit" class="button" name="cucp_feed_action" value="build"><?php esc_html_e( 'Generate feed now', 'coalition-google-ucp' ); ?></button>
		</form>
		<details class="cucp-advanced" id="cucp-advanced-feed-url" style="margin: 16px 0; max-width: 1100px; padding: 0 16px; background: #fff; border: 1px solid #c3c4c7;">
			<summary style="cursor: pointer; padding: 12px 0; font-size: 14px;"><strong><?php esc_html_e( 'Advanced', 'coalition-google-ucp' ); ?></strong> <span class="description"><?php esc_html_e( 'New feed URL', 'coalition-google-ucp' ); ?></span></summary>
			<p class="description"><?php esc_html_e( 'Only if the fetch URL leaked: a new URL is created and the current one stops working, so Merchant Center must be updated.', 'coalition-google-ucp' ); ?></p>
			<form method="post" action="<?php echo esc_url( self::tab_url( 'products' ) ); ?>" style="margin-bottom: 12px;">
				<?php wp_nonce_field( 'cucp_feed_action', 'cucp_feed_nonce' ); ?>
				<button type="submit" class="button" name="cucp_feed_action" value="rotate" onclick="return confirm('<?php echo esc_js( __( 'Create a new secret feed URL? The current URL stops working.', 'coalition-google-ucp' ) ); ?>');"><?php esc_html_e( 'New feed URL', 'coalition-google-ucp' ); ?></button>
			</form>
		</details>
		<?php
	}

	/**
	 * Orders & logs: tracking URLs and webhook endpoint (Advanced: webhook URL, retries, events,
	 * debug logging, retention), then the webhook delivery log and recent checkout sessions.
	 */
	private function render_orders_tab(): void {
		$this->render_tab_form( 'orders' );
		$diagnostics = $this->diagnostics();
		if ( ! $diagnostics ) {
			return;
		}
		?>
		<hr style="margin: 30px 0;" />
		<h2 id="cucp-section-webhook-log"><?php esc_html_e( 'Order webhook deliveries', 'coalition-google-ucp' ); ?></h2>
		<?php $diagnostics->render_webhook_logs(); ?>
		<hr style="margin: 30px 0;" />
		<h2 id="cucp-section-recent-sessions"><?php esc_html_e( 'Recent checkout sessions', 'coalition-google-ucp' ); ?></h2>
		<?php
		$diagnostics->render_recent_sessions();
	}

	/**
	 * Tools: stuck sessions, maintenance actions, live profile, signing key rotation.
	 */
	private function render_tools_tab(): void {
		$diagnostics = $this->diagnostics();
		if ( $diagnostics ) {
			$diagnostics->render_tools();
		}
		?>
		<hr style="margin: 30px 0;" />
		<?php
		$this->render_signing_key_section();
	}

	/**
	 * Start a feed build through the plugin's feed instance.
	 */
	private function start_feed_build(): void {
		$feed = Plugin::instance()->feed;
		if ( $feed && SupplementaryFeed::settings()['enabled'] ) {
			$feed->start_build();
		}
	}

	/**
	 * Clean the exclusion rules: reason => [categories => ids, tags => ids]. The form sends
	 * reason => ["cat:12", "tag:7", ...]; stored rules keep only known reasons with terms.
	 *
	 * @param mixed $value Submitted value.
	 * @return array<string, array{categories: int[], tags: int[]}>
	 */
	public static function sanitize_exclusion_rules( $value ): array {
		$known = Eligibility::exclusion_reasons();
		$clean = [];
		foreach ( is_array( $value ) ? $value : [] as $reason => $items ) {
			$reason = sanitize_key( (string) $reason );
			if ( ! isset( $known[ $reason ] ) ) {
				continue;
			}
			$rule = [
				'categories' => [],
				'tags'       => [],
			];
			if ( is_array( $items ) && ( isset( $items['categories'] ) || isset( $items['tags'] ) ) ) {
				$rule['categories'] = array_map( 'absint', (array) ( $items['categories'] ?? [] ) );
				$rule['tags']       = array_map( 'absint', (array) ( $items['tags'] ?? [] ) );
			} else {
				foreach ( (array) $items as $item ) {
					if ( preg_match( '/^(cat|tag):(\d+)$/', (string) $item, $m ) ) {
						$rule[ 'cat' === $m[1] ? 'categories' : 'tags' ][] = (int) $m[2];
					}
				}
			}
			$rule['categories'] = array_values( array_unique( array_filter( $rule['categories'] ) ) );
			$rule['tags']       = array_values( array_unique( array_filter( $rule['tags'] ) ) );
			if ( $rule['categories'] || $rule['tags'] ) {
				$clean[ $reason ] = $rule;
			}
		}
		return $clean;
	}

	/**
	 * Preview: a few products with their Google item id and eligibility.
	 */
	private function render_id_preview(): void {
		$products = wc_get_products(
			[
				'limit'   => 8,
				'status'  => 'publish',
				'type'    => array_merge( [ 'simple', 'variation' ], array_keys( Eligibility::known_types() ) ),
				'orderby' => 'date',
				'order'   => 'DESC',
			]
		);
		if ( empty( $products ) || ! is_array( $products ) ) {
			return;
		}
		?>
		<h2><?php esc_html_e( 'Preview (latest products)', 'coalition-google-ucp' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Compare these ids with the ids in your Merchant Center feed.', 'coalition-google-ucp' ); ?></p>
		<table class="widefat striped" style="max-width: 900px;">
			<thead><tr>
				<th><?php esc_html_e( 'Product', 'coalition-google-ucp' ); ?></th>
				<th><?php esc_html_e( 'Type', 'coalition-google-ucp' ); ?></th>
				<th><?php esc_html_e( 'Google item id', 'coalition-google-ucp' ); ?></th>
				<th><?php esc_html_e( 'Eligible', 'coalition-google-ucp' ); ?></th>
			</tr></thead>
			<tbody>
				<?php foreach ( $products as $product ) : ?>
					<?php
					if ( ! $product instanceof \WC_Product ) {
						continue;
					}
					$reason = Eligibility::reason( $product );
					?>
					<tr>
						<td><?php echo esc_html( $product->get_name() ); ?> (#<?php echo esc_html( (string) $product->get_id() ); ?>)</td>
						<td><code><?php echo esc_html( $product->get_type() ); ?></code></td>
						<td><code><?php echo esc_html( ProductIds::external_id( $product ) ); ?></code></td>
						<td><?php echo '' === $reason ? esc_html__( 'Yes', 'coalition-google-ucp' ) : esc_html( __( 'No', 'coalition-google-ucp' ) . ' (' . $reason . ')' ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
