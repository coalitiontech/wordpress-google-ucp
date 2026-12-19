<?php
/**
 * Google UCP orders: Stripe payment details (description, metadata, shipping) and how the order
 * is marked in WooCommerce (created_via, Order Attribution, note, Orders list filter).
 *
 * Runs against the offline Stripe stubs (tests/phpunit/stubs).
 *
 * @package Coalition\GoogleUCP
 */

use Automattic\WooCommerce\Internal\Orders\OrderAttributionController;
use Automattic\WooCommerce\Utilities\OrderUtil;
use Coalition\GoogleUCP\Admin\OrderListFilter;
use Coalition\GoogleUCP\OrderAttribution;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\SessionManager;
use Coalition\GoogleUCP\StripePaymentAdapter;

class Test_Order_Attribution extends Cucp_Test_Case {

	public function set_up(): void {
		parent::set_up();
		if ( ! property_exists( 'WC_Stripe_API', 'calls' ) ) {
			$this->markTestSkipped( 'Needs the Stripe stubs.' );
		}
		WC_Stripe_API::reset();
		WC_Stripe_Helper::$connected = true;
		update_option( 'blogname', 'Laser &amp; Co' );
	}

	public function tear_down(): void {
		if ( property_exists( 'WC_Stripe_API', 'calls' ) ) {
			WC_Stripe_API::reset();
		}
		unset( $_GET[ OrderListFilter::PARAM ] );
		parent::tear_down();
	}

	/** A ready session whose buyer has a name. */
	private function named_session(): array {
		$product = $this->create_virtual_product();
		$session = Plugin::instance()->session_manager->create_session(
			[
				'line_items' => [
					[
						'item'     => [ 'id' => (string) $product->get_id() ],
						'quantity' => 1,
					],
				],
				'buyer'      => [
					'email'      => 'jane.roe@example.org',
					'first_name' => 'Jane',
					'last_name'  => 'Roe',
				],
			]
		);
		$this->assertIsArray( $session );
		return $session;
	}

	private function complete( string $session_id, string $tok = 'tok_visa' ): array {
		$token = (string) wp_json_encode( [ 'id' => $tok, 'object' => 'token' ] );
		return $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $session_id . '/complete', $this->complete_body( 'gpay', $token ) )->get_data();
	}

	/**
	 * Run the queued background jobs that add order details to Stripe (through Action Scheduler,
	 * so the hook registration is covered too).
	 *
	 * @return int Jobs run.
	 */
	private function run_queued_describes(): int {
		$ids = as_get_scheduled_actions(
			[
				'hook'     => StripePaymentAdapter::DESCRIBE_HOOK,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			],
			'ids'
		);
		foreach ( $ids as $id ) {
			ActionScheduler::runner()->process_action( (int) $id );
		}
		return count( $ids );
	}

	/**
	 * Stripe refuses a key reused with other parameters: every request sent with one key must be
	 * identical (the stub answers idempotency_error otherwise; assert it never happened).
	 */
	private function assert_each_key_has_identical_params(): void {
		$by_key = [];
		foreach ( WC_Stripe_API::$calls as [ $api, $request, $key ] ) {
			if ( '' === $key ) {
				continue;
			}
			if ( isset( $by_key[ $key ] ) ) {
				$this->assertSame( $by_key[ $key ], [ $api, $request ], 'Idempotency key ' . $key . ' reused with other parameters.' );
			}
			$by_key[ $key ] = [ $api, $request ];
		}
	}

	public function test_stripe_payment_gets_the_store_order_and_customer_details_but_no_receipt_email(): void {
		$session = $this->named_session();
		$data    = $this->complete( $session['id'] );
		$this->assertSame( 'completed', $data['status'] );
		$order = wc_get_order( (int) $data['order']['id'] );

		// The /complete call only creates and confirms: the details follow in the background.
		$this->assertSame( [ 'payment_intents', 'payment_intents/pi_stub_1/confirm' ], array_column( WC_Stripe_API::$calls, 0 ) );
		$this->assertCount( 0, WC_Stripe_API::updates() );
		$this->assertSame( 1, $this->run_queued_describes() );

		$updates = WC_Stripe_API::updates();
		$this->assertCount( 1, $updates );
		[ $api, $request, $key ] = $updates[0];
		$this->assertSame( 'payment_intents/pi_stub_1', $api );
		$this->assertSame( 'Laser & Co - Google UCP order #' . $order->get_order_number(), $request['description'] );
		$this->assertSame(
			[
				'order_id'       => (string) $order->get_id(),
				'order_number'   => (string) $order->get_order_number(),
				'site_url'       => get_site_url(),
				'ucp_session_id' => $session['id'],
				'customer_name'  => 'Jane Roe',
				'customer_email' => 'jane.roe@example.org',
			],
			$request['metadata']
		);
		$this->assertStringStartsWith( 'cucp-pi_stub_1-d', $key );

		// The create stays session-only.
		$this->assertSame( [ 'cucp_session_id', 'source' ], array_keys( WC_Stripe_API::creates()[0][1]['metadata'] ) );

		// Stripe merges metadata: the session id the reconciliation searches for stays.
		$intent = WC_Stripe_API::$intents['pi_stub_1'];
		$this->assertSame( $session['id'], $intent->metadata->cucp_session_id );
		$this->assertSame( (string) $order->get_order_number(), $intent->metadata->order_number );

		foreach ( WC_Stripe_API::$calls as [ , $sent ] ) {
			$this->assertArrayNotHasKey( 'receipt_email', $sent, 'No Stripe receipt on top of the WooCommerce emails.' );
		}
		$this->assert_each_key_has_identical_params();
	}

	public function test_a_retry_of_the_same_attempt_sends_identical_stripe_params_for_each_key(): void {
		$session = $this->named_session();
		$id      = $session['id'];
		// First try: the claim runs short during the Stripe calls, so nothing is confirmed and the
		// attempt is not advanced (no decline). Its order is deleted.
		$done                      = false;
		WC_Stripe_API::$on_request = static function ( string $api ) use ( $id, &$done ) {
			if ( ! $done && 'payment_intents' === $api ) {
				$done = true;
				global $wpdb;
				$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() + 30 ) ], [ 'session_id' => $id ] );
			}
		};
		$first                     = $this->complete( $id );
		WC_Stripe_API::$on_request = null;
		$this->assertSame( 'payment_failed', $first['messages'][0]['code'] ?? '' );
		$this->assertCount( 0, WC_Stripe_API::confirms() );

		// The retry: the same attempt key (create unchanged), a new order with another number.
		$second = $this->complete( $id );
		$this->assertSame( 'completed', $second['status'] );

		$creates = WC_Stripe_API::creates();
		$this->assertCount( 2, $creates );
		$this->assertSame( $creates[0][2], $creates[1][2], 'Same attempt key.' );
		$this->assertSame( $creates[0][1], $creates[1][1], 'Identical create params for the same key.' );
		$this->assertCount( 1, WC_Stripe_API::$intents, 'One PaymentIntent for the attempt.' );

		// Only the paid order's details go out (the first order was never paid).
		$this->assertSame( 1, $this->run_queued_describes() );
		$updates = WC_Stripe_API::updates();
		$this->assertCount( 1, $updates );
		$order = wc_get_order( (int) $second['order']['id'] );
		$this->assertSame( (string) $order->get_id(), $updates[0][1]['metadata']['order_id'] );
		$this->assertSame( (string) $order->get_order_number(), WC_Stripe_API::$intents['pi_stub_1']->metadata->order_number, 'The paid order is the one on the payment.' );

		$this->assertCount( 1, WC_Stripe_API::confirms(), 'Charged once.' );
		$this->assert_each_key_has_identical_params();
	}

	public function test_the_same_order_retried_sends_the_same_details_under_the_same_key(): void {
		$session = (string) $this->named_session()['id'];
		$order   = wc_create_order();
		$order->set_billing_first_name( 'Jane' );
		$order->set_billing_email( 'jane.roe@example.org' );
		$order->update_meta_data( '_cucp_session_id', $session );
		$order->save();

		$this->assertSame( StripePaymentAdapter::payment_details( $order, $session ), StripePaymentAdapter::payment_details( wc_get_order( $order->get_id() ), $session ) );

		$result = ( new StripePaymentAdapter() )->charge( 'tok_visa', 25.0, 'USD', $order, [ 'session_id' => $session, 'attempt' => 1 ] );
		$this->assertTrue( $result['success'] );
		$this->assertCount( 0, WC_Stripe_API::updates(), 'No details during the charge.' );
		$order->update_meta_data( '_stripe_intent_id', $result['meta']['_stripe_intent_id'] );
		$order->save();

		// The background job run twice (an Action Scheduler retry): the same request, the same key.
		$this->assertTrue( StripePaymentAdapter::run_describe( $order->get_id() ) );
		$this->assertTrue( StripePaymentAdapter::run_describe( $order->get_id() ) );

		$updates = WC_Stripe_API::updates();
		$this->assertCount( 2, $updates );
		$this->assertSame( $updates[0][1], $updates[1][1] );
		$this->assertSame( $updates[0][2], $updates[1][2], 'Same order, same details: same key.' );
		$this->assert_each_key_has_identical_params();
	}

	public function test_shipping_goes_on_the_confirm_and_its_key_covers_it(): void {
		$session = (string) $this->named_session()['id'];
		$order   = wc_create_order();
		$order->set_address(
			[
				'first_name' => 'Jane',
				'last_name'  => 'Roe',
				'address_1'  => '1 Test Street',
				'city'       => 'Los Angeles',
				'state'      => 'CA',
				'postcode'   => '90012',
				'country'    => 'US',
			],
			'shipping'
		);
		$order->set_billing_phone( '+15555550100' );
		$order->update_meta_data( '_cucp_session_id', $session );
		$order->save();

		$result = ( new StripePaymentAdapter() )->charge( 'tok_visa', 25.0, 'USD', $order, [ 'session_id' => $session, 'attempt' => 1 ] );
		$this->assertTrue( $result['success'] );

		[ , $confirm, $confirm_key ] = WC_Stripe_API::confirms()[0];
		$this->assertSame(
			[
				'name'    => 'Jane Roe',
				'address' => [
					'line1'       => '1 Test Street',
					'city'        => 'Los Angeles',
					'state'       => 'CA',
					'postal_code' => '90012',
					'country'     => 'US',
				],
				'phone'   => '+15555550100',
			],
			$confirm['shipping']
		);
		$attempt_key = StripePaymentAdapter::attempt_key( $session, 1, 2500, 'USD' );
		$this->assertSame( $attempt_key . '-c' . substr( hash( 'sha256', 'tok_visa' ), 0, 12 ) . '-s' . substr( hash( 'sha256', (string) wp_json_encode( $confirm['shipping'] ) ), 0, 12 ), $confirm_key );
		$this->assertArrayNotHasKey( 'receipt_email', $confirm );
		$this->assertSame( 'Jane Roe', WC_Stripe_API::$intents['pi_stub_1']->shipping['name'] );
		$this->assert_each_key_has_identical_params();
	}

	public function test_no_shipping_address_keeps_the_confirm_and_its_key_as_before(): void {
		$session = $this->named_session();
		$this->assertSame( 'completed', $this->complete( $session['id'] )['status'] );
		[ , $confirm, $confirm_key ] = WC_Stripe_API::confirms()[0];
		$this->assertArrayNotHasKey( 'shipping', $confirm );
		$this->assertSame( WC_Stripe_API::creates()[0][2] . '-c' . substr( hash( 'sha256', 'tok_visa' ), 0, 12 ), $confirm_key, 'The key of version 1.1.1.' );
	}

	public function test_a_failed_details_update_does_not_stop_the_payment_and_logs_no_customer_details(): void {
		$logged = [];
		$filter = static function ( $message ) use ( &$logged ) {
			$logged[] = (string) $message;
			return $message;
		};
		add_filter( 'woocommerce_logger_log_message', $filter, 10, 1 );
		WC_Stripe_API::$update_throw = true;

		$session = $this->named_session();
		$data    = $this->complete( $session['id'] );
		$this->assertSame( 1, $this->run_queued_describes() );
		remove_filter( 'woocommerce_logger_log_message', $filter, 10 );

		$this->assertSame( 'completed', $data['status'], 'The payment goes on.' );
		$this->assertCount( 1, WC_Stripe_API::confirms() );
		$this->assertCount( 1, WC_Stripe_API::updates(), 'Tried once.' );
		$this->assertTrue( wc_get_order( (int) $data['order']['id'] )->is_paid(), 'The order stays paid.' );
		$entry = implode( "\n", array_filter( $logged, static fn( $m ) => str_contains( $m, 'Order details could not be added' ) ) );
		$this->assertStringContainsString( 'pi_stub_1', $entry );
		$this->assertStringNotContainsString( 'jane.roe', $entry );
		$this->assertStringNotContainsString( 'Roe', $entry );
	}

	public function test_a_linked_earlier_payment_gets_the_new_orders_details(): void {
		$session = (string) $this->named_session()['id'];
		$adapter = new StripePaymentAdapter();
		$first   = wc_create_order();
		$first->update_meta_data( '_cucp_session_id', $session );
		$first->save();
		$this->assertTrue( $adapter->charge( 'tok_visa', 25.0, 'USD', $first, [ 'session_id' => $session, 'attempt' => 1 ] )['success'] );

		// The earlier order lost track of the payment; the next order links it, never charges again.
		$second = wc_create_order();
		$second->update_meta_data( '_cucp_session_id', $session );
		$second->save();
		$result = $adapter->charge( 'tok_visa', 25.0, 'USD', $second, [ 'session_id' => $session, 'attempt' => 1, 'prior_orders' => [ $first ] ] );

		$this->assertTrue( $result['success'] );
		$this->assertTrue( $result['reused'] );
		$this->assertCount( 1, WC_Stripe_API::confirms() );
		$this->assertCount( 0, WC_Stripe_API::updates(), 'No details during the charge.' );
		$second->update_meta_data( '_stripe_intent_id', $result['meta']['_stripe_intent_id'] );
		$second->save();
		$this->assertTrue( StripePaymentAdapter::run_describe( $second->get_id() ) );
		$this->assertSame( (string) $second->get_id(), WC_Stripe_API::$intents['pi_stub_1']->metadata->order_id );
		$this->assert_each_key_has_identical_params();
	}

	public function test_ucp_orders_are_created_via_google_ucp_with_attribution_and_a_note(): void {
		$session = $this->named_session();
		$data    = $this->complete( $session['id'] );
		$order   = wc_get_order( (int) $data['order']['id'] );

		$this->assertSame( 'google-ucp', $order->get_created_via() );
		$this->assertSame( 'utm', $order->get_meta( '_wc_order_attribution_source_type' ) );
		$this->assertSame( 'Google UCP', $order->get_meta( '_wc_order_attribution_utm_source' ) );
		$this->assertSame( 'ucp', $order->get_meta( '_wc_order_attribution_utm_medium' ) );

		// The Orders list's Origin column, as WooCommerce renders it.
		$controller = wc_get_container()->get( OrderAttributionController::class );
		$label      = new ReflectionMethod( $controller, 'get_origin_label' );
		$this->assertSame( 'Source: Google UCP', $label->invoke( $controller, 'utm', 'Google UCP' ) );

		$notes = array_map( static fn( $n ) => $n->content, wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );
		$this->assertContains( 'Placed via Google UCP (session ' . $session['id'] . ')', $notes );
	}

	public function test_attribution_already_on_an_order_is_kept(): void {
		$order = wc_create_order();
		$order->update_meta_data( '_wc_order_attribution_source_type', 'typein' );
		$order->save();

		OrderAttribution::tag( $order, 'sess-1' );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'typein', $order->get_meta( '_wc_order_attribution_source_type' ) );
		$this->assertSame( '', $order->get_meta( '_wc_order_attribution_utm_source' ) );
	}

	public function test_orders_list_filter_shows_only_google_ucp_orders(): void {
		$ucp = wc_create_order();
		$ucp->update_meta_data( '_cucp_session_id', 'sess-ucp' );
		$ucp->save();
		$other = wc_create_order();

		$filter = new OrderListFilter();
		$args   = [
			'limit'  => -1,
			'return' => 'ids',
			'type'   => 'shop_order',
		];
		$this->assertSame( $args, $filter->filter_hpos_query( $args ), 'Not selected: unchanged.' );

		$_GET[ OrderListFilter::PARAM ] = 'google-ucp';
		$this->assertSame( [ [ 'key' => '_cucp_session_id', 'compare' => 'EXISTS' ] ], $filter->filter_hpos_query( $args )['meta_query'] );
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			// HPOS list: wc_get_orders with the filtered arguments.
			$ids = wc_get_orders( $filter->filter_hpos_query( $args ) );
		} else {
			// Posts list: the admin's main WP_Query, narrowed in pre_get_posts.
			set_current_screen( 'edit-shop_order' );
			$query                  = new WP_Query();
			$GLOBALS['wp_the_query'] = $query;
			$ids                    = $query->query(
				[
					'post_type'   => 'shop_order',
					'post_status' => 'any',
					'fields'      => 'ids',
					'nopaging'    => true,
				]
			);
			set_current_screen( 'front' );
		}
		$this->assertContains( $ucp->get_id(), $ids );
		$this->assertNotContains( $other->get_id(), $ids );

		ob_start();
		$filter->render_hpos( 'shop_order', 'top' );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="cucp_origin"', $html );
		$this->assertMatchesRegularExpression( '/value="google-ucp"\s+selected/', $html );
	}
}
