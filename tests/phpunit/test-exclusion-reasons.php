<?php
/**
 * Google's ineligible product categories (Merchant Center guide, "Product restrictions"):
 * per product, per category and per product tag.
 * https://developers.google.com/merchant/ucp/guides/overview/merchant-center
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Admin\ProductFields;
use Coalition\GoogleUCP\Admin\Settings;
use Coalition\GoogleUCP\Eligibility;
use Coalition\GoogleUCP\SupplementaryFeed;

class Test_Exclusion_Reasons extends Cucp_Test_Case {

	public function tear_down(): void {
		$_POST = [];
		parent::tear_down();
	}

	/**
	 * Create a checkout session for one product id (default {id} format).
	 *
	 * @param int $id Product id.
	 * @return array
	 */
	private function create_for( int $id ): array {
		return $this->rest(
			'POST',
			'/ucp/v1/checkout-sessions',
			[
				'line_items' => [ [ 'item' => [ 'id' => (string) $id ], 'quantity' => 1 ] ],
				'buyer'      => [ 'email' => 'a@example.org' ],
			]
		)->get_data();
	}

	public function test_the_list_covers_googles_restricted_categories(): void {
		$keys = array_keys( Eligibility::exclusion_reasons() );
		foreach ( [ 'used', 'refurbished', 'final_sale', 'pre_order', 'age_restricted', 'personalized', 'freight', 'service', 'rental', 'virtual_item' ] as $key ) {
			$this->assertContains( $key, $keys );
		}
	}

	public function test_a_reason_on_the_product_makes_it_item_ineligible(): void {
		$this->set_settings( [] );
		$product = $this->create_virtual_product( '12.00' );
		$this->assertSame( '', Eligibility::reason( $product ) );

		$product->update_meta_data( Eligibility::REASONS_META, [ 'refurbished' ] );
		$product->save();
		$this->assertSame( 'restricted:refurbished', Eligibility::reason( $product ) );
		$this->assertSame( 'item_ineligible', $this->create_for( $product->get_id() )['messages'][0]['code'] );

		$row = SupplementaryFeed::row( $product, SupplementaryFeed::settings() );
		$this->assertFalse( $row['eligible'] );
	}

	public function test_unknown_reason_keys_in_meta_are_ignored(): void {
		$this->set_settings( [] );
		$product = $this->create_virtual_product();
		$product->update_meta_data( Eligibility::REASONS_META, [ 'bogus' ] );
		$product->save();
		$this->assertSame( '', Eligibility::reason( $product ) );
	}

	public function test_category_and_tag_rules(): void {
		$cat     = wp_insert_term( 'Wine', 'product_cat' );
		$tag     = wp_insert_term( 'made-to-order', 'product_tag' );
		$wine    = $this->create_virtual_product( '30.00' );
		$wine->set_category_ids( [ $cat['term_id'] ] );
		$wine->save();
		$ring = $this->create_virtual_product( '80.00' );
		$ring->set_tag_ids( [ $tag['term_id'] ] );
		$ring->save();
		$plain = $this->create_virtual_product( '5.00' );

		$this->set_settings(
			[
				'exclusion_rules' => [
					'age_restricted' => [ 'categories' => [ $cat['term_id'] ], 'tags' => [] ],
					'personalized'   => [ 'categories' => [], 'tags' => [ $tag['term_id'] ] ],
				],
			]
		);

		$this->assertSame( 'restricted:age_restricted', Eligibility::reason( $wine ) );
		$this->assertSame( 'restricted:personalized', Eligibility::reason( $ring ) );
		$this->assertSame( '', Eligibility::reason( $plain ) );
		$this->assertSame( 'item_ineligible', $this->create_for( $ring->get_id() )['messages'][0]['code'] );
	}

	public function test_variations_inherit_the_parents_reason_and_terms(): void {
		$tag  = wp_insert_term( 'used-stock', 'product_tag' );
		$attr = new WC_Product_Attribute();
		$attr->set_name( 'Size' );
		$attr->set_options( [ 'S', 'L' ] );
		$attr->set_visible( true );
		$attr->set_variation( true );
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Jacket' );
		$parent->set_attributes( [ $attr ] );
		$parent->set_status( 'publish' );
		$parent->save();
		$small = new WC_Product_Variation();
		$small->set_parent_id( $parent->get_id() );
		$small->set_attributes( [ 'size' => 'S' ] );
		$small->set_regular_price( '40.00' );
		$small->save();

		$this->set_settings( [ 'exclusion_rules' => [ 'used' => [ 'categories' => [], 'tags' => [ $tag['term_id'] ] ] ] ] );
		$this->assertSame( '', Eligibility::reason( wc_get_product( $small->get_id() ) ) );

		$parent->set_tag_ids( [ $tag['term_id'] ] );
		$parent->save();
		$this->assertSame( 'restricted:used', Eligibility::reason( wc_get_product( $small->get_id() ) ) );

		$parent->set_tag_ids( [] );
		$parent->update_meta_data( Eligibility::REASONS_META, [ 'pre_order' ] );
		$parent->save();
		$this->assertSame( 'restricted:pre_order', Eligibility::reason( wc_get_product( $small->get_id() ) ) );
	}

	public function test_settings_form_values_are_parsed_and_cleaned(): void {
		$clean = Settings::sanitize_exclusion_rules(
			[
				'freight' => [ 'cat:12', 'tag:7', 'cat:12', 'bad', 'tag:x' ],
				'rental'  => [],
				'bogus'   => [ 'cat:3' ],
			]
		);
		$this->assertSame( [ 'freight' => [ 'categories' => [ 12 ], 'tags' => [ 7 ] ] ], $clean );

		// Already-structured values (programmatic saves) are kept.
		$this->assertSame(
			[ 'service' => [ 'categories' => [ 4 ], 'tags' => [] ] ],
			Settings::sanitize_exclusion_rules( [ 'service' => [ 'categories' => [ '4' ], 'tags' => [] ] ] )
		);
	}

	public function test_product_screen_saves_only_known_reasons(): void {
		$product = $this->create_virtual_product();
		$_POST   = [ Eligibility::REASONS_META => [ 'final_sale', 'nope', 'freight' ] ];
		( new ProductFields() )->save( $product );
		$product->save();
		$this->assertSame( [ 'final_sale', 'freight' ], array_values( (array) wc_get_product( $product->get_id() )->get_meta( Eligibility::REASONS_META ) ) );

		$_POST = [];
		( new ProductFields() )->save( $product );
		$product->save();
		$this->assertSame( '', wc_get_product( $product->get_id() )->get_meta( Eligibility::REASONS_META ) );
	}
}
