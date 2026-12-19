<?php
/**
 * Marks orders placed through Google UCP: created_via, WooCommerce Order Attribution and a note.
 *
 * @package Coalition\GoogleUCP
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP;

use Automattic\WooCommerce\Internal\Orders\OrderAttributionController;

defined( 'ABSPATH' ) || exit;

/**
 * How a Google UCP order is told apart in WooCommerce.
 *
 * Attribution is saved through WooCommerce's own `woocommerce_order_save_attribution_data`
 * action, as WooCommerce's checkout does, so it is stored only while Order Attribution is on
 * (WooCommerce > Settings > Advanced > Features) and never over attribution the order already
 * has. Source type `utm` with source "Google UCP" shows as "Source: Google UCP" in the Orders
 * list's Origin column on every supported WooCommerce version (the `ai_shopper` type only exists
 * from WooCommerce 11.4).
 */
final class OrderAttribution {

	/**
	 * The order's created_via.
	 */
	public const CREATED_VIA = 'google-ucp';

	/**
	 * Attribution source (utm_source), shown in the Origin column.
	 */
	public const SOURCE = 'Google UCP';

	/**
	 * Attribution medium (utm_medium).
	 */
	public const MEDIUM = 'ucp';

	/**
	 * Mark a new Google UCP order: attribution and an order note.
	 *
	 * @param \WC_Order $order      Order (already saved).
	 * @param string    $session_id Checkout session id.
	 */
	public static function tag( \WC_Order $order, string $session_id ): void {
		self::record_attribution( $order );
		/* translators: %s: checkout session id. */
		$order->add_order_note( sprintf( __( 'Placed via Google UCP (session %s)', 'coalition-google-ucp' ), $session_id ) );
	}

	/**
	 * Attribution values of a Google UCP order. Filter: cucp_order_attribution.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string, string>
	 */
	public static function data( \WC_Order $order ): array {
		$data = [
			'source_type' => 'utm',
			'utm_source'  => self::SOURCE,
			'utm_medium'  => self::MEDIUM,
		];
		/**
		 * Filters the WooCommerce Order Attribution values saved on a Google UCP order.
		 *
		 * @param array<string, string> $data  Field => value (fields without the meta prefix).
		 * @param \WC_Order             $order Order.
		 */
		/**
		 * What the filter returned: a callback may return anything.
		 *
		 * @var mixed $filtered
		 */
		$filtered = apply_filters( 'cucp_order_attribution', $data, $order );
		return array_map( static fn( $value ): string => is_scalar( $value ) ? (string) $value : '', is_array( $filtered ) ? $filtered : $data );
	}

	/**
	 * Save the attribution through WooCommerce, like its own checkout. Skipped when WooCommerce
	 * has no Order Attribution, or the order already has attribution.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function record_attribution( \WC_Order $order ): void {
		if ( ! function_exists( 'wc_get_container' ) || ! class_exists( OrderAttributionController::class ) ) {
			return;
		}
		try {
			$controller = wc_get_container()->get( OrderAttributionController::class );
			if ( $controller->has_attribution( $order ) ) {
				return;
			}
			// Every field is set (unset ones '(none)', as on WooCommerce's checkout): the listener
			// reads each one without checking that it exists.
			$data = array_merge( array_fill_keys( (array) $controller->get_field_names(), '(none)' ), self::data( $order ) );
		} catch ( \Throwable $e ) {
			return;
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own hook, documented in its OrderAttributionController.
		do_action( 'woocommerce_order_save_attribution_data', $order, $data );
	}
}
