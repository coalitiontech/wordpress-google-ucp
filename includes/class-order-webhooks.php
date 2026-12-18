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

	public const ACTION_HOOK          = 'cucp_dispatch_order_webhook';
	public const DEFAULT_URL          = 'https://shoppingdataintegration.googleapis.com/v1/webhooks/partners/{partner_id}/events/order';
	public const DEFAULT_MAX_ATTEMPTS = 5;
	public const TIMEOUT_SECONDS      = 10;
	public const CREATED_SENT_META    = '_cucp_webhook_created_sent';

	/**
	 * Events Google requires (order created, shipped, delivered): always sent while the order
	 * capability is on. https://developers.google.com/merchant/ucp/guides/overview/order-lifecycle
	 */
	public const MANDATORY_EVENTS = [ 'order_created', 'shipped', 'delivered' ];

	/**
	 * Recommended or optional events, each with its own switch (Webhooks tab).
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

		add_action( self::ACTION_HOOK, [ $this, 'execute_webhook_dispatch' ], 10, 2 );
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
			$this->record_fulfillment( $order, 'shipped', self::tracking_from_meta( $order ) );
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
			$this->record_fulfillment( $order, 'shipped', self::tracking_from_meta( $order ) );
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
	 * Append a fulfillment event and queue the webhook.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $type   Event type.
	 * @param array     $fields Tracking fields.
	 */
	private function record_fulfillment( \WC_Order $order, string $type, array $fields = [] ): void {
		if ( 'shipped' === $type && ( empty( $fields['tracking_number'] ) || empty( $fields['tracking_url'] ) ) ) {
			// Google requires tracking_number and tracking_url on shipped events.
			$this->logger->warning( 'Shipped event without tracking number/URL; Google may reject it', [ 'order_id' => $order->get_id() ] );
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
	 * Tracking from WooCommerce Shipment Tracking (first item), if that plugin is used.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	private static function tracking_from_meta( \WC_Order $order ): array {
		$items = $order->get_meta( '_wc_shipment_tracking_items' );
		$first = is_array( $items ) && isset( $items[0] ) && is_array( $items[0] ) ? $items[0] : [];
		$tracking = [
			'tracking_number' => (string) ( $first['tracking_number'] ?? '' ),
			'tracking_url'    => (string) ( $first['custom_tracking_link'] ?? '' ),
			'carrier'         => (string) ( $first['tracking_provider'] ?? $first['custom_tracking_provider'] ?? '' ),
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
	 * Freeze the order snapshot and queue its delivery.
	 *
	 * @param \WC_Order $order      Order.
	 * @param string    $webhook_id Webhook-Id (the event or adjustment id).
	 * @param string    $event_type Label for the delivery log.
	 */
	public function enqueue( \WC_Order $order, string $webhook_id, string $event_type ): void {
		global $wpdb;

		$table = $wpdb->prefix . 'cucp_webhook_logs';
		$now   = current_time( 'mysql', true );
		$wpdb->insert(
			$table,
			[
				'event_id'        => $webhook_id,
				'idempotency_key' => 'cucp-' . $webhook_id,
				'event_type'      => $event_type,
				'wc_order_id'     => $order->get_id(),
				'http_status'     => 0,
				'attempts'        => 0,
				// Encrypted at rest until delivered (it carries buyer PII); retries send the exact bytes.
				'request_payload' => Secrets::encrypt( (string) wp_json_encode( OrderEntity::build( $order ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ),
				'created_at'      => $now,
				'updated_at'      => $now,
			],
			[ '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s' ]
		);

		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time(), self::ACTION_HOOK, [ 'event_id' => $webhook_id, 'attempt' => 1 ], 'cucp' );
		}
		$this->logger->info( 'Order webhook queued', [ 'event_id' => $webhook_id, 'type' => $event_type, 'order_id' => $order->get_id() ] );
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
	 * Maximum delivery attempts (setting webhook_max_attempts, 1..10).
	 *
	 * @return int
	 */
	public static function max_attempts(): int {
		$settings = Options::all();
		$value    = (int) ( $settings['webhook_max_attempts'] ?? self::DEFAULT_MAX_ATTEMPTS );
		return max( 1, min( 10, $value ) );
	}

	/**
	 * Deliver one queued event (Action Scheduler callback; also the admin "Retry now").
	 *
	 * @param string $event_id Webhook-Id.
	 * @param int    $attempt  Attempt number.
	 */
	public function execute_webhook_dispatch( string $event_id, int $attempt = 1 ): void {
		global $wpdb;

		$table = $wpdb->prefix . 'cucp_webhook_logs';
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE event_id = %s ORDER BY id DESC LIMIT 1", $event_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! is_array( $row ) ) {
			$this->logger->error( 'Webhook log entry not found', [ 'event_id' => $event_id ] );
			return;
		}
		if ( (int) $row['http_status'] >= 200 && (int) $row['http_status'] < 300 ) {
			return; // Already delivered.
		}

		$url     = self::endpoint();
		$api_key = self::api_key();
		if ( '' === $url || '' === $api_key ) {
			$this->save_result( (int) $row['id'], $attempt, 0, '', 'not_configured: set the Merchant Center partner ID and the Google webhook API key' );
			$this->logger->warning( 'Order webhook not sent: endpoint or API key not configured', [ 'event_id' => $event_id ] );
			return;
		}

		$body = self::payload_body( (string) $row['request_payload'] );
		if ( null === $body ) {
			$this->save_result( (int) $row['id'], $attempt, 0, '', 'payload_unreadable: the encryption key changed' );
			$this->logger->error( 'Order webhook not sent: stored payload cannot be decrypted', [ 'event_id' => $event_id ] );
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
			$this->save_result( (int) $row['id'], $attempt, 0, '', 'signing_failed' );
			$this->logger->error( 'Order webhook not sent: signing failed', [ 'event_id' => $event_id ] );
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

		$code  = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$error = is_wp_error( $response ) ? $response->get_error_code() : '';
		$this->save_result( (int) $row['id'], $attempt, $code, is_wp_error( $response ) ? '' : PiiMasker::mask_string( substr( (string) wp_remote_retrieve_body( $response ), 0, 2000 ) ), $error );

		if ( $code >= 200 && $code < 300 ) {
			// Delivered: the exact bytes are no longer needed, keep only a masked copy for support.
			$wpdb->update( $table, [ 'request_payload' => PiiMasker::mask_json( $body ) ], [ 'id' => (int) $row['id'] ], [ '%s' ], [ '%d' ] );
			$this->logger->info( 'Order webhook delivered', [ 'event_id' => $event_id, 'attempt' => $attempt ] );
			return;
		}

		// Retry timeouts, 429 and 5xx with exponential backoff; never retry other 4xx unchanged.
		$retryable = 0 === $code || 429 === $code || $code >= 500;
		if ( $retryable && $attempt < self::max_attempts() && function_exists( 'as_schedule_single_action' ) ) {
			$delay = 30 * ( 2 ** ( $attempt - 1 ) );
			as_schedule_single_action( time() + $delay, self::ACTION_HOOK, [ 'event_id' => $event_id, 'attempt' => $attempt + 1 ], 'cucp' );
		}
		$this->logger->warning( 'Order webhook failed', [ 'event_id' => $event_id, 'attempt' => $attempt, 'http_status' => $code, 'will_retry' => $retryable && $attempt < self::max_attempts() ] );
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
	 */
	private function save_result( int $row_id, int $attempt, int $code, string $response, string $error ): void {
		global $wpdb;
		$wpdb->update(
			$wpdb->prefix . 'cucp_webhook_logs',
			[
				'http_status'   => $code,
				'attempts'      => $attempt,
				'response_body' => $response,
				'error_message' => $error,
				'updated_at'    => current_time( 'mysql', true ),
			],
			[ 'id' => $row_id ],
			[ '%d', '%d', '%s', '%s', '%s' ],
			[ '%d' ]
		);
	}
}
