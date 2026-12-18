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
	}
}
