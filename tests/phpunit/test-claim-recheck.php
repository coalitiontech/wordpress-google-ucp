<?php
/**
 * Review round 2, finding C: /complete re-checks its claim right before charging and before
 * marking the order paid, and never completes a cancelled order.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\PaymentHandler;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\SessionManager;

/** Fake Stripe adapter that runs a callback inside charge() (another process acting mid-charge). */
class Cucp_Fake_Interrupted_Adapter extends Cucp_Fake_Real_Adapter {
	/** @var callable|null */
	public $during_charge = null;
	public array $params = [];
	public function charge( string $token, float $amount, string $currency, \WC_Order $order, array $extra_params = [] ): array {
		$this->params[] = $extra_params;
		if ( $this->during_charge ) {
			call_user_func( $this->during_charge, $order );
		}
		return parent::charge( $token, $amount, $currency, $order, $extra_params );
	}
}

class Test_Claim_Recheck extends Cucp_Test_Case {

	private Cucp_Fake_Interrupted_Adapter $adapter;

	public function set_up(): void {
		parent::set_up();
		$this->adapter = new Cucp_Fake_Interrupted_Adapter();
		$this->use_adapter( $this->adapter );
	}

	private function complete( string $session_id ): WP_REST_Response {
		return $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $session_id . '/complete', $this->complete_body() );
	}

	private function row( string $session_id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT status, version, updated_at FROM {$wpdb->prefix}cucp_sessions WHERE session_id = %s", $session_id ), ARRAY_A );
	}

	/** Another process re-claims the session (what stuck-session recovery does). */
	private function take_over( string $session_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}cucp_sessions SET version = version + 1 WHERE session_id = %s", $session_id ) );
	}

	/** Another process releases the session after deciding nothing was paid. */
	private function release_elsewhere( string $session_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}cucp_sessions SET status = %s, version = version + 1 WHERE session_id = %s", SessionManager::STATUS_READY_FOR_COMPLETE, $session_id ) );
	}

	/** Run $callback once, when the /complete order is first saved (after the claim, before the charge). */
	private function on_new_order( callable $callback ): void {
		$done = false;
		add_action(
			'woocommerce_new_order',
			static function () use ( $callback, &$done ) {
				if ( ! $done ) {
					$done = true;
					$callback();
				}
			}
		);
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

	public function test_claim_held_checks_status_version_and_time_left(): void {
		$session = $this->create_ready_session();
		$id      = $session['id'];
		$this->assertTrue( Plugin::instance()->session_manager->claim_for_completion( $id, SessionManager::STATUS_READY_FOR_COMPLETE ) );
		$version = (int) $this->row( $id )['version'];

		$this->assertTrue( SessionManager::claim_held( $id, $version, PaymentHandler::CHARGE_BUDGET ) );
		$this->assertFalse( SessionManager::claim_held( $id, $version - 1 ) );

		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() + 30 ) ], [ 'session_id' => $id ] );
		$this->assertTrue( SessionManager::claim_held( $id, $version ), 'Still held with 30 s left.' );
		$this->assertFalse( SessionManager::claim_held( $id, $version, PaymentHandler::CHARGE_BUDGET ), 'Not enough time left to charge.' );

		$this->assertFalse( Plugin::instance()->session_manager->release_completion_claim( $id, SessionManager::STATUS_READY_FOR_COMPLETE, $version - 1 ), 'A stale claim cannot release.' );
		$this->assertTrue( Plugin::instance()->session_manager->release_completion_claim( $id, SessionManager::STATUS_READY_FOR_COMPLETE, $version ) );
		$this->assertFalse( SessionManager::claim_held( $id, $version + 1 ), 'Released: not complete_in_progress.' );
	}

	public function test_a_claim_taken_over_before_the_charge_charges_nothing(): void {
		$session = $this->create_ready_session();
		$id      = $session['id'];
		$this->on_new_order( fn() => $this->take_over( $id ) );

		$response = $this->complete( $id );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 0, $this->adapter->charges );
		$this->assertSame( [], $this->session_orders( $id ), 'The unpaid order is removed.' );
		$this->assertSame( SessionManager::STATUS_COMPLETE_IN_PROGRESS, $this->row( $id )['status'], 'The new owner keeps its claim.' );
	}

	public function test_too_little_lock_time_left_charges_nothing_and_releases(): void {
		$session = $this->create_ready_session();
		$id      = $session['id'];
		$this->on_new_order(
			static function () use ( $id ) {
				global $wpdb;
				$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() + 30 ) ], [ 'session_id' => $id ] );
			}
		);

		$response = $this->complete( $id );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $this->adapter->charges );
		$this->assertSame( [], $this->session_orders( $id ) );
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, $this->row( $id )['status'] );
		$this->assertSame( 'payment_failed', $data['messages'][0]['code'] ?? '' );
	}

	public function test_a_charge_after_recovery_cancelled_the_order_never_completes_it(): void {
		$session = $this->create_ready_session();
		$id      = $session['id'];
		$this->adapter->during_charge = function ( \WC_Order $order ) use ( $id ) {
			// Recovery (another process) decided "not paid": cancels the order, releases the session.
			$other = wc_get_order( $order->get_id() );
			$other->update_status( 'cancelled' );
			$this->release_elsewhere( $id );
		};

		$response = $this->complete( $id );
		$this->assertSame( 200, $response->get_status() );
		$this->assertNotSame( 'completed', $response->get_data()['status'] );

		$orders = $this->session_orders( $id );
		$this->assertCount( 1, $orders );
		$order = wc_get_order( $orders[0]->get_id() );
		$this->assertSame( 'cancelled', $order->get_status(), 'A cancelled order is never marked paid.' );
		$this->assertSame( 'ch_real_1', $order->get_meta( '_cucp_charged_after_release' ) );
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, $this->row( $id )['status'] );

		// The next attempt checks Stripe for that charge (the cancelled order is passed on).
		$this->adapter->during_charge = null;
		$this->complete( $id );
		$this->assertTrue( $this->adapter->params[1]['prior_attempt'] );
		$this->assertSame( [ $order->get_id() ], array_map( static fn( $o ) => $o->get_id(), $this->adapter->params[1]['prior_orders'] ) );
		$this->assertIsCallable( $this->adapter->params[1]['can_charge'] );
	}

	public function test_a_claim_lost_during_the_charge_leaves_the_order_unpaid(): void {
		$session = $this->create_ready_session();
		$id      = $session['id'];
		$this->adapter->during_charge = fn() => $this->take_over( $id );

		$response = $this->complete( $id );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 1, $this->adapter->charges );
		$orders = $this->session_orders( $id );
		$this->assertCount( 1, $orders );
		$order = wc_get_order( $orders[0]->get_id() );
		$this->assertSame( 'pending', $order->get_status(), 'Left for the claim owner (recovery) to link.' );
		$this->assertSame( 'ch_real_1', $order->get_meta( '_cucp_charged_after_release' ) );
		$this->assertSame( SessionManager::STATUS_COMPLETE_IN_PROGRESS, $this->row( $id )['status'] );
	}
}
