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
	 * Database schema version (1.1.0: Idempotency-Key table; 1.1.3: session row version).
	 */
	public const DB_VERSION = '1.1.3';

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

		$previous        = (string) get_option( 'cucp_db_version', '0' );
		$charset_collate = $wpdb->get_charset_collate();

		// 1. Sessions table.
		$table_sessions = $wpdb->prefix . 'cucp_sessions';
		$sql_sessions = "CREATE TABLE {$table_sessions} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			session_id varchar(64) NOT NULL,
			status varchar(32) NOT NULL DEFAULT 'incomplete',
			payload longtext NOT NULL,
			email_hash char(64) NOT NULL DEFAULT '',
			version bigint(20) unsigned NOT NULL DEFAULT 0,
			wc_order_id bigint(20) unsigned DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY session_id (session_id),
			KEY status (status),
			KEY wc_order_id (wc_order_id),
			KEY expires_at (expires_at),
			KEY email_hash (email_hash)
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
			state varchar(20) NOT NULL DEFAULT 'pending',
			next_attempt_at datetime DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY (id),
			KEY event_id (event_id),
			KEY idempotency_key (idempotency_key),
			KEY wc_order_id (wc_order_id),
			KEY event_type (event_type),
			KEY state (state, next_attempt_at)
		) {$charset_collate};";

		// 3. Idempotency-Key results (since 1.1.0). lookup = sha256(method, route, key).
		$table_idem = $wpdb->prefix . Idempotency::TABLE;
		$sql_idem   = "CREATE TABLE {$table_idem} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			lookup char(64) NOT NULL,
			request_hash char(64) NOT NULL,
			status_code smallint(5) unsigned NOT NULL DEFAULT 0,
			response longtext DEFAULT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY lookup (lookup),
			KEY created_at (created_at)
		) {$charset_collate};";

		dbDelta( $sql_sessions );
		dbDelta( $sql_logs );
		dbDelta( $sql_idem );

		// 1.1.1: delivery state per webhook event. Older rows: 2xx delivered; rows that were tried
		// and gave up are failed; never-tried rows stay pending and are picked up by the sweep.
		if ( '0' !== $previous && version_compare( $previous, '1.1.1', '<' ) ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$wpdb->query( "UPDATE {$table_logs} SET state = 'delivered' WHERE http_status BETWEEN 200 AND 299" );
			$wpdb->query( "UPDATE {$table_logs} SET state = 'failed' WHERE state = 'pending' AND attempts > 0" );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		}

		// 1.1.2: session payloads are encrypted at rest, with a keyed email hash for privacy requests.
		if ( '0' !== $previous && version_compare( $previous, '1.1.2', '<' ) ) {
			self::encrypt_session_payloads();
		}

		update_option( 'cucp_db_version', self::DB_VERSION );
	}

	/**
	 * Encrypt session payloads still stored as plain JSON (rows from before 1.1.2).
	 *
	 * @return int Rows encrypted.
	 */
	public static function encrypt_session_payloads(): int {
		global $wpdb;
		$table = $wpdb->prefix . 'cucp_sessions';
		$done  = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, payload FROM {$table} WHERE payload LIKE %s ORDER BY id LIMIT 200", '{%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $rows as $row ) {
				$session = SessionManager::decode_payload( (string) $row['payload'] );
				$session = is_array( $session ) ? $session : [];
				$wpdb->update( $table, [ 'payload' => SessionManager::encode_payload( $session ), 'email_hash' => SessionManager::email_hash( $session ) ], [ 'id' => (int) $row['id'] ], [ '%s', '%s' ], [ '%d' ] );
				++$done;
			}
			$batch = count( $rows );
		} while ( 200 === $batch );
		return $done;
	}

	/**
	 * Schema migration on plugin update (activation does not run on updates): dbDelta adds new
	 * tables and columns when the stored schema version is older.
	 */
	public static function maybe_upgrade(): void {
		if ( version_compare( (string) get_option( 'cucp_db_version', '0' ), self::DB_VERSION, '<' ) ) {
			self::create_tables();
		}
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
		// Settings live in one option per settings tab; older installs are migrated first.
		Options::maybe_migrate();
		Options::add_defaults( [ 'privacy_policy_url' => (string) get_privacy_policy_url() ] );

		// Ensure JWK keys exist.
		if ( class_exists( __NAMESPACE__ . '\\Auth' ) ) {
			Auth::ensure_keys();
		}
	}
}
