<?php
/**
 * Product edit screen: "Exclude from Google UCP checkout" checkbox.
 *
 * @package Coalition\GoogleUCP\Admin
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP\Admin;

use Coalition\GoogleUCP\Eligibility;

defined( 'ABSPATH' ) || exit;

/**
 * Per-product eligibility field (applies to the product and all its variations).
 */
class ProductFields {

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'woocommerce_product_options_general_product_data', [ $this, 'render' ] );
		add_action( 'woocommerce_admin_process_product_object', [ $this, 'save' ] );
	}

	/**
	 * Checkbox in Product data > General.
	 */
	public function render(): void {
		echo '<div class="options_group">';
		woocommerce_wp_checkbox(
			[
				'id'          => Eligibility::EXCLUDE_META,
				'label'       => __( 'Google UCP', 'coalition-google-ucp' ),
				'description' => __( 'Exclude from Google UCP checkout (also marks it ineligible in the supplementary feed).', 'coalition-google-ucp' ),
			]
		);
		global $post;
		$product = $post instanceof \WP_Post ? wc_get_product( $post->ID ) : null;
		$current = $product instanceof \WC_Product ? array_map( 'strval', (array) $product->get_meta( Eligibility::REASONS_META ) ) : [];
		echo '<fieldset class="form-field"><legend>' . esc_html__( 'Google ineligible category', 'coalition-google-ucp' ) . '</legend><span class="description">' . esc_html__( 'Tick what applies: Google does not allow these products in UCP checkout. Category and tag rules are on the Google UCP settings, Products tab.', 'coalition-google-ucp' ) . '</span><br />';
		foreach ( Eligibility::exclusion_reasons() as $key => $label ) {
			echo '<label style="display: inline-block; min-width: 240px; float: none; margin: 0;"><input type="checkbox" name="' . esc_attr( Eligibility::REASONS_META ) . '[]" value="' . esc_attr( $key ) . '"' . checked( in_array( $key, $current, true ), true, false ) . ' /> ' . esc_html( $label ) . '</label> ';
		}
		echo '</fieldset>';
		echo '</div>';
	}

	/**
	 * Save the checkbox (WooCommerce has already checked the nonce and capability).
	 *
	 * @param \WC_Product $product Product being saved.
	 */
	public function save( \WC_Product $product ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by WooCommerce's product save.
		$product->update_meta_data( Eligibility::EXCLUDE_META, isset( $_POST[ Eligibility::EXCLUDE_META ] ) ? 'yes' : 'no' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by WooCommerce's product save.
		$posted  = isset( $_POST[ Eligibility::REASONS_META ] ) ? array_map( 'sanitize_key', array_map( 'strval', (array) wp_unslash( $_POST[ Eligibility::REASONS_META ] ) ) ) : [];
		$reasons = array_values( array_intersect( array_keys( Eligibility::exclusion_reasons() ), $posted ) );
		if ( $reasons ) {
			$product->update_meta_data( Eligibility::REASONS_META, $reasons );
		} else {
			$product->delete_meta_data( Eligibility::REASONS_META );
		}
	}
}
