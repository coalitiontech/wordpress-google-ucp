<?php
/**
 * Step 6 against real Stripe TEST mode through the WooCommerce Stripe Gateway plugin.
 *
 * Not part of `composer test`. Run on demand with Stripe test keys in the environment:
 *     CUCP_STRIPE_TEST_SK=sk_test_... CUCP_STRIPE_TEST_PK=pk_test_... composer test:stripe-live
 * The bootstrap refuses anything but sk_test_/pk_test_ keys. Only api.stripe.com is reachable.
 *
 * @package Coalition\GoogleUCP
 * @group stripe-live
 */

use Coalition\GoogleUCP\PaymentHandler;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\SessionManager;
use Coalition\GoogleUCP\StripePaymentAdapter;

/**
 * @group stripe-live
 */
class Test_Stripe_Live extends Cucp_Test_Case {

	/** Unix time the test started (start of the List API window). */
	private int $started = 0;

	public function set_up(): void {
		parent::set_up();
		if ( '1' !== getenv( 'CUCP_STRIPE_LIVE' ) || property_exists( 'WC_Stripe_API', 'calls' ) ) {
			$this->markTestSkipped( 'Real Stripe test mode only: composer test:stripe-live with CUCP_STRIPE_TEST_SK / CUCP_STRIPE_TEST_PK.' );
		}
		$this->started = time();
		remove_all_filters( 'pre_http_request' );
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) {
				return 'api.stripe.com' === wp_parse_url( $url, PHP_URL_HOST ) ? $pre : new WP_Error( 'cucp_tests_no_http', 'Only api.stripe.com is allowed.' );
			},
			10,
			3
		);
		$this->set_settings( [ 'sandbox_mode' => 'no' ] );
	}

	/**
	 * Google Pay payment data wrapping a Stripe test token.
	 *
	 * @param string $tok Stripe test token.
	 * @return string
	 */
	private function gpay( string $tok ): string {
		return (string) wp_json_encode( [ 'id' => $tok, 'object' => 'token', 'type' => 'card' ] );
	}

	/**
	 * POST /complete.
	 *
	 * @param string $session_id Session id.
	 * @param string $token      Credential.
	 * @param string $handler    Handler id.
	 * @return array
	 */
	private function complete( string $session_id, string $token, string $handler = 'gpay' ): array {
		return $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $session_id . '/complete', $this->complete_body( $handler, $token ) )->get_data();
	}

	/**
	 * PaymentIntents of a session, from Stripe's List API (strongly consistent), the way the
	 * plugin confirms "not paid": every PaymentIntent created since the test started (minus
	 * StripePaymentAdapter::LIST_MARGIN for clock skew), matched on the session metadata.
	 * Stripe Search is not used: it is eventually consistent and made these checks flaky.
	 *
	 * @param string $session_id Session id.
	 * @return array
	 */
	private function intents_for( string $session_id ): array {
		$since   = $this->started - StripePaymentAdapter::LIST_MARGIN;
		$matches = [];
		$after   = '';
		for ( $page = 0; $page < 20; $page++ ) {
			$result = WC_Stripe_API::retrieve( 'payment_intents?limit=100&created[gte]=' . $since . ( '' !== $after ? '&starting_after=' . rawurlencode( $after ) : '' ) );
			$this->assertTrue( is_object( $result ) && empty( $result->error ) && isset( $result->data ) && is_array( $result->data ), 'Stripe List API call failed.' );
			foreach ( $result->data as $intent ) {
				if ( (string) ( $intent->metadata->cucp_session_id ?? '' ) === $session_id ) {
					$matches[] = $intent;
				}
			}
			$last = end( $result->data );
			if ( empty( $result->has_more ) || ! is_object( $last ) || empty( $last->id ) ) {
				return $matches;
			}
			$after = (string) $last->id;
		}
		$this->fail( 'Too many PaymentIntents in the window to list them all.' );
	}

	public function test_runs_in_stripe_test_mode_only(): void {
		$this->assertTrue( WC_Stripe_Mode::is_test() );
		$this->assertStringStartsWith( 'pk_test_', StripePaymentAdapter::publishable_key() );
		$this->assertTrue( ( new StripePaymentAdapter() )->is_available() );
	}

	public function test_google_pay_token_and_bare_token_are_charged(): void {
		$session = $this->create_ready_session();
		$data    = $this->complete( $session['id'], $this->gpay( 'tok_visa' ) );
		$this->assertSame( 'completed', $data['status'] );
		$order = wc_get_order( (int) $data['order']['id'] );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( 'stripe', $order->get_payment_method() );
		$this->assertStringStartsWith( 'pi_', (string) $order->get_meta( '_stripe_intent_id' ) );
		$this->assertStringStartsWith( 'ch_', $order->get_transaction_id() );

		$session = $this->create_ready_session();
		$this->assertSame( 'completed', $this->complete( $session['id'], 'tok_mastercard' )['status'] );
	}

	/**
	 * Stripe test tokens and the UCP message code each must produce.
	 *
	 * @return array
	 */
	public function decline_tokens(): array {
		return [
			'generic decline'    => [ 'tok_chargeDeclined', 'payment_declined' ],
			'insufficient funds' => [ 'tok_chargeDeclinedInsufficientFunds', 'payment_declined' ],
			'expired card'       => [ 'tok_chargeDeclinedExpiredCard', 'payment_declined' ],
			'3DS required'       => [ 'tok_threeDSecure2Required', 'payment_declined' ],
			'fraudulent'         => [ 'tok_chargeDeclinedFraudulent', 'rejected_for_fraud' ],
		];
	}

	/**
	 * @dataProvider decline_tokens
	 *
	 * @param string $token Stripe test token.
	 * @param string $code  Expected UCP code.
	 */
	public function test_declines_leave_no_order_and_the_session_retryable( string $token, string $code ): void {
		$session = $this->create_ready_session();
		$before  = $this->count_orders();
		$data    = $this->complete( $session['id'], $this->gpay( $token ) );

		$this->assertSame( $code, $data['messages'][0]['code'] ?? '' );
		$this->assertSame( $before, $this->count_orders() );
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, Plugin::instance()->session_manager->get_session( $session['id'] )['status'] );

		if ( 'payment_declined' === $code ) {
			$this->assertSame( 'completed', $this->complete( $session['id'], $this->gpay( 'tok_visa' ) )['status'], 'Retry with a good card succeeds.' );
		}
	}

	public function test_unknown_handler_creates_no_payment_intent(): void {
		$session = $this->create_ready_session();
		$data    = $this->complete( $session['id'], 'tok_visa', 'stripe' );
		$this->assertSame( 'payment_ineligible', $data['messages'][0]['code'] ?? '' );
		$this->assertCount( 0, $this->intents_for( $session['id'] ) );
	}

	public function test_crash_after_charge_is_recovered_without_a_second_charge(): void {
		global $wpdb;
		$session = $this->create_ready_session();
		// The order the crashed attempt created: same total and currency as the charge (the plugin
		// links a PaymentIntent only if its amount and currency match the order).
		$pending = wc_create_order();
		$pending->update_meta_data( '_cucp_session_id', $session['id'] );
		$pending->set_currency( 'USD' );
		$pending->set_total( 25 );
		$pending->save();
		$first = ( new StripePaymentAdapter() )->charge( 'tok_visa', 25.0, 'USD', $pending, [ 'session_id' => $session['id'] ] );
		$this->assertTrue( $first['success'] );

		Plugin::instance()->session_manager->claim_for_completion( $session['id'], SessionManager::STATUS_READY_FOR_COMPLETE );
		$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 300 ) ], [ 'session_id' => $session['id'] ] );

		// The PaymentIntent id was saved on the order before the confirm.
		$this->assertStringStartsWith( 'pi_', (string) wc_get_order( $pending->get_id() )->get_meta( StripePaymentAdapter::INTENT_META ) );
		$this->assertCount( 1, $this->intents_for( $session['id'] ), 'The List API sees the earlier PaymentIntent.' );

		// Reconciliation fetches that PaymentIntent by id and completes the session on the kept
		// order: no new order, no second charge.
		$before = $this->count_orders();
		$data   = $this->complete( $session['id'], $this->gpay( 'tok_amex' ) );
		$order  = wc_get_order( (int) $data['order']['id'] );
		$this->assertSame( 'completed', $data['status'] );
		$this->assertSame( $pending->get_id(), $order->get_id(), 'The charged order is kept.' );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( $first['transaction_id'], $order->get_transaction_id() );
		$this->assertSame( $before, $this->count_orders() );
		$this->assertCount( 1, $this->intents_for( $session['id'] ), 'No second PaymentIntent.' );
	}

	public function test_a_lost_confirm_response_is_reconciled_by_id_without_a_second_charge(): void {
		$session = $this->create_ready_session();
		// Stripe charges, but the answer to the confirm never arrives (timeout after the charge).
		$lose = static function ( $response, $args, $url ) {
			return str_ends_with( (string) wp_parse_url( (string) $url, PHP_URL_PATH ), '/confirm' ) ? new WP_Error( 'http_request_failed', 'Simulated timeout after Stripe charged.' ) : $response;
		};
		add_filter( 'http_response', $lose, 10, 3 );
		$first = $this->complete( $session['id'], $this->gpay( 'tok_visa' ) );
		remove_filter( 'http_response', $lose, 10 );

		$this->assertSame( SessionManager::STATUS_COMPLETE_IN_PROGRESS, $first['status'], 'Outcome unknown: the claim is kept.' );
		$orders = PaymentHandler::unpaid_orders( $session['id'] );
		$this->assertCount( 1, $orders );
		$intent_id = (string) $orders[0]->get_meta( StripePaymentAdapter::INTENT_META );
		$this->assertStringStartsWith( 'pi_', $intent_id, 'The id was saved before the confirm.' );
		$this->assertSame( 'succeeded', (string) WC_Stripe_API::retrieve( 'payment_intents/' . $intent_id )->status, 'Stripe did charge.' );

		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() - 5 ) ], [ 'session_id' => $session['id'] ] );
		$data = $this->complete( $session['id'], $this->gpay( 'tok_mastercard' ) );

		$this->assertSame( 'completed', $data['status'] );
		$this->assertSame( $orders[0]->get_id(), (int) $data['order']['id'], 'The kept order is marked paid.' );
		$this->assertSame( $intent_id, (string) wc_get_order( $orders[0]->get_id() )->get_meta( '_stripe_intent_id' ) );
		$this->assertCount( 1, $this->intents_for( $session['id'] ), 'No second PaymentIntent.' );
	}

	public function test_order_details_reach_stripe_and_same_key_retries_are_accepted(): void {
		update_option( 'blogname', 'Laser &amp; Co' );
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
					'email'      => 'ucp-live-test@example.org',
					'first_name' => 'Live',
					'last_name'  => 'Tester',
				],
			]
		);
		// Every POST to Stripe, to replay it with the same idempotency key afterwards.
		$posts = [];
		$spy   = static function ( $args, $url ) use ( &$posts ) {
			if ( 'POST' === ( $args['method'] ?? '' ) && 'api.stripe.com' === wp_parse_url( (string) $url, PHP_URL_HOST ) ) {
				$posts[] = [ (string) $url, $args ];
			}
			return $args;
		};
		add_filter( 'http_request_args', $spy, 999, 2 );
		$data = $this->complete( $session['id'], $this->gpay( 'tok_visa' ) );
		// The order details are added in the background after the answer (Action Scheduler).
		$jobs = as_get_scheduled_actions(
			[
				'hook'     => StripePaymentAdapter::DESCRIBE_HOOK,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			],
			'ids'
		);
		$this->assertCount( 1, $jobs );
		foreach ( $jobs as $job ) {
			ActionScheduler::runner()->process_action( (int) $job );
		}
		remove_filter( 'http_request_args', $spy, 999 );

		$this->assertSame( 'completed', $data['status'] );
		$order  = wc_get_order( (int) $data['order']['id'] );
		$intent = WC_Stripe_API::retrieve( 'payment_intents/' . $order->get_meta( StripePaymentAdapter::INTENT_META ) );
		$this->assertSame( 'succeeded', (string) $intent->status );
		$this->assertSame( 'Laser & Co - Google UCP order #' . $order->get_order_number(), (string) $intent->description );
		$metadata = (array) $intent->metadata;
		$this->assertSame( (string) $order->get_id(), $metadata['order_id'] ?? '' );
		$this->assertSame( (string) $order->get_order_number(), $metadata['order_number'] ?? '' );
		$this->assertSame( get_site_url(), $metadata['site_url'] ?? '' );
		$this->assertSame( $session['id'], $metadata['ucp_session_id'] ?? '' );
		$this->assertSame( $session['id'], $metadata['cucp_session_id'] ?? '' );
		$this->assertSame( 'Live Tester', $metadata['customer_name'] ?? '' );
		$this->assertSame( 'ucp-live-test@example.org', $metadata['customer_email'] ?? '' );
		$this->assertEmpty( $intent->receipt_email ?? null, 'No Stripe receipt email.' );
		ksort( $metadata );
		fwrite( STDOUT, "\n[live] " . $intent->id . ' status=' . $intent->status . "\n[live] description: " . $intent->description . "\n[live] metadata: " . wp_json_encode( $metadata, JSON_UNESCAPED_SLASHES ) . "\n[live] receipt_email: " . wp_json_encode( $intent->receipt_email ?? null ) . "\n" );

		// Retries with the same keys: Stripe replays its saved answer (no idempotency_error).
		$replayed = 0;
		foreach ( $posts as [ $url, $args ] ) {
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			if ( str_ends_with( $path, '/confirm' ) ) {
				continue;
			}
			$response = wp_remote_request( $url, $args );
			$body     = json_decode( (string) wp_remote_retrieve_body( $response ) );
			$this->assertEmpty( $body->error ?? null, 'Retry of ' . $path . ' with the same key refused.' );
			$this->assertSame( 'true', (string) wp_remote_retrieve_header( $response, 'idempotent-replayed' ), $path . ' was not replayed.' );
			++$replayed;
			fwrite( STDOUT, '[live] retry with the same key: POST ' . $path . " -> replayed, no error\n" );
		}
		$this->assertSame( 2, $replayed, 'Create and details update replayed.' );
		$this->assertCount( 1, $this->intents_for( $session['id'] ), 'Still one PaymentIntent.' );
	}

	public function test_shipping_reaches_stripe_on_the_confirm(): void {
		$session = $this->create_ready_session();
		$order   = wc_create_order();
		$order->update_meta_data( '_cucp_session_id', $session['id'] );
		$order->set_address(
			[
				'first_name' => 'Live',
				'last_name'  => 'Tester',
				'address_1'  => '1 Test Street',
				'city'       => 'Los Angeles',
				'state'      => 'CA',
				'postcode'   => '90012',
				'country'    => 'US',
			],
			'shipping'
		);
		$order->set_billing_email( 'ucp-live-test@example.org' );
		$order->set_currency( 'USD' );
		$order->set_total( 25 );
		$order->save();

		$result = ( new StripePaymentAdapter() )->charge( $this->gpay( 'tok_visa' ), 25.0, 'USD', $order, [ 'session_id' => $session['id'] ] );
		$this->assertTrue( $result['success'] );
		$intent = WC_Stripe_API::retrieve( 'payment_intents/' . $order->get_meta( StripePaymentAdapter::INTENT_META ) );
		$this->assertSame( 'Live Tester', (string) $intent->shipping->name );
		$this->assertSame( 'Los Angeles', (string) $intent->shipping->address->city );
		$this->assertSame( 'US', (string) $intent->shipping->address->country );
		fwrite( STDOUT, "\n[live] " . $intent->id . ' shipping: ' . wp_json_encode( $intent->shipping, JSON_UNESCAPED_SLASHES ) . "\n" );
	}

	public function test_a_payment_intent_left_unconfirmed_is_cancelled_before_a_new_attempt(): void {
		$session = $this->create_ready_session();
		// The confirm never reaches Stripe (network error before sending).
		$block = static function ( $pre, $args, $url ) {
			return str_ends_with( (string) wp_parse_url( (string) $url, PHP_URL_PATH ), '/confirm' ) ? new WP_Error( 'http_request_failed', 'Simulated network error.' ) : $pre;
		};
		add_filter( 'pre_http_request', $block, 5, 3 );
		$first = $this->complete( $session['id'], $this->gpay( 'tok_visa' ) );
		remove_filter( 'pre_http_request', $block, 5 );
		$this->assertSame( SessionManager::STATUS_COMPLETE_IN_PROGRESS, $first['status'] );
		$intent_id = (string) PaymentHandler::unpaid_orders( $session['id'] )[0]->get_meta( StripePaymentAdapter::INTENT_META );

		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() - 5 ) ], [ 'session_id' => $session['id'] ] );
		$data = $this->complete( $session['id'], $this->gpay( 'tok_visa' ) );

		$this->assertSame( 'completed', $data['status'] );
		$this->assertSame( 'canceled', (string) WC_Stripe_API::retrieve( 'payment_intents/' . $intent_id )->status, 'The first PaymentIntent can no longer charge.' );
		$succeeded = array_filter( $this->intents_for( $session['id'] ), static fn( $i ) => 'succeeded' === $i->status );
		$this->assertCount( 1, $succeeded, 'One charge for the checkout.' );
	}
}
