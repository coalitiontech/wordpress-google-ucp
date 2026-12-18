<?php
/**
 * Review round 3, finding 2: a payment that succeeds after its checkout was released never puts
 * the Stripe plugin's _stripe_intent_id on the (cancelled) order, so the Stripe plugin cannot
 * auto-refund it; and a refunded or disputed charge is never linked as paid.
 *
 * Runs against the offline Stripe stubs (tests/phpunit/stubs).
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Admin\Diagnostics;
use Coalition\GoogleUCP\PaymentHandler;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\SessionManager;
use Coalition\GoogleUCP\StripePaymentAdapter;

class Test_Charge_After_Release extends Cucp_Test_Case {

	public function set_up(): void {
		parent::set_up();
		if ( ! property_exists( 'WC_Stripe_API', 'calls' ) ) {
			$this->markTestSkipped( 'Needs the Stripe stubs.' );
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

	private function complete( string $session_id, string $tok = 'tok_visa' ): array {
		$token = (string) wp_json_encode( [ 'id' => $tok, 'object' => 'token' ] );
		return $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $session_id . '/complete', $this->complete_body( 'gpay', $token ) )->get_data();
	}

	private function status( string $session_id ): string {
		return (string) Plugin::instance()->session_manager->get_session( $session_id )['status'];
	}

	/** Orders carrying the Stripe plugin's intent key (what its webhook handler looks up). */
	private function orders_with_stripe_intent( string $intent_id ): array {
		return wc_get_orders(
			[
				'limit'      => -1,
				'status'     => 'any',
				'meta_key'   => '_stripe_intent_id',
				'meta_value' => $intent_id,
			]
		);
	}

	/**
	 * A /complete whose confirm succeeds after another process cancelled the order and released
	 * the session (recovery decided "not paid" while the confirm was in flight).
	 *
	 * @return array{0: array, 1: int} Session and the cancelled order id.
	 */
	private function charged_after_release(): array {
		$session                   = $this->create_ready_session();
		$id                        = $session['id'];
		$order_id                  = 0;
		WC_Stripe_API::$on_request = static function ( string $api ) use ( $id, &$order_id ) {
			if ( ! str_ends_with( $api, '/confirm' ) || $order_id ) {
				return;
			}
			$order    = PaymentHandler::unpaid_orders( $id )[0];
			$order_id = $order->get_id();
			$order->update_status( 'cancelled' );
			global $wpdb;
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}cucp_sessions SET status = %s, version = version + 1 WHERE session_id = %s", SessionManager::STATUS_READY_FOR_COMPLETE, $id ) );
		};
		$data                      = $this->complete( $id );
		WC_Stripe_API::$on_request = null;
		$this->assertNotSame( 'completed', $data['status'] ?? '' );
		$this->assertSame( 'succeeded', WC_Stripe_API::$intents['pi_stub_1']->status, 'Stripe charged.' );
		return [ $session, $order_id ];
	}

	public function test_a_charge_after_release_never_gets_the_stripe_plugin_intent_key(): void {
		[ $session, $order_id ] = $this->charged_after_release();

		$order = wc_get_order( $order_id );
		$this->assertSame( 'cancelled', $order->get_status() );
		$this->assertSame( '', (string) $order->get_meta( '_stripe_intent_id' ), 'The Stripe plugin cannot find (and auto-refund) it.' );
		$this->assertSame( [], $this->orders_with_stripe_intent( 'pi_stub_1' ) );
		$this->assertSame( 'pi_stub_1', $order->get_meta( StripePaymentAdapter::INTENT_META ) );
		$this->assertSame( 'ch_stub_1', $order->get_meta( PaymentHandler::CHARGED_AFTER_RELEASE_META ) );
		$this->assertContains( $order_id, PaymentHandler::charged_after_release_orders(), 'Overview alert.' );

		// The next attempt links that payment: one charge, one paid order, the Stripe key on it only.
		$data = $this->complete( $session['id'], 'tok_mastercard' );
		$this->assertSame( 'completed', $data['status'] );
		$this->assertCount( 1, WC_Stripe_API::confirms(), 'No second charge.' );
		$linked = $this->orders_with_stripe_intent( 'pi_stub_1' );
		$this->assertCount( 1, $linked );
		$this->assertSame( (int) $data['order']['id'], $linked[0]->get_id() );
		$this->assertTrue( $linked[0]->is_paid() );
		$this->assertSame( (string) $linked[0]->get_id(), wc_get_order( $order_id )->get_meta( PaymentHandler::CHARGE_LINKED_META ) );
		$this->assertNotContains( $order_id, PaymentHandler::charged_after_release_orders(), 'Linked: the alert clears.' );
	}

	/**
	 * Charges a linked payment must not have, and that only the merchant can settle.
	 *
	 * @return array
	 */
	public function kept_money_problems(): array {
		return [
			'partly refunded' => [ [ 'amount_refunded' => 100 ], 'partly_refunded' ],
			'disputed'        => [ [ 'disputed' => true ], 'disputed' ],
			'refunded and disputed' => [ [ 'refunded' => true, 'amount_refunded' => 2500, 'disputed' => true ], 'disputed' ],
		];
	}

	/**
	 * @dataProvider kept_money_problems
	 *
	 * @param array  $charge Charge fields.
	 * @param string $reason Expected reason.
	 */
	public function test_a_refunded_or_disputed_payment_is_never_linked_at_complete( array $charge, string $reason ): void {
		[ $session ]                        = $this->charged_after_release();
		WC_Stripe_API::$charges['ch_stub_1'] = $charge;
		$before                             = $this->count_orders();

		$data = $this->complete( $session['id'], 'tok_mastercard' );

		$this->assertSame( SessionManager::STATUS_COMPLETE_IN_PROGRESS, $data['status'], 'Unknown: neither linked nor charged again; kept for the merchant.' );
		$this->assertCount( 1, WC_Stripe_API::confirms(), 'No new charge.' );
		$this->assertSame( [], $this->orders_with_stripe_intent( 'pi_stub_1' ) );
		$this->assertNull( SessionManager::find_paid_order( $session['id'] ) );
		$this->assertSame( $before + 1, $this->count_orders(), 'Only the kept unknown-outcome order was added.' );
		$this->assertSame( [ $session['id'] => $reason ], SessionManager::needs_merchant(), 'Waits for the merchant.' );
	}

	/**
	 * @dataProvider kept_money_problems
	 *
	 * @param array  $charge Charge fields.
	 * @param string $reason Expected reason.
	 */
	public function test_a_refunded_or_disputed_payment_is_never_linked_by_reconciliation( array $charge, string $reason ): void {
		$session                           = $this->create_ready_session();
		WC_Stripe_API::$throw_after_charge = true;
		$this->complete( $session['id'] );
		WC_Stripe_API::$throw_after_charge   = false;
		WC_Stripe_API::$charges['ch_stub_1'] = $charge;
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() - 5 ) ], [ 'session_id' => $session['id'] ] );

		$this->assertSame( 'needs_merchant', Plugin::instance()->session_manager->recover_stuck_session( $session['id'] ) );
		$this->assertSame( SessionManager::STATUS_COMPLETE_IN_PROGRESS, $this->status( $session['id'] ) );
		$this->assertFalse( PaymentHandler::unpaid_orders( $session['id'] )[0]->is_paid() );
		$this->assertSame( [ $session['id'] => $reason ], SessionManager::needs_merchant() );
	}

	public function test_a_legacy_search_hit_is_checked_for_refunds_too(): void {
		$session = $this->create_ready_session();
		$prior   = wc_create_order();
		$prior->update_meta_data( '_cucp_session_id', $session['id'] );
		$prior->save();
		WC_Stripe_API::$found              = $this->stripe_intent( $session, 'pi_prev' );
		WC_Stripe_API::$charges['ch_prev'] = [ 'amount_refunded' => 100 ];

		$data = $this->complete( $session['id'] );

		$this->assertSame( SessionManager::STATUS_COMPLETE_IN_PROGRESS, $data['status'] );
		$this->assertCount( 0, WC_Stripe_API::confirms() );
	}

	public function test_a_fully_refunded_legacy_payment_counts_as_nothing_paid(): void {
		$session = $this->create_ready_session();
		$prior   = wc_create_order();
		$prior->update_meta_data( '_cucp_session_id', $session['id'] );
		$prior->save();
		WC_Stripe_API::$found              = $this->stripe_intent( $session, 'pi_prev' );
		WC_Stripe_API::$listed             = [ WC_Stripe_API::$found ];
		WC_Stripe_API::$charges['ch_prev'] = [ 'refunded' => true, 'amount_refunded' => 2500 ];

		$data = $this->complete( $session['id'] );

		$this->assertSame( 'completed', $data['status'], 'The refunded payment kept nothing: charged anew.' );
		$this->assertCount( 1, WC_Stripe_API::confirms() );
	}

	/** Make the session's lock old enough for the sweep. */
	private function age_lock( string $session_id ): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() - 5 ) ], [ 'session_id' => $session_id ] );
	}

	public function test_a_fully_refunded_payment_counts_as_nothing_paid(): void {
		$session                           = $this->create_ready_session();
		WC_Stripe_API::$throw_after_charge = true;
		$this->complete( $session['id'] );
		WC_Stripe_API::$throw_after_charge   = false;
		WC_Stripe_API::$charges['ch_stub_1'] = [ 'refunded' => true, 'amount_refunded' => 2500 ];
		$this->age_lock( $session['id'] );

		$this->assertSame( 'released', Plugin::instance()->session_manager->recover_stuck_session( $session['id'] ), 'Nothing kept: not paid, the session is released.' );
		$this->assertSame( [], SessionManager::needs_merchant() );

		$data = $this->complete( $session['id'], 'tok_mastercard' );
		$this->assertSame( 'completed', $data['status'] );
		$this->assertCount( 2, WC_Stripe_API::confirms() );
		$this->assertSame( [], $this->orders_with_stripe_intent( 'pi_stub_1' ), 'The refunded payment is not linked.' );
		$this->assertCount( 1, $this->orders_with_stripe_intent( 'pi_stub_2' ) );
	}

	public function test_a_fully_refunded_charge_after_release_clears_its_alert(): void {
		[ $session, $order_id ]               = $this->charged_after_release();
		WC_Stripe_API::$charges['ch_stub_1'] = [ 'refunded' => true, 'amount_refunded' => 2500 ];

		$lookup = StripePaymentAdapter::lookup_orders_payment( $session['id'], PaymentHandler::session_orders( $session['id'] ) );

		$this->assertSame( 'none', $lookup['state'] );
		$this->assertSame( 'refunded', wc_get_order( $order_id )->get_meta( PaymentHandler::CHARGE_LINKED_META ) );
		$this->assertNotContains( $order_id, PaymentHandler::charged_after_release_orders() );
	}

	/** Run the Tools-tab "payment handled in Stripe, release" action as an administrator. */
	private function accept_payment_issue( string $session_id ): void {
		$user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $user )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $user );
		$_POST    = [
			'cucp_accept_payment_issue'  => $session_id,
			'cucp_release_session_nonce' => wp_create_nonce( 'cucp_release_session_action' ),
		];
		$_REQUEST = $_POST;
		( new Diagnostics( Plugin::instance()->discovery, Plugin::instance()->auth ) )->handle_log_actions();
		$_POST    = [];
		$_REQUEST = [];
	}

	public function test_a_partly_refunded_payment_waits_for_the_merchant_and_the_sweep_leaves_it_alone(): void {
		[ $session ]                         = $this->charged_after_release();
		$id                                  = $session['id'];
		WC_Stripe_API::$charges['ch_stub_1'] = [ 'amount_refunded' => 100 ];
		$this->complete( $id, 'tok_mastercard' );
		$this->assertSame( SessionManager::STATUS_COMPLETE_IN_PROGRESS, $this->status( $id ) );
		$this->assertSame( [ $id => 'partly_refunded' ], SessionManager::needs_merchant() );

		// The sweep skips it: no Stripe calls, every 5 minutes, for good.
		$this->age_lock( $id );
		$calls  = count( WC_Stripe_API::$paths ) + count( WC_Stripe_API::$calls );
		$counts = Plugin::instance()->session_manager->sweep();
		$this->assertSame( 1, $counts['needs_merchant'] ?? 0 );
		$this->assertSame( $calls, count( WC_Stripe_API::$paths ) + count( WC_Stripe_API::$calls ) );
		$this->assertSame( SessionManager::STATUS_COMPLETE_IN_PROGRESS, $this->status( $id ) );

		// The merchant refunds the rest or settles it in Stripe, then releases from the Tools tab.
		$this->accept_payment_issue( $id );
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, $this->status( $id ) );
		$this->assertSame( [], SessionManager::needs_merchant() );
		$accepted = wc_get_orders( [ 'limit' => -1, 'status' => 'any', 'meta_key' => StripePaymentAdapter::ACCEPTED_META, 'meta_value' => 'pi_stub_1' ] );
		$this->assertCount( 1, $accepted, 'Recorded on the order it was charged for.' );

		// The buyer can pay again: a new PaymentIntent, one paid order; the accepted one is not linked.
		$data = $this->complete( $id, 'tok_amex' );
		$this->assertSame( 'completed', $data['status'] );
		$this->assertCount( 2, WC_Stripe_API::confirms() );
		$this->assertSame( [], $this->orders_with_stripe_intent( 'pi_stub_1' ) );
		$this->assertCount( 1, $this->orders_with_stripe_intent( 'pi_stub_2' ) );
	}

	public function test_a_payment_of_another_amount_waits_for_the_merchant_instead_of_locking_for_good(): void {
		[ $session ] = $this->charged_after_release();
		$id          = $session['id'];
		// The payment that landed is for another amount than this checkout's order (review round 5,
		// finding 2: for example the total changed after the session was released).
		WC_Stripe_API::$intents['pi_stub_1']->amount = 3000;

		$this->complete( $id, 'tok_mastercard' );
		$this->assertSame( SessionManager::STATUS_COMPLETE_IN_PROGRESS, $this->status( $id ) );
		$this->assertSame( [ $id => 'amount' ], SessionManager::needs_merchant(), 'Listed for the merchant.' );

		// Not called every 5 minutes for good.
		$this->age_lock( $id );
		$calls = count( WC_Stripe_API::$paths ) + count( WC_Stripe_API::$calls );
		$this->assertSame( 1, Plugin::instance()->session_manager->sweep()['needs_merchant'] ?? 0 );
		$this->assertSame( $calls, count( WC_Stripe_API::$paths ) + count( WC_Stripe_API::$calls ) );

		// The merchant refunds it in Stripe and accepts it: the buyer can pay this checkout.
		$this->accept_payment_issue( $id );
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, $this->status( $id ) );
		$data = $this->complete( $id, 'tok_amex' );
		$this->assertSame( 'completed', $data['status'] );
		$this->assertCount( 1, $this->orders_with_stripe_intent( 'pi_stub_2' ) );
		$this->assertSame( [], $this->orders_with_stripe_intent( 'pi_stub_1' ) );
	}

	public function test_a_payment_of_another_checkout_on_this_order_is_for_the_merchant(): void {
		[ $session, $order_id ] = $this->charged_after_release();
		WC_Stripe_API::$intents['pi_stub_1']->metadata = (object) [ 'cucp_session_id' => 'another-checkout' ];

		$lookup = StripePaymentAdapter::lookup_orders_payment( $session['id'], [ wc_get_order( $order_id ) ] );

		$this->assertSame( 'unconfirmed', $lookup['state'] );
		$this->assertSame( 'other_session', $lookup['reason'] );
		$this->assertContains( 'other_session', PaymentHandler::MERCHANT_REASONS );
	}

	public function test_a_forced_release_during_the_confirm_never_flags_the_paid_order(): void {
		$session = $this->create_ready_session();
		$id      = $session['id'];
		$manager = Plugin::instance()->session_manager;
		$done    = false;
		// Stripe charges; meanwhile the merchant presses Release on the Tools tab: recovery finds
		// the payment and marks the order paid. Then this request's confirm answer arrives.
		WC_Stripe_API::$on_request = static function ( string $api ) use ( $id, $manager, &$done ) {
			if ( $done || ! str_ends_with( $api, '/confirm' ) ) {
				return;
			}
			$done = true;
			WC_Stripe_API::charge_intent( 'pi_stub_1' );
			$manager->recover_stuck_session( $id, true );
		};
		$this->complete( $id );
		WC_Stripe_API::$on_request = null;

		$this->assertSame( 'completed', $this->status( $id ) );
		$paid = $this->orders_with_stripe_intent( 'pi_stub_1' );
		$this->assertCount( 1, $paid );
		$this->assertTrue( $paid[0]->is_paid() );
		$this->assertSame( '', (string) $paid[0]->get_meta( PaymentHandler::CHARGED_AFTER_RELEASE_META ), 'Not flagged as charged after release.' );
		$this->assertNotContains( $paid[0]->get_id(), PaymentHandler::charged_after_release_orders(), 'No Overview alert.' );
		foreach ( wc_get_order_notes( [ 'order_id' => $paid[0]->get_id() ] ) as $note ) {
			$this->assertStringNotContainsString( 'refund it in Stripe', $note->content, 'No "refund it" note on a correctly paid order.' );
		}
		$this->assertCount( 1, WC_Stripe_API::$intents, 'One payment.' );
	}

	public function test_accepting_never_ignores_a_payment_that_kept_its_money(): void {
		[ $session ] = $this->charged_after_release();
		$id          = $session['id'];
		// Not refunded or disputed: accepting does nothing, and the release links the payment.
		Plugin::instance()->session_manager->claim_for_completion( $id, SessionManager::STATUS_READY_FOR_COMPLETE );

		$this->assertSame( 0, PaymentHandler::accept_payment_issues( $id ) );
	}
}
