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
	 * @param array     $extra_params Extra session parameters (billing address, email, session_id,
	 *                                attempt, prior_attempt).
	 * @return array Result array with [ 'success' => bool, 'transaction_id' => string, 'error_code' => string,
	 *               'error_message' => string, 'is_decline' => bool ]. Optional: 'unknown' => true when
	 *               the gateway may or may not have charged (timeout, outage): the order is kept and the
	 *               outcome is reconciled later; 'advance_attempt' => true when the gateway confirmed
	 *               that nothing was charged (the next attempt may use a new gateway idempotency key).
	 */
	public function charge( string $token, float $amount, string $currency, \WC_Order $order, array $extra_params = [] ): array;
}

/**
 * Google Pay through the WooCommerce Stripe Gateway plugin (Stripe PaymentIntents).
 *
 * Google Pay tokenizes the card for Stripe ("gateway": "stripe" in the profile). The UCP
 * credential token is the Google Pay token: a JSON string whose "id" is a Stripe card token
 * (tok_...). It is charged with one confirmed PaymentIntent. Payments that need 3-D Secure
 * cannot be authenticated in a server-to-server call (error_on_requires_action) and are
 * reported as a recoverable decline.
 * https://docs.stripe.com/google-pay?platform=web
 * https://developers.google.com/pay/api/web/guides/tutorial#tokenization
 */
class StripePaymentAdapter implements PaymentAdapterInterface {

	/**
	 * Stripe API version Google Pay tokenizes for (Google Pay x Stripe docs).
	 */
	public const GPAY_STRIPE_VERSION = '2018-10-31';

	public function get_id(): string {
		return 'stripe';
	}

	public function is_available(): bool {
		if ( ! class_exists( '\WC_Stripe_API' ) || ! class_exists( '\WC_Stripe_Helper' ) ) {
			return false;
		}
		// Keys for the active Stripe mode (test or live) are set.
		return (bool) \WC_Stripe_Helper::is_connected();
	}

	/**
	 * Publishable key for the Stripe mode in use (test or live).
	 *
	 * @return string
	 */
	public static function publishable_key(): string {
		if ( ! class_exists( '\WC_Stripe_Helper' ) ) {
			return '';
		}
		$settings = \WC_Stripe_Helper::get_stripe_settings();
		$test     = class_exists( '\WC_Stripe_Mode' ) ? \WC_Stripe_Mode::is_test() : ( 'yes' === ( $settings['testmode'] ?? 'no' ) );
		return (string) ( $test ? ( $settings['test_publishable_key'] ?? '' ) : ( $settings['publishable_key'] ?? '' ) );
	}

	/**
	 * Google Pay tokenization specification for Stripe (goes into the profile).
	 *
	 * @return array
	 */
	public static function tokenization_specification(): array {
		return [
			'type'       => 'PAYMENT_GATEWAY',
			'parameters' => [
				'gateway'               => 'stripe',
				'stripe:version'        => self::GPAY_STRIPE_VERSION,
				'stripe:publishableKey' => self::publishable_key(),
			],
		];
	}

	/**
	 * Stripe card token from the UCP credential token (Google Pay token JSON, or a bare tok_/pm_).
	 *
	 * @param string $token Credential token.
	 * @return string Token id, or '' if none found.
	 */
	public static function stripe_token_from_credential( string $token ): string {
		$token = trim( $token );
		if ( preg_match( '/^(tok|pm)_[A-Za-z0-9_]+$/', $token ) ) {
			return $token;
		}
		$decoded = json_decode( $token, true );
		$id      = is_array( $decoded ) ? (string) ( $decoded['id'] ?? '' ) : '';
		return preg_match( '/^(tok|pm)_[A-Za-z0-9_]+$/', $id ) ? $id : '';
	}

	/**
	 * What Stripe knows about payments for a session (PaymentIntents with metadata
	 * cucp_session_id), used before every charge and to reconcile an unknown outcome.
	 *
	 * Uses the Stripe Search API. Search results can lag up to about a minute behind; the
	 * /complete lock timeout (at least 180 s) is longer than the Stripe request timeout (70 s)
	 * plus that lag, so an interrupted attempt is visible by the time it is reconciled.
	 * https://docs.stripe.com/search#data-freshness
	 *
	 * @param string $session_id Session UUID.
	 * @return array{state: string, intent?: object} state: succeeded (intent set), processing,
	 *               none, or lookup_failed.
	 */
	public static function lookup_session_payment( string $session_id ): array {
		if ( ! class_exists( '\WC_Stripe_API' ) || ! preg_match( '/^[A-Za-z0-9-]+$/', $session_id ) ) {
			return [ 'state' => 'lookup_failed' ];
		}
		$query = "metadata['cucp_session_id']:'" . $session_id . "'";
		try {
			$result = \WC_Stripe_API::retrieve( 'payment_intents/search?limit=20&query=' . rawurlencode( $query ) );
		} catch ( \Exception $e ) {
			return [ 'state' => 'lookup_failed' ];
		}
		if ( ! is_object( $result ) || ! empty( $result->error ) || ! isset( $result->data ) || ! is_array( $result->data ) ) {
			return [ 'state' => 'lookup_failed' ];
		}
		$processing = false;
		foreach ( $result->data as $intent ) {
			$status = is_object( $intent ) ? (string) ( $intent->status ?? '' ) : '';
			if ( 'succeeded' === $status ) {
				return [
					'state'  => 'succeeded',
					'intent' => $intent,
				];
			}
			// Still being processed (or authorized, not captured): the money may yet move.
			$processing = $processing || in_array( $status, [ 'processing', 'requires_capture' ], true );
		}
		return [ 'state' => $processing ? 'processing' : 'none' ];
	}

	/**
	 * Success result for a PaymentIntent found by reconciliation (no new charge).
	 *
	 * @param object $intent   Stripe PaymentIntent that succeeded.
	 * @param string $currency ISO currency.
	 * @return array
	 */
	public static function linked_result( object $intent, string $currency ): array {
		return self::success( $intent, $currency, true );
	}

	/**
	 * Success result for a PaymentIntent.
	 *
	 * @param object $intent   Stripe PaymentIntent.
	 * @param string $currency ISO currency.
	 * @param bool   $reused   True when an earlier PaymentIntent was linked instead of charging.
	 * @return array
	 */
	private static function success( object $intent, string $currency, bool $reused ): array {
		$charge_id = is_string( $intent->latest_charge ?? null ) ? $intent->latest_charge : (string) $intent->id;
		$meta      = [
			'_stripe_intent_id'       => (string) $intent->id,
			'_stripe_charge_captured' => 'yes',
			'_stripe_currency'        => strtoupper( $currency ),
		];
		if ( $reused ) {
			$meta['_cucp_reused_payment_intent'] = 'yes';
		}
		return [
			'success'        => true,
			'transaction_id' => $charge_id,
			'error_code'     => '',
			'error_message'  => '',
			'is_decline'     => false,
			'reused'         => $reused,
			// Lets the Stripe plugin refund the order from the WooCommerce admin.
			'payment_method' => 'stripe',
			'meta'           => $meta,
		];
	}

	public function charge( string $token, float $amount, string $currency, \WC_Order $order, array $extra_params = [] ): array {
		// Never simulate a charge here. Callers check is_available() first; this is a safety net.
		if ( ! $this->is_available() ) {
			return self::failure( 'gateway_unavailable', __( 'The payment gateway is not available.', 'coalition-google-ucp' ), false );
		}

		$card_token = self::stripe_token_from_credential( $token );
		if ( '' === $card_token ) {
			return self::failure( 'invalid_credential', __( 'The payment credential could not be read.', 'coalition-google-ucp' ), false );
		}

		$session_id = (string) ( $extra_params['session_id'] ?? '' );
		$attempt    = max( 1, (int) ( $extra_params['attempt'] ?? 1 ) );

		// Never charge a session twice: if an earlier attempt already took the money (e.g. it
		// crashed before the order was marked paid), link that PaymentIntent instead.
		$existing = self::lookup_session_payment( $session_id );
		if ( 'succeeded' === $existing['state'] && isset( $existing['intent'] ) ) {
			return self::success( $existing['intent'], $currency, true );
		}
		if ( 'processing' === $existing['state'] ) {
			// An earlier payment is still being processed: its outcome decides, not a new charge.
			return self::failure( 'intent_processing', __( 'An earlier payment is still being processed.', 'coalition-google-ucp' ), false, true );
		}
		if ( 'lookup_failed' === $existing['state'] && ! empty( $extra_params['prior_attempt'] ) ) {
			// An earlier attempt is unresolved and Stripe cannot be checked: do not risk a second charge.
			return self::failure( 'intent_lookup_failed', __( 'Could not check for an earlier payment.', 'coalition-google-ucp' ), false );
		}

		$request = [
			'amount'                   => \WC_Stripe_Helper::get_stripe_amount( $amount, strtolower( $currency ) ),
			'currency'                 => strtolower( $currency ),
			'confirm'                  => 'true',
			'error_on_requires_action' => 'true',
			'payment_method_types'     => [ 'card' ],
			/* translators: %s: site name. */
			'description'              => sprintf( __( '%s - Google UCP order', 'coalition-google-ucp' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			'metadata'                 => [
				'cucp_session_id' => $session_id,
				'source'          => 'google_ucp',
			],
		];
		if ( str_starts_with( $card_token, 'pm_' ) ) {
			$request['payment_method'] = $card_token;
		} else {
			$request['payment_method_data'] = [
				'type' => 'card',
				'card' => [ 'token' => $card_token ],
			];
		}
		// No receipt_email: Stripe would send its own receipt on top of the WooCommerce emails.

		// Same session + attempt + amount = same Stripe request, whatever the token: a retry with a
		// new Google Pay token cannot create a second PaymentIntent while the attempt's outcome is
		// open. The attempt only advances after Stripe confirmed that nothing was charged (decline,
		// invalid request, or reconciliation finding no payment). A changed amount gets a new key
		// (Stripe rejects a reused key with other parameters).
		// https://docs.stripe.com/api/idempotent_requests
		$idempotency_key = 'cucp-' . $session_id . '-a' . $attempt . '-' . substr( hash( 'sha256', $request['amount'] . '|' . $request['currency'] ), 0, 16 );
		$set_key         = static fn() => $idempotency_key;
		add_filter( 'wc_stripe_idempotency_key', $set_key, 99 );

		try {
			$response = \WC_Stripe_API::request( $request, 'payment_intents' );
		} catch ( \Exception $e ) {
			// Timeout or network error: the request may have reached Stripe and charged. Unknown.
			return self::failure( 'gateway_exception', __( 'Payment outcome unknown.', 'coalition-google-ucp' ), false, true );
		} finally {
			remove_filter( 'wc_stripe_idempotency_key', $set_key, 99 );
		}

		if ( ! is_object( $response ) ) {
			return self::failure( 'gateway_bad_response', __( 'Payment outcome unknown.', 'coalition-google-ucp' ), false, true );
		}

		if ( ! empty( $response->error ) ) {
			$type = (string) ( $response->error->type ?? '' );
			$code = (string) ( $response->error->decline_code ?? $response->error->code ?? ( '' !== $type ? $type : 'stripe_error' ) );
			// api_error (Stripe-side failure) and a key still in use by another request: Stripe may
			// have charged or may still charge. Unknown.
			if ( 'api_error' === $type || 'idempotency_key_in_use' === (string) ( $response->error->code ?? '' ) ) {
				return self::failure( $code, (string) ( $response->error->message ?? '' ), false, true );
			}
			// card_error is a decision about the card (decline, 3DS required, fraud). An invalid
			// request (including idempotency_error) was refused by Stripe without charging. Invalid
			// keys and rate limits are technical failures that Stripe never executed.
			$no_charge = in_array( $type, [ 'invalid_request_error', 'idempotency_error' ], true );
			return self::failure( $code, (string) ( $response->error->message ?? '' ), 'card_error' === $type, false, $no_charge );
		}

		$status = (string) ( $response->status ?? '' );
		if ( in_array( $status, [ 'processing', 'requires_capture' ], true ) || ( empty( $response->id ) && '' === $status ) ) {
			return self::failure( 'payment_intent_' . ( '' !== $status ? $status : 'unknown' ), '', false, true );
		}
		if ( empty( $response->id ) || 'succeeded' !== $status ) {
			// requires_action, requires_payment_method, canceled: not completable server-to-server.
			return self::failure( 'payment_intent_' . $status, '', true );
		}

		return self::success( $response, $currency, false );
	}

	/**
	 * Failure result.
	 *
	 * @param string $code       Error code (logged; never sent to the agent).
	 * @param string $message    Gateway message (logged only).
	 * @param bool   $is_decline Recoverable decline (true) or technical failure (false).
	 * @param bool   $unknown    Stripe may have charged (timeout, outage): reconcile, do not retry.
	 * @param bool   $no_charge  Stripe confirmed it charged nothing (besides declines).
	 * @return array
	 */
	private static function failure( string $code, string $message, bool $is_decline, bool $unknown = false, bool $no_charge = false ): array {
		return [
			'success'         => false,
			'transaction_id'  => '',
			'error_code'      => $code,
			'error_message'   => $message,
			'is_decline'      => $is_decline,
			'unknown'         => $unknown,
			'advance_attempt' => ! $unknown && ( $is_decline || $no_charge ),
		];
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
		$settings = Options::all();
		return isset( $settings['sandbox_mode'] ) && 'yes' === $settings['sandbox_mode']
			&& 'production' !== ( $settings['environment'] ?? 'sandbox' );
	}

	/**
	 * Map of profile payment-handler ids to adapter ids. The profile publishes one Google Pay
	 * handler (Discovery::GPAY_HANDLER_ID), processed by the Stripe adapter.
	 *
	 * @return array<string, string>
	 */
	public static function handler_map(): array {
		/**
		 * Filter which adapter processes each payment handler id.
		 *
		 * @param array<string, string> $map Handler id => adapter id.
		 */
		return (array) apply_filters( 'cucp_payment_handler_map', [ Discovery::GPAY_HANDLER_ID => 'stripe' ] );
	}

	/**
	 * Pick the adapter that will really process this payment.
	 *
	 * Returns the mapped real adapter if it is available, otherwise the simulated adapter only
	 * when sandbox mode is active, otherwise null. Unknown handler ids are rejected by the caller.
	 *
	 * @param string $handler_id Payment handler id sent by the agent.
	 * @return PaymentAdapterInterface|null
	 */
	private function resolve_adapter( string $handler_id ): ?PaymentAdapterInterface {
		$adapter = $this->get_adapter( self::handler_map()[ $handler_id ] ?? '' );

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
		return UcpMessages::error_response(
			[ UcpMessages::error( $code, $content, $severity, '$.payment.instruments[0]' ) ]
		);
	}

	/**
	 * Process payment credential and create the WooCommerce Order (HPOS compatible).
	 *
	 * @param array $session
	 * @param array $complete_payload
	 * @return array|\WP_Error
	 */
	public function process_payment_and_create_order( array $session, array $complete_payload ) {
		// Payment comes only from the /complete request; credentials are never stored in the session.
		$instruments = $complete_payload['payment']['instruments'] ?? [];

		if ( empty( $instruments ) || ! is_array( $instruments ) ) {
			return new \WP_Error(
				'cucp_missing_payment',
				__( 'Missing payment instrument in checkout completion request.', 'coalition-google-ucp' ),
				[ 'status' => 400 ]
			);
		}

		$primary_instrument = $instruments[0];
		foreach ( $instruments as $instrument ) {
			if ( is_array( $instrument ) && ! empty( $instrument['selected'] ) ) {
				$primary_instrument = $instrument;
				break;
			}
		}
		$primary_instrument = is_array( $primary_instrument ) ? $primary_instrument : [];
		$token              = $primary_instrument['credential']['token'] ?? '';
		$handler_id         = (string) ( $primary_instrument['handler_id'] ?? '' );
		$billing_address    = isset( $primary_instrument['billing_address'] ) && is_array( $primary_instrument['billing_address'] )
			? SessionManager::sanitize_address( $primary_instrument['billing_address'] )
			: [];

		if ( empty( $token ) ) {
			return new \WP_Error(
				'cucp_missing_token',
				__( 'Payment credential token is required to complete checkout.', 'coalition-google-ucp' ),
				[ 'status' => 400 ]
			);
		}

		// Only the handlers published in the profile can be used.
		if ( ! isset( self::handler_map()[ $handler_id ] ) ) {
			$this->logger->warning( 'Unknown payment handler_id at /complete', [ 'session_id' => $session['id'] ?? '' ] );
			return [
				'is_payment_error' => true,
				'payload'          => $this->build_payment_error_payload(
					'payment_ineligible',
					__( 'This payment method is not accepted. Try a different payment method.', 'coalition-google-ucp' ),
					'recoverable'
				),
			];
		}

		// Resolve the adapter BEFORE creating an order, so a missing gateway leaves no orphan order.
		$adapter = $this->resolve_adapter( $handler_id );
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

		// Unpaid orders left by an earlier, interrupted attempt for this session (declined attempts
		// delete theirs, so any found here mean the earlier outcome is unknown).
		$prior_orders = self::unpaid_orders( (string) ( $session['id'] ?? '' ) );
		$attempt      = max( 1, (int) ( $session['payment_attempt'] ?? 1 ) );

		// 1. Create WooCommerce Order in 'pending' state.
		$order = $this->create_wc_order_from_session( $session, $billing_address );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		// Which adapter and attempt this order belongs to (used to reconcile an unknown outcome).
		$order->update_meta_data( '_cucp_payment_adapter', $adapter->get_id() );
		$order->update_meta_data( '_cucp_payment_attempt', (string) $attempt );
		$order->save();

		// 2. Execute Payment Charge.
		$currency = (string) $session['currency'];
		$amount   = Money::from_minor( (int) ( $session['amounts']['total'] ?? 0 ), $currency );

		$charge_result = $adapter->charge( (string) $token, $amount, $currency, $order, [
			'billing_address' => $billing_address,
			'buyer_email'     => $order->get_billing_email(),
			'session_id'      => (string) ( $session['id'] ?? '' ),
			'attempt'         => $attempt,
			'prior_attempt'   => ! empty( $prior_orders ),
		] );

		// Unknown outcome (timeout, Stripe outage): the money may have moved. Keep the order and the
		// session claim; the outcome is reconciled with Stripe before anything else happens.
		if ( ! $charge_result['success'] && ! empty( $charge_result['unknown'] ) ) {
			$order->update_meta_data( '_cucp_payment_unknown', 'yes' );
			$order->add_order_note( __( 'Google UCP: payment outcome unknown (gateway timeout or error). The checkout stays locked and is checked with Stripe before any retry; do not charge or cancel by hand.', 'coalition-google-ucp' ) );
			$order->save();
			$this->logger->warning( 'Payment outcome unknown; order kept, session stays locked for reconciliation', [
				'session_id' => $session['id'] ?? '',
				'order_id'   => $order->get_id(),
				'error_code' => $charge_result['error_code'],
				'attempt'    => $attempt,
			] );
			return [
				'is_payment_unknown' => true,
				'order_id'           => $order->get_id(),
			];
		}

		// 3. Handle Payment Declines (Soft Decline per Section 4).
		if ( ! $charge_result['success'] ) {
			// Logged before the unpaid order is deleted (no token, card or buyer data).
			$this->logger->warning( 'Payment attempt failed/declined', [
				'session_id'   => $session['id'],
				'order_id'     => $order->get_id(),
				'error_code'   => $charge_result['error_code'],
				'is_decline'   => ! empty( $charge_result['is_decline'] ),
				'amount_minor' => (int) ( $session['amounts']['total'] ?? 0 ),
				'currency'     => $currency,
				'adapter'      => $adapter->get_id(),
			] );

			// No money was taken: remove the unpaid order so retries do not leave failed orders (B13).
			$order->delete( true );

			// HTTP 200 + messages[]: a decline is recoverable (buyer picks another payment method);
			// a technical failure (no decision from the bank/gateway) is payment_failed.
			if ( 'fraudulent' === $charge_result['error_code'] ) {
				$payload = $this->build_payment_error_payload(
					'rejected_for_fraud',
					__( 'The order was rejected due to suspected fraud. Try a different payment method.', 'coalition-google-ucp' ),
					'recoverable'
				);
			} elseif ( ! empty( $charge_result['is_decline'] ) ) {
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
				'advance_attempt'  => ! empty( $charge_result['advance_attempt'] ),
			];
		}

		// 4. Payment Succeeded: finalize Order.
		$this->finalize_paid_order( $order, $charge_result, $adapter->get_id(), $session, $prior_orders );

		return [
			'is_payment_error' => false,
			'order_id'     => $order->get_id(),
			'order_number' => $order->get_order_number(),
			'order_url'    => $order->get_checkout_order_received_url(),
		];
	}

	/**
	 * Unpaid orders created for a session (pending, failed or on hold), newest first.
	 *
	 * @param string $session_id Session UUID.
	 * @return \WC_Order[]
	 */
	public static function unpaid_orders( string $session_id ): array {
		if ( '' === $session_id ) {
			return [];
		}
		$orders = wc_get_orders(
			[
				'limit'      => 10,
				'status'     => [ 'pending', 'failed', 'on-hold' ],
				'orderby'    => 'ID',
				'order'      => 'DESC',
				'meta_key'   => '_cucp_session_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $session_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]
		);
		return is_array( $orders ) ? array_values( $orders ) : [];
	}

	/**
	 * Settle a session whose payment outcome is unknown (left in complete_in_progress).
	 *
	 * - A paid order exists: paid.
	 * - No unpaid order: the charge never started (the order is created before charging): not paid.
	 * - Stripe: PaymentIntents with metadata cucp_session_id. Succeeded: the newest unpaid order is
	 *   marked paid with that PaymentIntent (no new charge). Processing or lookup failed: unknown.
	 *   None: not paid; the unpaid orders are cancelled.
	 * - Simulated payments: not paid. Other adapters: filter cucp_reconcile_payment (default unknown).
	 *
	 * @param array $session Internal session.
	 * @return array{outcome: string, order_id?: int} outcome: paid, not_paid or unknown.
	 */
	public function reconcile_session( array $session ): array {
		$session_id = (string) ( $session['id'] ?? '' );
		$paid       = SessionManager::find_paid_order( $session_id );
		if ( $paid ) {
			return [
				'outcome'  => 'paid',
				'order_id' => $paid->get_id(),
			];
		}
		$unpaid = self::unpaid_orders( $session_id );
		if ( [] === $unpaid ) {
			return [ 'outcome' => 'not_paid' ];
		}

		$order      = $unpaid[0];
		$adapter_id = (string) $order->get_meta( '_cucp_payment_adapter' );
		$adapter_id = '' === $adapter_id ? 'stripe' : $adapter_id; // Orders from before this meta existed.
		$intent     = null;
		if ( 'stripe' === $adapter_id ) {
			$lookup  = StripePaymentAdapter::lookup_session_payment( $session_id );
			$outcome = [
				'succeeded'     => 'paid',
				'none'          => 'not_paid',
				'processing'    => 'unknown',
				'lookup_failed' => 'unknown',
			][ $lookup['state'] ] ?? 'unknown';
			$intent  = $lookup['intent'] ?? null;
		} elseif ( 'simulated' === $adapter_id ) {
			$outcome = 'not_paid';
		} else {
			/**
			 * Reconcile an unknown payment outcome for a custom adapter.
			 *
			 * @param string    $outcome paid (charge result in the cucp_reconcile_charge_result filter),
			 *                           not_paid or unknown.
			 * @param string    $adapter_id Adapter id.
			 * @param \WC_Order $order   Newest unpaid order of the session.
			 */
			$outcome = (string) apply_filters( 'cucp_reconcile_payment', 'unknown', $adapter_id, $order );
		}

		if ( 'paid' === $outcome && is_object( $intent ) ) {
			$result = StripePaymentAdapter::linked_result( $intent, (string) ( $session['currency'] ?? $order->get_currency() ) );
			$this->finalize_paid_order( $order, $result, $adapter_id, $session, array_slice( $unpaid, 1 ) );
			$this->logger->warning( 'Unknown payment outcome reconciled: paid in Stripe, order completed', [ 'session_id' => $session_id, 'order_id' => $order->get_id() ] );
			return [
				'outcome'  => 'paid',
				'order_id' => $order->get_id(),
			];
		}
		if ( 'not_paid' === $outcome ) {
			foreach ( $unpaid as $stale ) {
				$stale->update_status( 'cancelled', __( 'Google UCP: no payment was taken for this attempt (confirmed with the payment gateway).', 'coalition-google-ucp' ) );
			}
			$this->logger->info( 'Unknown payment outcome reconciled: not paid', [ 'session_id' => $session_id ] );
			return [ 'outcome' => 'not_paid' ];
		}
		$this->logger->warning( 'Payment outcome still unknown; session stays locked', [ 'session_id' => $session_id, 'adapter' => $adapter_id ] );
		return [ 'outcome' => 'unknown' ];
	}

	/**
	 * Mark an order paid after a successful (or linked) charge. All meta is set before
	 * payment_complete(): the order-created webhook fires inside it.
	 *
	 * @param \WC_Order   $order         Order.
	 * @param array       $charge_result Adapter success result.
	 * @param string      $adapter_id    Adapter id.
	 * @param array       $session       Internal session.
	 * @param \WC_Order[] $prior_orders  Earlier unpaid orders of the session (cancelled).
	 */
	private function finalize_paid_order( \WC_Order $order, array $charge_result, string $adapter_id, array $session, array $prior_orders ): void {
		if ( ! empty( $charge_result['payment_method'] ) ) {
			$order->set_payment_method( (string) $charge_result['payment_method'] );
			$order->set_payment_method_title( __( 'Google Pay (Google UCP, via Stripe)', 'coalition-google-ucp' ) );
		}
		foreach ( (array) ( $charge_result['meta'] ?? [] ) as $meta_key => $meta_value ) {
			$order->update_meta_data( (string) $meta_key, $meta_value );
		}
		// All meta is set before payment_complete(): the order-created webhook fires inside it.
		$order->update_meta_data( '_cucp_session_id', $session['id'] );
		$order->update_meta_data( '_cucp_payment_handler', $adapter_id );
		$order->delete_meta_data( '_cucp_payment_unknown' );
		if ( 'simulated' === $adapter_id ) {
			// TEST ONLY: no real charge happened. Make that obvious on the order (never sent to Google).
			$order->update_meta_data( '_cucp_simulated_payment', 'yes' );
			$order->set_payment_method_title( 'Google Pay (UCP) - SIMULATED, NOT CHARGED' );
			$order->add_order_note( __( 'SIMULATED PAYMENT: no card was charged (Google UCP sandbox mode).', 'coalition-google-ucp' ) );
			$this->logger->warning( 'Simulated payment used (sandbox mode)', [ 'session_id' => $session['id'] ?? '' ] );
		}
		$order->save();
		$order->payment_complete( $charge_result['transaction_id'] );
		/* translators: 1: adapter id, 2: transaction id. */
		$order->add_order_note( sprintf( __( 'Google UCP payment authorized via %1$s. Transaction ID: %2$s', 'coalition-google-ucp' ), $adapter_id, $charge_result['transaction_id'] ) );
		if ( ! empty( $charge_result['reused'] ) ) {
			$order->add_order_note( __( 'No new charge: an earlier attempt for this checkout session had already been paid in Stripe, and that payment was linked to this order.', 'coalition-google-ucp' ) );
			$this->logger->warning( 'Earlier succeeded PaymentIntent linked; no new charge', [ 'session_id' => $session['id'] ?? '', 'order_id' => $order->get_id() ] );
		}
		$order->save();

		// Earlier interrupted attempts are superseded by this paid order.
		foreach ( $prior_orders as $prior ) {
			if ( $prior->get_id() !== $order->get_id() ) {
				/* translators: %d: order id. */
				$prior->update_status( 'cancelled', sprintf( __( 'Superseded by Google UCP order #%d for the same checkout session.', 'coalition-google-ucp' ), $order->get_id() ) );
			}
		}

		$this->logger->info( 'Order successfully completed via UCP', [
			'session_id' => $session['id'],
			'order_id'   => $order->get_id(),
			'tx_id'      => $charge_result['transaction_id'],
		] );
	}

	/**
	 * Create WooCommerce Order from Session data (HPOS compatible).
	 *
	 * @param array $session         Internal session (amounts in minor units).
	 * @param array $billing_address Billing address from the payment instrument (UCP postal fields).
	 * @return \WC_Order|\WP_Error
	 */
	private function create_wc_order_from_session( array $session, array $billing_address ) {
		try {
			$order = wc_create_order();
			if ( is_wp_error( $order ) ) {
				return $order;
			}

			$currency = (string) $session['currency'];

			foreach ( $session['line_items'] as $item ) {
				$product = wc_get_product( $item['product_id'] );
				if ( ! $product ) {
					continue;
				}
				$line_total = Money::from_minor( (int) $item['unit_price'] * (int) $item['quantity'], $currency );
				$order_item_id = $order->add_product(
					$product,
					(int) $item['quantity'],
					[
						'subtotal' => $line_total,
						'total'    => $line_total,
					]
				);
				// Keep the checkout ids so order webhooks use the same line and item ids.
				$order_item = $order->get_item( $order_item_id );
				if ( $order_item instanceof \WC_Order_Item_Product ) {
					$order_item->update_meta_data( OrderEntity::LINE_ID_META, (string) ( $item['id'] ?? '' ) );
					$order_item->update_meta_data( OrderEntity::ITEM_ID_META, (string) ( $item['item_id'] ?? '' ) );
					$order_item->save();
				}
			}

			$buyer       = $session['buyer'] ?? [];
			$destination = $session['destination'] ?? [];
			$billing     = ! empty( $billing_address ) ? $billing_address : $destination;

			$order->set_address( self::to_wc_address( $destination, $buyer ), 'shipping' );
			$order->set_address(
				self::to_wc_address( $billing, $buyer ) + [
					'email' => (string) ( $buyer['email'] ?? '' ),
					'phone' => (string) ( $billing['phone_number'] ?? $buyer['phone_number'] ?? '' ),
				],
				'billing'
			);

			$selected_option_id = $session['selected_fulfillment_option'] ?? '';
			foreach ( $session['fulfillment_options'] ?? [] as $opt ) {
				if ( $opt['id'] === $selected_option_id ) {
					$shipping_item = new \WC_Order_Item_Shipping();
					$shipping_item->set_method_title( $opt['title'] );
					$shipping_item->set_method_id( 'cucp_shipping' );
					$shipping_item->set_total( (string) Money::from_minor( (int) $opt['amount'], $currency ) );
					$order->add_item( $shipping_item );
					break;
				}
			}

			foreach ( $session['discounts_applied'] ?? [] as $discount ) {
				if ( ! empty( $discount['code'] ) ) {
					$order->apply_coupon( sanitize_text_field( $discount['code'] ) );
				}
			}

			$order->set_currency( $currency );
			$order->calculate_totals();
			$order->set_payment_method( 'cucp_google_pay' );
			$order->set_payment_method_title( 'Google Pay (UCP)' );
			$order->update_meta_data( '_cucp_session_id', $session['id'] );
			$order->save();

			return $order;
		} catch ( \Exception $e ) {
			$this->logger->error( 'Exception creating WC Order', [ 'error' => $e->getMessage() ] );
			return new \WP_Error( 'cucp_order_creation_failed', __( 'The order could not be created.', 'coalition-google-ucp' ), [ 'status' => 500 ] );
		}
	}

	/**
	 * UCP postal address to WooCommerce address fields.
	 *
	 * @param array $address UCP postal address.
	 * @param array $buyer   Buyer (fallback for names).
	 * @return array
	 */
	private static function to_wc_address( array $address, array $buyer ): array {
		return [
			'first_name' => (string) ( $address['first_name'] ?? $buyer['first_name'] ?? '' ),
			'last_name'  => (string) ( $address['last_name'] ?? $buyer['last_name'] ?? '' ),
			'address_1'  => (string) ( $address['street_address'] ?? '' ),
			'address_2'  => (string) ( $address['extended_address'] ?? '' ),
			'city'       => (string) ( $address['address_locality'] ?? '' ),
			'state'      => (string) ( $address['address_region'] ?? '' ),
			'postcode'   => (string) ( $address['postal_code'] ?? '' ),
			'country'    => (string) ( $address['address_country'] ?? '' ),
		];
	}
}
