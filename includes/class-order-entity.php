<?php
/**
 * UCP order entity (dev.ucp.shopping.order, 2026-04-08) built from a WooCommerce order.
 *
 * Every order webhook carries this full, current snapshot (not a delta). Fulfillment events and
 * adjustments are append-only lists kept in order meta.
 * https://developers.google.com/merchant/ucp/implementation/2026-04-08/order-lifecycle
 * https://ucp.dev/specification/shopping/order/
 *
 * @package Coalition\GoogleUCP
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the UCP order object and records fulfillment events / adjustments.
 */
final class OrderEntity {

	public const EVENTS_META      = '_cucp_fulfillment_events';
	public const ADJUSTMENTS_META = '_cucp_adjustments';
	public const LINE_ID_META     = '_cucp_line_item_id';
	public const ITEM_ID_META     = '_cucp_item_id';

	/**
	 * Fulfillment event types after which the line items count as fulfilled.
	 */
	private const FULFILLED_TYPES = [ 'shipped', 'in_transit', 'delivered' ];

	/**
	 * Google's maximum length for a fulfillment expectation description.
	 */
	private const MAX_DESCRIPTION = 200;

	/**
	 * Full UCP order object.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	public static function build( \WC_Order $order ): array {
		$currency  = $order->get_currency();
		$canceled  = 'cancelled' === $order->get_status();
		$events    = self::events( $order );
		$fulfilled = (bool) array_intersect( self::FULFILLED_TYPES, array_column( $events, 'type' ) );
		// Tax-inclusive stores show prices with tax everywhere (see totals()).
		$inclusive = wc_tax_enabled() && $order->get_prices_include_tax();

		$line_items = [];
		$expected   = [];
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$original = (int) $item->get_quantity();
			// Refunds and returns are adjustments; only a cancellation removes the line.
			$total = $canceled ? 0 : $original;
			$done     = $fulfilled ? $total : 0;
			$line_id  = self::line_id( $item );
			$line_sub = (float) $item->get_subtotal() + ( $inclusive ? (float) $item->get_subtotal_tax() : 0.0 );
			$line_tot = (float) $item->get_total() + ( $inclusive ? (float) $item->get_total_tax() : 0.0 );

			$line_items[] = [
				'id'       => $line_id,
				'item'     => [
					'id'    => self::item_id( $item ),
					'title' => $item->get_name(),
					'price' => Money::to_minor( $original > 0 ? $line_sub / $original : 0.0, $currency ),
				],
				'quantity' => [
					'original'  => $original,
					'total'     => $total,
					'fulfilled' => $done,
				],
				'totals'   => [
					[
						'type'   => 'subtotal',
						'amount' => Money::to_minor( $line_sub, $currency ),
					],
					[
						'type'   => 'total',
						'amount' => Money::to_minor( $line_tot, $currency ),
					],
				],
				'status'   => self::line_status( $total, $done ),
			];
			$expected[]   = [
				'id'       => $line_id,
				'quantity' => $original,
			];
		}

		$entity = [
			'ucp'           => [
				'version'      => Discovery::UCP_VERSION,
				'capabilities' => [
					'dev.ucp.shopping.order' => [ Discovery::capability_entry( 'order' ) ],
				],
			],
			'id'            => (string) $order->get_id(),
			'label'         => (string) $order->get_order_number(),
			'checkout_id'   => (string) $order->get_meta( '_cucp_session_id' ),
			'permalink_url' => self::permalink( $order ),
			'currency'      => $currency,
			'line_items'    => $line_items,
			'fulfillment'   => [
				'expectations' => [ self::expectation( $order, $expected ) ],
				'events'       => $events,
			],
			'totals'        => self::totals( $order ),
		];

		$adjustments = self::adjustments( $order );
		if ( ! empty( $adjustments ) ) {
			$entity['adjustments'] = $adjustments;
		}

		/**
		 * Filter the UCP order entity sent in order webhooks.
		 *
		 * @param array     $entity Order entity.
		 * @param \WC_Order $order  WooCommerce order.
		 */
		return (array) apply_filters( 'cucp_order_entity', $entity, $order );
	}

	/**
	 * Append a fulfillment event (shipped, delivered, canceled, ...) and save the order.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $type   Event type.
	 * @param array     $fields Optional: tracking_number, tracking_url, carrier, description.
	 * @return array The event.
	 */
	public static function add_fulfillment_event( \WC_Order $order, string $type, array $fields = [] ): array {
		$events = self::events( $order );
		$clean  = [];
		foreach ( [ 'tracking_number', 'tracking_url', 'carrier', 'description' ] as $key ) {
			if ( ! empty( $fields[ $key ] ) ) {
				$clean[ $key ] = 'tracking_url' === $key ? esc_url_raw( (string) $fields[ $key ] ) : sanitize_text_field( (string) $fields[ $key ] );
			}
		}
		// Tracking for a shipment already reported: the shipped event without tracking (or with the
		// same tracking number) gets the tracking, so the order Google receives has one shipped
		// event, not a second one next to the incomplete first (review round 4, F).
		if ( 'shipped' === $type && ! empty( $clean['tracking_number'] ) ) {
			for ( $i = count( $events ) - 1; $i >= 0; $i-- ) {
				$known = $events[ $i ];
				if ( 'shipped' !== ( $known['type'] ?? '' ) ) {
					continue;
				}
				$missing = empty( $known['tracking_number'] ) || empty( $known['tracking_url'] );
				if ( $missing || (string) $known['tracking_number'] === $clean['tracking_number'] ) {
					$events[ $i ] = array_merge( $known, $clean );
					$order->update_meta_data( self::EVENTS_META, $events );
					$order->save_meta_data();
					return $events[ $i ];
				}
			}
		}
		$event    = [
			'id'          => sprintf( 'ful_%d_%d', $order->get_id(), count( $events ) + 1 ),
			'occurred_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'type'        => sanitize_key( $type ),
			'line_items'  => self::all_lines( $order ),
		] + $clean;
		$events[] = $event;
		$order->update_meta_data( self::EVENTS_META, $events );
		$order->save_meta_data();
		return $event;
	}

	/**
	 * Append an adjustment (refund, return, dispute, cancellation, ...) and save the order.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $type   One of Google's allowed types.
	 * @param array     $fields Optional: amount_minor (signed), line_items, description, status, id.
	 * @return array The adjustment.
	 */
	public static function add_adjustment( \WC_Order $order, string $type, array $fields = [] ): array {
		$adjustments = self::adjustments( $order );
		// Every call appends its own entry: an id the caller reuses (e.g. a status change of the
		// same dispute) gets a suffix, so ids stay unique in the order and as Webhook-Ids.
		$id    = (string) ( $fields['id'] ?? sprintf( 'adj_%d_%d', $order->get_id(), count( $adjustments ) + 1 ) );
		$taken = array_map( 'strval', array_column( $adjustments, 'id' ) );
		if ( in_array( $id, $taken, true ) ) {
			$n = 2;
			while ( in_array( $id . '-' . $n, $taken, true ) ) {
				++$n;
			}
			$id .= '-' . $n;
		}
		$adjustment = [
			'id'          => $id,
			'type'        => sanitize_key( $type ),
			'occurred_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'status'      => (string) ( $fields['status'] ?? 'completed' ),
		];
		if ( ! empty( $fields['line_items'] ) ) {
			$adjustment['line_items'] = $fields['line_items'];
		}
		if ( isset( $fields['amount_minor'] ) ) {
			$adjustment['totals'] = [
				[
					'type'   => 'total',
					'amount' => (int) $fields['amount_minor'],
				],
			];
		}
		if ( ! empty( $fields['description'] ) ) {
			$adjustment['description'] = sanitize_text_field( (string) $fields['description'] );
		}
		$adjustments[] = $adjustment;
		$order->update_meta_data( self::ADJUSTMENTS_META, $adjustments );
		$order->save_meta_data();
		return $adjustment;
	}

	/**
	 * Recorded fulfillment events.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<int, array>
	 */
	public static function events( \WC_Order $order ): array {
		$events = $order->get_meta( self::EVENTS_META );
		return is_array( $events ) ? array_values( $events ) : [];
	}

	/**
	 * Recorded adjustments.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<int, array>
	 */
	public static function adjustments( \WC_Order $order ): array {
		$adjustments = $order->get_meta( self::ADJUSTMENTS_META );
		return is_array( $adjustments ) ? array_values( $adjustments ) : [];
	}

	/**
	 * Line references for every product line, with quantities.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<int, array{id: string, quantity: int}>
	 */
	public static function all_lines( \WC_Order $order ): array {
		$lines = [];
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$lines[] = [
					'id'       => self::line_id( $item ),
					'quantity' => (int) $item->get_quantity(),
				];
			}
		}
		return $lines;
	}

	/**
	 * UCP line id: the checkout line id stored at order creation, else derived from the item.
	 *
	 * @param \WC_Order_Item_Product $item Order item.
	 * @return string
	 */
	public static function line_id( \WC_Order_Item_Product $item ): string {
		$stored = (string) $item->get_meta( self::LINE_ID_META );
		return '' !== $stored ? $stored : 'li_wc_' . $item->get_id();
	}

	/**
	 * Item id as the platform knows it (checkout item.id), else the product or variation id.
	 *
	 * @param \WC_Order_Item_Product $item Order item.
	 * @return string
	 */
	private static function item_id( \WC_Order_Item_Product $item ): string {
		$stored = (string) $item->get_meta( self::ITEM_ID_META );
		if ( '' !== $stored ) {
			return $stored;
		}
		return (string) ( $item->get_variation_id() ?: $item->get_product_id() );
	}

	/**
	 * Line status derived from quantities (UCP order spec).
	 *
	 * @param int $total     Current quantity.
	 * @param int $fulfilled Fulfilled quantity.
	 * @return string
	 */
	private static function line_status( int $total, int $fulfilled ): string {
		if ( 0 === $total ) {
			return 'removed';
		}
		if ( $fulfilled >= $total ) {
			return 'fulfilled';
		}
		return $fulfilled > 0 ? 'partial' : 'processing';
	}

	/**
	 * The single fulfillment expectation of a checkout order.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $lines Line references.
	 * @return array
	 */
	private static function expectation( \WC_Order $order, array $lines ): array {
		$shipping_items = $order->get_items( 'shipping' );
		$method_type    = ( ! empty( $shipping_items ) || $order->has_shipping_address() ) ? 'shipping' : 'digital';
		$description    = '';
		foreach ( $shipping_items as $shipping_item ) {
			$description = (string) $shipping_item->get_name();
			break;
		}

		$expectation = [
			'id'          => 'exp_1',
			'line_items'  => $lines,
			'method_type' => $method_type,
			'destination' => (object) self::address( $order ),
		];
		if ( '' !== $description ) {
			$expectation['description'] = mb_substr( $description, 0, self::MAX_DESCRIPTION );
		}
		return $expectation;
	}

	/**
	 * Shipping address in UCP postal fields (falls back to billing for digital orders).
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	private static function address( \WC_Order $order ): array {
		$type    = $order->has_shipping_address() ? 'shipping' : 'billing';
		$get     = static fn( string $field ): string => (string) $order->{"get_{$type}_{$field}"}();
		$street  = $get( 'address_1' );
		$address = [
			'first_name'       => $get( 'first_name' ),
			'last_name'        => $get( 'last_name' ),
			'street_address'   => $street,
			'extended_address' => $get( 'address_2' ),
			'address_locality' => $get( 'city' ),
			'address_region'   => $get( 'state' ),
			'postal_code'      => $get( 'postcode' ),
			'address_country'  => $get( 'country' ),
		];
		return array_filter( $address, static fn( $value ) => '' !== $value );
	}

	/**
	 * Order totals in minor units: subtotal, discount (negative), fulfillment, one fee line per
	 * WooCommerce fee, tax, total. The parts add up to the total.
	 *
	 * Tax-inclusive stores (WooCommerce "prices entered with tax"): Google's "Tax-inclusive
	 * pricing" rules: the subtotal includes tax ("Subtotal (including taxes)"), and there is no
	 * separate tax entry; discounts, shipping and fees are shown with their tax too.
	 * https://developers.google.com/merchant/ucp/guides/overview/order-lifecycle
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	private static function totals( \WC_Order $order ): array {
		$currency  = $order->get_currency();
		$minor     = static fn( float $amount ): int => Money::to_minor( $amount, $currency );
		$inclusive = wc_tax_enabled() && $order->get_prices_include_tax();

		$subtotal = (float) $order->get_subtotal();
		if ( $inclusive ) {
			foreach ( $order->get_items() as $item ) {
				$subtotal += $item instanceof \WC_Order_Item_Product ? (float) $item->get_subtotal_tax() : 0.0;
			}
		}
		$discount = (float) $order->get_discount_total() + ( $inclusive ? (float) $order->get_discount_tax() : 0.0 );
		$shipping = (float) $order->get_shipping_total() + ( $inclusive ? (float) $order->get_shipping_tax() : 0.0 );

		$parts = [];
		if ( $discount > 0 ) {
			$parts[] = [
				'type'   => 'discount',
				'amount' => -1 * $minor( $discount ),
			];
		}
		if ( ! empty( $order->get_items( 'shipping' ) ) ) {
			$fulfillment = [
				'type'   => 'fulfillment',
				'amount' => $minor( $shipping ),
			];
			if ( $inclusive ) {
				// Tax-inclusive: Google asks for a display_text on the fulfillment line too (review round 4, D).
				$fulfillment['display_text'] = __( 'Shipping', 'coalition-google-ucp' );
			}
			$parts[] = $fulfillment;
		}
		foreach ( $order->get_fees() as $fee ) {
			$parts[] = [
				'type'         => 'fee',
				'display_text' => (string) $fee->get_name(),
				'amount'       => $minor( (float) $fee->get_total() + ( $inclusive ? (float) $fee->get_total_tax() : 0.0 ) ),
			];
		}
		if ( wc_tax_enabled() && ! $inclusive ) {
			$parts[] = [
				'type'   => 'tax',
				'amount' => $minor( (float) $order->get_total_tax() ),
			];
		}

		$total          = $minor( (float) $order->get_total() );
		$subtotal_minor = $minor( $subtotal );
		// Each part is rounded on its own: a cent of rounding goes to the subtotal so the parts
		// add up to the total. A larger gap is real and left visible.
		$gap = $total - $subtotal_minor - array_sum( array_column( $parts, 'amount' ) );
		if ( 0 !== $gap && abs( $gap ) <= count( $parts ) + 1 ) {
			$subtotal_minor += $gap;
		}

		$first = [
			'type'   => 'subtotal',
			'amount' => $subtotal_minor,
		];
		if ( $inclusive ) {
			$first['display_text'] = __( 'Subtotal (including taxes)', 'coalition-google-ucp' );
		}
		return array_merge(
			[ $first ],
			$parts,
			[
				[
					'type'   => 'total',
					'amount' => $total,
				],
			]
		);
	}

	/**
	 * Link to the order on the store: WooCommerce's order-received page with the order key, which
	 * guests can open without logging in (WooCommerce may ask for the billing email first).
	 * https://developers.google.com/merchant/ucp/implementation/2026-04-08/order-lifecycle (permalink_url)
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	public static function permalink( \WC_Order $order ): string {
		/**
		 * Filter the order permalink sent to Google.
		 *
		 * @param string    $url   URL.
		 * @param \WC_Order $order Order.
		 */
		return (string) apply_filters( 'cucp_order_permalink', $order->get_checkout_order_received_url(), $order );
	}
}
