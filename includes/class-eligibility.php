<?php
/**
 * Which products may be bought through Google UCP checkout.
 *
 * Used by checkout (item_ineligible) and by the supplementary feed (native_commerce /
 * checkout_eligibility), so both always agree.
 * https://developers.google.com/merchant/ucp/guides/overview/error-codes (item_ineligible)
 *
 * @package Coalition\GoogleUCP
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Product eligibility rules.
 */
final class Eligibility {

	/**
	 * Product meta: "yes" excludes the product (and its variations) from Google checkout.
	 */
	public const EXCLUDE_META = '_cucp_exclude';

	/**
	 * Product meta: list of exclusion reason keys (see exclusion_reasons()) set on the product.
	 */
	public const REASONS_META = '_cucp_exclusion_reasons';

	/**
	 * Product types excluded by default: they need steps a native checkout cannot do (choose
	 * dates, recurring billing, external purchase, several products).
	 */
	public const DEFAULT_EXCLUDED_TYPES = [ 'grouped', 'external', 'subscription', 'variable-subscription', 'booking', 'accommodation-booking' ];

	/**
	 * Reason a product cannot be sold through Google, or '' if it can.
	 *
	 * Reasons: variable_parent, any_attribute, product_type, category, excluded, not_published,
	 * restricted:<reason key> (Google's ineligible categories, see exclusion_reasons()),
	 * not_purchasable, needs_shipping.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return string
	 */
	public static function reason( \WC_Product $product ): string {
		$parent = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : $product;
		$parent = $parent instanceof \WC_Product ? $parent : $product;
		$reason     = '';
		$restricted = self::restricted_reason( $parent, $product );

		if ( $product->is_type( 'variable' ) || $product->is_type( 'variable-subscription' ) ) {
			$reason = 'variable_parent'; // The platform must send the variation id.
		} elseif ( in_array( $parent->get_type(), self::excluded_types(), true ) || in_array( $product->get_type(), self::excluded_types(), true ) ) {
			$reason = 'product_type';
		} elseif ( 'publish' !== $parent->get_status() || '' !== (string) get_post_field( 'post_password', $parent->get_id() ) ) {
			$reason = 'not_published';
		} elseif ( 'yes' === $parent->get_meta( self::EXCLUDE_META ) || 'yes' === $product->get_meta( self::EXCLUDE_META ) ) {
			$reason = 'excluded';
		} elseif ( '' !== $restricted ) {
			$reason = 'restricted:' . $restricted;
		} elseif ( array_intersect( array_map( 'intval', $parent->get_category_ids() ), self::excluded_categories() ) ) {
			$reason = 'category';
		} elseif ( $product instanceof \WC_Product_Variation && in_array( '', array_map( 'strval', $product->get_variation_attributes() ), true ) ) {
			$reason = 'any_attribute'; // "Any colour" variations need a choice the platform cannot send.
		} elseif ( ! $product->is_purchasable() ) {
			$reason = 'not_purchasable';
		} elseif ( $product->needs_shipping() && ! Options::enabled( 'cap_fulfillment' ) ) {
			$reason = 'needs_shipping'; // Without the fulfillment capability no shipping address can be collected.
		}

		/**
		 * Filter the eligibility of a product for Google UCP checkout ('' = eligible).
		 *
		 * @param string      $reason  Reason code or ''.
		 * @param \WC_Product $product Product.
		 */
		return (string) apply_filters( 'cucp_product_ineligible_reason', $reason, $product );
	}

	/**
	 * Eligible for Google UCP checkout (stock is checked separately).
	 *
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	public static function is_eligible( \WC_Product $product ): bool {
		return '' === self::reason( $product );
	}

	/**
	 * Google's ineligible product categories, from the Merchant Center guide's "Product
	 * restrictions" (these must have checkout_eligibility empty or FALSE).
	 * https://developers.google.com/merchant/ucp/guides/overview/merchant-center
	 *
	 * @return array<string, string> key => label
	 */
	public static function exclusion_reasons(): array {
		return [
			'used'                => __( 'Used', 'coalition-google-ucp' ),
			'refurbished'         => __( 'Refurbished', 'coalition-google-ucp' ),
			'final_sale'          => __( 'Final sale (no returns)', 'coalition-google-ucp' ),
			'pre_order'           => __( 'Pre-order (future release, deferred fulfillment)', 'coalition-google-ucp' ),
			'age_restricted'      => __( 'Age-restricted (ID check, e.g. alcohol, tobacco)', 'coalition-google-ucp' ),
			'personalized'        => __( 'Personalized (engraving, monogram, custom design)', 'coalition-google-ucp' ),
			'freight'             => __( 'Freight or special shipping fees', 'coalition-google-ucp' ),
			'service'             => __( 'Service (lessons, classes, travel packages)', 'coalition-google-ucp' ),
			'rental'              => __( 'Rental or leasing', 'coalition-google-ucp' ),
			'virtual_item'        => __( 'Virtual item (in-game currency, skins)', 'coalition-google-ucp' ),
			'subscription'        => __( 'Subscription (recurring billing)', 'coalition-google-ucp' ),
			'installments'        => __( 'Installments or financing', 'coalition-google-ucp' ),
			'bundled_service'     => __( 'Bundled service (warranty, installation, setup)', 'coalition-google-ucp' ),
			'gifting'             => __( 'Gifting (split invoice, hidden price)', 'coalition-google-ucp' ),
			'in_store_activation' => __( 'Needs in-store activation', 'coalition-google-ucp' ),
			'software_dependency' => __( 'Needs software installed before purchase', 'coalition-google-ucp' ),
			'prohibited'          => __( 'Prohibited by Google Shopping policy', 'coalition-google-ucp' ),
		];
	}

	/**
	 * Exclusion reason that applies to a product ('' if none): set on the product (or its
	 * parent), or through one of its categories or tags (setting exclusion_rules).
	 *
	 * @param \WC_Product $main    Parent product (or the product itself).
	 * @param \WC_Product $product Product or variation.
	 * @return string Reason key.
	 */
	public static function restricted_reason( \WC_Product $main, \WC_Product $product ): string {
		$known = self::exclusion_reasons();
		foreach ( [ $product, $main ] as $item ) {
			foreach ( (array) $item->get_meta( self::REASONS_META ) as $key ) {
				if ( isset( $known[ (string) $key ] ) ) {
					return (string) $key;
				}
			}
		}
		$categories = array_map( 'intval', $main->get_category_ids() );
		$tags       = array_map( 'intval', $main->get_tag_ids() );
		foreach ( self::exclusion_rules() as $key => $rule ) {
			if ( isset( $known[ $key ] ) && ( array_intersect( $categories, $rule['categories'] ) || array_intersect( $tags, $rule['tags'] ) ) ) {
				return $key;
			}
		}
		return '';
	}

	/**
	 * Category and tag rules per exclusion reason (setting exclusion_rules).
	 *
	 * @return array<string, array{categories: int[], tags: int[]}>
	 */
	public static function exclusion_rules(): array {
		$rules = Options::get( 'exclusion_rules', [] );
		$out   = [];
		foreach ( is_array( $rules ) ? $rules : [] as $key => $rule ) {
			$rule = is_array( $rule ) ? $rule : [];
			$out[ (string) $key ] = [
				'categories' => array_values( array_filter( array_map( 'intval', (array) ( $rule['categories'] ?? [] ) ) ) ),
				'tags'       => array_values( array_filter( array_map( 'intval', (array) ( $rule['tags'] ?? [] ) ) ) ),
			];
		}
		return $out;
	}

	/**
	 * Excluded product types (setting excluded_product_types).
	 *
	 * @return string[]
	 */
	public static function excluded_types(): array {
		$settings = Options::all();
		$types    = isset( $settings['excluded_product_types'] ) && is_array( $settings['excluded_product_types'] )
			? $settings['excluded_product_types']
			: self::DEFAULT_EXCLUDED_TYPES;
		return array_values( array_map( 'strval', $types ) );
	}

	/**
	 * Excluded category ids (setting excluded_categories).
	 *
	 * @return int[]
	 */
	public static function excluded_categories(): array {
		$settings = Options::all();
		$ids      = isset( $settings['excluded_categories'] ) && is_array( $settings['excluded_categories'] ) ? $settings['excluded_categories'] : [];
		return array_values( array_filter( array_map( 'intval', $ids ) ) );
	}

	/**
	 * Product types the admin can exclude: WooCommerce's types plus known extension types.
	 *
	 * @return array<string, string> type => label
	 */
	public static function known_types(): array {
		$types = function_exists( 'wc_get_product_types' ) ? wc_get_product_types() : [];
		$extra = [
			'subscription'          => __( 'Simple subscription', 'coalition-google-ucp' ),
			'variable-subscription' => __( 'Variable subscription', 'coalition-google-ucp' ),
			'booking'               => __( 'Bookable product', 'coalition-google-ucp' ),
			'accommodation-booking' => __( 'Accommodation booking', 'coalition-google-ucp' ),
			'bundle'                => __( 'Product bundle', 'coalition-google-ucp' ),
			'composite'             => __( 'Composite product', 'coalition-google-ucp' ),
		];
		return $types + $extra;
	}
}
