<?php
/**
 * Plugin Activator and Schema Setup.
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

class Activator {

	/**
	 * Run plugin activation routines.
	 */
	public static function activate(): void {
		self::create_tables();
		self::register_rewrite_rules();
		flush_rewrite_rules();
		self::init_default_options();
	}

	/**
	 * Run plugin deactivation routines.
	 */
	public static function deactivate(): void {
		flush_rewrite_rules();
	}

	/**
	 * Create or upgrade custom database tables using dbDelta.
	 */
	public static function create_tables(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();

		// 1. Sessions table.
		$table_sessions = $wpdb->prefix . 'cucp_sessions';
		$sql_sessions = "CREATE TABLE {$table_sessions} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			session_id varchar(64) NOT NULL,
			status varchar(32) NOT NULL DEFAULT 'incomplete',
			payload longtext NOT NULL,
			wc_order_id bigint(20) unsigned DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY session_id (session_id),
			KEY status (status),
			KEY wc_order_id (wc_order_id),
			KEY expires_at (expires_at)
		) {$charset_collate};";

		// 2. Webhook delivery logs table.
		$table_logs = $wpdb->prefix . 'cucp_webhook_logs';
		$sql_logs = "CREATE TABLE {$table_logs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id varchar(64) NOT NULL,
			idempotency_key varchar(128) NOT NULL,
			event_type varchar(64) NOT NULL,
			wc_order_id bigint(20) unsigned DEFAULT NULL,
			http_status int(5) DEFAULT NULL,
			attempts int(3) NOT NULL DEFAULT 1,
			request_payload longtext DEFAULT NULL,
			response_body longtext DEFAULT NULL,
			error_message text DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY (id),
			KEY event_id (event_id),
			KEY idempotency_key (idempotency_key),
			KEY wc_order_id (wc_order_id),
			KEY event_type (event_type)
		) {$charset_collate};";

		dbDelta( $sql_sessions );
		dbDelta( $sql_logs );

		update_option( 'cucp_db_version', CUCP_VERSION );
	}

	/**
	 * Register the rewrite rule for /.well-known/ucp.
	 */
	public static function register_rewrite_rules(): void {
		add_rewrite_rule( '^\.well-known/ucp/?$', 'index.php?cucp_discovery=1', 'top' );
		add_rewrite_tag( '%cucp_discovery%', '([^&]+)' );
	}

	/**
	 * Initialize default settings and generate cryptographic keys if not present.
	 */
	public static function init_default_options(): void {
		if ( false === get_option( 'cucp_settings' ) ) {
			$defaults = [
				'environment'         => 'sandbox', // sandbox | production
				'ucp_version'         => '2026-04-08',
				'partner_id'          => '',
				'gpay_merchant_id'    => '',
				'product_id_mapping'  => 'format', // format (item_id_format template) | custom_meta
				'item_id_format'      => '{id}',
				'excluded_product_types' => [ 'grouped', 'external', 'subscription', 'variable-subscription', 'booking', 'accommodation-booking' ],
				'excluded_categories' => [],
				'feed_enabled'        => 'no',
				'feed_format'         => 'tsv',
				'feed_variant_options' => 'yes',
				'feed_price'          => 'no',
				'feed_interval_hours' => 24,
				'custom_meta_field'   => '',
				'privacy_policy_url'  => get_privacy_policy_url(),
				'terms_of_service_url'=> '',
				'debug_logging'       => 'yes',
				'log_retention_days'  => 30,
				'complete_lock_timeout' => 120,
				'webhook_url'          => '',
				'webhook_max_attempts' => 5,
				'sandbox_mode'        => 'no', // 'yes' = simulated payments (TEST ONLY, blocked in production).
			];
			add_option( 'cucp_settings', $defaults );
		}

		// Ensure JWK keys exist.
		if ( class_exists( __NAMESPACE__ . '\\Auth' ) ) {
			Auth::ensure_keys();
		}
	}
}
