<?php
/**
 * Step 9: Merchant Center supplementary feed (rows, TSV/XML, batching, schedule, secret URL).
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Eligibility;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\SupplementaryFeed;

class Test_Supplementary_Feed extends Cucp_Test_Case {

	/**
	 * Temporary uploads folder (never the site's).
	 *
	 * @var string
	 */
	private string $uploads = '';

	/**
	 * Upload dir filter.
	 *
	 * @var callable
	 */
	private $redirect;

	public function set_up(): void {
		parent::set_up();
		$this->uploads  = untrailingslashit( get_temp_dir() ) . '/cucp-feed-test-' . wp_generate_password( 8, false );
		$uploads        = $this->uploads;
		$this->redirect = static function ( array $dirs ) use ( $uploads ): array {
			$dirs['basedir'] = $uploads;
			$dirs['baseurl'] = 'https://example.org/uploads';
			return $dirs;
		};
		add_filter( 'upload_dir', $this->redirect );
		delete_option( SupplementaryFeed::STATE_OPTION );
		$this->set_settings( [ 'feed_enabled' => 'yes', 'item_id_format' => 'woocommerce_gpf_{id}' ] );
	}

	public function tear_down(): void {
		$dir = $this->uploads . '/cucp-feed';
		foreach ( is_dir( $dir ) ? (array) scandir( $dir ) : [] as $name ) {
			if ( is_string( $name ) && is_file( "$dir/$name" ) ) {
				unlink( "$dir/$name" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		@rmdir( $this->uploads ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		remove_filter( 'upload_dir', $this->redirect );
		// The attribute row is rolled back with the test; its taxonomy and caches are not.
		unregister_taxonomy( 'pa_color' );
		delete_transient( 'wc_attribute_taxonomies' );
		WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );
		parent::tear_down();
	}

	/**
	 * TSV rows keyed by id.
	 *
	 * @return array<string, array<int, string>>
	 */
	private function tsv_rows(): array {
		$lines = file( SupplementaryFeed::path( 'tsv' ), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		$rows  = [];
		foreach ( array_slice( (array) $lines, 1 ) as $line ) {
			$cells             = explode( "\t", (string) $line );
			$rows[ $cells[0] ] = $cells;
		}
		return $rows;
	}

	/**
	 * Catalog: eligible, out of stock, excluded, draft, grouped, and a variable product with a
	 * full and an "any" variation.
	 *
	 * @return array<string, WC_Product>
	 */
	private function catalog(): array {
		$ok = $this->create_virtual_product( '9.00' );
		$ok->set_name( "Tab\tName, with: colon" );
		$ok->save();
		$oos = $this->create_virtual_product( '9.00' );
		$oos->set_stock_status( 'outofstock' );
		$oos->save();
		$excluded = $this->create_virtual_product( '9.00' );
		$excluded->update_meta_data( Eligibility::EXCLUDE_META, 'yes' );
		$excluded->save();
		$draft = $this->create_virtual_product( '9.00' );
		$draft->set_status( 'draft' );
		$draft->save();
		$grouped = new WC_Product_Grouped();
		$grouped->set_name( 'Set' );
		$grouped->set_status( 'publish' );
		$grouped->save();

		$color_id = wc_create_attribute( [ 'name' => 'Color', 'slug' => 'color' ] );
		$this->assertIsInt( $color_id );
		register_taxonomy( 'pa_color', [ 'product' ] );
		wp_insert_term( 'Navy Blue', 'pa_color', [ 'slug' => 'navy-blue' ] );
		$color = new WC_Product_Attribute();
		$color->set_id( $color_id );
		$color->set_name( 'pa_color' );
		$color->set_options( [ get_term_by( 'slug', 'navy-blue', 'pa_color' )->term_id ] );
		$color->set_variation( true );
		$size = new WC_Product_Attribute();
		$size->set_name( 'Size' );
		$size->set_options( [ 'S', 'L' ] );
		$size->set_variation( true );
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Shirt' );
		$parent->set_attributes( [ $color, $size ] );
		$parent->set_status( 'publish' );
		$parent->save();
		$full = new WC_Product_Variation();
		$full->set_parent_id( $parent->get_id() );
		$full->set_attributes( [ 'pa_color' => 'navy-blue', 'size' => 'L' ] );
		$full->set_regular_price( '20' );
		$full->set_sale_price( '15' );
		$full->save();
		$any = new WC_Product_Variation();
		$any->set_parent_id( $parent->get_id() );
		$any->set_attributes( [ 'pa_color' => 'navy-blue', 'size' => '' ] );
		$any->set_regular_price( '20' );
		$any->save();

		return compact( 'ok', 'oos', 'excluded', 'draft', 'grouped', 'parent', 'full', 'any' );
	}

	public function test_tsv_rows_follow_eligibility_and_stock(): void {
		$p = $this->catalog();
		Plugin::instance()->feed->build_all();
		$rows = $this->tsv_rows();
		$id   = static fn( WC_Product $product ): string => 'woocommerce_gpf_' . $product->get_id();

		$header = strtok( (string) file_get_contents( SupplementaryFeed::path( 'tsv' ) ), "\n" );
		$this->assertSame( "id\tnative_commerce(checkout_eligibility:cart_eligibility)\tvariant_option\titem_group_id\titem_group_title", $header );
		$this->assertSame( 'true:true', $rows[ $id( $p['ok'] ) ][1] );
		$this->assertSame( 'false:true', $rows[ $id( $p['oos'] ) ][1], 'Out of stock.' );
		$this->assertSame( 'false:true', $rows[ $id( $p['excluded'] ) ][1] );
		$this->assertSame( 'false:true', $rows[ $id( $p['grouped'] ) ][1] );
		$this->assertSame( [ '', '' ], array_slice( $rows[ $id( $p['ok'] ) ], 3, 2 ), 'Simple products have no item group.' );
		$this->assertArrayNotHasKey( $id( $p['draft'] ), $rows, 'Unpublished products are not listed.' );
		$this->assertArrayNotHasKey( $id( $p['parent'] ), $rows, 'Variable parents are not items.' );

		$this->assertSame( 'true:true', $rows[ $id( $p['full'] ) ][1] );
		$options = explode( ',', $rows[ $id( $p['full'] ) ][2] );
		sort( $options );
		$this->assertSame( [ 'Color:Navy Blue', 'Size:L' ], $options );
		$this->assertSame( [ $id( $p['parent'] ), 'Shirt' ], array_slice( $rows[ $id( $p['full'] ) ], 3, 2 ) );
		$this->assertSame( [ $id( $p['parent'] ), 'Shirt' ], array_slice( $rows[ $id( $p['any'] ) ], 3, 2 ), 'All variants share one group id and title.' );
		$this->assertSame( 'false:true', $rows[ $id( $p['any'] ) ][1] );
		$this->assertSame( '', $rows[ $id( $p['any'] ) ][2] ?? '', '"Any" variations carry no option names.' );

		$state = SupplementaryFeed::state();
		$this->assertSame( count( $rows ), (int) $state['rows'] );
		$this->assertSame( 2, (int) $state['eligible'] );
	}

	public function test_xml_with_prices_is_well_formed(): void {
		$p = $this->catalog();
		$this->set_settings( [ 'feed_enabled' => 'yes', 'item_id_format' => 'woocommerce_gpf_{id}', 'feed_format' => 'xml', 'feed_price' => 'yes' ] );
		Plugin::instance()->feed->build_all();

		$xml = (string) file_get_contents( SupplementaryFeed::path( 'xml' ) );
		$doc = simplexml_load_string( $xml );
		$this->assertNotFalse( $doc );
		$this->assertCount( (int) SupplementaryFeed::state()['rows'], $doc->channel->item );

		$item = null;
		foreach ( $doc->channel->item as $candidate ) {
			$g = $candidate->children( 'http://base.google.com/ns/1.0' );
			if ( 'woocommerce_gpf_' . $p['full']->get_id() === (string) $g->id ) {
				$item = $g;
			}
		}
		$this->assertNotNull( $item );
		$this->assertSame( 'true', (string) $item->native_commerce->checkout_eligibility );
		$this->assertSame( 'true', (string) $item->native_commerce->cart_eligibility );
		$this->assertSame( 'woocommerce_gpf_' . $p['parent']->get_id(), (string) $item->item_group_id );
		$this->assertSame( 'Shirt', (string) $item->item_group_title );
		$this->assertSame( '20.00 USD', (string) $item->price );
		$this->assertSame( '15.00 USD', (string) $item->sale_price );
		$this->assertSame( 'in_stock', (string) $item->availability );
	}

	public function test_every_row_carries_both_native_commerce_flags(): void {
		$p = $this->catalog();
		$this->set_settings( [ 'feed_enabled' => 'yes', 'item_id_format' => 'woocommerce_gpf_{id}', 'feed_cart_eligibility' => 'checkout' ] );
		Plugin::instance()->feed->build_all();
		$rows = $this->tsv_rows();
		$this->assertSame( 'true:true', $rows[ 'woocommerce_gpf_' . $p['ok']->get_id() ][1] );
		$this->assertSame( 'false:false', $rows[ 'woocommerce_gpf_' . $p['oos']->get_id() ][1] );

		$this->set_settings( [ 'feed_enabled' => 'yes', 'item_id_format' => 'woocommerce_gpf_{id}', 'feed_cart_eligibility' => 'false', 'feed_format' => 'xml' ] );
		// A filter that drops the flags cannot remove them from the group.
		$drop = static function ( array $row ): array {
			unset( $row['eligible'], $row['cart_eligible'] );
			return $row;
		};
		add_filter( 'cucp_feed_row', $drop );
		Plugin::instance()->feed->build_all();
		remove_filter( 'cucp_feed_row', $drop );
		$doc = simplexml_load_string( (string) file_get_contents( SupplementaryFeed::path( 'xml' ) ) );
		foreach ( $doc->channel->item as $item ) {
			$g = $item->children( 'http://base.google.com/ns/1.0' );
			$this->assertSame( 'false', (string) $g->native_commerce->checkout_eligibility );
			$this->assertSame( 'false', (string) $g->native_commerce->cart_eligibility );
		}
	}

	public function test_item_group_can_be_switched_off_or_filtered(): void {
		$p   = $this->catalog();
		$row = SupplementaryFeed::row( $p['full'], array_merge( SupplementaryFeed::settings(), [ 'item_group' => false ] ) );
		$this->assertSame( '', $row['item_group_id'] );

		$filter = static fn(): string => "GROUP\tSHIRT-with-a-very-long-identifier-that-goes-past-fifty-characters";
		add_filter( 'cucp_feed_item_group_id', $filter );
		$row = SupplementaryFeed::row( $p['full'], SupplementaryFeed::settings() );
		remove_filter( 'cucp_feed_item_group_id', $filter );
		$this->assertSame( 50, mb_strlen( $row['item_group_id'] ) );
		$this->assertStringNotContainsString( "\t", $row['item_group_id'] );
	}

	public function test_large_catalogs_are_built_in_batches_through_action_scheduler(): void {
		$this->set_settings( [ 'feed_enabled' => 'yes', 'item_id_format' => '{id}', 'feed_variant_options' => 'no' ] );
		for ( $i = 0; $i < SupplementaryFeed::BATCH_SIZE + 5; $i++ ) {
			$product = new WC_Product_Simple();
			$product->set_name( "Bulk $i" );
			$product->set_regular_price( '1' );
			$product->set_status( 'publish' );
			$product->save();
		}

		Plugin::instance()->feed->build_all();
		$this->assertCount( SupplementaryFeed::BATCH_SIZE + 5, $this->tsv_rows() );
		$this->assertFileDoesNotExist( SupplementaryFeed::path( 'tmp' ) );

		Plugin::instance()->feed->start_build();
		$this->assertTrue( as_has_scheduled_action( SupplementaryFeed::BUILD_HOOK, [ 'page' => 1 ], 'cucp' ) );
		Plugin::instance()->feed->run_batch( 1 );
		$this->assertTrue( as_has_scheduled_action( SupplementaryFeed::BUILD_HOOK, [ 'page' => 2 ], 'cucp' ), 'Next batch is chained.' );
	}

	public function test_feed_is_served_only_with_the_current_token_while_enabled(): void {
		$this->create_virtual_product();
		Plugin::instance()->feed->build_all();
		$token = (string) SupplementaryFeed::state()['token'];

		$this->assertSame( 40, strlen( $token ) );
		$this->assertStringContainsString( 'cucp_feed=' . $token, SupplementaryFeed::url() );
		$this->assertNotSame( '', SupplementaryFeed::file_for_token( $token ) );
		$this->assertSame( '', SupplementaryFeed::file_for_token( 'nope' ) );
		$this->assertSame( '', SupplementaryFeed::file_for_token( '' ) );

		$dir = dirname( SupplementaryFeed::path( 'tsv' ) );
		$this->assertFileExists( $dir . '/.htaccess' );
		$this->assertFileExists( $dir . '/index.php' );
		$this->assertStringNotContainsString( $token, basename( SupplementaryFeed::path( 'tsv' ) ), 'File name does not reveal the token.' );

		SupplementaryFeed::rotate_token();
		$this->assertSame( '', SupplementaryFeed::file_for_token( $token ), 'Old URL stops working.' );

		$this->set_settings( [ 'feed_enabled' => 'no' ] );
		$this->assertSame( '', SupplementaryFeed::file_for_token( (string) SupplementaryFeed::state()['token'] ) );
	}

	public function test_schedule_follows_the_settings(): void {
		SupplementaryFeed::reschedule();
		$this->assertTrue( as_has_scheduled_action( SupplementaryFeed::SCHEDULE_HOOK, [], 'cucp' ) );
		$this->set_settings( [ 'feed_enabled' => 'no' ] );
		SupplementaryFeed::reschedule();
		$this->assertFalse( as_has_scheduled_action( SupplementaryFeed::SCHEDULE_HOOK, [], 'cucp' ) );
	}
}
