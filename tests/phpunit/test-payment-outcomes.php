<?php
/**
 * Review findings 1, 2 and 4: an unknown payment outcome (Stripe timeout, outage) keeps the
 * order and the claim and is reconciled with Stripe before any retry; status-guarded writes
 * stop PUT, cancel and mark_completed from racing a /complete.
 *
 * Runs against the offline Stripe stubs (tests/phpunit/stubs).
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\PaymentHandler;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\SessionManager;
use Coalition\GoogleUCP\StripePaymentAdapter;

class Test_Payment_Outcomes extends Cucp_Test_Case {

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

	/**
	 * POST /complete with a Google Pay token wrapping a Stripe token.
	 *
	 * @param string $session_id Session id.
	 * @param string $tok        Stripe token.
	 * @return WP_REST_Response
	 */
	private function complete( string $session_id, string $tok = 'tok_visa' ): WP_REST_Response {
		$token = (string) wp_json_encode( [ 'id' => $tok, 'object' => 'token' ] );
		return $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $session_id . '/complete', $this->complete_body( 'gpay', $token ) );
	}

	/**
	 * Backdate a session's lock past the lock timeout.
	 *
	 * @param string $session_id Session id.
	 */
	private function expire_lock( string $session_id ): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() - 5 ) ], [ 'session_id' => $session_id ] );
	}

	/**
	 * Status stored for a session.
	 *
	 * @param string $session_id Session id.
	 * @return string
	 */
	private function status( string $session_id ): string {
		return (string) Plugin::instance()->session_manager->get_session( $session_id )['status'];
	}

	/**
	 * Unpaid orders of a session.
	 *
	 * @param string $session_id Session id.
	 * @return WC_Order[]
	 */
	private function unpaid( string $session_id ): array {
		return \Coalition\GoogleUCP\PaymentHandler::unpaid_orders( $session_id );
	}

	/**
	 * A session whose first charge timed out (Stripe stub throws, as WC_Stripe_API does on a
	 * network timeout).
	 *
	 * @return array{0: array, 1: WP_REST_Response}
	 */
	private function timed_out_session( bool $charged = false ): array {
		$session = $this->create_ready_session();
		if ( $charged ) {
			WC_Stripe_API::$throw_after_charge = true;
		} else {
			WC_Stripe_API::$throw = true;
		}
		$response                          = $this->complete( $session['id'] );
		WC_Stripe_API::$throw              = false;
		WC_Stripe_API::$throw_after_charge = false;
		return [ $session, $response ];
	}

	/**
	 * Turn the session's orders into orders from before the create-then-confirm flow (no
	 * PaymentIntent id saved): these still use the Search/List fallback.
	 *
	 * @param string $session_id Session id.
	 */
	private function make_legacy( string $session_id ): void {
		foreach ( PaymentHandler::session_orders( $session_id ) as $order ) {
			$order->delete_meta_data( StripePaymentAdapter::INTENT_META );
			$order->delete_meta_data( StripePaymentAdapter::FLOW_META );
			$order->save();
		}
		// Sessions from before this flow have no PaymentIntent recorded on them either.
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'payment_intents' => null ], [ 'session_id' => $session_id ] );
	}

	/**
	 * Number of by-id fetches of a PaymentIntent.
	 *
	 * @param string $id PaymentIntent id.
	 * @return int
	 */
	private function fetches( string $id ): int {
		return count( array_filter( WC_Stripe_API::$paths, static fn( $p ) => str_starts_with( $p, 'payment_intents/' . $id ) ) );
	}

	/**
	 * Paths of Search and List calls.
	 *
	 * @return array
	 */
	private function searches_and_lists(): array {
		return array_values( array_filter( WC_Stripe_API::$paths, static fn( $p ) => str_starts_with( $p, 'payment_intents/search' ) || str_starts_with( $p, 'payment_intents?' ) ) );
	}

	public function test_a_stripe_timeout_keeps_the_order_and_the_claim(): void {
		$before                  = $this->count_orders();
		[ $session, $response ] = $this->timed_out_session();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'complete_in_progress', $response->get_data()['status'], 'Outcome unknown: not reported as failed.' );
		$this->assertSame( 'complete_in_progress', $this->status( $session['id'] ), 'The claim is kept.' );
		$this->assertSame( $before + 1, $this->count_orders(), 'The order is kept as evidence of the attempt.' );
		$orders = $this->unpaid( $session['id'] );
		$this->assertCount( 1, $orders );
		$this->assertSame( 'yes', $orders[0]->get_meta( '_cucp_payment_unknown' ) );

		// A retry inside the lock window charges nothing.
		$retry = $this->complete( $session['id'], 'tok_mastercard' );
		$this->assertSame( 409, $retry->get_status() );
		$this->assertCount( 1, WC_Stripe_API::confirms() );
		$this->assertSame( 'pi_stub_1', $orders[0]->get_meta( StripePaymentAdapter::INTENT_META ), 'The PaymentIntent id was saved before the confirm.' );
	}

	public function test_api_error_and_processing_are_unknown_too(): void {
		$session             = $this->create_ready_session();
		WC_Stripe_API::$next = (object) [ 'error' => (object) [ 'type' => 'api_error', 'message' => 'Stripe had a problem' ] ];
		$this->assertSame( 'complete_in_progress', $this->complete( $session['id'] )->get_data()['status'] );

		$other               = $this->create_ready_session();
		WC_Stripe_API::$next = (object) [ 'id' => 'pi_slow', 'status' => 'processing' ];
		$this->assertSame( 'complete_in_progress', $this->complete( $other['id'] )->get_data()['status'] );
	}

	public function test_an_idempotency_error_is_unknown_and_never_advances_the_attempt(): void {
		$session             = $this->create_ready_session();
		$before              = $this->count_orders();
		WC_Stripe_API::$next = (object) [ 'error' => (object) [ 'type' => 'idempotency_error', 'message' => 'Keys for idempotent requests can only be used with the same parameters.' ] ];

		$data = $this->complete( $session['id'] )->get_data();

		$this->assertSame( 'complete_in_progress', $data['status'], 'The earlier request with this key may have charged.' );
		$this->assertSame( 'complete_in_progress', $this->status( $session['id'] ), 'The claim is kept for reconciliation.' );
		$this->assertSame( $before + 1, $this->count_orders(), 'The order is kept.' );
		$this->assertSame( 'yes', $this->unpaid( $session['id'] )[0]->get_meta( '_cucp_payment_unknown' ) );
		$stored = Plugin::instance()->session_manager->get_session( $session['id'] );
		$this->assertSame( 1, (int) ( $stored['payment_attempt'] ?? 1 ), 'No new key: the attempt is not advanced.' );
	}

	public function test_legacy_orders_a_search_hit_is_linked_only_after_a_by_id_fetch_confirms_it(): void {
		$manager = Plugin::instance()->session_manager;

		// Confirmed by id: linked, no new charge.
		[ $session ]          = $this->timed_out_session();
		$this->make_legacy( $session['id'] );
		WC_Stripe_API::$found = $this->stripe_intent( $session, 'pi_first' );
		$this->expire_lock( $session['id'] );
		$this->assertSame( 'completed', $manager->recover_stuck_session( $session['id'] ) );
		$this->assertContains( 'payment_intents/pi_first?expand[]=latest_charge', WC_Stripe_API::$paths, 'Re-fetched by id, with its charge, before linking.' );

		// Search shows succeeded, the by-id fetch has another amount: never linked, never charged again.
		[ $session ]                        = $this->timed_out_session();
		$this->make_legacy( $session['id'] );
		$calls                              = count( WC_Stripe_API::$calls );
		WC_Stripe_API::$found               = $this->stripe_intent( $session, 'pi_amount' );
		$other                              = $this->stripe_intent( $session, 'pi_amount' );
		$other->amount                     += 100;
		WC_Stripe_API::$by_id['pi_amount']  = $other;
		$this->expire_lock( $session['id'] );
		$this->assertSame( 'needs_merchant', $manager->recover_stuck_session( $session['id'] ), 'Another amount: for the merchant (review round 5, finding 2).' );
		$this->assertSame( 'amount', SessionManager::needs_merchant()[ $session['id'] ] ?? '' );
		$this->assertSame( 'complete_in_progress', $this->status( $session['id'] ), 'The claim is kept.' );
		$this->assertFalse( $this->unpaid( $session['id'] )[0]->is_paid() );
		$this->assertCount( $calls, WC_Stripe_API::$calls );

		// The by-id fetch fails: unknown.
		[ $session ]                      = $this->timed_out_session();
		$this->make_legacy( $session['id'] );
		WC_Stripe_API::$found             = $this->stripe_intent( $session, 'pi_gone' );
		WC_Stripe_API::$by_id['pi_gone']  = new WP_Error( 'stripe_outage', 'Retrieve unavailable' );
		$this->expire_lock( $session['id'] );
		$this->assertSame( 'unknown', $manager->recover_stuck_session( $session['id'] ) );
		$this->assertSame( 'complete_in_progress', $this->status( $session['id'] ) );

		// The by-id fetch shows another session's metadata: not ours, ignored; the List API decides.
		[ $session ]                     = $this->timed_out_session();
		$this->make_legacy( $session['id'] );
		WC_Stripe_API::$found            = $this->stripe_intent( $session, 'pi_stale' );
		WC_Stripe_API::$by_id['pi_stale'] = $this->stripe_intent( [ 'id' => 'another-session' ] + $session, 'pi_stale' );
		$this->expire_lock( $session['id'] );
		$this->assertSame( 'released', $manager->recover_stuck_session( $session['id'] ), 'Nothing of this session in the List API: not paid.' );
	}

	public function test_a_payment_of_another_amount_is_never_linked_or_charged_again_at_complete(): void {
		$session = $this->create_ready_session();
		$prior   = wc_create_order();
		$prior->update_meta_data( '_cucp_session_id', $session['id'] );
		$prior->save();
		$intent               = $this->stripe_intent( $session, 'pi_prev' );
		$intent->amount      += 100;
		WC_Stripe_API::$found = $intent;

		$data = $this->complete( $session['id'] )->get_data();

		$this->assertSame( 'complete_in_progress', $data['status'], 'Unknown: kept for reconciliation.' );
		$this->assertCount( 0, WC_Stripe_API::$calls, 'No new charge.' );
		foreach ( $this->unpaid( $session['id'] ) as $order ) {
			$this->assertFalse( $order->is_paid() );
		}
	}

	public function test_an_undated_legacy_order_keeps_the_claim_and_never_decides_on_search_alone(): void {
		// Recovery: unknown, Stripe not even asked.
		[ $session ] = $this->timed_out_session();
		$this->make_legacy( $session['id'] );
		$this->expire_lock( $session['id'] );
		$paths = count( WC_Stripe_API::$paths );
		add_filter( 'woocommerce_order_get_date_created', '__return_null' );
		$outcome = Plugin::instance()->session_manager->recover_stuck_session( $session['id'] );
		remove_filter( 'woocommerce_order_get_date_created', '__return_null' );
		$this->assertSame( 'unknown', $outcome );
		$this->assertSame( 'complete_in_progress', $this->status( $session['id'] ), 'The claim is kept.' );
		$this->assertCount( $paths, WC_Stripe_API::$paths, 'No Search-only lookup.' );

		// /complete with an earlier undated order: nothing created, nothing charged, claim kept.
		$session = $this->create_ready_session();
		$prior   = wc_create_order();
		$prior->update_meta_data( '_cucp_session_id', $session['id'] );
		$prior->save();
		$before = $this->count_orders();
		$calls  = count( WC_Stripe_API::$calls );
		$paths  = count( WC_Stripe_API::$paths );
		add_filter( 'woocommerce_order_get_date_created', '__return_null' );
		$data = $this->complete( $session['id'] )->get_data();
		remove_filter( 'woocommerce_order_get_date_created', '__return_null' );
		$this->assertSame( 'complete_in_progress', $data['status'] );
		$this->assertSame( 'complete_in_progress', $this->status( $session['id'] ) );
		$this->assertSame( $before, $this->count_orders() );
		$this->assertCount( $calls, WC_Stripe_API::$calls, 'Not charged.' );
		$this->assertCount( $paths, WC_Stripe_API::$paths, 'No Search-only lookup.' );
	}

	public function test_after_the_lock_a_succeeded_intent_completes_without_a_new_charge(): void {
		// The first request reached Stripe and charged; its answer was lost (timeout).
		[ $session ] = $this->timed_out_session( true );
		$order_id    = $this->unpaid( $session['id'] )[0]->get_id();
		$this->expire_lock( $session['id'] );

		$data = $this->complete( $session['id'], 'tok_mastercard' )->get_data();

		$this->assertSame( 'completed', $data['status'] );
		$this->assertSame( (string) $order_id, (string) $data['order']['id'], 'The kept order is the one marked paid.' );
		$order = wc_get_order( $order_id );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( 'pi_stub_1', $order->get_meta( '_stripe_intent_id' ) );
		$this->assertSame( '', $order->get_meta( '_cucp_payment_unknown' ) );
		$this->assertCount( 1, WC_Stripe_API::confirms(), 'No second charge.' );
		$this->assertSame( [], $this->searches_and_lists(), 'Reconciled by fetching the saved id: no Search, no List.' );
	}

	public function test_after_the_lock_no_payment_releases_and_the_next_attempt_gets_a_new_key(): void {
		[ $session ] = $this->timed_out_session();
		$first_order = $this->unpaid( $session['id'] )[0]->get_id();
		$this->expire_lock( $session['id'] );

		$data = $this->complete( $session['id'], 'tok_mastercard' )->get_data();

		$this->assertSame( 'completed', $data['status'] );
		$this->assertSame( 'cancelled', wc_get_order( $first_order )->get_status(), 'Confirmed unpaid attempt is cancelled.' );
		$this->assertSame( 'canceled', WC_Stripe_API::$intents['pi_stub_1']->status, 'The unconfirmed PaymentIntent is cancelled before "not paid" is decided.' );
		$this->assertCount( 2, WC_Stripe_API::confirms() );
		$creates = WC_Stripe_API::creates();
		$this->assertCount( 2, $creates );
		$this->assertStringContainsString( '-a1-', $creates[0][2] );
		$this->assertStringContainsString( '-a2-', $creates[1][2], 'Attempt advanced only after Stripe confirmed no charge.' );
		$this->assertSame( [], $this->searches_and_lists() );
	}

	public function test_legacy_orders_search_lag_is_covered_by_the_list_api(): void {
		[ $session ] = $this->timed_out_session();
		$this->make_legacy( $session['id'] );
		$order_id    = $this->unpaid( $session['id'] )[0]->get_id();
		$this->expire_lock( $session['id'] );
		// Search does not show the PaymentIntent yet; the List API does.
		WC_Stripe_API::$listed = [
			(object) [ 'id' => 'pi_other', 'status' => 'succeeded', 'latest_charge' => 'ch_other', 'metadata' => (object) [ 'cucp_session_id' => 'another-session' ] ],
			$this->stripe_intent( $session, 'pi_first' ),
		];

		$data = $this->complete( $session['id'], 'tok_mastercard' )->get_data();

		$this->assertSame( 'completed', $data['status'] );
		$this->assertSame( (string) $order_id, (string) $data['order']['id'] );
		$this->assertSame( 'pi_first', wc_get_order( $order_id )->get_meta( '_stripe_intent_id' ), 'Matched on the session metadata.' );
		$this->assertCount( 1, WC_Stripe_API::confirms(), 'No second charge.' );
		$list = array_values( array_filter( WC_Stripe_API::$paths, static fn( $p ) => str_starts_with( $p, 'payment_intents?' ) ) );
		$this->assertNotEmpty( $list );
		$since = (int) preg_replace( '/.*created\[gte\]=(\d+).*/', '$1', $list[0] );
		$this->assertLessThanOrEqual( wc_get_order( $order_id )->get_date_created()->getTimestamp() - 300, $since, 'Window starts before the first order.' );
	}

	public function test_legacy_orders_when_search_finds_nothing_and_the_list_fails_the_outcome_stays_unknown(): void {
		[ $session ]             = $this->timed_out_session();
		$this->make_legacy( $session['id'] );
		WC_Stripe_API::$list_fail = true;
		$this->expire_lock( $session['id'] );

		$this->assertSame( 'unknown', Plugin::instance()->session_manager->recover_stuck_session( $session['id'] ) );
		$this->assertSame( 'complete_in_progress', $this->status( $session['id'] ) );
		$this->assertCount( 1, WC_Stripe_API::confirms(), 'Not released, not charged again.' );
	}

	public function test_when_stripe_cannot_be_checked_the_session_stays_locked(): void {
		[ $session ]                     = $this->timed_out_session();
		WC_Stripe_API::$by_id['pi_stub_1'] = new WP_Error( 'stripe_outage', 'Retrieve unavailable' );
		$this->expire_lock( $session['id'] );

		$this->assertSame( 'unknown', Plugin::instance()->session_manager->recover_stuck_session( $session['id'] ) );
		$this->assertSame( 'complete_in_progress', $this->status( $session['id'] ) );
		$this->assertSame( 409, $this->complete( $session['id'] )->get_status() );
		$this->assertCount( 1, WC_Stripe_API::confirms(), 'Never charged while the first outcome is unknown.' );

		// The cancel of the unconfirmed PaymentIntent fails: unknown, never "not paid".
		unset( WC_Stripe_API::$by_id['pi_stub_1'] );
		WC_Stripe_API::$cancel_fail = true;
		$this->expire_lock( $session['id'] );
		$this->assertSame( 'unknown', Plugin::instance()->session_manager->recover_stuck_session( $session['id'] ) );
		$this->assertSame( 'complete_in_progress', $this->status( $session['id'] ) );
		WC_Stripe_API::$cancel_fail = false;

		// A payment still processing in Stripe is not "not paid" either.
		WC_Stripe_API::$intents['pi_stub_1']->status = 'processing';
		$this->expire_lock( $session['id'] );
		$this->assertSame( 'unknown', Plugin::instance()->session_manager->recover_stuck_session( $session['id'], true ) );
		$this->assertSame( 'complete_in_progress', $this->status( $session['id'] ) );
	}

	public function test_two_recoveries_of_the_same_stuck_session_reconcile_once(): void {
		[ $session ] = $this->timed_out_session( true );
		$this->expire_lock( $session['id'] );
		$manager = Plugin::instance()->session_manager;

		// The second recovery starts while the first one holds the re-claim (simulated by the
		// first one finishing before the second reads the row).
		$this->assertSame( 'completed', $manager->recover_stuck_session( $session['id'] ) );
		$this->assertSame( 'not_stuck', $manager->recover_stuck_session( $session['id'] ) );
		$this->assertSame( 1, $this->fetches( 'pi_stub_1' ), 'Only one reconciliation lookup (a first attempt makes none).' );
	}

	public function test_put_racing_a_complete_claim_does_not_reopen_the_session(): void {
		$session = $this->create_ready_session();
		$manager = Plugin::instance()->session_manager;
		// A /complete claims the session after the PUT read it but before the PUT writes.
		$race = static function ( $reason ) use ( $manager, $session ) {
			static $done = false;
			if ( ! $done ) {
				$done = true;
				$manager->claim_for_completion( $session['id'], SessionManager::STATUS_READY_FOR_COMPLETE );
			}
			return $reason;
		};
		add_filter( 'cucp_product_ineligible_reason', $race );
		$response = $this->rest(
			'PUT',
			'/ucp/v1/checkout-sessions/' . $session['id'],
			[
				'line_items' => [ [ 'item' => [ 'id' => (string) $session['line_items'][0]['product_id'] ], 'quantity' => 2 ] ],
				'buyer'      => [ 'email' => 'buyer@example.org' ],
			]
		);
		remove_filter( 'cucp_product_ineligible_reason', $race );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'complete_in_progress', $this->status( $session['id'] ), 'The claim survives the PUT.' );
	}

	public function test_cancel_racing_a_complete_claim_is_refused(): void {
		$session = $this->create_ready_session();
		$manager = Plugin::instance()->session_manager;
		$done    = false;
		// The /complete claim lands between the cancel's read and its guarded write.
		$race  = static function ( $sql ) use ( $manager, $session, &$done ) {
			if ( ! $done && str_contains( (string) $sql, "SET status = 'canceled'" ) ) {
				$done = true;
				$manager->claim_for_completion( $session['id'], SessionManager::STATUS_READY_FOR_COMPLETE );
			}
			return $sql;
		};
		$fired = 0;
		$hook  = static function () use ( &$fired ) {
			++$fired;
		};
		add_filter( 'query', $race );
		add_action( 'cucp_session_cancelled', $hook );
		$response = $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $session['id'] . '/cancel' );
		remove_filter( 'query', $race );

		$this->assertTrue( $done, 'The race was injected.' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'complete_in_progress', $this->status( $session['id'] ), 'A session being paid is never labelled canceled.' );
		$this->assertSame( 0, $fired, 'cucp_session_cancelled is not fired for a refused cancel (review round 2, F).' );

		$other = $this->create_ready_session();
		$this->assertSame( 200, $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $other['id'] . '/cancel' )->get_status() );
		remove_action( 'cucp_session_cancelled', $hook );
		$this->assertSame( 1, $fired, 'Fired once the cancel is stored.' );
	}

	public function test_mark_completed_needs_the_claim(): void {
		$session = $this->create_ready_session();
		$manager = Plugin::instance()->session_manager;
		$this->assertFalse( $manager->mark_completed( $session['id'], 123 ), 'Not claimed: not completed.' );
		$this->assertSame( 'ready_for_complete', $this->status( $session['id'] ) );

		$manager->claim_for_completion( $session['id'], SessionManager::STATUS_READY_FOR_COMPLETE );
		$this->assertTrue( $manager->mark_completed( $session['id'], 123 ) );
		$this->assertSame( 'completed', $this->status( $session['id'] ) );
	}

	public function test_repeated_cancel_still_returns_the_canceled_session(): void {
		$session = $this->create_ready_session();
		$this->assertSame( 200, $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $session['id'] . '/cancel' )->get_status() );
		$again = $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $session['id'] . '/cancel' );
		$this->assertSame( 200, $again->get_status() );
		$this->assertSame( 'canceled', $again->get_data()['status'] );
	}

	public function test_an_in_progress_response_is_not_replayed_by_idempotency_key(): void {
		$session              = $this->create_ready_session();
		$token                             = (string) wp_json_encode( [ 'id' => 'tok_visa', 'object' => 'token' ] );
		$body                              = $this->complete_body( 'gpay', $token );
		$route                             = '/ucp/v1/checkout-sessions/' . $session['id'] . '/complete';
		WC_Stripe_API::$throw_after_charge = true;
		$first                             = $this->rest( 'POST', $route, $body, self::API_KEY, [ 'Idempotency-Key' => 'k-unknown' ] );
		WC_Stripe_API::$throw_after_charge = false;
		$this->assertSame( 'complete_in_progress', $first->get_data()['status'] );

		$this->expire_lock( $session['id'] );
		$retry = $this->rest( 'POST', $route, $body, self::API_KEY, [ 'Idempotency-Key' => 'k-unknown' ] );
		$this->assertSame( 'completed', $retry->get_data()['status'], 'The same key sees the final state.' );
	}
}
