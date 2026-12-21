<?php
/**
 * Shared base test case: real WordPress + WooCommerce + plugin, with helpers.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\PaymentAdapterInterface;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\StripePaymentAdapter;

abstract class Cucp_Test_Case extends WP_UnitTestCase {

	protected const API_KEY = 'test-bearer-key';

	public function set_up(): void {
		parent::set_up();

		$this->set_settings( [] );
		\Coalition\GoogleUCP\Secrets::set_api_key( self::API_KEY );

		// The UCP endpoints require HTTPS (the test site is http://example.org, not localhost).
		$_SERVER['HTTPS'] = 'on';
		if ( method_exists( 'WC_Stripe_API', 'reset' ) ) {
			WC_Stripe_API::reset(); // Offline stubs only; the stripe-live group loads the real plugin.
		}

		// Never make a real outbound HTTP request (e.g. order webhooks) from a test.
		add_filter(
			'pre_http_request',
			static function () {
				return new WP_Error( 'cucp_tests_no_http', 'Outbound HTTP is blocked in tests.' );
			}
		);

		// Fresh REST server so routes are registered against this test's state.
		global $wp_rest_server;
		$wp_rest_server = null;
		rest_get_server();
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		unset( $_SERVER['HTTPS'] );

		// Put the real (Stripe) adapter back after tests that swapped it.
		Plugin::instance()->payment_handler->register_adapter( new StripePaymentAdapter() );

		parent::tear_down();
	}

	/**
	 * Skip unless the staging/ add-on is loaded (simulated payments, Sandbox mode field).
	 */
	protected function require_staging(): void {
		if ( ! defined( 'CUCP_STAGING_LOADED' ) ) {
			$this->markTestSkipped( 'Needs staging/ (production build run).' );
		}
	}

	/**
	 * Skip unless the plugin runs without staging/ (CUCP_TEST_NO_STAGING=1).
	 */
	protected function require_no_staging(): void {
		if ( defined( 'CUCP_STAGING_LOADED' ) ) {
			$this->markTestSkipped( 'Production build only: run with CUCP_TEST_NO_STAGING=1.' );
		}
	}

	/**
	 * Replace plugin settings with known defaults plus overrides.
	 *
	 * @param array $overrides Settings to override.
	 */
	protected function set_settings( array $overrides ): void {
		\Coalition\GoogleUCP\Options::replace(
			array_merge(
				[
					'environment'          => 'sandbox',
					'ucp_version'          => '2026-04-08',
					'partner_id'           => 'test_partner_123',
					'gpay_merchant_id'     => 'test_gpay_merchant_789',
					'product_id_mapping'   => 'id',
					'privacy_policy_url'   => 'https://example.org/privacy',
					'terms_of_service_url' => 'https://example.org/terms',
					'debug_logging'        => 'no',
					'sandbox_mode'         => 'no',
				],
				$overrides
			)
		);
	}

	/**
	 * Swap the payment adapter used for the given handler id (restored in tear_down).
	 *
	 * @param PaymentAdapterInterface $adapter Adapter (its get_id() is the key).
	 */
	protected function use_adapter( PaymentAdapterInterface $adapter ): void {
		Plugin::instance()->payment_handler->register_adapter( $adapter );
	}

	/**
	 * Number of WooCommerce orders that exist (any status).
	 *
	 * @return int
	 */
	protected function count_orders(): int {
		return count(
			wc_get_orders(
				[
					'limit'  => -1,
					'return' => 'ids',
					'status' => array_keys( wc_get_order_statuses() ),
				]
			)
		);
	}

	/**
	 * Create a published virtual simple product (no shipping needed).
	 *
	 * @param string $price Regular price.
	 * @return WC_Product_Simple
	 */
	protected function create_virtual_product( string $price = '25.00' ): WC_Product_Simple {
		$product = new WC_Product_Simple();
		$product->set_name( 'Test virtual product' );
		$product->set_regular_price( $price );
		$product->set_virtual( true );
		$product->set_stock_status( 'instock' );
		$product->set_status( 'publish' );
		$product->save();
		return $product;
	}

	/**
	 * Create a real checkout session row for a virtual product, ready for /complete.
	 *
	 * @return array The internal session (has ['id']).
	 */
	protected function create_ready_session(): array {
		$product = $this->create_virtual_product();
		$session = Plugin::instance()->session_manager->create_session(
			[
				'line_items' => [
					[
						'item'     => [ 'id' => (string) $product->get_id() ],
						'quantity' => 1,
					],
				],
				'buyer'      => [ 'email' => 'buyer@example.org' ],
			]
		);
		$this->assertIsArray( $session, 'Session should be created.' );
		return $session;
	}

	/**
	 * A Stripe PaymentIntent of a session, as Stripe returns it (metadata, amount, currency).
	 *
	 * @param array  $session Internal session.
	 * @param string $id      PaymentIntent id (pi_x; its charge is ch_x).
	 * @param string $status  Status.
	 * @return object
	 */
	protected function stripe_intent( array $session, string $id, string $status = 'succeeded' ): object {
		return (object) [
			'id'            => $id,
			'status'        => $status,
			'latest_charge' => 'ch_' . substr( $id, 3 ),
			'amount'        => (int) ( $session['amounts']['total'] ?? 0 ),
			'currency'      => strtolower( (string) ( $session['currency'] ?? 'usd' ) ),
			'metadata'      => (object) [ 'cucp_session_id' => (string) $session['id'] ],
		];
	}

	/**
	 * Billing address sent with the instruments of complete_body().
	 */
	protected const BILLING_ADDRESS = [
		'street_address'   => '1 Billing Way',
		'address_locality' => 'Mountain View',
		'address_region'   => 'CA',
		'postal_code'      => '94043',
		'address_country'  => 'US',
	];

	/**
	 * Body for POST /complete with one Google Pay instrument (UCP 2026-04-08 shape), with a
	 * billing address (no names: those come from the buyer).
	 *
	 * @param string $handler_id Payment handler id on the instrument.
	 * @param string $token      Payment credential token.
	 * @return array
	 */
	protected function complete_body( string $handler_id = 'gpay', string $token = 'tok_test' ): array {
		return [
			'payment' => [
				'instruments' => [
					[
						'id'              => 'pi_1',
						'handler_id'      => $handler_id,
						'type'            => 'card',
						'selected'        => true,
						'credential'      => [
							'type'  => 'PAYMENT_GATEWAY',
							'token' => $token,
						],
						// Google Pay sends one (the handler sets billing_address_required).
						'billing_address' => self::BILLING_ADDRESS,
					],
				],
			],
		];
	}

	/**
	 * Dispatch a REST request through the real server (routes, permission_callback, callbacks).
	 *
	 * @param string      $method  HTTP method.
	 * @param string      $route   Route, e.g. /ucp/v1/checkout-sessions/{id}/complete.
	 * @param array       $body    JSON body.
	 * @param string|null $api_key API key (X-API-Key header), or null for no key.
	 * @param array       $headers Extra headers (name => value).
	 * @return WP_REST_Response
	 */
	protected function rest( string $method, string $route, array $body = [], ?string $api_key = self::API_KEY, array $headers = [] ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		$request->set_header( 'content-type', 'application/json' );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		if ( null !== $api_key ) {
			$request->set_header( 'x-api-key', $api_key );
		}
		$request->set_body( wp_json_encode( $body ) );
		return rest_get_server()->dispatch( $request );
	}
}
