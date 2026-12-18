<?php
/**
 * WordPress personal data exporter and eraser (Tools > Export / Erase Personal Data).
 *
 * Covers what this plugin stores itself: checkout sessions (buyer name, email, phone and
 * addresses, encrypted at rest and found by a keyed email hash) and the order webhook payloads
 * kept for support. Orders are covered by WooCommerce's own exporter and eraser.
 * https://developer.wordpress.org/plugins/privacy/
 *
 * @package Coalition\GoogleUCP
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Privacy tools integration.
 */
final class Privacy {

	public const EXPORTER_ID = 'coalition-google-ucp-sessions';
	public const ERASER_ID   = 'coalition-google-ucp';
	public const PAGE_SIZE   = 50;

	/**
	 * Register the exporter, the eraser and the privacy policy text.
	 */
	public function __construct() {
		add_filter( 'wp_privacy_personal_data_exporters', [ $this, 'register_exporter' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ $this, 'register_eraser' ] );
		add_action( 'admin_init', [ $this, 'add_policy_content' ] );
	}

	/**
	 * Add the exporter.
	 *
	 * @param mixed $exporters Exporters.
	 * @return array
	 */
	public function register_exporter( $exporters ): array {
		$exporters                      = is_array( $exporters ) ? $exporters : [];
		$exporters[ self::EXPORTER_ID ] = [
			'exporter_friendly_name' => __( 'Google UCP checkout sessions', 'coalition-google-ucp' ),
			'callback'               => [ $this, 'export' ],
		];
		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @param mixed $erasers Erasers.
	 * @return array
	 */
	public function register_eraser( $erasers ): array {
		$erasers                    = is_array( $erasers ) ? $erasers : [];
		$erasers[ self::ERASER_ID ] = [
			'eraser_friendly_name' => __( 'Google UCP checkout sessions and webhook logs', 'coalition-google-ucp' ),
			'callback'             => [ $this, 'erase' ],
		];
		return $erasers;
	}

	/**
	 * Suggested privacy policy text (Settings > Privacy).
	 */
	public function add_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			__( 'Google UCP for WooCommerce', 'coalition-google-ucp' ),
			wp_kses_post( wpautop( __( 'When you buy through Google (AI Mode, Gemini), Google sends us your name, email address, phone number and addresses to create a checkout. We store them encrypted while the checkout is open and delete them with our data retention schedule. After you order, we send order status updates to Google so it can show them to you.', 'coalition-google-ucp' ) ) )
		);
	}

	/**
	 * Session rows of an email address.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page (1-based).
	 * @return array<int, array<string, mixed>>
	 */
	private static function sessions( string $email, int $page ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'cucp_sessions';
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT session_id, status, payload, wc_order_id, created_at FROM {$table} WHERE email_hash = %s ORDER BY id LIMIT %d OFFSET %d", SessionManager::hash_email( $email ), self::PAGE_SIZE, max( 0, $page - 1 ) * self::PAGE_SIZE ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
	}

	/**
	 * Exporter callback.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page.
	 * @return array{data: array, done: bool}
	 */
	public function export( $email, $page = 1 ): array {
		$rows = self::sessions( (string) $email, (int) $page );
		$data = [];
		foreach ( $rows as $row ) {
			$session = SessionManager::decode_payload( (string) $row['payload'] ) ?? [];
			$buyer   = (array) ( $session['buyer'] ?? [] );
			$fields  = [
				__( 'Checkout session', 'coalition-google-ucp' ) => (string) $row['session_id'],
				__( 'Status', 'coalition-google-ucp' )           => (string) $row['status'],
				__( 'Created (UTC)', 'coalition-google-ucp' )    => (string) $row['created_at'],
				__( 'Order', 'coalition-google-ucp' )            => (string) ( $row['wc_order_id'] ?? '' ),
				__( 'Email', 'coalition-google-ucp' )            => (string) ( $buyer['email'] ?? '' ),
				__( 'First name', 'coalition-google-ucp' )       => (string) ( $buyer['first_name'] ?? '' ),
				__( 'Last name', 'coalition-google-ucp' )        => (string) ( $buyer['last_name'] ?? '' ),
				__( 'Phone', 'coalition-google-ucp' )            => (string) ( $buyer['phone_number'] ?? '' ),
				__( 'Shipping address', 'coalition-google-ucp' ) => self::address_text( $session['destination'] ?? null ),
			];
			$item    = [];
			foreach ( $fields as $name => $value ) {
				if ( '' !== $value ) {
					$item[] = [
						'name'  => $name,
						'value' => $value,
					];
				}
			}
			$data[] = [
				'group_id'    => 'cucp-checkout-sessions',
				'group_label' => __( 'Google UCP checkout sessions', 'coalition-google-ucp' ),
				'item_id'     => 'cucp-session-' . $row['session_id'],
				'data'        => $item,
			];
		}
		return [
			'data' => $data,
			'done' => count( $rows ) < self::PAGE_SIZE,
		];
	}

	/**
	 * One-line address.
	 *
	 * @param mixed $address Address array.
	 * @return string
	 */
	private static function address_text( $address ): string {
		if ( ! is_array( $address ) ) {
			return '';
		}
		$parts = [];
		foreach ( [ 'street_address', 'extended_address', 'address_locality', 'address_region', 'postal_code', 'address_country' ] as $key ) {
			if ( ! empty( $address[ $key ] ) && is_scalar( $address[ $key ] ) ) {
				$parts[] = (string) $address[ $key ];
			}
		}
		return implode( ', ', $parts );
	}

	/**
	 * Eraser callback: deletes the person's checkout sessions (a session being completed is kept
	 * until it finishes) and masks the stored webhook payloads of their orders (an event still
	 * waiting to be delivered to Google is kept until it is sent).
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public function erase( $email, $page = 1 ): array {
		global $wpdb;
		$email    = (string) $email;
		$removed  = false;
		$retained = false;
		$messages = [];

		// Erased rows no longer match, so every call reads the first page whatever $page says.
		unset( $page );
		$rows    = self::sessions( $email, 1 );
		$deleted = 0;
		foreach ( $rows as $row ) {
			if ( SessionManager::STATUS_COMPLETE_IN_PROGRESS === $row['status'] ) {
				$retained   = true;
				$messages[] = __( 'A Google UCP checkout being completed was kept; erase again once it is finished.', 'coalition-google-ucp' );
				continue;
			}
			$deleted += (int) $wpdb->delete( $wpdb->prefix . 'cucp_sessions', [ 'session_id' => $row['session_id'] ], [ '%s' ] );
		}
		$removed = $deleted > 0;
		if ( count( $rows ) >= self::PAGE_SIZE && $deleted > 0 ) {
			return [
				'items_removed'  => $removed,
				'items_retained' => $retained,
				'messages'       => array_values( array_unique( $messages ) ),
				'done'           => false,
			];
		}

		// Webhook payloads of the person's orders.
		$order_ids = function_exists( 'wc_get_orders' ) ? (array) wc_get_orders(
			[
				'billing_email' => $email,
				'limit'         => -1,
				'return'        => 'ids',
				'type'          => 'shop_order',
			]
		) : [];
		$table     = $wpdb->prefix . 'cucp_webhook_logs';
		foreach ( $order_ids as $order_id ) {
			$logs = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, state, request_payload FROM {$table} WHERE wc_order_id = %d", (int) $order_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $logs as $log ) {
				if ( OrderWebhooks::STATE_PENDING === $log['state'] ) {
					$retained   = true;
					$messages[] = __( 'An order update still waiting to be sent to Google was kept until it is delivered.', 'coalition-google-ucp' );
					continue;
				}
				$masked = OrderWebhooks::payload_for_display( (string) $log['request_payload'] );
				if ( $masked !== (string) $log['request_payload'] ) {
					$wpdb->update( $table, [ 'request_payload' => $masked ], [ 'id' => (int) $log['id'] ], [ '%s' ], [ '%d' ] );
					$removed = true;
				}
			}
		}

		return [
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => array_values( array_unique( $messages ) ),
			'done'           => true,
		];
	}
}
