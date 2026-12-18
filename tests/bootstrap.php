<?php
/**
 * PHPUnit bootstrap: real WordPress (wp-phpunit) + WooCommerce + this plugin.
 *
 * @package Coalition\GoogleUCP
 */

$cucp_plugin_dir = dirname( __DIR__ );

require_once $cucp_plugin_dir . '/vendor/autoload.php';

define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php' );
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $cucp_plugin_dir . '/vendor/yoast/phpunit-polyfills' );

/**
 * Find openssl.cnf. Windows CLI PHP (XAMPP/WAMP) often cannot find it on its own, which makes
 * openssl_pkey_new() fail. The plugin reads the CUCP_OPENSSL_CONFIG constant (see Auth::openssl_options()).
 */
$cucp_find_openssl_cnf = static function (): string {
	$candidates = [
		(string) getenv( 'CUCP_OPENSSL_CONFIG' ),
		dirname( PHP_BINARY ) . '/extras/ssl/openssl.cnf',
		dirname( PHP_BINARY, 2 ) . '/apache/conf/openssl.cnf',
	];
	foreach ( [ dirname( PHP_BINARY, 3 ), dirname( __DIR__, 6 ) ] as $root ) {
		foreach ( (array) glob( $root . '/bin/apache/*/conf/openssl.cnf' ) as $found ) {
			$candidates[] = $found;
		}
	}
	foreach ( $candidates as $candidate ) {
		if ( '' !== $candidate && is_readable( $candidate ) ) {
			return str_replace( '\\', '/', $candidate );
		}
	}
	return '';
};

$cucp_cnf = $cucp_find_openssl_cnf();
if ( '' !== $cucp_cnf && ! defined( 'CUCP_OPENSSL_CONFIG' ) ) {
	define( 'CUCP_OPENSSL_CONFIG', $cucp_cnf );
}

require_once $cucp_plugin_dir . '/vendor/wp-phpunit/wp-phpunit/includes/functions.php';

// WooCommerce: the sibling plugin folder, or CUCP_WC_PATH (folder containing woocommerce.php).
$cucp_wc_dir = rtrim( str_replace( '\\', '/', (string) ( getenv( 'CUCP_WC_PATH' ) ?: dirname( $cucp_plugin_dir ) . '/woocommerce' ) ), '/' );
if ( ! is_file( $cucp_wc_dir . '/woocommerce.php' ) ) {
	fwrite( STDERR, "CUCP tests: WooCommerce not found at {$cucp_wc_dir}. Set CUCP_WC_PATH.\n" );
	exit( 1 );
}

// Keep tests hermetic: no WooCommerce log files written into the site's uploads folder.
tests_add_filter( 'woocommerce_register_log_handlers', '__return_empty_array' );

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $cucp_wc_dir, $cucp_plugin_dir ): void {
		require_once $cucp_wc_dir . '/woocommerce.php';
		require_once $cucp_plugin_dir . '/coalition-google-ucp.php';
	}
);

// Create WooCommerce and plugin tables in the (freshly installed) test database.
tests_add_filter(
	'setup_theme',
	static function (): void {
		WC_Install::install();
		\Coalition\GoogleUCP\Activator::create_tables();

		// Test isolation: tables that are not InnoDB ignore the per-test transaction rollback, so
		// rows (order items, shipping zones) leaked between tests and runs. Convert them and start
		// empty. Only ever runs on the *_test database (see wp-tests-config.php).
		global $wpdb;
		if ( str_ends_with( DB_NAME, '_test' ) ) {
			$tables = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND ENGINE <> %s AND TABLE_NAME LIKE %s',
					DB_NAME,
					'InnoDB',
					$wpdb->esc_like( $wpdb->prefix ) . '%'
				)
			);
			foreach ( $tables as $table ) {
				$wpdb->query( "ALTER TABLE `{$table}` ENGINE=InnoDB" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "DELETE FROM `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
	}
);

require_once $cucp_plugin_dir . '/vendor/wp-phpunit/wp-phpunit/includes/bootstrap.php';

require_once __DIR__ . '/phpunit/class-cucp-test-case.php';
require_once __DIR__ . '/phpunit/class-cucp-fakes.php';
