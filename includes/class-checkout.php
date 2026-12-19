<?php
/**
 * Serializer: internal session state to the UCP 2026-04-08 checkout object.
 *
 * Specs: https://ucp.dev/2026-04-08/specification/checkout/
 * https://ucp.dev/2026-04-08/specification/fulfillment/
 * https://ucp.dev/2026-04-08/specification/discount/
 * https://developers.google.com/merchant/ucp/implementation/2026-04-08/native-checkout-api
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

final class Checkout {

	/**
	 * The `ucp` response envelope: version, status, capabilities used, payment handlers.
	 *
	 * @param string $status success | error.
	 * @return array
	 */
	public static function envelope( string $status = 'success' ): array {
		$version = Discovery::UCP_VERSION;
		$capabilities = [ 'dev.ucp.shopping.checkout' => [ Discovery::capability_entry( 'checkout' ) ] ];
		if ( Options::enabled( 'cap_fulfillment' ) ) {
			$capabilities['dev.ucp.shopping.fulfillment'] = [ Discovery::capability_entry( 'fulfillment', 'dev.ucp.shopping.checkout' ) ];
		}
		if ( Options::enabled( 'cap_discount' ) ) {
			$capabilities['dev.ucp.shopping.discount'] = [ Discovery::capability_entry( 'discount', 'dev.ucp.shopping.checkout' ) ];
		}
		return [
			'version'          => $version,
			'status'           => $status,
			'capabilities'     => $capabilities,
			'payment_handlers' => Discovery::get_payment_handlers(),
		];
	}

	/**
	 * Build the checkout response object.
	 *
	 * @param array $session Internal session (SessionManager).
	 * @return array
	 */
	public static function to_response( array $session ): array {
		$amounts = $session['amounts'] ?? [];

		$response = [
			'ucp'        => self::envelope(),
			'id'         => (string) $session['id'],
			'status'     => (string) $session['status'],
			'currency'   => (string) ( $session['currency'] ?? get_woocommerce_currency() ),
			'line_items' => array_map( [ self::class, 'line_item' ], $session['line_items'] ?? [] ),
		];

		if ( ! empty( $session['buyer'] ) ) {
			$response['buyer'] = $session['buyer'];
		}

		if ( ! empty( $session['needs_shipping'] ) ) {
			$response['fulfillment'] = self::fulfillment( $session );
		}

		if ( ! empty( $session['discount_codes'] ) ) {
			$response['discounts'] = [
				'codes'   => array_values( $session['discount_codes'] ),
				'applied' => array_values( $session['discounts_applied'] ?? [] ),
			];
		}

		$response['totals'] = self::totals( $amounts, ! empty( $session['needs_shipping'] ) );

		$messages = $session['messages'] ?? [];
		if ( in_array( $session['status'], [ SessionManager::STATUS_COMPLETED, SessionManager::STATUS_CANCELED ], true ) ) {
			// A closed checkout needs nothing more: drop the "missing information" prompts.
			$messages = array_filter( $messages, static fn( $m ) => ! str_starts_with( (string) ( $m['code'] ?? '' ), 'missing_' ) );
		}
		if ( ! empty( $messages ) ) {
			$response['messages'] = array_values( $messages );
		}

		$response['links'] = self::links();

		if ( ! empty( $session['expires_at'] ) && ! in_array( $session['status'], [ SessionManager::STATUS_COMPLETED, SessionManager::STATUS_CANCELED ], true ) ) {
			$response['expires_at'] = (string) $session['expires_at'];
		}

		// Where the buyer can carry on at the store while the checkout is open (handoff and
		// recovery; see https://ucp.dev/2026-04-08/specification/checkout/ ).
		if ( ! in_array( $session['status'], [ SessionManager::STATUS_COMPLETED, SessionManager::STATUS_CANCELED ], true ) ) {
			$continue_url = self::continue_url( $session );
			if ( '' !== $continue_url ) {
				$response['continue_url'] = $continue_url;
			}
		}

		// The confirmed instrument (Google: "echoing instrument metadata and billing address, without
		// the sensitive credential token or signals").
		// (see https://developers.google.com/merchant/ucp/implementation/2026-04-08/native-checkout-api ).
		if ( SessionManager::STATUS_COMPLETED === $session['status'] && ! empty( $session['payment_instrument'] ) && is_array( $session['payment_instrument'] ) ) {
			$response['payment'] = [ 'instruments' => [ self::confirmed_instrument( $session['payment_instrument'] ) ] ];
		}

		if ( SessionManager::STATUS_COMPLETED === $session['status'] && ! empty( $session['order_id'] ) ) {
			$order = wc_get_order( (int) $session['order_id'] );
			if ( $order ) {
				$response['order'] = [
					'id'            => (string) $order->get_id(),
					'label'         => (string) $order->get_order_number(),
					'permalink_url' => OrderEntity::permalink( $order ),
				];
			}
		}

		return $response;
	}

	/**
	 * Store page where the buyer can carry on: the product of a single-item checkout, else the
	 * shop page (the home page when there is none). Absolute URL; '' when none can be built.
	 *
	 * @param array $session Internal session ([] for a request that has no checkout).
	 * @return string
	 */
	public static function continue_url( array $session = [] ): string {
		$url   = '';
		$items = array_values( (array) ( $session['line_items'] ?? [] ) );
		if ( 1 === count( $items ) && ! empty( $items[0]['product_id'] ) ) {
			$product = wc_get_product( (int) $items[0]['product_id'] );
			if ( $product instanceof \WC_Product ) {
				$url = (string) $product->get_permalink();
			}
		}
		if ( '' === $url ) {
			$url = (string) wc_get_page_permalink( 'shop' );
		}
		/**
		 * Filter the continue_url of a checkout (or of an error response, session []).
		 *
		 * @param string $url     Absolute URL ('' to leave it out).
		 * @param array  $session Internal session, or [].
		 */
		$url = esc_url_raw( (string) apply_filters( 'cucp_continue_url', $url, $session ), [ 'http', 'https' ] );
		return str_starts_with( $url, 'http' ) ? $url : '';
	}

	/**
	 * The public part of a payment instrument from /complete: id, handler_id, type, selected,
	 * display (brand, last_digits, description, card_art) and billing_address. Never the
	 * credential, its token, or signals; unknown keys are dropped.
	 *
	 * @param array $instrument Instrument as sent (or as stored).
	 * @return array
	 */
	public static function confirmed_instrument( array $instrument ): array {
		$clean = [];
		foreach ( [ 'id', 'handler_id', 'type' ] as $key ) {
			if ( isset( $instrument[ $key ] ) && is_scalar( $instrument[ $key ] ) && '' !== (string) $instrument[ $key ] ) {
				$clean[ $key ] = sanitize_text_field( (string) $instrument[ $key ] );
			}
		}
		$clean['selected'] = true;

		$display = isset( $instrument['display'] ) && is_array( $instrument['display'] ) ? $instrument['display'] : [];
		$shown   = [];
		foreach ( [ 'brand', 'description' ] as $key ) {
			if ( isset( $display[ $key ] ) && is_scalar( $display[ $key ] ) && '' !== (string) $display[ $key ] ) {
				$shown[ $key ] = sanitize_text_field( (string) $display[ $key ] );
			}
		}
		$digits = isset( $display['last_digits'] ) && is_scalar( $display['last_digits'] ) ? preg_replace( '/\D/', '', (string) $display['last_digits'] ) : '';
		if ( '' !== $digits ) {
			$shown['last_digits'] = substr( (string) $digits, -4 ); // Never more than the last four.
		}
		$art = isset( $display['card_art'] ) && is_string( $display['card_art'] ) ? esc_url_raw( $display['card_art'], [ 'https' ] ) : '';
		if ( '' !== $art ) {
			$shown['card_art'] = $art;
		}
		if ( [] !== $shown ) {
			$clean['display'] = $shown;
		}

		if ( isset( $instrument['billing_address'] ) && is_array( $instrument['billing_address'] ) ) {
			$billing = SessionManager::sanitize_address( $instrument['billing_address'] );
			if ( [] !== $billing ) {
				$clean['billing_address'] = $billing;
			}
		}
		return $clean;
	}

	/**
	 * One line item.
	 *
	 * @param array $item Internal line item.
	 * @return array
	 */
	private static function line_item( array $item ): array {
		$entry = [
			'id'       => (string) $item['id'],
			'item'     => [
				'id'    => (string) $item['item_id'],
				'title' => (string) $item['title'],
				'price' => (int) $item['unit_price'],
			],
			'quantity' => (int) $item['quantity'],
			'totals'   => [],
		];
		if ( ! empty( $item['image_url'] ) ) {
			$entry['item']['image_url'] = (string) $item['image_url'];
		}

		$line_total       = (int) $item['unit_price'] * (int) $item['quantity'];
		$entry['totals']  = [
			[
				'type'   => 'subtotal',
				'amount' => $line_total,
			],
			[
				'type'   => 'total',
				'amount' => $line_total,
			],
		];
		return $entry;
	}

	/**
	 * Fulfillment extension: one shipping method, one group (no multi-group support).
	 *
	 * @param array $session Internal session.
	 * @return array
	 */
	private static function fulfillment( array $session ): array {
		$ship_ids = [];
		foreach ( $session['line_items'] ?? [] as $item ) {
			if ( empty( $item['is_virtual'] ) ) {
				$ship_ids[] = (string) $item['id'];
			}
		}

		$method = [
			'id'            => SessionManager::FULFILLMENT_METHOD_ID,
			'type'          => 'shipping',
			'line_item_ids' => $ship_ids,
		];

		if ( ! empty( $session['destination'] ) ) {
			$method['destinations']            = [ $session['destination'] ];
			$method['selected_destination_id'] = (string) $session['destination']['id'];
		}

		$options = [];
		foreach ( $session['fulfillment_options'] ?? [] as $option ) {
			$entry = [
				'id'     => (string) $option['id'],
				'title'  => (string) $option['title'],
				'totals' => [
					[
						'type'   => 'total',
						'amount' => (int) $option['amount'],
					],
				],
			];
			if ( '' !== (string) ( $option['description'] ?? '' ) ) {
				$entry['description'] = (string) $option['description'];
			}
			$options[] = $entry;
		}

		$method['groups'] = [
			[
				'id'                 => SessionManager::FULFILLMENT_GROUP_ID,
				'line_item_ids'      => $ship_ids,
				'options'            => $options,
				'selected_option_id' => $session['selected_fulfillment_option'] ?? null,
			],
		];

		return [ 'methods' => [ $method ] ];
	}

	/**
	 * Checkout totals[]: exactly one subtotal and one total; discounts are negative. Every line
	 * has a display_text (the label Google shows). In a tax-inclusive store (amounts
	 * tax_inclusive) Google's rule applies: the subtotal includes tax with a display_text saying
	 * so, and there is no tax line.
	 * https://developers.google.com/merchant/ucp/implementation/2026-04-08/native-checkout-api
	 *
	 * @param array $amounts        Internal amounts (minor units).
	 * @param bool  $needs_shipping Whether a fulfillment line applies.
	 * @return array
	 */
	private static function totals( array $amounts, bool $needs_shipping ): array {
		$inclusive = ! empty( $amounts['tax_inclusive'] );
		$totals    = [
			[
				'type'         => 'subtotal',
				'display_text' => $inclusive ? __( 'Subtotal (including taxes)', 'coalition-google-ucp' ) : __( 'Subtotal', 'coalition-google-ucp' ),
				'amount'       => (int) ( $amounts['subtotal'] ?? 0 ),
			],
		];
		if ( ! empty( $amounts['discount'] ) ) {
			$totals[] = [
				'type'         => 'discount',
				'display_text' => __( 'Discount', 'coalition-google-ucp' ),
				'amount'       => -1 * (int) $amounts['discount'],
			];
		}
		if ( $needs_shipping ) {
			$totals[] = [
				'type'         => 'fulfillment',
				'display_text' => __( 'Shipping', 'coalition-google-ucp' ),
				'amount'       => (int) ( $amounts['fulfillment'] ?? 0 ),
			];
		}
		if ( ! empty( $amounts['fee'] ) ) {
			$totals[] = [
				'type'         => 'fee',
				'display_text' => __( 'Fees', 'coalition-google-ucp' ),
				'amount'       => (int) $amounts['fee'],
			];
		}
		if ( wc_tax_enabled() && ! $inclusive ) {
			$totals[] = [
				'type'         => 'tax',
				'display_text' => __( 'Tax', 'coalition-google-ucp' ),
				'amount'       => (int) ( $amounts['tax'] ?? 0 ),
			];
		}
		$totals[] = [
			'type'         => 'total',
			'display_text' => __( 'Total', 'coalition-google-ucp' ),
			'amount'       => (int) ( $amounts['total'] ?? 0 ),
		];
		return $totals;
	}

	/**
	 * Links: privacy policy and terms of service (required by Google's checkout UI), each with
	 * a title to show.
	 *
	 * @return array
	 */
	public static function links(): array {
		$settings = Options::all();
		$privacy  = ! empty( $settings['privacy_policy_url'] ) ? $settings['privacy_policy_url'] : get_privacy_policy_url();
		$terms    = ! empty( $settings['terms_of_service_url'] ) ? $settings['terms_of_service_url'] : wc_get_page_permalink( 'terms' );

		$links = [];
		foreach ( [
			'privacy_policy'   => [ $privacy, __( 'Privacy policy', 'coalition-google-ucp' ) ],
			'terms_of_service' => [ $terms, __( 'Terms of service', 'coalition-google-ucp' ) ],
		] as $type => [ $url, $title ] ) {
			$url = esc_url_raw( (string) $url );
			if ( '' !== $url ) {
				$links[] = [
					'type'  => $type,
					'url'   => $url,
					'title' => $title,
				];
			}
		}
		return $links;
	}
}
