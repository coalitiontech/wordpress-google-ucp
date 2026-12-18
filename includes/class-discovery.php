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
	 * Capabilities: checkout plus the fulfillment and discount extensions, and order. Cart,
	 * catalog and identity linking are out of scope and never advertised.
	 * https://developers.google.com/merchant/ucp/implementation/2026-04-08/publish-profile
	 * https://ucp.dev/2026-04-08/specification/overview/
	 *
	 * @return array
	 */
	public function get_profile_data(): array {
		$version = self::UCP_VERSION;
		$spec    = 'https://ucp.dev/' . $version . '/specification/';
		$schema  = 'https://ucp.dev/' . $version . '/schemas/shopping/';

		$capability = static function ( string $name, ?string $extends = null ) use ( $version, $spec, $schema ): array {
			$entry = [
				'version' => $version,
				'spec'    => $spec . $name,
				'schema'  => $schema . $name . '.json',
			];
			if ( null !== $extends ) {
				$entry['extends'] = $extends;
			}
			return [ $entry ];
		};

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
				'capabilities'     => [
					'dev.ucp.shopping.checkout'    => $capability( 'checkout' ),
					'dev.ucp.shopping.fulfillment' => $capability( 'fulfillment', 'dev.ucp.shopping.checkout' ),
					'dev.ucp.shopping.discount'    => $capability( 'discount', 'dev.ucp.shopping.checkout' ),
					'dev.ucp.shopping.order'       => $capability( 'order' ),
				],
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
	 * Payment handlers registry (map keyed by handler namespace). Google Pay only.
	 *
	 * Tokenization (gateway and gateway merchant id) depends on the payment provider and is
	 * set by the payment adapter through the cucp_gpay_tokenization_specification filter.
	 *
	 * @return array
	 */
	public static function get_payment_handlers(): array {
		$settings      = get_option( 'cucp_settings', [] );
		$is_production = 'production' === ( $settings['environment'] ?? 'sandbox' );

		/**
		 * Filter the Google Pay tokenization specification (PSP-specific).
		 *
		 * @param array $spec Tokenization specification.
		 */
		$tokenization = apply_filters(
			'cucp_gpay_tokenization_specification',
			[
				'type'       => 'PAYMENT_GATEWAY',
				'parameters' => [
					'gateway'           => (string) ( $settings['gpay_gateway'] ?? '' ),
					'gatewayMerchantId' => (string) ( $settings['gpay_gateway_merchant_id'] ?? '' ),
				],
			]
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
						'allowed_auth_methods'       => [ 'PAN_ONLY', 'CRYPTOGRAM_3DS' ],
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
	 * Output JSON response and exit cleanly.
	 */
	public function render_profile(): void {
		$profile = $this->get_profile_data();

		// Apply security and caching headers.
		if ( ! headers_sent() ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Cache-Control: public, max-age=3600' ); // UCP: public, max-age >= 60.
			header( 'Access-Control-Allow-Origin: *' );
			header( 'Access-Control-Allow-Methods: GET, OPTIONS' );
			header( 'X-Content-Type-Options: nosniff' );
		}

		echo wp_json_encode( $profile, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		exit;
	}
}
