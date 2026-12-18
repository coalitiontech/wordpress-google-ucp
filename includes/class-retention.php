<?php
/**
 * Data retention: deletes old webhook delivery logs and expired checkout sessions.
 *
 * Runs daily through Action Scheduler. WooCommerce's own log files (where the plugin's
 * masked log entries go) follow WooCommerce's log retention setting.
 *
 * @package Coalition\GoogleUCP
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Retention cleanup.
 */
final class Retention {

	public const HOOK         = 'cucp_retention_cleanup';
	public const GROUP        = 'cucp';
	public const DEFAULT_DAYS = 30;
	public const MIN_DAYS     = 1;
	public const MAX_DAYS     = 365;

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
		add_action( self::HOOK, [ $this, 'run' ] );
		add_action( 'admin_init', [ $this, 'ensure_schedule' ] );
	}

	/**
	 * Retention period in days (setting log_retention_days, 1..365, default 30).
	 *
	 * @return int
	 */
	public static function days(): int {
		$settings = Options::all();
		$value    = (int) ( $settings['log_retention_days'] ?? self::DEFAULT_DAYS );
		return max( self::MIN_DAYS, min( self::MAX_DAYS, $value ) );
	}

	/**
	 * Make sure the daily cleanup is scheduled (checked at most hourly).
	 */
	public function ensure_schedule(): void {
		if ( get_transient( 'cucp_retention_checked' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		set_transient( 'cucp_retention_checked', 1, HOUR_IN_SECONDS );
		if ( ! as_has_scheduled_action( self::HOOK, [], self::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::HOOK, [], self::GROUP );
		}
	}

	/**
	 * Action Scheduler callback.
	 */
	public function run(): void {
		$this->cleanup();
	}

	/**
	 * Delete data older than the retention period.
	 *
	 * Webhook log rows go once they were last touched before the cutoff (a pending retry is
	 * at most a few hours old). Sessions go once they expired before the cutoff; a session
	 * whose completion is still in progress is kept for the admin "release" action.
	 *
	 * @param int|null $days Override the setting (tests and the Tools tab).
	 * @return array{webhook_logs: int, sessions: int, idempotency_keys: int}
	 */
	public function cleanup( ?int $days = null ): array {
		global $wpdb;

		$days   = null === $days ? self::days() : max( self::MIN_DAYS, $days );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

		$logs = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}cucp_webhook_logs WHERE updated_at < %s AND state <> %s", $cutoff, OrderWebhooks::STATE_PENDING ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$sess = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}cucp_sessions WHERE expires_at < %s AND status <> %s", $cutoff, SessionManager::STATUS_COMPLETE_IN_PROGRESS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

		// Idempotency keys follow their own, shorter retention (Idempotency::retention_hours()).
		$keys = Idempotency::cleanup();
		// Expired OAuth access tokens are useless: removed whatever the retention setting.
		OAuth::cleanup();

		if ( $logs > 0 || $sess > 0 || $keys > 0 ) {
			$this->logger->info( 'Retention cleanup', [ 'days' => $days, 'webhook_logs' => $logs, 'sessions' => $sess, 'idempotency_keys' => $keys ] );
		}
		return [
			'webhook_logs'     => $logs,
			'sessions'         => $sess,
			'idempotency_keys' => $keys,
		];
	}
}
