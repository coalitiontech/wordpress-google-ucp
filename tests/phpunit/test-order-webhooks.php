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
		foreach ( $wpdb->get_col( "SELECT event_id FROM {$wpdb->prefix}cucp_webhook_logs WHERE attempts = 0 ORDER BY id" ) as $event_id ) {
			Plugin::instance()->order_webhooks->execute_webhook_dispatch( (string) $event_id, 1 );
		}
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
		$next = as_next_scheduled_action( OrderWebhooks::ACTION_HOOK, [ 'event_id' => $event_id, 'attempt' => 2 ], 'cucp' );
		$this->assertIsInt( $next );
		$this->assertEqualsWithDelta( time() + 30, $next, 5, 'First retry after 30 s.' );

		$this->reply = 400;
		Plugin::instance()->order_webhooks->execute_webhook_dispatch( $event_id, 2 );
		$this->assertFalse( as_next_scheduled_action( OrderWebhooks::ACTION_HOOK, [ 'event_id' => $event_id, 'attempt' => 3 ], 'cucp' ) );

		$this->assertCount( 2, $this->sent );
		$this->assertSame( $this->sent[0]['args']['headers']['Idempotency-Key'], $this->sent[1]['args']['headers']['Idempotency-Key'] );
		$this->assertSame( $this->sent[0]['args']['body'], $this->sent[1]['args']['body'] );
		$this->assertSame( 400, (int) $this->rows( $order_id )[0]['http_status'] );
		$this->assertSame( 2, (int) $this->rows( $order_id )[0]['attempts'] );
	}

	public function test_no_retry_after_the_last_attempt(): void {
		$this->set_settings( [ 'partner_id' => '12345', 'webhook_max_attempts' => 2 ] );
		$order_id    = $this->paid_ucp_order();
		$event_id    = 'order_created_' . $order_id;
		$this->reply = 500;
		Plugin::instance()->order_webhooks->execute_webhook_dispatch( $event_id, 2 );
		$this->assertFalse( as_next_scheduled_action( OrderWebhooks::ACTION_HOOK, [ 'event_id' => $event_id, 'attempt' => 3 ], 'cucp' ) );
	}

	public function test_max_attempts_and_endpoint_settings(): void {
		$this->set_settings( [ 'partner_id' => '12345', 'webhook_max_attempts' => 99 ] );
		$this->assertSame( 10, OrderWebhooks::max_attempts() );
		$this->set_settings( [ 'partner_id' => '' ] );
		$this->assertSame( '', OrderWebhooks::endpoint(), 'No partner id: not configured.' );
		$this->set_settings( [ 'partner_id' => 'p 1', 'webhook_url' => 'https://example.test/hook/{partner_id}' ] );
		$this->assertSame( 'https://example.test/hook/p%201', OrderWebhooks::endpoint() );
	}

	public function test_simulated_sandbox_orders_are_never_queued(): void {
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
}
