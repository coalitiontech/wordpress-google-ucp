<?php
/**
 * Configuration for the WordPress PHPUnit test library (wp-phpunit).
 *
 * SAFETY: the WP test suite DROPS every table in its database. The database name must end
 * with "_test"; anything else aborts. The site's own database is never used.
 *
 * Everything can be overridden with environment variables:
 *   CUCP_TEST_DB_NAME (default ucp_test), CUCP_TEST_DB_USER (root), CUCP_TEST_DB_PASSWORD (empty),
 *   CUCP_TEST_DB_HOST (127.0.0.1), CUCP_WP_ABSPATH (the WordPress folder, default: this site).
 *
 * @package Coalition\GoogleUCP
 */

$cucp_env = static function ( string $name, string $fallback ): string {
	$value = getenv( $name );
	return ( false === $value || '' === $value ) ? $fallback : $value;
};

// WordPress core: the site this plugin lives in (…/wp-content/plugins/<plugin>/tests -> site root).
$cucp_abspath = rtrim( str_replace( '\\', '/', $cucp_env( 'CUCP_WP_ABSPATH', dirname( __DIR__, 4 ) ) ), '/' ) . '/';
if ( ! is_file( $cucp_abspath . 'wp-settings.php' ) ) {
	fwrite( STDERR, "CUCP tests: wp-settings.php not found under {$cucp_abspath}. Set CUCP_WP_ABSPATH.\n" );
	exit( 1 );
}
define( 'ABSPATH', $cucp_abspath );

$cucp_db_name = $cucp_env( 'CUCP_TEST_DB_NAME', 'ucp_test' );
if ( ! preg_match( '/_test$/', $cucp_db_name ) ) {
	fwrite( STDERR, "CUCP tests: refusing to run against database '{$cucp_db_name}'. The name must end with _test (the suite drops all tables).\n" );
	exit( 1 );
}

define( 'DB_NAME', $cucp_db_name );
define( 'DB_USER', $cucp_env( 'CUCP_TEST_DB_USER', 'root' ) );
define( 'DB_PASSWORD', $cucp_env( 'CUCP_TEST_DB_PASSWORD', '' ) );
define( 'DB_HOST', $cucp_env( 'CUCP_TEST_DB_HOST', '127.0.0.1' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Coalition Google UCP Tests' );
define( 'WP_PHP_BINARY', PHP_BINARY );
define( 'WPLANG', '' );
define( 'WP_DEBUG', true );

$table_prefix = 'wptests_';
