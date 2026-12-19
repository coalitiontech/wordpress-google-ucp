<?php
/**
 * UCP Discovery Profile Handler (/.well-known/ucp).
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

class Discovery {

	/**
	 * Auth component.
	 *
	 * @var Auth
	 */
	private Auth $auth;

	/**
	 * Constructor.
	 *
	 * @param Auth $auth
	 */
	public function __construct( Auth $auth ) {
		$this->auth = $auth;

		add_action( 'init', [ $this, 'register_rewrite_rules' ] );
		add_filter( 'query_vars', [ $this, 'register_query_vars' ] );
		add_action( 'parse_request', [ $this, 'handle_discovery_request' ] );
		add_action( 'template_redirect', [ $this, 'maybe_render_discovery' ], 0 );
	}

	/**
	 * Register rewrite rules on init.
	 */
	public function register_rewrite_rules(): void {
		add_rewrite_rule( '^\.well-known/ucp/?$', 'index.php?cucp_discovery=1', 'top' );
	}

	/**
	 * Add custom query var.
	 *
	 * @param array $vars
	 * @return array
	 */
	public function register_query_vars( array $vars ): array {
		$vars[] = 'cucp_discovery';
		return $vars;
	}

	/**
	 * Intercept early during parse_request to avoid theme loading overhead.
	 *
	 * @param \WP $wp
	 */
	public function handle_discovery_request( \WP $wp ): void {
		if ( isset( $wp->query_vars['cucp_discovery'] ) || isset( $_GET['cucp_discovery'] ) ) {
			$this->render_profile();
		}

		// Direct URI fallback if rewrite rules were not yet flushed.
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		if ( preg_match( '#(^|/)\.well-known/ucp/?(\?.*)?$#i', $request_uri ) ) {
			$this->render_profile();
		}
	}

	/**
	 * Fallback intercept via template_redirect.
	 */
	public function maybe_render_discovery(): void {
		if ( get_query_var( 'cucp_discovery' ) || isset( $_GET['cucp_discovery'] ) ) {
			$this->render_profile();
		}
	}

	/**
	 * UCP spec version this profile describes.
	 */
	public const UCP_VERSION = '2026-04-08';

	/**
	 * Google Pay payment handler: namespace, handler version, and our handler instance id.
	 * The platform sends the id back as payment.instruments[].handler_id.
	 */
	public const GPAY_NAMESPACE       = 'com.google.pay';
	public const GPAY_HANDLER_VERSION = '2026-01-23';
	public const GPAY_HANDLER_ID      = 'gpay';

	/**
	 * Build the business profile served at /.well-known/ucp (UCP 2026-04-08 shape).
	 *
	 * Capabilities: checkout, plus the fulfillment and discount extensions and order when switched
	 * on (Capabilities tab). Cart,
	 * catalog and identity linking are out of scope and never advertised.
	 * https://developers.google.com/merchant/ucp/implementation/2026-04-08/publish-profile
	 * https://ucp.dev/2026-04-08/specification/overview/
	 *
	 * @return array
	 */
	public function get_profile_data(): array {
		$version = self::UCP_VERSION;

		$capability = static fn( string $name, ?string $extends = null ): array => [ self::capability_entry( $name, $extends ) ];

		$profile = [
			'ucp'          => [
				'version'          => $version,
				'services'         => [
					'dev.ucp.shopping' => [
						[
							'version'   => $version,
							'spec'      => 'https://ucp.dev/' . $version . '/specification/overview',
							'transport' => 'rest',
							'endpoint'  => untrailingslashit( rest_url( RestApi::REST_NAMESPACE ) ),
							'schema'    => 'https://ucp.dev/' . $version . '/services/shopping/rest.openapi.json',
						],
					],
				],
				'capabilities'     => array_filter(
					[
						'dev.ucp.shopping.checkout'    => $capability( 'checkout' ),
						'dev.ucp.shopping.fulfillment' => Options::enabled( 'cap_fulfillment' ) ? $capability( 'fulfillment', 'dev.ucp.shopping.checkout' ) : null,
						'dev.ucp.shopping.discount'    => Options::enabled( 'cap_discount' ) ? $capability( 'discount', 'dev.ucp.shopping.checkout' ) : null,
						'dev.ucp.shopping.order'       => Options::enabled( 'cap_order' ) ? $capability( 'order' ) : null,
					]
				),
				'payment_handlers' => self::get_payment_handlers(),
			],
			'signing_keys' => $this->auth->get_public_jwks(),
		];

		/**
		 * Filter the full business profile before it is served.
		 *
		 * @param array $profile Profile.
		 */
		return apply_filters( 'cucp_discovery_profile', $profile );
	}

	/**
	 * One capability entry (version, spec, schema, extends), as in the profile. Responses carry the
	 * same entries so they are self-describing (ucp-schema composes the schemas from them).
	 *
	 * @param string      $name    Short name: checkout, fulfillment, discount, order.
	 * @param string|null $extends Parent capability for extensions.
	 * @return array
	 */
	public static function capability_entry( string $name, ?string $extends = null ): array {
		$entry = [
			'version' => self::UCP_VERSION,
			'spec'    => 'https://ucp.dev/' . self::UCP_VERSION . '/specification/' . $name,
			'schema'  => 'https://ucp.dev/' . self::UCP_VERSION . '/schemas/shopping/' . $name . '.json',
		];
		if ( null !== $extends ) {
			$entry['extends'] = $extends;
		}
		return $entry;
	}

	/**
	 * Payment handlers registry (map keyed by handler namespace). Google Pay only.
	 *
	 * Tokenization is for Stripe (WooCommerce Stripe Gateway plugin): gateway "stripe", the
	 * Stripe API version and the publishable key of the active Stripe mode.
	 *
	 * @return array
	 */
	public static function get_payment_handlers(): array {
		$settings      = Options::all();
		$is_production = Environment::is_production();

		/**
		 * Filter the Google Pay tokenization specification (PSP-specific).
		 *
		 * @param array $spec Tokenization specification.
		 */
		$tokenization = apply_filters(
			'cucp_gpay_tokenization_specification',
			StripePaymentAdapter::tokenization_specification()
		);

		$config = [
			'api_version'             => 2,
			'api_version_minor'       => 0,
			'environment'             => $is_production ? 'PRODUCTION' : 'TEST',
			'merchant_info'           => [
				'merchant_name'   => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'merchant_id'     => (string) ( $settings['gpay_merchant_id'] ?? '' ),
				'merchant_origin' => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			],
			'allowed_payment_methods' => [
				[
					'type'                       => 'CARD',
					'parameters'                 => [
						// Google's UCP handler config lists PAN_ONLY only (no device tokens):
						// see the Google Pay handler reference under developers.google.com/merchant/ucp.
						'allowed_auth_methods'       => [ 'PAN_ONLY' ],
						'allowed_card_networks'      => [ 'AMEX', 'DISCOVER', 'JCB', 'MASTERCARD', 'VISA' ],
						'billing_address_required'   => true,
						'billing_address_parameters' => [
							'format'                => 'FULL',
							'phone_number_required' => true,
						],
					],
					'tokenization_specification' => $tokenization,
				],
			],
		];

		$handlers = [
			self::GPAY_NAMESPACE => [
				[
					'id'      => self::GPAY_HANDLER_ID,
					'version' => self::GPAY_HANDLER_VERSION,
					'spec'    => 'https://pay.google.com/gp/p/ucp/' . self::GPAY_HANDLER_VERSION . '/',
					'schema'  => 'https://pay.google.com/gp/p/ucp/' . self::GPAY_HANDLER_VERSION . '/schemas/config.json',
					/**
					 * Filter the Google Pay handler config (networks, auth methods, ...).
					 *
					 * @param array $config Handler config.
					 */
					'config'  => apply_filters( 'cucp_gpay_handler_config', $config ),
				],
			],
		];

		/**
		 * Filter the payment handlers registry (map keyed by namespace).
		 *
		 * @param array $handlers Handlers.
		 */
		return apply_filters( 'cucp_discovery_payment_handlers', $handlers );
	}

	/**
	 * Profile cache lifetime (General tab), 60 s to 1 day.
	 *
	 * @return int
	 */
	public static function cache_seconds(): int {
		return max( 60, min( DAY_IN_SECONDS, (int) Options::value( 'profile_cache_seconds' ) ) );
	}

	/**
	 * Output JSON response and exit cleanly.
	 */
	public function render_profile(): void {
		$profile = $this->get_profile_data();

		// Apply security and caching headers.
		if ( ! headers_sent() ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Cache-Control: public, max-age=' . self::cache_seconds() ); // UCP: public, max-age >= 60.
			header( 'Access-Control-Allow-Origin: *' );
			header( 'Access-Control-Allow-Methods: GET, OPTIONS' );
			header( 'X-Content-Type-Options: nosniff' );
		}

		echo wp_json_encode( $profile, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		exit;
	}
}
