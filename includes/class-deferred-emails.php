<?php
/**
 * WooCommerce transactional emails are sent after a /complete answer, not during it.
 *
 * Google: "restrict synchronous execution to payment authorization, final tax or stock checks,
 * and order generation" and "delegate secondary processing, such as confirmation emails ... to
 * asynchronous background processes".
 * https://developers.google.com/merchant/ucp/guides/overview/native-checkout (latency)
 *
 * WooCommerce decides once per request, on `init`, whether its emails are sent at once or queued
 * (filter `woocommerce_defer_transactional_emails`). Queued emails go to Action Scheduler on
 * `shutdown` (WooCommerce's DeferredEmailQueue, since 10.8) and are sent by its runner. The
 * order and its status changes are unchanged; only the sending moves. So the filter answers true
 * for a POST to the /complete route only; every other request keeps the store's setting.
 *
 * @package Coalition\GoogleUCP
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Defers WooCommerce emails during POST /checkout-sessions/{id}/complete.
 */
final class DeferredEmails {

	/**
	 * Hook the WooCommerce filter (before `init`, when WooCommerce reads it).
	 */
	public static function register(): void {
		add_filter( 'woocommerce_defer_transactional_emails', [ self::class, 'maybe_defer' ], 20 );
	}

	/**
	 * Filter callback: defer during /complete; otherwise keep the value.
	 *
	 * @param mixed $defer Current value.
	 * @return bool
	 */
	public static function maybe_defer( $defer ): bool {
		if ( $defer ) {
			return true;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : '';
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '';
		$route  = isset( $_GET['rest_route'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['rest_route'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only, to recognise the route.
		/**
		 * Filter whether WooCommerce emails are deferred for this request.
		 *
		 * @param bool $defer Whether this is a /complete request.
		 */
		return (bool) apply_filters( 'cucp_defer_emails', self::is_complete_request( $method, $uri, $route ) );
	}

	/**
	 * Whether a request is POST /wp-json/ucp/v1/checkout-sessions/{id}/complete (pretty
	 * permalinks, or ?rest_route=).
	 *
	 * @param string $method HTTP method.
	 * @param string $uri    Request URI.
	 * @param string $route  The rest_route query parameter ('' when absent).
	 * @return bool
	 */
	public static function is_complete_request( string $method, string $uri, string $route = '' ): bool {
		if ( 'POST' !== strtoupper( $method ) ) {
			return false;
		}
		$pattern = '#/' . preg_quote( RestApi::REST_NAMESPACE, '#' ) . '/checkout-sessions/[^/?]+/complete/?$#';
		if ( '' !== $route ) {
			return 1 === preg_match( $pattern, '/' . ltrim( $route, '/' ) );
		}
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		return 1 === preg_match( $pattern, $path );
	}
}
