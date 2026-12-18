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

		$settings   = get_option( 'cucp_settings', [] );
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
		$method             = $data['fulfillment']['methods'][0] ?? null;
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
		if ( isset( $data['discounts']['codes'] ) && is_array( $data['discounts']['codes'] ) ) {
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
				current_time( 'mysql' ),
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
				current_time( 'mysql' ),
				$session_id,
				self::STATUS_COMPLETE_IN_PROGRESS
			)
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
		$settings = get_option( 'cucp_settings', [] );
		$mapping_mode = $settings['product_id_mapping'] ?? 'id';
		$custom_meta_key = $settings['custom_meta_field'] ?? '';

		$resolved = [];
		$problems = [];
		$used_ids = [];
		$position = -1;

		foreach ( $line_items as $item ) {
			++$position;
			$item   = is_array( $item ) ? $item : [];
			$raw_id = isset( $item['item']['id'] ) && is_scalar( $item['item']['id'] ) ? (string) $item['item']['id'] : '';
			$qty    = max( 1, (int) ( $item['quantity'] ?? 1 ) );

			$product = null;

			if ( 'sku' === $mapping_mode ) {
				$product_id = wc_get_product_id_by_sku( (string) $raw_id );
				if ( $product_id ) {
					$product = wc_get_product( $product_id );
				}
			} elseif ( 'custom_meta' === $mapping_mode && ! empty( $custom_meta_key ) ) {
				$query = new \WP_Query( [
					'post_type'      => [ 'product', 'product_variation' ],
					'post_status'    => 'publish',
					'posts_per_page' => 1,
					'meta_query'     => [
						[
							'key'   => sanitize_key( $custom_meta_key ),
							'value' => sanitize_text_field( $raw_id ),
						],
					],
					'fields'         => 'ids',
				] );
				if ( ! empty( $query->posts[0] ) ) {
					$product = wc_get_product( $query->posts[0] );
				}
			} else {
				// Default: numeric ID.
				$product = wc_get_product( absint( $raw_id ) );
			}

			if ( ! $product || ! $product->exists() ) {
				// Never echo the agent-supplied id back.
				$problems[] = [ 'position' => $position, 'code' => 'item_unavailable', 'name' => '' ];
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
				'unit_price' => Money::to_minor( (float) wc_get_price_to_display( $product ) ),
				'is_virtual' => $product->is_virtual(),
				'sku'        => $product->get_sku(),
				'image_url'  => (string) wp_get_attachment_image_url( (int) $product->get_image_id(), 'medium' ),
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
	 * Recalculate amounts, fulfillment options, discounts and status. Amounts in minor units.
	 *
	 * @param array $session Internal session.
	 * @return array
	 */
	public function recalculate_session( array $session ): array {
		$currency       = get_woocommerce_currency();
		$subtotal       = 0;
		$needs_shipping = false;

		foreach ( $session['line_items'] as $item ) {
			$subtotal += (int) $item['unit_price'] * (int) $item['quantity'];
			if ( empty( $item['is_virtual'] ) ) {
				$needs_shipping = true;
			}
		}

		// Discount codes.
		$discount_total = 0;
		$applied        = [];
		$messages       = [];
		foreach ( array_values( $session['discount_codes'] ?? [] ) as $index => $code ) {
			$coupon = new \WC_Coupon( $code );
			if ( ! $coupon->get_id() || ! $coupon->is_valid() ) {
				$messages[] = [
					'type'    => 'warning',
					'code'    => 'discount_code_invalid',
					'path'    => sprintf( '$.discounts.codes[%d]', $index ),
					/* translators: %s: discount code. */
					'content' => sprintf( __( "Code '%s' isn't valid.", 'coalition-google-ucp' ), $code ),
				];
				continue;
			}
			if ( 'percent' === $coupon->get_discount_type() ) {
				$amount = (int) round( ( $subtotal - $discount_total ) * ( $coupon->get_amount() / 100 ) );
			} else {
				$amount = Money::to_minor( (float) $coupon->get_amount() );
			}
			$amount          = min( $amount, $subtotal - $discount_total );
			$discount_total += $amount;
			$applied[]       = [
				'code'   => $code,
				/* translators: %s: discount code. */
				'title'  => sprintf( __( 'Discount (%s)', 'coalition-google-ucp' ), $code ),
				'amount' => $amount,
			];
		}
		$discounted_subtotal = max( 0, $subtotal - $discount_total );

		// Fulfillment and tax.
		$destination  = $session['destination'] ?? null;
		$has_address  = is_array( $destination ) && ! empty( $destination['postal_code'] ) && ! empty( $destination['address_country'] );
		$options      = [];
		$selected     = $session['selected_fulfillment_option'] ?? null;
		$shipping     = 0;
		$tax          = 0;

		if ( $has_address ) {
			$legacy_address = [
				'country'     => $destination['address_country'],
				'state'       => $destination['address_region'] ?? '',
				'postal_code' => $destination['postal_code'],
			];
			$rates          = $this->calculate_shipping_and_tax( $legacy_address, Money::from_minor( $discounted_subtotal ), $session['line_items'] );

			if ( $needs_shipping ) {
				foreach ( $rates['options'] as $option ) {
					$options[] = [
						'id'          => (string) $option['id'],
						'title'       => (string) $option['title'],
						'description' => (string) $option['description'],
						'amount'      => Money::to_minor( (float) $option['price'] ),
					];
				}
				$ids = array_column( $options, 'id' );
				if ( ! in_array( $selected, $ids, true ) ) {
					$selected = $ids[0] ?? null;
				}
				foreach ( $options as $option ) {
					if ( $option['id'] === $selected ) {
						$shipping = $option['amount'];
					}
				}
			}

			if ( wc_tax_enabled() ) {
				$tax = (int) round( ( $discounted_subtotal + $shipping ) * (float) $rates['tax_rate'] );
			}
		} elseif ( ! $needs_shipping ) {
			$selected = null;
		}

		// Status: ready once everything needed to place the order is known.
		$ready = ! empty( $session['buyer']['email'] )
			&& ( ! $needs_shipping || ( $has_address && null !== $selected ) );

		$session['status']                      = $ready ? self::STATUS_READY_FOR_COMPLETE : self::STATUS_INCOMPLETE;
		$session['currency']                    = $currency;
		$session['needs_shipping']              = $needs_shipping;
		$session['fulfillment_options']         = $options;
		$session['selected_fulfillment_option'] = $needs_shipping ? $selected : null;
		$session['discounts_applied']           = $applied;
		$session['messages']                    = $messages;
		$session['amounts']                     = [
			'subtotal'    => $subtotal,
			'discount'    => $discount_total,
			'fulfillment' => $shipping,
			'tax'         => $tax,
			'total'       => $discounted_subtotal + $shipping + $tax,
		];

		return $session;
	}

	/**
	 * Fast zip-code tax and shipping calculator with transient caching (SLO optimization).
	 *
	 * @param array $address
	 * @param float $subtotal
	 * @param array $line_items
	 * @return array
	 */
	private function calculate_shipping_and_tax( array $address, float $subtotal, array $line_items ): array {
		$country  = strtoupper( sanitize_text_field( $address['country'] ?? 'US' ) );
		$state    = strtoupper( sanitize_text_field( $address['region'] ?? $address['state'] ?? '' ) );
		$postcode = strtoupper( sanitize_text_field( $address['postal_code'] ?? '' ) );

		$cache_key = 'cucp_rate_' . md5( sprintf( '%s_%s_%s_%d', $country, $state, substr( $postcode, 0, 5 ), (int) $subtotal ) );
		$cached = get_transient( $cache_key );
		if ( false !== $cached && is_array( $cached ) ) {
			return $cached;
		}

		// 1. Calculate Tax Rate.
		$tax_rate = 0.0;
		if ( wc_tax_enabled() ) {
			$tax_rates = \WC_Tax::find_rates( [
				'country'   => $country,
				'state'     => $state,
				'postcode'  => $postcode,
				'tax_class' => '',
			] );

			if ( ! empty( $tax_rates ) ) {
				foreach ( $tax_rates as $rate ) {
					$tax_rate += (float) ( $rate['rate'] / 100 );
				}
			}
		}

		// 2. Calculate Available Shipping Methods.
		$options = [];
		$delivery_zones = \WC_Shipping_Zones::get_zones();
		$matched_zone = null;

		$package = [
			'destination' => [
				'country'  => $country,
				'state'    => $state,
				'postcode' => $postcode,
			],
		];

		$shipping_zone = \WC_Shipping_Zones::get_zone_matching_package( $package );
		$shipping_methods = $shipping_zone->get_shipping_methods( true );

		if ( ! empty( $shipping_methods ) ) {
			foreach ( $shipping_methods as $method ) {
				if ( ! $method->is_enabled() ) {
					continue;
				}

				$method_cost = 0.0;
				if ( isset( $method->cost ) && is_numeric( $method->cost ) ) {
					$method_cost = (float) $method->cost;
				} elseif ( 'free_shipping' === $method->id ) {
					$method_cost = 0.0;
				}

				$option_id = 'ship_' . $method->get_instance_id();
				$options[ $option_id ] = [
					'id'          => $option_id,
					'title'       => $method->get_title(),
					'description' => sprintf( __( 'Standard delivery via %s', 'coalition-google-ucp' ), $method->get_title() ),
					'price'       => round( $method_cost, 2 ),
					'currency'    => get_woocommerce_currency(),
				];
			}
		}

		// Fallback standard rate if no zone matched.
		if ( empty( $options ) ) {
			$options['standard'] = [
				'id'          => 'standard',
				'title'       => __( 'Standard Shipping', 'coalition-google-ucp' ),
				'description' => __( 'Estimated 3-5 business days', 'coalition-google-ucp' ),
				'price'       => 0.00,
				'currency'    => get_woocommerce_currency(),
			];
		}

		$result = [
			'options'  => $options,
			'tax_rate' => $tax_rate,
		];

		// Cache for 10 minutes.
		set_transient( $cache_key, $result, 600 );

		return $result;
	}
}
