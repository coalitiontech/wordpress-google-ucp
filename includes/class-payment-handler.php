<?php
/**
 * UCP Payment Handler and Gateway Adapters.
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Interface for UCP Payment Gateway Adapters.
 */
interface PaymentAdapterInterface {

	/**
	 * Unique adapter identifier (e.g. 'stripe').
	 *
	 * @return string
	 */
	public function get_id(): string;

	/**
	 * Whether the adapter can really process payments right now (gateway installed and loaded).
	 *
	 * @return bool
	 */
	public function is_available(): bool;

	/**
	 * Charge the payment token for a given amount.
	 *
	 * @param string    $token       Payment credential token (e.g. Stripe token / Google Pay cryptogram).
	 * @param float     $amount      Total amount to charge.
	 * @param string    $currency    ISO 4217 currency code.
	 * @param \WC_Order $order       WooCommerce order object.
	 * @param array     $extra_params Extra session parameters (billing address, email, etc.).
	 * @return array Result array with [ 'success' => bool, 'transaction_id' => string, 'error_code' => string, 'error_message' => string, 'is_decline' => bool ].
	 */
	public function charge( string $token, float $amount, string $currency, \WC_Order $order, array $extra_params = [] ): array;
}

/**
 * Default Payment Adapter for WooCommerce Stripe Gateway.
 */
class StripePaymentAdapter implements PaymentAdapterInterface {

	public function get_id(): string {
		return 'stripe';
	}

	public function is_available(): bool {
		return class_exists( '\WC_Stripe_API' ) && class_exists( '\WC_Gateway_Stripe' );
	}

	public function charge( string $token, float $amount, string $currency, \WC_Order $order, array $extra_params = [] ): array {
		// Never simulate a charge here. Callers check is_available() first; this is a safety net.
		if ( ! $this->is_available() ) {
			return [
				'success'       => false,
				'transaction_id'=> '',
				'error_code'    => 'gateway_unavailable',
				'error_message' => __( 'The payment gateway is not available.', 'coalition-google-ucp' ),
				'is_decline'    => false,
			];
		}

		try {
			$stripe_amount = \WC_Stripe_Helper::get_stripe_amount( $amount, strtolower( $currency ) );
			$post_data = [
				'amount'               => $stripe_amount,
				'currency'             => strtolower( $currency ),
				'source'               => $token,
				'description'          => sprintf( __( 'Google UCP Order #%s', 'coalition-google-ucp' ), $order->get_order_number() ),
				'statement_descriptor' => substr( get_bloginfo( 'name' ), 0, 22 ),
			];

			$response = \WC_Stripe_API::request( $post_data, 'charges' );

			if ( ! empty( $response->error ) ) {
				$code = $response->error->code ?? 'card_declined';
				$is_decline = in_array( $code, [ 'card_declined', 'insufficient_funds', 'expired_card', 'incorrect_cvc' ], true );

				return [
					'success'       => false,
					'transaction_id'=> '',
					'error_code'    => $code,
					'error_message' => $response->error->message ?? __( 'Card was declined.', 'coalition-google-ucp' ),
					'is_decline'    => $is_decline,
				];
			}

			if ( ! empty( $response->id ) && 'succeeded' === ( $response->status ?? '' ) ) {
				return [
					'success'       => true,
					'transaction_id'=> $response->id,
					'error_code'    => '',
					'error_message' => '',
					'is_decline'    => false,
				];
			}

			return [
				'success'       => false,
				'transaction_id'=> '',
				'error_code'    => 'unknown_charge_failure',
				'error_message' => __( 'Payment could not be completed.', 'coalition-google-ucp' ),
				'is_decline'    => true,
			];
		} catch ( \Exception $e ) {
			return [
				'success'       => false,
				'transaction_id'=> '',
				'error_code'    => 'gateway_exception',
				'error_message' => $e->getMessage(),
				'is_decline'    => true,
			];
		}
	}
}

/**
 * Simulated payment adapter. TEST ONLY: it never contacts a gateway and never charges anyone.
 *
 * It is not registered as a normal adapter, so an agent cannot select it through `handler_id`.
 * PaymentHandler uses it only when the "sandbox mode" setting is on (and the environment is not
 * production) and no real gateway is available.
 */
class SimulatedPaymentAdapter implements PaymentAdapterInterface {

	public function get_id(): string {
		return 'simulated';
	}

	public function is_available(): bool {
		return true;
	}

	public function charge( string $token, float $amount, string $currency, \WC_Order $order, array $extra_params = [] ): array {
		// A token containing "declined" simulates a card decline.
		if ( 'tok_chargeDeclined' === $token || str_contains( $token, 'declined' ) ) {
			return [
				'success'       => false,
				'transaction_id'=> '',
				'error_code'    => 'card_declined',
				'error_message' => __( 'The card was declined in sandbox simulation.', 'coalition-google-ucp' ),
				'is_decline'    => true,
			];
		}

		return [
			'success'       => true,
			'transaction_id'=> 'cucp_sim_' . bin2hex( random_bytes( 8 ) ),
			'error_code'    => '',
			'error_message' => '',
			'is_decline'    => false,
		];
	}
}

/**
 * Main Payment Handler orchestrator.
 */
class PaymentHandler {

	private Logger $logger;

	/**
	 * Registered gateway adapters.
	 *
	 * @var array<string, PaymentAdapterInterface>
	 */
	private array $adapters = [];

	/**
	 * Constructor.
	 *
	 * @param Logger $logger
	 */
	public function __construct( Logger $logger ) {
		$this->logger = $logger;

		// Register default Stripe adapter.
		$this->register_adapter( new StripePaymentAdapter() );

		// Hook for external plugins to register custom payment adapters.
		do_action( 'cucp_register_payment_adapters', $this );
	}

	/**
	 * Register an adapter instance.
	 *
	 * @param PaymentAdapterInterface $adapter
	 */
	public function register_adapter( PaymentAdapterInterface $adapter ): void {
		$this->adapters[ $adapter->get_id() ] = $adapter;
	}

	/**
	 * Retrieve adapter by identifier.
	 *
	 * @param string $id
	 * @return PaymentAdapterInterface|null
	 */
	public function get_adapter( string $id ): ?PaymentAdapterInterface {
		return $this->adapters[ $id ] ?? null;
	}

	/**
	 * Whether simulated (fake) payments are allowed: "sandbox mode" is on and the environment
	 * is not production. Production always blocks it.
	 *
	 * @return bool
	 */
	public static function is_sandbox_mode_active(): bool {
		$settings = get_option( 'cucp_settings', [] );
		return isset( $settings['sandbox_mode'] ) && 'yes' === $settings['sandbox_mode']
			&& 'production' !== ( $settings['environment'] ?? 'sandbox' );
	}

	/**
	 * Pick the adapter that will really process this payment.
	 *
	 * Returns the requested real adapter if it is available. Otherwise returns the simulated
	 * adapter only when sandbox mode is active. Otherwise null (no payment can be processed).
	 *
	 * @param string $handler_id Payment handler id sent by the agent.
	 * @return PaymentAdapterInterface|null
	 */
	private function resolve_adapter( string $handler_id ): ?PaymentAdapterInterface {
		// Unknown handler ids fall back to Stripe (to be reworked: see docs/ucp-status.md).
		$adapter = $this->get_adapter( $handler_id ) ?? $this->get_adapter( 'stripe' );

		if ( $adapter && $adapter->is_available() ) {
			return $adapter;
		}

		if ( self::is_sandbox_mode_active() ) {
			return new SimulatedPaymentAdapter();
		}

		return null;
	}

	/**
	 * Build a UCP error response (HTTP 200 + messages[]) for payment errors.
	 *
	 * @param string $code     UCP/Google error code (payment_declined, payment_failed, ...).
	 * @param string $content  Human-readable message (must not leak internals).
	 * @param string $severity recoverable | unrecoverable.
	 * @return array
	 */
	private function build_payment_error_payload( string $code, string $content, string $severity ): array {
		$settings = get_option( 'cucp_settings', [] );

		return [
			'ucp'      => [
				'version' => ! empty( $settings['ucp_version'] ) ? $settings['ucp_version'] : '2026-04-08',
				'status'  => 'error',
			],
			'messages' => [
				[
					'type'     => 'error',
					'code'     => $code,
					'path'     => '$.payment.instruments[0]',
					'content'  => $content,
					'severity' => $severity,
				],
			],
		];
	}

	/**
	 * Process payment credential and create the WooCommerce Order (HPOS compatible).
	 *
	 * @param array $session
	 * @param array $complete_payload
	 * @return array|\WP_Error
	 */
	public function process_payment_and_create_order( array $session, array $complete_payload ) {
		// Merge any payment data from /complete payload into session.
		$payment_data = $complete_payload['payment'] ?? $session['payment'] ?? [];
		$instruments  = $payment_data['instruments'] ?? [];

		if ( empty( $instruments ) || ! is_array( $instruments ) ) {
			return new \WP_Error(
				'cucp_missing_payment',
				__( 'Missing payment instrument in checkout completion request.', 'coalition-google-ucp' ),
				[ 'status' => 400 ]
			);
		}

		$primary_instrument = $instruments[0];
		$token              = $primary_instrument['credential']['token'] ?? '';
		$handler_id         = $primary_instrument['handler_id'] ?? 'stripe';

		if ( empty( $token ) ) {
			return new \WP_Error(
				'cucp_missing_token',
				__( 'Payment credential token is required to complete checkout.', 'coalition-google-ucp' ),
				[ 'status' => 400 ]
			);
		}

		// Resolve the adapter BEFORE creating an order, so a missing gateway leaves no orphan order.
		$adapter = $this->resolve_adapter( (string) $handler_id );
		if ( null === $adapter ) {
			$this->logger->error( 'No payment gateway available to complete checkout (sandbox mode is off)', [
				'session_id' => $session['id'] ?? '',
				'handler_id' => (string) $handler_id,
			] );

			return [
				'is_payment_error' => true,
				'payload'          => $this->build_payment_error_payload(
					'payment_failed',
					__( 'Payment could not be processed.', 'coalition-google-ucp' ),
					'unrecoverable'
				),
			];
		}

		// 1. Create WooCommerce Order in 'pending' state.
		$order = $this->create_wc_order_from_session( $session );
		if ( is_wp_error( $order ) ) {
			return $order;
		}

		// 2. Execute Payment Charge.
		$amount   = (float) $session['totals']['grand_total'];
		$currency = $session['currency'];

		$charge_result = $adapter->charge( $token, $amount, $currency, $order, [
			'billing_address' => $session['billing_address'] ?? [],
			'buyer_email'     => $session['buyer_email'] ?? $order->get_billing_email(),
		] );

		// 3. Handle Payment Declines (Soft Decline per Section 4).
		if ( ! $charge_result['success'] ) {
			$this->logger->warning( 'Payment attempt failed/declined', [
				'session_id' => $session['id'],
				'order_id'   => $order->get_id(),
				'error_code' => $charge_result['error_code'],
			] );

			$order->update_status( 'failed', sprintf( __( 'Google UCP payment failed: %s', 'coalition-google-ucp' ), $charge_result['error_message'] ) );

			// HTTP 200 + messages[]: a decline is recoverable (buyer picks another payment method);
			// a technical failure (no decision from the bank/gateway) is payment_failed.
			if ( ! empty( $charge_result['is_decline'] ) ) {
				$payload = $this->build_payment_error_payload(
					'payment_declined',
					__( 'Payment was declined by the issuer. Try a different payment method or contact your bank.', 'coalition-google-ucp' ),
					'recoverable'
				);
			} else {
				$payload = $this->build_payment_error_payload(
					'payment_failed',
					__( 'Payment could not be processed.', 'coalition-google-ucp' ),
					'unrecoverable'
				);
			}

			return [
				'is_payment_error' => true,
				'payload'          => $payload,
			];
		}

		// 4. Payment Succeeded: finalize Order.
		$order->payment_complete( $charge_result['transaction_id'] );
		$order->add_order_note( sprintf( __( 'Google UCP payment authorized via %s. Transaction ID: %s', 'coalition-google-ucp' ), $adapter->get_id(), $charge_result['transaction_id'] ) );
		$order->update_meta_data( '_cucp_session_id', $session['id'] );
		$order->update_meta_data( '_cucp_payment_handler', $adapter->get_id() );
		if ( $adapter instanceof SimulatedPaymentAdapter ) {
			// TEST ONLY: no real charge happened. Make that obvious on the order.
			$order->update_meta_data( '_cucp_simulated_payment', 'yes' );
			$order->set_payment_method_title( 'Google Pay (UCP) - SIMULATED, NOT CHARGED' );
			$order->add_order_note( __( 'SIMULATED PAYMENT: no card was charged (Google UCP sandbox mode).', 'coalition-google-ucp' ) );
			$this->logger->warning( 'Simulated payment used (sandbox mode)', [ 'session_id' => $session['id'] ?? '' ] );
		}
		$order->save();

		$this->logger->info( 'Order successfully completed via UCP', [
			'session_id' => $session['id'],
			'order_id'   => $order->get_id(),
			'tx_id'      => $charge_result['transaction_id'],
		] );

		return [
			'is_payment_error' => false,
			'order_id'     => $order->get_id(),
			'order_number' => $order->get_order_number(),
			'order_url'    => $order->get_checkout_order_received_url(),
		];
	}

	/**
	 * Create WooCommerce Order from Session data (HPOS compatible).
	 *
	 * @param array $session
	 * @return \WC_Order|\WP_Error
	 */
	private function create_wc_order_from_session( array $session ) {
		try {
			$order = wc_create_order();
			if ( is_wp_error( $order ) ) {
				return $order;
			}

			// Add Line items.
			foreach ( $session['line_items'] as $item ) {
				$product = wc_get_product( $item['product_id'] );
				if ( ! $product ) {
					continue;
				}
				$order->add_product( $product, (int) $item['quantity'], [
					'subtotal' => (float) $item['total_price'],
					'total'    => (float) $item['total_price'],
				] );
			}

			// Addresses.
			$shipping_address = $session['shipping_address'] ?? [];
			$billing_address  = $session['billing_address'] ?? $shipping_address;

			$formatted_shipping = [
				'first_name' => sanitize_text_field( $shipping_address['first_name'] ?? $shipping_address['name'] ?? '' ),
				'last_name'  => sanitize_text_field( $shipping_address['last_name'] ?? '' ),
				'address_1'  => sanitize_text_field( $shipping_address['address_line_1'] ?? $shipping_address['street_address'] ?? '' ),
				'address_2'  => sanitize_text_field( $shipping_address['address_line_2'] ?? '' ),
				'city'       => sanitize_text_field( $shipping_address['locality'] ?? $shipping_address['city'] ?? '' ),
				'state'      => sanitize_text_field( $shipping_address['region'] ?? $shipping_address['state'] ?? '' ),
				'postcode'   => sanitize_text_field( $shipping_address['postal_code'] ?? '' ),
				'country'    => sanitize_text_field( $shipping_address['country'] ?? 'US' ),
			];

			$formatted_billing = [
				'first_name' => sanitize_text_field( $billing_address['first_name'] ?? $billing_address['name'] ?? '' ),
				'last_name'  => sanitize_text_field( $billing_address['last_name'] ?? '' ),
				'address_1'  => sanitize_text_field( $billing_address['address_line_1'] ?? $billing_address['street_address'] ?? '' ),
				'address_2'  => sanitize_text_field( $billing_address['address_line_2'] ?? '' ),
				'city'       => sanitize_text_field( $billing_address['locality'] ?? $billing_address['city'] ?? '' ),
				'state'      => sanitize_text_field( $billing_address['region'] ?? $billing_address['state'] ?? '' ),
				'postcode'   => sanitize_text_field( $billing_address['postal_code'] ?? '' ),
				'country'    => sanitize_text_field( $billing_address['country'] ?? 'US' ),
				'email'      => sanitize_email( $session['buyer_email'] ?? $billing_address['email'] ?? 'guest@ucp.google.com' ),
				'phone'      => sanitize_text_field( $billing_address['phone'] ?? '' ),
			];

			$order->set_address( $formatted_shipping, 'shipping' );
			$order->set_address( $formatted_billing, 'billing' );

			// Add Shipping item.
			$selected_option_id = $session['selected_fulfillment_option_id'] ?? '';
			if ( ! empty( $selected_option_id ) && ! empty( $session['fulfillment_options'] ) ) {
				foreach ( $session['fulfillment_options'] as $opt ) {
					if ( $opt['id'] === $selected_option_id ) {
						$shipping_item = new \WC_Order_Item_Shipping();
						$shipping_item->set_method_title( $opt['title'] );
						$shipping_item->set_method_id( 'cucp_shipping' );
						$shipping_item->set_total( (float) $opt['price'] );
						$order->add_item( $shipping_item );
						break;
					}
				}
			}

			// Add coupons if applied.
			if ( ! empty( $session['coupons'] ) && is_array( $session['coupons'] ) ) {
				foreach ( $session['coupons'] as $coupon_code ) {
					$order->apply_coupon( sanitize_text_field( $coupon_code ) );
				}
			}

			// Set totals and save.
			$order->set_currency( $session['currency'] );
			$order->calculate_totals();
			$order->set_payment_method( 'cucp_google_pay' );
			$order->set_payment_method_title( 'Google Pay (UCP)' );
			$order->update_meta_data( '_cucp_session_id', $session['id'] );
			$order->save();

			return $order;
		} catch ( \Exception $e ) {
			$this->logger->error( 'Exception creating WC Order', [ 'error' => $e->getMessage() ] );
			return new \WP_Error( 'cucp_order_creation_failed', $e->getMessage(), [ 'status' => 500 ] );
		}
	}
}
