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
	 * Build and return the UCP discovery profile payload.
	 *
	 * @return array
	 */
	public function get_profile_data(): array {
		$settings = get_option( 'cucp_settings', [] );

		$version = ! empty( $settings['ucp_version'] ) ? $settings['ucp_version'] : '2026-04-08';
		$partner_id = ! empty( $settings['partner_id'] ) ? $settings['partner_id'] : '';
		$gpay_merchant_id = ! empty( $settings['gpay_merchant_id'] ) ? $settings['gpay_merchant_id'] : '';

		// Core capabilities.
		$capabilities = [ 'checkout', 'fulfillment', 'order' ];
		if ( ! empty( $settings['enable_cart'] ) && 'yes' === $settings['enable_cart'] ) {
			$capabilities[] = 'cart';
		}
		if ( ! empty( $settings['enable_identity'] ) && 'yes' === $settings['enable_identity'] ) {
			$capabilities[] = 'identity_linking';
		}

		// Payment handlers.
		$payment_handlers = [
			[
				'id'                   => 'google_pay',
				'type'                 => 'PAYMENT_METHOD_CARD',
				'supported_networks'   => [ 'VISA', 'MASTERCARD', 'AMEX', 'DISCOVER' ],
				'supported_auth_methods'=> [ 'PAN_ONLY', 'CRYPTOGRAM_3DS' ],
				'gateway'              => 'stripe',
				'merchant_id'          => $gpay_merchant_id,
			],
		];

		// Allow third-party payment adapters to register or filter payment handlers.
		$payment_handlers = apply_filters( 'cucp_discovery_payment_handlers', $payment_handlers );

		// Public JWK keys.
		$public_keys = $this->auth->get_public_jwks();

		// Privacy & Terms URLs.
		$privacy_url = ! empty( $settings['privacy_policy_url'] ) ? $settings['privacy_policy_url'] : get_privacy_policy_url();
		$terms_url   = ! empty( $settings['terms_of_service_url'] ) ? $settings['terms_of_service_url'] : wc_get_page_permalink( 'terms' );

		return [
			'version'          => $version,
			'partner_id'       => $partner_id,
			'capabilities'     => $capabilities,
			'service'          => [
				'base_url'     => rest_url( 'ucp/v1' ),
				'protocol'     => 'REST',
			],
			'payment_handlers' => $payment_handlers,
			'keys'             => $public_keys,
			'legal'            => [
				'privacy_policy_url'   => esc_url_raw( $privacy_url ),
				'terms_of_service_url' => esc_url_raw( $terms_url ),
			],
		];
	}

	/**
	 * Output JSON response and exit cleanly.
	 */
	public function render_profile(): void {
		$profile = $this->get_profile_data();

		// Apply security and caching headers.
		if ( ! headers_sent() ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Cache-Control: public, max-age=3600, stale-while-revalidate=86400' );
			header( 'Access-Control-Allow-Origin: *' );
			header( 'Access-Control-Allow-Methods: GET, OPTIONS' );
			header( 'X-Content-Type-Options: nosniff' );
		}

		echo wp_json_encode( $profile, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		exit;
	}
}
