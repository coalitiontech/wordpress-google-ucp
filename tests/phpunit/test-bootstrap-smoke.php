<?php
/**
 * Smoke test: the environment is wired correctly.
 *
 * @package Coalition\GoogleUCP
 */

class Test_Bootstrap_Smoke extends Cucp_Test_Case {

	public function test_wordpress_woocommerce_and_plugin_are_loaded(): void {
		$this->assertTrue( class_exists( 'WooCommerce' ) );
		$this->assertNotNull( \Coalition\GoogleUCP\Plugin::instance()->payment_handler );
	}

	public function test_uses_the_dedicated_test_database(): void {
		global $wpdb;
		$this->assertMatchesRegularExpression( '/_test$/', DB_NAME );
		$this->assertNotSame( 'ucp', DB_NAME );
		$this->assertSame( 'wptests_', $wpdb->base_prefix );
	}

	public function test_plugin_tables_exist(): void {
		global $wpdb;
		$this->assertSame( $wpdb->prefix . 'cucp_sessions', $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}cucp_sessions'" ) );
	}
}
