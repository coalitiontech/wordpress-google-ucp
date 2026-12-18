<?php
/**
 * Merchant Center supplementary feed: the native_commerce group per item.
 *
 * Google overwrites the whole native_commerce group on each upload ("You must include all
 * applicable flags in every update, or missing flags will be erased"), so every row always
 * carries both checkout_eligibility and cart_eligibility. Variations also carry item_group_id and
 * item_group_title (strongly recommended with variant_option).
 *
 * One row per sellable item (simple products and variations; variable parents are skipped), keyed
 * by the same Google item id as checkout (ProductIds). Eligibility comes from Eligibility plus
 * stock. Built in batches through Action Scheduler into a protected uploads folder and served at
 * a secret-token URL for Merchant Center's scheduled fetch.
 * https://developers.google.com/merchant/ucp/guides/overview/merchant-center
 * https://support.google.com/merchants/answer/17251586
 * https://support.google.com/merchants/answer/17085214 (variant_option)
 * https://support.google.com/merchants/answer/6324507 (item_group_id)
 * https://support.google.com/merchants/answer/17085146 (item_group_title)
 *
 * @package Coalition\GoogleUCP
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Builds and serves the supplementary feed.
 */
class SupplementaryFeed {

	public const BUILD_HOOK    = 'cucp_feed_build';
	public const SCHEDULE_HOOK = 'cucp_feed_schedule';
	public const STATE_OPTION  = 'cucp_feed_state';
	public const BATCH_SIZE    = 200;
	public const QUERY_VAR     = 'cucp_feed';
	private const GROUP        = 'cucp';
	private const DIR          = 'cucp-feed';

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param Logger $logger Logger.
	 */
	public function __construct( Logger $logger ) {
		$this->logger = $logger;
		add_action( self::SCHEDULE_HOOK, [ $this, 'start_build' ] );
		add_action( self::BUILD_HOOK, [ $this, 'run_batch' ], 10, 1 );
		add_action( 'init', [ $this, 'maybe_serve' ], 1 );
		add_action( 'admin_init', [ $this, 'ensure_schedule' ] );
	}

	/**
	 * Feed settings with defaults.
	 *
	 * @return array{enabled: bool, format: string, variant_options: bool, item_group: bool, cart_eligibility: string, price: bool, interval_hours: int}
	 */
	public static function settings(): array {
		$s    = Options::all();
		$cart = (string) ( $s['feed_cart_eligibility'] ?? 'true' );
		return [
			'enabled'          => 'yes' === ( $s['feed_enabled'] ?? 'no' ),
			'format'           => 'xml' === ( $s['feed_format'] ?? 'tsv' ) ? 'xml' : 'tsv',
			'variant_options'  => 'no' !== ( $s['feed_variant_options'] ?? 'yes' ),
			'item_group'       => 'no' !== ( $s['feed_item_group'] ?? 'yes' ),
			'cart_eligibility' => in_array( $cart, [ 'true', 'checkout', 'false' ], true ) ? $cart : 'true',
			'price'            => 'yes' === ( $s['feed_price'] ?? 'no' ),
			'interval_hours'   => max( 1, min( 168, (int) ( $s['feed_interval_hours'] ?? 24 ) ) ),
		];
	}

	/**
	 * Build state: token, file name, last build time, row counts.
	 *
	 * @return array
	 */
	public static function state(): array {
		$state = get_option( self::STATE_OPTION, [] );
		$state = is_array( $state ) ? $state : [];
		if ( empty( $state['token'] ) ) {
			$state['token'] = wp_generate_password( 40, false );
			update_option( self::STATE_OPTION, $state, false );
		}
		return $state;
	}

	/**
	 * New secret URL (the old one stops working).
	 */
	public static function rotate_token(): void {
		$state          = self::state();
		$state['token'] = wp_generate_password( 40, false );
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Public fetch URL for Merchant Center.
	 *
	 * @return string
	 */
	public static function url(): string {
		return add_query_arg( self::QUERY_VAR, self::state()['token'], home_url( '/' ) );
	}

	/**
	 * Keep the recurring build scheduled while the feed is on (checked at most hourly).
	 */
	public function ensure_schedule(): void {
		if ( get_transient( 'cucp_feed_schedule_checked' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		set_transient( 'cucp_feed_schedule_checked', 1, HOUR_IN_SECONDS );
		self::reschedule();
	}

	/**
	 * (Re)create the recurring schedule from the settings; remove it when the feed is off.
	 */
	public static function reschedule(): void {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}
		$settings = self::settings();
		$interval = $settings['interval_hours'] * HOUR_IN_SECONDS;
		$state    = self::state();
		if ( ! $settings['enabled'] ) {
			as_unschedule_all_actions( self::SCHEDULE_HOOK, [], self::GROUP );
			return;
		}
		if ( (int) ( $state['interval'] ?? 0 ) !== $interval || ! as_has_scheduled_action( self::SCHEDULE_HOOK, [], self::GROUP ) ) {
			as_unschedule_all_actions( self::SCHEDULE_HOOK, [], self::GROUP );
			as_schedule_recurring_action( time() + 60, $interval, self::SCHEDULE_HOOK, [], self::GROUP );
			$state['interval'] = $interval;
			update_option( self::STATE_OPTION, $state, false );
		}
	}

	/**
	 * Start a build (recurring schedule, "Generate now", or settings save).
	 */
	public function start_build(): void {
		if ( ! self::settings()['enabled'] ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_unschedule_all_actions( self::BUILD_HOOK, [], self::GROUP );
			as_enqueue_async_action( self::BUILD_HOOK, [ 'page' => 1 ], self::GROUP );
		} else {
			$this->build_all();
		}
	}

	/**
	 * Build the whole feed in this request (small catalogs, tools, tests).
	 */
	public function build_all(): void {
		$page = 1;
		while ( $this->build_batch( $page, false ) ) {
			++$page;
		}
	}

	/**
	 * Action Scheduler callback for one batch.
	 *
	 * @param int $page 1-based batch number.
	 */
	public function run_batch( int $page ): void {
		$this->build_batch( $page );
	}

	/**
	 * Write one batch; schedules the next one. Returns true while more batches remain.
	 *
	 * @param int  $page          1-based batch number.
	 * @param bool $schedule_next Queue the next batch through Action Scheduler.
	 * @return bool
	 */
	public function build_batch( int $page, bool $schedule_next = true ): bool {
		$settings = self::settings();
		$tmp      = self::path( 'tmp' );
		if ( '' === $tmp ) {
			$this->logger->error( 'Feed: uploads folder not writable' );
			return false;
		}
		if ( 1 === $page ) {
			file_put_contents( $tmp, self::header( $settings ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			update_option( self::STATE_OPTION, array_merge( self::state(), [ 'building' => time(), 'rows_tmp' => 0, 'eligible_tmp' => 0 ] ), false );
		}

		$products = wc_get_products(
			[
				'status'  => 'publish',
				'type'    => array_values( array_diff( array_merge( [ 'simple', 'variation' ], array_keys( Eligibility::known_types() ) ), [ 'variable', 'variable-subscription' ] ) ),
				'limit'   => self::BATCH_SIZE,
				'page'    => $page,
				'orderby' => 'ID',
				'order'   => 'ASC',
			]
		);
		$products = is_array( $products ) ? $products : [];

		$out      = '';
		$rows     = 0;
		$eligible = 0;
		foreach ( $products as $product ) {
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$row = self::row( $product, $settings );
			if ( null === $row ) {
				continue;
			}
			$out .= 'xml' === $settings['format'] ? self::xml_item( $row ) : self::tsv_line( $row, $settings );
			++$rows;
			$eligible += $row['eligible'] ? 1 : 0;
		}
		file_put_contents( $tmp, $out, FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$state                  = self::state();
		$state['rows_tmp']      = (int) ( $state['rows_tmp'] ?? 0 ) + $rows;
		$state['eligible_tmp']  = (int) ( $state['eligible_tmp'] ?? 0 ) + $eligible;
		$more                   = count( $products ) === self::BATCH_SIZE;

		if ( $more ) {
			update_option( self::STATE_OPTION, $state, false );
			if ( $schedule_next && function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( self::BUILD_HOOK, [ 'page' => $page + 1 ], self::GROUP );
			}
			return true;
		}

		if ( 'xml' === $settings['format'] ) {
			file_put_contents( $tmp, "</channel>\n</rss>\n", FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$final = self::path( $settings['format'] );
		rename( $tmp, $final ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		$state['built_at'] = time();
		$state['format']   = $settings['format'];
		$state['rows']     = $state['rows_tmp'];
		$state['eligible'] = $state['eligible_tmp'];
		unset( $state['building'], $state['rows_tmp'], $state['eligible_tmp'] );
		update_option( self::STATE_OPTION, $state, false );
		$this->logger->info( 'Supplementary feed built', [ 'rows' => $state['rows'], 'eligible' => $state['eligible'] ] );
		return false;
	}

	/**
	 * Feed row for one product, or null if it has no Google id.
	 *
	 * @param \WC_Product $product  Product or variation.
	 * @param array       $settings Feed settings.
	 * @return array|null
	 */
	public static function row( \WC_Product $product, array $settings ): ?array {
		$id     = ProductIds::external_id( $product );
		$reason = Eligibility::reason( $product );
		if ( '' === $id || 'not_published' === $reason ) {
			return null; // No Google id, or not on the storefront (draft/private parent).
		}
		$eligible = '' === $reason && $product->is_in_stock();
		$row      = [
			'id'               => $id,
			'eligible'         => $eligible,
			'cart_eligible'    => 'checkout' === $settings['cart_eligibility'] ? $eligible : 'true' === $settings['cart_eligibility'],
			'options'          => [],
			'item_group_id'    => '',
			'item_group_title' => '',
		];
		if ( $settings['item_group'] && $product instanceof \WC_Product_Variation ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent instanceof \WC_Product ) {
				$row['item_group_id']    = self::item_group_id( $parent );
				$row['item_group_title'] = mb_substr( self::tsv( wp_strip_all_tags( $parent->get_name() ) ), 0, 150 );
			}
		}
		// Variants of one group must share the same option names, so "any" variations get none.
		if ( $settings['variant_options'] && $product instanceof \WC_Product_Variation && ! in_array( '', array_map( 'strval', $product->get_variation_attributes( false ) ), true ) ) {
			foreach ( $product->get_variation_attributes( false ) as $taxonomy => $value ) {
				$name  = wc_attribute_label( (string) $taxonomy, $product );
				$term  = taxonomy_exists( (string) $taxonomy ) ? get_term_by( 'slug', (string) $value, (string) $taxonomy ) : false;
				$label = $term instanceof \WP_Term ? $term->name : (string) $value;
				if ( '' !== $label ) {
					$row['options'][ $name ] = $label;
				}
			}
		}
		if ( $settings['price'] ) {
			$currency            = get_woocommerce_currency();
			$row['price']        = wc_format_decimal( (string) $product->get_regular_price(), wc_get_price_decimals() ) . ' ' . $currency;
			$row['sale_price']   = $product->is_on_sale() ? wc_format_decimal( (string) $product->get_sale_price(), wc_get_price_decimals() ) . ' ' . $currency : '';
			$row['availability'] = $product->is_in_stock() ? ( $product->is_on_backorder() ? 'backorder' : 'in_stock' ) : 'out_of_stock';
		}
		/**
		 * Filter a supplementary feed row.
		 *
		 * @param array       $row     id, eligible, cart_eligible, options, item_group_id,
		 *                             item_group_title, (price, sale_price, availability).
		 * @param \WC_Product $product Product.
		 */
		$row = (array) apply_filters( 'cucp_feed_row', $row, $product );
		// Both native_commerce flags are always sent (the group is replaced on each upload).
		$row['eligible']      = ! empty( $row['eligible'] );
		$row['cart_eligible'] = ! empty( $row['cart_eligible'] );
		$row['options']       = isset( $row['options'] ) && is_array( $row['options'] ) ? $row['options'] : [];
		foreach ( [ 'item_group_id', 'item_group_title' ] as $key ) {
			$row[ $key ] = isset( $row[ $key ] ) ? (string) $row[ $key ] : '';
		}
		return $row;
	}

	/**
	 * The item_group_id of a variable product: its id in the item-id format (so it matches what
	 * feed plugins send, e.g. woocommerce_gpf_12, gla_12), else the product id. Google allows
	 * 1-50 characters; letters, digits, underscores and dashes are recommended.
	 *
	 * @param \WC_Product $variable Variable product.
	 * @return string
	 */
	public static function item_group_id( \WC_Product $variable ): string {
		$id = ProductIds::external_id( $variable );
		$id = '' === $id ? (string) $variable->get_id() : $id;
		/**
		 * Filter the item_group_id of a variable product (match your main feed's value).
		 *
		 * @param string      $id       Group id.
		 * @param \WC_Product $variable Variable product.
		 */
		$id = (string) apply_filters( 'cucp_feed_item_group_id', $id, $variable );
		return mb_substr( self::tsv( $id ), 0, 50 );
	}

	/**
	 * File header (TSV header line or XML preamble).
	 *
	 * @param array $settings Feed settings.
	 * @return string
	 */
	private static function header( array $settings ): string {
		if ( 'xml' === $settings['format'] ) {
			return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
				. '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n<channel>\n"
				. '<title>' . self::xml( get_bloginfo( 'name' ) . ' - Google UCP supplementary feed' ) . "</title>\n"
				. '<link>' . self::xml( home_url( '/' ) ) . "</link>\n";
		}
		$columns = [ 'id', 'native_commerce(checkout_eligibility:cart_eligibility)' ];
		if ( $settings['variant_options'] ) {
			$columns[] = 'variant_option';
		}
		if ( $settings['item_group'] ) {
			array_push( $columns, 'item_group_id', 'item_group_title' );
		}
		if ( $settings['price'] ) {
			array_push( $columns, 'price', 'sale_price', 'availability' );
		}
		return implode( "\t", $columns ) . "\n";
	}

	/**
	 * TSV line.
	 *
	 * @param array $row      Row.
	 * @param array $settings Settings.
	 * @return string
	 */
	private static function tsv_line( array $row, array $settings ): string {
		$cells = [ self::tsv( $row['id'] ), ( $row['eligible'] ? 'true' : 'false' ) . ':' . ( $row['cart_eligible'] ? 'true' : 'false' ) ];
		if ( $settings['variant_options'] ) {
			$pairs = [];
			foreach ( $row['options'] as $name => $value ) {
				$pairs[] = self::tsv_option( (string) $name ) . ':' . self::tsv_option( (string) $value );
			}
			$cells[] = implode( ',', $pairs );
		}
		if ( $settings['item_group'] ) {
			array_push( $cells, self::tsv( $row['item_group_id'] ), self::tsv( $row['item_group_title'] ) );
		}
		if ( $settings['price'] ) {
			array_push( $cells, self::tsv( (string) $row['price'] ), self::tsv( (string) $row['sale_price'] ), (string) $row['availability'] );
		}
		return implode( "\t", $cells ) . "\n";
	}

	/**
	 * XML item.
	 *
	 * @param array $row Row.
	 * @return string
	 */
	private static function xml_item( array $row ): string {
		$xml = '<item><g:id>' . self::xml( $row['id'] ) . '</g:id><g:native_commerce>'
			. '<g:checkout_eligibility>' . ( $row['eligible'] ? 'true' : 'false' ) . '</g:checkout_eligibility>'
			. '<g:cart_eligibility>' . ( $row['cart_eligible'] ? 'true' : 'false' ) . '</g:cart_eligibility>'
			. '</g:native_commerce>';
		foreach ( $row['options'] as $name => $value ) {
			$xml .= '<g:variant_option><g:name>' . self::xml( (string) $name ) . '</g:name><g:value>' . self::xml( (string) $value ) . '</g:value></g:variant_option>';
		}
		foreach ( [ 'item_group_id', 'item_group_title', 'price', 'sale_price', 'availability' ] as $key ) {
			if ( ! empty( $row[ $key ] ) ) {
				$xml .= '<g:' . $key . '>' . self::xml( (string) $row[ $key ] ) . '</g:' . $key . '>';
			}
		}
		return $xml . "</item>\n";
	}

	/**
	 * TSV cell: no tabs or line breaks.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function tsv( string $value ): string {
		return trim( (string) preg_replace( '/[\t\r\n]+/', ' ', $value ) );
	}

	/**
	 * Variant option name/value: colons and commas are separators, so they are replaced.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function tsv_option( string $value ): string {
		return mb_substr( trim( (string) preg_replace( '/[\t\r\n:,]+/', ' ', $value ) ), 0, 250 );
	}

	/**
	 * XML text.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function xml( string $value ): string {
		return htmlspecialchars( $value, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * File path in the protected feed folder ('' if it cannot be created). The file name is
	 * derived from the secret token, so it cannot be guessed even where .htaccess is ignored.
	 *
	 * @param string $kind tsv, xml or tmp.
	 * @return string
	 */
	public static function path( string $kind ): string {
		$uploads = wp_upload_dir( null, false );
		$dir     = trailingslashit( (string) $uploads['basedir'] ) . self::DIR;
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return $dir . '/feed-' . substr( hash( 'sha256', self::state()['token'] ), 0, 32 ) . '.' . $kind;
	}

	/**
	 * Built feed file for a request token, or '' (feed off, wrong token, not built yet).
	 *
	 * @param string $token Token from the URL.
	 * @return string
	 */
	public static function file_for_token( string $token ): string {
		$state = self::state();
		if ( ! self::settings()['enabled'] || '' === $token || ! hash_equals( (string) $state['token'], $token ) ) {
			return '';
		}
		$path = self::path( (string) ( $state['format'] ?? 'tsv' ) );
		return '' !== $path && is_readable( $path ) ? $path : '';
	}

	/**
	 * Serve the feed at /?cucp_feed=TOKEN (Merchant Center scheduled fetch).
	 */
	public function maybe_serve(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- secret-token URL, read-only.
		$token = isset( $_GET[ self::QUERY_VAR ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ) ) : '';
		if ( '' === $token ) {
			return;
		}
		$state = self::state();
		$path  = self::file_for_token( $token );
		if ( '' === $path ) {
			status_header( 404 );
			nocache_headers();
			exit;
		}
		$is_xml = 'xml' === ( $state['format'] ?? 'tsv' );
		status_header( 200 );
		header( 'Content-Type: ' . ( $is_xml ? 'application/xml' : 'text/tab-separated-values' ) . '; charset=utf-8' );
		header( 'Content-Disposition: inline; filename="google-ucp-supplementary.' . ( $is_xml ? 'xml' : 'tsv' ) . '"' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Cache-Control: no-store' );
		header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', (int) ( $state['built_at'] ?? time() ) ) . ' GMT' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}
}
