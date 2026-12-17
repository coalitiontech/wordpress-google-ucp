<?php
/**
 * UCP Checkout Session Manager and State Machine.
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

class SessionManager {

	/**
	 * State Machine Statuses.
	 */
	public const STATUS_INCOMPLETE        = 'incomplete';
	public const STATUS_READY_FOR_PAYMENT = 'ready_for_payment';
	public const STATUS_READY_FOR_COMPLETE= 'ready_for_complete';
	public const STATUS_COMPLETE_IN_PROGRESS = 'complete_in_progress';
	public const STATUS_COMPLETED         = 'completed';
	public const STATUS_CANCELED          = 'canceled';
	public const STATUS_ERROR             = 'error';

	/**
	 * Default session expiration in hours.
	 */
	public const SESSION_TTL_HOURS = 24;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param Logger $logger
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
		$data = random_bytes( 16 );
		$data[6] = chr( ord( $data[6] ) & 0x0f | 0x40 ); // version 4
		$data[8] = chr( ord( $data[8] ) & 0x3f | 0x80 ); // variant RFC 4122
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $data ), 4 ) );
	}

	/**
	 * Create a new checkout session.
	 *
	 * @param array $request_data Incoming UCP payload.
	 * @return array|\WP_Error
	 */
	public function create_session( array $request_data ) {
		global $wpdb;

		$session_id = self::generate_uuid();
		$now = current_time( 'mysql' );
		$settings = get_option( 'cucp_settings', [] );
		$ttl_hours = ! empty( $settings['session_ttl_hours'] ) ? absint( $settings['session_ttl_hours'] ) : self::SESSION_TTL_HOURS;
		$expires_at = gmdate( 'Y-m-d H:i:s', time() + ( $ttl_hours * HOUR_IN_SECONDS ) );

		// Validate & resolve line items.
		$line_items = $request_data['line_items'] ?? [];
		if ( empty( $line_items ) || ! is_array( $line_items ) ) {
			return new \WP_Error( 'cucp_empty_line_items', __( 'Session must include at least one line item.', 'coalition-google-ucp' ), [ 'status' => 400 ] );
		}

		$resolved_items = $this->resolve_line_items( $line_items );
		if ( is_wp_error( $resolved_items ) ) {
			return $resolved_items;
		}

		$request_data['line_items'] = $resolved_items;
		$request_data['id']         = $session_id;

		// Calculate initial totals & shipping.
		$calculated_session = $this->recalculate_session( $request_data );

		$table_name = $wpdb->prefix . 'cucp_sessions';
		$inserted = $wpdb->insert(
			$table_name,
			[
				'session_id' => $session_id,
				'status'     => $calculated_session['status'],
				'payload'    => wp_json_encode( $calculated_session ),
				'created_at' => $now,
				'updated_at' => $now,
				'expires_at' => $expires_at,
			],
			[ '%s', '%s', '%s', '%s', '%s', '%s' ]
		);

		if ( false === $inserted ) {
			$this->logger->error( 'Failed to persist session in DB', [ 'session_id' => $session_id, 'db_error' => $wpdb->last_error ] );
			return new \WP_Error( 'cucp_db_error', __( 'Failed to create checkout session.', 'coalition-google-ucp' ), [ 'status' => 500 ] );
		}

		$this->logger->info( 'Checkout session created', [ 'session_id' => $session_id, 'status' => $calculated_session['status'] ] );
		return $calculated_session;
	}

	/**
	 * Retrieve session by UUID.
	 *
	 * @param string $session_id
	 * @return array|\WP_Error
	 */
	public function get_session( string $session_id ) {
		global $wpdb;

		$table_name = $wpdb->prefix . 'cucp_sessions';
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table_name} WHERE session_id = %s", $session_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		if ( ! $row ) {
			return new \WP_Error( 'cucp_session_not_found', __( 'Checkout session not found.', 'coalition-google-ucp' ), [ 'status' => 404 ] );
		}

		// Check expiration.
		if ( strtotime( $row['expires_at'] ) < time() && self::STATUS_COMPLETED !== $row['status'] ) {
			return new \WP_Error( 'cucp_session_expired', __( 'Checkout session has expired.', 'coalition-google-ucp' ), [ 'status' => 410 ] );
		}

		$payload = json_decode( $row['payload'], true );
		if ( ! is_array( $payload ) ) {
			return new \WP_Error( 'cucp_corrupt_session', __( 'Corrupted session payload.', 'coalition-google-ucp' ), [ 'status' => 500 ] );
		}

		$payload['status'] = $row['status'];
		if ( ! empty( $row['wc_order_id'] ) ) {
			$payload['order_id'] = (int) $row['wc_order_id'];
		}

		return $payload;
	}

	/**
	 * Update an existing session.
	 *
	 * @param string $session_id
	 * @param array  $update_data
	 * @return array|\WP_Error
	 */
	public function update_session( string $session_id, array $update_data ) {
		global $wpdb;

		$current = $this->get_session( $session_id );
		if ( is_wp_error( $current ) ) {
			return $current;
		}

		// Immutable states.
		if ( in_array( $current['status'], [ self::STATUS_COMPLETED, self::STATUS_CANCELED, self::STATUS_COMPLETE_IN_PROGRESS ], true ) ) {
			return new \WP_Error(
				'cucp_session_closed',
				sprintf( __( 'Session is already %s and cannot be modified.', 'coalition-google-ucp' ), $current['status'] ),
				[ 'status' => 400 ]
			);
		}

		// Merge updates into current session.
		if ( isset( $update_data['shipping_address'] ) ) {
			$current['shipping_address'] = $update_data['shipping_address'];
		}
		if ( isset( $update_data['billing_address'] ) ) {
			$current['billing_address'] = $update_data['billing_address'];
		}
		if ( isset( $update_data['selected_fulfillment_option_id'] ) ) {
			$current['selected_fulfillment_option_id'] = sanitize_text_field( $update_data['selected_fulfillment_option_id'] );
		}
		if ( isset( $update_data['coupons'] ) && is_array( $update_data['coupons'] ) ) {
			$current['coupons'] = array_map( 'sanitize_text_field', $update_data['coupons'] );
		}
		if ( isset( $update_data['payment'] ) && is_array( $update_data['payment'] ) ) {
			$current['payment'] = $update_data['payment'];
		}
		if ( isset( $update_data['line_items'] ) && is_array( $update_data['line_items'] ) ) {
			$resolved = $this->resolve_line_items( $update_data['line_items'] );
			if ( is_wp_error( $resolved ) ) {
				// Reject the whole update; the stored session is left unchanged.
				return $resolved;
			}
			$current['line_items'] = $resolved;
		}

		$recalculated = $this->recalculate_session( $current );

		$now = current_time( 'mysql' );
		$table_name = $wpdb->prefix . 'cucp_sessions';
		$wpdb->update(
			$table_name,
			[
				'status'     => $recalculated['status'],
				'payload'    => wp_json_encode( $recalculated ),
				'updated_at' => $now,
			],
			[ 'session_id' => $session_id ],
			[ '%s', '%s', '%s' ],
			[ '%s' ]
		);

		$this->logger->info( 'Checkout session updated', [ 'session_id' => $session_id, 'status' => $recalculated['status'] ] );
		return $recalculated;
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
	 * @param string $session_id
	 * @param int    $order_id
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
		$now = current_time( 'mysql' );

		$table_name = $wpdb->prefix . 'cucp_sessions';
		$updated = $wpdb->update(
			$table_name,
			[
				'status'      => self::STATUS_COMPLETED,
				'wc_order_id' => $order_id,
				'payload'     => wp_json_encode( $session ),
				'updated_at'  => $now,
			],
			[ 'session_id' => $session_id ],
			[ '%s', '%d', '%s', '%s' ],
			[ '%s' ]
		);

		return false !== $updated;
	}

	/**
	 * Cancel checkout session and release any reserved stock.
	 *
	 * @param string $session_id
	 * @return array|\WP_Error
	 */
	public function cancel_session( string $session_id ) {
		global $wpdb;

		$session = $this->get_session( $session_id );
		if ( is_wp_error( $session ) ) {
			return $session;
		}

		if ( in_array( $session['status'], [ self::STATUS_COMPLETED, self::STATUS_COMPLETE_IN_PROGRESS ], true ) ) {
			return new \WP_Error( 'cucp_cannot_cancel', __( 'Completed sessions cannot be canceled.', 'coalition-google-ucp' ), [ 'status' => 400 ] );
		}

		// Release any stock if an order or stock hold was attached.
		$order_id = ! empty( $session['order_id'] ) ? absint( $session['order_id'] ) : null;
		if ( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order ) {
				if ( function_exists( 'wc_release_stock_for_order' ) ) {
					wc_release_stock_for_order( $order );
				}
				$order->update_status( 'cancelled', __( 'Session cancelled via Google UCP.', 'coalition-google-ucp' ) );
			}
		}

		// Trigger stock release and cancellation action.
		do_action( 'cucp_session_cancelled', $session_id, $session );

		$session['status'] = self::STATUS_CANCELED;
		$now = current_time( 'mysql' );

		$table_name = $wpdb->prefix . 'cucp_sessions';
		$wpdb->update(
			$table_name,
			[
				'status'     => self::STATUS_CANCELED,
				'payload'    => wp_json_encode( $session ),
				'updated_at' => $now,
			],
			[ 'session_id' => $session_id ],
			[ '%s', '%s', '%s' ],
			[ '%s' ]
		);

		$this->logger->info( 'Checkout session canceled and stock released', [ 'session_id' => $session_id ] );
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
	 * @param array $line_items Line items from the request.
	 * @return array|\WP_Error Resolved items, or a WP_Error carrying UCP messages (see UcpMessages).
	 */
	private function resolve_line_items( array $line_items ): array|\WP_Error {
		$settings = get_option( 'cucp_settings', [] );
		$mapping_mode = $settings['product_id_mapping'] ?? 'id';
		$custom_meta_key = $settings['custom_meta_field'] ?? '';

		$resolved = [];
		$problems = [];
		$position = -1;

		foreach ( $line_items as $item ) {
			++$position;
			$item   = is_array( $item ) ? $item : [];
			$raw_id = $item['item_id'] ?? $item['id'] ?? '';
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

			$unit_price = (float) wc_get_price_to_display( $product );
			$total_price = $unit_price * $qty;

			$resolved[] = [
				'item_id'    => (string) $raw_id,
				'product_id' => $product->get_id(),
				'title'      => $product->get_name(),
				'quantity'   => $qty,
				'unit_price' => round( $unit_price, 2 ),
				'total_price'=> round( $total_price, 2 ),
				'is_virtual' => $product->is_virtual(),
				'sku'        => $product->get_sku(),
				'image_url'  => wp_get_attachment_image_url( $product->get_image_id(), 'medium' ) ?: '',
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
	 * Fast calculation of session totals, taxes, fulfillment options, and state machine transition.
	 *
	 * @param array $session
	 * @return array
	 */
	public function recalculate_session( array $session ): array {
		$currency = get_woocommerce_currency();
		$subtotal = 0.0;
		$needs_shipping = false;

		foreach ( $session['line_items'] as $item ) {
			$subtotal += (float) $item['total_price'];
			if ( empty( $item['is_virtual'] ) ) {
				$needs_shipping = true;
			}
		}

		// Calculate coupon discounts.
		$discount_total = 0.0;
		if ( ! empty( $session['coupons'] ) && is_array( $session['coupons'] ) ) {
			foreach ( $session['coupons'] as $code ) {
				$coupon = new \WC_Coupon( $code );
				if ( $coupon->is_valid() ) {
					if ( 'percent' === $coupon->get_discount_type() ) {
						$discount_total += ( $subtotal * ( $coupon->get_amount() / 100 ) );
					} else {
						$discount_total += (float) $coupon->get_amount();
					}
				}
			}
		}
		$discounted_subtotal = max( 0.0, $subtotal - $discount_total );

		// Calculate Shipping & Tax based on address.
		$shipping_address = $session['shipping_address'] ?? null;
		$fulfillment_options = [];
		$selected_fulfillment_id = $session['selected_fulfillment_option_id'] ?? null;
		$shipping_total = 0.0;
		$tax_total = 0.0;

		$has_address = ! empty( $shipping_address['postal_code'] ) && ! empty( $shipping_address['country'] );

		if ( $needs_shipping && $has_address ) {
			$shipping_data = $this->calculate_shipping_and_tax(
				$shipping_address,
				$discounted_subtotal,
				$session['line_items']
			);

			$fulfillment_options = $shipping_data['options'];
			$tax_rate            = $shipping_data['tax_rate'];

			// Pick selected or default to first shipping option.
			if ( ! empty( $fulfillment_options ) ) {
				if ( ! $selected_fulfillment_id || ! isset( $fulfillment_options[ $selected_fulfillment_id ] ) ) {
					$first_key = array_key_first( $fulfillment_options );
					$selected_fulfillment_id = $first_key;
				}
				$shipping_total = (float) $fulfillment_options[ $selected_fulfillment_id ]['price'];
			}

			// Estimated tax.
			if ( wc_tax_enabled() ) {
				$tax_total = round( ( $discounted_subtotal + $shipping_total ) * $tax_rate, 2 );
			}
		} elseif ( ! $needs_shipping && wc_tax_enabled() && $has_address ) {
			$shipping_data = $this->calculate_shipping_and_tax( $shipping_address, $discounted_subtotal, $session['line_items'] );
			$tax_total = round( $discounted_subtotal * $shipping_data['tax_rate'], 2 );
		}

		$grand_total = round( $discounted_subtotal + $shipping_total + $tax_total, 2 );

		// Enforce State Machine.
		$status = self::STATUS_INCOMPLETE;

		if ( ( ! $needs_shipping || ( $has_address && ! empty( $selected_fulfillment_id ) ) ) ) {
			$status = self::STATUS_READY_FOR_PAYMENT;

			// If payment instrument is attached, advance to ready_for_complete.
			if ( ! empty( $session['payment']['instruments'][0]['credential']['token'] ) ) {
				$status = self::STATUS_READY_FOR_COMPLETE;
			}
		}

		$session['status'] = $status;
		$session['currency'] = $currency;
		$session['selected_fulfillment_option_id'] = $selected_fulfillment_id;
		$session['fulfillment_options'] = array_values( $fulfillment_options );

		$session['totals'] = [
			'currency'       => $currency,
			'subtotal'       => round( $subtotal, 2 ),
			'discount_total' => round( $discount_total, 2 ),
			'shipping_total' => round( $shipping_total, 2 ),
			'tax_total'      => round( $tax_total, 2 ),
			'grand_total'    => round( $grand_total, 2 ),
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
