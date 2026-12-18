<?php
/**
 * Idempotency-Key handling for state-changing UCP requests (POST/PUT on checkout sessions).
 *
 * With a key, the server stores the result and:
 *  - returns the stored result for a repeat with the same key and the same body,
 *  - answers 409 Conflict, without running the request, for the same key with a different body.
 * Keys are kept RETENTION_HOURS (the spec asks for at least 24 h). If the key cannot be claimed
 * or read back (storage failure) the request is not run: 503 (fail closed). Transient results are
 * not stored, so a retry runs again: 409, 429, 5xx, and a checkout still complete_in_progress.
 * Stored responses contain buyer data, so they are encrypted at rest.
 * Requests without the header are logged; they run normally unless the "Require Idempotency-Key"
 * setting is on (then 400). Google's docs do not say whether Google always sends the header.
 * https://ucp.dev/2026-04-08/specification/checkout-rest/ (Specific Header Requirements)
 *
 * @package Coalition\GoogleUCP
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Stores and replays results by Idempotency-Key.
 */
final class Idempotency {

	/**
	 * Set by do_not_store() while a request is handled.
	 *
	 * @var bool
	 */
	private static bool $no_store = false;

	public const TABLE           = 'cucp_idempotency';
	public const RETENTION_HOURS = 48;
	public const MAX_KEY_LENGTH  = 255;

	/**
	 * Wrap a REST callback so it honours the Idempotency-Key header.
	 *
	 * @param callable $handler REST callback ( \WP_REST_Request ) => response.
	 * @return callable
	 */
	public static function wrap( callable $handler ): callable {
		return static function ( \WP_REST_Request $request ) use ( $handler ) {
			return self::handle( $request, $handler );
		};
	}

	/**
	 * Hours a key is kept (filterable, never under the spec's 24 h).
	 *
	 * @return int
	 */
	public static function retention_hours(): int {
		/**
		 * Filter how long Idempotency-Key results are kept, in hours (minimum 24).
		 *
		 * @param int $hours Hours.
		 */
		return max( 24, (int) apply_filters( 'cucp_idempotency_retention_hours', self::RETENTION_HOURS ) );
	}

	/**
	 * Run a request once per key.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param callable         $handler Callback.
	 * @return mixed
	 * @throws \Throwable What the handler throws (the key is released first).
	 */
	public static function handle( \WP_REST_Request $request, callable $handler ) {
		global $wpdb;

		$key = trim( (string) $request->get_header( 'idempotency_key' ) );
		if ( ! in_array( $request->get_method(), [ 'POST', 'PUT' ], true ) ) {
			return $handler( $request );
		}
		if ( '' === $key ) {
			$required = Options::enabled( 'idempotency_required' );
			self::log( 'warning', 'Idempotency-Key missing on a state-changing request', [ 'route' => $request->get_route(), 'rejected' => $required ] );
			if ( $required ) {
				return new \WP_Error( 'idempotency_key_required', __( 'The Idempotency-Key header is required for this request.', 'coalition-google-ucp' ), [ 'status' => 400 ] );
			}
			return $handler( $request );
		}
		if ( strlen( $key ) > self::MAX_KEY_LENGTH ) {
			return new \WP_Error( 'invalid_idempotency_key', __( 'The Idempotency-Key header is too long.', 'coalition-google-ucp' ), [ 'status' => 400 ] );
		}

		$table  = $wpdb->prefix . self::TABLE;
		$lookup = hash( 'sha256', $request->get_method() . ' ' . $request->get_route() . "\n" . $key );
		$hash   = self::body_hash( $request );
		$now    = current_time( 'mysql', true );

		// An expired key counts as new. So does a key whose request never finished (status 0) for
		// longer than the /complete lock timeout: the process died (PHP fatal, timeout) without
		// storing a result, and the platform's retry with the same key must run, not get 409.
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::retention_hours() * HOUR_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE lookup = %s AND created_at < %s", $lookup, $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE lookup = %s AND status_code = 0 AND created_at < %s", $lookup, self::abandoned_cutoff() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Claim the key atomically (unique index); a duplicate insert means the key was seen. A
		// failed query means the key cannot be checked: fail closed, do not run the request.
		$claimed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (lookup, request_hash, status_code, created_at) VALUES (%s, %s, 0, %s)", $lookup, $hash, $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( false === $claimed ) {
			self::log( 'error', 'Idempotency storage unavailable; request refused (503)', [ 'route' => $request->get_route() ] );
			return self::unavailable();
		}
		if ( 1 !== (int) $claimed ) {
			return self::replay( $lookup, $hash );
		}

		self::$no_store = false;
		try {
			$result = $handler( $request );
		} catch ( \Throwable $e ) {
			$wpdb->delete( $table, [ 'lookup' => $lookup ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			throw $e;
		}

		$response = is_wp_error( $result ) ? rest_convert_error_to_response( $result ) : rest_ensure_response( $result );
		$skip = self::take_no_store();
		if ( $skip || ! self::should_store( $response ) ) {
			$wpdb->delete( $table, [ 'lookup' => $lookup ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return $result;
		}
		$stored = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			[
				'status_code' => $response->get_status(),
				'response'    => Secrets::encrypt( (string) wp_json_encode( $response->get_data() ) ),
			],
			[ 'lookup' => $lookup ]
		);
		if ( false === $stored ) {
			// The request ran but its result could not be kept: free the key so a retry runs
			// again (every handler is safe to re-run: /complete is guarded by its claim).
			$wpdb->delete( $table, [ 'lookup' => $lookup ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::log( 'error', 'Idempotency result could not be stored', [ 'route' => $request->get_route() ] );
		}
		return $result;
	}

	/**
	 * Reads and clears the "do not store" flag set by the handler.
	 *
	 * @return bool
	 */
	private static function take_no_store(): bool {
		$skip           = self::$no_store;
		self::$no_store = false;
		return $skip;
	}

	/**
	 * The result of the request being handled is a transient "try again" (e.g. too little time
	 * left on the checkout lock): not stored, so a retry with the same key runs again.
	 */
	public static function do_not_store(): void {
		self::$no_store = true;
	}

	/**
	 * Whether a result is final and may be replayed. Not stored (a retry runs again): 409
	 * (e.g. "already being completed": the retry must see the completed checkout), 429, server
	 * errors, and a checkout still complete_in_progress (its payment outcome is being reconciled).
	 *
	 * @param \WP_REST_Response $response Response.
	 * @return bool
	 */
	private static function should_store( \WP_REST_Response $response ): bool {
		$data = $response->get_data();
		if ( is_array( $data ) && SessionManager::STATUS_COMPLETE_IN_PROGRESS === ( $data['status'] ?? '' ) ) {
			return false;
		}
		$status = $response->get_status();
		return $status < 500 && ! in_array( $status, [ 409, 429 ], true );
	}

	/**
	 * 503 for a storage failure (the spec's fail-closed answer).
	 *
	 * @return \WP_Error
	 */
	private static function unavailable(): \WP_Error {
		return new \WP_Error( 'idempotency_unavailable', __( 'The request cannot be processed safely right now. Retry with the same Idempotency-Key.', 'coalition-google-ucp' ), [ 'status' => 503 ] );
	}

	/**
	 * Log through the plugin logger (masked), if loaded.
	 *
	 * @param string $level   Level.
	 * @param string $message Message.
	 * @param array  $context Context.
	 */
	private static function log( string $level, string $message, array $context ): void {
		$logger = Plugin::instance()->logger;
		if ( $logger ) {
			$logger->log( $level, $message, $context );
		}
	}

	/**
	 * Answer a repeated key: the stored result, or 409 for a different body or a request still running.
	 *
	 * @param string $lookup Row key.
	 * @param string $hash   Body hash of this request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function replay( string $lookup, string $hash ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE;
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT request_hash, status_code, response FROM {$table} WHERE lookup = %s", $lookup ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! is_array( $row ) ) {
			// Seen by the insert but not readable now (query failure or a concurrent delete).
			return self::unavailable();
		}
		if ( ! hash_equals( (string) $row['request_hash'], $hash ) ) {
			return new \WP_Error( 'idempotency_conflict', __( 'This Idempotency-Key was already used with a different request.', 'coalition-google-ucp' ), [ 'status' => 409 ] );
		}
		if ( 0 === (int) $row['status_code'] ) {
			return new \WP_Error( 'idempotency_in_progress', __( 'A request with this Idempotency-Key is still being processed.', 'coalition-google-ucp' ), [ 'status' => 409 ] );
		}
		$json = Secrets::decrypt( (string) $row['response'] );
		$data = null !== $json ? json_decode( $json, true ) : null;
		if ( null === $data ) {
			// Stored result cannot be decrypted (e.g. the encryption key changed): storage failure.
			return self::unavailable();
		}
		return new \WP_REST_Response( $data, (int) $row['status_code'] );
	}

	/**
	 * Hash of the request body, independent of key order and whitespace.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string
	 */
	private static function body_hash( \WP_REST_Request $request ): string {
		$raw     = (string) $request->get_body();
		$decoded = json_decode( $raw, true );
		$body    = null === $decoded ? $raw : (string) wp_json_encode( self::sort_keys( $decoded ) );
		return hash( 'sha256', $body );
	}

	/**
	 * Sort object keys recursively (lists keep their order).
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function sort_keys( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$value = array_map( [ self::class, 'sort_keys' ], $value );
		if ( ! array_is_list( $value ) ) {
			ksort( $value );
		}
		return $value;
	}

	/**
	 * Unfinished (status 0) keys created before this time are abandoned.
	 *
	 * @return string MySQL UTC datetime.
	 */
	private static function abandoned_cutoff(): string {
		return gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() );
	}

	/**
	 * Delete keys older than the retention time, and abandoned unfinished keys.
	 *
	 * @return int Rows deleted.
	 */
	public static function cleanup(): int {
		global $wpdb;
		$table  = $wpdb->prefix . self::TABLE;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::retention_hours() * HOUR_IN_SECONDS );
		$old    = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $old + (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status_code = 0 AND created_at < %s", self::abandoned_cutoff() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
