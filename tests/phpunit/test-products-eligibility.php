<?php
/**
 * Step 8: Google item-id format, variations and product eligibility.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Admin\Settings;
use Coalition\GoogleUCP\Eligibility;
use Coalition\GoogleUCP\OrderEntity;
use Coalition\GoogleUCP\ProductIds;

class Test_Products_Eligibility extends Cucp_Test_Case {

	/**
	 * Variable "Shirt" with a Large/Blue variation and an "any size"/Red variation.
	 *
	 * @return array{0: WC_Product_Variable, 1: WC_Product_Variation, 2: WC_Product_Variation}
	 */
	private function shirt(): array {
		$size = new WC_Product_Attribute();
		$size->set_name( 'Size' );
		$size->set_options( [ 'S', 'L' ] );
		$size->set_visible( true );
		$size->set_variation( true );
		$color = new WC_Product_Attribute();
		$color->set_name( 'Color' );
		$color->set_options( [ 'Blue', 'Red' ] );
		$color->set_visible( true );
		$color->set_variation( true );

		$parent = new WC_Product_Variable();
		$parent->set_name( 'Shirt' );
		$parent->set_sku( 'SHIRT' );
		$parent->set_attributes( [ $size, $color ] );
		$parent->set_status( 'publish' );
		$parent->save();

		$blue = new WC_Product_Variation();
		$blue->set_parent_id( $parent->get_id() );
		$blue->set_attributes( [ 'size' => 'L', 'color' => 'Blue' ] );
		$blue->set_regular_price( '20.00' );
		$blue->set_sku( 'SHIRT-L-BLUE' );
		$blue->set_status( 'publish' );
		$blue->save();

		$any = new WC_Product_Variation();
		$any->set_parent_id( $parent->get_id() );
		$any->set_attributes( [ 'size' => '', 'color' => 'Red' ] );
		$any->set_regular_price( '18.00' );
		$any->set_sku( 'SHIRT-ANY-RED' );
		$any->set_status( 'publish' );
		$any->save();

		WC_Product_Variable::sync( $parent->get_id() );
		return [ wc_get_product( $parent->get_id() ), wc_get_product( $blue->get_id() ), wc_get_product( $any->get_id() ) ];
	}

	/**
	 * Create a session with one item; returns the response data.
	 *
	 * @param string $item_id Google item id.
	 * @return array
	 */
	private function create( string $item_id ): array {
		return $this->rest(
			'POST',
			'/ucp/v1/checkout-sessions',
			[
				'line_items' => [ [ 'item' => [ 'id' => $item_id ], 'quantity' => 1 ] ],
				'buyer'      => [ 'email' => 'a@example.org' ],
			]
		)->get_data();
	}

	/**
	 * Id formats and the id each produces for the blue variation.
	 *
	 * @return array
	 */
	public function formats(): array {
		return [
			'id'               => [ '{id}', static fn( $p, $v ) => (string) $v->get_id() ],
			'feed plugin'      => [ 'woocommerce_gpf_{id}', static fn( $p, $v ) => 'woocommerce_gpf_' . $v->get_id() ],
			'google for woo'   => [ 'gla_{id}', static fn( $p, $v ) => 'gla_' . $v->get_id() ],
			'sku'              => [ '{sku}', static fn( $p, $v ) => 'SHIRT-L-BLUE' ],
			'parent and id'    => [ '{parent_id}_{id}', static fn( $p, $v ) => $p->get_id() . '_' . $v->get_id() ],
			'parent sku + sku' => [ 'shop-{parent_sku}-{sku}', static fn( $p, $v ) => 'shop-SHIRT-SHIRT-L-BLUE' ],
		];
	}

	/**
	 * @dataProvider formats
	 *
	 * @param string   $format   Format.
	 * @param callable $expected Expected id builder.
	 */
	public function test_item_id_formats_round_trip( string $format, callable $expected ): void {
		[ $parent, $blue ] = $this->shirt();
		$simple            = $this->create_virtual_product( '9.00' );
		$simple->set_sku( 'MUG-1' );
		$simple->save();
		$this->set_settings( [ 'item_id_format' => $format ] );

		$id = ProductIds::external_id( $blue );
		$this->assertSame( $expected( $parent, $blue ), $id );
		$this->assertSame( $blue->get_id(), ProductIds::resolve( $id )?->get_id() );
		$this->assertSame( $simple->get_id(), ProductIds::resolve( ProductIds::external_id( $simple ) )?->get_id() );
	}

	public function test_ids_that_do_not_match_the_format_do_not_resolve(): void {
		[ , $blue ] = $this->shirt();
		$this->set_settings( [ 'item_id_format' => 'woocommerce_gpf_{id}' ] );
		$this->assertNull( ProductIds::resolve( 'gla_' . $blue->get_id() ) );
		$this->assertNull( ProductIds::resolve( (string) $blue->get_id() ) );
		$this->assertNull( ProductIds::resolve( 'woocommerce_gpf_' . $blue->get_id() . 'x' ) );
		$this->assertNull( ProductIds::resolve( '' ) );
	}

	public function test_format_validation_legacy_setting_and_custom_meta(): void {
		$this->assertTrue( ProductIds::is_valid_format( 'gla_{id}' ) );
		$this->assertFalse( ProductIds::is_valid_format( 'gla_{nothing}' ) );

		$this->set_settings( [ 'product_id_mapping' => 'sku' ] );
		$this->assertSame( '{sku}', ProductIds::format() );

		[ , $blue ] = $this->shirt();
		$blue->update_meta_data( '_gmc_id', 'GMC-BLUE' );
		$blue->save();
		$this->set_settings( [ 'product_id_mapping' => 'custom_meta', 'custom_meta_field' => '_gmc_id' ] );
		$this->assertSame( 'GMC-BLUE', ProductIds::external_id( $blue ) );
		$this->assertSame( $blue->get_id(), ProductIds::resolve( 'GMC-BLUE' )?->get_id() );
	}

	public function test_variation_checkout_and_order_keep_the_variation_and_google_id(): void {
		[ , $blue ] = $this->shirt();
		$this->set_settings( [ 'item_id_format' => 'woocommerce_gpf_{id}' ] );
		$this->use_adapter( new Cucp_Fake_Real_Adapter() );

		$data = $this->create( 'woocommerce_gpf_' . $blue->get_id() );
		$this->assertSame( 'woocommerce_gpf_' . $blue->get_id(), $data['line_items'][0]['item']['id'] );
		$this->assertSame( 2000, $data['line_items'][0]['item']['price'] );
		$this->assertStringContainsString( 'Shirt', $data['line_items'][0]['item']['title'] );

		$this->rest(
			'PUT',
			'/ucp/v1/checkout-sessions/' . $data['id'],
			[
				'line_items'  => [ [ 'id' => $data['line_items'][0]['id'], 'item' => [ 'id' => 'woocommerce_gpf_' . $blue->get_id() ], 'quantity' => 1 ] ],
				'buyer'       => [ 'email' => 'a@example.org' ],
				'fulfillment' => [ 'methods' => [ [ 'type' => 'shipping', 'destinations' => [ [ 'id' => 'd1', 'street_address' => '1 Main', 'address_locality' => 'LA', 'address_region' => 'CA', 'postal_code' => '90210', 'address_country' => 'US' ] ] ] ] ],
			]
		);
		$done = $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $data['id'] . '/complete', $this->complete_body() )->get_data();
		$this->assertSame( 'completed', $done['status'] );

		$order = wc_get_order( (int) $done['order']['id'] );
		$item  = current( $order->get_items() );
		$this->assertSame( $blue->get_id(), $item->get_variation_id() );
		$this->assertSame( 'woocommerce_gpf_' . $blue->get_id(), OrderEntity::build( $order )['line_items'][0]['item']['id'] );
	}

	public function test_ineligible_products_are_item_ineligible(): void {
		[ $parent, $blue, $any ] = $this->shirt();
		$this->set_settings( [ 'item_id_format' => 'woocommerce_gpf_{id}' ] );

		$this->assertSame( 'variable_parent', Eligibility::reason( $parent ) );
		$this->assertSame( 'item_ineligible', $this->create( 'woocommerce_gpf_' . $parent->get_id() )['messages'][0]['code'] );
		$this->assertSame( 'any_attribute', Eligibility::reason( $any ) );
		$this->assertSame( 'item_ineligible', $this->create( 'woocommerce_gpf_' . $any->get_id() )['messages'][0]['code'] );

		$grouped = new WC_Product_Grouped();
		$grouped->set_name( 'Gift set' );
		$grouped->set_status( 'publish' );
		$grouped->save();
		$this->assertSame( 'product_type', Eligibility::reason( $grouped ) );

		$term = wp_insert_term( 'Gift cards', 'product_cat' );
		$card = $this->create_virtual_product( '50.00' );
		$card->set_category_ids( [ $term['term_id'] ] );
		$card->save();
		$this->set_settings( [ 'item_id_format' => 'woocommerce_gpf_{id}', 'excluded_categories' => [ $term['term_id'] ] ] );
		$this->assertSame( 'category', Eligibility::reason( $card ) );
		$this->assertSame( 'item_ineligible', $this->create( 'woocommerce_gpf_' . $card->get_id() )['messages'][0]['code'] );

		$simple = $this->create_virtual_product( '9.00' );
		$simple->update_meta_data( Eligibility::EXCLUDE_META, 'yes' );
		$simple->save();
		$this->assertSame( 'excluded', Eligibility::reason( $simple ) );

		$parent->update_meta_data( Eligibility::EXCLUDE_META, 'yes' );
		$parent->save();
		$this->assertSame( 'excluded', Eligibility::reason( wc_get_product( $blue->get_id() ) ), 'Excluding a parent excludes its variations.' );
	}

	public function test_unpublished_product_is_item_unavailable_without_its_name(): void {
		$draft = $this->create_virtual_product( '5.00' );
		$draft->set_name( 'Secret launch product' );
		$draft->set_status( 'draft' );
		$draft->save();

		$data = $this->create( (string) $draft->get_id() );
		$this->assertSame( 'item_unavailable', $data['messages'][0]['code'] );
		$this->assertStringNotContainsString( 'Secret', (string) wp_json_encode( $data ) );
	}

	public function test_products_tab_save_keeps_other_settings_and_rejects_a_bad_format(): void {
		$user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $user )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $user );
		$this->set_settings( [ 'partner_id' => 'P1', 'item_id_format' => '{id}' ] );

		$_POST    = [
			'cucp_save_settings'     => '1',
			'cucp_tab'               => 'products',
			'cucp_settings_nonce'    => wp_create_nonce( 'cucp_settings_action' ),
			'product_id_mapping'     => 'format',
			'item_id_format'         => 'gla_{nothing}',
			'excluded_product_types' => [ 'grouped', 'bogus' ],
			'excluded_categories'    => [ '7', 'x' ],
		];
		$_REQUEST = $_POST;
		( new Settings() )->handle_form_actions();
		$_POST    = [];
		$_REQUEST = [];

		$saved = get_option( 'cucp_settings' );
		$this->assertSame( 'P1', $saved['partner_id'] );
		$this->assertSame( '{id}', $saved['item_id_format'], 'Invalid format is not saved.' );
		$this->assertSame( [ 'grouped' ], array_values( $saved['excluded_product_types'] ) );
		$this->assertNotContains( 'x', (array) $saved['excluded_categories'] );
	}
}
