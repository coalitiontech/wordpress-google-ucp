<?php
/**
 * Steps 1 and 6: the /complete lock, its timeout, stuck-session recovery and the admin release.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Admin\Diagnostics;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\SessionManager;

class Test_Complete_Lock extends Cucp_Test_Case {

	public function set_up(): void {
		parent::set_up();
		$this->use_adapter( new Cucp_Fake_Real_Adapter() );
	}

	/**
	 * Backdate a session's lock.
	 *
	 * @param string $session_id Session id.
	 * @param int    $seconds    Seconds ago.
	 */
	private function age_lock( string $session_id, int $seconds ): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - $seconds ) ], [ 'session_id' => $session_id ] );
	}

	/**
	 * POST /complete.
	 *
	 * @param string $session_id Session id.
	 * @return WP_REST_Response
	 */
	private function complete( string $session_id ): WP_REST_Response {
		return $this->rest( 'POST', '/ucp/v1/checkout-sessions/' . $session_id . '/complete', $this->complete_body() );
	}

	public function test_only_one_claim_wins(): void {
		$session = $this->create_ready_session();
		$manager = Plugin::instance()->session_manager;
		$this->assertTrue( (bool) $manager->claim_for_completion( $session['id'], SessionManager::STATUS_READY_FOR_COMPLETE ) );
		$this->assertFalse( (bool) $manager->claim_for_completion( $session['id'], SessionManager::STATUS_READY_FOR_COMPLETE ) );
	}

	public function test_fresh_lock_returns_409_and_charges_nothing(): void {
		$session = $this->create_ready_session();
		Plugin::instance()->session_manager->claim_for_completion( $session['id'], SessionManager::STATUS_READY_FOR_COMPLETE );
		$before = $this->count_orders();

		$response = $this->complete( $session['id'] );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( $before, $this->count_orders() );
	}

	public function test_stale_lock_without_an_order_is_released_and_completes(): void {
		$session = $this->create_ready_session();
		Plugin::instance()->session_manager->claim_for_completion( $session['id'], SessionManager::STATUS_READY_FOR_COMPLETE );
		$this->age_lock( $session['id'], SessionManager::DEFAULT_LOCK_TIMEOUT + 60 );

		$data = $this->complete( $session['id'] )->get_data();
		$this->assertSame( 'completed', $data['status'] );
	}

	public function test_stale_lock_with_a_paid_order_completes_without_charging_again(): void {
		$adapter = new Cucp_Fake_Real_Adapter();
		$this->use_adapter( $adapter );
		$session = $this->create_ready_session();
		Plugin::instance()->session_manager->claim_for_completion( $session['id'], SessionManager::STATUS_READY_FOR_COMPLETE );
		$paid = wc_create_order();
		$paid->update_meta_data( '_cucp_session_id', $session['id'] );
		$paid->set_total( 25 );
		$paid->save();
		$paid->payment_complete( 'ch_prev' );
		$this->age_lock( $session['id'], SessionManager::DEFAULT_LOCK_TIMEOUT + 60 );

		$data = $this->complete( $session['id'] )->get_data();
		$this->assertSame( 'completed', $data['status'] );
		$this->assertSame( (string) $paid->get_id(), (string) $data['order']['id'] );
		$this->assertSame( 0, $adapter->charges );
	}

	public function test_lock_timeout_setting_is_clamped(): void {
		$this->assertSame( SessionManager::DEFAULT_LOCK_TIMEOUT, SessionManager::lock_timeout() );
		$this->assertSame( 180, SessionManager::DEFAULT_LOCK_TIMEOUT );
		$this->set_settings( [ 'complete_lock_timeout' => 5 ] );
		$this->assertSame( SessionManager::MIN_LOCK_TIMEOUT, SessionManager::lock_timeout(), 'Never below the Stripe timeout (70 s) plus search lag.' );
		$this->assertGreaterThanOrEqual( 180, SessionManager::MIN_LOCK_TIMEOUT );
		$this->set_settings( [ 'complete_lock_timeout' => 99999 ] );
		$this->assertSame( 3600, SessionManager::lock_timeout() );
	}

	public function test_recover_stuck_session_respects_the_timeout_unless_forced(): void {
		$session = $this->create_ready_session();
		$manager = Plugin::instance()->session_manager;
		$manager->claim_for_completion( $session['id'], SessionManager::STATUS_READY_FOR_COMPLETE );

		$this->assertContains( $session['id'], wp_list_pluck( SessionManager::in_progress_sessions(), 'session_id' ) );
		$this->assertSame( 'too_recent', $manager->recover_stuck_session( $session['id'] ) );
		$this->assertSame( 'released', $manager->recover_stuck_session( $session['id'], true ) );
		$this->assertSame( 'not_stuck', $manager->recover_stuck_session( $session['id'], true ) );
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, $manager->get_session( $session['id'] )['status'] );
	}

	/**
	 * Run the Diagnostics POST handler as a user.
	 *
	 * @param string $session_id Session id.
	 * @param string $role       Role.
	 */
	private function admin_release( string $session_id, string $role ): void {
		$user = self::factory()->user->create( [ 'role' => $role ] );
		if ( 'administrator' === $role ) {
			get_user_by( 'id', $user )->add_cap( 'manage_woocommerce' );
		}
		wp_set_current_user( $user );
		$_POST    = [
			'cucp_release_session'       => $session_id,
			'cucp_release_session_nonce' => wp_create_nonce( 'cucp_release_session_action' ),
		];
		$_REQUEST = $_POST;
		try {
			( new Diagnostics( Plugin::instance()->discovery, Plugin::instance()->auth ) )->handle_log_actions();
		} catch ( WPDieException $e ) {
			unset( $e ); // Unauthorised requests end in wp_die().
		}
		$_POST    = [];
		$_REQUEST = [];
	}

	public function test_admin_release_needs_manage_woocommerce(): void {
		$session = $this->create_ready_session();
		$manager = Plugin::instance()->session_manager;
		$manager->claim_for_completion( $session['id'], SessionManager::STATUS_READY_FOR_COMPLETE );

		$this->admin_release( $session['id'], 'subscriber' );
		$this->assertSame( SessionManager::STATUS_COMPLETE_IN_PROGRESS, $manager->get_session( $session['id'] )['status'] );

		$this->admin_release( $session['id'], 'administrator' );
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, $manager->get_session( $session['id'] )['status'] );
	}
}
