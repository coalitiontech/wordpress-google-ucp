<?php
/**
 * Review finding 5: a session left in complete_in_progress (crash, Stripe timeout) recovers by
 * itself through a 5-minute Action Scheduler sweep, and an Idempotency-Key whose request never
 * finished stops answering 409 after the lock timeout.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Idempotency;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\SessionManager;

class Test_Stuck_Sweep extends Cucp_Test_Case {

	public function set_up(): void {
		parent::set_up();
		if ( ! property_exists( 'WC_Stripe_API', 'calls' ) ) {
			$this->markTestSkipped( 'Needs the Stripe stubs.' );
		}
		WC_Stripe_API::reset();
		WC_Stripe_Helper::$connected = true;
	}

	public function tear_down(): void {
		WC_Stripe_API::reset();
		parent::tear_down();
	}

	/**
	 * A session whose /complete hit a Stripe timeout (left complete_in_progress).
	 *
	 * @return array Session.
	 */
	private function timed_out(): array {
		$session              = $this->create_ready_session();
		WC_Stripe_API::$throw = true;
		$this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $session['id'] . '/complete', $this->complete_body( 'gpay', (string) wp_json_encode( [ 'id' => 'tok_visa' ] ) ) );
		WC_Stripe_API::$throw = false;
		$this->assertSame( 'complete_in_progress', $this->get( $session['id'] )['status'] );
		return $session;
	}

	/**
	 * GET a session through the REST API.
	 *
	 * @param string $session_id Session id.
	 * @return array
	 */
	private function get( string $session_id ): array {
		return $this->rest( 'GET', '/ucp/v1/checkout-sessions/' . $session_id )->get_data();
	}

	/**
	 * Backdate the lock.
	 *
	 * @param string $session_id Session id.
	 * @param int    $seconds    Seconds ago.
	 */
	private function age( string $session_id, int $seconds ): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - $seconds ) ], [ 'session_id' => $session_id ] );
	}

	public function test_the_sweep_is_scheduled_every_five_minutes(): void {
		delete_transient( 'cucp_sweep_checked' );
		as_unschedule_all_actions( SessionManager::SWEEP_HOOK, [], 'cucp' );
		Plugin::instance()->session_manager->ensure_sweep_schedule();

		$this->assertTrue( as_has_scheduled_action( SessionManager::SWEEP_HOOK, [], 'cucp' ) );
		$this->assertSame( 300, SessionManager::SWEEP_INTERVAL );
	}

	public function test_the_sweep_completes_a_session_paid_in_stripe_without_a_platform_call(): void {
		$session = $this->timed_out();
		// The confirm did charge; only its answer was lost.
		WC_Stripe_API::charge_intent( 'pi_stub_1' );
		$this->age( $session['id'], SessionManager::lock_timeout() + 5 );

		$counts = Plugin::instance()->session_manager->sweep();

		$this->assertSame( [ 'completed' => 1 ], $counts );
		$data = $this->get( $session['id'] );
		$this->assertSame( 'completed', $data['status'], 'GET shows the outcome; no /complete needed.' );
		$this->assertTrue( wc_get_order( (int) $data['order']['id'] )->is_paid() );
		$this->assertCount( 1, WC_Stripe_API::confirms(), 'No second charge.' );
	}

	public function test_the_sweep_releases_a_confirmed_unpaid_session_and_keeps_unknown_ones(): void {
		$unpaid  = $this->timed_out();
		$unknown = $this->timed_out();
		$fresh   = $this->timed_out();
		$this->age( $unpaid['id'], SessionManager::lock_timeout() + 5 );
		$this->age( $unknown['id'], SessionManager::lock_timeout() + 5 );

		// The unpaid session's lookup finds nothing; then Stripe becomes unreachable.
		$manager = Plugin::instance()->session_manager;
		$this->assertSame( 'released', $manager->recover_stuck_session( $unpaid['id'] ) );
		WC_Stripe_API::$by_id['pi_stub_2'] = new WP_Error( 'stripe_outage', 'Retrieve unavailable' );
		$counts                            = $manager->sweep();

		$this->assertSame( [ 'unknown' => 1 ], $counts, 'The fresh lock is skipped; the unknown one is kept.' );
		$this->assertSame( 'ready_for_complete', $this->get( $unpaid['id'] )['status'] );
		$this->assertSame( 'complete_in_progress', $this->get( $unknown['id'] )['status'] );
		$this->assertSame( 'complete_in_progress', $this->get( $fresh['id'] )['status'] );
	}

	public function test_an_abandoned_idempotency_key_runs_again_after_the_lock_timeout(): void {
		global $wpdb;
		$session = $this->create_ready_session();
		$this->use_adapter( new Cucp_Fake_Real_Adapter() );
		$route = '/ucp/v1/checkout-sessions/' . $session['id'] . '/complete';
		$body  = $this->complete_body();
		$table = $wpdb->prefix . Idempotency::TABLE;

		// A request with this key died mid-way (PHP fatal): its row stayed at status 0.
		$lookup = hash( 'sha256', 'POST ' . $route . "\nk-fatal" );
		$wpdb->insert( $table, [ 'lookup' => $lookup, 'request_hash' => 'x', 'status_code' => 0, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ] );
		$this->assertSame( 409, $this->rest( 'POST', $route, $body, self::API_KEY, [ 'Idempotency-Key' => 'k-fatal' ] )->get_status(), 'Still running: 409.' );

		$wpdb->update( $table, [ 'created_at' => gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() - 5 ) ], [ 'lookup' => $lookup ] );
		$retry = $this->rest( 'POST', $route, $body, self::API_KEY, [ 'Idempotency-Key' => 'k-fatal' ] );
		$this->assertSame( 200, $retry->get_status() );
		$this->assertSame( 'completed', $retry->get_data()['status'], 'The retry with the same key runs.' );
	}

	public function test_cleanup_removes_abandoned_unfinished_keys(): void {
		global $wpdb;
		$table = $wpdb->prefix . Idempotency::TABLE;
		$wpdb->insert( $table, [ 'lookup' => str_repeat( 'a', 64 ), 'request_hash' => 'x', 'status_code' => 0, 'created_at' => gmdate( 'Y-m-d H:i:s', time() - SessionManager::lock_timeout() - 5 ) ] );
		$wpdb->insert( $table, [ 'lookup' => str_repeat( 'b', 64 ), 'request_hash' => 'x', 'status_code' => 0, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ] );
		$wpdb->insert( $table, [ 'lookup' => str_repeat( 'c', 64 ), 'request_hash' => 'x', 'status_code' => 200, 'response' => 'x', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ] );

		$this->assertSame( 1, Idempotency::cleanup() );
		$this->assertSame( [ str_repeat( 'b', 64 ), str_repeat( 'c', 64 ) ], $wpdb->get_col( "SELECT lookup FROM {$table} ORDER BY lookup" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
