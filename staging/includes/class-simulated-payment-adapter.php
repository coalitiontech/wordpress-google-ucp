<?php
/**
 * Simulated payment adapter (staging build only).
 *
 * @package Coalition\GoogleUCP\Staging
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Simulated payment adapter. TEST ONLY: it never contacts a gateway and never charges anyone.
 *
 * It is not registered as a normal adapter, so an agent cannot select it through `handler_id`.
 * Staging\SandboxPayments offers it through the cucp_fallback_payment_adapter filter only when
 * the "sandbox mode" setting is on (Sandbox environment, Stripe in test mode) and no real gateway
 * is available. The production build has no copy of this class.
 */
class SimulatedPaymentAdapter implements PaymentAdapterInterface {

	/**
	 * Adapter id.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return 'simulated';
	}

	/**
	 * Always available (it is only offered while sandbox mode is active).
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		return true;
	}

	/**
	 * Pretend to charge. A token containing "declined" simulates a card decline.
	 *
	 * @param string    $token        Token.
	 * @param float     $amount       Amount.
	 * @param string    $currency     Currency.
	 * @param \WC_Order $order        Order.
	 * @param array     $extra_params Extra parameters.
	 * @return array
	 */
	public function charge( string $token, float $amount, string $currency, \WC_Order $order, array $extra_params = [] ): array {
		if ( 'tok_chargeDeclined' === $token || str_contains( $token, 'declined' ) ) {
			return [
				'success'        => false,
				'transaction_id' => '',
				'error_code'     => 'card_declined',
				'error_message'  => __( 'The card was declined in sandbox simulation.', 'coalition-google-ucp' ),
				'is_decline'     => true,
			];
		}

		return [
			'success'        => true,
			'transaction_id' => 'cucp_sim_' . bin2hex( random_bytes( 8 ) ),
			'error_code'     => '',
			'error_message'  => '',
			'is_decline'     => false,
		];
	}
}
