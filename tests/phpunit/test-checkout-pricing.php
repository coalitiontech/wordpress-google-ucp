<?php
/**
 * Steps 4 and 5: checkout payload shape (minor units, totals[], statuses, line ids) and prices,
 * coupons, shipping, tax and stock computed by WooCommerce, re-priced at /complete.
 *
 * @package Coalition\GoogleUCP
 */

class Test_Checkout_Pricing extends Cucp_Test_Case {

	/**
	 * Mug, 12.00.
	 *
	 * @var WC_Product_Simple
	 */
	private WC_Product_Simple $mug;

	public function set_up(): void {
		parent::set_up();
		$this->mug = new WC_Product_Simple();
		$this->mug->set_name( 'Mug' );
		$this->mug->set_regular_price( '12.00' );
		$this->mug->set_status( 'publish' );
		$this->mug->save();
	}

	public function tear_down(): void {
		update_option( 'woocommerce_calc_taxes', 'no' );
		parent::tear_down();
	}

	/**
	 * A shipping zone with one method.
	 *
	 * @param string $location Location code.
	 * @param string $type     country|state.
	 * @param array  $methods  method id => settings.
	 */
	private function zone( string $location, string $type, array $methods ): void {
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( $location );
		$zone->add_location( $location, $type );
		$zone->save();
		foreach ( $methods as $method => $settings ) {
			$instance = $zone->add_shipping_method( $method );
			update_option( 'woocommerce_' . $method . '_' . $instance . '_settings', $settings + [ 'enabled' => 'yes' ] );
		}
		WC_Cache_Helper::get_transient_version( 'shipping', true );
	}

	/**
	 * Amount of a totals[] entry.
	 *
	 * @param array  $data Response.
	 * @param string $type Type.
	 * @return int|null
	 */
	private function total( array $data, string $type ): ?int {
		foreach ( $data['totals'] as $entry ) {
			if ( $type === $entry['type'] ) {
				return (int) $entry['amount'];
			}
		}
		return null;
	}

	/**
	 * Update body for 2 mugs shipped to California.
	 *
	 * @param array $overrides Top-level overrides.
	 * @return array
	 */
	private function body( array $overrides = [] ): array {
		return array_replace(
			[
				'line_items'  => [ [ 'item' => [ 'id' => (string) $this->mug->get_id() ], 'quantity' => 2 ] ],
				'buyer'       => [ 'email' => 'a@example.org', 'first_name' => 'Ann' ],
				'fulfillment' => [ 'methods' => [ [ 'type' => 'shipping', 'destinations' => [ [ 'id' => 'd1', 'street_address' => '1 Main', 'address_locality' => 'LA', 'address_region' => 'CA', 'postal_code' => '90210', 'address_country' => 'us' ] ] ] ] ],
			],
			$overrides
		);
	}

	public function test_create_returns_the_ucp_shape_in_minor_units(): void {
		$response = $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $this->mug->get_id() ], 'quantity' => 2 ] ] ] );
		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data();

		$this->assertSame( '2026-04-08', $data['ucp']['version'] );
		$this->assertSame( 'incomplete', $data['status'], 'No buyer or address yet.' );
		$this->assertSame( 'USD', $data['currency'] );
		$this->assertMatchesRegularExpression( '/^li_[a-z0-9]{10}$/', $data['line_items'][0]['id'] );
		$this->assertSame( (string) $this->mug->get_id(), $data['line_items'][0]['item']['id'] );
		$this->assertSame( 'Mug', $data['line_items'][0]['item']['title'] );
		$this->assertSame( 1200, $data['line_items'][0]['item']['price'] );
		$this->assertSame( 2400, $this->total( $data, 'subtotal' ) );
		$this->assertSame( 'total', end( $data['totals'] )['type'] );
		$this->assertNotEmpty( wp_list_filter( $data['links'], [ 'type' => 'privacy_policy' ] ) );
	}

	public function test_update_keeps_line_ids_applies_coupons_shipping_and_reports_bad_codes(): void {
		$this->zone( 'US', 'country', [ 'flat_rate' => [ 'title' => 'Flat', 'cost' => '7.50' ] ] );
		$coupon = new WC_Coupon();
		$coupon->set_code( 'ten' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();
		$expired = new WC_Coupon();
		$expired->set_code( 'old' );
		$expired->set_amount( 5 );
		$expired->set_date_expires( time() - DAY_IN_SECONDS );
		$expired->save();

		$created = $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $this->mug->get_id() ], 'quantity' => 2 ] ] ] )->get_data();
		$line_id = $created['line_items'][0]['id'];
		$body    = $this->body( [ 'discounts' => [ 'codes' => [ 'ten', 'bogus', 'old' ] ] ] );
		$body['line_items'][0]['id'] = $line_id;
		$data = $this->rest( 'PUT', '/ucp/v1/checkout-sessions/' . $created['id'], $body )->get_data();

		$this->assertSame( $line_id, $data['line_items'][0]['id'] );
		$this->assertSame( 'ready_for_complete', $data['status'] );
		$this->assertSame( 2400, $this->total( $data, 'subtotal' ) );
		$this->assertSame( -240, $this->total( $data, 'discount' ) );
		$this->assertSame( 750, $this->total( $data, 'fulfillment' ) );
		$this->assertSame( 2910, $this->total( $data, 'total' ) );

		$warnings = array_column( $data['messages'], 'code', 'path' );
		$this->assertSame( 'discount_code_invalid', $warnings['$.discounts.codes[1]'] ?? null );
		$this->assertSame( 'discount_code_expired', $warnings['$.discounts.codes[2]'] ?? null );
		$this->assertArrayNotHasKey( '$.discounts.codes[0]', $warnings );
	}

	public function test_tax_and_formula_shipping_come_from_woocommerce(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		WC_Tax::_insert_tax_rate(
			[
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CA',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'CA',
				'tax_rate_priority' => 1,
				'tax_rate_shipping' => 1,
				'tax_rate_class'    => '',
			]
		);
		$this->zone( 'US:CA', 'state', [ 'flat_rate' => [ 'title' => 'Flat', 'cost' => '5 + [qty]', 'tax_status' => 'taxable' ] ] );

		$created = $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $this->mug->get_id() ], 'quantity' => 2 ] ] ] )->get_data();
		$data    = $this->rest( 'PUT', '/ucp/v1/checkout-sessions/' . $created['id'], $this->body() )->get_data();

		$this->assertSame( 2400, $this->total( $data, 'subtotal' ) );
		$this->assertSame( 700, $this->total( $data, 'fulfillment' ), '5 + 2 items.' );
		$this->assertSame( 310, $this->total( $data, 'tax' ), '10% of 24.00 + 7.00.' );
		$this->assertSame( 3410, $this->total( $data, 'total' ) );
	}

	public function test_address_without_a_shipping_zone_is_address_undeliverable(): void {
		$this->zone( 'US:CA', 'state', [ 'flat_rate' => [ 'title' => 'Flat', 'cost' => '5' ] ] );
		$created = $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $this->mug->get_id() ], 'quantity' => 1 ] ] ] )->get_data();
		$body    = $this->body();
		$body['fulfillment']['methods'][0]['destinations'][0]['address_region'] = 'NY';
		$data = $this->rest( 'PUT', '/ucp/v1/checkout-sessions/' . $created['id'], $body )->get_data();

		$this->assertNotSame( 'ready_for_complete', $data['status'] );
		$this->assertContains( 'address_undeliverable', array_column( $data['messages'], 'code' ) );
	}

	public function test_quantity_above_stock_is_quantity_invalid_limit_exceeded(): void {
		$this->zone( 'US', 'country', [ 'flat_rate' => [ 'title' => 'Flat', 'cost' => '5' ] ] );
		$this->mug->set_manage_stock( true );
		$this->mug->set_stock_quantity( 3 );
		$this->mug->save();
		$created = $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $this->mug->get_id() ], 'quantity' => 1 ] ] ] )->get_data();
		$body    = $this->body();
		$body['line_items'][0]['quantity'] = 5;
		$data = $this->rest( 'PUT', '/ucp/v1/checkout-sessions/' . $created['id'], $body )->get_data();

		// Some stock is left: the buyer can lower the quantity (recoverable, pointing at it).
		$message = $data['messages'][0] ?? [];
		$this->assertSame( 'quantity_invalid_limit_exceeded', $message['code'] ?? null );
		$this->assertSame( 'recoverable', $message['severity'] ?? null );
		$this->assertSame( '$.checkout.line_items[0].quantity', $message['path'] ?? null );
		$this->assertStringContainsString( 'Only 3 ', $message['content'] ?? '' );
	}

	public function test_more_than_one_of_a_sold_individually_item_is_quantity_invalid_limit_exceeded(): void {
		$this->mug->set_sold_individually( true );
		$this->mug->save();
		$data = $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $this->mug->get_id() ], 'quantity' => 2 ] ] ] )->get_data();

		$this->assertSame( 'quantity_invalid_limit_exceeded', $data['messages'][0]['code'] ?? null );
		$this->assertStringContainsString( 'Only 1 ', $data['messages'][0]['content'] ?? '' );
	}

	public function test_no_stock_left_stays_out_of_stock(): void {
		$this->mug->set_manage_stock( true );
		$this->mug->set_stock_quantity( 0 );
		$this->mug->save();
		$data = $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $this->mug->get_id() ], 'quantity' => 2 ] ] ] )->get_data();

		$this->assertSame( 'out_of_stock', $data['messages'][0]['code'] ?? null );
	}

	public function test_price_change_before_complete_is_totals_changed_and_nothing_is_charged(): void {
		$this->zone( 'US', 'country', [ 'flat_rate' => [ 'title' => 'Flat', 'cost' => '5' ] ] );
		$adapter = new Cucp_Fake_Real_Adapter();
		$this->use_adapter( $adapter );
		$created = $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $this->mug->get_id() ], 'quantity' => 2 ] ] ] )->get_data();
		$this->rest( 'PUT', '/ucp/v1/checkout-sessions/' . $created['id'], $this->body() );
		$before = $this->count_orders();

		$this->mug->set_regular_price( '13.00' );
		$this->mug->save();
		$first = $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $created['id'] . '/complete', $this->complete_body() )->get_data();

		$this->assertNotSame( 'completed', $first['status'] );
		$this->assertContains( 'totals_changed', array_column( $first['messages'], 'code' ) );
		$this->assertSame( 3100, $this->total( $first, 'total' ), 'New total shown: 2 x 13.00 + 5.00.' );
		$this->assertSame( 0, $adapter->charges );
		$this->assertSame( $before, $this->count_orders() );

		$second = $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $created['id'] . '/complete', $this->complete_body() )->get_data();
		$this->assertSame( 'completed', $second['status'] );
		$this->assertEqualsWithDelta( 31.0, (float) wc_get_order( (int) $second['order']['id'] )->get_total(), 0.001 );
	}

	public function test_complete_is_idempotent_and_the_order_matches_the_session(): void {
		$this->zone( 'US', 'country', [ 'flat_rate' => [ 'title' => 'Flat', 'cost' => '7.50' ] ] );
		$adapter = new Cucp_Fake_Real_Adapter();
		$this->use_adapter( $adapter );
		$created = $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $this->mug->get_id() ], 'quantity' => 2 ] ] ] )->get_data();
		$this->rest( 'PUT', '/ucp/v1/checkout-sessions/' . $created['id'], $this->body() );

		$first  = $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $created['id'] . '/complete', $this->complete_body() )->get_data();
		$second = $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $created['id'] . '/complete', $this->complete_body() )->get_data();

		$this->assertSame( 'completed', $first['status'] );
		$this->assertSame( 'completed', $second['status'] );
		$this->assertSame( $first['order']['id'], $second['order']['id'] );
		$this->assertSame( 1, $adapter->charges );

		$order = wc_get_order( (int) $first['order']['id'] );
		$this->assertEqualsWithDelta( 31.5, (float) $order->get_total(), 0.001 );
		$this->assertEqualsWithDelta( 7.5, (float) $order->get_shipping_total(), 0.001 );
		$this->assertSame( 'a@example.org', $order->get_billing_email() );
		$this->assertSame( $created['id'], $order->get_meta( '_cucp_session_id' ) );
	}

	public function test_cancel_closes_the_session(): void {
		$created = $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $this->mug->get_id() ], 'quantity' => 1 ] ] ] )->get_data();
		$data    = $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $created['id'] . '/cancel' )->get_data();
		$this->assertSame( 'canceled', $data['status'] );
		$this->assertSame( 409, $this->rest( 'PUT', '/ucp/v1/checkout-sessions/' . $created['id'], $this->body() )->get_status() );
	}

	public function test_incomplete_checkout_says_what_is_missing(): void {
		$this->zone( 'US', 'country', [ 'flat_rate' => [ 'title' => 'Flat', 'cost' => '5' ] ] );
		$created  = $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $this->mug->get_id() ], 'quantity' => 1 ] ] ] )->get_data();
		$messages = array_column( $created['messages'], null, 'code' );
		$this->assertSame( '$.buyer.email', $messages['missing_buyer_info']['path'] );
		$this->assertSame( 'recoverable', $messages['missing_buyer_info']['severity'] );
		$this->assertArrayHasKey( 'missing_fulfillment_info', $messages );

		$done = $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $created['id'] . '/complete', $this->complete_body() );
		$this->assertSame( 200, $done->get_status() );
		$this->assertSame( 'incomplete', $done->get_data()['status'] );
		$this->assertContains( 'missing_fulfillment_info', array_column( $done->get_data()['messages'], 'code' ), '/complete on an incomplete checkout explains why.' );
	}

	public function test_discount_codes_are_echoed_as_sent(): void {
		$coupon = new WC_Coupon();
		$coupon->set_code( 'ten' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();
		$data = $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $this->mug->get_id() ], 'quantity' => 1 ] ], 'discounts' => [ 'codes' => [ 'TEN' ] ] ] )->get_data();
		$this->assertSame( [ 'TEN' ], $data['discounts']['codes'] );
		$this->assertSame( 'TEN', $data['discounts']['applied'][0]['code'] );
	}

	public function test_pricing_leaves_no_cart_session_hooks_behind(): void {
		$count = static function (): int {
			global $wp_filter;
			$n = 0;
			foreach ( $wp_filter as $wp_hook ) {
				foreach ( $wp_hook->callbacks as $callbacks ) {
					foreach ( $callbacks as $callback ) {
						$n += (int) ( is_array( $callback['function'] ) && $callback['function'][0] instanceof WC_Cart_Session );
					}
				}
			}
			return $n;
		};
		$before = $count();
		$this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $this->mug->get_id() ], 'quantity' => 1 ] ] ] );
		$this->assertSame( $before, $count(), 'A leftover shutdown hook of the throwaway cart is a fatal error (HTTP 500) on REST requests.' );
	}

	public function test_closed_checkouts_do_not_ask_for_missing_information(): void {
		$created  = $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $this->mug->get_id() ], 'quantity' => 1 ] ] ] )->get_data();
		$canceled = $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $created['id'] . '/cancel' )->get_data();
		$this->assertSame( 'canceled', $canceled['status'] );
		$this->assertNotContains( 'missing_buyer_info', array_column( $canceled['messages'] ?? [], 'code' ) );
	}

	public function test_unknown_session_is_404(): void {
		$this->assertSame( 404, $this->rest( 'GET', '/ucp/v1/checkout-sessions/chk_missing' )->get_status() );
	}
}
