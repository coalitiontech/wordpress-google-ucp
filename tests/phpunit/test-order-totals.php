<?php
/**
 * Review finding 3: the WooCommerce order is built from the same calculation as the approved
 * checkout (fees, per-line rounding, tax address, coupons, chosen rate), its total must equal
 * the approved total, and the ORDER total is what is charged. Any mismatch: no charge,
 * totals_changed.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\OrderEntity;
use Coalition\GoogleUCP\Plugin;

class Test_Order_Totals extends Cucp_Test_Case {

	public function set_up(): void {
		parent::set_up();
		if ( ! property_exists( 'WC_Stripe_API', 'calls' ) ) {
			$this->markTestSkipped( 'Needs the Stripe stubs.' );
		}
		WC_Stripe_API::reset();
		WC_Stripe_Helper::$connected = true;
	}

	public function tear_down(): void {
		update_option( 'woocommerce_calc_taxes', 'no' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		WC_Stripe_API::reset();
		parent::tear_down();
	}

	/**
	 * Shipping zone for California with methods.
	 *
	 * @param array $methods method id => settings.
	 * @return string[] Rate ids (method:instance) in order.
	 */
	private function zone( array $methods ): array {
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( 'CA' );
		$zone->add_location( 'US:CA', 'state' );
		$zone->save();
		$rates = [];
		foreach ( $methods as $key => $settings ) {
			$method   = explode( '#', $key )[0];
			$instance = $zone->add_shipping_method( $method );
			update_option( 'woocommerce_' . $method . '_' . $instance . '_settings', $settings + [ 'enabled' => 'yes' ] );
			$rates[] = $method . ':' . $instance;
		}
		WC_Cache_Helper::get_transient_version( 'shipping', true );
		return $rates;
	}

	/**
	 * Product.
	 *
	 * @param string $price Price.
	 * @return WC_Product_Simple
	 */
	private function product( string $price ): WC_Product_Simple {
		$product = new WC_Product_Simple();
		$product->set_name( 'Mug' );
		$product->set_regular_price( $price );
		$product->set_status( 'publish' );
		$product->save();
		return $product;
	}

	/**
	 * Create a ready session shipped to California.
	 *
	 * @param WC_Product  $product  Product.
	 * @param int         $qty      Quantity.
	 * @param array       $codes    Discount codes.
	 * @param string|null $selected Selected rate id.
	 * @return array Response data.
	 */
	private function session( WC_Product $product, int $qty, array $codes = [], ?string $selected = null ): array {
		$method = [
			'type'         => 'shipping',
			'destinations' => [ [ 'id' => 'd1', 'street_address' => '1 Main', 'address_locality' => 'LA', 'address_region' => 'CA', 'postal_code' => '90210', 'address_country' => 'US' ] ],
		];
		if ( null !== $selected ) {
			$method['groups'] = [ [ 'id' => 'fg_1', 'selected_option_id' => $selected ] ];
		}
		$data = $this->rest(
			'POST',
			'/ucp/v1/checkout-sessions',
			[
				'line_items'  => [ [ 'item' => [ 'id' => (string) $product->get_id() ], 'quantity' => $qty ] ],
				'buyer'       => [ 'email' => 'a@example.org' ],
				'fulfillment' => [ 'methods' => [ $method ] ],
				'discounts'   => [ 'codes' => $codes ],
			]
		)->get_data();
		$this->assertSame( 'ready_for_complete', $data['status'] );
		return $data;
	}

	/**
	 * Approved total of a checkout response.
	 *
	 * @param array $data Response.
	 * @return int
	 */
	private function approved( array $data ): int {
		return (int) array_column( $data['totals'], 'amount', 'type' )['total'];
	}

	/**
	 * Complete with a Google Pay token whose billing address is in New York.
	 *
	 * @param string $session_id Session id.
	 * @return array
	 */
	private function complete( string $session_id ): array {
		$body = $this->complete_body( 'gpay', (string) wp_json_encode( [ 'id' => 'tok_visa' ] ) );
		$body['payment']['instruments'][0]['billing_address'] = [ 'street_address' => '9 Broadway', 'address_locality' => 'New York', 'address_region' => 'NY', 'postal_code' => '10004', 'address_country' => 'US' ];
		return $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $session_id . '/complete', $body )->get_data();
	}

	/**
	 * Amount sent to Stripe in minor units.
	 *
	 * @return int
	 */
	private function charged(): int {
		$this->assertCount( 1, WC_Stripe_API::confirms() );
		return (int) WC_Stripe_API::creates()[0][1]['amount'];
	}

	public function test_fees_are_on_the_order_and_charged(): void {
		$this->zone( [ 'flat_rate' => [ 'title' => 'Flat', 'cost' => '5' ] ] );
		$fee = static function ( WC_Cart $cart ): void {
			$cart->add_fee( 'Handling', 3 );
		};
		add_action( 'woocommerce_cart_calculate_fees', $fee );
		$data = $this->session( $this->product( '12.00' ), 1 );
		$done = $this->complete( $data['id'] );
		remove_action( 'woocommerce_cart_calculate_fees', $fee );

		$this->assertSame( 'completed', $done['status'] );
		$order = wc_get_order( (int) $done['order']['id'] );
		$this->assertSame( [ 'Handling' ], array_values( array_map( static fn( $item ) => $item->get_name(), $order->get_fees() ) ) );
		$this->assertSame( 2000, $this->approved( $data ), '12 + 5 shipping + 3 fee.' );
		$this->assertSame( '20.00', $order->get_total() );
		$this->assertSame( 2000, $this->charged() );
	}

	public function test_tax_inclusive_rounding_and_the_tax_address_match_the_approved_total(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		WC_Tax::_insert_tax_rate(
			[
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CA',
				'tax_rate'          => '7.2500',
				'tax_rate_name'     => 'CA',
				'tax_rate_priority' => 1,
				'tax_rate_shipping' => 1,
				'tax_rate_class'    => '',
			]
		);
		$this->zone( [ 'flat_rate' => [ 'title' => 'Flat', 'cost' => '4.99', 'tax_status' => 'taxable' ] ] );
		// 9.99 incl. tax x 3: per-unit rounding of the ex-tax price would drift from the line total.
		$data = $this->session( $this->product( '9.99' ), 3 );
		$done = $this->complete( $data['id'] );

		$this->assertSame( 'completed', $done['status'] );
		$order = wc_get_order( (int) $done['order']['id'] );
		$this->assertSame( $this->approved( $data ), (int) round( (float) $order->get_total() * 100 ), 'Order total = approved total.' );
		$this->assertSame( $this->approved( $data ), $this->charged(), 'Charged = approved = order total.' );
		$this->assertSame( 'NY', $order->get_billing_state(), 'Billing address is kept…' );
		$this->assertGreaterThan( 0, (float) $order->get_total_tax(), '…but tax stays on the approved (shipping) address.' );
	}

	public function test_the_selected_rate_is_the_order_shipping_line(): void {
		[ , $express ] = $this->zone(
			[
				'flat_rate'   => [ 'title' => 'Standard', 'cost' => '5' ],
				'flat_rate#2' => [ 'title' => 'Express', 'cost' => '15' ],
			]
		);
		$data = $this->session( $this->product( '12.00' ), 1, [], $express );
		$this->assertSame( 2700, $this->approved( $data ) );
		$done = $this->complete( $data['id'] );

		$order    = wc_get_order( (int) $done['order']['id'] );
		$shipping = array_values( $order->get_shipping_methods() );
		$this->assertCount( 1, $shipping );
		$this->assertSame( 'Express', $shipping[0]->get_name() );
		$this->assertSame( 2700, $this->charged() );
	}

	public function test_coupons_are_on_the_order(): void {
		$this->zone( [ 'flat_rate' => [ 'title' => 'Flat', 'cost' => '5' ] ] );
		$coupon = new WC_Coupon();
		$coupon->set_code( 'save2' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 2 );
		$coupon->save();

		$data = $this->session( $this->product( '12.00' ), 1, [ 'SAVE2' ] );
		$done = $this->complete( $data['id'] );

		$order = wc_get_order( (int) $done['order']['id'] );
		$this->assertSame( [ 'save2' ], $order->get_coupon_codes() );
		$this->assertSame( 1500, $this->charged() );
	}

	public function test_a_coupon_that_no_longer_applies_stops_the_charge(): void {
		$this->zone( [ 'flat_rate' => [ 'title' => 'Flat', 'cost' => '5' ] ] );
		$coupon = new WC_Coupon();
		$coupon->set_code( 'gone' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 2 );
		$coupon->save();
		$data    = $this->session( $this->product( '12.00' ), 1, [ 'gone' ] );
		$session = Plugin::instance()->session_manager->get_session( $data['id'] );
		$coupon->delete( true );
		$before = $this->count_orders();

		// Straight to the payment step (as if it changed between revalidation and order creation).
		$result = Plugin::instance()->payment_handler->process_payment_and_create_order( $session, $this->complete_body( 'gpay', (string) wp_json_encode( [ 'id' => 'tok_visa' ] ) ) );

		$this->assertTrue( $result['is_payment_error'] );
		$this->assertSame( 'totals_changed', $result['payload']['messages'][0]['code'] );
		$this->assertCount( 0, WC_Stripe_API::$calls, 'Nothing charged.' );
		$this->assertSame( $before, $this->count_orders(), 'No order left behind.' );
	}

	public function test_an_order_total_different_from_the_approved_total_is_not_charged(): void {
		$this->zone( [ 'flat_rate' => [ 'title' => 'Flat', 'cost' => '5' ] ] );
		$data    = $this->session( $this->product( '12.00' ), 1 );
		$session = Plugin::instance()->session_manager->get_session( $data['id'] );
		$session['amounts']['total'] = 1600; // The buyer approved 16.00; the order would be 17.00.
		$before                      = $this->count_orders();

		$result = Plugin::instance()->payment_handler->process_payment_and_create_order( $session, $this->complete_body( 'gpay', (string) wp_json_encode( [ 'id' => 'tok_visa' ] ) ) );

		$this->assertSame( 'totals_changed', $result['payload']['messages'][0]['code'] );
		$this->assertSame( 'recoverable', $result['payload']['messages'][0]['severity'] );
		$this->assertCount( 0, WC_Stripe_API::$calls );
		$this->assertSame( $before, $this->count_orders() );
	}

	/**
	 * Tax rate for California.
	 *
	 * @param string $rate Rate in percent.
	 */
	private function ca_tax( string $rate ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		WC_Tax::_insert_tax_rate(
			[
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CA',
				'tax_rate'          => $rate,
				'tax_rate_name'     => 'CA',
				'tax_rate_priority' => 1,
				'tax_rate_shipping' => 1,
				'tax_rate_class'    => '',
			]
		);
	}

	/**
	 * Complete a California session with a taxable fee; return the order entity totals.
	 *
	 * @param string $price Product price.
	 * @param int    $qty   Quantity.
	 * @return array{0: array, 1: WC_Order, 2: array} Totals by position, the order, the entity.
	 */
	private function webhook_totals( string $price, int $qty ): array {
		$this->zone( [ 'flat_rate' => [ 'title' => 'Flat', 'cost' => '4.99', 'tax_status' => 'taxable' ] ] );
		$fee = static function ( WC_Cart $cart ): void {
			$cart->add_fee( 'Handling', 2, true );
		};
		add_action( 'woocommerce_cart_calculate_fees', $fee );
		$data = $this->session( $this->product( $price ), $qty );
		$done = $this->complete( $data['id'] );
		remove_action( 'woocommerce_cart_calculate_fees', $fee );
		$this->assertSame( 'completed', $done['status'] );
		$order  = wc_get_order( (int) $done['order']['id'] );
		$entity = OrderEntity::build( $order );
		return [ $entity['totals'], $order, $entity ];
	}

	/**
	 * Assert that every part except the total adds up to the total.
	 *
	 * @param array $totals Totals.
	 */
	private function assert_parts_add_up( array $totals ): void {
		$total = 0;
		$sum   = 0;
		foreach ( $totals as $line ) {
			if ( 'total' === $line['type'] ) {
				$total = $line['amount'];
			} else {
				$sum += $line['amount'];
			}
		}
		$this->assertSame( $total, $sum, 'The parts add up to the total.' );
	}

	public function test_webhook_totals_have_fee_lines_and_add_up(): void {
		[ $totals, $order ] = $this->webhook_totals( '12.00', 1 );

		$this->assertSame( [ 'subtotal', 'fulfillment', 'fee', 'total' ], array_column( $totals, 'type' ), 'No tax line: taxes are off.' );
		$fee = array_values( array_filter( $totals, static fn( $t ) => 'fee' === $t['type'] ) )[0];
		$this->assertSame( 'Handling', $fee['display_text'] );
		$this->assertSame( 200, $fee['amount'] );
		$this->assertSame( (int) round( (float) $order->get_total() * 100 ), end( $totals )['amount'] );
		$this->assert_parts_add_up( $totals );
	}

	public function test_webhook_totals_for_a_tax_exclusive_store_have_a_tax_line(): void {
		$this->ca_tax( '10.0000' );
		[ $totals, $order ] = $this->webhook_totals( '12.00', 1 );

		$this->assertSame( [ 'subtotal', 'fulfillment', 'fee', 'tax', 'total' ], array_column( $totals, 'type' ) );
		$by_type = array_column( $totals, 'amount', 'type' );
		$this->assertSame( 1200, $by_type['subtotal'], 'Subtotal before tax.' );
		$this->assertSame( (int) round( (float) $order->get_total_tax() * 100 ), $by_type['tax'] );
		$this->assertArrayNotHasKey( 'display_text', $totals[0] );
		$this->assertArrayNotHasKey( 'display_text', $totals[1], 'Only tax-inclusive stores label the fulfillment line.' );
		$this->assert_parts_add_up( $totals );
	}

	public function test_webhook_totals_for_a_tax_inclusive_store_follow_google(): void {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$this->ca_tax( '7.2500' );
		[ $totals, $order, $entity ] = $this->webhook_totals( '9.99', 3 );

		$this->assertNotContains( 'tax', array_column( $totals, 'type' ), 'Google: omit separate "tax" entries.' );
		$this->assertSame( 'subtotal', $totals[0]['type'] );
		$this->assertSame( 'Subtotal (including taxes)', $totals[0]['display_text'] );
		$this->assertSame( 2997, $totals[0]['amount'], 'The subtotal includes tax: 3 x 9.99 as entered.' );
		// Flat-rate costs are entered without tax even in tax-inclusive stores: 4.99 + 7.25 %.
		$this->assertSame( (int) round( ( (float) $order->get_shipping_total() + (float) $order->get_shipping_tax() ) * 100 ), array_column( $totals, 'amount', 'type' )['fulfillment'], 'Shipping with its tax.' );
		$this->assertSame( 535, array_column( $totals, 'amount', 'type' )['fulfillment'] );
		$this->assertSame( 'Shipping', array_column( $totals, 'display_text', 'type' )['fulfillment'] ?? '', 'Google: display_text on fulfillment.' );
		$this->assertSame( (int) round( (float) $order->get_total() * 100 ), end( $totals )['amount'] );
		$this->assert_parts_add_up( $totals );

		$line = array_column( $entity['line_items'][0]['totals'], 'amount', 'type' );
		$this->assertSame( 2997, $line['subtotal'], 'Line totals include tax too.' );
		$this->assertSame( 999, $entity['line_items'][0]['item']['price'] );
	}

	public function test_checkout_totals_for_a_tax_inclusive_store_follow_google_and_match_the_order(): void {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$this->ca_tax( '7.2500' );
		$this->zone( [ 'flat_rate' => [ 'title' => 'Flat', 'cost' => '4.99', 'tax_status' => 'taxable' ] ] );
		$fee = static function ( WC_Cart $cart ): void {
			$cart->add_fee( 'Handling', 2, true );
		};
		add_action( 'woocommerce_cart_calculate_fees', $fee );
		$data = $this->session( $this->product( '9.99' ), 3 );
		$done = $this->complete( $data['id'] );
		remove_action( 'woocommerce_cart_calculate_fees', $fee );

		$totals = $data['totals'];
		$this->assertSame( [ 'subtotal', 'fulfillment', 'fee', 'total' ], array_column( $totals, 'type' ), 'No tax line.' );
		$this->assertSame( 'Subtotal (including taxes)', $totals[0]['display_text'] );
		$this->assertSame( 'Shipping', $totals[1]['display_text'] );
		$by_type = array_column( $totals, 'amount', 'type' );
		$this->assertSame( 2997, $by_type['subtotal'], 'The subtotal includes tax.' );
		$this->assertSame( 535, $by_type['fulfillment'], 'Shipping with its tax.' );
		$this->assert_parts_add_up( $totals );

		// Line prices and the shipping option include tax too.
		$this->assertSame( 999, $data['line_items'][0]['item']['price'] );
		$option = $data['fulfillment']['methods'][0]['groups'][0]['options'][0];
		$this->assertSame( 535, $option['totals'][0]['amount'] );

		// The same numbers on the order Google receives.
		$this->assertSame( 'completed', $done['status'] );
		$entity = OrderEntity::build( wc_get_order( (int) $done['order']['id'] ) );
		$order  = array_column( $entity['totals'], 'amount', 'type' );
		$this->assertSame( $by_type, $order, 'Checkout and order totals match.' );
		$this->assertSame( $this->approved( $data ), $this->charged() );
	}

	public function test_checkout_totals_for_a_tax_exclusive_store_keep_the_tax_line(): void {
		$this->ca_tax( '10.0000' );
		$this->zone( [ 'flat_rate' => [ 'title' => 'Flat', 'cost' => '5', 'tax_status' => 'taxable' ] ] );
		$data = $this->session( $this->product( '12.00' ), 1 );

		$this->assertSame( [ 'subtotal', 'fulfillment', 'tax', 'total' ], array_column( $data['totals'], 'type' ) );
		$this->assertSame( [ 'Subtotal', 'Shipping', 'Tax', 'Total' ], array_column( $data['totals'], 'display_text' ), 'Every line is labelled.' );
		$this->assertSame( 1200, $data['totals'][0]['amount'] );
		$this->assertSame( 170, array_column( $data['totals'], 'amount', 'type' )['tax'] );
		$this->assert_parts_add_up( $data['totals'] );
	}
}
