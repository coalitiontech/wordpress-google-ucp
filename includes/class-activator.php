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
	public const DB_VERSION = '1.1.5';

	/** Payload encryption migration: rows per query, rows per call, progress option. */
	public const ENCRYPT_BATCH   = 200;
	public const ENCRYPT_PER_RUN = 1000;
	public const ENCRYPT_CURSOR  = 'cucp_payload_encryption_cursor';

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
			payment_intents text NULL,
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

		// 4. OAuth 2.0 access tokens (since 1.1.4): keyed hashes only, with their expiry.
		$table_oauth = $wpdb->prefix . OAuth::TABLE;
		$sql_oauth   = "CREATE TABLE {$table_oauth} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			token_hash char(64) NOT NULL,
			client_id varchar(64) NOT NULL,
			expires_at datetime NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY token_hash (token_hash),
			KEY expires_at (expires_at)
		) {$charset_collate};";

		dbDelta( $sql_sessions );
		dbDelta( $sql_logs );
		dbDelta( $sql_idem );
		dbDelta( $sql_oauth );

		// 1.1.1: delivery state per webhook event. Older rows: 2xx delivered; rows tried and past
		// their retry window are failed. Every other row stays pending with no due time, so the
		// sweep re-queues it (still retrying when the plugin was updated: never dropped, review
		// round 2, E); the dispatcher fails it once its retry window ends.
		if ( '0' !== $previous && version_compare( $previous, '1.1.1', '<' ) ) {
			$window_start = gmdate( 'Y-m-d H:i:s', time() - OrderWebhooks::retry_hours() * HOUR_IN_SECONDS );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$wpdb->query( "UPDATE {$table_logs} SET state = 'delivered' WHERE http_status BETWEEN 200 AND 299" );
			$wpdb->query( $wpdb->prepare( "UPDATE {$table_logs} SET state = 'failed' WHERE state = 'pending' AND attempts > 0 AND created_at < %s", $window_start ) );
			$wpdb->query( "UPDATE {$table_logs} SET next_attempt_at = NULL WHERE state = 'pending'" );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		}

		// 1.1.2: session payloads are encrypted at rest, with a keyed email hash for privacy requests.
		// Batch-limited: the rest continues in the 5-minute sweep (continue_payload_encryption).
		if ( '0' !== $previous && version_compare( $previous, '1.1.2', '<' ) ) {
			update_option( self::ENCRYPT_CURSOR, 0, false );
			self::encrypt_session_payloads();
		}

		update_option( 'cucp_db_version', self::DB_VERSION );
	}

	/**
	 * Encrypt session payloads still stored as plain JSON (rows from before 1.1.2), at most
	 * $max_rows per call (review round 2, E). Progress is kept in the ENCRYPT_CURSOR option (last
	 * row id done); the option is removed when every row was seen. A row that cannot be decoded
	 * or encrypted is left as it is: an empty payload is never written.
	 *
	 * @param int $max_rows Most rows to look at in this call.
	 * @return int Rows encrypted.
	 */
	public static function encrypt_session_payloads( int $max_rows = self::ENCRYPT_PER_RUN ): int {
		global $wpdb;
		$table   = $wpdb->prefix . 'cucp_sessions';
		$after   = (int) get_option( self::ENCRYPT_CURSOR, 0 );
		$done    = 0;
		$skipped = 0;
		$seen    = 0;
		while ( $seen < $max_rows ) {
			$limit = min( self::ENCRYPT_BATCH, $max_rows - $seen );
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, payload FROM {$table} WHERE id > %d AND payload LIKE %s ORDER BY id LIMIT %d", $after, '{%', $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				++$seen;
				$session = SessionManager::decode_payload( (string) $row['payload'] );
				$encoded = is_array( $session ) && [] !== $session ? SessionManager::encode_payload( $session ) : '';
				if ( '' === $encoded ) {
					++$skipped;
					continue;
				}
				$wpdb->update( $table, [ 'payload' => $encoded, 'email_hash' => SessionManager::email_hash( $session ) ], [ 'id' => $after ], [ '%s', '%s' ], [ '%d' ] );
				++$done;
			}
			if ( count( $rows ) < $limit ) {
				delete_option( self::ENCRYPT_CURSOR );
				self::log_skipped_payloads( $skipped );
				return $done;
			}
		}
		update_option( self::ENCRYPT_CURSOR, $after, false );
		self::log_skipped_payloads( $skipped );
		return $done;
	}

	/**
	 * Continue the payload encryption started by the 1.1.2 migration (5-minute sweep).
	 */
	public static function continue_payload_encryption(): void {
		if ( false !== get_option( self::ENCRYPT_CURSOR ) ) {
			self::encrypt_session_payloads();
		}
	}

	/**
	 * Log rows the encryption migration left as they were (count only, no payload data).
	 *
	 * @param int $skipped Rows skipped.
	 */
	private static function log_skipped_payloads( int $skipped ): void {
		if ( $skipped > 0 ) {
			( new Logger() )->warning( 'Session payloads left unencrypted: they could not be decoded or encrypted', [ 'rows' => $skipped ] );
		}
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
