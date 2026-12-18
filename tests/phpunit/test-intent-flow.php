<?php
/**
 * Review round 3, findings 1 and 6: the PaymentIntent is created unconfirmed, its id saved on
 * the order, the claim re-checked right before the confirm call, and an unknown outcome is
 * reconciled by fetching that id (cancelling it if it never completed). Lookups share a time cap.
 *
 * Runs against the offline Stripe stubs (tests/phpunit/stubs).
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\SessionManager;
use Coalition\GoogleUCP\StripePaymentAdapter;

class Test_Intent_Flow extends Cucp_Test_Case {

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

	private function complete( string $session_id, string $tok = 'tok_visa' ): WP_REST_Response {
		$token = (string) wp_json_encode( [ 'id' => $tok, 'object' => 'token' ] );
		return $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $session_id . '/complete', $this->complete_body( 'gpay', $token ) );
	}

	private function status( string $session_id ): string {
		return (string) Plugin::instance()->session_manager->get_session( $session_id )['status'];
	}

	/** Leave only $seconds on the session's lock. */
	private function shorten_lock( string $session_id, int $seconds ): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() + $seconds ) ], [ 'session_id' => $session_id ] );
	}

	private function session_orders( string $session_id ): array {
		return wc_get_orders(
			[
				'limit'      => -1,
				'status'     => 'any',
				'meta_key'   => '_cucp_session_id',
				'meta_value' => $session_id,
			]
		);
	}

	/** Run $callback once, during the create call (the slow lookups and the create happen here). */
	private function during_create( callable $callback ): void {
		$done                      = false;
		WC_Stripe_API::$on_request = static function ( string $api ) use ( $callback, &$done ) {
			if ( ! $done && 'payment_intents' === $api ) {
				$done = true;
				$callback();
			}
		};
	}

	public function test_a_lock_that_runs_short_during_the_stripe_calls_never_confirms(): void {
		$session = $this->create_ready_session();
		$id      = $session['id'];
		// Lookups and the create were slow: only 30 s left when the confirm would start.
		$this->during_create( fn() => $this->shorten_lock( $id, 30 ) );

		$data = $this->complete( $id )->get_data();

		$this->assertSame( 'payment_failed', $data['messages'][0]['code'] ?? '' );
		$this->assertCount( 1, WC_Stripe_API::creates() );
		$this->assertCount( 0, WC_Stripe_API::confirms(), 'Re-checked right before the confirm: nothing charged.' );
		$this->assertSame( [], $this->session_orders( $id ), 'The unpaid order is removed.' );
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, $this->status( $id ) );
	}

	public function test_a_sweep_that_releases_the_session_mid_charge_cannot_cause_a_second_charge(): void {
		$session = $this->create_ready_session();
		$id      = $session['id'];
		$manager = Plugin::instance()->session_manager;
		// The review's scenario: the lock runs out while Stripe is slow, the sweep reconciles the
		// session ("not paid": nothing confirmed), releases it, and a new /complete pays.
		$this->during_create(
			function () use ( $id, $manager ) {
				$this->shorten_lock( $id, -5 );
				$this->assertSame( 'released', $manager->recover_stuck_session( $id ) );
			}
		);

		$first = $this->complete( $id );

		$this->assertSame( 200, $first->get_status() );
		$this->assertNotSame( 'completed', $first->get_data()['status'], 'The original request completes nothing.' );
		$this->assertCount( 0, WC_Stripe_API::confirms(), 'The original request never confirms.' );
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, $this->status( $id ) );

		$second = $this->complete( $id, 'tok_mastercard' )->get_data();
		$this->assertSame( 'completed', $second['status'] );
		$this->assertCount( 1, WC_Stripe_API::confirms(), 'One charge for the checkout.' );
	}

	public function test_a_forced_release_after_the_id_is_saved_cancels_the_payment_intent(): void {
		$session = $this->create_ready_session();
		$id      = $session['id'];
		$manager = Plugin::instance()->session_manager;
		$done    = false;
		$release = static function ( $order_id, $order ) use ( $id, $manager, &$done ) {
			if ( ! $done && $order instanceof WC_Order && '' !== (string) $order->get_meta( StripePaymentAdapter::INTENT_META ) ) {
				$done = true;
				// Admin "Release stuck session" (force) while this request is about to confirm.
				$manager->recover_stuck_session( $id, true );
			}
		};
		add_action( 'woocommerce_update_order', $release, 10, 2 );
		$response = $this->complete( $id );
		remove_action( 'woocommerce_update_order', $release, 10 );

		$this->assertTrue( $done, 'The race was injected.' );
		$this->assertNotSame( 'completed', $response->get_data()['status'] ?? '' );
		$this->assertSame( 'canceled', WC_Stripe_API::$intents['pi_stub_1']->status, 'Reconciliation cancelled the unconfirmed PaymentIntent: it can never charge.' );
		$this->assertCount( 0, WC_Stripe_API::confirms() );
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, $this->status( $id ) );
	}

	public function test_a_payment_intent_that_succeeds_while_reconciliation_cancels_it_is_linked(): void {
		$session              = $this->create_ready_session();
		WC_Stripe_API::$throw = true;
		$this->complete( $session['id'] );
		WC_Stripe_API::$throw = false;
		$this->shorten_lock( $session['id'], -5 );
		// The PaymentIntent completes between the fetch and the cancel: the cancel is refused,
		// the second fetch sees it succeeded.
		WC_Stripe_API::$on_request = static function ( string $api ) {
			if ( str_ends_with( $api, '/cancel' ) ) {
				WC_Stripe_API::charge_intent( 'pi_stub_1' );
			}
		};

		$this->assertSame( 'completed', Plugin::instance()->session_manager->recover_stuck_session( $session['id'] ) );
		$this->assertSame( 'succeeded', WC_Stripe_API::$intents['pi_stub_1']->status );
	}

	public function test_an_order_of_the_new_flow_without_an_id_was_never_charged(): void {
		$session                     = $this->create_ready_session();
		WC_Stripe_API::$create_throw = true;
		$data                        = $this->complete( $session['id'] )->get_data();
		WC_Stripe_API::$create_throw = false;

		// The create failed: nothing can have been charged, so the buyer may retry at once.
		$this->assertSame( 'payment_failed', $data['messages'][0]['code'] ?? '' );
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, $this->status( $session['id'] ) );
		$this->assertSame( 'completed', $this->complete( $session['id'] )->get_data()['status'] );
		$this->assertCount( 1, WC_Stripe_API::confirms() );
		$this->assertSame( 0, WC_Stripe_API::$searches, 'No Search for orders of the new flow.' );
	}

	public function test_the_payment_intent_id_must_be_in_the_database_before_confirming(): void {
		// The save "succeeds" but the id never reaches the database.
		$drop = static function ( $order ) {
			if ( '' === (string) $order->get_meta( StripePaymentAdapter::INTENT_META ) ) {
				return;
			}
			global $wpdb;
			if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
				$wpdb->delete( $wpdb->prefix . 'wc_orders_meta', [ 'order_id' => $order->get_id(), 'meta_key' => StripePaymentAdapter::INTENT_META ] );
			} else {
				$wpdb->delete( $wpdb->postmeta, [ 'post_id' => $order->get_id(), 'meta_key' => StripePaymentAdapter::INTENT_META ] );
			}
		};
		add_action( 'woocommerce_after_order_object_save', $drop );
		$session = $this->create_ready_session();
		$data    = $this->complete( $session['id'] )->get_data();
		remove_action( 'woocommerce_after_order_object_save', $drop );

		$this->assertSame( 'payment_failed', $data['messages'][0]['code'] ?? '' );
		$this->assertCount( 0, WC_Stripe_API::confirms(), 'Never confirmed without the id in the database.' );
		$this->assertSame( 'requires_payment_method', WC_Stripe_API::$intents['pi_stub_1']->status );

		// The next try saves the id and charges the same PaymentIntent (same attempt key).
		$data = $this->complete( $session['id'] )->get_data();
		$this->assertSame( 'completed', $data['status'] );
		$this->assertCount( 1, WC_Stripe_API::confirms() );
		$this->assertCount( 1, WC_Stripe_API::$intents );
	}

	public function test_lookups_share_one_time_cap(): void {
		[ $timeouts, $other ] = [ [], null ];
		add_filter( 'cucp_stripe_lookup_seconds', static fn() => 7 );
		WC_Stripe_API::$on_retrieve = static function () use ( &$timeouts, &$other ) {
			$timeouts[] = apply_filters( 'http_request_args', [ 'timeout' => 70 ], 'https://api.stripe.com/v1/payment_intents/pi_x' )['timeout'];
			$other      = apply_filters( 'http_request_args', [ 'timeout' => 70 ], 'https://example.org/' )['timeout'];
		};
		$session              = $this->create_ready_session();
		WC_Stripe_API::$throw = true;
		$this->complete( $session['id'] );
		WC_Stripe_API::$throw = false;
		$this->shorten_lock( $session['id'], -5 );
		Plugin::instance()->session_manager->recover_stuck_session( $session['id'] );
		remove_all_filters( 'cucp_stripe_lookup_seconds' );

		$this->assertNotEmpty( $timeouts );
		foreach ( $timeouts as $timeout ) {
			$this->assertLessThanOrEqual( 7, $timeout, 'Each Stripe call gets at most the time left.' );
		}
		$this->assertSame( 70, $other, 'Other hosts are not affected.' );
		$this->assertSame( 70, apply_filters( 'http_request_args', [ 'timeout' => 70 ], 'https://api.stripe.com/v1/x' )['timeout'], 'No cap outside a lookup.' );
	}

	public function test_when_the_time_cap_runs_out_the_outcome_is_unknown(): void {
		$session              = $this->create_ready_session();
		WC_Stripe_API::$throw = true;
		$this->complete( $session['id'] );
		WC_Stripe_API::$throw = false;
		$this->shorten_lock( $session['id'], -5 );
		// The first fetch uses up the time: nothing else is sent to Stripe.
		WC_Stripe_API::$on_retrieve = static function () {
			( new ReflectionProperty( StripePaymentAdapter::class, 'deadline' ) )->setValue( null, time() - 1 );
		};

		$this->assertSame( 'unknown', Plugin::instance()->session_manager->recover_stuck_session( $session['id'] ) );
		$this->assertSame( SessionManager::STATUS_COMPLETE_IN_PROGRESS, $this->status( $session['id'] ) );
		$this->assertCount( 0, WC_Stripe_API::cancels(), 'No call after the cap.' );
		$this->assertSame( 0, ( new ReflectionProperty( StripePaymentAdapter::class, 'deadline' ) )->getValue(), 'The cap is cleared after the lookup.' );
	}
}
