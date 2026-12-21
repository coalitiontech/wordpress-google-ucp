<?php
/**
 * PaymentHandler: adapter selection, sandbox mode, UCP payment error payloads. Real WC orders.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\PaymentHandler;
use Coalition\GoogleUCP\StripePaymentAdapter;

class Test_Payment_Handler extends Cucp_Test_Case {

	private Cucp_Recording_Logger $logger;

	public function set_up(): void {
		parent::set_up();
		$this->logger = new Cucp_Recording_Logger();
	}

	/** A real ready session (one 25.00 virtual product), with a payment instrument. */
	private function session( string $handler = 'gpay', string $token = 'tok_ok' ): array {
		return $this->create_ready_session() + [
			'payment' => [
				'instruments' => [
					[
						'handler_id'      => $handler,
						'credential'      => [ 'token' => $token ],
						'billing_address' => self::BILLING_ADDRESS,
					],
				],
			],
		];
	}

	/** @param \Coalition\GoogleUCP\PaymentAdapterInterface|null $adapter Optional adapter to register first. */
	private function complete( $adapter, array $session ): array {
		$handler = new PaymentHandler( $this->logger );
		if ( $adapter ) {
			$handler->register_adapter( $adapter );
		}
		return $handler->process_payment_and_create_order( $session, [ 'payment' => $session['payment'] ] );
	}

	private function assert_payment_failed( array $result ): void {
		$this->assertTrue( $result['is_payment_error'] );
		$this->assertSame( 'error', $result['payload']['ucp']['status'] );
		$message = $result['payload']['messages'][0];
		$this->assertSame( 'error', $message['type'] );
		$this->assertSame( 'payment_failed', $message['code'] );
		$this->assertSame( 'recoverable', $message['severity'], 'Nothing was charged: the buyer can try again.' );
		$this->assertSame( '$.payment.instruments[0]', $message['path'] );
	}

	public function test_stripe_adapter_never_simulates_a_charge(): void {
		$adapter = new StripePaymentAdapter();
		$order   = new WC_Order();

		$this->assertFalse( $adapter->is_available() );
		foreach ( [ 'tok_ok', 'tok_chargeDeclined' ] as $token ) {
			$result = $adapter->charge( $token, 50.00, 'USD', $order );
			$this->assertFalse( $result['success'] );
			$this->assertFalse( $result['is_decline'] );
			$this->assertSame( 'gateway_unavailable', $result['error_code'] );
			$this->assertSame( '', $result['transaction_id'] );
		}
	}

	public function test_no_gateway_and_sandbox_off_returns_payment_failed_and_creates_no_order(): void {
		$this->set_settings(
			[
				'environment'  => 'sandbox',
				'sandbox_mode' => 'no',
			]
		);
		$before = $this->count_orders();

		$result = $this->complete( null, $this->session() );

		$this->assert_payment_failed( $result );
		$this->assertArrayNotHasKey( 'order_id', $result );
		$this->assertSame( $before, $this->count_orders() );
		$this->assertTrue( $this->logger->has_level( 'error' ) );
		$this->assertStringNotContainsString( 'tok_ok', wp_json_encode( $this->logger->entries ), 'Tokens must never be logged.' );
	}

	public function test_missing_sandbox_setting_counts_as_off(): void {
		$payments = get_option( 'cucp_payments' );
		unset( $payments['sandbox_mode'] );
		update_option( 'cucp_payments', $payments );

		$result = $this->complete( null, $this->session() );

		$this->assert_payment_failed( $result );
		$this->assertFalse( PaymentHandler::is_sandbox_mode_active() );
	}

	public function test_agent_cannot_select_the_simulated_adapter(): void {
		$this->set_settings( [ 'sandbox_mode' => 'no' ] );
		$before = $this->count_orders();

		$result = $this->complete( null, $this->session( 'simulated' ) );

		$this->assertTrue( $result['is_payment_error'] );
		$this->assertSame( 'payment_ineligible', $result['payload']['messages'][0]['code'] );
		$this->assertSame( $before, $this->count_orders() );
	}

	public function test_sandbox_mode_without_gateway_simulates_and_flags_the_order(): void {
		$this->require_staging();
		$this->set_settings(
			[
				'environment'  => 'sandbox',
				'sandbox_mode' => 'yes',
			]
		);

		$result = $this->complete( null, $this->session() );

		$this->assertFalse( $result['is_payment_error'] );
		$order = wc_get_order( $result['order_id'] );
		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( 'yes', $order->get_meta( '_cucp_simulated_payment' ) );
		$this->assertSame( 'simulated', $order->get_meta( '_cucp_payment_handler' ) );
		$this->assertStringStartsWith( 'cucp_sim_', $order->get_transaction_id() );
		$this->assertStringContainsString( 'SIMULATED', $order->get_payment_method_title() );
		$notes = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );
		$this->assertNotEmpty( array_filter( $notes, static fn( $n ) => str_contains( $n, 'SIMULATED PAYMENT' ) ) );
		$this->assertTrue( $this->logger->has_level( 'warning' ) );
	}

	public function test_sandbox_mode_is_blocked_in_production(): void {
		$this->set_settings(
			[
				'environment'  => 'production',
				'sandbox_mode' => 'yes',
			]
		);
		$before = $this->count_orders();

		$result = $this->complete( null, $this->session() );

		$this->assertFalse( PaymentHandler::is_sandbox_mode_active() );
		$this->assert_payment_failed( $result );
		$this->assertSame( $before, $this->count_orders() );
	}

	public function test_simulated_decline_token_returns_payment_declined(): void {
		$this->require_staging();
		$this->set_settings( [ 'sandbox_mode' => 'yes' ] );

		$result  = $this->complete( null, $this->session( 'gpay', 'tok_chargeDeclined' ) );
		$message = $result['payload']['messages'][0];

		$this->assertTrue( $result['is_payment_error'] );
		$this->assertSame( 'error', $result['payload']['ucp']['status'] );
		$this->assertSame( 'payment_declined', $message['code'] );
		$this->assertSame( 'recoverable', $message['severity'] );
		$this->assertSame( '$.payment.instruments[0]', $message['path'] );
		$this->assertArrayNotHasKey( 'error', $result['payload'], 'The old custom error{} object must be gone.' );
		$this->assertStringNotContainsString( 'sandbox simulation', $message['content'], 'Gateway text must not leak.' );
	}

	public function test_real_gateway_is_used_even_when_sandbox_mode_is_on(): void {
		$this->set_settings( [ 'sandbox_mode' => 'yes' ] );
		$real = new Cucp_Fake_Real_Adapter();

		$result = $this->complete( $real, $this->session() );

		$this->assertFalse( $result['is_payment_error'] );
		$this->assertSame( 1, $real->charges );
		$order = wc_get_order( $result['order_id'] );
		$this->assertSame( 'ch_real_1', $order->get_transaction_id() );
		$this->assertSame( '', (string) $order->get_meta( '_cucp_simulated_payment' ) );
		$this->assertSame( 'stripe', $order->get_meta( '_cucp_payment_handler' ) );
	}

	public function test_gateway_technical_failure_is_payment_failed_not_declined(): void {
		$result = $this->complete( new Cucp_Fake_Broken_Adapter(), $this->session() );

		$this->assert_payment_failed( $result );
		$this->assertStringNotContainsString( 'gateway timeout', wp_json_encode( $result ), 'Raw gateway errors must not leak.' );
	}
}
