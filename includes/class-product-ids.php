<?php
/**
 * Product ids shared with Google: the checkout item.id and the Merchant Center feed id.
 *
 * The same id must appear in the store's Merchant Center feed (whatever plugin emits it), in the
 * supplementary feed and in checkout requests. The format is a template so it can match any feed
 * plugin: "{id}", "{sku}", "woocommerce_gpf_{id}", "gla_{id}", "{parent_id}_{id}", ...
 * Simple products and variations each get their own id; variable parents are never sold.
 *
 * @package Coalition\GoogleUCP
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Maps WooCommerce products to Google item ids and back.
 */
final class ProductIds {

	public const DEFAULT_FORMAT = '{id}';

	/**
	 * Placeholders and the regex each one matches when reading an id back.
	 */
	private const PLACEHOLDERS = [
		'{id}'         => '(?P<id>\d+)',
		'{parent_id}'  => '(?P<parent_id>\d+)',
		'{sku}'        => '(?P<sku>.+?)',
		'{parent_sku}' => '(?P<parent_sku>.+?)',
	];

	/**
	 * Id mode: "format" (template) or "custom_meta" (a product meta key holds the id).
	 *
	 * @return string
	 */
	public static function mode(): string {
		$settings = self::settings();
		return 'custom_meta' === ( $settings['product_id_mapping'] ?? '' ) && '' !== self::meta_key() ? 'custom_meta' : 'format';
	}

	/**
	 * Id template. Older settings ("id" / "sku" mapping) map to "{id}" / "{sku}".
	 *
	 * @return string
	 */
	public static function format(): string {
		$settings = self::settings();
		$format   = trim( (string) ( $settings['item_id_format'] ?? '' ) );
		if ( '' === $format ) {
			$format = 'sku' === ( $settings['product_id_mapping'] ?? '' ) ? '{sku}' : self::DEFAULT_FORMAT;
		}
		return self::is_valid_format( $format ) ? $format : self::DEFAULT_FORMAT;
	}

	/**
	 * A template must contain {id} or {sku} to identify one product.
	 *
	 * @param string $format Template.
	 * @return bool
	 */
	public static function is_valid_format( string $format ): bool {
		return ( str_contains( $format, '{id}' ) || str_contains( $format, '{sku}' ) ) && strlen( $format ) <= 100;
	}

	/**
	 * Google item id for a product or variation ('' if it has none, e.g. "{sku}" and no SKU).
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return string
	 */
	public static function external_id( \WC_Product $product ): string {
		if ( 'custom_meta' === self::mode() ) {
			$id = (string) $product->get_meta( self::meta_key() );
		} else {
			$parent    = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : null;
			$parent_id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
			$values    = [
				'{id}'         => (string) $product->get_id(),
				'{parent_id}'  => (string) $parent_id,
				'{sku}'        => (string) $product->get_sku(),
				'{parent_sku}' => $parent instanceof \WC_Product ? (string) $parent->get_sku() : (string) $product->get_sku(),
			];
			$format = self::format();
			foreach ( $values as $placeholder => $value ) {
				if ( str_contains( $format, $placeholder ) && '' === $value ) {
					return '';
				}
			}
			$id = strtr( $format, $values );
		}
		/**
		 * Filter the Google item id of a product.
		 *
		 * @param string      $id      Item id.
		 * @param \WC_Product $product Product.
		 */
		return (string) apply_filters( 'cucp_product_external_id', $id, $product );
	}

	/**
	 * Product for a Google item id, or null. The match is confirmed by rebuilding the id.
	 *
	 * @param string $item_id Item id from the platform.
	 * @return \WC_Product|null
	 */
	public static function resolve( string $item_id ): ?\WC_Product {
		$item_id = trim( $item_id );
		if ( '' === $item_id || strlen( $item_id ) > 200 ) {
			return null;
		}

		$product = 'custom_meta' === self::mode() ? self::by_meta( $item_id ) : self::by_format( $item_id );
		if ( ! $product instanceof \WC_Product || self::external_id( $product ) !== $item_id ) {
			return null;
		}
		return $product;
	}

	/**
	 * Lookup through the id template.
	 *
	 * @param string $item_id Item id.
	 * @return \WC_Product|null
	 */
	private static function by_format( string $item_id ): ?\WC_Product {
		if ( ! preg_match( self::pattern(), $item_id, $m ) ) {
			return null;
		}
		if ( ! empty( $m['id'] ) ) {
			$product = wc_get_product( (int) $m['id'] );
			return $product instanceof \WC_Product ? $product : null;
		}
		if ( empty( $m['sku'] ) ) {
			return null;
		}
		$product = self::by_sku( $m['sku'] );
		if ( $product instanceof \WC_Product && self::external_id( $product ) === $item_id ) {
			return $product;
		}
		// A SKU that contains the template's separator (e.g. "shop-{parent_sku}-{sku}" with SKU
		// "MUG-1") makes the split ambiguous: try every SKU length; the rebuilt id confirms the match.
		$length = mb_strlen( $item_id );
		for ( $n = 1; $n <= $length; $n++ ) {
			if ( preg_match( self::pattern( '(?P<sku>.{' . $n . '})' ), $item_id, $alt ) && $alt['sku'] !== $m['sku'] ) {
				$product = self::by_sku( $alt['sku'] );
				if ( $product instanceof \WC_Product && self::external_id( $product ) === $item_id ) {
					return $product;
				}
			}
		}
		return null;
	}

	/**
	 * Regex for the id template.
	 *
	 * @param string|null $sku_group Replacement for the {sku} group (null: lazy match).
	 * @return string
	 */
	private static function pattern( ?string $sku_group = null ): string {
		$groups = self::PLACEHOLDERS;
		if ( null !== $sku_group ) {
			$groups['{sku}'] = $sku_group;
		}
		$quoted = array_combine( array_map( static fn( $p ) => preg_quote( $p, '/' ), array_keys( $groups ) ), $groups );
		return '/^' . strtr( preg_quote( self::format(), '/' ), $quoted ) . '$/u';
	}

	/**
	 * Product by SKU.
	 *
	 * @param string $sku SKU.
	 * @return \WC_Product|null
	 */
	private static function by_sku( string $sku ): ?\WC_Product {
		$id      = wc_get_product_id_by_sku( $sku );
		$product = $id ? wc_get_product( $id ) : null;
		return $product instanceof \WC_Product ? $product : null;
	}

	/**
	 * Lookup through the custom meta key (products and variations).
	 *
	 * @param string $item_id Item id.
	 * @return \WC_Product|null
	 */
	private static function by_meta( string $item_id ): ?\WC_Product {
		$query = new \WP_Query(
			[
				'post_type'      => [ 'product', 'product_variation' ],
				'post_status'    => [ 'publish', 'private' ],
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => self::meta_key(),
						'value' => $item_id,
					],
				],
			]
		);
		$product = ! empty( $query->posts[0] ) ? wc_get_product( (int) $query->posts[0] ) : null;
		return $product instanceof \WC_Product ? $product : null;
	}

	/**
	 * Custom meta key holding the id.
	 *
	 * @return string
	 */
	private static function meta_key(): string {
		return sanitize_key( (string) ( self::settings()['custom_meta_field'] ?? '' ) );
	}

	/**
	 * Plugin settings.
	 *
	 * @return array
	 */
	private static function settings(): array {
		$settings = get_option( 'cucp_settings', [] );
		return is_array( $settings ) ? $settings : [];
	}
}
