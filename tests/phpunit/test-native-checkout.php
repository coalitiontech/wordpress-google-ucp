<?php
/**
 * Google native checkout requirements (version 1.1.6).
 *
 * - https://developers.google.com/merchant/ucp/implementation/2026-04-08/native-checkout-api
 * - https://developers.google.com/merchant/ucp/guides/overview/native-checkout
 * - https://developers.google.com/merchant/ucp/guides/overview/error-codes
 * - https://developers.google.com/pay/api/universal-commerce-protocol/google-pay-payment-handler
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\SessionManager;

class Test_Native_Checkout extends Cucp_Test_Case {

	private function complete_route( string $session_id ): string {
		return '/ucp/v1/checkout-sessions/' . $session_id . '/complete';
	}

	/**
	 * A /complete body as Google sends it: display, billing address and signals.
	 *
	 * @return array
	 */
	private function google_complete_body(): array {
		$body       = $this->complete_body( 'gpay', 'tok_secret_value' );
		$instrument = $body['payment']['instruments'][0];

		$instrument['display']         = [
			'brand'       => 'VISA',
			'description' => 'Visa •••• 4242',
			'last_digits' => '4242',
		];
		$instrument['billing_address'] = [
			'first_name'       => 'Jane',
			'last_name'        => 'Roe',
			'street_address'   => '1 Test Street',
			'address_locality' => 'Los Angeles',
			'address_region'   => 'CA',
			'postal_code'      => '90012',
			'address_country'  => 'us',
		];
		$instrument['internal_note']   = 'not echoed';

		$body['payment']['instruments'][0] = $instrument;
		$body['signals']                   = [ 'dev.ucp.buyer_ip' => '203.0.113.10' ];
		return $body;
	}

	// ---------------------------------------------------------------------------------------
	// 1. The completed checkout echoes the confirmed payment instrument.
	// ---------------------------------------------------------------------------------------

	public function test_completed_checkout_echoes_the_instrument_without_credential_or_signals(): void {
		$this->use_adapter( new Cucp_Fake_Real_Adapter() );
		$session = $this->create_ready_session();

		$data = $this->rest( 'POST', $this->complete_route( $session['id'] ), $this->google_complete_body() )->get_data();
		$this->assertSame( SessionManager::STATUS_COMPLETED, $data['status'] );

		$instrument = $data['payment']['instruments'][0] ?? [];
		$this->assertSame( 'pi_1', $instrument['id'] );
		$this->assertSame( 'gpay', $instrument['handler_id'] );
		$this->assertSame( 'card', $instrument['type'] );
		$this->assertTrue( $instrument['selected'] );
		$this->assertSame( [ 'brand' => 'VISA', 'description' => 'Visa •••• 4242', 'last_digits' => '4242' ], $instrument['display'] );
		$this->assertSame( 'US', $instrument['billing_address']['address_country'] );
		$this->assertSame( '1 Test Street', $instrument['billing_address']['street_address'] );
		$this->assertArrayNotHasKey( 'credential', $instrument );
		$this->assertArrayNotHasKey( 'internal_note', $instrument );
		$this->assertArrayNotHasKey( 'signals', $data );

		$json = (string) wp_json_encode( $data );
		$this->assertStringNotContainsString( 'tok_secret_value', $json, 'The credential token is never echoed.' );
		$this->assertStringNotContainsString( '203.0.113.10', $json, 'Signals are never echoed.' );

		// GET returns the same instrument; the stored payload has no token.
		$get = $this->rest( 'GET', '/ucp/v1/checkout-sessions/' . $session['id'] )->get_data();
		$this->assertSame( $data['payment'], $get['payment'] );
		$stored = Plugin::instance()->session_manager->get_session( $session['id'] );
		$this->assertStringNotContainsString( 'tok_secret_value', (string) wp_json_encode( $stored ) );
	}

	public function test_open_checkouts_have_no_payment_object_and_last_digits_are_capped(): void {
		$session = $this->create_ready_session();
		$data    = $this->rest( 'GET', '/ucp/v1/checkout-sessions/' . $session['id'] )->get_data();
		$this->assertArrayNotHasKey( 'payment', $data, 'Only a completed checkout echoes an instrument.' );

		$clean = \Coalition\GoogleUCP\Checkout::confirmed_instrument(
			[
				'id'         => 'i1',
				'credential' => [ 'token' => 'x' ],
				'display'    => [
					'last_digits' => '4111111111111111',
					'card_art'    => 'http://insecure.example/art.png',
				],
			]
		);
		$this->assertSame( '1111', $clean['display']['last_digits'], 'Never more than four digits.' );
		$this->assertArrayNotHasKey( 'card_art', $clean['display'], 'HTTPS card art only.' );
		$this->assertArrayNotHasKey( 'credential', $clean );
	}

	// ---------------------------------------------------------------------------------------
	// 2. Google Pay merchant ID: required in Production.
	// ---------------------------------------------------------------------------------------

	public function test_missing_google_pay_merchant_id_fails_the_health_check_in_production_only(): void {
		$this->set_settings( [ 'gpay_merchant_id' => '' ] );
		$this->assertSame( 'warning', \Coalition\GoogleUCP\Admin\Diagnostics::google_pay_merchant_check()['status'], 'Optional in TEST.' );

		WC_Stripe_Mode::$test = false;
		$this->set_settings( [ 'environment' => 'production', 'gpay_merchant_id' => '' ] );
		$check = \Coalition\GoogleUCP\Admin\Diagnostics::google_pay_merchant_check();
		$this->assertSame( 'fail', $check['status'] );
		$this->assertStringContainsString( 'PRODUCTION', $check['message'] );

		$this->set_settings( [ 'environment' => 'production', 'gpay_merchant_id' => 'BCR2DN4T000000' ] );
		$this->assertSame( 'ok', \Coalition\GoogleUCP\Admin\Diagnostics::google_pay_merchant_check()['status'] );
		WC_Stripe_Mode::$test = true;
	}
}
