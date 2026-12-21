<?php
/**
 * Order lifecycle webhooks to Google (UCP 2026-04-08), sent through Action Scheduler.
 *
 * Each event POSTs the full current order entity (OrderEntity) to Google's endpoint, signed with
 * RFC 9421 (MessageSigner) and carrying Webhook-Id / Webhook-Timestamp. The body is frozen when the
 * event is queued, so every retry sends the same bytes with the same Idempotency-Key.
 * https://developers.google.com/merchant/ucp/implementation/2026-04-08/order-lifecycle
 *
 * @package Coalition\GoogleUCP
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Queues and delivers signed order events.
 */
class OrderWebhooks {

	/**
	 * Order meta: the order was sent to Google as shipped without tracking (time, ISO 8601).
	 */
	public const NO_TRACKING_META = '_cucp_shipped_without_tracking';

	public const ACTION_HOOK          = 'cucp_dispatch_order_webhook';
	public const DEFAULT_URL          = 'https://shoppingdataintegration.googleapis.com/v1/webhooks/partners/{partner_id}/events/order';
	public const DEFAULT_RETRY_HOURS  = 24;
	public const MAX_BACKOFF          = HOUR_IN_SECONDS;
	public const HOLD_SECONDS         = 60;
	public const LOST_AFTER           = 600;
	public const ALERT_DAYS           = 7;
	public const TIMEOUT_SECONDS      = 10;
	public const CREATED_SENT_META    = '_cucp_webhook_created_sent';

	/**
	 * Delivery states (column state, since DB 1.1.1).
	 */
	public const STATE_PENDING    = 'pending';
	public const STATE_DELIVERED  = 'delivered';
	public const STATE_FAILED     = 'failed';
	public const STATE_SUPERSEDED = 'superseded';

	/**
	 * Events Google requires (order created, shipped, delivered): always sent while the order
	 * capability is on. https://developers.google.com/merchant/ucp/guides/overview/order-lifecycle
	 */
	public const MANDATORY_EVENTS = [ 'order_created', 'shipped', 'delivered' ];

	/**
	 * Recommended or optional events, each with its own switch (Orders & logs tab).
	 */
	public const OPTIONAL_EVENTS = [ 'cancellation', 'refund', 'return', 'dispute' ];

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Signing key holder.
	 *
	 * @var Auth
	 */
	private Auth $auth;

	/**
	 * Constructor.
	 *
	 * @param Logger $logger Logger.
	 * @param Auth   $auth   Auth (ES256 key).
	 */
	public function __construct( Logger $logger, Auth $auth ) {
		$this->logger = $logger;
		$this->auth   = $auth;

		add_action( 'woocommerce_payment_complete', [ $this, 'on_payment_complete' ], 20 );
		// Recovery found the order paid: queue order_created if another plugin's error inside
		// woocommerce_payment_complete stopped it (sent once: CREATED_SENT_META).
		add_action( 'cucp_order_paid_recovered', [ $this, 'on_payment_complete' ], 10, 1 );
		add_action( 'woocommerce_order_status_completed', [ $this, 'on_order_completed' ], 20, 2 );
		add_action( 'woocommerce_order_status_cancelled', [ $this, 'on_order_cancelled' ], 20, 2 );
		add_action( 'woocommerce_order_refunded', [ $this, 'on_order_refunded' ], 20, 2 );

		// Integration points (shipment plugins, returns, disputes).
		add_action( 'cucp_order_shipped', [ $this, 'on_order_shipped' ], 10, 2 );
		add_action( 'cucp_order_delivered', [ $this, 'on_order_delivered' ], 10, 1 );
		add_action( 'cucp_order_returned', [ $this, 'on_order_returned' ], 10, 2 );
		add_action( 'cucp_order_disputed', [ $this, 'on_order_disputed' ], 10, 2 );

		// Admin: "Google UCP: mark delivered" order action.
		add_filter( 'woocommerce_order_actions', [ $this, 'add_order_actions' ], 10, 2 );
		add_action( 'woocommerce_order_action_cucp_mark_delivered', [ $this, 'order_action_mark_delivered' ] );
		add_action( 'woocommerce_order_action_cucp_send_tracking', [ $this, 'order_action_send_tracking' ] );

		add_action( self::ACTION_HOOK, [ $this, 'execute_webhook_dispatch' ], 10, 2 );
		add_action( SessionManager::SWEEP_HOOK, [ $this, 'run_sweep' ] );
	}

	/**
	 * Order placed through Google UCP with a real payment (simulated sandbox orders are never sent).
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public function is_ucp_order( \WC_Order $order ): bool {
		return '' !== (string) $order->get_meta( '_cucp_session_id' )
			&& 'yes' !== (string) $order->get_meta( '_cucp_simulated_payment' );
	}

	/**
	 * Whether an event is sent: the order capability is on and, for an optional event, its switch.
	 *
	 * @param string $event_type order_created, shipped, delivered, cancellation, refund, return, dispute.
	 * @return bool
	 */
	public static function sends( string $event_type ): bool {
		if ( ! Options::enabled( 'cap_order' ) ) {
			return false;
		}
		if ( in_array( $event_type, self::OPTIONAL_EVENTS, true ) ) {
			return in_array( $event_type, (array) Options::value( 'webhook_events' ), true );
		}
		return true;
	}

	/**
	 * Order created: sent once, right after the payment is confirmed (status processing).
	 *
	 * @param int $order_id Order id.
	 */
	public function on_payment_complete( int $order_id ): void {
		if ( ! self::sends( 'order_created' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! $this->is_ucp_order( $order ) || 'yes' === $order->get_meta( self::CREATED_SENT_META ) ) {
			return;
		}
		$order->update_meta_data( self::CREATED_SENT_META, 'yes' );
		$order->save_meta_data();
		$this->enqueue( $order, 'order_created_' . $order->get_id(), 'order_created' );
	}

	/**
	 * WooCommerce "completed": digital orders are delivered; physical orders are shipped (tracking
	 * from the WooCommerce Shipment Tracking meta when present). Delivery of physical orders is
	 * sent with the "mark delivered" order action or the cucp_order_delivered hook.
	 *
	 * @param int            $order_id Order id.
	 * @param \WC_Order|null $order    Order.
	 */
	public function on_order_completed( int $order_id, $order = null ): void {
		if ( ! self::sends( 'shipped' ) ) {
			return;
		}
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! $this->is_ucp_order( $order ) ) {
			return;
		}
		$types = array_column( OrderEntity::events( $order ), 'type' );
		if ( ! $order->has_shipping_address() && empty( $order->get_items( 'shipping' ) ) ) {
			if ( ! in_array( 'delivered', $types, true ) ) {
				$this->record_fulfillment( $order, 'delivered' );
			}
			return;
		}
		if ( ! in_array( 'shipped', $types, true ) ) {
			$this->record_fulfillment( $order, 'shipped', self::tracking_for( $order ) );
		}
	}

	/**
	 * Shipped with tracking (integration hook).
	 *
	 * @param int   $order_id Order id.
	 * @param array $tracking tracking_number, tracking_url, carrier.
	 */
	public function on_order_shipped( int $order_id, array $tracking = [] ): void {
		if ( ! self::sends( 'shipped' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order && $this->is_ucp_order( $order ) ) {
			$this->record_fulfillment( $order, 'shipped', $tracking );
		}
	}

	/**
	 * Delivered (integration hook or admin order action). Google requires shipped before delivered.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_order_delivered( int $order_id ): void {
		if ( ! self::sends( 'delivered' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! $this->is_ucp_order( $order ) ) {
			return;
		}
		$types = array_column( OrderEntity::events( $order ), 'type' );
		if ( in_array( 'delivered', $types, true ) ) {
			return;
		}
		if ( ( $order->has_shipping_address() || ! empty( $order->get_items( 'shipping' ) ) ) && ! in_array( 'shipped', $types, true ) ) {
			$this->record_fulfillment( $order, 'shipped', self::tracking_for( $order ) );
		}
		$this->record_fulfillment( $order, 'delivered' );
	}

	/**
	 * Cancelled: canceled fulfillment event plus a cancellation adjustment.
	 *
	 * @param int            $order_id Order id.
	 * @param \WC_Order|null $order    Order.
	 */
	public function on_order_cancelled( int $order_id, $order = null ): void {
		if ( ! self::sends( 'cancellation' ) ) {
			return;
		}
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! $this->is_ucp_order( $order ) || 'yes' !== $order->get_meta( self::CREATED_SENT_META ) ) {
			return;
		}
		OrderEntity::add_fulfillment_event( $order, 'canceled' );
		$adjustment = OrderEntity::add_adjustment(
			$order,
			'cancellation',
			[
				'line_items'  => OrderEntity::all_lines( $order ),
				'description' => __( 'Order canceled', 'coalition-google-ucp' ),
			]
		);
		$this->enqueue( $order, $adjustment['id'], 'cancellation' );
	}

	/**
	 * Refund created (full or partial): refund adjustment with a negative amount.
	 *
	 * @param int $order_id  Order id.
	 * @param int $refund_id Refund id.
	 */
	public function on_order_refunded( int $order_id, int $refund_id ): void {
		if ( ! self::sends( 'refund' ) ) {
			return;
		}
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order instanceof \WC_Order || ! $refund instanceof \WC_Order_Refund || ! $this->is_ucp_order( $order ) ) {
			return;
		}

		$lines = [];
		foreach ( $refund->get_items() as $refund_item ) {
			$original = $order->get_item( (int) $refund_item->get_meta( '_refunded_item_id' ) );
			if ( $original instanceof \WC_Order_Item_Product ) {
				$lines[] = [
					'id'       => OrderEntity::line_id( $original ),
					'quantity' => abs( (int) $refund_item->get_quantity() ),
				];
			}
		}

		$adjustment = OrderEntity::add_adjustment(
			$order,
			'refund',
			[
				'id'           => 'refund_' . $refund_id,
				'amount_minor' => -1 * Money::to_minor( (float) $refund->get_amount(), $order->get_currency() ),
				'line_items'   => $lines,
				'description'  => (string) $refund->get_reason(),
			]
		);
		$this->enqueue( $order, $adjustment['id'], 'refund' );
	}

	/**
	 * Return (integration hook).
	 *
	 * @param int   $order_id Order id.
	 * @param array $details  Optional: id, line_items, amount_minor, description, status.
	 */
	public function on_order_returned( int $order_id, array $details = [] ): void {
		$this->record_adjustment( $order_id, 'return', $details );
	}

	/**
	 * Dispute / chargeback (integration hook).
	 *
	 * @param int   $order_id Order id.
	 * @param array $details  Optional: id, amount_minor, description, status (pending|completed|failed).
	 */
	public function on_order_disputed( int $order_id, array $details = [] ): void {
		$this->record_adjustment( $order_id, 'dispute', $details + [ 'status' => 'pending' ] );
	}

	/**
	 * Add "Google UCP: mark delivered" to the order actions of UCP orders.
	 *
	 * @param array          $actions Actions.
	 * @param \WC_Order|null $order   Order.
	 * @return array
	 */
	public function add_order_actions( $actions, $order = null ) {
		if ( $order instanceof \WC_Order && $this->is_ucp_order( $order ) ) {
			$actions['cucp_mark_delivered'] = __( 'Google UCP: send "delivered" to Google', 'coalition-google-ucp' );
			if ( '' !== (string) $order->get_meta( self::NO_TRACKING_META ) ) {
				$actions['cucp_send_tracking'] = __( 'Google UCP: send "shipped" again with tracking', 'coalition-google-ucp' );
			}
		}
		return $actions;
	}

	/**
	 * Order action handler.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function order_action_mark_delivered( \WC_Order $order ): void {
		$this->on_order_delivered( $order->get_id() );
		$order->add_order_note( __( 'Google UCP: delivered event queued.', 'coalition-google-ucp' ) );
	}

	/**
	 * Order action: the order was sent as shipped without tracking; send "shipped" again now that
	 * a tracking number and URL are known (Shipment Tracking or the carrier templates).
	 *
	 * @param \WC_Order $order Order.
	 */
	public function order_action_send_tracking( \WC_Order $order ): void {
		$tracking = self::tracking_for( $order );
		if ( empty( $tracking['tracking_number'] ) || empty( $tracking['tracking_url'] ) ) {
			$order->add_order_note( __( 'Google UCP: no tracking number and URL found yet. Add tracking (WooCommerce Shipment Tracking), or a tracking URL template for the carrier on the Orders & logs tab, then try again.', 'coalition-google-ucp' ) );
			return;
		}
		$this->record_fulfillment( $order, 'shipped', $tracking );
		$order->add_order_note( __( 'Google UCP: shipped event with tracking queued.', 'coalition-google-ucp' ) );
	}

	/**
	 * Append a fulfillment event and queue the webhook.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $type   Event type.
	 * @param array     $fields Tracking fields.
	 */
	private function record_fulfillment( \WC_Order $order, string $type, array $fields = [] ): void {
		if ( 'shipped' === $type ) {
			if ( empty( $fields['tracking_number'] ) || empty( $fields['tracking_url'] ) ) {
				// Google requires tracking_number and tracking_url on shipped events: alert on Overview.
				$this->logger->warning( 'Shipped event without tracking number/URL; Google may reject it', [ 'order_id' => $order->get_id() ] );
				$order->update_meta_data( self::NO_TRACKING_META, gmdate( 'c' ) );
			} else {
				$order->delete_meta_data( self::NO_TRACKING_META );
			}
			$order->save();
		}
		$event = OrderEntity::add_fulfillment_event( $order, $type, $fields );
		$this->enqueue( $order, $event['id'], $type );
	}

	/**
	 * Append an adjustment and queue the webhook.
	 *
	 * @param int    $order_id Order id.
	 * @param string $type     Adjustment type.
	 * @param array  $details  Adjustment fields.
	 */
	private function record_adjustment( int $order_id, string $type, array $details ): void {
		if ( ! self::sends( $type ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! $this->is_ucp_order( $order ) ) {
			return;
		}
		$adjustment = OrderEntity::add_adjustment( $order, $type, $details );
		$this->enqueue( $order, $adjustment['id'], $type );
	}

	/**
	 * Tracking for a shipped event. From WooCommerce Shipment Tracking (first item): its custom
	 * link, else the provider link it builds for its built-in carriers (formatted_tracking_link;
	 * it stores none for UPS, USPS and so on). Without a link, the carrier's URL template from the
	 * Orders & logs tab is filled in with the tracking number.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	public static function tracking_for( \WC_Order $order ): array {
		$items   = $order->get_meta( '_wc_shipment_tracking_items' );
		$first   = is_array( $items ) && isset( $items[0] ) && is_array( $items[0] ) ? $items[0] : [];
		$number  = (string) ( $first['tracking_number'] ?? '' );
		$url     = (string) ( $first['custom_tracking_link'] ?? '' );
		$carrier = (string) ( $first['tracking_provider'] ?? '' );
		$carrier = '' !== $carrier ? $carrier : (string) ( $first['custom_tracking_provider'] ?? '' );
		$tracker = [ 'WC_Shipment_Tracking_Actions', 'get_instance' ]; // WooCommerce Shipment Tracking, when active.
		if ( '' === $url && [] !== $first && class_exists( $tracker[0] ) && is_callable( $tracker ) ) {
			$actions = call_user_func( $tracker );
			if ( is_object( $actions ) && method_exists( $actions, 'get_formatted_tracking_item' ) ) {
				$formatted = (array) $actions->get_formatted_tracking_item( $order->get_id(), $first );
				$url       = (string) ( $formatted['formatted_tracking_link'] ?? '' );
				$carrier   = '' !== $carrier ? $carrier : (string) ( $formatted['formatted_tracking_provider'] ?? '' );
			}
		}
		if ( '' === $url && '' !== $number ) {
			$url = self::template_url( $carrier, $number );
		}
		$tracking = [
			'tracking_number' => $number,
			'tracking_url'    => $url,
			'carrier'         => $carrier,
		];
		/**
		 * Filter the tracking sent with a shipped event.
		 *
		 * @param array     $tracking tracking_number, tracking_url, carrier.
		 * @param \WC_Order $order    Order.
		 */
		return (array) apply_filters( 'cucp_order_tracking', $tracking, $order );
	}

	/**
	 * Tracking URL from the carrier's template ('' if the carrier has none).
	 *
	 * @param string $carrier Carrier (Shipment Tracking provider name or slug).
	 * @param string $number  Tracking number.
	 * @return string
	 */
	public static function template_url( string $carrier, string $number ): string {
		[ $templates ] = self::parse_tracking_templates( (string) Options::value( 'tracking_url_templates' ) );
		$wanted        = self::carrier_key( $carrier );
		foreach ( $templates as $template ) {
			if ( '' !== $wanted && self::carrier_key( $template['carrier'] ) === $wanted ) {
				return str_replace( '{tracking_number}', rawurlencode( $number ), $template['url'] );
			}
		}
		return '';
	}

	/**
	 * Carrier name for matching: lower case, letters and digits only ("Fed-Ex" = "fedex").
	 *
	 * @param string $carrier Carrier.
	 * @return string
	 */
	private static function carrier_key( string $carrier ): string {
		return (string) preg_replace( '/[^a-z0-9]/', '', strtolower( $carrier ) );
	}

	/**
	 * Parse "Carrier | https://...{tracking_number}..." lines.
	 *
	 * @param string $text Setting value.
	 * @return array{0: array<int, array{carrier: string, url: string}>, 1: int} Templates, lines dropped.
	 */
	public static function parse_tracking_templates( string $text ): array {
		$templates = [];
		$dropped   = 0;
		$lines = preg_split( '/\r\n|\r|\n/', $text );
		foreach ( is_array( $lines ) ? $lines : [] as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$parts   = array_map( 'trim', explode( '|', $line, 2 ) );
			$carrier = sanitize_text_field( $parts[0] );
			$raw     = (string) ( $parts[1] ?? '' );
			// esc_url_raw() drops "{" and "}": encode the placeholder around it.
			$url = str_replace( '%7Btracking_number%7D', '{tracking_number}', esc_url_raw( str_replace( '{tracking_number}', '%7Btracking_number%7D', $raw ), [ 'https' ] ) );
			if ( '' === self::carrier_key( $carrier ) || ! str_starts_with( $url, 'https://' ) || ! str_contains( $url, '{tracking_number}' ) ) {
				++$dropped;
				continue;
			}
			$templates[] = [
				'carrier' => $carrier,
				'url'     => $url,
			];
		}
		return [ $templates, $dropped ];
	}

	/**
	 * Recent UCP orders sent to Google as shipped without a tracking number or URL (Overview).
	 *
	 * @param int $limit Most orders returned.
	 * @return int[] Order ids, newest first.
	 */
	public static function shipped_without_tracking( int $limit = 20 ): array {
		$orders = wc_get_orders(
			[
				'limit'        => $limit,
				'status'       => 'any',
				'orderby'      => 'date',
				'order'        => 'DESC',
				'date_created' => '>' . ( time() - 30 * DAY_IN_SECONDS ),
				'meta_key'     => self::NO_TRACKING_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_compare' => 'EXISTS',
			]
		);
		return is_array( $orders ) ? array_values( array_map( static fn( \WC_Order $order ): int => $order->get_id(), $orders ) ) : [];
	}

	/**
	 * Freeze the order snapshot and queue its delivery.
	 *
	 * @param \WC_Order $order      Order.
	 * @param string    $webhook_id Webhook-Id (the event or adjustment id).
	 * @param string    $event_type Label for the delivery log.
	 */
	public function enqueue( \WC_Order $order, string $webhook_id, string $event_type ): void {
		global $wpdb;

		$table      = $wpdb->prefix . 'cucp_webhook_logs';
		$now        = current_time( 'mysql', true );
		$webhook_id = self::unique_event_id( $webhook_id );
		$wpdb->insert(
			$table,
			[
				'event_id'        => $webhook_id,
				'idempotency_key' => 'cucp-' . $webhook_id,
				'event_type'      => $event_type,
				'wc_order_id'     => $order->get_id(),
				'http_status'     => 0,
				'attempts'        => 0,
				'state'           => self::STATE_PENDING,
				'next_attempt_at' => $now,
				// Encrypted at rest until delivered (it carries buyer PII); retries send the exact bytes.
				'request_payload' => Secrets::encrypt( (string) wp_json_encode( OrderEntity::build( $order ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ),
				'created_at'      => $now,
				'updated_at'      => $now,
			],
			[ '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s' ]
		);
		$log_id = (int) $wpdb->insert_id;

		if ( $log_id > 0 && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time(), self::ACTION_HOOK, self::action_args( $log_id, 1 ), 'cucp' );
		}
		$this->logger->info( 'Order webhook queued', [ 'event_id' => $webhook_id, 'type' => $event_type, 'order_id' => $order->get_id() ] );
	}

	/**
	 * A Webhook-Id not used by any earlier event: the id itself, or the id with "-2", "-3", ...
	 * Each call is its own event (its own Webhook-Id and Idempotency-Key), even when an
	 * integration reuses an id, e.g. to report a status change of the same dispute.
	 *
	 * @param string $base Requested id (event or adjustment id).
	 * @return string
	 */
	public static function unique_event_id( string $base ): string {
		global $wpdb;
		$table = $wpdb->prefix . 'cucp_webhook_logs';
		$base  = substr( $base, 0, 56 ); // Room for the suffix in event_id varchar(64).
		$taken = (array) $wpdb->get_col( $wpdb->prepare( "SELECT event_id FROM {$table} WHERE event_id = %s OR event_id LIKE %s", $base, $wpdb->esc_like( $base ) . '-%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! in_array( $base, $taken, true ) ) {
			return $base;
		}
		$n = 2;
		while ( in_array( $base . '-' . $n, $taken, true ) ) {
			++$n;
		}
		return $base . '-' . $n;
	}

	/**
	 * Action Scheduler arguments for one delivery attempt: the log row id, never the event id
	 * (event ids from older versions may repeat; the row id is unique).
	 *
	 * @param int $log_id  Log row id.
	 * @param int $attempt Attempt number.
	 * @return array{log_id: int, attempt: int}
	 */
	public static function action_args( int $log_id, int $attempt ): array {
		return [
			'log_id'  => $log_id,
			'attempt' => $attempt,
		];
	}

	/**
	 * The log row an action or admin request refers to: a row id (int), or an event id (string,
	 * actions queued by versions before 1.1.3 and the admin link): the oldest pending row with
	 * that id first, so a duplicate can never hide an older pending row.
	 *
	 * @param int|string $ref Row id or event id.
	 * @return array|null
	 */
	private static function find_row( int|string $ref ): ?array {
		global $wpdb;
		$table = $wpdb->prefix . 'cucp_webhook_logs';
		if ( is_int( $ref ) ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $ref ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE event_id = %s ORDER BY ( state = %s ) DESC, IF( state = %s, id, -id ) LIMIT 1", $ref, self::STATE_PENDING, self::STATE_PENDING ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Endpoint URL from settings ({partner_id} is replaced); '' when not configured.
	 *
	 * @return string
	 */
	public static function endpoint(): string {
		$settings   = Options::all();
		$partner_id = trim( (string) ( $settings['partner_id'] ?? '' ) );
		$template   = trim( (string) ( $settings['webhook_url'] ?? '' ) );
		$template   = '' !== $template ? $template : self::DEFAULT_URL;
		if ( str_contains( $template, '{partner_id}' ) ) {
			if ( '' === $partner_id ) {
				return '';
			}
			$template = str_replace( '{partner_id}', rawurlencode( $partner_id ), $template );
		}
		/**
		 * Filter the order webhook URL.
		 *
		 * @param string $url        URL.
		 * @param string $partner_id Merchant Center partner id.
		 */
		return (string) apply_filters( 'cucp_order_webhook_url', $template, $partner_id );
	}

	/**
	 * Google webhook API key (wp-config CUCP_WEBHOOK_API_KEY, else stored encrypted).
	 *
	 * @return string
	 */
	public static function api_key(): string {
		if ( defined( 'CUCP_WEBHOOK_API_KEY' ) && '' !== (string) constant( 'CUCP_WEBHOOK_API_KEY' ) ) {
			return (string) constant( 'CUCP_WEBHOOK_API_KEY' );
		}
		$stored = (string) Secrets::get( 'webhook_api_key', '' );
		return '' !== $stored ? (string) Secrets::decrypt( $stored ) : '';
	}

	/**
	 * How long an undelivered event is retried, in hours (setting webhook_retry_hours, 1..72).
	 *
	 * @return int
	 */
	public static function retry_hours(): int {
		$settings = Options::all();
		$value    = (int) ( $settings['webhook_retry_hours'] ?? self::DEFAULT_RETRY_HOURS );
		return max( 1, min( 72, $value ) );
	}

	/**
	 * Delay before the next attempt: 30 s doubling per attempt, at most one hour.
	 *
	 * @param int $attempt Attempt that just failed (1-based).
	 * @return int Seconds.
	 */
	public static function backoff( int $attempt ): int {
		return (int) min( self::MAX_BACKOFF, 30 * ( 2 ** min( 20, max( 0, $attempt - 1 ) ) ) );
	}

	/**
	 * Deliver one queued event (Action Scheduler callback; also the admin "Retry now").
	 *
	 * Events of one order go out in the order they were queued: an event waits while an older
	 * event of the same order is still pending, and an event older than one already delivered
	 * is dropped as superseded (each body is a full order snapshot). Undelivered events are
	 * retried with backoff until retry_hours() after they were queued, including while the
	 * endpoint or API key is missing or the event cannot be signed. Waiting behind an older event
	 * counts against the same window.
	 *
	 * @param int|string $ref     Log row id (actions queued since 1.1.3), or an event id (older
	 *                            actions and direct calls).
	 * @param int        $attempt Attempt number requested by the scheduler (the stored count wins).
	 */
	public function execute_webhook_dispatch( int|string $ref, int $attempt = 1 ): void {
		global $wpdb;

		$table = $wpdb->prefix . 'cucp_webhook_logs';
		$row   = self::find_row( $ref );
		if ( null === $row ) {
			$this->logger->error( 'Webhook log entry not found', [ 'ref' => $ref ] );
			return;
		}
		if ( self::STATE_PENDING !== (string) $row['state'] ) {
			return; // Delivered, failed (only the admin "Retry now" reopens it) or superseded.
		}
		$row_id   = (int) $row['id'];
		$order_id = (int) $row['wc_order_id'];
		$event_id = (string) $row['event_id'];

		// Drop a stale snapshot: a newer event of this order already reached Google.
		$newer_sent = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE wc_order_id = %d AND id > %d AND state = %s", $order_id, $row_id, self::STATE_DELIVERED ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $newer_sent > 0 ) {
			$wpdb->update( $table, [ 'state' => self::STATE_SUPERSEDED, 'error_message' => 'superseded: a newer snapshot of this order was delivered', 'updated_at' => current_time( 'mysql', true ) ], [ 'id' => $row_id ], [ '%s', '%s', '%s' ], [ '%d' ] );
			$this->logger->info( 'Order webhook dropped: superseded by a newer snapshot', [ 'event_id' => $event_id, 'order_id' => $order_id ] );
			return;
		}

		// Keep the order of events: wait for older pending events of the same order.
		$older = $wpdb->get_row( $wpdb->prepare( "SELECT id, next_attempt_at FROM {$table} WHERE wc_order_id = %d AND id < %d AND state = %s ORDER BY id LIMIT 1", $order_id, $row_id, self::STATE_PENDING ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( is_array( $older ) ) {
			// The wait is part of this event's retry window: past its deadline it gives up too
			// (and lets the next event of the order go), so a stuck older event cannot hold the
			// order's events forever.
			$deadline = self::deadline( $row );
			if ( time() >= $deadline ) {
				$this->save_result( $row_id, (int) $row['attempts'], 0, '', 'expired: still waiting for an older event of this order when the retry window ended', self::STATE_FAILED );
				$this->logger->error( 'Order webhook given up while waiting for an older event', [ 'event_id' => $event_id, 'order_id' => $order_id ] );
				$this->release_next( $order_id, $row_id );
				return;
			}
			$wait = max( time() + self::HOLD_SECONDS, (int) strtotime( (string) $older['next_attempt_at'] . ' UTC' ) + self::HOLD_SECONDS );
			$this->schedule( $row_id, (int) $row['attempts'] + 1, min( $wait, $deadline ) );
			return;
		}

		// Claim this attempt (two runs of the same event cannot both send).
		$attempt = (int) $row['attempts'] + 1;
		$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET attempts = %d, updated_at = %s WHERE id = %d AND state = %s AND attempts = %d", $attempt, current_time( 'mysql', true ), $row_id, self::STATE_PENDING, $attempt - 1 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( 1 !== $claimed ) {
			return;
		}

		$url     = self::endpoint();
		$api_key = self::api_key();
		if ( '' === $url || '' === $api_key ) {
			$this->logger->warning( 'Order webhook not sent: endpoint or API key not configured', [ 'event_id' => $event_id ] );
			$this->retry_or_fail( $row, $attempt, 0, '', 'not_configured: set the Merchant Center partner ID and the Google webhook API key' );
			return;
		}

		$body = self::payload_body( (string) $row['request_payload'] );
		if ( null === $body ) {
			$this->logger->error( 'Order webhook not sent: stored payload cannot be decrypted', [ 'event_id' => $event_id ] );
			$this->retry_or_fail( $row, $attempt, 0, '', 'payload_unreadable: the encryption key changed' );
			return;
		}
		$headers = [
			'Content-Type'      => 'application/json',
			'UCP-Agent'         => 'profile="' . home_url( '/.well-known/ucp' ) . '"',
			'Idempotency-Key'   => (string) $row['idempotency_key'],
			'Webhook-Id'        => $event_id,
			'Webhook-Timestamp' => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row['created_at'] . ' UTC' ) ),
		];
		$signed  = MessageSigner::sign( $this->auth, 'POST', $url, $headers, $body );
		if ( is_wp_error( $signed ) ) {
			$this->logger->error( 'Order webhook not sent: signing failed', [ 'event_id' => $event_id ] );
			$this->retry_or_fail( $row, $attempt, 0, '', 'signing_failed' );
			return;
		}
		// The API key is sent as a header (not in the URL) so it never lands in logs; it is not signed.
		$headers = $headers + $signed + [ 'X-Goog-Api-Key' => $api_key ];

		$response = wp_remote_post(
			$url,
			[
				'timeout' => self::TIMEOUT_SECONDS,
				'headers' => $headers,
				'body'    => $body,
			]
		);

		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$error    = is_wp_error( $response ) ? $response->get_error_code() : '';
		$response = is_wp_error( $response ) ? '' : PiiMasker::mask_string( substr( (string) wp_remote_retrieve_body( $response ), 0, 2000 ) );

		if ( $code >= 200 && $code < 300 ) {
			// Delivered: the exact bytes are no longer needed, keep only a masked copy for support.
			$this->save_result( $row_id, $attempt, $code, $response, '', self::STATE_DELIVERED, [ 'request_payload' => PiiMasker::mask_json( $body ) ] );
			$this->logger->info( 'Order webhook delivered', [ 'event_id' => $event_id, 'attempt' => $attempt ] );
			$this->release_next( $order_id, $row_id );
			return;
		}

		// Retry timeouts, 408, 429 and 5xx with backoff; other 4xx would fail again unchanged.
		if ( 0 === $code || 408 === $code || 429 === $code || $code >= 500 ) {
			$this->retry_or_fail( $row, $attempt, $code, $response, $error );
		} else {
			$this->save_result( $row_id, $attempt, $code, $response, $error, self::STATE_FAILED );
			$this->release_next( $order_id, $row_id );
		}
		$this->logger->warning( 'Order webhook failed', [ 'event_id' => $event_id, 'attempt' => $attempt, 'http_status' => $code ] );
	}

	/**
	 * After a failed attempt: schedule the next one, or give up once the retry window is over.
	 *
	 * @param array  $row      Log row.
	 * @param int    $attempt  Attempt that failed.
	 * @param int    $code     HTTP status (0 = no response or not sent).
	 * @param string $response Masked response body.
	 * @param string $error    Error code or message.
	 */
	private function retry_or_fail( array $row, int $attempt, int $code, string $response, string $error ): void {
		$deadline = self::deadline( $row );
		if ( time() >= $deadline ) {
			$this->save_result( (int) $row['id'], $attempt, $code, $response, $error, self::STATE_FAILED );
			$this->logger->error( 'Order webhook given up after the retry window', [ 'event_id' => $row['event_id'], 'attempts' => $attempt, 'hours' => self::retry_hours() ] );
			$this->release_next( (int) $row['wc_order_id'], (int) $row['id'] );
			return;
		}
		$this->save_result( (int) $row['id'], $attempt, $code, $response, $error, self::STATE_PENDING );
		$this->schedule( (int) $row['id'], $attempt + 1, min( time() + self::backoff( $attempt ), $deadline ) );
	}

	/**
	 * End of an event's retry window (queued time + retry_hours()).
	 *
	 * @param array $row Log row.
	 * @return int Unix time.
	 */
	private static function deadline( array $row ): int {
		return (int) strtotime( (string) $row['created_at'] . ' UTC' ) + self::retry_hours() * HOUR_IN_SECONDS;
	}

	/**
	 * Schedule an attempt and record when it is due (the sweep re-queues lost actions).
	 *
	 * @param int $row_id  Log row id.
	 * @param int $attempt Attempt number.
	 * @param int $when    Unix time.
	 */
	private function schedule( int $row_id, int $attempt, int $when ): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'cucp_webhook_logs', [ 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', $when ) ], [ 'id' => $row_id ], [ '%s' ], [ '%d' ] );
		$args = self::action_args( $row_id, $attempt );
		if ( function_exists( 'as_schedule_single_action' ) && ! as_has_scheduled_action( self::ACTION_HOOK, $args, 'cucp' ) ) {
			as_schedule_single_action( $when, self::ACTION_HOOK, $args, 'cucp' );
		}
	}

	/**
	 * Send the next pending event of an order now (it was waiting for the one that just finished).
	 *
	 * @param int $order_id Order id.
	 * @param int $after_id Log row that just finished.
	 */
	private function release_next( int $order_id, int $after_id ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'cucp_webhook_logs';
		$next  = $wpdb->get_row( $wpdb->prepare( "SELECT id, attempts FROM {$table} WHERE wc_order_id = %d AND id > %d AND state = %s ORDER BY id LIMIT 1", $order_id, $after_id, self::STATE_PENDING ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( is_array( $next ) ) {
			$this->schedule( (int) $next['id'], (int) $next['attempts'] + 1, time() );
		}
	}

	/**
	 * Reopen a failed event for one more attempt (admin "Retry now").
	 *
	 * @param int|string $ref Log row id, or an event id.
	 * @return bool False when the event is unknown or already delivered.
	 */
	public function retry_now( int|string $ref ): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'cucp_webhook_logs';
		$row   = self::find_row( $ref );
		if ( null === $row || self::STATE_DELIVERED === (string) $row['state'] ) {
			return false;
		}
		$wpdb->update( $table, [ 'state' => self::STATE_PENDING ], [ 'id' => (int) $row['id'] ], [ '%s' ], [ '%d' ] );
		$this->schedule( (int) $row['id'], (int) $row['attempts'] + 1, time() );
		return true;
	}

	/**
	 * Re-queue pending events whose scheduled action was lost (runs with the 5-minute sweep).
	 *
	 * @return int Events re-queued.
	 */
	public function sweep(): int {
		global $wpdb;
		$table = $wpdb->prefix . 'cucp_webhook_logs';
		$due   = gmdate( 'Y-m-d H:i:s', time() - self::LOST_AFTER );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, attempts FROM {$table} WHERE state = %s AND ( next_attempt_at IS NULL OR next_attempt_at < %s ) ORDER BY id LIMIT 100", self::STATE_PENDING, $due ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $rows as $row ) {
			$this->schedule( (int) $row['id'], (int) $row['attempts'] + 1, time() );
		}
		return count( $rows );
	}

	/**
	 * Action callback for the sweep (actions return nothing).
	 */
	public function run_sweep(): void {
		$this->sweep();
	}

	/**
	 * Events that need attention: failed in the last ALERT_DAYS days, and pending events that
	 * have already failed at least once.
	 *
	 * @return array{failed: int, retrying: int}
	 */
	public static function delivery_problems(): array {
		global $wpdb;
		$table = $wpdb->prefix . 'cucp_webhook_logs';
		$since = gmdate( 'Y-m-d H:i:s', time() - self::ALERT_DAYS * DAY_IN_SECONDS );
		return [
			'failed'   => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE state = %s AND updated_at >= %s", self::STATE_FAILED, $since ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'retrying' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE state = %s AND attempts > 0", self::STATE_PENDING ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		];
	}

	/**
	 * Plain JSON body of a stored payload: decrypted while pending, masked after delivery.
	 *
	 * @param string $stored Stored request_payload.
	 * @return string|null Null when it is encrypted with a key that no longer matches.
	 */
	public static function payload_body( string $stored ): ?string {
		if ( '' === $stored || '{' === $stored[0] || '[' === $stored[0] ) {
			return $stored;
		}
		return Secrets::decrypt( $stored );
	}

	/**
	 * Masked payload for display in the admin.
	 *
	 * @param string $stored Stored request_payload.
	 * @return string
	 */
	public static function payload_for_display( string $stored ): string {
		$body = self::payload_body( $stored );
		return null === $body ? '' : PiiMasker::mask_json( $body );
	}

	/**
	 * Store the outcome of a delivery attempt.
	 *
	 * @param int    $row_id   Log row id.
	 * @param int    $attempt  Attempt number.
	 * @param int    $code     HTTP status (0 = no response).
	 * @param string $response Response body (truncated).
	 * @param string $error    Error code.
	 * @param string $state    New delivery state.
	 * @param array  $extra    Other string columns to set.
	 */
	private function save_result( int $row_id, int $attempt, int $code, string $response, string $error, string $state, array $extra = [] ): void {
		global $wpdb;
		$data = [
			'http_status'   => $code,
			'attempts'      => $attempt,
			'response_body' => $response,
			'error_message' => $error,
			'state'         => $state,
			'updated_at'    => current_time( 'mysql', true ),
		] + $extra;
		$wpdb->update(
			$wpdb->prefix . 'cucp_webhook_logs',
			$data,
			[ 'id' => $row_id ],
			array_merge( [ '%d', '%d' ], array_fill( 0, count( $data ) - 2, '%s' ) ),
			[ '%d' ]
		);
	}
}
