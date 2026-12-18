<?php
/**
 * Review round 3, low findings: custom adapters can reconcile "paid", the "charged after
 * release" alert, every order of a session is checked, a "try again" is not replayed by
 * Idempotency-Key, and a minimum length for CUCP_API_KEY.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\PaymentHandler;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\Secrets;
use Coalition\GoogleUCP\SessionManager;

class Test_Review_Round3_Lows extends Cucp_Test_Case {

	/**
	 * A session stuck in complete_in_progress with an unpaid order of a custom adapter.
	 *
	 * @return array{0: string, 1: WC_Order}
	 */
	private function stuck_custom_session(): array {
		global $wpdb;
		$session = $this->create_ready_session();
		Plugin::instance()->session_manager->claim_for_completion( $session['id'], SessionManager::STATUS_READY_FOR_COMPLETE );
		$order = wc_create_order();
		$order->update_meta_data( '_cucp_session_id', $session['id'] );
		$order->update_meta_data( '_cucp_payment_adapter', 'acme' );
		$order->save();
		$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() - 5 ) ], [ 'session_id' => $session['id'] ] );
		return [ $session['id'], $order ];
	}

	public function test_a_custom_adapter_can_reconcile_paid_with_a_charge_result(): void {
		[ $id, $order ] = $this->stuck_custom_session();
		$paid           = static fn() => 'paid';
		$result         = static fn() => [
			'success'        => true,
			'transaction_id' => 'acme_tx_1',
		];
		add_filter( 'cucp_reconcile_payment', $paid );
		add_filter( 'cucp_reconcile_charge_result', $result );
		$outcome = Plugin::instance()->session_manager->recover_stuck_session( $id );
		remove_filter( 'cucp_reconcile_payment', $paid );
		remove_filter( 'cucp_reconcile_charge_result', $result );

		$this->assertSame( 'completed', $outcome );
		$order = wc_get_order( $order->get_id() );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( 'acme_tx_1', $order->get_transaction_id() );
	}

	public function test_paid_without_a_charge_result_stays_unknown(): void {
		[ $id, $order ] = $this->stuck_custom_session();
		$paid           = static fn() => 'paid';
		add_filter( 'cucp_reconcile_payment', $paid );
		$outcome = Plugin::instance()->session_manager->recover_stuck_session( $id );
		remove_filter( 'cucp_reconcile_payment', $paid );

		$this->assertSame( 'unknown', $outcome );
		$this->assertFalse( wc_get_order( $order->get_id() )->is_paid() );
	}

	public function test_charged_after_release_orders_are_listed_until_linked_or_dismissed(): void {
		$order = wc_create_order();
		$order->update_meta_data( PaymentHandler::CHARGED_AFTER_RELEASE_META, 'ch_x' );
		$order->save();
		$handler = Plugin::instance()->payment_handler;

		$this->assertContains( $order->get_id(), PaymentHandler::charged_after_release_orders() );
		$this->assertArrayHasKey( 'cucp_dismiss_charge_alert', $handler->add_order_actions( [], $order ) );

		$handler->dismiss_charge_alert( $order );
		$this->assertNotContains( $order->get_id(), PaymentHandler::charged_after_release_orders() );
		$this->assertArrayNotHasKey( 'cucp_dismiss_charge_alert', $handler->add_order_actions( [], wc_get_order( $order->get_id() ) ) );
	}

	public function test_every_order_of_a_session_is_checked(): void {
		$session_id = 'sess-many';
		for ( $i = 0; $i < 25; $i++ ) {
			$order = wc_create_order();
			$order->update_meta_data( '_cucp_session_id', $session_id );
			$order->save();
		}
		$this->assertCount( 25, PaymentHandler::session_orders( $session_id ), 'Not capped at 20: the oldest attempt is checked too.' );
		$this->assertCount( 25, PaymentHandler::unpaid_orders( $session_id ) );
	}

	public function test_a_try_again_answer_is_not_replayed_for_the_same_idempotency_key(): void {
		$this->use_adapter( new Cucp_Fake_Real_Adapter() );
		$session = $this->create_ready_session();
		$route   = '/ucp/v1/checkout-sessions/' . $session['id'] . '/complete';
		$done    = false;
		$shorten = static function () use ( $session, &$done ) {
			if ( ! $done ) {
				$done = true;
				global $wpdb;
				$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() + 30 ) ], [ 'session_id' => $session['id'] ] );
			}
		};
		add_action( 'woocommerce_new_order', $shorten );
		$first = $this->rest( 'POST', $route, $this->complete_body(), self::API_KEY, [ 'Idempotency-Key' => 'k-retry' ] )->get_data();
		remove_action( 'woocommerce_new_order', $shorten );
		$this->assertSame( 'payment_failed', $first['messages'][0]['code'] ?? '' );

		$retry = $this->rest( 'POST', $route, $this->complete_body(), self::API_KEY, [ 'Idempotency-Key' => 'k-retry' ] )->get_data();
		$this->assertSame( 'completed', $retry['status'], 'The retry with the same key ran again.' );
	}

	public function test_api_keys_from_wp_config_need_32_characters(): void {
		$this->assertSame( 32, Secrets::MIN_API_KEY_LENGTH );
		$this->assertFalse( Secrets::api_key_long_enough( 'short-key' ) );
		$this->assertFalse( Secrets::api_key_long_enough( str_repeat( 'a', 31 ) ) );
		$this->assertTrue( Secrets::api_key_long_enough( str_repeat( 'a', 32 ) ) );
		$this->assertTrue( Secrets::api_key_long_enough( Secrets::generate() ), 'Generated keys qualify.' );
		$this->assertFalse( Secrets::api_key_constant_too_short(), 'No constant in the test site.' );
	}
}
