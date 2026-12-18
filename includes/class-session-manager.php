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
	public const STATUS_COMPLETED            = 'completed';
	public const STATUS_CANCELED             = 'canceled';

	/**
	 * Default session lifetime in hours (UCP default TTL is 6 hours).
	 */
	public const SESSION_TTL_HOURS = 6;

	/**
	 * Default time (seconds) after which a /complete claim counts as stuck and may be recovered.
	 */
	public const DEFAULT_LOCK_TIMEOUT = 120;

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
	 * Constructor.
	 *
	 * @param Logger $logger Logger.
	 */
	public function __construct( Logger $logger ) {
		$this->logger = $logger;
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
				'payload'    => wp_json_encode( $session ),
				'created_at' => $now_gmt,
				'updated_at' => $now_gmt,
				'expires_at' => gmdate( 'Y-m-d H:i:s', $expires_ts ),
			],
			[ '%s', '%s', '%s', '%s', '%s', '%s' ]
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

		$payload = json_decode( $row['payload'], true );
		if ( ! is_array( $payload ) ) {
			return new \WP_Error( 'cucp_corrupt_session', __( 'Corrupted session payload.', 'coalition-google-ucp' ), [ 'status' => 500 ] );
		}

		$payload['status'] = $row['status'];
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

		$wpdb->update(
			$wpdb->prefix . 'cucp_sessions',
			[
				'status'     => $session['status'],
				'payload'    => wp_json_encode( $session ),
				'updated_at' => current_time( 'mysql', true ),
			],
			[ 'session_id' => $session_id ],
			[ '%s', '%s', '%s' ],
			[ '%s' ]
		);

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
	 * @param string $session_id Session UUID.
	 * @param string $from_status The status read by the caller (restored on release).
	 * @return bool True if this caller owns the completion.
	 */
	public function claim_for_completion( string $session_id, string $from_status ): bool {
		global $wpdb;

		$table_name = $wpdb->prefix . 'cucp_sessions';
		$updated    = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table_name} SET status = %s, updated_at = %s WHERE session_id = %s AND status = %s AND status NOT IN (%s, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::STATUS_COMPLETE_IN_PROGRESS,
				current_time( 'mysql', true ),
				$session_id,
				$from_status,
				self::STATUS_COMPLETED,
				self::STATUS_CANCELED,
				self::STATUS_COMPLETE_IN_PROGRESS
			)
		);

		return 1 === $updated;
	}

	/**
	 * Release a completion claim after a payment error, so the buyer can retry.
	 *
	 * Only touches a row that is still complete_in_progress.
	 *
	 * @param string $session_id Session UUID.
	 * @param string $to_status  Status to restore.
	 */
	public function release_completion_claim( string $session_id, string $to_status ): void {
		global $wpdb;

		$table_name = $wpdb->prefix . 'cucp_sessions';
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table_name} SET status = %s, updated_at = %s WHERE session_id = %s AND status = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$to_status,
				current_time( 'mysql', true ),
				$session_id,
				self::STATUS_COMPLETE_IN_PROGRESS
			)
		);
	}

	/**
	 * Seconds after which a complete_in_progress claim is treated as stuck (setting
	 * complete_lock_timeout, default 120, limited to 30..3600).
	 *
	 * @return int
	 */
	public static function lock_timeout(): int {
		$settings = Options::all();
		$seconds  = (int) ( $settings['complete_lock_timeout'] ?? self::DEFAULT_LOCK_TIMEOUT );
		return max( 30, min( 3600, $seconds ) );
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
	 * Recover a session left in complete_in_progress (e.g. after a PHP fatal error or timeout).
	 *
	 * If a paid order exists for the session, the session is marked completed (the payment went
	 * through). Otherwise the claim is released to ready_for_complete so the buyer can retry; the
	 * Stripe idempotency key (session + token) stops a retry with the same token from charging twice.
	 *
	 * @param string $session_id Session UUID.
	 * @param bool   $force      Ignore the lock timeout (admin action).
	 * @return string 'completed', 'released', 'too_recent' or 'not_stuck'.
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

		$paid = self::find_paid_order( $session_id );
		if ( $paid ) {
			$this->mark_completed( $session_id, $paid->get_id() );
			$this->logger->warning( 'Stuck /complete recovered: paid order found, session completed', [ 'session_id' => $session_id ] );
			return 'completed';
		}

		// Conditional: only the caller that still sees the same stuck row releases it.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table_name} SET status = %s, updated_at = %s WHERE session_id = %s AND status = %s AND updated_at = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::STATUS_READY_FOR_COMPLETE,
				current_time( 'mysql', true ),
				$session_id,
				self::STATUS_COMPLETE_IN_PROGRESS,
				(string) $row['updated_at']
			)
		);
		if ( 1 !== $updated ) {
			return 'not_stuck';
		}
		$this->logger->warning( 'Stuck /complete released; no paid order found', [ 'session_id' => $session_id, 'forced' => $force ] );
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
	 * @return bool
	 */
	public function mark_completed( string $session_id, int $order_id ): bool {
		global $wpdb;

		$session = $this->get_session( $session_id );
		if ( is_wp_error( $session ) ) {
			return false;
		}

		$session['status']   = self::STATUS_COMPLETED;
		$session['order_id'] = $order_id;

		$updated = $wpdb->update(
			$wpdb->prefix . 'cucp_sessions',
			[
				'status'      => self::STATUS_COMPLETED,
				'wc_order_id' => $order_id,
				'payload'     => wp_json_encode( $session ),
				'updated_at'  => current_time( 'mysql', true ),
			],
			[ 'session_id' => $session_id ],
			[ '%s', '%d', '%s', '%s' ],
			[ '%s' ]
		);

		return false !== $updated;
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

		do_action( 'cucp_session_cancelled', $session_id, $session );

		$session['status'] = self::STATUS_CANCELED;
		$wpdb->update(
			$wpdb->prefix . 'cucp_sessions',
			[
				'status'     => self::STATUS_CANCELED,
				'payload'    => wp_json_encode( $session ),
				'updated_at' => current_time( 'mysql', true ),
			],
			[ 'session_id' => $session_id ],
			[ '%s', '%s', '%s' ],
			[ '%s' ]
		);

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
	 * @param array $problems    List of [ position, code, name ].
	 * @param int   $total_items Number of line items in the request.
	 * @param int   $valid_items Number of line items that resolved fine.
	 * @return array
	 */
	private function item_problem_messages( array $problems, int $total_items, int $valid_items ): array {
		$multi    = $total_items > 1;
		$severity = ( $multi && $valid_items > 0 ) ? UcpMessages::SEVERITY_RECOVERABLE : UcpMessages::SEVERITY_UNRECOVERABLE;
		$messages = [];

		foreach ( $problems as $problem ) {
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
		$wpdb->update(
			$wpdb->prefix . 'cucp_sessions',
			[
				'status'     => $fresh['status'],
				'payload'    => wp_json_encode( $fresh ),
				'updated_at' => current_time( 'mysql', true ),
			],
			[ 'session_id' => $session['id'] ],
			[ '%s', '%s', '%s' ],
			[ '%s' ]
		);
		$this->logger->info( 'Checkout changed at /complete; not charged', [ 'session_id' => $session['id'] ] );

		$fresh['changed'] = true;
		return $fresh;
	}
}
