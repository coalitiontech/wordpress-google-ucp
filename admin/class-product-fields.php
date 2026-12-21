<?php
/**
 * Product edit screen: "Exclude from Google UCP checkout" checkbox.
 *
 * The per-product "Google ineligible category" list is not shown. Reasons already stored on a
 * product (Eligibility::REASONS_META) still make it ineligible in checkout and the feed; the
 * screen lists them on one line and saving the product keeps them.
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
		$labels  = $product instanceof \WC_Product ? self::stored_reason_labels( $product ) : [];
		if ( $labels ) {
			/* translators: %s: comma-separated reasons, e.g. "Used, Final sale". */
			echo '<p class="form-field cucp-ineligible-reasons">' . esc_html( sprintf( __( 'Marked ineligible: %s', 'coalition-google-ucp' ), implode( ', ', $labels ) ) ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Labels of the known ineligible categories stored on a product (unknown keys are ignored, as
	 * Eligibility does).
	 *
	 * @param \WC_Product $product Product.
	 * @return string[]
	 */
	public static function stored_reason_labels( \WC_Product $product ): array {
		$known  = Eligibility::exclusion_reasons();
		$labels = [];
		foreach ( array_map( 'strval', (array) $product->get_meta( Eligibility::REASONS_META ) ) as $key ) {
			if ( isset( $known[ $key ] ) ) {
				$labels[ $key ] = $known[ $key ];
			}
		}
		return array_values( $labels );
	}

	/**
	 * Save the checkbox (WooCommerce has already checked the nonce and capability). Stored
	 * ineligible categories are not on the form and are kept as they are.
	 *
	 * @param \WC_Product $product Product being saved.
	 */
	public function save( \WC_Product $product ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by WooCommerce's product save.
		$product->update_meta_data( Eligibility::EXCLUDE_META, isset( $_POST[ Eligibility::EXCLUDE_META ] ) ? 'yes' : 'no' );
	}
}
