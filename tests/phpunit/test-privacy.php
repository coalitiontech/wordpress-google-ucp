<?php
/**
 * Step 12: PII masking in logs and webhook payloads, data retention, uninstall cleanup.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Logger;
use Coalition\GoogleUCP\OrderWebhooks;
use Coalition\GoogleUCP\PiiMasker;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\Retention;
use Coalition\GoogleUCP\Secrets;

/**
 * Collects log lines instead of writing them.
 */
class Cucp_Capture_Log_Handler implements WC_Log_Handler_Interface {

	/**
	 * Captured messages.
	 *
	 * @var string[]
	 */
	public array $messages = [];

	/**
	 * Capture.
	 *
	 * @param int    $timestamp Timestamp.
	 * @param string $level     Level.
	 * @param string $message   Message.
	 * @param array  $context   Context.
	 * @return bool
	 */
	public function handle( $timestamp, $level, $message, $context ) {
		$this->messages[] = $message;
		return true;
	}
}

class Test_Privacy extends Cucp_Test_Case {

	private const EMAIL = 'jane.doe@example.org';

	public function test_mask_array_masks_buyer_fields_at_any_depth_and_keeps_ids(): void {
		$masked = PiiMasker::mask_array(
			[
				'id'         => 'chk_123',
				'buyer'      => [
					'email'        => self::EMAIL,
					'first_name'   => 'Jane',
					'last_name'    => 'Doe',
					'phone_number' => '+1 555 010 9999',
				],
				'fulfillment' => [
					'destination' => [
						'street_address' => '1 Main St',
						'postal_code'    => '94043',
						'address_country' => 'US',
					],
				],
				'line_items' => [ [ 'item' => [ 'id' => '42', 'title' => 'Mug' ], 'quantity' => 2 ] ],
				'payment'    => [ 'credential' => [ 'token' => 'tok_visa' ] ],
				'totals'     => [ [ 'type' => 'total', 'amount' => 2500 ] ],
				'created'    => '2026-12-18T10:00:00Z',
			]
		);

		$this->assertSame( 'chk_123', $masked['id'] );
		$this->assertSame( 'j***@e***.org', $masked['buyer']['email'] );
		$this->assertSame( PiiMasker::REDACTED, $masked['buyer']['first_name'] );
		$this->assertSame( PiiMasker::REDACTED, $masked['buyer']['phone_number'] );
		$this->assertSame( PiiMasker::REDACTED, $masked['fulfillment']['destination']['street_address'] );
		$this->assertSame( PiiMasker::REDACTED, $masked['fulfillment']['destination']['postal_code'] );
		$this->assertSame( 'US', $masked['fulfillment']['destination']['address_country'] );
		$this->assertSame( 'Mug', $masked['line_items'][0]['item']['title'] );
		$this->assertSame( 2, $masked['line_items'][0]['quantity'] );
		$this->assertSame( PiiMasker::REDACTED, $masked['payment']['credential'] );
		$this->assertSame( 2500, $masked['totals'][0]['amount'] );
		$this->assertSame( '2026-12-18T10:00:00Z', $masked['created'] );
	}

	public function test_mask_string_masks_free_text_pii_but_not_ids_dates_or_amounts(): void {
		$text = 'Mail ' . self::EMAIL . ' card 4242 4242 4242 4242 phone +44 20 7946 0958 '
			. 'key sk_test_abcdefghijklmnop url /checkout/order-received/7/?key=wc_order_AbC123 '
			. 'order 12345678 amount 1999 at 2026-12-18 10:00:00 id 1734500000000';
		$out  = PiiMasker::mask_string( $text );

		$this->assertStringNotContainsString( self::EMAIL, $out );
		$this->assertStringContainsString( 'j***@e***.org', $out );
		$this->assertStringContainsString( '[card]', $out );
		$this->assertStringContainsString( '[phone]', $out );
		$this->assertStringContainsString( 'sk_test_[redacted]', $out );
		$this->assertStringContainsString( 'key=wc_order_[redacted]', $out );
		$this->assertStringContainsString( 'order 12345678', $out );
		$this->assertStringContainsString( 'amount 1999', $out );
		$this->assertStringContainsString( '2026-12-18 10:00:00', $out );
		$this->assertStringContainsString( '1734500000000', $out, 'A 13-digit id that fails Luhn is not a card.' );
	}

	public function test_logger_writes_masked_entries(): void {
		$handler = new Cucp_Capture_Log_Handler();
		$logger  = new Logger();
		$prop    = new ReflectionProperty( Logger::class, 'wc_logger' );
		$prop->setValue( $logger, new WC_Logger( [ $handler ] ) );

		$logger->error(
			'Order creation failed for ' . self::EMAIL,
			[
				'buyer' => [ 'email' => self::EMAIL, 'first_name' => 'Jane' ],
				'token' => 'tok_visa',
			]
		);

		$this->assertCount( 1, $handler->messages );
		$line = $handler->messages[0];
		$this->assertStringNotContainsString( self::EMAIL, $line );
		$this->assertStringNotContainsString( 'Jane', $line );
		$this->assertStringNotContainsString( 'tok_visa', $line );
		$this->assertStringContainsString( 'j***@e***.org', $line );
	}

	/**
	 * A paid order with a full address, for webhook payloads.
	 *
	 * @return WC_Order
	 */
	private function create_order_with_address(): WC_Order {
		$order = wc_create_order();
		$order->add_product( $this->create_virtual_product(), 1 );
		$order->set_billing_email( self::EMAIL );
		$order->set_billing_first_name( 'Jane' );
		$order->set_billing_last_name( 'Doe' );
		$order->set_billing_address_1( '1 Main St' );
		$order->set_billing_city( 'Springfield' );
		$order->set_billing_postcode( '94043' );
		$order->set_billing_country( 'US' );
		$order->calculate_totals();
		$order->save();
		return $order;
	}

	/**
	 * Stored webhook log row for an event.
	 *
	 * @param string $event_id Event id.
	 * @return array
	 */
	private function log_row( string $event_id ): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}cucp_webhook_logs WHERE event_id = %s", $event_id ), ARRAY_A );
		$this->assertIsArray( $row );
		return $row;
	}

	public function test_webhook_payload_is_encrypted_while_pending_sent_exactly_and_masked_after_delivery(): void {
		$this->set_settings( [ 'partner_id' => 'partner-1' ] );
		Secrets::update( [ 'webhook_api_key' => Secrets::encrypt( 'goog-key' ) ] );

		$order    = $this->create_order_with_address();
		$webhooks = Plugin::instance()->order_webhooks;
		$webhooks->enqueue( $order, 'evt_privacy_1', 'order_created' );

		$stored = (string) $this->log_row( 'evt_privacy_1' )['request_payload'];
		$this->assertStringNotContainsString( 'Jane', $stored, 'Pending payload is encrypted at rest.' );
		$this->assertStringNotContainsString( '1 Main St', $stored );
		$this->assertStringContainsString( 'Jane', (string) OrderWebhooks::payload_body( $stored ) );
		$this->assertStringNotContainsString( 'Jane', OrderWebhooks::payload_for_display( $stored ) );

		$sent = null;
		add_filter(
			'pre_http_request',
			static function ( $pre, $args ) use ( &$sent ) {
				$sent = (string) $args['body'];
				return [
					'headers'  => [],
					'body'     => '{"ok":true,"echo":"' . self::EMAIL . '"}',
					'response' => [ 'code' => 200, 'message' => 'OK' ],
					'cookies'  => [],
				];
			},
			20, // After the base test case's "no HTTP" filter.
			2
		);
		$webhooks->execute_webhook_dispatch( 'evt_privacy_1', 1 );

		$this->assertNotNull( $sent );
		$this->assertStringContainsString( '"first_name":"Jane"', $sent, 'Google receives the real order entity.' );

		$row = $this->log_row( 'evt_privacy_1' );
		$this->assertSame( 200, (int) $row['http_status'] );
		$this->assertStringNotContainsString( 'Jane', (string) $row['request_payload'] );
		$this->assertStringNotContainsString( '1 Main St', (string) $row['request_payload'] );
		$this->assertStringContainsString( '"line_items"', (string) $row['request_payload'], 'Masked copy is still readable JSON.' );
		$this->assertStringNotContainsString( self::EMAIL, (string) $row['response_body'] );
	}

	public function test_failed_delivery_keeps_the_payload_encrypted_for_retry(): void {
		$this->set_settings( [ 'partner_id' => 'partner-1' ] );
		Secrets::update( [ 'webhook_api_key' => Secrets::encrypt( 'goog-key' ) ] );

		$order    = $this->create_order_with_address();
		$webhooks = Plugin::instance()->order_webhooks;
		$webhooks->enqueue( $order, 'evt_privacy_2', 'order_created' );
		$before = (string) $this->log_row( 'evt_privacy_2' )['request_payload'];

		// The base test case answers every request with a WP_Error (no response).
		$webhooks->execute_webhook_dispatch( 'evt_privacy_2', 1 );

		$after = (string) $this->log_row( 'evt_privacy_2' )['request_payload'];
		$this->assertSame( $before, $after );
		$this->assertSame( OrderWebhooks::payload_body( $before ), OrderWebhooks::payload_body( $after ) );
	}

	public function test_retention_setting_is_clamped(): void {
		$this->set_settings( [ 'log_retention_days' => 0 ] );
		$this->assertSame( Retention::MIN_DAYS, Retention::days() );
		$this->set_settings( [ 'log_retention_days' => 9999 ] );
		$this->assertSame( Retention::MAX_DAYS, Retention::days() );
		$this->set_settings( [] );
		$this->assertSame( Retention::DEFAULT_DAYS, Retention::days() );
	}

	public function test_retention_cleanup_deletes_only_old_rows(): void {
		global $wpdb;
		$old    = gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS );
		$recent = gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS );

		foreach ( [ 'evt_old' => $old, 'evt_new' => $recent ] as $event => $when ) {
			$wpdb->insert(
				$wpdb->prefix . 'cucp_webhook_logs',
				[
					'event_id'        => $event,
					'idempotency_key' => 'cucp-' . $event,
					'event_type'      => 'order_created',
					'state'           => 'delivered',
					'created_at'      => $when,
					'updated_at'      => $when,
				]
			);
		}
		$sessions = [
			'sess_old'      => [ $old, 'canceled' ],
			'sess_new'      => [ $recent, 'canceled' ],
			'sess_old_busy' => [ $old, 'complete_in_progress' ],
		];
		foreach ( $sessions as $id => [ $when, $status ] ) {
			$wpdb->insert(
				$wpdb->prefix . 'cucp_sessions',
				[
					'session_id' => $id,
					'status'     => $status,
					'payload'    => '{}',
					'created_at' => $when,
					'updated_at' => $when,
					'expires_at' => $when,
				]
			);
		}

		$this->set_settings( [ 'log_retention_days' => 30 ] );
		$result = Plugin::instance()->retention->cleanup();

		$this->assertSame( 1, $result['webhook_logs'] );
		$this->assertSame( 1, $result['sessions'] );
		$events = $wpdb->get_col( "SELECT event_id FROM {$wpdb->prefix}cucp_webhook_logs WHERE event_id IN ('evt_old','evt_new')" );
		$this->assertSame( [ 'evt_new' ], $events );
		$ids = $wpdb->get_col( "SELECT session_id FROM {$wpdb->prefix}cucp_sessions WHERE session_id LIKE 'sess\\_%' ORDER BY session_id" );
		$this->assertSame( [ 'sess_new', 'sess_old_busy' ], $ids );
	}

	public function test_uninstall_removes_options_flags_and_feed_files_but_keeps_orders(): void {
		$product = $this->create_virtual_product();
		update_post_meta( $product->get_id(), '_cucp_exclude', 'yes' );
		update_option( 'cucp_feed_state', [ 'token' => 'x' ], false );
		set_transient( 'cucp_retention_checked', 1, HOUR_IN_SECONDS );
		$order = $this->create_order_with_address();
		$order->update_meta_data( '_cucp_session_id', 'chk_keep' );
		$order->save();

		$upload_dir = get_temp_dir() . 'cucp-uninstall-' . wp_generate_password( 6, false );
		wp_mkdir_p( $upload_dir . '/cucp-feed' );
		file_put_contents( $upload_dir . '/cucp-feed/feed-abc.tsv', "id\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $upload_dir . '/cucp-feed/.htaccess', 'Deny from all' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$redirect = static function ( array $dirs ) use ( $upload_dir ): array {
			$dirs['basedir'] = $upload_dir;
			return $dirs;
		};
		add_filter( 'upload_dir', $redirect );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'wordpress-google-ucp/coalition-google-ucp.php' );
		}
		include dirname( __DIR__, 2 ) . '/uninstall.php';
		remove_filter( 'upload_dir', $redirect );

		foreach ( array_merge( array_keys( \Coalition\GoogleUCP\Options::GROUPS ), [ 'cucp_settings', 'cucp_options_version', 'cucp_security', 'cucp_signing_keys', 'cucp_feed_state', 'cucp_db_version' ] ) as $option ) {
			$this->assertFalse( get_option( $option ), $option . ' is removed.' );
		}
		$this->assertFalse( get_transient( 'cucp_retention_checked' ) );
		$this->assertSame( '', get_post_meta( $product->get_id(), '_cucp_exclude', true ) );
		$this->assertDirectoryDoesNotExist( $upload_dir . '/cucp-feed' );
		$this->assertSame( 'chk_keep', wc_get_order( $order->get_id() )->get_meta( '_cucp_session_id' ), 'Order history is kept.' );

		// Put the plugin's options back for the tests that follow.
		\Coalition\GoogleUCP\Activator::init_default_options();
		@rmdir( $upload_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}
}
