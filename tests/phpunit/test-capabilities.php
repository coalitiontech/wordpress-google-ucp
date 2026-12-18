<?php
/**
 * Capability switches (fulfillment, discount, order webhooks), per-event webhook switches,
 * allowed ship-to countries and the profile cache time.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\CartCalculator;
use Coalition\GoogleUCP\Discovery;
use Coalition\GoogleUCP\Eligibility;
use Coalition\GoogleUCP\OrderWebhooks;
use Coalition\GoogleUCP\Plugin;

class Test_Capabilities extends Cucp_Test_Case {

	public function tear_down(): void {
		delete_option( 'woocommerce_ship_to_countries' );
		delete_option( 'woocommerce_specific_ship_to_countries' );
		parent::tear_down();
	}

	/**
	 * Physical product (needs shipping), 12.00.
	 *
	 * @return WC_Product_Simple
	 */
	private function mug(): WC_Product_Simple {
		$mug = new WC_Product_Simple();
		$mug->set_name( 'Mug' );
		$mug->set_regular_price( '12.00' );
		$mug->set_status( 'publish' );
		$mug->save();
		return $mug;
	}

	/**
	 * Capability names in the profile.
	 *
	 * @return string[]
	 */
	private function advertised(): array {
		return array_keys( Plugin::instance()->discovery->get_profile_data()['ucp']['capabilities'] );
	}

	/**
	 * Create a session; returns the response data.
	 *
	 * @param WC_Product $product Product.
	 * @param array      $extra   Extra body fields.
	 * @return array
	 */
	private function create( WC_Product $product, array $extra = [] ): array {
		return $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $product->get_id() ], 'quantity' => 1 ] ] ] + $extra )->get_data();
	}

	/**
	 * Webhook log event types of an order.
	 *
	 * @param int $order_id Order id.
	 * @return string[]
	 */
	private function queued( int $order_id ): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( "SELECT event_type FROM {$wpdb->prefix}cucp_webhook_logs WHERE wc_order_id = %d ORDER BY id", $order_id ) );
	}

	/**
	 * A paid UCP order for a virtual product.
	 *
	 * @return int
	 */
	private function paid_order(): int {
		$this->use_adapter( new Cucp_Fake_Real_Adapter() );
		$session = $this->create_ready_session();
		$data    = $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $session['id'] . '/complete', $this->complete_body() )->get_data();
		$this->assertSame( 'completed', $data['status'] );
		return (int) $data['order']['id'];
	}

	public function test_all_capabilities_are_advertised_by_default(): void {
		$this->assertSame( [ 'dev.ucp.shopping.checkout', 'dev.ucp.shopping.fulfillment', 'dev.ucp.shopping.discount', 'dev.ucp.shopping.order' ], $this->advertised() );
		$envelope = $this->create( $this->create_virtual_product() )['ucp']['capabilities'];
		$this->assertSame( [ 'dev.ucp.shopping.checkout', 'dev.ucp.shopping.fulfillment', 'dev.ucp.shopping.discount' ], array_keys( $envelope ) );
	}

	public function test_switched_off_capabilities_leave_the_profile_and_the_checkout_envelope(): void {
		$this->set_settings(
			[
				'cap_fulfillment' => 'no',
				'cap_discount'    => 'no',
				'cap_order'       => 'no',
			]
		);
		$this->assertSame( [ 'dev.ucp.shopping.checkout' ], $this->advertised() );
		$this->assertSame( [ 'dev.ucp.shopping.checkout' ], array_keys( $this->create( $this->create_virtual_product() )['ucp']['capabilities'] ) );
	}

	public function test_settings_saved_before_the_switches_existed_keep_everything_on(): void {
		delete_option( 'cucp_capabilities' );
		$this->assertCount( 4, $this->advertised() );
		$this->assertTrue( OrderWebhooks::sends( 'refund' ) );
	}

	public function test_without_discount_promo_codes_are_ignored(): void {
		$coupon = new WC_Coupon();
		$coupon->set_code( 'ten' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();
		$product = $this->create_virtual_product( '20.00' );

		$with = $this->create( $product, [ 'discounts' => [ 'codes' => [ 'ten' ] ] ] );
		$this->assertContains( 'discount', array_column( $with['totals'], 'type' ) );

		$this->set_settings( [ 'cap_discount' => 'no' ] );
		$without = $this->create( $product, [ 'discounts' => [ 'codes' => [ 'ten' ] ] ] );
		$this->assertArrayNotHasKey( 'discounts', $without );
		$this->assertNotContains( 'discount', array_column( $without['totals'], 'type' ) );
	}

	public function test_without_fulfillment_only_products_without_shipping_are_eligible(): void {
		$mug  = $this->mug();
		$file = $this->create_virtual_product();
		$this->assertSame( '', Eligibility::reason( $mug ) );

		$this->set_settings( [ 'cap_fulfillment' => 'no' ] );
		$this->assertSame( 'needs_shipping', Eligibility::reason( $mug ) );
		$this->assertSame( 'item_ineligible', $this->create( $mug )['messages'][0]['code'] );
		$this->assertSame( '', Eligibility::reason( $file ) );
		$this->assertArrayNotHasKey( 'fulfillment', $this->create( $file ) );
	}

	public function test_without_order_capability_nothing_is_queued(): void {
		$this->set_settings( [ 'cap_order' => 'no' ] );
		$order_id = $this->paid_order();
		wc_get_order( $order_id )->update_status( 'completed' );
		$this->assertSame( [], $this->queued( $order_id ) );
		$this->assertFalse( OrderWebhooks::sends( 'order_created' ) );
	}

	public function test_optional_events_follow_their_switch_and_required_ones_cannot_be_switched_off(): void {
		$this->set_settings( [ 'webhook_events' => [ 'refund' ] ] );
		$this->assertTrue( OrderWebhooks::sends( 'order_created' ) );
		$this->assertTrue( OrderWebhooks::sends( 'shipped' ) );
		$this->assertTrue( OrderWebhooks::sends( 'delivered' ) );
		$this->assertTrue( OrderWebhooks::sends( 'refund' ) );
		$this->assertFalse( OrderWebhooks::sends( 'cancellation' ) );
		$this->assertFalse( OrderWebhooks::sends( 'dispute' ) );

		$order_id = $this->paid_order();
		wc_get_order( $order_id )->update_status( 'cancelled' );
		do_action( 'cucp_order_disputed', $order_id, [] );
		$this->assertSame( [ 'order_created' ], $this->queued( $order_id ), 'Cancellation and dispute are off.' );
		$this->assertSame( [], wc_get_order( $order_id )->get_meta( '_cucp_adjustments' ) ?: [], 'Nothing recorded for a switched-off event.' );
	}

	public function test_allowed_countries_setting_and_woocommerce_fallback(): void {
		$this->assertTrue( CartCalculator::country_allowed( 'us' ), 'Default: WooCommerce ships everywhere.' );

		update_option( 'woocommerce_ship_to_countries', 'specific' );
		update_option( 'woocommerce_specific_ship_to_countries', [ 'CA' ] );
		$this->assertFalse( CartCalculator::country_allowed( 'US' ) );
		$this->assertTrue( CartCalculator::country_allowed( 'CA' ) );

		$this->set_settings( [ 'allowed_countries' => [ 'US' ] ] );
		$this->assertTrue( CartCalculator::country_allowed( 'US' ), 'The plugin setting wins when set.' );
		$this->assertFalse( CartCalculator::country_allowed( 'CA' ) );
	}

	public function test_destination_outside_the_allowed_countries_is_address_undeliverable(): void {
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( 'Everywhere US' );
		$zone->add_location( 'US', 'country' );
		$zone->save();
		$instance = $zone->add_shipping_method( 'flat_rate' );
		update_option( 'woocommerce_flat_rate_' . $instance . '_settings', [ 'enabled' => 'yes', 'title' => 'Flat', 'cost' => '5' ] );
		WC_Cache_Helper::get_transient_version( 'shipping', true );
		$this->set_settings( [ 'allowed_countries' => [ 'CA' ] ] );

		$data = $this->create(
			$this->mug(),
			[
				'buyer'       => [ 'email' => 'a@example.org' ],
				'fulfillment' => [ 'methods' => [ [ 'type' => 'shipping', 'destinations' => [ [ 'id' => 'd1', 'street_address' => '1 Main', 'address_locality' => 'LA', 'address_region' => 'CA', 'postal_code' => '90210', 'address_country' => 'US' ] ] ] ] ],
			]
		);
		$this->assertSame( 'incomplete', $data['status'] );
		$codes = array_column( $data['messages'], 'code', 'path' );
		$this->assertSame( 'address_undeliverable', $codes['$.fulfillment.methods[0].destinations[0].address_country'] ?? null );
	}

	public function test_get_order_returns_the_order_entity_for_ucp_orders_only(): void {
		$order_id = $this->paid_order();
		$response = $this->rest( 'GET', '/ucp/v1/orders/' . $order_id );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( (string) $order_id, $response->get_data()['id'] );
		$this->assertArrayHasKey( 'line_items', $response->get_data() );
		$this->assertArrayHasKey( 'totals', $response->get_data() );

		$store_order = wc_create_order();
		$this->assertSame( 404, $this->rest( 'GET', '/ucp/v1/orders/' . $store_order->get_id() )->get_status(), 'Non-UCP orders are not exposed.' );
		$this->assertSame( 401, $this->rest( 'GET', '/ucp/v1/orders/' . $order_id, [], null )->get_status() );

		$this->set_settings( [ 'cap_order' => 'no' ] );
		$this->assertSame( 404, $this->rest( 'GET', '/ucp/v1/orders/' . $order_id )->get_status() );
	}

	public function test_profile_cache_time_is_a_setting_limited_to_60_s_to_one_day(): void {
		$this->assertSame( 3600, Discovery::cache_seconds() );
		$this->set_settings( [ 'profile_cache_seconds' => 10 ] );
		$this->assertSame( 60, Discovery::cache_seconds() );
		$this->set_settings( [ 'profile_cache_seconds' => 10 * DAY_IN_SECONDS ] );
		$this->assertSame( DAY_IN_SECONDS, Discovery::cache_seconds() );
	}
}
