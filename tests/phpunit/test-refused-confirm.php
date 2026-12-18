<?php
/**
 * Review round 4, finding A: a repeated create returns Stripe's ORIGINAL create response, so
 * its status says nothing about an earlier payment. When Stripe refuses the confirm (any error
 * but a card error), the PaymentIntent's live status decides: a PaymentIntent that was already
 * paid is linked, never treated as "nothing charged".
 *
 * Runs against the offline Stripe stubs (tests/phpunit/stubs), which replay saved responses per
 * idempotency key like Stripe: https://docs.stripe.com/api/idempotent_requests
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\StripePaymentAdapter;

class Test_Refused_Confirm extends Cucp_Test_Case {

	/** Session the attempts belong to (a real row: PaymentIntent ids are recorded on it). */
	private string $session = '';

	public function set_up(): void {
		parent::set_up();
		if ( ! property_exists( 'WC_Stripe_API', 'calls' ) ) {
			$this->markTestSkipped( 'Needs the Stripe stubs.' );
		}
		WC_Stripe_API::reset();
		WC_Stripe_Helper::$connected = true;
		$this->session               = (string) $this->create_ready_session()['id'];
	}

	public function tear_down(): void {
		if ( property_exists( 'WC_Stripe_API', 'calls' ) ) {
			WC_Stripe_API::reset();
		}
		parent::tear_down();
	}

	/** One attempt of the session: a new pending order (no earlier orders passed in). */
	private function charge( string $token, array $extra = [] ): array {
		$order = wc_create_order();
		$order->update_meta_data( '_cucp_session_id', $this->session );
		$order->save();
		return ( new StripePaymentAdapter() )->charge(
			$token,
			25.0,
			'USD',
			$order,
			$extra + [
				'session_id' => $this->session,
				'attempt'    => 1,
			]
		);
	}

	public function test_the_stub_replays_the_original_create_response_like_stripe(): void {
		$first = $this->charge( 'tok_visa' );
		$this->assertTrue( $first['success'] );

		// Same attempt key, same parameters: Stripe returns the saved create response.
		$key    = StripePaymentAdapter::attempt_key( $this->session, 1, 2500, 'USD' );
		$filter = static fn() => $key;
		add_filter( 'wc_stripe_idempotency_key', $filter, 99 );
		$replay = WC_Stripe_API::request( WC_Stripe_API::creates()[0][1], 'payment_intents' );
		$other  = WC_Stripe_API::request( [ 'amount' => 999 ] + WC_Stripe_API::creates()[0][1], 'payment_intents' );
		remove_filter( 'wc_stripe_idempotency_key', $filter, 99 );

		$this->assertSame( 'pi_stub_1', $replay->id );
		$this->assertSame( 'requires_payment_method', $replay->status, 'The original response, although the PaymentIntent succeeded since.' );
		$this->assertSame( 'idempotency_error', $other->error->type, 'Same key, other parameters.' );
	}

	public function test_a_refused_confirm_of_a_paid_payment_intent_links_it_without_a_second_charge(): void {
		// Attempt 1 created its PaymentIntent but stopped before the confirm.
		$this->charge( 'tok_visa', [ 'can_charge' => static fn() => false ] );
		$this->assertSame( 'requires_payment_method', WC_Stripe_API::$intents['pi_stub_1']->status );

		// The same attempt again, with a new single-use token. Its lookup sees an unpaid
		// PaymentIntent; then another process confirms it before this request's create. The create
		// replays the original response (requires_payment_method), Stripe refuses the confirm, and
		// the live status decides.
		WC_Stripe_API::$on_request = static function ( string $api ) {
			if ( 'payment_intents' === $api && 'requires_payment_method' === WC_Stripe_API::$intents['pi_stub_1']->status ) {
				WC_Stripe_API::charge_intent( 'pi_stub_1' );
			}
		};
		$result = $this->charge( 'tok_mastercard' );

		$this->assertTrue( $result['success'], 'Linked, not "nothing charged".' );
		$this->assertTrue( $result['reused'] );
		$this->assertSame( 'ch_stub_1', $result['transaction_id'] );
		$this->assertFalse( $result['advance_attempt'] ?? false );
		$this->assertCount( 1, WC_Stripe_API::confirms(), 'One confirm, refused.' );
		$this->assertCount( 1, WC_Stripe_API::$intents, 'One PaymentIntent.' );
		$this->assertSame( [], WC_Stripe_API::cancels(), 'The caller\'s own attempt is not cancelled by its lookup.' );
	}

	public function test_a_paid_payment_intent_recorded_on_the_session_is_linked_before_any_confirm(): void {
		// Attempt 1 charged, but the response was lost and its order is not passed in (deleted).
		WC_Stripe_API::$throw_after_charge = true;
		$lost                              = $this->charge( 'tok_visa' );
		WC_Stripe_API::$throw_after_charge = false;
		$this->assertTrue( $lost['unknown'] );

		$result = $this->charge( 'tok_mastercard' );

		$this->assertTrue( $result['success'] );
		$this->assertTrue( $result['reused'] );
		$this->assertSame( 0, $result['source_order_id'] );
		$this->assertCount( 1, WC_Stripe_API::confirms(), 'Found by id from the session record: no second confirm.' );
	}

	public function test_a_repeat_with_the_same_token_gets_the_saved_success(): void {
		WC_Stripe_API::$throw_after_charge = true;
		$this->charge( 'tok_visa' );
		WC_Stripe_API::$throw_after_charge = false;

		$result = $this->charge( 'tok_visa' );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'ch_stub_1', $result['transaction_id'] );
	}

	public function test_a_refused_confirm_of_a_cancelled_payment_intent_is_nothing_charged(): void {
		$this->charge( 'tok_visa', [ 'can_charge' => static fn() => false ] );
		WC_Stripe_API::request( [], 'payment_intents/pi_stub_1/cancel' );

		$result = $this->charge( 'tok_visa' );

		$this->assertFalse( $result['success'] );
		$this->assertFalse( $result['unknown'] );
		$this->assertTrue( $result['advance_attempt'], 'Cancelled: the next attempt gets a new key.' );
		$this->assertSame( 'payment_intent_canceled', $result['error_code'] );
	}

	public function test_an_invalid_request_whose_payment_intent_cannot_be_read_is_unknown(): void {
		WC_Stripe_API::$next  = (object) [ 'error' => (object) [ 'type' => 'invalid_request_error', 'code' => 'parameter_invalid' ] ];
		WC_Stripe_API::$by_id = [ 'pi_stub_1' => (object) [ 'error' => (object) [ 'type' => 'api_error' ] ] ];

		$result = $this->charge( 'tok_visa' );

		$this->assertFalse( $result['success'] );
		$this->assertTrue( $result['unknown'], 'Never "nothing charged" without reading the PaymentIntent.' );
	}

	public function test_an_invalid_request_on_an_unpaid_payment_intent_is_nothing_charged(): void {
		WC_Stripe_API::$next = (object) [ 'error' => (object) [ 'type' => 'invalid_request_error', 'code' => 'parameter_invalid' ] ];

		$result = $this->charge( 'tok_visa' );

		$this->assertFalse( $result['unknown'] );
		$this->assertTrue( $result['advance_attempt'] );
		$this->assertSame( 'parameter_invalid', $result['error_code'] );
	}

	public function test_an_api_error_on_an_unpaid_payment_intent_stays_unknown(): void {
		WC_Stripe_API::$next = (object) [ 'error' => (object) [ 'type' => 'api_error', 'code' => 'api_error' ] ];

		$result = $this->charge( 'tok_visa' );

		$this->assertTrue( $result['unknown'], 'Stripe may still be running the request.' );
	}

	public function test_a_card_decline_is_a_decline_without_a_lookup(): void {
		WC_Stripe_API::$next = (object) [ 'error' => (object) [ 'type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'generic_decline' ] ];

		$result = $this->charge( 'tok_visa' );

		$this->assertTrue( $result['is_decline'] );
		$this->assertSame( [], WC_Stripe_API::$paths );
		$this->assertSame( 'requires_payment_method', WC_Stripe_API::$intents['pi_stub_1']->status );
	}
}
