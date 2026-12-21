<?php
/**
 * Simulated payments ("sandbox mode") for the staging build: the payment side.
 *
 * Plugs into hooks fired by core (includes/class-payment-handler.php). Without this file core
 * never simulates a payment: the hooks return their defaults (no fallback adapter, sandbox mode
 * inactive, unknown outcome).
 *
 * @package Coalition\GoogleUCP\Staging
 */

namespace Coalition\GoogleUCP\Staging;

use Coalition\GoogleUCP\Environment;
use Coalition\GoogleUCP\Logger;
use Coalition\GoogleUCP\Options;
use Coalition\GoogleUCP\PaymentAdapterInterface;
use Coalition\GoogleUCP\SimulatedPaymentAdapter;

defined( 'ABSPATH' ) || exit;

/**
 * Sandbox mode: when simulation is allowed, and what a simulated payment leaves on the order.
 */
final class SandboxPayments {

	/**
	 * Adapter id of simulated payments.
	 */
	public const ADAPTER_ID = 'simulated';

	/**
	 * Register the hooks.
	 */
	public static function register(): void {
		add_filter( 'cucp_sandbox_mode_active', [ self::class, 'filter_active' ] );
		add_filter( 'cucp_fallback_payment_adapter', [ self::class, 'fallback_adapter' ] );
		add_filter( 'cucp_reconcile_payment', [ self::class, 'reconcile' ], 10, 2 );
		add_action( 'cucp_before_payment_complete', [ self::class, 'flag_order' ], 10, 4 );
	}

	/**
	 * Whether simulated (fake) payments are allowed: "sandbox mode" is on, the environment is
	 * explicitly sandbox, and the WooCommerce Stripe Gateway is installed and in test mode. A
	 * store whose Stripe is live, missing, or whose environment is not chosen never simulates.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		return 'yes' === Options::value( 'sandbox_mode' )
			&& Environment::is_sandbox()
			&& 'test' === Environment::stripe_mode();
	}

	/**
	 * Filter cucp_sandbox_mode_active.
	 *
	 * @param mixed $active Value from core (false).
	 * @return bool
	 */
	public static function filter_active( $active ): bool {
		return (bool) $active || self::is_active();
	}

	/**
	 * Filter cucp_fallback_payment_adapter: the simulated adapter, only while sandbox mode is
	 * active (core asks only when no real gateway is available).
	 *
	 * @param mixed $adapter Adapter from core or another callback (null).
	 * @return mixed
	 */
	public static function fallback_adapter( $adapter ) {
		if ( $adapter instanceof PaymentAdapterInterface || ! self::is_active() ) {
			return $adapter;
		}
		return new SimulatedPaymentAdapter();
	}

	/**
	 * Filter cucp_reconcile_payment: a simulated attempt with an unknown outcome took no money.
	 *
	 * @param mixed  $outcome    Outcome so far (unknown).
	 * @param string $adapter_id Adapter id.
	 * @return mixed
	 */
	public static function reconcile( $outcome, $adapter_id ) {
		return self::ADAPTER_ID === $adapter_id ? 'not_paid' : $outcome;
	}

	/**
	 * Action cucp_before_payment_complete: make a simulated payment obvious on the order. The
	 * meta also keeps the order out of the order webhooks (OrderWebhooks::is_ucp_order()).
	 *
	 * @param mixed  $order      Order about to be marked paid (a WC_Order).
	 * @param string $adapter_id Adapter id.
	 * @param mixed  $session    Internal session (array).
	 * @param mixed  $logger     The payment handler's logger.
	 */
	public static function flag_order( $order, $adapter_id, $session = [], $logger = null ): void {
		if ( self::ADAPTER_ID !== $adapter_id || ! $order instanceof \WC_Order ) {
			return;
		}
		// TEST ONLY: no real charge happened. Make that obvious on the order (never sent to Google).
		$order->update_meta_data( '_cucp_simulated_payment', 'yes' );
		$order->set_payment_method_title( 'Google Pay (UCP) - SIMULATED, NOT CHARGED' );
		$order->add_order_note( __( 'SIMULATED PAYMENT: no card was charged (Google UCP sandbox mode).', 'coalition-google-ucp' ) );
		if ( $logger instanceof Logger ) {
			$logger->warning( 'Simulated payment used (sandbox mode)', [ 'session_id' => is_array( $session ) ? ( $session['id'] ?? '' ) : '' ] );
		}
	}
}
