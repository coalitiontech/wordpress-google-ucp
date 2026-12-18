<?php
/**
 * Every PaymentIntent of a checkout is recorded on the session row too (not only on its order),
 * so recovery checks Stripe by id even when the merchant deleted or trashed the order: "not paid"
 * is never decided for a recorded PaymentIntent without fetching it. A payment that went through
 * gets its order re-created and linked by recovery itself (review round 5, finding 1); when that
 * cannot be done safely, the session stays locked and the merchant is alerted.
 *
 * Runs against the offline Stripe stubs (tests/phpunit/stubs).
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\PaymentHandler;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\SessionManager;

class Test_Deleted_Order extends Cucp_Test_Case {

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

	/** Make the session's lock old enough to count as stuck. */
	private function age_lock( string $session_id ): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() - 5 ) ], [ 'session_id' => $session_id ] );
	}

	/** Orders carrying the Stripe plugin's intent key. */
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
	 * @return array
	 */
	public function removals(): array {
		return [
			'deleted' => [ true ],
			'trashed' => [ false ],
		];
	}

	/**
	 * @dataProvider removals
	 *
	 * @param bool $force Delete (true) or move to the trash (false).
	 */
	public function test_a_charge_whose_order_was_removed_is_linked_by_the_retry_not_charged_again( bool $force ): void {
		$session = $this->create_ready_session();
		$id      = $session['id'];
		// The charge went through but the response was lost: unknown outcome, order kept.
		WC_Stripe_API::$throw_after_charge = true;
		$this->complete( $id );
		WC_Stripe_API::$throw_after_charge = false;
		$this->assertSame( SessionManager::STATUS_COMPLETE_IN_PROGRESS, $this->status( $id ) );
		$this->assertSame( [ 'a1:pi_stub_1' ], SessionManager::payment_intent_tokens( $id ), 'Recorded on the session before the confirm.' );

		// The merchant removes the order. Then the buyer retries after the lock timeout.
		PaymentHandler::unpaid_orders( $id )[0]->delete( $force );
		$this->assertSame( [], PaymentHandler::unpaid_orders( $id ) );
		$this->age_lock( $id );

		$data = $this->complete( $id, 'tok_mastercard' );

		$this->assertSame( 'completed', $data['status'] );
		$this->assertCount( 1, WC_Stripe_API::confirms(), 'No second charge.' );
		$this->assertCount( 1, WC_Stripe_API::$intents );
		$linked = $this->orders_with_stripe_intent( 'pi_stub_1' );
		$this->assertCount( 1, $linked, 'The re-created order carries the earlier payment.' );
		$this->assertSame( (int) $data['order']['id'], $linked[0]->get_id() );
		$this->assertTrue( $linked[0]->is_paid() );
	}

	/** Webhook log rows of an order and event type. */
	private function queued( int $order_id, string $type ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cucp_webhook_logs WHERE wc_order_id = %d AND event_type = %s", $order_id, $type ) );
	}

	/** A charge whose response was lost, then its order deleted; the lock is stale. */
	private function paid_and_order_deleted(): string {
		$session                           = $this->create_ready_session();
		$id                                = $session['id'];
		WC_Stripe_API::$throw_after_charge = true;
		$this->complete( $id );
		WC_Stripe_API::$throw_after_charge = false;
		PaymentHandler::unpaid_orders( $id )[0]->delete( true );
		$this->age_lock( $id );
		return $id;
	}

	public function test_recovery_itself_recreates_the_order_and_links_the_payment(): void {
		$id = $this->paid_and_order_deleted();

		// The 5-minute sweep, with no /complete from the buyer.
		$counts = Plugin::instance()->session_manager->sweep();

		$this->assertSame( 1, $counts['completed'] ?? 0 );
		$this->assertSame( SessionManager::STATUS_COMPLETED, $this->status( $id ) );
		$linked = $this->orders_with_stripe_intent( 'pi_stub_1' );
		$this->assertCount( 1, $linked );
		$order = $linked[0];
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( $id, $order->get_meta( '_cucp_session_id' ) );
		$this->assertSame( '25.00', $order->get_total() );
		$this->assertSame( 1, $this->queued( $order->get_id(), 'order_created' ), 'Google gets the order.' );
		$this->assertCount( 1, WC_Stripe_API::confirms(), 'No second charge.' );
		$this->assertSame( [], SessionManager::needs_merchant() );
	}

	public function test_a_paid_checkout_that_no_longer_matches_stays_locked_and_alerts_the_merchant(): void {
		$id      = $this->paid_and_order_deleted();
		$session = Plugin::instance()->session_manager->get_session( $id );
		// The price changed since: an order now would not be the checkout the buyer paid for.
		$product = wc_get_product( (int) $session['line_items'][0]['item_id'] );
		$product->set_regular_price( '30' );
		$product->save();

		$this->assertSame( 'needs_merchant', Plugin::instance()->session_manager->recover_stuck_session( $id ) );

		$this->assertSame( SessionManager::STATUS_COMPLETE_IN_PROGRESS, $this->status( $id ), 'Locked: cannot be cancelled, expire or be deleted by retention.' );
		$this->assertSame( [ $id => 'paid_without_order' ], SessionManager::needs_merchant(), 'Overview alert and Tools tab.' );
		$this->assertSame( [], $this->orders_with_stripe_intent( 'pi_stub_1' ) );
		$this->assertSame( [], PaymentHandler::session_orders( $id ), 'No half-made order left behind.' );
		$cancel = $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $id . '/cancel', [] );
		$this->assertSame( 409, $cancel->get_status() );
		$this->assertSame( 1, Plugin::instance()->session_manager->sweep()['needs_merchant'] ?? 0, 'The sweep leaves it to the merchant.' );
		$this->assertCount( 1, WC_Stripe_API::confirms() );

		// The merchant refunds the payment in Stripe and releases the session: nothing kept, released.
		WC_Stripe_API::$charges['ch_stub_1'] = [ 'refunded' => true, 'amount_refunded' => 2500 ];
		$this->assertSame( 'released', Plugin::instance()->session_manager->recover_stuck_session( $id, true ) );
		$this->assertSame( [], SessionManager::needs_merchant() );
	}

	public function test_recovery_fetches_a_recorded_payment_intent_before_deciding_not_paid(): void {
		$session = $this->create_ready_session();
		$id      = $session['id'];
		// The confirm never reached Stripe (network error before sending): unknown, order kept.
		WC_Stripe_API::$throw = true;
		$this->complete( $id );
		WC_Stripe_API::$throw = false;
		PaymentHandler::unpaid_orders( $id )[0]->delete( true );
		$this->age_lock( $id );
		WC_Stripe_API::$paths = [];

		$this->assertSame( 'released', Plugin::instance()->session_manager->recover_stuck_session( $id ) );

		$this->assertContains( 'payment_intents/pi_stub_1?expand[]=latest_charge', WC_Stripe_API::$paths, 'Fetched by id although its order is gone.' );
		$this->assertCount( 1, WC_Stripe_API::cancels(), 'Cancelled before "not paid" was decided.' );
		$this->assertSame( 'canceled', WC_Stripe_API::$intents['pi_stub_1']->status );

		$data = $this->complete( $id, 'tok_mastercard' );
		$this->assertSame( 'completed', $data['status'] );
		$this->assertSame( 'succeeded', WC_Stripe_API::$intents['pi_stub_2']->status, 'A new attempt, a new PaymentIntent.' );
	}

	public function test_recovery_stays_unknown_when_a_recorded_payment_intent_cannot_be_read(): void {
		$session = $this->create_ready_session();
		$id      = $session['id'];
		WC_Stripe_API::$throw = true;
		$this->complete( $id );
		WC_Stripe_API::$throw = false;
		PaymentHandler::unpaid_orders( $id )[0]->delete( true );
		$this->age_lock( $id );
		WC_Stripe_API::$by_id = [ 'pi_stub_1' => (object) [ 'error' => (object) [ 'type' => 'api_error' ] ] ];

		$this->assertSame( 'unknown', Plugin::instance()->session_manager->recover_stuck_session( $id ) );
		$this->assertSame( SessionManager::STATUS_COMPLETE_IN_PROGRESS, $this->status( $id ) );
	}

	public function test_a_retry_of_the_same_attempt_does_not_cancel_its_own_payment_intent(): void {
		$session = $this->create_ready_session();
		$id      = $session['id'];
		// The lock ran short during the create: nothing confirmed, the order is removed, the
		// attempt does not advance.
		$done                      = false;
		WC_Stripe_API::$on_request = static function ( string $api ) use ( $id, &$done ) {
			if ( ! $done && 'payment_intents' === $api ) {
				$done = true;
				global $wpdb;
				$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() + 30 ) ], [ 'session_id' => $id ] );
			}
		};
		$this->complete( $id );
		WC_Stripe_API::$on_request = null;
		$this->assertCount( 0, WC_Stripe_API::confirms() );

		$data = $this->complete( $id );

		$this->assertSame( 'completed', $data['status'] );
		$this->assertSame( [], WC_Stripe_API::cancels(), 'Its own PaymentIntent is confirmed, not cancelled.' );
		$this->assertCount( 1, WC_Stripe_API::$intents, 'The same PaymentIntent (same attempt key).' );
	}
}
