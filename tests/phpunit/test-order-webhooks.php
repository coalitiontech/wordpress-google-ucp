<?php
/**
 * Step 7: order webhooks to Google (endpoint, headers, RFC 9421 signature, order entity,
 * lifecycle events, retries).
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\MessageSigner;
use Coalition\GoogleUCP\OrderWebhooks;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\Secrets;

class Test_Order_Webhooks extends Cucp_Test_Case {

	private const API_KEY_GOOGLE = 'AIzaTESTKEY1234';

	/**
	 * Captured outbound requests.
	 *
	 * @var array<int, array{url: string, args: array}>
	 */
	private array $sent = [];

	/**
	 * HTTP status the fake Google endpoint answers with.
	 *
	 * @var int
	 */
	private int $reply = 200;

	public function set_up(): void {
		parent::set_up();
		$this->sent  = [];
		$this->reply = 200;
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->sent[] = [
					'url'  => (string) $url,
					'args' => $args,
				];
				return [
					'headers'  => [],
					'body'     => '{}',
					'response' => [ 'code' => $this->reply, 'message' => '' ],
					'cookies'  => [],
				];
			},
			20, // After the base test case's "no HTTP" filter.
			3
		);
		$this->set_settings( [ 'partner_id' => '12345' ] );
		Secrets::update( [ 'webhook_api_key' => Secrets::encrypt( self::API_KEY_GOOGLE ) ] );
		$this->use_adapter( new Cucp_Fake_Real_Adapter() );
	}

	/**
	 * Complete a checkout for a virtual product; returns the order id.
	 *
	 * @return int
	 */
	private function paid_ucp_order(): int {
		$session = $this->create_ready_session();
		$data    = $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $session['id'] . '/complete', $this->complete_body() )->get_data();
		$this->assertSame( 'completed', $data['status'] );
		return (int) $data['order']['id'];
	}

	/**
	 * Deliver every queued, never-attempted event (what Action Scheduler would do).
	 */
	private function dispatch_queued(): void {
		global $wpdb;
		foreach ( $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}cucp_webhook_logs WHERE attempts = 0 ORDER BY id" ) as $log_id ) {
			Plugin::instance()->order_webhooks->execute_webhook_dispatch( (int) $log_id, 1 );
		}
	}

	/**
	 * Action Scheduler arguments for an attempt of the (newest) event with this id.
	 *
	 * @param string $event_id Event id.
	 * @param int    $attempt  Attempt.
	 * @return array
	 */
	private function args( string $event_id, int $attempt ): array {
		global $wpdb;
		$log_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}cucp_webhook_logs WHERE event_id = %s ORDER BY id DESC LIMIT 1", $event_id ) );
		return OrderWebhooks::action_args( $log_id, $attempt );
	}

	/**
	 * Log rows of an order.
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	private function rows( int $order_id ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}cucp_webhook_logs WHERE wc_order_id = %d ORDER BY id", $order_id ), ARRAY_A );
	}

	/**
	 * Decoded body of a captured request.
	 *
	 * @param array $request Captured request.
	 * @return array
	 */
	private function body( array $request ): array {
		return json_decode( (string) $request['args']['body'], true );
	}

	/**
	 * Verify Content-Digest and the RFC 9421 ES256 signature against the published JWK.
	 *
	 * @param array $request Captured request.
	 */
	private function assert_signed( array $request ): void {
		$headers = $request['args']['headers'];
		$this->assertSame( MessageSigner::content_digest( (string) $request['args']['body'] ), $headers['Content-Digest'] );
		$this->assertMatchesRegularExpression( '/^sig1=\((.*)\);created=(\d+);keyid="([^"]+)"$/', $headers['Signature-Input'] );
		preg_match( '/^sig1=\((.*)\);created=(\d+);keyid="([^"]+)"$/', $headers['Signature-Input'], $m );
		foreach ( [ '"@method"', '"@authority"', '"@path"', '"content-digest"', '"idempotency-key"', '"webhook-id"', '"webhook-timestamp"' ] as $component ) {
			$this->assertStringContainsString( $component, $m[1] );
		}
		$this->assertStringNotContainsString( 'x-goog-api-key', strtolower( $m[1] ), 'The API key is not signed.' );

		$base = MessageSigner::signature_base( 'POST', $request['url'], $headers, $m[3], (int) $m[2] );
		$this->assertSame( 'sig1=' . $base['params'], $headers['Signature-Input'] );
		preg_match( '/^sig1=:(.*):$/', $headers['Signature'], $s );
		$raw = (string) base64_decode( $s[1] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$this->assertSame( 64, strlen( $raw ), 'ES256 raw r||s.' );

		$jwk = null;
		foreach ( Plugin::instance()->auth->get_public_jwks() as $key ) {
			if ( $key['kid'] === $m[3] ) {
				$jwk = $key;
			}
		}
		$this->assertNotNull( $jwk, 'keyid is published in the profile.' );
		$b64 = static fn( string $v ): string => (string) base64_decode( strtr( $v, '-_', '+/' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( hex2bin( '3059301306072a8648ce3d020106082a8648ce3d030107034200' ) . "\x04" . $b64( $jwk['x'] ) . $b64( $jwk['y'] ) ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
		$int = static function ( string $i ): string {
			$i = ltrim( $i, "\x00" );
			if ( '' === $i || ord( $i[0] ) > 0x7f ) {
				$i = "\x00" . $i;
			}
			return "\x02" . chr( strlen( $i ) ) . $i;
		};
		$seq = $int( substr( $raw, 0, 32 ) ) . $int( substr( $raw, 32 ) );
		$this->assertSame( 1, openssl_verify( $base['base'], "\x30" . chr( strlen( $seq ) ) . $seq, $pem, OPENSSL_ALGO_SHA256 ) );
	}

	public function test_without_an_api_key_the_event_is_logged_not_configured_and_not_sent(): void {
		Secrets::update( [ 'webhook_api_key' => null ] );
		$order_id = $this->paid_ucp_order();
		$this->dispatch_queued();

		$rows = $this->rows( $order_id );
		$this->assertCount( 1, $rows );
		$this->assertStringStartsWith( 'not_configured', (string) $rows[0]['error_message'] );
		$this->assertCount( 0, $this->sent );
		$this->assertSame( OrderWebhooks::STATE_PENDING, $rows[0]['state'], 'Kept, not dropped.' );
		$this->assertIsInt( as_next_scheduled_action( OrderWebhooks::ACTION_HOOK, $this->args( 'order_created_' . $order_id, 2 ), 'cucp' ), 'Re-queued.' );

		// Once the key is set, the next attempt delivers it.
		Secrets::update( [ 'webhook_api_key' => Secrets::encrypt( self::API_KEY_GOOGLE ) ] );
		Plugin::instance()->order_webhooks->execute_webhook_dispatch( 'order_created_' . $order_id, 2 );
		$this->assertCount( 1, $this->sent );
		$this->assertSame( OrderWebhooks::STATE_DELIVERED, $this->rows( $order_id )[0]['state'] );
	}

	public function test_order_created_goes_to_google_signed_with_the_api_key_in_a_header(): void {
		$order_id = $this->paid_ucp_order();
		$this->dispatch_queued();

		$this->assertCount( 1, $this->sent );
		$request = $this->sent[0];
		$headers = $request['args']['headers'];
		$this->assertSame( 'https://shoppingdataintegration.googleapis.com/v1/webhooks/partners/12345/events/order', $request['url'] );
		$this->assertSame( self::API_KEY_GOOGLE, $headers['X-Goog-Api-Key'] );
		$this->assertStringNotContainsString( 'AIza', $request['url'] );
		$this->assertSame( 'application/json', $headers['Content-Type'] );
		$this->assertSame( 'profile="' . home_url( '/.well-known/ucp' ) . '"', $headers['UCP-Agent'] );
		$this->assertSame( 'order_created_' . $order_id, $headers['Webhook-Id'] );
		$this->assertSame( 'cucp-order_created_' . $order_id, $headers['Idempotency-Key'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $headers['Webhook-Timestamp'], 'RFC 3339 per Google.' );
		$this->assert_signed( $request );

		$body = $this->body( $request );
		$this->assertSame( (string) $order_id, $body['id'] );
		$this->assertSame( wc_get_order( $order_id )->get_meta( '_cucp_session_id' ), $body['checkout_id'] );
		$this->assertSame( 'USD', $body['currency'] );
		$this->assertSame( wc_get_order( $order_id )->get_checkout_order_received_url(), $body['permalink_url'] );
		$this->assertSame( [ 'original' => 1, 'total' => 1, 'fulfilled' => 0 ], $body['line_items'][0]['quantity'] );
		$this->assertSame( 'processing', $body['line_items'][0]['status'] );
		$this->assertSame( 'digital', $body['fulfillment']['expectations'][0]['method_type'] );
		$this->assertSame( [], $body['fulfillment']['events'] );
		$this->assertSame( 200, (int) $this->rows( $order_id )[0]['http_status'] );
	}

	public function test_created_is_sent_once_and_non_ucp_orders_are_ignored(): void {
		$order_id = $this->paid_ucp_order();
		do_action( 'woocommerce_payment_complete', $order_id );
		$this->assertCount( 1, $this->rows( $order_id ) );

		$plain = wc_create_order();
		$plain->set_total( 10 );
		$plain->save();
		$plain->payment_complete( 'ch_plain' );
		$this->assertCount( 0, $this->rows( $plain->get_id() ) );
	}

	public function test_digital_order_completed_is_delivered_and_refund_is_a_negative_adjustment(): void {
		$order_id = $this->paid_ucp_order();
		$this->dispatch_queued();
		$this->sent = [];

		wc_get_order( $order_id )->update_status( 'completed' );
		$item = current( wc_get_order( $order_id )->get_items() );
		$refund = wc_create_refund(
			[
				'order_id'   => $order_id,
				'amount'     => 5,
				'reason'     => 'Damaged',
				'line_items' => [ $item->get_id() => [ 'qty' => 1, 'refund_total' => 5 ] ],
			]
		);
		$this->dispatch_queued();

		$this->assertCount( 2, $this->sent );
		$delivered = $this->body( $this->sent[0] );
		$this->assertSame( [ 'delivered' ], array_column( $delivered['fulfillment']['events'], 'type' ) );
		$this->assertSame( 'fulfilled', $delivered['line_items'][0]['status'] );

		$refunded = $this->body( $this->sent[1] );
		$this->assertSame( 'refund_' . $refund->get_id(), $this->sent[1]['args']['headers']['Webhook-Id'] );
		$this->assertSame( 'refund', $refunded['adjustments'][0]['type'] );
		$this->assertSame( -500, $refunded['adjustments'][0]['totals'][0]['amount'] );
		$this->assertSame( 1, $refunded['line_items'][0]['quantity']['total'], 'A refund does not reduce the ordered quantity.' );
		foreach ( $this->sent as $request ) {
			$this->assert_signed( $request );
		}
	}

	public function test_cancel_sends_canceled_event_and_cancellation_with_zero_quantity(): void {
		$order_id = $this->paid_ucp_order();
		$this->dispatch_queued();
		$this->sent = [];

		wc_get_order( $order_id )->update_status( 'cancelled' );
		$this->dispatch_queued();

		$this->assertCount( 1, $this->sent );
		$body = $this->body( $this->sent[0] );
		$this->assertSame( [ 'canceled' ], array_column( $body['fulfillment']['events'], 'type' ) );
		$this->assertSame( 'cancellation', $body['adjustments'][0]['type'] );
		$this->assertSame( 0, $body['line_items'][0]['quantity']['total'] );
		$this->assertSame( 'removed', $body['line_items'][0]['status'] );
	}

	public function test_physical_order_shipped_with_tracking_then_delivered(): void {
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( 'US' );
		$zone->add_location( 'US', 'country' );
		$zone->save();
		$instance = $zone->add_shipping_method( 'flat_rate' );
		update_option( 'woocommerce_flat_rate_' . $instance . '_settings', [ 'enabled' => 'yes', 'title' => 'Standard shipping', 'cost' => '5' ] );
		WC_Cache_Helper::get_transient_version( 'shipping', true );

		$product = new WC_Product_Simple();
		$product->set_name( 'Mug' );
		$product->set_regular_price( '12.00' );
		$product->set_status( 'publish' );
		$product->save();
		$created = $this->rest(
			'POST',
			'/ucp/v1/checkout-sessions',
			[
				'line_items'  => [ [ 'item' => [ 'id' => (string) $product->get_id() ], 'quantity' => 2 ] ],
				'buyer'       => [ 'email' => 'a@example.org' ],
				'fulfillment' => [ 'methods' => [ [ 'type' => 'shipping', 'destinations' => [ [ 'id' => 'd1', 'first_name' => 'Ann', 'last_name' => 'Lee', 'street_address' => '1 Main', 'address_locality' => 'LA', 'address_region' => 'CA', 'postal_code' => '90210', 'address_country' => 'US' ] ] ] ] ],
			]
		)->get_data();
		$done     = $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $created['id'] . '/complete', $this->complete_body() )->get_data();
		$order_id = (int) $done['order']['id'];

		$order = wc_get_order( $order_id );
		$order->update_meta_data( '_wc_shipment_tracking_items', [ [ 'tracking_number' => '1Z999', 'custom_tracking_link' => 'https://track.example/1Z999', 'tracking_provider' => 'UPS' ] ] );
		$order->save();
		$order->update_status( 'completed' );
		Plugin::instance()->order_webhooks->order_action_mark_delivered( wc_get_order( $order_id ) );
		$this->dispatch_queued();

		$this->assertCount( 3, $this->sent, 'created, shipped, delivered' );
		$shipped = $this->body( $this->sent[1] );
		$event   = $shipped['fulfillment']['events'][0];
		$this->assertSame( 'shipped', $event['type'] );
		$this->assertSame( '1Z999', $event['tracking_number'] );
		$this->assertSame( 'https://track.example/1Z999', $event['tracking_url'] );
		$this->assertSame( 'UPS', $event['carrier'] );

		$expectation = $shipped['fulfillment']['expectations'][0];
		$this->assertSame( 'shipping', $expectation['method_type'] );
		$this->assertSame( 'Standard shipping', $expectation['description'] );
		$this->assertSame( 'US', $expectation['destination']['address_country'] );

		$delivered = $this->body( $this->sent[2] );
		$this->assertSame( [ 'shipped', 'delivered' ], array_column( $delivered['fulfillment']['events'], 'type' ) );
		$this->assertSame( 2, $delivered['line_items'][0]['quantity']['fulfilled'] );
	}

	public function test_5xx_is_retried_with_the_same_key_and_body_and_4xx_is_not(): void {
		$order_id = $this->paid_ucp_order();
		$event_id = 'order_created_' . $order_id;

		$this->reply = 503;
		Plugin::instance()->order_webhooks->execute_webhook_dispatch( $event_id, 1 );
		$next = as_next_scheduled_action( OrderWebhooks::ACTION_HOOK, $this->args( $event_id, 2 ), 'cucp' );
		$this->assertIsInt( $next );
		$this->assertEqualsWithDelta( time() + 30, $next, 5, 'First retry after 30 s.' );

		$this->reply = 400;
		Plugin::instance()->order_webhooks->execute_webhook_dispatch( $event_id, 2 );
		$this->assertFalse( as_next_scheduled_action( OrderWebhooks::ACTION_HOOK, $this->args( $event_id, 3 ), 'cucp' ) );

		$this->assertCount( 2, $this->sent );
		$this->assertSame( $this->sent[0]['args']['headers']['Idempotency-Key'], $this->sent[1]['args']['headers']['Idempotency-Key'] );
		$this->assertSame( $this->sent[0]['args']['body'], $this->sent[1]['args']['body'] );
		$this->assertSame( 400, (int) $this->rows( $order_id )[0]['http_status'] );
		$this->assertSame( 2, (int) $this->rows( $order_id )[0]['attempts'] );
		$this->assertSame( OrderWebhooks::STATE_FAILED, $this->rows( $order_id )[0]['state'] );
	}

	public function test_retries_continue_for_the_retry_window_then_give_up(): void {
		global $wpdb;
		$order_id    = $this->paid_ucp_order();
		$event_id    = 'order_created_' . $order_id;
		$this->reply = 500;

		// Attempt 10 an hour in: still retried, the delay is capped at one hour.
		$wpdb->update( $wpdb->prefix . 'cucp_webhook_logs', [ 'attempts' => 9, 'created_at' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ], [ 'event_id' => $event_id ] );
		Plugin::instance()->order_webhooks->execute_webhook_dispatch( $event_id, 10 );
		$next = as_next_scheduled_action( OrderWebhooks::ACTION_HOOK, $this->args( $event_id, 11 ), 'cucp' );
		$this->assertIsInt( $next );
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, $next, 5 );
		$this->assertSame( OrderWebhooks::STATE_PENDING, $this->rows( $order_id )[0]['state'] );

		// 24 hours after it was queued: failed, no more attempts.
		$wpdb->update( $wpdb->prefix . 'cucp_webhook_logs', [ 'created_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS - 60 ) ], [ 'event_id' => $event_id ] );
		Plugin::instance()->order_webhooks->execute_webhook_dispatch( $event_id, 11 );
		$this->assertFalse( as_next_scheduled_action( OrderWebhooks::ACTION_HOOK, $this->args( $event_id, 12 ), 'cucp' ) );
		$this->assertSame( OrderWebhooks::STATE_FAILED, $this->rows( $order_id )[0]['state'] );
		$this->assertSame( 2, count( $this->sent ) );
	}

	public function test_backoff_doubles_up_to_one_hour(): void {
		$this->assertSame( [ 30, 60, 120, 240, 1920, 3600, 3600 ], array_map( [ OrderWebhooks::class, 'backoff' ], [ 1, 2, 3, 4, 7, 8, 40 ] ) );
	}

	public function test_an_unreadable_payload_is_kept_and_retried(): void {
		global $wpdb;
		$order_id = $this->paid_ucp_order();
		$wpdb->update( $wpdb->prefix . 'cucp_webhook_logs', [ 'request_payload' => 'not-decryptable' ], [ 'wc_order_id' => $order_id ] );
		$this->dispatch_queued();
		$row = $this->rows( $order_id )[0];
		$this->assertCount( 0, $this->sent );
		$this->assertSame( OrderWebhooks::STATE_PENDING, $row['state'] );
		$this->assertStringStartsWith( 'payload_unreadable', (string) $row['error_message'] );
		$this->assertIsInt( as_next_scheduled_action( OrderWebhooks::ACTION_HOOK, $this->args( 'order_created_' . $order_id, 2 ), 'cucp' ) );
	}

	public function test_events_of_one_order_are_sent_in_order(): void {
		$order_id = $this->paid_ucp_order();
		$webhooks = Plugin::instance()->order_webhooks;
		$webhooks->enqueue( wc_get_order( $order_id ), 'evt_second_' . $order_id, 'shipped' );

		// The first event fails: the second waits instead of overtaking it.
		$this->reply = 503;
		$webhooks->execute_webhook_dispatch( 'order_created_' . $order_id, 1 );
		$webhooks->execute_webhook_dispatch( 'evt_second_' . $order_id, 1 );
		$this->assertCount( 1, $this->sent );
		$rows = $this->rows( $order_id );
		$this->assertSame( 0, (int) $rows[1]['attempts'], 'Held, no attempt used.' );
		$this->assertIsInt( as_next_scheduled_action( OrderWebhooks::ACTION_HOOK, $this->args( 'evt_second_' . $order_id, 1 ), 'cucp' ) );

		// The first is delivered: then the second goes.
		$this->reply = 200;
		$webhooks->execute_webhook_dispatch( 'order_created_' . $order_id, 2 );
		$webhooks->execute_webhook_dispatch( 'evt_second_' . $order_id, 1 );
		$this->assertCount( 3, $this->sent );
		$this->assertSame( 'order_created_' . $order_id, $this->sent[1]['args']['headers']['Webhook-Id'] );
		$this->assertSame( 'evt_second_' . $order_id, $this->sent[2]['args']['headers']['Webhook-Id'] );
		$this->assertSame( [ OrderWebhooks::STATE_DELIVERED, OrderWebhooks::STATE_DELIVERED ], array_column( $this->rows( $order_id ), 'state' ) );
	}

	public function test_an_older_snapshot_is_never_sent_after_a_newer_one(): void {
		$order_id = $this->paid_ucp_order();
		$webhooks = Plugin::instance()->order_webhooks;
		$webhooks->enqueue( wc_get_order( $order_id ), 'evt_newer_' . $order_id, 'shipped' );

		// The first event fails for good (4xx); the newer one is then delivered.
		$this->reply = 400;
		$webhooks->execute_webhook_dispatch( 'order_created_' . $order_id, 1 );
		$this->reply = 200;
		$webhooks->execute_webhook_dispatch( 'evt_newer_' . $order_id, 1 );
		$this->assertCount( 2, $this->sent );

		// "Retry now" on the old one: dropped as superseded, not sent.
		$this->assertTrue( $webhooks->retry_now( 'order_created_' . $order_id ) );
		$webhooks->execute_webhook_dispatch( 'order_created_' . $order_id, 2 );
		$this->assertCount( 2, $this->sent );
		$this->assertSame( OrderWebhooks::STATE_SUPERSEDED, $this->rows( $order_id )[0]['state'] );
	}

	public function test_failed_event_can_be_retried_from_the_admin(): void {
		$order_id    = $this->paid_ucp_order();
		$event_id    = 'order_created_' . $order_id;
		$this->reply = 400;
		$this->dispatch_queued();
		$this->assertSame( OrderWebhooks::STATE_FAILED, $this->rows( $order_id )[0]['state'] );

		$this->reply = 200;
		$this->assertTrue( Plugin::instance()->order_webhooks->retry_now( $event_id ) );
		$this->assertIsInt( as_next_scheduled_action( OrderWebhooks::ACTION_HOOK, $this->args( $event_id, 2 ), 'cucp' ) );
		Plugin::instance()->order_webhooks->execute_webhook_dispatch( $event_id, 2 );
		$this->assertSame( OrderWebhooks::STATE_DELIVERED, $this->rows( $order_id )[0]['state'] );
		$this->assertFalse( Plugin::instance()->order_webhooks->retry_now( $event_id ), 'Delivered events are not resent.' );
	}

	public function test_a_duplicate_run_of_the_same_attempt_does_not_send_twice(): void {
		global $wpdb;
		$order_id = $this->paid_ucp_order();
		$event_id = 'order_created_' . $order_id;
		$this->reply = 503;
		// Another worker claimed attempt 1 between our read and our claim.
		$claim = static function ( $query ) use ( $wpdb ) {
			if ( str_starts_with( $query, "UPDATE {$wpdb->prefix}cucp_webhook_logs SET attempts = 1," ) ) {
				$wpdb->query( "UPDATE {$wpdb->prefix}cucp_webhook_logs SET attempts = 1" ); // phpcs:ignore
			}
			return $query;
		};
		add_filter( 'query', $claim );
		Plugin::instance()->order_webhooks->execute_webhook_dispatch( $event_id, 1 );
		remove_filter( 'query', $claim );
		$this->assertCount( 0, $this->sent );
	}

	public function test_sweep_requeues_pending_events_whose_action_was_lost(): void {
		global $wpdb;
		$order_id = $this->paid_ucp_order();
		$event_id = 'order_created_' . $order_id;
		as_unschedule_all_actions( OrderWebhooks::ACTION_HOOK, $this->args( $event_id, 1 ), 'cucp' );
		$wpdb->update( $wpdb->prefix . 'cucp_webhook_logs', [ 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ], [ 'event_id' => $event_id ] );

		$this->assertSame( 1, Plugin::instance()->order_webhooks->sweep() );
		$this->assertIsInt( as_next_scheduled_action( OrderWebhooks::ACTION_HOOK, $this->args( $event_id, 1 ), 'cucp' ) );
		$this->assertSame( 0, Plugin::instance()->order_webhooks->sweep(), 'Not due again until LOST_AFTER passes.' );
		$this->assertNotFalse( has_action( \Coalition\GoogleUCP\SessionManager::SWEEP_HOOK, [ Plugin::instance()->order_webhooks, 'run_sweep' ] ) );
	}

	public function test_failing_events_are_reported_on_the_overview(): void {
		$this->assertSame( [ 'failed' => 0, 'retrying' => 0 ], OrderWebhooks::delivery_problems() );
		$order_id    = $this->paid_ucp_order();
		$this->reply = 503;
		$this->dispatch_queued();
		$this->assertSame( [ 'failed' => 0, 'retrying' => 1 ], OrderWebhooks::delivery_problems() );

		$this->reply = 400;
		Plugin::instance()->order_webhooks->execute_webhook_dispatch( 'order_created_' . $order_id, 2 );
		$this->assertSame( [ 'failed' => 1, 'retrying' => 0 ], OrderWebhooks::delivery_problems() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$_GET['tab'] = 'overview';
		ob_start();
		( new \Coalition\GoogleUCP\Admin\Settings() )->render_page();
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );
		$this->assertStringContainsString( 'Order webhooks to Google are failing.', $html );
	}

	public function test_retention_keeps_undelivered_events(): void {
		global $wpdb;
		$order_id = $this->paid_ucp_order();
		$wpdb->update( $wpdb->prefix . 'cucp_webhook_logs', [ 'updated_at' => '2000-01-01 00:00:00' ], [ 'wc_order_id' => $order_id ] );
		( new \Coalition\GoogleUCP\Retention( Plugin::instance()->logger ) )->cleanup();
		$this->assertCount( 1, $this->rows( $order_id ) );
	}

	public function test_upgrade_sets_the_state_of_existing_rows(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'cucp_webhook_logs';
		$now   = current_time( 'mysql', true );
		$old   = gmdate( 'Y-m-d H:i:s', time() - ( OrderWebhooks::retry_hours() + 1 ) * HOUR_IN_SECONDS );
		foreach ( [ [ 'old_ok', 200, 1, $now ], [ 'old_fail', 500, 5, $old ], [ 'old_retrying', 500, 3, $now ], [ 'old_new', 0, 0, $now ] ] as [ $id, $code, $attempts, $created ] ) {
			$wpdb->insert( $table, [ 'event_id' => $id, 'idempotency_key' => 'cucp-' . $id, 'event_type' => 'order_created', 'wc_order_id' => 1, 'http_status' => $code, 'attempts' => $attempts, 'state' => 'pending', 'created_at' => $created, 'updated_at' => $created ] );
		}
		update_option( 'cucp_db_version', '1.1.0' );
		\Coalition\GoogleUCP\Activator::maybe_upgrade();
		$states = $wpdb->get_results( "SELECT event_id, state, next_attempt_at FROM {$table} WHERE event_id LIKE 'old_%'", OBJECT_K ); // phpcs:ignore
		$this->assertSame( 'delivered', $states['old_ok']->state );
		$this->assertSame( 'failed', $states['old_fail']->state, 'Past its retry window.' );
		$this->assertSame( 'pending', $states['old_retrying']->state, 'Still retrying at the update: kept (review round 2, E).' );
		$this->assertNull( $states['old_retrying']->next_attempt_at );
		$this->assertSame( 'pending', $states['old_new']->state );
		$this->assertSame( \Coalition\GoogleUCP\Activator::DB_VERSION, get_option( 'cucp_db_version' ) );

		// The sweep re-queues the kept rows.
		Plugin::instance()->order_webhooks->sweep();
		$queued = $wpdb->get_var( $wpdb->prepare( "SELECT next_attempt_at FROM {$table} WHERE event_id = %s", 'old_retrying' ) ); // phpcs:ignore
		$this->assertNotNull( $queued );
	}

	public function test_retry_window_and_endpoint_settings(): void {
		$this->set_settings( [ 'partner_id' => '12345', 'webhook_retry_hours' => 99 ] );
		$this->assertSame( 72, OrderWebhooks::retry_hours() );
		$this->set_settings( [ 'partner_id' => '12345' ] );
		$this->assertSame( 24, OrderWebhooks::retry_hours() );
		$this->set_settings( [ 'partner_id' => '' ] );
		$this->assertSame( '', OrderWebhooks::endpoint(), 'No partner id: not configured.' );
		$this->set_settings( [ 'partner_id' => 'p 1', 'webhook_url' => 'https://example.test/hook/{partner_id}' ] );
		$this->assertSame( 'https://example.test/hook/p%201', OrderWebhooks::endpoint() );
	}

	public function test_simulated_sandbox_orders_are_never_queued(): void {
		$this->require_staging();
		global $wpdb;
		$this->use_adapter(
			new class() extends Cucp_Fake_Real_Adapter {
				public function is_available(): bool {
					return false;
				}
			}
		);
		$this->set_settings( [ 'partner_id' => '12345', 'sandbox_mode' => 'yes' ] );
		$before  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cucp_webhook_logs" );
		$session = $this->create_ready_session();
		$data    = $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $session['id'] . '/complete', $this->complete_body() )->get_data();

		$this->assertSame( 'yes', wc_get_order( (int) $data['order']['id'] )->get_meta( '_cucp_simulated_payment' ) );
		$this->assertSame( $before, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cucp_webhook_logs" ) );
	}

	/**
	 * Review round 2, finding A: an integration that reuses an adjustment id (a dispute moving
	 * from pending to completed) gets two events with their own Webhook-Ids, both delivered, and
	 * later events of the order are not blocked.
	 */
	public function test_a_reused_adjustment_id_is_its_own_event_and_never_blocks_the_order(): void {
		$order_id = $this->paid_ucp_order();
		$this->dispatch_queued();

		do_action( 'cucp_order_disputed', $order_id, [ 'id' => 'dp_1', 'status' => 'pending' ] );
		do_action( 'cucp_order_disputed', $order_id, [ 'id' => 'dp_1', 'status' => 'completed' ] );
		do_action( 'cucp_order_delivered', $order_id );
		$this->dispatch_queued();

		$rows = $this->rows( $order_id );
		$ids  = array_column( $rows, 'event_id' );
		$this->assertSame( array_unique( $ids ), $ids, 'Every event has its own id.' );
		$this->assertContains( 'dp_1', $ids );
		$this->assertContains( 'dp_1-2', $ids );
		$this->assertSame( array_fill( 0, count( $rows ), OrderWebhooks::STATE_DELIVERED ), array_column( $rows, 'state' ), 'Nothing is left pending behind a duplicate.' );

		$webhook_ids = array_map( static fn( $r ) => $r['args']['headers']['Webhook-Id'], $this->sent );
		$this->assertSame( array_unique( $webhook_ids ), $webhook_ids );
		$this->assertSame( array_unique( array_column( $rows, 'idempotency_key' ) ), array_column( $rows, 'idempotency_key' ) );

		$adjustment_ids = array_column( \Coalition\GoogleUCP\OrderEntity::adjustments( wc_get_order( $order_id ) ), 'id' );
		$this->assertSame( [ 'dp_1', 'dp_1-2' ], $adjustment_ids, 'The order entity keeps unique adjustment ids.' );
	}

	/**
	 * Finding A: rows that already share an event id (from earlier versions) are dispatched by
	 * row id; a by-event-id action picks the oldest pending row, so none is hidden.
	 */
	public function test_duplicate_event_ids_from_older_versions_are_all_delivered_in_order(): void {
		global $wpdb;
		$order_id = $this->paid_ucp_order();
		$this->dispatch_queued();

		$table   = $wpdb->prefix . 'cucp_webhook_logs';
		$now     = current_time( 'mysql', true );
		$payload = Secrets::encrypt( (string) wp_json_encode( \Coalition\GoogleUCP\OrderEntity::build( wc_get_order( $order_id ) ) ) );
		foreach ( [ 1, 2 ] as $unused ) {
			$wpdb->insert( $table, [ 'event_id' => 'dup_legacy', 'idempotency_key' => 'cucp-dup_legacy', 'event_type' => 'dispute', 'wc_order_id' => $order_id, 'http_status' => 0, 'attempts' => 0, 'state' => 'pending', 'next_attempt_at' => $now, 'request_payload' => $payload, 'created_at' => $now, 'updated_at' => $now ] );
		}
		$dups = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE event_id = %s ORDER BY id", 'dup_legacy' ) ); // phpcs:ignore

		// Legacy action (event id): the oldest pending row goes first, then the next one.
		Plugin::instance()->order_webhooks->execute_webhook_dispatch( 'dup_legacy', 1 );
		Plugin::instance()->order_webhooks->execute_webhook_dispatch( 'dup_legacy', 1 );
		$states = $wpdb->get_col( $wpdb->prepare( "SELECT state FROM {$table} WHERE event_id = %s ORDER BY id", 'dup_legacy' ) ); // phpcs:ignore
		$this->assertSame( [ OrderWebhooks::STATE_DELIVERED, OrderWebhooks::STATE_DELIVERED ], $states );
		$this->assertCount( 3, $this->sent, 'order_created plus both legacy rows, once each.' );

		// New actions carry the row id.
		$this->assertSame( [ 'log_id' => (int) $dups[0], 'attempt' => 1 ], OrderWebhooks::action_args( (int) $dups[0], 1 ) );
	}

	/**
	 * Finding A: waiting behind an older event of the order counts against the retry window.
	 * The wait is never scheduled past the deadline, and at the deadline the event gives up and
	 * lets the order's next event go.
	 */
	public function test_an_event_waiting_behind_an_older_one_respects_its_retry_deadline(): void {
		global $wpdb;
		$order_id = $this->paid_ucp_order();
		$webhooks = Plugin::instance()->order_webhooks;
		$webhooks->enqueue( wc_get_order( $order_id ), 'evt_waiting_' . $order_id, 'shipped' );
		$webhooks->enqueue( wc_get_order( $order_id ), 'evt_last_' . $order_id, 'delivered' );
		$table = $wpdb->prefix . 'cucp_webhook_logs';

		// The first event keeps failing (retryable): the others wait.
		$this->reply = 503;
		$webhooks->execute_webhook_dispatch( 'order_created_' . $order_id, 1 );

		// Deadline in 30 s: the wait is capped at it (HOLD_SECONDS is 60).
		$deadline = time() + 30;
		$wpdb->update( $table, [ 'created_at' => gmdate( 'Y-m-d H:i:s', $deadline - DAY_IN_SECONDS ) ], [ 'event_id' => 'evt_waiting_' . $order_id ] );
		$webhooks->execute_webhook_dispatch( 'evt_waiting_' . $order_id, 1 );
		$row = $this->rows( $order_id )[1];
		$this->assertSame( OrderWebhooks::STATE_PENDING, $row['state'] );
		$this->assertLessThanOrEqual( $deadline, strtotime( $row['next_attempt_at'] . ' UTC' ), 'Never scheduled past the deadline.' );

		// Past the deadline: it gives up without sending, and the last event is released.
		$wpdb->update( $table, [ 'created_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS - 60 ) ], [ 'event_id' => 'evt_waiting_' . $order_id ] );
		$sent_before = count( $this->sent );
		$webhooks->execute_webhook_dispatch( 'evt_waiting_' . $order_id, 1 );
		$row = $this->rows( $order_id )[1];
		$this->assertSame( OrderWebhooks::STATE_FAILED, $row['state'] );
		$this->assertStringStartsWith( 'expired', (string) $row['error_message'] );
		$this->assertCount( $sent_before, $this->sent, 'Not sent.' );
		$this->assertIsInt( as_next_scheduled_action( OrderWebhooks::ACTION_HOOK, $this->args( 'evt_last_' . $order_id, 1 ), 'cucp' ), 'The next event of the order is released.' );
	}
}
