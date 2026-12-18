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
	 * Charges a linked payment must not have.
	 *
	 * @return array
	 */
	public function kept_money_problems(): array {
		return [
			'fully refunded' => [ [ 'refunded' => true, 'amount_refunded' => 2500 ] ],
			'partly refunded' => [ [ 'amount_refunded' => 100 ] ],
			'disputed'       => [ [ 'disputed' => true ] ],
		];
	}

	/**
	 * @dataProvider kept_money_problems
	 *
	 * @param array $charge Charge fields.
	 */
	public function test_a_refunded_or_disputed_payment_is_never_linked_at_complete( array $charge ): void {
		[ $session ]                        = $this->charged_after_release();
		WC_Stripe_API::$charges['ch_stub_1'] = $charge;
		$before                             = $this->count_orders();

		$data = $this->complete( $session['id'], 'tok_mastercard' );

		$this->assertSame( SessionManager::STATUS_COMPLETE_IN_PROGRESS, $data['status'], 'Unknown: neither linked nor charged again; kept for the merchant.' );
		$this->assertCount( 1, WC_Stripe_API::confirms(), 'No new charge.' );
		$this->assertSame( [], $this->orders_with_stripe_intent( 'pi_stub_1' ) );
		$this->assertNull( SessionManager::find_paid_order( $session['id'] ) );
		$this->assertSame( $before + 1, $this->count_orders(), 'Only the kept unknown-outcome order was added.' );
	}

	/**
	 * @dataProvider kept_money_problems
	 *
	 * @param array $charge Charge fields.
	 */
	public function test_a_refunded_or_disputed_payment_is_never_linked_by_reconciliation( array $charge ): void {
		$session                           = $this->create_ready_session();
		WC_Stripe_API::$throw_after_charge = true;
		$this->complete( $session['id'] );
		WC_Stripe_API::$throw_after_charge   = false;
		WC_Stripe_API::$charges['ch_stub_1'] = $charge;
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() - 5 ) ], [ 'session_id' => $session['id'] ] );

		$this->assertSame( 'unknown', Plugin::instance()->session_manager->recover_stuck_session( $session['id'] ) );
		$this->assertSame( SessionManager::STATUS_COMPLETE_IN_PROGRESS, $this->status( $session['id'] ) );
		$this->assertFalse( PaymentHandler::unpaid_orders( $session['id'] )[0]->is_paid() );
	}

	public function test_a_legacy_search_hit_is_checked_for_refunds_too(): void {
		$session = $this->create_ready_session();
		$prior   = wc_create_order();
		$prior->update_meta_data( '_cucp_session_id', $session['id'] );
		$prior->save();
		WC_Stripe_API::$found              = $this->stripe_intent( $session, 'pi_prev' );
		WC_Stripe_API::$charges['ch_prev'] = [ 'refunded' => true, 'amount_refunded' => 2500 ];

		$data = $this->complete( $session['id'] );

		$this->assertSame( SessionManager::STATUS_COMPLETE_IN_PROGRESS, $data['status'] );
		$this->assertCount( 0, WC_Stripe_API::confirms() );
	}
}
