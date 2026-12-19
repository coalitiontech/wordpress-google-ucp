<?php
/**
 * UCP Checkout Session Manager and State Machine.
 *
 * The stored payload is this plugin's internal session state (amounts in integer minor units).
 * Checkout::to_response() turns it into the UCP 2026-04-08 checkout object.
 * https://ucp.dev/2026-04-08/specification/checkout/
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

class SessionManager {

	/**
	 * Checkout statuses (UCP 2026-04-08 enum).
	 */
	public const STATUS_INCOMPLETE           = 'incomplete';
	public const STATUS_REQUIRES_ESCALATION  = 'requires_escalation';
	public const STATUS_READY_FOR_COMPLETE   = 'ready_for_complete';
	public const STATUS_COMPLETE_IN_PROGRESS = 'complete_in_progress';

	/**
	 * Option: sessions waiting for the merchant (session id => reason), see needs_merchant().
	 */
	public const NEEDS_MERCHANT_OPTION = 'cucp_needs_merchant';
	public const STATUS_COMPLETED            = 'completed';
	public const STATUS_CANCELED             = 'canceled';

	/**
	 * Default session lifetime in hours (UCP default TTL is 6 hours).
	 */
	public const SESSION_TTL_HOURS = 6;

	/**
	 * Default and minimum time (seconds) after which a /complete claim counts as stuck and may be
	 * reconciled. Must exceed the Stripe request timeout (70 s, WooCommerce Stripe Gateway) plus
	 * the Stripe Search indexing lag (about a minute), so an attempt that is still running or not
	 * yet searchable is never taken for "not paid".
	 */
	public const DEFAULT_LOCK_TIMEOUT = 180;
	public const MIN_LOCK_TIMEOUT     = 180;

	/**
	 * Statuses in which the platform may still change or cancel a session.
	 */
	public const OPEN_STATUSES = [ self::STATUS_INCOMPLETE, self::STATUS_REQUIRES_ESCALATION, self::STATUS_READY_FOR_COMPLETE ];

	/**
	 * Action Scheduler job that reconciles stuck complete_in_progress sessions, and its interval.
	 * Without it a session whose /complete crashed would stay in progress until the platform
	 * called /complete again, and platforms must not poll with /complete (they use GET).
	 */
	public const SWEEP_HOOK     = 'cucp_recover_stuck_sessions';
	public const SWEEP_INTERVAL = 300;

	/**
	 * Fixed ids for the single shipping method / group this store offers.
	 */
	public const FULFILLMENT_METHOD_ID = 'fm_shipping';
	public const FULFILLMENT_GROUP_ID  = 'fg_1';
	public const DESTINATION_ID        = 'dest_1';

	/**
	 * Postal address fields accepted from the platform.
	 */
	private const ADDRESS_FIELDS = [ 'street_address', 'extended_address', 'address_locality', 'address_region', 'address_country', 'postal_code', 'first_name', 'last_name', 'phone_number' ];

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Settles an unknown payment outcome: callable( array $session ): array{outcome, order_id?}
	 * (PaymentHandler::reconcile_session). Without one, only a paid order counts as paid.
	 *
	 * @var callable|null
	 */
	private $reconciler = null;

	/**
	 * Constructor.
	 *
	 * @param Logger $logger Logger.
	 */
	public function __construct( Logger $logger ) {
		$this->logger = $logger;
		add_action( self::SWEEP_HOOK, [ $this, 'run_sweep' ] );
		add_action( self::SWEEP_HOOK, [ Activator::class, 'continue_payload_encryption' ] );
		add_action( 'init', [ $this, 'ensure_sweep_schedule' ] );
	}

	/**
	 * Schedule the stuck-session sweep every SWEEP_INTERVAL seconds (checked at most hourly).
	 */
	public function ensure_sweep_schedule(): void {
		if ( get_transient( 'cucp_sweep_checked' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		set_transient( 'cucp_sweep_checked', 1, HOUR_IN_SECONDS );
		if ( ! as_has_scheduled_action( self::SWEEP_HOOK, [], 'cucp' ) ) {
			as_schedule_recurring_action( time() + self::SWEEP_INTERVAL, self::SWEEP_INTERVAL, self::SWEEP_HOOK, [], 'cucp' );
		}
	}

	/**
	 * Action Scheduler callback for the sweep.
	 */
	public function run_sweep(): void {
		$this->sweep();
	}

	/**
	 * Reconcile every complete_in_progress session older than the lock timeout (cron sweep):
	 * the same reconciliation as recover_stuck_session() (paid: completed; confirmed unpaid:
	 * released; unknown: kept for the next run).
	 *
	 * @return array<string, int> Outcome => count.
	 */
	public function sweep(): array {
		$counts  = [];
		$cutoff  = gmdate( 'Y-m-d H:i:s', time() - self::lock_timeout() );
		$waiting = self::needs_merchant();
		foreach ( self::in_progress_sessions() as $row ) {
			if ( isset( $waiting[ (string) $row['session_id'] ] ) ) {
				// A payment only the merchant can settle (Tools tab), whatever the session's age.
				$counts['needs_merchant'] = ( $counts['needs_merchant'] ?? 0 ) + 1;
				continue;
			}
			if ( (string) $row['updated_at'] > $cutoff ) {
				continue;
			}
			try {
				$outcome = $this->recover_stuck_session( (string) $row['session_id'] );
			} catch ( \Throwable $e ) {
				// Usually another plugin's hook while the order is marked paid: logged with its source;
				// the session keeps its claim and is tried again on the next run.
				ThirdPartyErrors::record( $e, 'sweep' );
				$outcome = 'error';
			}
			$counts[ $outcome ] = ( $counts[ $outcome ] ?? 0 ) + 1;
		}
		if ( $counts ) {
			$this->logger->info( 'Stuck /complete sweep', $counts );
		}
		return $counts;
	}

	/**
	 * Record a PaymentIntent of this session on the session row itself (column payment_intents,
	 * schema 1.1.5), so recovery can always check Stripe by id, even when the order that carried
	 * the id was deleted or trashed. Tokens: "a{attempt}:{id}" for a payment attempt, "ok:{id}" for
	 * one the merchant accepted. Appended atomically; the row version and lock are not touched (the
	 * /complete claim stays valid). Read back to confirm it was stored.
	 *
	 * @param string $session_id Session UUID.
	 * @param string $token      Token.
	 * @return bool Whether the token is stored.
	 */
	public static function record_payment_intent( string $session_id, string $token ): bool {
		global $wpdb;
		if ( '' === $session_id || ! preg_match( '/^(a[0-9]+|ok):[A-Za-z0-9_]+$/', $token ) ) {
			return false;
		}
		$table = $wpdb->prefix . 'cucp_sessions';
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET payment_intents = CONCAT(COALESCE(payment_intents, ','), %s) WHERE session_id = %s AND LOCATE(%s, COALESCE(payment_intents, '')) = 0", $token . ',', $session_id, ',' . $token . ',' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return in_array( $token, self::payment_intent_tokens( $session_id ), true );
	}

	/**
	 * PaymentIntent tokens recorded on a session (see record_payment_intent()), read from the
	 * database.
	 *
	 * @param string $session_id Session UUID.
	 * @return string[]
	 */
	public static function payment_intent_tokens( string $session_id ): array {
		global $wpdb;
		if ( '' === $session_id ) {
			return [];
		}
		$table = $wpdb->prefix . 'cucp_sessions';
		$value = (string) $wpdb->get_var( $wpdb->prepare( "SELECT payment_intents FROM {$table} WHERE session_id = %s", $session_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return array_values( array_filter( explode( ',', $value ) ) );
	}

	/**
	 * Sessions waiting for the merchant: a payment only the merchant can settle (session id
	 * => reason). The sweep skips them; the Tools tab lists them with a release action.
	 *
	 * @return array<string, string>
	 */
	public static function needs_merchant(): array {
		$all = get_option( self::NEEDS_MERCHANT_OPTION, [] );
		return is_array( $all ) ? $all : [];
	}

	/**
	 * Record that a session waits for the merchant.
	 *
	 * @param string $session_id Session UUID.
	 * @param string $reason     A PaymentHandler::MERCHANT_REASONS reason, or paid_without_order.
	 */
	public static function flag_needs_merchant( string $session_id, string $reason ): void {
		if ( '' === $session_id ) {
			return;
		}
		$all                = self::needs_merchant();
		$all[ $session_id ] = $reason;
		update_option( self::NEEDS_MERCHANT_OPTION, $all, false );
	}

	/**
	 * The session no longer waits for the merchant.
	 *
	 * @param string $session_id Session UUID.
	 */
	public static function clear_needs_merchant( string $session_id ): void {
		$all = self::needs_merchant();
		if ( isset( $all[ $session_id ] ) ) {
			unset( $all[ $session_id ] );
			update_option( self::NEEDS_MERCHANT_OPTION, $all, false );
		}
	}

	/**
	 * Set the payment reconciler used by recover_stuck_session().
	 *
	 * @param callable $reconciler callable( array $session ): array{outcome: string, order_id?: int}.
	 */
	public function set_reconciler( callable $reconciler ): void {
		$this->reconciler = $reconciler;
	}

	/**
	 * Encode a session payload for storage.
	 *
	 * @param array $session Internal session.
	 * @return string
	 */
	public static function encode_payload( array $session ): string {
		// The row version lives in its own column (see get_session()), never in the payload.
		unset( $session['row_version'], $session['claim_version'] );
		// Encrypted at rest (AES-256-GCM, Secrets): the payload holds the buyer's name, email,
		// phone and addresses.
		return Secrets::encrypt( (string) wp_json_encode( $session ) );
	}

	/**
	 * Keyed hash of the buyer email (column email_hash), so privacy requests can find the
	 * session without decrypting every row. '' when there is no email.
	 *
	 * @param array $session Session payload.
	 * @return string
	 */
	public static function email_hash( array $session ): string {
		$email = strtolower( trim( (string) ( $session['buyer']['email'] ?? '' ) ) );
		return '' === $email ? '' : self::hash_email( $email );
	}

	/**
	 * Keyed hash of an email address.
	 *
	 * @param string $email Email.
	 * @return string
	 */
	public static function hash_email( string $email ): string {
		return Secrets::hash( 'email:' . strtolower( trim( $email ) ) );
	}

	/**
	 * Decode a stored session payload.
	 *
	 * @param string $stored Stored payload.
	 * @return array|null
	 */
	public static function decode_payload( string $stored ): ?array {
		// Rows written before 1.1.2 are plain JSON until the upgrade encrypts them.
		$json    = '' !== $stored && '{' === $stored[0] ? $stored : (string) Secrets::decrypt( $stored );
		$payload = json_decode( $json, true );
		return is_array( $payload ) ? $payload : null;
	}

	/**
	 * Write status and payload only if the stored status is still one of $expected, so a
	 * concurrent /complete claim is never overwritten (check-then-write race).
	 *
	 * @param string   $session_id Session UUID.
	 * @param string   $status     New status.
	 * @param array    $session    Payload.
	 * @param string[] $expected   Allowed current statuses.
	 * @param int|null $order_id   WooCommerce order id to record.
	 * @return bool True if the row now holds the write.
	 */
	private function guarded_write( string $session_id, string $status, array $session, array $expected, ?int $order_id = null ): bool {
		global $wpdb;
		$table  = $wpdb->prefix . 'cucp_sessions';
		$set    = 'status = %s, payload = %s, email_hash = %s, updated_at = %s, version = version + 1' . ( null !== $order_id ? ', wc_order_id = %d' : '' );
		$values = [ $status, self::encode_payload( $session ), self::email_hash( $session ), current_time( 'mysql', true ) ];
		if ( null !== $order_id ) {
			$values[] = $order_id;
		}
		$values[] = $session_id;
		$in       = implode( ', ', array_fill( 0, count( $expected ), '%s' ) );
		$updated  = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET {$set} WHERE session_id = %s AND status IN ({$in})", array_merge( $values, $expected ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		// The version always changes, so 0 rows means the status moved on meanwhile.
		return 1 === $updated;
	}

	/**
	 * Generate standard RFC 4122 v4 UUID.
	 *
	 * @return string
	 */
	public static function generate_uuid(): string {
		$data    = random_bytes( 16 );
		$data[6] = chr( ord( $data[6] ) & 0x0f | 0x40 ); // Version 4.
		$data[8] = chr( ord( $data[8] ) & 0x3f | 0x80 ); // Variant RFC 4122.
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $data ), 4 ) );
	}

	/**
	 * Create a new checkout session (POST /checkout-sessions).
	 *
	 * @param array $request_data Incoming UCP payload.
	 * @return array|\WP_Error Internal session, or an error.
	 */
	public function create_session( array $request_data ) {
		global $wpdb;

		$line_items = $request_data['line_items'] ?? [];
		if ( empty( $line_items ) || ! is_array( $line_items ) ) {
			return new \WP_Error( 'cucp_empty_line_items', __( 'Session must include at least one line item.', 'coalition-google-ucp' ), [ 'status' => 400 ] );
		}

		$resolved_items = $this->resolve_line_items( $line_items );
		if ( is_wp_error( $resolved_items ) ) {
			return $resolved_items;
		}

		$settings   = Options::all();
		$ttl_hours  = ! empty( $settings['session_ttl_hours'] ) ? absint( $settings['session_ttl_hours'] ) : self::SESSION_TTL_HOURS;
		$expires_ts = time() + ( $ttl_hours * HOUR_IN_SECONDS );
		$now_gmt    = current_time( 'mysql', true );

		$session = array_merge(
			[
				'id'         => self::generate_uuid(),
				'line_items' => $resolved_items,
				'expires_at' => gmdate( 'Y-m-d\\TH:i:s\\Z', $expires_ts ),
			],
			$this->parse_mutable_fields( $request_data, [] )
		);

		$session = $this->recalculate_session( $session );
		$error   = $this->line_problems_error( $session );
		if ( null !== $error ) {
			return $error;
		}

		$inserted = $wpdb->insert(
			$wpdb->prefix . 'cucp_sessions',
			[
				'session_id' => $session['id'],
				'status'     => $session['status'],
				'payload'    => self::encode_payload( $session ),
				'email_hash' => self::email_hash( $session ),
				'created_at' => $now_gmt,
				'updated_at' => $now_gmt,
				'expires_at' => gmdate( 'Y-m-d H:i:s', $expires_ts ),
			],
			[ '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
		);

		if ( false === $inserted ) {
			$this->logger->error( 'Failed to persist session in DB', [ 'session_id' => $session['id'] ] );
			return new \WP_Error( 'cucp_db_error', __( 'Failed to create checkout session.', 'coalition-google-ucp' ), [ 'status' => 500 ] );
		}

		$this->logger->info( 'Checkout session created', [ 'session_id' => $session['id'], 'status' => $session['status'] ] );
		return $session;
	}

	/**
	 * Retrieve a session by id. An expired session that was not completed is reported as
	 * canceled (UCP: "session invalid/expired").
	 *
	 * Times are stored in UTC (B11).
	 *
	 * @param string $session_id Session id.
	 * @return array|\WP_Error
	 */
	public function get_session( string $session_id ) {
		global $wpdb;

		$table_name = $wpdb->prefix . 'cucp_sessions';
		$row        = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table_name} WHERE session_id = %s", $session_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		if ( ! $row ) {
			return new \WP_Error( 'cucp_session_not_found', __( 'Checkout session not found.', 'coalition-google-ucp' ), [ 'status' => 404 ] );
		}

		$payload = self::decode_payload( (string) $row['payload'] );
		if ( ! is_array( $payload ) ) {
			return new \WP_Error( 'cucp_corrupt_session', __( 'Corrupted session payload.', 'coalition-google-ucp' ), [ 'status' => 500 ] );
		}

		$payload['status'] = $row['status'];
		// Row version at read time: /complete claims only this version (finding B).
		$payload['row_version'] = (int) ( $row['version'] ?? 0 );
		if ( ! empty( $row['wc_order_id'] ) ) {
			$payload['order_id'] = (int) $row['wc_order_id'];
		}

		$expired = strtotime( $row['expires_at'] . ' UTC' ) < time();
		if ( $expired && ! in_array( $row['status'], [ self::STATUS_COMPLETED, self::STATUS_CANCELED, self::STATUS_COMPLETE_IN_PROGRESS ], true ) ) {
			$payload['status'] = self::STATUS_CANCELED;
		}

		return $payload;
	}

	/**
	 * Update a session (PUT /checkout-sessions/{id}). Full replacement: fields the platform
	 * leaves out are cleared, as the UCP REST binding requires.
	 *
	 * @param string $session_id  Session id.
	 * @param array  $update_data Request body.
	 * @return array|\WP_Error
	 */
	public function update_session( string $session_id, array $update_data ) {
		global $wpdb;

		$current = $this->get_session( $session_id );
		if ( is_wp_error( $current ) ) {
			return $current;
		}

		if ( in_array( $current['status'], [ self::STATUS_COMPLETED, self::STATUS_CANCELED, self::STATUS_COMPLETE_IN_PROGRESS ], true ) ) {
			return new \WP_Error(
				'cucp_session_closed',
				/* translators: %s: session status. */
				sprintf( __( 'Session is already %s and cannot be modified.', 'coalition-google-ucp' ), $current['status'] ),
				[ 'status' => 409 ]
			);
		}

		$line_items = $update_data['line_items'] ?? null;
		if ( empty( $line_items ) || ! is_array( $line_items ) ) {
			return new \WP_Error( 'cucp_empty_line_items', __( 'Session must include at least one line item.', 'coalition-google-ucp' ), [ 'status' => 400 ] );
		}

		$resolved = $this->resolve_line_items( $line_items, array_column( $current['line_items'] ?? [], 'id' ) );
		if ( is_wp_error( $resolved ) ) {
			// Reject the whole update; the stored session is left unchanged.
			return $resolved;
		}

		$session = array_merge(
			[
				'id'         => $current['id'],
				'line_items' => $resolved,
				'expires_at' => $current['expires_at'] ?? '',
			],
			$this->parse_mutable_fields( $update_data, $current )
		);
		$session = $this->recalculate_session( $session );
		$error   = $this->line_problems_error( $session );
		if ( null !== $error ) {
			return $error;
		}

		$session['payment_attempt'] = $current['payment_attempt'] ?? 1;

		// Only while the session is still open: a /complete that claimed it meanwhile wins.
		if ( ! $this->guarded_write( $session_id, $session['status'], $session, self::OPEN_STATUSES ) ) {
			return new \WP_Error( 'cucp_session_closed', __( 'Session is being completed or is closed and cannot be modified.', 'coalition-google-ucp' ), [ 'status' => 409 ] );
		}

		$this->logger->info( 'Checkout session updated', [ 'session_id' => $session_id, 'status' => $session['status'] ] );
		return $session;
	}

	/**
	 * Read the platform-editable fields of a create/update body into internal state.
	 *
	 * @param array $data    Request body.
	 * @param array $current Current session (for the previously selected option).
	 * @return array
	 */
	private function parse_mutable_fields( array $data, array $current ): array {
		$buyer = [];
		if ( isset( $data['buyer'] ) && is_array( $data['buyer'] ) ) {
			foreach ( [ 'first_name', 'last_name', 'phone_number' ] as $field ) {
				if ( isset( $data['buyer'][ $field ] ) && is_scalar( $data['buyer'][ $field ] ) ) {
					$buyer[ $field ] = sanitize_text_field( (string) $data['buyer'][ $field ] );
				}
			}
			if ( isset( $data['buyer']['email'] ) && is_string( $data['buyer']['email'] ) && is_email( $data['buyer']['email'] ) ) {
				$buyer['email'] = sanitize_email( $data['buyer']['email'] );
			}
		}

		$destination        = null;
		$selected_option_id = null;
		// Fulfillment and discount input is ignored while the capability is switched off.
		$method             = Options::enabled( 'cap_fulfillment' ) ? ( $data['fulfillment']['methods'][0] ?? null ) : null;
		if ( is_array( $method ) ) {
			$destinations = isset( $method['destinations'] ) && is_array( $method['destinations'] ) ? $method['destinations'] : [];
			$chosen       = null;
			foreach ( $destinations as $candidate ) {
				if ( is_array( $candidate ) && ( empty( $method['selected_destination_id'] ) || ( $candidate['id'] ?? null ) === $method['selected_destination_id'] ) ) {
					$chosen = $candidate;
					break;
				}
			}
			if ( is_array( $chosen ) ) {
				$destination = self::sanitize_address( $chosen );
				$destination = [ 'id' => isset( $chosen['id'] ) && is_string( $chosen['id'] ) ? sanitize_text_field( $chosen['id'] ) : self::DESTINATION_ID ] + $destination;
			}
			$group = $method['groups'][0] ?? null;
			if ( is_array( $group ) && isset( $group['selected_option_id'] ) && is_string( $group['selected_option_id'] ) ) {
				$selected_option_id = sanitize_text_field( $group['selected_option_id'] );
			}
		}

		$codes = [];
		if ( Options::enabled( 'cap_discount' ) && isset( $data['discounts']['codes'] ) && is_array( $data['discounts']['codes'] ) ) {
			foreach ( $data['discounts']['codes'] as $code ) {
				if ( is_string( $code ) && '' !== trim( $code ) ) {
					$codes[] = sanitize_text_field( $code );
				}
			}
		}

		$context = [];
		if ( isset( $data['context'] ) && is_array( $data['context'] ) ) {
			foreach ( [ 'language', 'address_country' ] as $field ) {
				if ( isset( $data['context'][ $field ] ) && is_string( $data['context'][ $field ] ) ) {
					$context[ $field ] = sanitize_text_field( $data['context'][ $field ] );
				}
			}
		}

		return [
			'buyer'                       => $buyer,
			'context'                     => $context,
			'destination'                 => $destination,
			'selected_fulfillment_option' => $selected_option_id ?? ( $current['selected_fulfillment_option'] ?? null ),
			'discount_codes'              => array_values( array_unique( $codes ) ),
		];
	}

	/**
	 * Keep only known postal address fields, sanitized.
	 *
	 * @param array $address Address from the platform.
	 * @return array
	 */
	public static function sanitize_address( array $address ): array {
		$clean = [];
		foreach ( self::ADDRESS_FIELDS as $field ) {
			if ( isset( $address[ $field ] ) && is_scalar( $address[ $field ] ) && '' !== (string) $address[ $field ] ) {
				$clean[ $field ] = sanitize_text_field( (string) $address[ $field ] );
			}
		}
		if ( isset( $clean['address_country'] ) ) {
			$clean['address_country'] = strtoupper( $clean['address_country'] );
		}
		return $clean;
	}

	/**
	 * Atomically claim a session for completion (payment + order creation).
	 *
	 * One UPDATE moves the row to complete_in_progress only if it is not already completed,
	 * canceled or in progress. MySQL row locking makes exactly one concurrent caller win, so a
	 * repeated or parallel POST /complete can never charge twice (security finding S3).
	 *
	 * With $expected_version (the row_version the caller read), the claim also fails when the
	 * session was changed after it was read (e.g. a PUT between the read and the claim), so the
	 * caller never charges for a cart that is no longer the stored one (review round 2, B).
	 *
	 * @param string   $session_id       Session UUID.
	 * @param string   $from_status      The status read by the caller (restored on release).
	 * @param int|null $expected_version Row version read by the caller; null = any version.
	 * @return bool True if this caller owns the completion (its row version is then
	 *              $expected_version + 1).
	 */
	public function claim_for_completion( string $session_id, string $from_status, ?int $expected_version = null ): bool {
		global $wpdb;

		$table_name = $wpdb->prefix . 'cucp_sessions';
		$sql        = "UPDATE {$table_name} SET status = %s, updated_at = %s, version = version + 1 WHERE session_id = %s AND status = %s AND status NOT IN (%s, %s, %s)";
		$args       = [
			self::STATUS_COMPLETE_IN_PROGRESS,
			current_time( 'mysql', true ),
			$session_id,
			$from_status,
			self::STATUS_COMPLETED,
			self::STATUS_CANCELED,
			self::STATUS_COMPLETE_IN_PROGRESS,
		];
		if ( null !== $expected_version ) {
			$sql   .= ' AND version = %d';
			$args[] = $expected_version;
		}
		$updated = $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return 1 === $updated;
	}

	/**
	 * Current row version of a session (0 when not found).
	 *
	 * @param string $session_id Session UUID.
	 * @return int
	 */
	public static function row_version( string $session_id ): int {
		global $wpdb;
		$table = $wpdb->prefix . 'cucp_sessions';
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT version FROM {$table} WHERE session_id = %s", $session_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Release a completion claim after a payment error, so the buyer can retry.
	 *
	 * Only touches a row that is still complete_in_progress, and with $claim_version only the
	 * caller's own claim: a request whose claim was taken over (stuck-session recovery) can
	 * never release someone else's.
	 *
	 * @param string   $session_id    Session UUID.
	 * @param string   $to_status     Status to restore.
	 * @param int|null $claim_version Row version of the caller's claim; null = any.
	 * @return bool True if the claim was released.
	 */
	public function release_completion_claim( string $session_id, string $to_status, ?int $claim_version = null ): bool {
		global $wpdb;

		$table_name = $wpdb->prefix . 'cucp_sessions';
		$sql        = "UPDATE {$table_name} SET status = %s, updated_at = %s, version = version + 1 WHERE session_id = %s AND status = %s";
		$args       = [ $to_status, current_time( 'mysql', true ), $session_id, self::STATUS_COMPLETE_IN_PROGRESS ];
		if ( null !== $claim_version ) {
			$sql   .= ' AND version = %d';
			$args[] = $claim_version;
		}
		return 1 === $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Whether a /complete claim is still held: the row is complete_in_progress at the claim's
	 * version, and (with $min_seconds_left) the lock has at least that long before it counts as
	 * stuck. Checked right before charging and before marking the order paid (review round 2,
	 * finding C), so a request that outlived its lock never charges or completes behind the
	 * recovery's back.
	 *
	 * @param string $session_id       Session UUID.
	 * @param int    $claim_version    Row version of the claim.
	 * @param int    $min_seconds_left Seconds that must remain before the lock timeout.
	 * @return bool
	 */
	public static function claim_held( string $session_id, int $claim_version, int $min_seconds_left = 0 ): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'cucp_sessions';
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT status, version, updated_at FROM {$table} WHERE session_id = %s", $session_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! is_array( $row ) || self::STATUS_COMPLETE_IN_PROGRESS !== $row['status'] || (int) $row['version'] !== $claim_version ) {
			return false;
		}
		$age = time() - (int) strtotime( (string) $row['updated_at'] . ' UTC' );
		return $age <= self::lock_timeout() - $min_seconds_left;
	}

	/**
	 * Seconds after which a complete_in_progress claim is treated as stuck (setting
	 * complete_lock_timeout, default 180, limited to 180..3600).
	 *
	 * @return int
	 */
	public static function lock_timeout(): int {
		$settings = Options::all();
		$seconds  = (int) ( $settings['complete_lock_timeout'] ?? self::DEFAULT_LOCK_TIMEOUT );
		return max( self::MIN_LOCK_TIMEOUT, min( 3600, $seconds ) );
	}

	/**
	 * Advance the payment attempt number of a claimed session, after the gateway confirmed that
	 * the current attempt charged nothing (the next charge may then use a new gateway idempotency
	 * key). Only while the session is still claimed.
	 *
	 * With $claim_version only the caller's own claim is touched; the claim then moves to
	 * $claim_version + 1.
	 *
	 * @param string   $session_id    Session UUID.
	 * @param int|null $claim_version Row version of the caller's claim; null = any.
	 * @return int The new attempt number (0 if the session is not claimed (by the caller)).
	 */
	public function advance_payment_attempt( string $session_id, ?int $claim_version = null ): int {
		global $wpdb;
		$table = $wpdb->prefix . 'cucp_sessions';
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT payload, version FROM {$table} WHERE session_id = %s AND status = %s", $session_id, self::STATUS_COMPLETE_IN_PROGRESS ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$data  = is_array( $row ) ? self::decode_payload( (string) $row['payload'] ) : null;
		if ( ! is_array( $data ) ) {
			return 0;
		}
		$version                 = null !== $claim_version ? $claim_version : (int) $row['version'];
		$data['payment_attempt'] = max( 1, (int) ( $data['payment_attempt'] ?? 1 ) ) + 1;
		$updated                 = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET payload = %s, version = version + 1 WHERE session_id = %s AND status = %s AND version = %d", self::encode_payload( $data ), $session_id, self::STATUS_COMPLETE_IN_PROGRESS, $version ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return 1 === $updated ? (int) $data['payment_attempt'] : 0;
	}

	/**
	 * Paid WooCommerce order already created for a session, if any.
	 *
	 * @param string $session_id Session UUID.
	 * @return \WC_Order|null
	 */
	public static function find_paid_order( string $session_id ): ?\WC_Order {
		$orders = wc_get_orders(
			[
				'limit'      => 1,
				'status'     => wc_get_is_paid_statuses(),
				'meta_key'   => '_cucp_session_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $session_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]
		);
		$order  = is_array( $orders ) ? ( $orders[0] ?? null ) : null;
		return $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * Recover a session left in complete_in_progress (crash, timeout, or an unknown payment
	 * outcome). The payment is reconciled before anything is released:
	 * - paid (a paid order, or a succeeded PaymentIntent in Stripe): the session is completed;
	 * - not paid (confirmed): the attempt number advances and the session goes back to
	 *   ready_for_complete, so the buyer can retry;
	 * - unknown (Stripe cannot be checked, or a payment is still processing): it stays locked
	 *   and is tried again later (cron sweep, next /complete, admin).
	 *
	 * The caller first re-claims the stuck row atomically (fresh updated_at), so only one process
	 * reconciles a session at a time.
	 *
	 * @param string $session_id Session UUID.
	 * @param bool   $force      Ignore the lock timeout (admin action).
	 * @return string 'completed', 'released', 'unknown', 'needs_merchant' (a payment only the
	 *                merchant can settle: Tools tab and Overview), 'too_recent' or 'not_stuck'.
	 */
	public function recover_stuck_session( string $session_id, bool $force = false ): string {
		global $wpdb;

		$table_name = $wpdb->prefix . 'cucp_sessions';
		$row        = $wpdb->get_row( $wpdb->prepare( "SELECT status, updated_at FROM {$table_name} WHERE session_id = %s", $session_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! is_array( $row ) || self::STATUS_COMPLETE_IN_PROGRESS !== $row['status'] ) {
			return 'not_stuck';
		}

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::lock_timeout() );
		if ( ! $force && (string) $row['updated_at'] > $cutoff ) {
			return 'too_recent';
		}

		// Re-claim: only the caller that still sees the same stuck row reconciles it.
		$now     = current_time( 'mysql', true );
		$now     = $now === (string) $row['updated_at'] ? gmdate( 'Y-m-d H:i:s', time() + 1 ) : $now;
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table_name} SET updated_at = %s, version = version + 1 WHERE session_id = %s AND status = %s AND updated_at = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$now,
				$session_id,
				self::STATUS_COMPLETE_IN_PROGRESS,
				(string) $row['updated_at']
			)
		);
		if ( 1 !== $claimed ) {
			return 'not_stuck';
		}

		$session = $this->get_session( $session_id );
		if ( is_wp_error( $session ) ) {
			return 'not_stuck';
		}
		// The re-claim above is the claim this recovery holds (checked before marking paid).
		$session['claim_version'] = (int) $session['row_version'];
		if ( $this->reconciler ) {
			$result = (array) call_user_func( $this->reconciler, $session );
		} else {
			$paid   = self::find_paid_order( $session_id );
			$result = $paid ? [ 'outcome' => 'paid', 'order_id' => $paid->get_id() ] : [ 'outcome' => 'not_paid' ];
		}

		if ( 'needs_merchant' === ( $result['outcome'] ?? '' ) ) {
			self::flag_needs_merchant( $session_id, (string) ( $result['reason'] ?? '' ) );
			return 'needs_merchant';
		}
		self::clear_needs_merchant( $session_id );

		if ( 'paid' === ( $result['outcome'] ?? '' ) && ! empty( $result['order_id'] ) ) {
			$this->mark_completed( $session_id, (int) $result['order_id'] );
			/**
			 * A stuck checkout was found paid. Lets the order-created event be queued when another
			 * plugin's error inside woocommerce_payment_complete stopped it (sent once).
			 *
			 * @param int $order_id Order id.
			 */
			do_action( 'cucp_order_paid_recovered', (int) $result['order_id'] );
			$this->logger->warning( 'Stuck /complete recovered: payment confirmed, session completed', [ 'session_id' => $session_id ] );
			return 'completed';
		}
		if ( 'not_paid' !== ( $result['outcome'] ?? '' ) ) {
			return 'unknown';
		}

		$this->advance_payment_attempt( $session_id, (int) $session['claim_version'] );
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table_name} SET status = %s, updated_at = %s, version = version + 1 WHERE session_id = %s AND status = %s AND updated_at = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::STATUS_READY_FOR_COMPLETE,
				current_time( 'mysql', true ),
				$session_id,
				self::STATUS_COMPLETE_IN_PROGRESS,
				$now
			)
		);
		if ( 1 !== $updated ) {
			return 'not_stuck';
		}
		$this->logger->warning( 'Stuck /complete released; no payment taken (confirmed)', [ 'session_id' => $session_id, 'forced' => $force ] );
		return 'released';
	}

	/**
	 * Sessions currently in complete_in_progress (for the admin "release stuck session" list).
	 *
	 * @return array<int, array{session_id: string, updated_at: string}>
	 */
	public static function in_progress_sessions(): array {
		global $wpdb;

		$table_name = $wpdb->prefix . 'cucp_sessions';
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT session_id, updated_at FROM {$table_name} WHERE status = %s ORDER BY updated_at ASC LIMIT 50", self::STATUS_COMPLETE_IN_PROGRESS ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
	}

	/**
	 * Mark session completed and record order ID.
	 *
	 * @param string $session_id Session id.
	 * @param int    $order_id   WooCommerce order id.
	 * @param array  $instrument The confirmed payment instrument, public part only
	 *                           (Checkout::confirmed_instrument); [] when not known.
	 * @return bool
	 */
	public function mark_completed( string $session_id, int $order_id, array $instrument = [] ): bool {
		global $wpdb;

		$session = $this->get_session( $session_id );
		if ( is_wp_error( $session ) ) {
			return false;
		}

		$session['status']   = self::STATUS_COMPLETED;
		$session['order_id'] = $order_id;
		if ( [] !== $instrument ) {
			// Kept in the encrypted payload (billing address is personal data), shown on GET.
			$session['payment_instrument'] = Checkout::confirmed_instrument( $instrument );
		}

		// Only the claim holder completes: a session that is not complete_in_progress is left as is.
		$done = $this->guarded_write( $session_id, self::STATUS_COMPLETED, $session, [ self::STATUS_COMPLETE_IN_PROGRESS ], $order_id );
		if ( ! $done ) {
			$this->logger->error( 'Session not marked completed: it is no longer complete_in_progress', [ 'session_id' => $session_id, 'order_id' => $order_id ] );
		}
		return $done;
	}

	/**
	 * Cancel a checkout session.
	 *
	 * @param string $session_id Session id.
	 * @return array|\WP_Error
	 */
	public function cancel_session( string $session_id ) {
		global $wpdb;

		$session = $this->get_session( $session_id );
		if ( is_wp_error( $session ) ) {
			return $session;
		}

		if ( in_array( $session['status'], [ self::STATUS_COMPLETED, self::STATUS_COMPLETE_IN_PROGRESS ], true ) ) {
			return new \WP_Error( 'cucp_cannot_cancel', __( 'Completed sessions cannot be canceled.', 'coalition-google-ucp' ), [ 'status' => 409 ] );
		}

		// Only from an open (or already canceled) status: a /complete that claimed the session
		// meanwhile wins, so a paid session is never labelled canceled.
		$session['status'] = self::STATUS_CANCELED;
		if ( ! $this->guarded_write( $session_id, self::STATUS_CANCELED, $session, array_merge( self::OPEN_STATUSES, [ self::STATUS_CANCELED ] ) ) ) {
			return new \WP_Error( 'cucp_cannot_cancel', __( 'Completed sessions cannot be canceled.', 'coalition-google-ucp' ), [ 'status' => 409 ] );
		}

		// Fired only once the session really is canceled (review round 2, F).
		do_action( 'cucp_session_cancelled', $session_id, $session );

		$this->logger->info( 'Checkout session canceled', [ 'session_id' => $session_id ] );
		return $session;
	}

	/**
	 * Resolve UCP line item identifiers against WooCommerce products/variations.
	 *
	 * Every unknown or out-of-stock item is reported (not just the first), as a UCP business
	 * error that the REST layer returns with HTTP 200 + messages[]:
	 * - item_unavailable: the item can't be found; out_of_stock: it exists but is not in stock.
	 * - Single-item checkout: severity unrecoverable, no path (Google's example).
	 * - Multi-item checkout: path $.checkout.line_items[i]; severity recoverable when at least one
	 *   valid item would remain after removing the bad ones, otherwise unrecoverable.
	 * https://developers.google.com/merchant/ucp/guides/overview/error-codes
	 *
	 * Request shape (UCP 2026-04-08): { "id"?: string, "item": { "id": string }, "quantity": int }.
	 * The line item id is business-assigned: an id sent back by the platform is kept when it
	 * belongs to this session, otherwise a new one is assigned.
	 *
	 * @param array $line_items   Line items from the request.
	 * @param array $existing_ids Line item ids already assigned in this session.
	 * @return array|\WP_Error Resolved items, or a WP_Error carrying UCP messages (see UcpMessages).
	 */
	private function resolve_line_items( array $line_items, array $existing_ids = [] ): array|\WP_Error {
		$resolved = [];
		$problems = [];
		$used_ids = [];
		$position = -1;

		foreach ( $line_items as $item ) {
			++$position;
			$item   = is_array( $item ) ? $item : [];
			$raw_id = isset( $item['item']['id'] ) && is_scalar( $item['item']['id'] ) ? (string) $item['item']['id'] : '';
			$qty    = max( 1, (int) ( $item['quantity'] ?? 1 ) );

			// Same id format as the Merchant Center feed (ProductIds), confirmed by rebuilding it.
			$product = ProductIds::resolve( $raw_id );

			if ( ! $product || ! $product->exists() ) {
				// Never echo the agent-supplied id back.
				$problems[] = [ 'position' => $position, 'code' => 'item_unavailable', 'name' => '' ];
				continue;
			}

			$ineligible = Eligibility::reason( $product );
			if ( 'not_published' === $ineligible ) {
				// Drafts and private products look like unknown items (their name is not revealed).
				$problems[] = [ 'position' => $position, 'code' => 'item_unavailable', 'name' => '' ];
				continue;
			}
			if ( '' !== $ineligible ) {
				$problems[] = [ 'position' => $position, 'code' => 'item_ineligible', 'name' => wp_strip_all_tags( $product->get_name() ) ];
				continue;
			}

			if ( ! $product->is_in_stock() ) {
				$problems[] = [ 'position' => $position, 'code' => 'out_of_stock', 'name' => wp_strip_all_tags( $product->get_name() ) ];
				continue;
			}

			$line_id = isset( $item['id'] ) && is_string( $item['id'] ) && in_array( $item['id'], $existing_ids, true ) && ! in_array( $item['id'], $used_ids, true )
				? $item['id']
				: 'li_' . strtolower( wp_generate_password( 10, false ) );
			$used_ids[] = $line_id;

			$resolved[] = [
				'id'         => $line_id,
				'item_id'    => $raw_id,
				'product_id' => $product->get_id(),
				'title'      => wp_strip_all_tags( $product->get_name() ),
				'quantity'   => $qty,
				'unit_price' => 0, // Set by recalculate_session() from the WooCommerce cart.
				'is_virtual' => $product->is_virtual(),
				'sku'        => $product->get_sku(),
				'image_url'  => self::image_url( $product ),
			];
		}

		if ( ! empty( $problems ) ) {
			$this->logger->info(
				'Checkout request rejected: unavailable items',
				[ 'items' => array_map( static fn( $p ) => $p['code'] . '@' . $p['position'], $problems ) ]
			);
			return UcpMessages::to_wp_error( $this->item_problem_messages( $problems, count( $line_items ), count( $resolved ) ) );
		}

		return $resolved;
	}

	/**
	 * Product image (variations without their own image use the parent's).
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return string
	 */
	private static function image_url( \WC_Product $product ): string {
		$image_id = (int) $product->get_image_id();
		if ( ! $image_id && $product->get_parent_id() ) {
			$parent   = wc_get_product( $product->get_parent_id() );
			$image_id = $parent instanceof \WC_Product ? (int) $parent->get_image_id() : 0;
		}
		return $image_id ? (string) wp_get_attachment_image_url( $image_id, 'medium' ) : '';
	}

	/**
	 * Turn item problems into UCP messages (see resolve_line_items() for the rules).
	 *
	 * @param array $problems    List of [ position, code, name, max ].
	 * @param int   $total_items Number of line items in the request.
	 * @param int   $valid_items Number of line items that resolved fine.
	 * @return array
	 */
	private function item_problem_messages( array $problems, int $total_items, int $valid_items ): array {
		$multi    = $total_items > 1;
		$severity = ( $multi && $valid_items > 0 ) ? UcpMessages::SEVERITY_RECOVERABLE : UcpMessages::SEVERITY_UNRECOVERABLE;
		$messages = [];

		foreach ( $problems as $problem ) {
			if ( 'quantity_invalid_limit_exceeded' === $problem['code'] ) {
				// The buyer can lower the quantity: recoverable, pointing at it.
				// (see https://developers.google.com/merchant/ucp/guides/overview/error-codes ).
				$messages[] = UcpMessages::error(
					$problem['code'],
					sprintf(
						/* translators: 1: maximum quantity, 2: product name. */
						__( 'Only %1$d of the item \'%2$s\' can be bought at once. Lower the quantity to continue.', 'coalition-google-ucp' ),
						(int) ( $problem['max'] ?? 0 ),
						$problem['name']
					),
					UcpMessages::SEVERITY_RECOVERABLE,
					sprintf( '$.checkout.line_items[%d].quantity', $problem['position'] )
				);
				continue;
			}
			if ( 'out_of_stock' === $problem['code'] ) {
				$content = $multi
					/* translators: %s: product name. */
					? sprintf( __( "The item '%s' is out of stock. Remove it from your cart to continue.", 'coalition-google-ucp' ), $problem['name'] )
					/* translators: %s: product name. */
					: sprintf( __( "Unfortunately, the item '%s' is out of stock.", 'coalition-google-ucp' ), $problem['name'] );
			} elseif ( 'item_ineligible' === $problem['code'] ) {
				$content = $multi
					/* translators: %s: product name. */
					? sprintf( __( "The item '%s' can't be bought through this checkout. Remove it from your cart to continue.", 'coalition-google-ucp' ), $problem['name'] )
					/* translators: %s: product name. */
					: sprintf( __( "The item '%s' can't be bought through this checkout.", 'coalition-google-ucp' ), $problem['name'] );
			} else {
				$content = $multi
					? __( "An item in your cart couldn't be found. Remove it from your cart to continue.", 'coalition-google-ucp' )
					: __( "The requested item couldn't be found.", 'coalition-google-ucp' );
			}

			$messages[] = UcpMessages::error(
				$problem['code'],
				$content,
				$severity,
				$multi ? sprintf( '$.checkout.line_items[%d]', $problem['position'] ) : null
			);
		}

		return $messages;
	}

	/**
	 * Recalculate prices, tax, shipping, discounts and status with WooCommerce's engines
	 * (CartCalculator). Amounts in minor units.
	 *
	 * Item problems found by WooCommerce (e.g. quantity above stock) are put in
	 * $session['line_problems'] (line id => UCP code); callers turn them into errors.
	 *
	 * @param array $session Internal session.
	 * @return array
	 */
	public function recalculate_session( array $session ): array {
		$destination = $session['destination'] ?? null;
		$result      = CartCalculator::calculate(
			$session['line_items'],
			is_array( $destination ) ? $destination : null,
			$session['discount_codes'] ?? [],
			$session['selected_fulfillment_option'] ?? null,
			(string) ( $session['buyer']['email'] ?? '' )
		);

		foreach ( $session['line_items'] as &$item ) {
			if ( isset( $result['lines'][ $item['id'] ] ) ) {
				$item['unit_price'] = $result['lines'][ $item['id'] ]['unit_price'];
			}
		}
		unset( $item );

		$has_address   = is_array( $destination ) && ! empty( $destination['postal_code'] ) && ! empty( $destination['address_country'] );
		$undeliverable = in_array( 'address_undeliverable', array_column( $result['messages'], 'code' ), true );
		$ready         = empty( $result['line_problems'] )
			&& ! empty( $session['buyer']['email'] )
			&& ( ! $result['needs_shipping'] || ( $has_address && ! $undeliverable && null !== $result['selected'] ) );

		// Say what is missing (Google codes, recoverable): the platform can collect it via the API.
		// https://developers.google.com/merchant/ucp/guides/overview/error-codes
		if ( empty( $session['buyer']['email'] ) ) {
			$result['messages'][] = UcpMessages::error( 'missing_buyer_info', __( 'Buyer email is required.', 'coalition-google-ucp' ), UcpMessages::SEVERITY_RECOVERABLE, '$.buyer.email' );
		}
		if ( $result['needs_shipping'] && ! $has_address ) {
			$result['messages'][] = UcpMessages::error( 'missing_fulfillment_info', __( 'A shipping address is required.', 'coalition-google-ucp' ), UcpMessages::SEVERITY_RECOVERABLE, '$.fulfillment.methods[0].destinations' );
		}

		$session['status']                      = $ready ? self::STATUS_READY_FOR_COMPLETE : self::STATUS_INCOMPLETE;
		$session['currency']                    = get_woocommerce_currency();
		$session['needs_shipping']              = $result['needs_shipping'];
		$session['fulfillment_options']         = $result['options'];
		$session['selected_fulfillment_option'] = $result['selected'];
		$session['discounts_applied']           = $result['applied'];
		$session['messages']                    = $result['messages'];
		$session['amounts']                     = $result['amounts'];
		$session['line_problems']               = $result['line_problems'];
		$session['line_limits']                 = $result['line_limits'];

		return $session;
	}

	/**
	 * Turn WooCommerce item problems from recalculate_session() into a UCP business error.
	 *
	 * @param array $session Recalculated session.
	 * @return \WP_Error|null
	 */
	private function line_problems_error( array $session ): ?\WP_Error {
		if ( empty( $session['line_problems'] ) ) {
			return null;
		}
		$problems = [];
		foreach ( array_values( $session['line_items'] ) as $position => $item ) {
			if ( isset( $session['line_problems'][ $item['id'] ] ) ) {
				$problems[] = [
					'position' => $position,
					'code'     => $session['line_problems'][ $item['id'] ],
					'name'     => (string) $item['title'],
					'max'      => (int) ( $session['line_limits'][ $item['id'] ] ?? 0 ),
				];
			}
		}
		$total = count( $session['line_items'] );
		return UcpMessages::to_wp_error( $this->item_problem_messages( $problems, $total, $total - count( $problems ) ) );
	}

	/**
	 * Re-check stock and prices right before payment (/complete).
	 *
	 * @param array $session Stored session (ready_for_complete).
	 * @return array|\WP_Error The session; with 'changed' => true when the total moved (the
	 *                         updated session is saved and must be shown to the buyer again).
	 */
	public function revalidate_for_completion( array $session ) {
		global $wpdb;

		$fresh = $this->recalculate_session( $session );
		$error = $this->line_problems_error( $fresh );
		if ( null !== $error ) {
			return $error;
		}

		$old_total = (int) ( $session['amounts']['total'] ?? -1 );
		$changed   = (int) $fresh['amounts']['total'] !== $old_total
			|| self::STATUS_READY_FOR_COMPLETE !== $fresh['status'];
		if ( ! $changed ) {
			return $session;
		}

		$fresh['messages'][] = [
			'type'    => 'warning',
			'code'    => 'totals_changed',
			'path'    => '$.totals',
			'content' => __( 'Prices or availability changed. Review the updated total before completing.', 'coalition-google-ucp' ),
		];
		$this->guarded_write( (string) $session['id'], (string) $fresh['status'], $fresh, [ self::STATUS_READY_FOR_COMPLETE ] );
		$this->logger->info( 'Checkout changed at /complete; not charged', [ 'session_id' => $session['id'] ] );

		$fresh['changed'] = true;
		return $fresh;
	}
}
