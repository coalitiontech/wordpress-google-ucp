<?php
/**
 * WooCommerce > Orders: filter for orders placed through Google UCP.
 *
 * @package Coalition\GoogleUCP\Admin
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Adds an "Origin: Google UCP" dropdown to the Orders list (HPOS and legacy posts table).
 *
 * The filter matches orders carrying the checkout session id the plugin saves on every order
 * it creates (`_cucp_session_id`), so it also finds orders from before version 1.1.5, whose
 * created_via was `google_ucp`. Read-only: it only narrows the list, so no nonce is needed.
 */
class OrderListFilter {

	/**
	 * Query parameter of the filter.
	 */
	public const PARAM = 'cucp_origin';

	/**
	 * Its value for Google UCP orders.
	 */
	public const VALUE = 'google-ucp';

	/**
	 * Order meta every Google UCP order carries.
	 */
	private const SESSION_META = '_cucp_session_id';

	/**
	 * Constructor.
	 */
	public function __construct() {
		// HPOS orders list.
		add_action( 'woocommerce_order_list_table_restrict_manage_orders', [ $this, 'render_hpos' ], 20, 2 );
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', [ $this, 'filter_hpos_query' ] );
		// Legacy (posts) orders list.
		add_action( 'restrict_manage_posts', [ $this, 'render_legacy' ], 20, 2 );
		add_action( 'pre_get_posts', [ $this, 'filter_legacy_query' ] );
	}

	/**
	 * Whether the filter is selected.
	 *
	 * @return bool
	 */
	public static function is_selected(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filter.
		return isset( $_GET[ self::PARAM ] ) && self::VALUE === sanitize_key( wp_unslash( $_GET[ self::PARAM ] ) );
	}

	/**
	 * Dropdown on the HPOS orders list.
	 *
	 * @param string $order_type Order type.
	 * @param string $which      top or bottom.
	 */
	public function render_hpos( $order_type, $which = 'top' ): void {
		if ( 'shop_order' === $order_type && 'top' === $which ) {
			$this->render();
		}
	}

	/**
	 * Dropdown on the legacy orders list.
	 *
	 * @param string $post_type Post type.
	 * @param string $which     top or bottom.
	 */
	public function render_legacy( $post_type, $which = 'top' ): void {
		if ( 'shop_order' === $post_type && 'top' === $which ) {
			$this->render();
		}
	}

	/**
	 * The dropdown.
	 */
	private function render(): void {
		echo '<label class="screen-reader-text" for="cucp-origin-filter">' . esc_html__( 'Filter by origin', 'coalition-google-ucp' ) . '</label>';
		echo '<select name="' . esc_attr( self::PARAM ) . '" id="cucp-origin-filter">';
		echo '<option value="">' . esc_html__( 'All origins', 'coalition-google-ucp' ) . '</option>';
		echo '<option value="' . esc_attr( self::VALUE ) . '"' . selected( self::is_selected(), true, false ) . '>' . esc_html__( 'Google UCP', 'coalition-google-ucp' ) . '</option>';
		echo '</select>';
	}

	/**
	 * Restrict the HPOS orders query.
	 *
	 * @param mixed $args wc_get_orders arguments.
	 * @return mixed
	 */
	public function filter_hpos_query( $args ) {
		if ( ! is_array( $args ) || ! self::is_selected() ) {
			return $args;
		}
		$args['meta_query'] = self::with_condition( $args['meta_query'] ?? [] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		return $args;
	}

	/**
	 * Restrict the legacy orders query.
	 *
	 * @param mixed $query Query.
	 */
	public function filter_legacy_query( $query ): void {
		if ( ! $query instanceof \WP_Query || ! is_admin() || ! $query->is_main_query() || 'shop_order' !== $query->get( 'post_type' ) || ! self::is_selected() ) {
			return;
		}
		$query->set( 'meta_query', self::with_condition( $query->get( 'meta_query' ) ) );
	}

	/**
	 * A meta query with the Google UCP condition added (AND) to an existing one.
	 *
	 * @param mixed $meta_query Existing meta query.
	 * @return array
	 */
	private static function with_condition( $meta_query ): array {
		$condition = [
			'key'     => self::SESSION_META,
			'compare' => 'EXISTS',
		];
		if ( ! is_array( $meta_query ) || [] === $meta_query ) {
			return [ $condition ];
		}
		return [
			'relation' => 'AND',
			$meta_query,
			$condition,
		];
	}
}
