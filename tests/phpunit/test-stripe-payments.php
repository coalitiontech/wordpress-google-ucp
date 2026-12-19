<?php
/**
 * Step 6: Google Pay through the WooCommerce Stripe Gateway, against the offline Stripe stubs
 * (tests/phpunit/stubs). Real Stripe test mode: tests/phpunit/live (composer test:stripe-live).
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\PaymentHandler;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\StripePaymentAdapter;

class Test_Stripe_Payments extends Cucp_Test_Case {

	public function set_up(): void {
		parent::set_up();
		if ( ! property_exists( 'WC_Stripe_API', 'calls' ) ) {
			$this->markTestSkipped( 'The real Stripe plugin is loaded (CUCP_STRIPE_LIVE=1); these tests need the stubs.' );
		}
		WC_Stripe_API::reset();
		WC_Stripe_Helper::$connected = true;
	}

	public function tear_down(): void {
		if ( property_exists( 'WC_Stripe_API', 'calls' ) ) {
			WC_Stripe_API::reset();
		}
		parent::tear_down();
	}

	/**
	 * Google Pay payment data whose token is a Stripe token (as Google Pay returns it for gateway "stripe").
	 *
	 * @param string $tok Stripe token id.
	 * @return string
	 */
	private function gpay_token( string $tok ): string {
		return (string) wp_json_encode( [ 'id' => $tok, 'object' => 'token', 'card' => [ 'last4' => '4242' ] ] );
	}

	/**
	 * POST /complete.
	 *
	 * @param string $session_id Session id.
	 * @param string $token      Credential token.
	 * @param string $handler    Handler id.
	 * @return array
	 */
	private function complete( string $session_id, string $token, string $handler = 'gpay' ): array {
		return $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $session_id . '/complete', $this->complete_body( $handler, $token ) )->get_data();
	}

	/**
	 * First message code and severity.
	 *
	 * @param array $data Response.
	 * @return string
	 */
	private function message( array $data ): string {
		return ( $data['messages'][0]['code'] ?? '-' ) . '/' . ( $data['messages'][0]['severity'] ?? '-' );
	}

	public function test_credential_parsing_accepts_google_pay_json_and_bare_tokens_only(): void {
		$this->assertSame( 'tok_abc', StripePaymentAdapter::stripe_token_from_credential( $this->gpay_token( 'tok_abc' ) ) );
		$this->assertSame( 'tok_x1', StripePaymentAdapter::stripe_token_from_credential( 'tok_x1' ) );
		$this->assertSame( 'pm_card_visa', StripePaymentAdapter::stripe_token_from_credential( 'pm_card_visa' ) );
		$this->assertSame( '', StripePaymentAdapter::stripe_token_from_credential( '{"x":1}' ) );
		$this->assertSame( '', StripePaymentAdapter::stripe_token_from_credential( 'garbage' ) );
		$this->assertSame( '', StripePaymentAdapter::stripe_token_from_credential( 'tok_"; DROP' ) );
	}

	public function test_profile_advertises_stripe_tokenization_with_the_test_publishable_key(): void {
		$profile = Plugin::instance()->discovery->get_profile_data();
		$spec    = $profile['ucp']['payment_handlers']['com.google.pay'][0]['config']['allowed_payment_methods'][0]['tokenization_specification'];
		$this->assertSame( 'PAYMENT_GATEWAY', $spec['type'] );
		$this->assertSame( 'stripe', $spec['parameters']['gateway'] );
		$this->assertSame( '2018-10-31', $spec['parameters']['stripe:version'] );
		$this->assertSame( 'pk_test_stub123', $spec['parameters']['stripe:publishableKey'] );
	}

	public function test_successful_charge_creates_a_paid_stripe_order_with_a_deterministic_idempotency_key(): void {
		$session = $this->create_ready_session();
		$data    = $this->complete( $session['id'], $this->gpay_token( 'tok_ok' ) );

		$this->assertSame( 'completed', $data['status'] );
		$order = wc_get_order( (int) $data['order']['id'] );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( 'stripe', $order->get_payment_method() );
		$this->assertSame( 'ch_stub_1', $order->get_transaction_id() );
		$this->assertSame( 'pi_stub_1', $order->get_meta( '_stripe_intent_id' ) );

		// Created unconfirmed (no payment method, no charge), its id saved, the order's details
		// added (no money moves), then confirmed.
		$this->assertCount( 3, WC_Stripe_API::$calls );
		$this->assertSame( 'payment_intents/pi_stub_1', WC_Stripe_API::$calls[1][0] );
		[ $api, $request, $key ] = WC_Stripe_API::$calls[0];
		$this->assertSame( 'payment_intents', $api );
		$this->assertSame( 2500, $request['amount'] );
		$this->assertSame( 'usd', strtolower( (string) $request['currency'] ) );
		$this->assertArrayNotHasKey( 'confirm', $request );
		$this->assertArrayNotHasKey( 'payment_method_data', $request, 'The create carries no card.' );
		$this->assertSame( $session['id'], $request['metadata']['cucp_session_id'] );
		$this->assertArrayNotHasKey( 'receipt_email', $request );
		$this->assertStringStartsWith( 'cucp-' . $session['id'] . '-a1-', $key );
		[ $api, $request, $confirm_key ] = WC_Stripe_API::$calls[2];
		$this->assertSame( 'payment_intents/pi_stub_1/confirm', $api );
		$this->assertSame( 'tok_ok', $request['payment_method_data']['card']['token'] );
		$this->assertSame( 'true', $request['error_on_requires_action'] );
		$this->assertStringStartsWith( $key . '-c', $confirm_key );
		$this->assertSame( 'pi_stub_1', $order->get_meta( '_cucp_stripe_intent' ) );
	}

	public function test_card_decline_is_recoverable_deletes_the_unpaid_order_and_logs_it(): void {
		$logger = new Cucp_Recording_Logger();
		$prop   = new ReflectionProperty( PaymentHandler::class, 'logger' );
		$old    = $prop->getValue( Plugin::instance()->payment_handler );
		$prop->setValue( Plugin::instance()->payment_handler, $logger );

		$session = $this->create_ready_session();
		$before  = $this->count_orders();
		WC_Stripe_API::$next = (object) [ 'error' => (object) [ 'type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'insufficient_funds', 'message' => 'Insufficient funds.' ] ];
		$data = $this->complete( $session['id'], $this->gpay_token( 'tok_bad' ) );
		$prop->setValue( Plugin::instance()->payment_handler, $old );

		$this->assertSame( 'payment_declined/recoverable', $this->message( $data ) );
		$this->assertSame( $before, $this->count_orders(), 'No orphan order after a decline.' );
		$this->assertSame( 'ready_for_complete', Plugin::instance()->session_manager->get_session( $session['id'] )['status'], 'Buyer can retry.' );

		$logged = array_values( array_filter( $logger->entries, static fn( $e ) => 'Payment attempt failed/declined' === $e[1] ) );
		$this->assertCount( 1, $logged );
		$this->assertSame( $session['id'], $logged[0][2]['session_id'] );
		$this->assertSame( 'insufficient_funds', $logged[0][2]['error_code'] );
		$this->assertSame( 2500, $logged[0][2]['amount_minor'] );
	}

	public function test_idempotency_key_follows_session_and_attempt_not_the_token(): void {
		$session = $this->create_ready_session();
		// Rate limit: Stripe did not run the request, so the attempt (and the key) stays.
		WC_Stripe_API::$next = (object) [ 'error' => (object) [ 'type' => 'rate_limit_error', 'code' => 'rate_limit', 'message' => 'x' ] ];
		$this->complete( $session['id'], $this->gpay_token( 'tok_same' ) );
		$this->complete( $session['id'], $this->gpay_token( 'tok_other' ) );
		// Decline: confirmed no charge, so the next attempt gets a new key.
		WC_Stripe_API::$next = (object) [ 'error' => (object) [ 'type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'generic_decline', 'message' => 'x' ] ];
		$this->complete( $session['id'], $this->gpay_token( 'tok_third' ) );
		WC_Stripe_API::$next = null;
		$this->assertSame( 'completed', $this->complete( $session['id'], $this->gpay_token( 'tok_fourth' ) )['status'] );

		$keys = array_column( WC_Stripe_API::creates(), 2 );
		$this->assertCount( 4, $keys );
		$this->assertSame( $keys[0], $keys[1], 'A new token does not change the key within an attempt.' );
		$this->assertSame( $keys[0], $keys[2] );
		$this->assertStringContainsString( '-a1-', $keys[0] );
		$this->assertStringContainsString( '-a2-', $keys[3], 'The attempt advances only after the decline.' );
		$this->assertCount( 4, WC_Stripe_API::confirms() );
		$this->assertCount( 2, WC_Stripe_API::$intents, 'One PaymentIntent per attempt: a new token reuses it.' );
	}

	public function test_technical_failures_are_payment_failed(): void {
		$session = $this->create_ready_session();
		$before  = $this->count_orders();

		WC_Stripe_API::$next = (object) [ 'error' => (object) [ 'type' => 'invalid_request_error', 'code' => 'api_key_expired', 'message' => 'Expired API key' ] ];
		$this->assertSame( 'payment_failed', $this->complete( $session['id'], $this->gpay_token( 'tok_a' ) )['messages'][0]['code'], 'Invalid key is not a decline.' );

		WC_Stripe_API::$next = (object) [ 'error' => (object) [ 'type' => 'authentication_error', 'code' => 'invalid_api_key', 'message' => 'x' ] ];
		$this->assertSame( 'payment_failed', $this->complete( $session['id'], $this->gpay_token( 'tok_b' ) )['messages'][0]['code'], 'Bad keys are not a decline.' );
		WC_Stripe_API::$next = null;

		$calls = count( WC_Stripe_API::$calls );
		$this->assertSame( 'payment_failed', $this->complete( $session['id'], 'garbage' )['messages'][0]['code'], 'Unreadable credential.' );
		$this->assertCount( $calls, WC_Stripe_API::$calls, 'Unreadable credential is never sent to Stripe.' );
		$this->assertSame( $before, $this->count_orders() );
	}

	public function test_three_ds_required_is_a_recoverable_decline(): void {
		$session             = $this->create_ready_session();
		WC_Stripe_API::$next = (object) [ 'id' => 'pi_3ds', 'status' => 'requires_action' ];
		$this->assertSame( 'payment_declined/recoverable', $this->message( $this->complete( $session['id'], $this->gpay_token( 'tok_3ds' ) ) ) );
	}

	public function test_fraudulent_decline_is_rejected_for_fraud(): void {
		$session             = $this->create_ready_session();
		WC_Stripe_API::$next = (object) [ 'error' => (object) [ 'type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'fraudulent', 'message' => 'x' ] ];
		$this->assertSame( 'rejected_for_fraud', $this->complete( $session['id'], $this->gpay_token( 'tok_f' ) )['messages'][0]['code'] );
	}

	public function test_unknown_handler_is_payment_ineligible_and_never_reaches_stripe(): void {
		$session = $this->create_ready_session();
		$data    = $this->complete( $session['id'], 'tok_ok', 'stripe' );
		$this->assertSame( 'payment_ineligible/recoverable', $this->message( $data ) );
		$this->assertCount( 0, WC_Stripe_API::$calls );
	}

	public function test_stripe_not_connected_and_sandbox_off_is_payment_failed_without_a_call(): void {
		WC_Stripe_Helper::$connected = false;
		$session                     = $this->create_ready_session();
		$this->assertSame( 'payment_failed', $this->complete( $session['id'], $this->gpay_token( 'tok_ok' ) )['messages'][0]['code'] );
		$this->assertCount( 0, WC_Stripe_API::$calls );
	}

	public function test_earlier_succeeded_payment_intent_is_linked_instead_of_charging_again(): void {
		$session = $this->create_ready_session();
		$prior   = wc_create_order();
		$prior->update_meta_data( '_cucp_session_id', $session['id'] );
		$prior->save();
		WC_Stripe_API::$found = $this->stripe_intent( $session, 'pi_prev' );

		$data  = $this->complete( $session['id'], $this->gpay_token( 'tok_new' ) );
		$order = wc_get_order( (int) $data['order']['id'] );

		$this->assertSame( 'completed', $data['status'] );
		$this->assertSame( 'ch_prev', $order->get_transaction_id() );
		$this->assertSame( 'pi_prev', $order->get_meta( '_stripe_intent_id' ) );
		$this->assertNotEmpty( $order->get_meta( '_cucp_reused_payment_intent' ) );
		$this->assertCount( 0, WC_Stripe_API::creates(), 'No second charge.' );
		$this->assertCount( 0, WC_Stripe_API::confirms(), 'No second charge.' );
		$this->assertSame( [ 'payment_intents/pi_prev' ], array_column( WC_Stripe_API::$calls, 0 ), 'Only the new order\'s details.' );
		$this->assertSame( 'cancelled', wc_get_order( $prior->get_id() )->get_status(), 'Superseded unpaid order is cancelled.' );
	}

	public function test_failed_lookup_after_an_earlier_attempt_fails_closed(): void {
		WC_Stripe_API::$search_fail = true;

		$with_prior = $this->create_ready_session();
		$prior      = wc_create_order();
		$prior->update_meta_data( '_cucp_session_id', $with_prior['id'] );
		$prior->save();
		$this->assertSame( 'payment_failed', $this->complete( $with_prior['id'], $this->gpay_token( 'tok_x' ) )['messages'][0]['code'] );
		$this->assertCount( 0, WC_Stripe_API::$calls, 'No charge when a double charge cannot be ruled out.' );

		$first_try = $this->create_ready_session();
		$searches  = WC_Stripe_API::$searches;
		$this->assertSame( 'completed', $this->complete( $first_try['id'], $this->gpay_token( 'tok_y' ) )['status'], 'First attempt: nothing to double-charge, so it charges.' );
		$this->assertCount( 1, WC_Stripe_API::confirms() );
		$this->assertSame( $searches, WC_Stripe_API::$searches, 'A first attempt makes no lookups.' );
	}
}
