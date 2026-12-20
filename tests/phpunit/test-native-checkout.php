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

use Coalition\GoogleUCP\DeferredEmails;
use Coalition\GoogleUCP\Discovery;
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

	// ---------------------------------------------------------------------------------------
	// 3. Payment errors: the checkout with messages; nothing charged is recoverable.
	// ---------------------------------------------------------------------------------------

	public function test_a_decline_returns_the_checkout_with_the_message_first(): void {
		$this->use_adapter( new Cucp_Fake_Declining_Adapter() );
		$session = $this->create_ready_session();

		$data = $this->rest( 'POST', $this->complete_route( $session['id'] ), $this->complete_body() )->get_data();
		$this->assertSame( 'success', $data['ucp']['status'] );
		$this->assertSame( $session['id'], $data['id'] );
		$this->assertSame( SessionManager::STATUS_INCOMPLETE, $data['status'], 'Google: a /complete that cannot complete answers incomplete.' );
		$this->assertSame( [ 'error', 'payment_declined', 'recoverable', '$.payment.instruments[0]' ], [ $data['messages'][0]['type'], $data['messages'][0]['code'], $data['messages'][0]['severity'], $data['messages'][0]['path'] ] );
		foreach ( [ 'line_items', 'totals', 'links', 'currency' ] as $key ) {
			$this->assertArrayHasKey( $key, $data, "Full checkout: $key" );
		}
		$this->assertArrayNotHasKey( 'payment', $data, 'Nothing was confirmed.' );

		// Only the answer says incomplete: the session stays ready, and another payment method completes it.
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, Plugin::instance()->session_manager->get_session( $session['id'] )['status'] );
		$get = $this->rest( 'GET', '/ucp/v1/checkout-sessions/' . $session['id'] )->get_data();
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, $get['status'] );
		$this->use_adapter( new Cucp_Fake_Real_Adapter() );
		$this->assertSame( SessionManager::STATUS_COMPLETED, $this->rest( 'POST', $this->complete_route( $session['id'] ), $this->complete_body() )->get_data()['status'] );
	}

	public function test_a_technical_failure_is_recoverable_and_a_retry_with_the_same_key_runs_again(): void {
		$this->use_adapter( new Cucp_Fake_Broken_Adapter() );
		$session = $this->create_ready_session();
		$headers = [ 'idempotency-key' => 'retry-key-1' ];

		$first = $this->rest( 'POST', $this->complete_route( $session['id'] ), $this->complete_body(), self::API_KEY, $headers )->get_data();
		$this->assertSame( 'payment_failed', $first['messages'][0]['code'] );
		$this->assertSame( 'recoverable', $first['messages'][0]['severity'] );
		$this->assertSame( SessionManager::STATUS_INCOMPLETE, $first['status'] );

		// The gateway is back: the same key is not answered from the stored failure.
		$this->use_adapter( new Cucp_Fake_Real_Adapter() );
		$second = $this->rest( 'POST', $this->complete_route( $session['id'] ), $this->complete_body(), self::API_KEY, $headers )->get_data();
		$this->assertSame( SessionManager::STATUS_COMPLETED, $second['status'] );
	}

	// ---------------------------------------------------------------------------------------
	// 5a. WooCommerce emails are queued during /complete, sent after the answer.
	// ---------------------------------------------------------------------------------------

	public function test_emails_are_deferred_for_complete_requests_only(): void {
		$this->assertNotFalse( has_filter( 'woocommerce_defer_transactional_emails', [ DeferredEmails::class, 'maybe_defer' ] ) );

		$this->assertTrue( DeferredEmails::is_complete_request( 'POST', '/wp-json/ucp/v1/checkout-sessions/abc-123/complete' ) );
		$this->assertTrue( DeferredEmails::is_complete_request( 'post', '/shop/wp-json/ucp/v1/checkout-sessions/abc/complete/?x=1' ) );
		$this->assertTrue( DeferredEmails::is_complete_request( 'POST', '/index.php?rest_route=/ucp/v1/checkout-sessions/abc/complete', '/ucp/v1/checkout-sessions/abc/complete' ) );
		$this->assertFalse( DeferredEmails::is_complete_request( 'GET', '/wp-json/ucp/v1/checkout-sessions/abc/complete' ) );
		$this->assertFalse( DeferredEmails::is_complete_request( 'POST', '/wp-json/ucp/v1/checkout-sessions' ) );
		$this->assertFalse( DeferredEmails::is_complete_request( 'POST', '/wp-json/ucp/v1/checkout-sessions/abc/cancel' ) );
		$this->assertFalse( DeferredEmails::is_complete_request( 'POST', '/checkout/complete' ), 'Only the UCP route.' );

		$saved                     = [ $_SERVER['REQUEST_METHOD'] ?? null, $_SERVER['REQUEST_URI'] ?? null ];
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/wp-json/ucp/v1/checkout-sessions/abc/complete';
		$this->assertTrue( apply_filters( 'woocommerce_defer_transactional_emails', false ) );
		$_SERVER['REQUEST_URI'] = '/wp-json/ucp/v1/checkout-sessions/abc';
		$this->assertFalse( apply_filters( 'woocommerce_defer_transactional_emails', false ), 'Other requests keep the store setting.' );
		$this->assertTrue( DeferredEmails::maybe_defer( true ), 'A store that already defers keeps deferring.' );
		foreach ( [ 'REQUEST_METHOD', 'REQUEST_URI' ] as $i => $key ) {
			if ( null === $saved[ $i ] ) {
				unset( $_SERVER[ $key ] );
			} else {
				$_SERVER[ $key ] = $saved[ $i ];
			}
		}
	}

	public function test_google_pay_allows_pan_only(): void {
		$handlers = Discovery::get_payment_handlers();
		$config   = $handlers[ Discovery::GPAY_NAMESPACE ][0]['config'];
		$this->assertSame( [ 'PAN_ONLY' ], $config['allowed_payment_methods'][0]['parameters']['allowed_auth_methods'] );
	}

	// ---------------------------------------------------------------------------------------
	// 7. A missing billing address is missing_billing_info, before any order or charge.
	// ---------------------------------------------------------------------------------------

	public function test_no_billing_address_is_missing_billing_info_and_nothing_is_charged(): void {
		$adapter = new Cucp_Fake_Real_Adapter();
		$this->use_adapter( $adapter );
		$session = $this->create_ready_session();
		$body    = $this->complete_body();
		unset( $body['payment']['instruments'][0]['billing_address'] );
		$headers = [ 'idempotency-key' => 'billing-key-1' ];

		$data = $this->rest( 'POST', $this->complete_route( $session['id'] ), $body, self::API_KEY, $headers )->get_data();
		$this->assertSame( 'success', $data['ucp']['status'] );
		$this->assertSame( SessionManager::STATUS_INCOMPLETE, $data['status'], 'Google: missing information at /complete answers incomplete.' );
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, Plugin::instance()->session_manager->get_session( $session['id'] )['status'], 'Stored session stays ready.' );
		$this->assertSame( [ 'error', 'missing_billing_info', 'recoverable', '$.payment.instruments[0].billing_address' ], [ $data['messages'][0]['type'], $data['messages'][0]['code'], $data['messages'][0]['severity'], $data['messages'][0]['path'] ] );
		$this->assertSame( 0, $adapter->charges );
		$this->assertSame( [], wc_get_orders( [ 'limit' => -1, 'return' => 'ids', 'meta_key' => '_cucp_session_id', 'meta_value' => $session['id'] ] ), 'No order was created.' ); // phpcs:ignore WordPress.DB.SlowDBQuery

		// The agent adds the address and retries with the same key: it runs again.
		$data = $this->rest( 'POST', $this->complete_route( $session['id'] ), $this->complete_body(), self::API_KEY, $headers )->get_data();
		$this->assertSame( SessionManager::STATUS_COMPLETED, $data['status'] );
		$this->assertSame( 1, $adapter->charges );
	}

	public function test_one_missing_billing_field_is_named_in_the_path(): void {
		$this->use_adapter( new Cucp_Fake_Real_Adapter() );
		$session = $this->create_ready_session();
		$body    = $this->complete_body();
		unset( $body['payment']['instruments'][0]['billing_address']['postal_code'] );

		$data = $this->rest( 'POST', $this->complete_route( $session['id'] ), $body )->get_data();
		$this->assertSame( 'missing_billing_info', $data['messages'][0]['code'] );
		$this->assertSame( '$.payment.instruments[0].billing_address.postal_code', $data['messages'][0]['path'] );

		$this->assertSame( [], \Coalition\GoogleUCP\PaymentHandler::missing_billing_fields( 'gpay', [ 'postal_code' => '94043', 'address_country' => 'US', 'street_address' => '1 A St', 'address_locality' => 'X' ] ) );
		$this->assertSame( [ 'street_address', 'address_locality' ], \Coalition\GoogleUCP\PaymentHandler::missing_billing_fields( 'gpay', [ 'postal_code' => '94043', 'address_country' => 'US' ] ) );
	}

	public function test_billing_is_not_required_when_the_handler_does_not_ask_for_it(): void {
		$filter = static function ( array $config ): array {
			$config['allowed_payment_methods'][0]['parameters']['billing_address_required'] = false;
			return $config;
		};
		add_filter( 'cucp_gpay_handler_config', $filter );
		$this->use_adapter( new Cucp_Fake_Real_Adapter() );
		$session = $this->create_ready_session();
		$body    = $this->complete_body();
		unset( $body['payment']['instruments'][0]['billing_address'] );

		$data = $this->rest( 'POST', $this->complete_route( $session['id'] ), $body )->get_data();
		remove_filter( 'cucp_gpay_handler_config', $filter );
		$this->assertSame( SessionManager::STATUS_COMPLETED, $data['status'] );
	}

	// ---------------------------------------------------------------------------------------
	// 10. Every total has a display_text; every link has a title.
	// ---------------------------------------------------------------------------------------

	public function test_every_total_has_a_display_text_and_every_link_a_title(): void {
		update_option( 'wp_page_for_privacy_policy', self::factory()->post->create( [ 'post_type' => 'page', 'post_status' => 'publish' ] ) );
		$session = $this->create_ready_session();
		$data    = $this->rest( 'GET', '/ucp/v1/checkout-sessions/' . $session['id'] )->get_data();

		foreach ( $data['totals'] as $total ) {
			$this->assertNotSame( '', (string) ( $total['display_text'] ?? '' ), $total['type'] . ' has a display_text' );
		}
		$this->assertSame( 'Total', end( $data['totals'] )['display_text'] );
		$this->assertNotEmpty( $data['links'] );
		foreach ( $data['links'] as $link ) {
			$this->assertNotSame( '', (string) ( $link['title'] ?? '' ), $link['type'] . ' has a title' );
		}
		$this->assertSame( 'Privacy policy', wp_list_filter( $data['links'], [ 'type' => 'privacy_policy' ] ) ? array_values( wp_list_filter( $data['links'], [ 'type' => 'privacy_policy' ] ) )[0]['title'] : '' );
	}

	// ---------------------------------------------------------------------------------------
	// 11. continue_url while the checkout is open, and with unrecoverable errors.
	// ---------------------------------------------------------------------------------------

	public function test_open_checkouts_have_a_continue_url_and_closed_ones_do_not(): void {
		$this->use_adapter( new Cucp_Fake_Real_Adapter() );
		$session = $this->create_ready_session();
		$product = wc_get_product( (int) $session['line_items'][0]['product_id'] );

		$data = $this->rest( 'GET', '/ucp/v1/checkout-sessions/' . $session['id'] )->get_data();
		$this->assertSame( $product->get_permalink(), $data['continue_url'] ?? '', 'Single item: its product page.' );

		$data = $this->rest( 'POST', $this->complete_route( $session['id'] ), $this->complete_body() )->get_data();
		$this->assertSame( SessionManager::STATUS_COMPLETED, $data['status'] );
		$this->assertArrayNotHasKey( 'continue_url', $data );
	}

	public function test_a_multi_item_checkout_continues_at_the_shop(): void {
		$first  = $this->create_virtual_product();
		$second = $this->create_virtual_product( '5.00' );
		$data   = $this->rest(
			'POST',
			'/ucp/v1/checkout-sessions',
			[
				'line_items' => [
					[ 'item' => [ 'id' => (string) $first->get_id() ], 'quantity' => 1 ],
					[ 'item' => [ 'id' => (string) $second->get_id() ], 'quantity' => 1 ],
				],
			]
		)->get_data();
		$this->assertSame( SessionManager::STATUS_INCOMPLETE, $data['status'] );
		$this->assertSame( wc_get_page_permalink( 'shop' ), $data['continue_url'] );

		$filter = static fn() => '';
		add_filter( 'cucp_continue_url', $filter );
		$again = $this->rest( 'GET', '/ucp/v1/checkout-sessions/' . $data['id'] )->get_data();
		remove_filter( 'cucp_continue_url', $filter );
		$this->assertArrayNotHasKey( 'continue_url', $again, 'The filter can leave it out.' );
	}

	public function test_an_unrecoverable_create_error_has_a_continue_url(): void {
		$product = $this->create_virtual_product();
		$product->set_stock_status( 'outofstock' );
		$product->save();
		$data = $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $product->get_id() ], 'quantity' => 1 ] ] ] )->get_data();

		$this->assertSame( 'error', $data['ucp']['status'] );
		$this->assertSame( 'unrecoverable', $data['messages'][0]['severity'] );
		$this->assertSame( wc_get_page_permalink( 'shop' ), $data['continue_url'] ?? '' );
	}
}
