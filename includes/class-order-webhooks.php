<?php
/**
 * Outbound Post-Purchase Order Lifecycle Webhooks via Action Scheduler.
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

class OrderWebhooks {

	public const ACTION_HOOK = 'cucp_dispatch_order_webhook';
	public const MAX_ATTEMPTS = 5;

	private Logger $logger;
	private Auth $auth;

	/**
	 * Constructor.
	 *
	 * @param Logger $logger
	 * @param Auth   $auth
	 */
	public function __construct( Logger $logger, Auth $auth ) {
		$this->logger = $logger;
		$this->auth   = $auth;

		// Order lifecycle hooks.
		add_action( 'woocommerce_order_status_processing', [ $this, 'on_order_created' ], 10, 2 );
		add_action( 'woocommerce_order_status_completed', [ $this, 'on_order_completed' ], 10, 2 );
		add_action( 'woocommerce_order_status_cancelled', [ $this, 'on_order_cancelled' ], 10, 2 );
		add_action( 'woocommerce_order_status_refunded', [ $this, 'on_order_refunded' ], 10, 2 );
		add_action( 'woocommerce_order_partially_refunded', [ $this, 'on_order_partially_refunded' ], 10, 2 );

		// Return and dispute hooks.
		add_action( 'cucp_order_returned', [ $this, 'on_order_returned' ], 10, 2 );
		add_action( 'cucp_order_disputed', [ $this, 'on_order_disputed' ], 10, 2 );
		add_action( 'woocommerce_order_status_disputed', [ $this, 'on_order_disputed_status' ], 10, 2 );

		// WooCommerce Shipment Tracking integration hook.
		add_action( 'woocommerce_order_tracking_saved', [ $this, 'on_tracking_saved' ], 10, 2 );

		// Action Scheduler worker hook.
		add_action( self::ACTION_HOOK, [ $this, 'execute_webhook_dispatch' ], 10, 2 );
	}

	/**
	 * Verify if an order originated via Google UCP.
	 *
	 * @param \WC_Order $order
	 * @return bool
	 */
	public function is_ucp_order( \WC_Order $order ): bool {
		$session_id = $order->get_meta( '_cucp_session_id' );
		return ! empty( $session_id );
	}

	/**
	 * Hook: Order transitions to processing (Order Created).
	 */
	public function on_order_created( int $order_id, ?\WC_Order $order = null ): void {
		$order = $order ?: wc_get_order( $order_id );
		if ( ! $order || ! $this->is_ucp_order( $order ) ) {
			return;
		}

		$this->enqueue_order_event( $order, 'ORDER_CREATED', [
			'status' => 'PROCESSING',
		] );
	}

	/**
	 * Hook: Order completed / delivered.
	 */
	public function on_order_completed( int $order_id, ?\WC_Order $order = null ): void {
		$order = $order ?: wc_get_order( $order_id );
		if ( ! $order || ! $this->is_ucp_order( $order ) ) {
			return;
		}

		$this->enqueue_order_event( $order, 'ORDER_DELIVERED', [
			'status' => 'DELIVERED',
		] );
	}

	/**
	 * Hook: Order cancelled.
	 */
	public function on_order_cancelled( int $order_id, ?\WC_Order $order = null ): void {
		$order = $order ?: wc_get_order( $order_id );
		if ( ! $order || ! $this->is_ucp_order( $order ) ) {
			return;
		}

		$this->enqueue_order_event( $order, 'ORDER_ADJUSTMENT', [
			'adjustment_type' => 'CANCELLATION',
			'reason'          => 'CUSTOMER_OR_MERCHANT_CANCELLED',
		] );
	}

	/**
	 * Hook: Order refunded.
	 */
	public function on_order_refunded( int $order_id, ?\WC_Order $order = null ): void {
		$order = $order ?: wc_get_order( $order_id );
		if ( ! $order || ! $this->is_ucp_order( $order ) ) {
			return;
		}

		$this->enqueue_order_event( $order, 'ORDER_ADJUSTMENT', [
			'adjustment_type' => 'REFUND',
			'refund_amount'   => (float) $order->get_total_refunded(),
		] );
	}

	/**
	 * Hook: Order partially refunded.
	 */
	public function on_order_partially_refunded( int $order_id, int $refund_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $this->is_ucp_order( $order ) ) {
			return;
		}

		$refund = wc_get_order( $refund_id );
		$this->enqueue_order_event( $order, 'ORDER_ADJUSTMENT', [
			'adjustment_type' => 'PARTIAL_REFUND',
			'refund_amount'   => $refund ? (float) $refund->get_amount() : 0.0,
		] );
	}

	/**
	 * Hook: Order item(s) returned.
	 *
	 * @param int   $order_id
	 * @param array $details
	 */
	public function on_order_returned( int $order_id, array $details = [] ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $this->is_ucp_order( $order ) ) {
			return;
		}

		$this->enqueue_order_event( $order, 'ORDER_ADJUSTMENT', array_merge( [
			'adjustment_type' => 'RETURN',
			'return_id'       => $details['return_id'] ?? ('ret_' . bin2hex( random_bytes( 6 ) )),
		], $details ) );
	}

	/**
	 * Hook: Order dispute / chargeback opened.
	 *
	 * @param int   $order_id
	 * @param array $details
	 */
	public function on_order_disputed( int $order_id, array $details = [] ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $this->is_ucp_order( $order ) ) {
			return;
		}

		$this->enqueue_order_event( $order, 'ORDER_ADJUSTMENT', array_merge( [
			'adjustment_type' => 'DISPUTE',
			'dispute_id'      => $details['dispute_id'] ?? ('disp_' . bin2hex( random_bytes( 6 ) )),
			'reason'          => $details['reason'] ?? 'CHARGEBACK_OR_INQUIRY',
		], $details ) );
	}

	/**
	 * Hook: Order status changed to disputed.
	 */
	public function on_order_disputed_status( int $order_id, ?\WC_Order $order = null ): void {
		$order = $order ?: wc_get_order( $order_id );
		if ( ! $order || ! $this->is_ucp_order( $order ) ) {
			return;
		}

		$this->on_order_disputed( $order_id, [ 'reason' => 'ORDER_STATUS_DISPUTED' ] );
	}

	/**
	 * Hook: Shipment Tracking added.
	 */
	public function on_tracking_saved( int $order_id, $tracking_items ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $this->is_ucp_order( $order ) ) {
			return;
		}

		$tracking_info = [];
		if ( is_array( $tracking_items ) && ! empty( $tracking_items[0] ) ) {
			$first = $tracking_items[0];
			$tracking_info = [
				'tracking_number' => $first['tracking_number'] ?? '',
				'tracking_url'    => $first['formatted_tracking_link'] ?? $first['custom_tracking_url'] ?? '',
				'carrier'         => $first['tracking_provider'] ?? '',
			];
		}

		$this->enqueue_order_event( $order, 'ORDER_SHIPPED', [
			'fulfillment' => $tracking_info,
		] );
	}

	/**
	 * Build standardized UCP event payload.
	 *
	 * @param \WC_Order $order
	 * @param string    $event_type
	 * @param array     $extra_data
	 * @return array
	 */
	public function build_event_payload( \WC_Order $order, string $event_type, array $extra_data = [] ): array {
		$settings = get_option( 'cucp_settings', [] );
		$partner_id = $settings['partner_id'] ?? '';
		$include_tax = wc_prices_include_tax();

		$payload = [
			'event_id'     => 'evt_' . bin2hex( random_bytes( 12 ) ),
			'event_type'   => $event_type,
			'timestamp'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'partner_id'   => $partner_id,
			'session_id'   => $order->get_meta( '_cucp_session_id' ),
			'order'        => [
				'id'            => (string) $order->get_id(),
				'number'        => $order->get_order_number(),
				'status'        => strtoupper( $order->get_status() ),
				'currency'      => $order->get_currency(),
				'tax_inclusive' => $include_tax,
				'totals'        => [
					'subtotal'       => (float) $order->get_subtotal(),
					'discount_total' => (float) $order->get_discount_total(),
					'shipping_total' => (float) $order->get_shipping_total(),
					'tax_total'      => (float) $order->get_total_tax(),
					'total'          => (float) $order->get_total(),
				],
			],
		];

		if ( ! empty( $extra_data ) ) {
			$payload['details'] = $extra_data;
		}

		return $payload;
	}

	/**
	 * Enqueue outbound webhook dispatch via Action Scheduler.
	 *
	 * @param \WC_Order $order
	 * @param string    $event_type
	 * @param array     $extra_data
	 */
	public function enqueue_order_event( \WC_Order $order, string $event_type, array $extra_data = [] ): void {
		global $wpdb;

		$payload = $this->build_event_payload( $order, $event_type, $extra_data );
		$event_id = $payload['event_id'];
		$idempotency_key = sprintf( 'cucp_%s_%s_%s', $order->get_id(), strtolower( $event_type ), substr( md5( $event_id ), 0, 8 ) );

		// Insert initial record in cucp_webhook_logs.
		$now = current_time( 'mysql' );
		$table_logs = $wpdb->prefix . 'cucp_webhook_logs';

		$wpdb->insert(
			$table_logs,
			[
				'event_id'        => $event_id,
				'idempotency_key' => $idempotency_key,
				'event_type'      => $event_type,
				'wc_order_id'     => $order->get_id(),
				'http_status'     => 0,
				'attempts'        => 0,
				'request_payload' => wp_json_encode( $payload ),
				'response_body'   => null,
				'created_at'      => $now,
				'updated_at'      => $now,
			],
			[ '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s' ]
		);

		// Schedule async task via Action Scheduler.
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action(
				time(),
				self::ACTION_HOOK,
				[
					'event_id' => $event_id,
					'attempt'  => 1,
				]
			);
			$this->logger->info( 'Scheduled UCP webhook dispatch', [ 'event_id' => $event_id, 'type' => $event_type ] );
		} else {
			// Fallback direct dispatch if Action Scheduler is not loaded.
			$this->execute_webhook_dispatch( $event_id, 1 );
		}
	}

	/**
	 * Execute webhook dispatch (invoked by Action Scheduler).
	 *
	 * @param string $event_id
	 * @param int    $attempt
	 */
	public function execute_webhook_dispatch( string $event_id, int $attempt = 1 ): void {
		global $wpdb;

		$table_logs = $wpdb->prefix . 'cucp_webhook_logs';
		$log_entry = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table_logs} WHERE event_id = %s", $event_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		if ( ! $log_entry ) {
			$this->logger->error( 'Webhook log entry not found for dispatch', [ 'event_id' => $event_id ] );
			return;
		}

		$payload_json = $log_entry['request_payload'];
		$settings = get_option( 'cucp_settings', [] );
		$partner_id = $settings['partner_id'] ?? 'default';

		// Target URL according to specification.
		$is_sandbox = ( $settings['environment'] ?? 'sandbox' ) === 'sandbox';
		$base_host = $is_sandbox ? 'https://sandbox.google.com' : 'https://commerce.googleapis.com';
		$target_url = apply_filters(
			'cucp_order_webhook_url',
			sprintf( '%s/webhooks/partners/%s/events/order', $base_host, rawurlencode( $partner_id ) ),
			$partner_id,
			$is_sandbox
		);

		// Cryptographic signature with Auth JWK.
		$signature = $this->auth->sign_payload( $payload_json );
		$kid = $this->auth->get_kid();

		$headers = [
			'Content-Type'    => 'application/json; charset=utf-8',
			'Idempotency-Key' => $log_entry['idempotency_key'],
			'X-UCP-Signature' => sprintf( 'kid="%s",sig="%s"', $kid, $signature ),
		];

		// Dispatch request with 10s timeout.
		$response = wp_remote_post( $target_url, [
			'timeout' => 10,
			'headers' => $headers,
			'body'    => $payload_json,
		] );

		$now = current_time( 'mysql' );
		$http_code = 0;
		$response_body = '';
		$error_message = '';
		$is_success = false;

		if ( is_wp_error( $response ) ) {
			$error_message = $response->get_error_message();
			$this->logger->warning( 'Webhook HTTP request failed', [ 'event_id' => $event_id, 'error' => $error_message ] );
		} else {
			$http_code     = (int) wp_remote_retrieve_response_code( $response );
			$response_body = wp_remote_retrieve_body( $response );
			$is_success    = ( $http_code >= 200 && $http_code < 300 );
		}

		// Update database log.
		$wpdb->update(
			$table_logs,
			[
				'http_status'   => $http_code,
				'attempts'      => $attempt,
				'response_body' => $response_body,
				'error_message' => $error_message,
				'updated_at'    => $now,
			],
			[ 'event_id' => $event_id ],
			[ '%d', '%d', '%s', '%s', '%s' ],
			[ '%s' ]
		);

		// Handle Retries with Exponential Backoff on 5xx or timeouts.
		if ( ! $is_success && ( $http_code >= 500 || 0 === $http_code ) && $attempt < self::MAX_ATTEMPTS ) {
			$next_attempt = $attempt + 1;
			// Exponential backoff: 30s, 60s, 120s, 240s...
			$delay_seconds = 30 * ( 2 ** ( $attempt - 1 ) );

			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action(
					time() + $delay_seconds,
					self::ACTION_HOOK,
					[
						'event_id' => $event_id,
						'attempt'  => $next_attempt,
					]
				);
				$this->logger->info( sprintf( 'Scheduled retry #%d for webhook event %s in %d seconds', $next_attempt, $event_id, $delay_seconds ) );
			}
		}
	}
}
