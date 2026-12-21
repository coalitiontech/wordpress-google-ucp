<?php
/**
 * REST-level tests for POST /ucp/v1/checkout-sessions/{id}/complete.
 *
 * Requests go through the real REST server: route registration, the permission_callback (Bearer
 * X-API-Key), the controller, PaymentHandler and a real checkout-session row.
 *
 * Google requires payment errors as HTTP 200 + messages[] (never 4xx/5xx).
 * https://developers.google.com/merchant/ucp/guides/overview/error-codes
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\SessionManager;

class Test_Rest_Complete extends Cucp_Test_Case {

	private function complete_route( string $session_id ): string {
		return '/ucp/v1/checkout-sessions/' . $session_id . '/complete';
	}

	private function session_status( string $session_id ): string {
		return Plugin::instance()->session_manager->get_session( $session_id )['status'];
	}

	public function test_payment_failed_when_no_gateway_is_http_200_with_messages(): void {
		$this->set_settings(
			[
				'environment'  => 'sandbox',
				'sandbox_mode' => 'no',
			]
		);
		$session = $this->create_ready_session();
		$before  = $this->count_orders();

		$response = $this->rest( 'POST', $this->complete_route( $session['id'] ), $this->complete_body() );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), 'Payment errors must be HTTP 200.' );
		$this->assertSame( 'success', $data['ucp']['status'], 'The checkout exists: it is returned with the messages.' );
		$this->assertSame( '2026-04-08', $data['ucp']['version'] );
		$this->assertSame( $session['id'], $data['id'] );
		$this->assertSame( SessionManager::STATUS_INCOMPLETE, $data['status'] );
		$this->assertCount( 1, $data['messages'] );
		$this->assertSame( 'error', $data['messages'][0]['type'] );
		$this->assertSame( 'payment_failed', $data['messages'][0]['code'] );
		$this->assertSame( 'recoverable', $data['messages'][0]['severity'], 'Nothing was charged.' );
		$this->assertSame( '$.payment.instruments[0]', $data['messages'][0]['path'] );
		$this->assertNotEmpty( $data['messages'][0]['content'] );

		$this->assertSame( $before, $this->count_orders(), 'No order may be created.' );
		$this->assertNotSame( SessionManager::STATUS_COMPLETED, $this->session_status( $session['id'] ), 'Session stays usable.' );
	}

	public function test_payment_declined_is_http_200_with_messages(): void {
		$this->use_adapter( new Cucp_Fake_Declining_Adapter() );
		$session = $this->create_ready_session();

		$response = $this->rest( 'POST', $this->complete_route( $session['id'] ), $this->complete_body() );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), 'Declines must be HTTP 200.' );
		$this->assertSame( 'success', $data['ucp']['status'] );
		$this->assertSame( $session['id'], $data['id'], 'The checkout comes back with the decline.' );
		$this->assertSame( SessionManager::STATUS_INCOMPLETE, $data['status'] );
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, $this->session_status( $session['id'] ), 'Stored session stays ready for the next attempt.' );
		$this->assertNotEmpty( $data['totals'] );
		$this->assertSame( 'payment_declined', $data['messages'][0]['code'] );
		$this->assertSame( 'recoverable', $data['messages'][0]['severity'] );
		$this->assertSame( '$.payment.instruments[0]', $data['messages'][0]['path'] );
		$this->assertStringNotContainsString( 'raw gateway decline text', wp_json_encode( $data ) );
		$this->assertNotSame( SessionManager::STATUS_COMPLETED, $this->session_status( $session['id'] ), 'Buyer can retry with another card.' );
	}

	public function test_gateway_technical_failure_is_http_200_payment_failed(): void {
		$this->use_adapter( new Cucp_Fake_Broken_Adapter() );
		$session = $this->create_ready_session();

		$response = $this->rest( 'POST', $this->complete_route( $session['id'] ), $this->complete_body() );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'payment_failed', $response->get_data()['messages'][0]['code'] );
	}

	public function test_sandbox_mode_completes_with_a_flagged_simulated_order(): void {
		$this->require_staging();
		$this->set_settings(
			[
				'environment'  => 'sandbox',
				'sandbox_mode' => 'yes',
			]
		);
		$session = $this->create_ready_session();

		$response = $this->rest( 'POST', $this->complete_route( $session['id'] ), $this->complete_body() );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( SessionManager::STATUS_COMPLETED, $data['status'] );
		$order = wc_get_order( (int) $data['order']['id'] );
		$this->assertSame( 'yes', $order->get_meta( '_cucp_simulated_payment' ) );
		$this->assertSame( SessionManager::STATUS_COMPLETED, $this->session_status( $session['id'] ) );
	}

	public function test_sandbox_mode_does_not_work_in_production(): void {
		WC_Stripe_Mode::$test = false; // Production needs Stripe live (here: live but not connected).
		$this->set_settings(
			[
				'environment'  => 'production',
				'sandbox_mode' => 'yes',
			]
		);
		// Production requires HTTPS for the endpoints; simulate an HTTPS request.
		$_SERVER['HTTPS'] = 'on';
		$session          = $this->create_ready_session();
		$before           = $this->count_orders();

		$response = $this->rest( 'POST', $this->complete_route( $session['id'] ), $this->complete_body() );
		unset( $_SERVER['HTTPS'] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'payment_failed', $response->get_data()['messages'][0]['code'] );
		$this->assertSame( $before, $this->count_orders() );
	}

	public function test_real_gateway_success_completes_the_session(): void {
		$this->use_adapter( new Cucp_Fake_Real_Adapter() );
		$session = $this->create_ready_session();

		$response = $this->rest( 'POST', $this->complete_route( $session['id'] ), $this->complete_body() );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( SessionManager::STATUS_COMPLETED, $data['status'] );
		$this->assertArrayNotHasKey( 'messages', $data );
		$this->assertSame( 'ch_real_1', wc_get_order( (int) $data['order']['id'] )->get_transaction_id() );
	}

	public function test_missing_api_key_is_a_protocol_error_401(): void {
		$session = $this->create_ready_session();

		$response = $this->rest( 'POST', $this->complete_route( $session['id'] ), $this->complete_body(), null );

		$this->assertSame( 401, $response->get_status(), 'Auth failures are protocol errors (4xx), not business errors.' );
	}

	public function test_wrong_api_key_is_401(): void {
		$session = $this->create_ready_session();

		$response = $this->rest( 'POST', $this->complete_route( $session['id'] ), $this->complete_body(), 'not-the-key' );

		$this->assertSame( 401, $response->get_status() );
	}
}
