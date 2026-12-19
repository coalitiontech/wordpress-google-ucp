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
	 *                                attempt, prior_attempt, prior_orders: earlier orders of the
	 *                                session, can_charge: callable checked right before money moves).
	 * @return array Result array with [ 'success' => bool, 'transaction_id' => string, 'error_code' => string,
	 *               'error_message' => string, 'is_decline' => bool ]. Optional: 'unknown' => true when
	 *               the gateway may or may not have charged (timeout, outage): the order is kept and the
	 *               outcome is reconciled later; 'advance_attempt' => true when the gateway confirmed
	 *               that nothing was charged (the next attempt may use a new gateway idempotency key);
	 *               'not_started' => true when can_charge said no before anything was charged.
	 */
	public function charge( string $token, float $amount, string $currency, \WC_Order $order, array $extra_params = [] ): array;
}

/**
 * Google Pay through the WooCommerce Stripe Gateway plugin (Stripe PaymentIntents).
 *
 * Google Pay tokenizes the card for Stripe ("gateway": "stripe" in the profile). The UCP
 * credential token is the Google Pay token: a JSON string whose "id" is a Stripe card token
 * (tok_...). Each attempt creates one PaymentIntent unconfirmed, saves its id on the order, re-checks
 * that the checkout is still ours, and only then confirms it: an unknown outcome is reconciled by
 * fetching that id (review round 3, findings 1 and 6). Payments that need 3-D Secure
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

	/**
	 * Pages of 100 PaymentIntents read from the List API before giving up (outcome unknown).
	 * Only used for orders created before the create-then-confirm flow (FLOW_META).
	 */
	public const LIST_PAGES = 10;

	/**
	 * Seconds before the session's first order that the List API check starts from.
	 */
	public const LIST_MARGIN = 300;

	/**
	 * Order meta: the PaymentIntent created for this order, saved before it is confirmed.
	 */
	public const INTENT_META = '_cucp_stripe_intent';

	/**
	 * Action Scheduler hook that adds a paid order's details to its PaymentIntent.
	 */
	public const DESCRIBE_HOOK = 'cucp_describe_payment';

	/**
	 * Order meta: the order was charged with the create-then-confirm flow (value FLOW_VERSION).
	 * An order with this marker and no INTENT_META was never confirmed: nothing was charged.
	 */
	public const FLOW_META = '_cucp_stripe_flow';

	/**
	 * Current value of FLOW_META.
	 */
	public const FLOW_VERSION = '2';

	/**
	 * Order meta (one row per PaymentIntent id): a payment of this checkout in MERCHANT_REASONS
	 * that the merchant handled in Stripe and accepted with the Tools action. It no longer
	 * blocks the checkout (review round 4, B).
	 */
	public const ACCEPTED_META = '_cucp_accepted_payment_intent';

	/**
	 * Default cap, in seconds, on all Stripe lookups of one check (filter cucp_stripe_lookup_seconds).
	 */
	public const LOOKUP_SECONDS = 20;

	/**
	 * Seconds the call that adds the order's details to a PaymentIntent may take. It moves no
	 * money and a failure is only logged, so it must not use up the checkout's time.
	 */
	public const DETAILS_TIMEOUT = 5;

	/**
	 * Longest Stripe metadata value (characters).
	 * https://docs.stripe.com/metadata
	 */
	private const METADATA_MAX = 500;

	/**
	 * Unix time after which Stripe lookups stop (0 = no lookup running).
	 *
	 * @var int
	 */
	private static int $deadline = 0;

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
	 * Seconds all Stripe lookups of one check may take together (5 to 60).
	 *
	 * @return int
	 */
	public static function lookup_seconds(): int {
		/**
		 * Cap on the total time of the Stripe lookups made before a charge or to reconcile an
		 * unknown outcome. When it runs out, the outcome is unknown (never "not paid").
		 *
		 * @param int $seconds Seconds.
		 */
		return max( 5, min( 60, (int) apply_filters( 'cucp_stripe_lookup_seconds', self::LOOKUP_SECONDS ) ) );
	}

	/**
	 * Run Stripe lookups under one time cap: each HTTP call to Stripe gets at most the time left,
	 * and no call starts once it has run out (the call then counts as failed).
	 *
	 * @param callable $lookup Lookup.
	 * @return mixed What the lookup returns.
	 */
	private static function within_deadline( callable $lookup ) {
		if ( self::$deadline > 0 ) {
			return $lookup(); // Already inside a capped lookup.
		}
		self::$deadline = time() + self::lookup_seconds();
		$cap            = static function ( $args, $url ) {
			if ( self::$deadline > 0 && 'api.stripe.com' === wp_parse_url( (string) $url, PHP_URL_HOST ) ) {
				$args['timeout'] = min( (float) ( $args['timeout'] ?? 5 ), (float) max( 1, self::$deadline - time() ) );
			}
			return $args;
		};
		add_filter( 'http_request_args', $cap, 99, 2 );
		try {
			return $lookup();
		} finally {
			remove_filter( 'http_request_args', $cap, 99 );
			self::$deadline = 0;
		}
	}

	/**
	 * Whether the lookup time cap has run out.
	 *
	 * @return bool
	 */
	private static function out_of_time(): bool {
		return self::$deadline > 0 && time() >= self::$deadline;
	}

	/**
	 * What Stripe knows about the payments of a session's earlier orders, used before a charge
	 * and to reconcile an unknown outcome. Each order charged with the create-then-confirm flow
	 * carries its PaymentIntent id, saved before the confirm call: that PaymentIntent is fetched
	 * by id (strongly consistent) and, if it never completed, cancelled so that it cannot charge
	 * later. An order of this flow without an id was never confirmed. Only orders created before
	 * this flow fall back to the Search/List lookup. All lookups share one time cap.
	 *
	 * @param string      $session_id   Session UUID.
	 * @param \WC_Order[] $orders       Earlier orders of the session (unpaid and cancelled).
	 * @param int|null    $amount_minor Expected amount in minor units (null = not checked).
	 * @param string      $currency     Expected currency ('' = not checked).
	 * @param int         $attempt      The caller's own attempt (0 = none, e.g. recovery): its
	 *                                  PaymentIntent is about to be confirmed by the caller, so an
	 *                                  unpaid one is left as is instead of being cancelled.
	 * @return array{state: string, intent?: object, order_id?: int, reason?: string, intent_id?: string} state:
	 *               succeeded (intent set; order_id = the order that carries it), processing,
	 *               unconfirmed (reason: amount, refunded, disputed...), none, or lookup_failed.
	 */
	public static function lookup_orders_payment( string $session_id, array $orders, ?int $amount_minor = null, string $currency = '', int $attempt = 0 ): array {
		return self::within_deadline(
			static function () use ( $session_id, $orders, $amount_minor, $currency, $attempt ): array {
				$states   = [];
				$legacy   = [];
				$held     = null;
				$recorded = self::recorded_intents( $session_id );
				$accepted = array_merge( self::accepted_intents( $orders ), $recorded['accepted'] );
				$on_order = [];
				foreach ( $orders as $order ) {
					$on_order[] = (string) $order->get_meta( self::INTENT_META );
				}
				// PaymentIntents recorded on the session whose order is gone (deleted, trashed, or in
				// another status): fetched by id too, never assumed unpaid.
				foreach ( $recorded['attempts'] as $intent_id => $intent_attempt ) {
					if ( in_array( $intent_id, $on_order, true ) || in_array( $intent_id, $accepted, true ) ) {
						continue;
					}
					$result = self::settle_intent( $intent_id, $session_id, $amount_minor, $currency, $intent_attempt !== $attempt );
					if ( 'succeeded' === $result['state'] ) {
						return $result + [ 'order_id' => 0 ];
					}
					if ( 'unconfirmed' === $result['state'] && null === $held ) {
						$held = $result + [ 'order_id' => 0 ];
					}
					$states[] = $result['state'];
				}
				foreach ( $orders as $order ) {
					$intent_id = (string) $order->get_meta( self::INTENT_META );
					if ( '' !== $intent_id ) {
						if ( in_array( $intent_id, $accepted, true ) ) {
							continue; // Handled by the merchant in Stripe: no longer blocks the checkout.
						}
						$result = self::settle_intent( $intent_id, $session_id, $amount_minor, $currency );
						if ( 'succeeded' === $result['state'] ) {
							return $result + [ 'order_id' => $order->get_id() ];
						}
						if ( 'none' === $result['state'] && 'refunded' === ( $result['reason'] ?? '' ) ) {
							self::mark_refunded( $order );
						}
						if ( 'unconfirmed' === $result['state'] && null === $held ) {
							$held = $result + [ 'order_id' => $order->get_id() ];
						}
						$states[] = $result['state'];
					} elseif ( self::FLOW_VERSION !== (string) $order->get_meta( self::FLOW_META ) ) {
						$legacy[] = $order;
					}
					// This flow without an id: the PaymentIntent was never confirmed, nothing charged.
				}
				if ( [] !== $legacy ) {
					$since = PaymentHandler::lookup_since( $legacy );
					$found = $since > 0 ? self::lookup_session_payment( $session_id, $since, $amount_minor, $currency, $accepted ) : [ 'state' => 'lookup_failed' ];
					if ( 'succeeded' === $found['state'] ) {
						return $found;
					}
					if ( 'unconfirmed' === $found['state'] && null === $held ) {
						$held = $found + [ 'order_id' => $legacy[0]->get_id() ];
					}
					$states[] = $found['state'];
				}
				if ( null !== $held ) {
					// A payment exists that cannot be linked (partly refunded, disputed, other amount...).
					unset( $held['intent'] );
					return $held;
				}
				foreach ( [ 'processing', 'lookup_failed' ] as $state ) {
					if ( in_array( $state, $states, true ) ) {
						return [ 'state' => $state ];
					}
				}
				return [ 'state' => 'none' ];
			}
		);
	}

	/**
	 * PaymentIntents recorded on the session row (SessionManager::record_payment_intent()).
	 *
	 * @param string $session_id Session UUID.
	 * @return array{attempts: array<string, int>, accepted: string[]} attempts: id => attempt.
	 */
	private static function recorded_intents( string $session_id ): array {
		$attempts = [];
		$accepted = [];
		foreach ( SessionManager::payment_intent_tokens( $session_id ) as $token ) {
			[ $kind, $intent_id ] = array_pad( explode( ':', $token, 2 ), 2, '' );
			if ( 'ok' === $kind ) {
				$accepted[] = $intent_id;
			} elseif ( '' !== $intent_id ) {
				$attempts[ $intent_id ] = (int) substr( $kind, 1 );
			}
		}
		return [
			'attempts' => $attempts,
			'accepted' => $accepted,
		];
	}

	/**
	 * PaymentIntent ids the merchant accepted (handled in Stripe) on any of these orders.
	 *
	 * @param \WC_Order[] $orders Orders.
	 * @return string[]
	 */
	private static function accepted_intents( array $orders ): array {
		$ids = [];
		foreach ( $orders as $order ) {
			foreach ( $order->get_meta( self::ACCEPTED_META, false ) as $meta ) {
				$ids[] = (string) ( $meta instanceof \WC_Meta_Data ? $meta->value : $meta );
			}
		}
		return array_values( array_filter( array_unique( $ids ) ) );
	}

	/**
	 * A payment that succeeded after its checkout was released and was then fully refunded: the
	 * Overview alert for it is cleared (nothing is kept, nothing to link).
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function mark_refunded( \WC_Order $order ): void {
		if ( '' !== (string) $order->get_meta( PaymentHandler::CHARGED_AFTER_RELEASE_META ) && '' === (string) $order->get_meta( PaymentHandler::CHARGE_LINKED_META ) ) {
			$order->update_meta_data( PaymentHandler::CHARGE_LINKED_META, 'refunded' );
			$order->add_order_note( __( 'Google UCP: the payment taken after this checkout attempt was released has been fully refunded in Stripe.', 'coalition-google-ucp' ) );
			$order->save();
		}
	}

	/**
	 * Final state of one PaymentIntent of the session, fetched by id. One that has not completed
	 * (requires_payment_method, requires_confirmation, requires_action) is cancelled first, so
	 * "not paid" is only decided on a PaymentIntent that can no longer charge.
	 *
	 * @param string   $intent_id    PaymentIntent id.
	 * @param string   $session_id   Session UUID.
	 * @param int|null $amount_minor Expected amount in minor units (null = not checked).
	 * @param string   $currency     Expected currency ('' = not checked).
	 * @param bool     $cancel       Cancel one that has not completed (false: the caller's own
	 *                               attempt, about to be confirmed by the caller: counts as unpaid).
	 * @return array{state: string, intent?: object, reason?: string, intent_id?: string}
	 */
	private static function settle_intent( string $intent_id, string $session_id, ?int $amount_minor, string $currency, bool $cancel = true ): array {
		$intent = self::fetch_intent( $intent_id );
		if ( null === $intent ) {
			return [ 'state' => 'lookup_failed' ];
		}
		if ( (string) ( $intent->metadata->cucp_session_id ?? '' ) !== $session_id ) {
			// On this session's order but not this session's: never linked; the merchant decides.
			return [
				'state'     => 'unconfirmed',
				'reason'    => 'other_session',
				'intent_id' => $intent_id,
			];
		}
		$status = (string) ( $intent->status ?? '' );
		if ( ! $cancel && in_array( $status, [ 'requires_payment_method', 'requires_confirmation', 'requires_action' ], true ) ) {
			return [ 'state' => 'none' ];
		}
		if ( in_array( $status, [ 'requires_payment_method', 'requires_confirmation', 'requires_action' ], true ) ) {
			$cancelled = self::stripe_post( 'payment_intents/' . rawurlencode( $intent_id ) . '/cancel' );
			if ( is_object( $cancelled ) && 'canceled' === (string) ( $cancelled->status ?? '' ) ) {
				return [ 'state' => 'none' ];
			}
			// The cancel was refused (e.g. the PaymentIntent completed meanwhile): read it again.
			$intent = self::fetch_intent( $intent_id );
			$status = null === $intent ? '' : (string) ( $intent->status ?? '' );
		}
		if ( 'succeeded' === $status ) {
			return self::checked_link( $intent, $amount_minor, $currency );
		}
		if ( 'canceled' === $status ) {
			return [ 'state' => 'none' ];
		}
		if ( in_array( $status, [ 'processing', 'requires_capture' ], true ) ) {
			return [ 'state' => 'processing' ];
		}
		return [ 'state' => 'lookup_failed' ];
	}

	/**
	 * POST to Stripe through the Stripe plugin (no money moves here: cancel and create only).
	 *
	 * @param string $path    API path.
	 * @param array  $request Request body.
	 * @param string $key     Idempotency key ('' = none).
	 * @return object|null The response (may carry an error), or null when the call failed.
	 */
	private static function stripe_post( string $path, array $request = [], string $key = '' ): ?object {
		if ( ! class_exists( '\WC_Stripe_API' ) || self::out_of_time() ) {
			return null;
		}
		$set_key = static fn() => $key;
		if ( '' !== $key ) {
			add_filter( 'wc_stripe_idempotency_key', $set_key, 99 );
		}
		try {
			$response = \WC_Stripe_API::request( $request, $path );
		} catch ( \Exception $e ) {
			return null;
		} finally {
			remove_filter( 'wc_stripe_idempotency_key', $set_key, 99 );
		}
		return is_object( $response ) ? $response : null;
	}

	/**
	 * What Stripe knows about payments for a session (PaymentIntents with metadata
	 * cucp_session_id). Fallback for orders created before the create-then-confirm flow, whose
	 * PaymentIntent id was not saved on the order.
	 *
	 * Search first (fast, eventually consistent: https://docs.stripe.com/search#data-freshness),
	 * then the List API (strongly consistent) before anything counts as "not paid". A succeeded
	 * PaymentIntent is only linked once confirmed: one found by Search is re-fetched by id and
	 * must still be succeeded with this session's metadata; any one must match the expected
	 * amount and currency. Otherwise the state is unconfirmed: money moved for this session but
	 * cannot be linked, so nothing is linked and nothing is charged again (unknown outcome).
	 *
	 * @param string   $session_id   Session UUID.
	 * @param int      $since        Start of the List API window (Unix time); 0 = Search only.
	 * @param int|null $amount_minor Expected amount in minor units (null = not checked).
	 * @param string   $currency     Expected currency ('' = not checked).
	 * @param string[] $ignore       PaymentIntent ids the merchant accepted (skipped).
	 * @return array{state: string, intent?: object, reason?: string, intent_id?: string} state: succeeded (intent set), processing,
	 *               unconfirmed, none, or lookup_failed.
	 */
	public static function lookup_session_payment( string $session_id, int $since = 0, ?int $amount_minor = null, string $currency = '', array $ignore = [] ): array {
		return self::within_deadline( static fn(): array => self::search_and_list( $session_id, $since, $amount_minor, $currency, $ignore ) );
	}

	/**
	 * Search, then the List API (see lookup_session_payment).
	 *
	 * @param string   $session_id   Session UUID.
	 * @param int      $since        Start of the List API window (Unix time); 0 = Search only.
	 * @param int|null $amount_minor Expected amount in minor units (null = not checked).
	 * @param string   $currency     Expected currency ('' = not checked).
	 * @param string[] $ignore       PaymentIntent ids the merchant accepted (skipped).
	 * @return array{state: string, intent?: object, reason?: string, intent_id?: string}
	 */
	private static function search_and_list( string $session_id, int $since, ?int $amount_minor, string $currency, array $ignore ): array {
		if ( ! class_exists( '\WC_Stripe_API' ) || ! preg_match( '/^[A-Za-z0-9-]+$/', $session_id ) ) {
			return [ 'state' => 'lookup_failed' ];
		}
		// 1. Search (fast, but eventually consistent: a new PaymentIntent can be missing for a while,
		// and one call can miss what an earlier call returned).
		$query  = "metadata['cucp_session_id']:'" . $session_id . "'";
		$search = self::stripe_get( 'payment_intents/search?limit=20&query=' . rawurlencode( $query ) );
		$found  = [ 'state' => 'lookup_failed' ];
		if ( null !== $search ) {
			$scan = self::scan_intents( $search['data'], $session_id, false, $ignore );
			foreach ( $scan['succeeded'] as $hit ) {
				// Search can be stale: link only what a by-id fetch (strongly consistent) confirms.
				$hit_id = (string) ( $hit->id ?? '' );
				$fresh  = self::fetch_intent( $hit_id );
				if ( null === $fresh ) {
					return [
						'state'     => 'unconfirmed',
						'reason'    => 'charge_unreadable',
						'intent_id' => $hit_id,
					];
				}
				if ( (string) ( $fresh->metadata->cucp_session_id ?? '' ) !== $session_id ) {
					continue; // Not this session's PaymentIntent after all.
				}
				if ( 'succeeded' !== (string) ( $fresh->status ?? '' ) ) {
					return [
						'state'     => 'unconfirmed',
						'reason'    => 'status',
						'intent_id' => $hit_id,
					];
				}
				$linked = self::checked_link( $fresh, $amount_minor, $currency );
				if ( 'none' !== $linked['state'] ) {
					return $linked;
				}
				// Fully refunded: nothing kept. Keep looking.
			}
			$found = [ 'state' => $scan['processing'] ? 'processing' : 'none' ];
		}
		if ( $since <= 0 ) {
			return $found;
		}

		// 2. "Not found" is only trusted from the List API (strongly consistent): every
		// PaymentIntent created since $since, matched on the session metadata.
		$listed = [];
		$after  = '';
		for ( $page = 0; $page < self::LIST_PAGES; $page++ ) {
			$result = self::stripe_get( 'payment_intents?limit=100&created[gte]=' . $since . ( '' !== $after ? '&starting_after=' . rawurlencode( $after ) : '' ) );
			if ( null === $result ) {
				return [ 'state' => 'lookup_failed' ];
			}
			$listed = array_merge( $listed, $result['data'] );
			$last   = end( $result['data'] );
			if ( ! $result['has_more'] || ! is_object( $last ) || empty( $last->id ) ) {
				$list = self::scan_intents( $listed, $session_id, true, $ignore );
				$held = null;
				foreach ( $list['succeeded'] as $intent ) {
					$linked = self::checked_link( $intent, $amount_minor, $currency );
					if ( 'succeeded' === $linked['state'] ) {
						return $linked;
					}
					$held = 'unconfirmed' === $linked['state'] && null === $held ? $linked : $held;
				}
				if ( null !== $held ) {
					return $held;
				}
				return [ 'state' => $list['processing'] || 'processing' === $found['state'] ? 'processing' : 'none' ];
			}
			$after = (string) $last->id;
		}
		// Too many PaymentIntents in the window to be sure: unknown, never "not paid".
		return [ 'state' => 'lookup_failed' ];
	}

	/**
	 * A PaymentIntent by id, with its latest charge expanded (refunds and disputes are on it).
	 *
	 * @param string $intent_id PaymentIntent id.
	 * @return object|null
	 */
	private static function fetch_intent( string $intent_id ): ?object {
		return '' === $intent_id ? null : self::stripe_object( 'payment_intents/' . rawurlencode( $intent_id ) . '?expand[]=latest_charge' );
	}

	/**
	 * A succeeded PaymentIntent of the session, linked only if its charge kept the money and its
	 * amount and currency are the expected ones (a refunded PaymentIntent still says "succeeded":
	 * review round 3, finding 2):
	 * - fully refunded: nothing is kept, so it counts as no payment (none, reason refunded) and
	 *   no longer blocks the checkout (review round 4, B);
	 * - disputed, partly refunded, another amount or currency, or a charge that cannot be read:
	 *   unconfirmed (with the reason and the PaymentIntent id). Nothing is linked and nothing is
	 *   charged again; those in MERCHANT_REASONS wait for the merchant (Tools tab).
	 *
	 * @param object   $intent       Succeeded PaymentIntent.
	 * @param int|null $amount_minor Expected amount in minor units (null = not checked).
	 * @param string   $currency     Expected currency ('' = not checked).
	 * @return array{state: string, intent?: object, reason?: string, intent_id?: string}
	 */
	private static function checked_link( object $intent, ?int $amount_minor, string $currency ): array {
		if ( ! is_object( $intent->latest_charge ?? null ) ) {
			// From Search, List or a create replay: fetch it again with the charge expanded.
			$full = self::fetch_intent( (string) ( $intent->id ?? '' ) );
			if ( null === $full || 'succeeded' !== (string) ( $full->status ?? '' ) || ! is_object( $full->latest_charge ?? null ) ) {
				return self::held( $intent, 'charge_unreadable' );
			}
			$intent = $full;
		}
		$charge   = $intent->latest_charge;
		$refunded = (int) ( $charge->amount_refunded ?? 0 );
		$charged  = (int) ( $charge->amount ?? $intent->amount ?? 0 );
		if ( ! empty( $charge->disputed ) ) {
			return self::held( $intent, 'disputed' );
		}
		// Charge.refunded is true only for a full refund (https://docs.stripe.com/api/charges/object).
		if ( ! empty( $charge->refunded ) || ( $charged > 0 && $refunded >= $charged ) ) {
			return [
				'state'     => 'none',
				'reason'    => 'refunded',
				'intent_id' => (string) ( $intent->id ?? '' ),
			];
		}
		if ( $refunded > 0 ) {
			return self::held( $intent, 'partly_refunded' );
		}
		if ( 'succeeded' !== (string) ( $charge->status ?? '' ) ) {
			return self::held( $intent, 'charge_status' );
		}
		$amount_ok   = null === $amount_minor || (int) ( $intent->amount ?? -1 ) === $amount_minor;
		$currency_ok = '' === $currency || strtolower( (string) ( $intent->currency ?? '' ) ) === strtolower( $currency );
		if ( ! $amount_ok || ! $currency_ok ) {
			return self::held( $intent, 'amount' );
		}
		return [
			'state'  => 'succeeded',
			'intent' => $intent,
		];
	}

	/**
	 * Unconfirmed: a payment of this checkout that is neither linked nor ignored.
	 *
	 * @param object $intent PaymentIntent.
	 * @param string $reason Why it cannot be linked.
	 * @return array{state: string, reason: string, intent_id: string}
	 */
	private static function held( object $intent, string $reason ): array {
		return [
			'state'     => 'unconfirmed',
			'reason'    => $reason,
			'intent_id' => (string) ( $intent->id ?? '' ),
		];
	}

	/**
	 * GET one Stripe object (e.g. a PaymentIntent by id) through the Stripe plugin.
	 *
	 * @param string $path API path.
	 * @return object|null Null when the call failed or returned no object.
	 */
	private static function stripe_object( string $path ): ?object {
		if ( ! class_exists( '\WC_Stripe_API' ) || self::out_of_time() ) {
			return null;
		}
		try {
			$result = \WC_Stripe_API::retrieve( $path );
		} catch ( \Exception $e ) {
			return null;
		}
		return is_object( $result ) && empty( $result->error ) && ! empty( $result->id ) ? $result : null;
	}

	/**
	 * GET a Stripe list or search endpoint through the Stripe plugin.
	 *
	 * @param string $path API path with query string.
	 * @return array{data: array, has_more: bool}|null Null when the call failed.
	 */
	private static function stripe_get( string $path ): ?array {
		if ( ! class_exists( '\WC_Stripe_API' ) || self::out_of_time() ) {
			return null;
		}
		try {
			$result = \WC_Stripe_API::retrieve( $path );
		} catch ( \Exception $e ) {
			return null;
		}
		if ( ! is_object( $result ) || ! empty( $result->error ) || ! isset( $result->data ) || ! is_array( $result->data ) ) {
			return null;
		}
		return [
			'data'     => $result->data,
			'has_more' => ! empty( $result->has_more ),
		];
	}

	/**
	 * The session's PaymentIntents that succeeded, and whether one is still being processed.
	 *
	 * @param array    $intents        PaymentIntents.
	 * @param string   $session_id     Session id.
	 * @param bool     $match_metadata Keep only intents whose metadata names the session (List API).
	 * @param string[] $ignore         PaymentIntent ids the merchant accepted (skipped).
	 * @return array{succeeded: object[], processing: bool}
	 */
	private static function scan_intents( array $intents, string $session_id, bool $match_metadata, array $ignore ): array {
		$succeeded  = [];
		$processing = false;
		foreach ( $intents as $intent ) {
			if ( ! is_object( $intent ) || in_array( (string) ( $intent->id ?? '' ), $ignore, true ) ) {
				continue;
			}
			$owner = (string) ( $intent->metadata->cucp_session_id ?? '' );
			if ( $match_metadata && $owner !== $session_id ) {
				continue;
			}
			$status = (string) ( $intent->status ?? '' );
			if ( 'succeeded' === $status ) {
				$succeeded[] = $intent;
				continue;
			}
			// Still being processed (or authorized, not captured): the money may yet move.
			$processing = $processing || in_array( $status, [ 'processing', 'requires_capture' ], true );
		}
		return [
			'succeeded'  => $succeeded,
			'processing' => $processing,
		];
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
		$latest    = $intent->latest_charge ?? null;
		$charge_id = is_object( $latest ) ? (string) ( $latest->id ?? $intent->id ) : ( is_string( $latest ) ? $latest : (string) $intent->id );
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

		// 1. Never charge a session twice: if an earlier attempt already took the money (e.g. it
		// crashed before the order was marked paid), link that PaymentIntent instead.
		$amount_minor = (int) \WC_Stripe_Helper::get_stripe_amount( $amount, strtolower( $currency ) );
		$prior        = array_values( array_filter( (array) ( $extra_params['prior_orders'] ?? [] ), static fn( $o ) => $o instanceof \WC_Order ) );
		if ( [] !== $prior || [] !== SessionManager::payment_intent_tokens( $session_id ) ) {
			// Earlier orders, and every PaymentIntent recorded on the session (also when its order
			// was deleted or trashed), are checked by id.
			$existing = self::lookup_orders_payment( $session_id, $prior, $amount_minor, $currency, $attempt );
			if ( 'succeeded' === $existing['state'] && isset( $existing['intent'] ) ) {
				// Linked to this order: its details replace those of the order that first used it, in
				// the background once the order is paid (queue_describe).
				return self::success( $existing['intent'], $currency, true ) + [ 'source_order_id' => (int) ( $existing['order_id'] ?? 0 ) ];
			}
			if ( 'unconfirmed' === $existing['state'] ) {
				// A payment for this session exists but could not be confirmed for this order: neither
				// link it nor charge again. Unknown: kept for reconciliation and the merchant.
				return self::failure( 'intent_unconfirmed', __( 'An earlier payment for this checkout could not be confirmed.', 'coalition-google-ucp' ), false, true ) + [ 'reason' => (string) ( $existing['reason'] ?? '' ) ];
			}
			if ( 'processing' === $existing['state'] ) {
				// An earlier payment is still being processed: its outcome decides, not a new charge.
				return self::failure( 'intent_processing', __( 'An earlier payment is still being processed.', 'coalition-google-ucp' ), false, true );
			}
			if ( 'none' !== $existing['state'] ) {
				// An earlier attempt is unresolved and Stripe cannot be checked: do not risk a second charge.
				return self::failure( 'intent_lookup_failed', __( 'Could not check for an earlier payment.', 'coalition-google-ucp' ), false );
			}
		}

		// 2. Create the PaymentIntent unconfirmed: no money can move yet. The create carries no
		// payment method, so the same session + attempt + amount always gives the same request and
		// Stripe returns the same PaymentIntent for a repeat (attempt idempotency key). The attempt
		// only advances after Stripe confirmed that nothing was charged (decline, invalid request,
		// or reconciliation cancelling the PaymentIntent). https://docs.stripe.com/api/idempotent_requests
		$order->update_meta_data( self::FLOW_META, self::FLOW_VERSION );
		$order->save();
		$create = [
			'amount'               => $amount_minor,
			'currency'             => strtolower( $currency ),
			'payment_method_types' => [ 'card' ],
			/* translators: %s: site name. */
			'description'          => sprintf( __( '%s - Google UCP order', 'coalition-google-ucp' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			'metadata'             => [
				'cucp_session_id' => $session_id,
				'source'          => 'google_ucp',
			],
		];
		// No receipt_email: Stripe would send its own receipt on top of the WooCommerce emails.
		$idempotency_key = self::attempt_key( $session_id, $attempt, $amount_minor, $currency );
		$created         = self::stripe_post( 'payment_intents', $create, $idempotency_key );
		if ( null === $created ) {
			// Nothing was confirmed, so nothing was charged. The same attempt key finds the same
			// PaymentIntent on the next try.
			return self::failure( 'intent_create_failed', __( 'The payment could not be started.', 'coalition-google-ucp' ), false );
		}
		if ( ! empty( $created->error ) ) {
			$type = (string) ( $created->error->type ?? '' );
			// An invalid request or a key used with other parameters: the next attempt gets a new key.
			return self::failure( (string) ( $created->error->code ?? ( '' !== $type ? $type : 'stripe_error' ) ), (string) ( $created->error->message ?? '' ), false, false, in_array( $type, [ 'invalid_request_error', 'idempotency_error' ], true ) );
		}
		$intent_id = (string) ( $created->id ?? '' );
		if ( '' === $intent_id ) {
			return self::failure( 'gateway_bad_response', __( 'The payment could not be started.', 'coalition-google-ucp' ), false );
		}
		// A repeated create (same attempt key) returns Stripe's saved ORIGINAL response
		// (requires_payment_method), not the PaymentIntent's current state: its status says nothing
		// about an earlier payment. That is learned from the confirm call below, and from a fetch
		// by id when Stripe refuses the confirm (review round 4, A).
		// Source: https://docs.stripe.com/api/idempotent_requests (saved responses).

		// 3. Save its id on the session and on the order before any money can move: an unknown
		// outcome is then reconciled by fetching this PaymentIntent, never by searching, even if
		// the order is deleted later. Without the session record nothing is confirmed.
		if ( ! SessionManager::record_payment_intent( $session_id, 'a' . $attempt . ':' . $intent_id ) ) {
			return self::failure( 'intent_not_saved', __( 'The payment could not be started.', 'coalition-google-ucp' ), false );
		}
		$order->update_meta_data( self::INTENT_META, $intent_id );
		$order->save();
		if ( self::stored_intent_id( $order->get_id() ) !== $intent_id ) {
			// Read back from the database: if the id did not stick, an unknown outcome could not be
			// reconciled by id and the order would look "never confirmed" (a lost payment read as
			// unpaid). Nothing is confirmed; the same attempt key finds this PaymentIntent again on
			// the next try (review round 4, E).
			return self::failure( 'intent_not_saved', __( 'The payment could not be started.', 'coalition-google-ucp' ), false );
		}

		// This order's details (description, metadata) are not sent here: they go in their own
		// update call, in the background once the order is paid (queue_describe), so the buyer does
		// not wait for it. Shipping stays on the confirm below (Radar sees it).

		// 4. Last check right before money moves: the caller still holds the checkout, with time left
		// for the whole confirm call (review round 3, finding 1).
		$can_charge = $extra_params['can_charge'] ?? null;
		if ( is_callable( $can_charge ) && ! $can_charge() ) {
			return [ 'not_started' => true ] + self::failure( 'claim_expired', '', false );
		}

		// 5. Confirm: the only call that can charge.
		$confirm = [
			'error_on_requires_action' => 'true',
		];
		if ( str_starts_with( $card_token, 'pm_' ) ) {
			$confirm['payment_method'] = $card_token;
		} else {
			$confirm['payment_method_data'] = [
				'type' => 'card',
				'card' => [ 'token' => $card_token ],
			];
		}
		// Shipping name and address, for Stripe Radar (as the Stripe plugin sends them).
		$shipping = self::shipping_details( $order );
		if ( [] !== $shipping ) {
			$confirm['shipping'] = $shipping;
		}
		// A PaymentIntent can succeed only once, so a confirm can never charge twice; the key makes
		// a repeated confirm with the same card and shipping return the same answer. The key
		// covers the shipping, so a retry with another address gets its own key, never Stripe's
		// idempotency_error. Without shipping it is the key of version 1.1.1.
		$confirm_key = $idempotency_key . '-c' . substr( hash( 'sha256', $card_token ), 0, 12 )
			. ( [] === $shipping ? '' : '-s' . substr( hash( 'sha256', (string) wp_json_encode( $shipping ) ), 0, 12 ) );
		$set_key     = static fn() => $confirm_key;
		add_filter( 'wc_stripe_idempotency_key', $set_key, 99 );

		try {
			$response = \WC_Stripe_API::request( $confirm, 'payment_intents/' . rawurlencode( $intent_id ) . '/confirm' );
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
			$type    = (string) ( $response->error->type ?? '' );
			$code    = (string) ( $response->error->decline_code ?? $response->error->code ?? ( '' !== $type ? $type : 'stripe_error' ) );
			$message = (string) ( $response->error->message ?? '' );
			// card_error is a decision about the card (decline, 3DS required, fraud).
			if ( 'card_error' === $type ) {
				return self::failure( $code, $message, true );
			}
			// Any other error: this confirm was refused, but the PaymentIntent may already have been
			// paid by an earlier request (a refused confirm of a succeeded PaymentIntent is an
			// invalid_request_error, payment_intent_unexpected_state). Its live status decides.
			return self::after_refused_confirm( $intent_id, $type, $code, $message, $amount_minor, $currency );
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
	 * Outcome of a confirm call that Stripe answered with an error other than a card error, read
	 * from the PaymentIntent's live status (fetched by id, strongly consistent), never from the
	 * error alone (review round 4, A):
	 * - succeeded: paid earlier (for example a repeat of an attempt whose order lost track of it):
	 *   linked if its charge checks out, never charged again;
	 * - processing or requires_capture: unknown, reconciled later;
	 * - canceled: nothing can be charged on it, the next attempt gets a new key;
	 * - still waiting for a payment method or confirmation: this confirm charged nothing. After an
	 *   api_error, an idempotency_error or a key in use by another request, another request may
	 *   still be running, so the outcome stays unknown; otherwise the error decides, as before;
	 * - the PaymentIntent cannot be read: unknown (never "nothing charged").
	 *
	 * @param string $intent_id    PaymentIntent id.
	 * @param string $type         Stripe error type.
	 * @param string $code         Error code.
	 * @param string $message      Error message.
	 * @param int    $amount_minor Expected amount in minor units.
	 * @param string $currency     Currency.
	 * @return array Charge result.
	 */
	private static function after_refused_confirm( string $intent_id, string $type, string $code, string $message, int $amount_minor, string $currency ): array {
		$in_flight = in_array( $type, [ 'api_error', 'idempotency_error' ], true ) || 'idempotency_key_in_use' === $code;
		$live      = self::within_deadline( static fn() => self::fetch_intent( $intent_id ) );
		$status    = null === $live ? '' : (string) ( $live->status ?? '' );
		if ( null !== $live && 'succeeded' === $status ) {
			$linked = self::checked_link( $live, $amount_minor, $currency );
			if ( 'succeeded' === $linked['state'] && isset( $linked['intent'] ) ) {
				return self::success( $linked['intent'], $currency, true );
			}
			if ( 'none' === $linked['state'] ) {
				// Paid earlier, then fully refunded: nothing is kept and nothing can be charged on it.
				return self::failure( 'payment_intent_refunded', $message, false, false, true );
			}
			return self::failure( 'intent_unconfirmed', $message, false, true ) + [ 'reason' => (string) ( $linked['reason'] ?? '' ) ];
		}
		if ( 'canceled' === $status ) {
			return self::failure( 'payment_intent_canceled', $message, false, false, true );
		}
		if ( ! $in_flight && in_array( $status, [ 'requires_payment_method', 'requires_confirmation', 'requires_action' ], true ) ) {
			// Confirmed unpaid by Stripe itself. An invalid request was refused without charging;
			// invalid keys and rate limits are technical failures that Stripe never executed.
			return self::failure( $code, $message, false, false, 'invalid_request_error' === $type );
		}
		return self::failure( '' !== $status ? $code : 'intent_unreadable', $message, false, true );
	}

	/**
	 * What the Stripe dashboard shows for a Google UCP order: a description naming the store and
	 * the order number, and metadata under the WooCommerce Stripe Gateway's own keys where it has
	 * them (customer_name, customer_email, site_url, order_id). No receipt_email: Stripe would send
	 * its own receipt on top of the WooCommerce emails.
	 *
	 * @param \WC_Order $order      Order.
	 * @param string    $session_id Checkout session id.
	 * @return array{description: string, metadata: array<string, string>} PaymentIntent update parameters.
	 */
	public static function payment_details( \WC_Order $order, string $session_id ): array {
		$store = trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		if ( '' === $store ) {
			$store = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		}
		$metadata = [
			'order_id'       => (string) $order->get_id(),
			'order_number'   => (string) $order->get_order_number(),
			'site_url'       => esc_url_raw( get_site_url() ),
			'ucp_session_id' => $session_id,
			'customer_name'  => sanitize_text_field( trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ),
			'customer_email' => sanitize_email( $order->get_billing_email() ),
		];
		return [
			/* translators: 1: store name, 2: order number. */
			'description' => sprintf( __( '%1$s - Google UCP order #%2$s', 'coalition-google-ucp' ), $store, $order->get_order_number() ),
			'metadata'    => array_map( static fn( string $value ): string => mb_substr( $value, 0, self::METADATA_MAX ), $metadata ),
		];
	}

	/**
	 * Shipping name and address of an order, in the shape of a PaymentIntent's `shipping`
	 * (helps Stripe Radar). Empty when the order has no shipping address or no name for it.
	 * https://docs.stripe.com/api/payment_intents/confirm#confirm_payment_intent-shipping
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	public static function shipping_details( \WC_Order $order ): array {
		$line1 = trim( $order->get_shipping_address_1() );
		$name  = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
		if ( '' === $name ) {
			$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		}
		if ( '' === $line1 || '' === $name ) {
			return [];
		}
		$shipping = [
			'name'    => $name,
			'address' => array_filter(
				[
					'line1'       => $line1,
					'line2'       => trim( $order->get_shipping_address_2() ),
					'city'        => trim( $order->get_shipping_city() ),
					'state'       => trim( $order->get_shipping_state() ),
					'postal_code' => trim( $order->get_shipping_postcode() ),
					'country'     => trim( $order->get_shipping_country() ),
				],
				static fn( string $value ): bool => '' !== $value
			),
		];
		$phone = trim( $order->get_shipping_phone() );
		if ( '' === $phone ) {
			$phone = trim( $order->get_billing_phone() );
		}
		if ( '' !== $phone ) {
			$shipping['phone'] = $phone;
		}
		return $shipping;
	}

	/**
	 * Queue the update that adds a paid order's details to its PaymentIntent (describe_intent).
	 * It runs in the background (Action Scheduler), after the /complete answer: the buyer does
	 * not wait for a call that moves no money. Inline when Action Scheduler is missing.
	 *
	 * @param \WC_Order $order Paid order.
	 */
	public static function queue_describe( \WC_Order $order ): void {
		if ( '' === (string) $order->get_meta( '_stripe_intent_id' ) ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::DESCRIBE_HOOK, [ 'order_id' => $order->get_id() ], 'cucp' );
			return;
		}
		self::run_describe( $order->get_id() );
	}

	/**
	 * Action Scheduler callback for DESCRIBE_HOOK (see run_describe).
	 *
	 * @param int $order_id Order id.
	 */
	public static function describe_job( $order_id ): void {
		self::run_describe( (int) $order_id );
	}

	/**
	 * Add a paid order's details to the PaymentIntent it was paid with
	 * (the order's _stripe_intent_id, set only when it was marked paid).
	 *
	 * @param int $order_id Order id.
	 * @return bool Whether Stripe saved them.
	 */
	public static function run_describe( $order_id ): bool {
		$order = PaymentHandler::fresh_order( (int) $order_id );
		if ( null === $order ) {
			return false;
		}
		$intent_id = (string) $order->get_meta( '_stripe_intent_id' );
		if ( '' === $intent_id || ! ( new self() )->is_available() ) {
			return false;
		}
		return self::describe_intent( $intent_id, $order, (string) $order->get_meta( '_cucp_session_id' ) );
	}

	/**
	 * Add an order's details (payment_details) to its PaymentIntent. The idempotency key is
	 * derived from the PaymentIntent and the exact parameters sent, so every retry with that key
	 * sends identical parameters (Stripe refuses a key reused with others), and other details get
	 * another key. Moves no money; a failure is logged without the customer's details.
	 *
	 * @param string    $intent_id  PaymentIntent id.
	 * @param \WC_Order $order      Order.
	 * @param string    $session_id Checkout session id.
	 * @return bool Whether Stripe saved them.
	 */
	private static function describe_intent( string $intent_id, \WC_Order $order, string $session_id ): bool {
		if ( '' === $intent_id ) {
			return false;
		}
		$details = self::payment_details( $order, $session_id );
		$key     = 'cucp-' . $intent_id . '-d' . substr( hash( 'sha256', (string) wp_json_encode( $details ) ), 0, 16 );
		$cap     = static function ( $args, $url ) {
			if ( 'api.stripe.com' === wp_parse_url( (string) $url, PHP_URL_HOST ) ) {
				$args['timeout'] = min( (float) ( $args['timeout'] ?? self::DETAILS_TIMEOUT ), (float) self::DETAILS_TIMEOUT );
			}
			return $args;
		};
		add_filter( 'http_request_args', $cap, 100, 2 );
		try {
			$response = self::stripe_post( 'payment_intents/' . rawurlencode( $intent_id ), $details, $key );
		} finally {
			remove_filter( 'http_request_args', $cap, 100 );
		}
		if ( null !== $response && empty( $response->error ) ) {
			return true;
		}
		( new Logger() )->warning(
			'Order details could not be added to the Stripe payment (the payment is not affected)',
			[
				'order_id'   => $order->get_id(),
				'intent_id'  => $intent_id,
				'error_code' => null === $response ? 'no_response' : (string) ( $response->error->code ?? $response->error->type ?? 'stripe_error' ),
			]
		);
		return false;
	}

	/**
	 * The PaymentIntent id stored on an order, read from the database (not the object in memory).
	 *
	 * @param int $order_id Order id.
	 * @return string
	 */
	private static function stored_intent_id( int $order_id ): string {
		$order = PaymentHandler::fresh_order( $order_id );
		return null === $order ? '' : (string) $order->get_meta( self::INTENT_META );
	}

	/**
	 * Stripe idempotency key of a session's payment attempt: one PaymentIntent per session,
	 * attempt, amount and currency (a changed amount gets a new key).
	 *
	 * @param string $session_id   Session UUID.
	 * @param int    $attempt      Attempt number.
	 * @param int    $amount_minor Amount in minor units.
	 * @param string $currency     Currency.
	 * @return string
	 */
	public static function attempt_key( string $session_id, int $attempt, int $amount_minor, string $currency ): string {
		return 'cucp-' . $session_id . '-a' . $attempt . '-' . substr( hash( 'sha256', $amount_minor . '|' . strtolower( $currency ) ), 0, 16 );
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

	/**
	 * Seconds that must remain on the /complete lock before a charge starts: Stripe's 70 s
	 * client timeout plus a margin, so stuck-session recovery cannot start while a charge
	 * is still in flight.
	 */
	const CHARGE_BUDGET = 90;

	/**
	 * Order meta: transaction id of a payment that succeeded after the checkout was released.
	 */
	public const CHARGED_AFTER_RELEASE_META = '_cucp_charged_after_release';

	/**
	 * Order meta: that payment was linked to this order id (or "dismissed" by the merchant).
	 */
	public const CHARGE_LINKED_META = '_cucp_charge_linked_to';

	/**
	 * Why a payment cannot be linked that only the merchant can settle in Stripe (refund it or the
	 * rest of it, answer the dispute), then accept with the Tools action. Until then the session
	 * is not retried by the sweep (review round 4, B). Also another amount or currency than the
	 * order, a charge that did not succeed, and a payment of another checkout on this checkout's
	 * order: none of these changes by waiting, so they no longer lock the session for good
	 * (review round 5, finding 2). Transient reasons (a charge that could not be read, a stale
	 * Search hit) are still retried.
	 */
	public const MERCHANT_REASONS = [ 'partly_refunded', 'disputed', 'amount', 'charge_status', 'other_session' ];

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

		// "Charged after release" alert: the merchant can dismiss it per order (e.g. after a refund).
		add_filter( 'woocommerce_order_actions', [ $this, 'add_order_actions' ], 10, 2 );
		add_action( 'woocommerce_order_action_cucp_dismiss_charge_alert', [ $this, 'dismiss_charge_alert' ] );

		// Stripe order details, added after the /complete answer.
		add_action( StripePaymentAdapter::DESCRIBE_HOOK, [ StripePaymentAdapter::class, 'describe_job' ] );
	}

	/**
	 * Order action on orders with an unlinked payment kept after release.
	 *
	 * @param array          $actions Actions.
	 * @param \WC_Order|null $order   Order.
	 * @return array
	 */
	public function add_order_actions( $actions, $order = null ) {
		if ( $order instanceof \WC_Order && '' !== (string) $order->get_meta( self::CHARGED_AFTER_RELEASE_META ) && '' === (string) $order->get_meta( self::CHARGE_LINKED_META ) ) {
			$actions['cucp_dismiss_charge_alert'] = __( 'Google UCP: payment after release handled (refunded or resolved), hide the alert', 'coalition-google-ucp' );
		}
		return $actions;
	}

	/**
	 * Order action handler: hide the Overview alert for this order.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function dismiss_charge_alert( \WC_Order $order ): void {
		$order->update_meta_data( self::CHARGE_LINKED_META, 'dismissed' );
		$order->add_order_note( __( 'Google UCP: the payment made after this checkout was released was marked as handled.', 'coalition-google-ucp' ) );
		$order->save();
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
	 * Whether simulated (fake) payments are allowed: "sandbox mode" is on, the environment is
	 * explicitly sandbox, and the WooCommerce Stripe Gateway is installed and in test mode. A
	 * store whose Stripe is live, missing, or whose environment is not chosen never simulates.
	 *
	 * @return bool
	 */
	public static function is_sandbox_mode_active(): bool {
		return 'yes' === Options::value( 'sandbox_mode' )
			&& Environment::is_sandbox()
			&& 'test' === Environment::stripe_mode();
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
	 * Billing address fields a payment handler requires that the instrument lacks. Google Pay with
	 * billing_address_required and format FULL needs the street, city, postal code and country;
	 * format MIN needs the postal code and country (names come from the buyer).
	 * https://developers.google.com/pay/api/web/reference/request-objects#BillingAddressParameters
	 *
	 * @param string $handler_id      Payment handler id.
	 * @param array  $billing_address Sanitized billing address (UCP postal fields).
	 * @return string[] Missing UCP field names ([] when complete or not required).
	 */
	public static function missing_billing_fields( string $handler_id, array $billing_address ): array {
		$parameters = [];
		foreach ( Discovery::get_payment_handlers() as $handlers ) {
			foreach ( (array) $handlers as $handler ) {
				if ( is_array( $handler ) && (string) ( $handler['id'] ?? '' ) === $handler_id ) {
					$parameters = (array) ( $handler['config']['allowed_payment_methods'][0]['parameters'] ?? [] );
				}
			}
		}
		if ( empty( $parameters['billing_address_required'] ) ) {
			return [];
		}
		$format   = strtoupper( (string) ( $parameters['billing_address_parameters']['format'] ?? 'MIN' ) );
		$required = 'FULL' === $format
			? [ 'street_address', 'address_locality', 'postal_code', 'address_country' ]
			: [ 'postal_code', 'address_country' ];
		/**
		 * Filter the billing address fields a /complete must carry.
		 *
		 * @param string[] $required   UCP postal address field names.
		 * @param string   $handler_id Payment handler id.
		 */
		$required = (array) apply_filters( 'cucp_required_billing_fields', $required, $handler_id );
		return array_values(
			array_filter(
				$required,
				static fn( $field ): bool => '' === trim( (string) ( $billing_address[ $field ] ?? '' ) )
			)
		);
	}

	/**
	 * The instrument a /complete request pays with: the one marked `selected`, else the first.
	 *
	 * @param array $complete_payload /complete request body.
	 * @return array{0: int, 1: array} Its index in payment.instruments[] and the instrument ([] if none).
	 */
	public static function primary_instrument( array $complete_payload ): array {
		$instruments = $complete_payload['payment']['instruments'] ?? [];
		if ( ! is_array( $instruments ) || [] === $instruments ) {
			return [ 0, [] ];
		}
		$instruments = array_values( $instruments );
		foreach ( $instruments as $index => $instrument ) {
			if ( is_array( $instrument ) && ! empty( $instrument['selected'] ) ) {
				return [ $index, $instrument ];
			}
		}
		return [ 0, is_array( $instruments[0] ) ? $instruments[0] : [] ];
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

		[ $instrument_index, $primary_instrument ] = self::primary_instrument( $complete_payload );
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

			// Nothing was charged and the gateway may be back on the next try: recoverable, and not
			// replayed for a retry with the same Idempotency-Key.
			Idempotency::do_not_store();
			return [
				'is_payment_error' => true,
				'payload'          => $this->build_payment_error_payload(
					'payment_failed',
					__( 'Payment could not be processed and nothing was charged. Try again.', 'coalition-google-ucp' ),
					UcpMessages::SEVERITY_RECOVERABLE
				),
			];
		}

		// The handler asks Google Pay for a billing address: without its required fields no order is
		// created and nothing is charged. The agent can send it again (missing_billing_info).
		$missing = self::missing_billing_fields( $handler_id, $billing_address );
		if ( [] !== $missing ) {
			$this->logger->warning( 'Billing address missing or incomplete at /complete; not charged', [ 'session_id' => $session['id'] ?? '', 'missing' => implode( ',', $missing ) ] );
			Idempotency::do_not_store();
			$path = sprintf( '$.payment.instruments[%d].billing_address', $instrument_index );
			if ( 1 === count( $missing ) && [] !== $billing_address ) {
				$path .= '.' . $missing[0];
			}
			return [
				'is_payment_error' => true,
				'payload'          => UcpMessages::error_response(
					[
						UcpMessages::error(
							'missing_billing_info',
							__( 'A billing address is required to pay. Add the billing address and try again.', 'coalition-google-ucp' ),
							UcpMessages::SEVERITY_RECOVERABLE,
							$path
						),
					]
				),
			];
		}

		// Unpaid orders left by an earlier, interrupted attempt for this session (declined attempts
		// delete theirs, so any found here mean the earlier outcome is unknown). Cancelled ones also
		// count for the Stripe lookup: a charge that landed after its claim was released is linked,
		// never repeated.
		$prior_orders  = self::unpaid_orders( (string) ( $session['id'] ?? '' ) );
		$lookup_orders = self::session_orders( (string) ( $session['id'] ?? '' ) );
		if ( self::has_undated_order( self::legacy_orders( $lookup_orders ) ) ) {
			// An order from before the create-then-confirm flow has no date: no List API window can
			// be set, and Search alone never decides "not paid": unknown.
			$this->logger->error( 'Earlier order of this checkout has no creation date; not charged, session stays locked', [ 'session_id' => $session['id'] ?? '' ] );
			return [
				'is_payment_unknown' => true,
				'order_id'           => 0,
			];
		}
		$attempt      = max( 1, (int) ( $session['payment_attempt'] ?? 1 ) );

		// 1. Create WooCommerce Order in 'pending' state, from the same calculation as the session.
		$order = $this->create_wc_order_from_session( $session, $billing_address );
		if ( is_wp_error( $order ) && 'cucp_totals_changed' === $order->get_error_code() ) {
			// The order would not match what the buyer approved: charge nothing.
			$this->logger->warning( 'Order does not match the approved checkout; not charged', [ 'session_id' => $session['id'] ?? '', 'reason' => (string) $order->get_error_message() ] );
			return [
				'is_payment_error' => true,
				'payload'          => UcpMessages::error_response(
					[ UcpMessages::error( 'totals_changed', __( 'Prices or availability changed. Review the updated total before completing.', 'coalition-google-ucp' ), UcpMessages::SEVERITY_RECOVERABLE, '$.totals' ) ]
				),
			];
		}
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		// Which adapter and attempt this order belongs to (used to reconcile an unknown outcome).
		$order->update_meta_data( '_cucp_payment_adapter', $adapter->get_id() );
		$order->update_meta_data( '_cucp_payment_attempt', (string) $attempt );
		$order->save();

		// 2. The claim must still be ours, with time left for the whole charge (review round 2, C).
		// Checked again by the adapter right before the confirm call.
		if ( ! self::holds_claim( $session, self::CHARGE_BUDGET ) ) {
			$order->delete( true );
			return $this->budget_failure( $session );
		}

		// 3. Execute Payment Charge: the ORDER total (checked equal to the approved session total).
		$currency = (string) $session['currency'];
		$amount   = (float) $order->get_total( 'edit' );

		$charge_result = $adapter->charge( (string) $token, $amount, $currency, $order, [
			'billing_address' => $billing_address,
			'buyer_email'     => $order->get_billing_email(),
			'session_id'      => (string) ( $session['id'] ?? '' ),
			'attempt'         => $attempt,
			'prior_attempt'   => ! empty( $lookup_orders ),
			// Earlier attempts: their PaymentIntents are checked (by id) before charging.
			'prior_orders'    => $lookup_orders,
			// Checked right before the confirm call, after the (slow) Stripe lookups: the claim must
			// still be ours with time left for the whole call (review round 3, finding 1).
			'can_charge'      => static fn(): bool => self::holds_claim( $session, self::CHARGE_BUDGET ),
		] );

		// The claim ran short during the Stripe lookups: nothing was confirmed, nothing charged.
		if ( ! empty( $charge_result['not_started'] ) ) {
			$order->delete( true );
			return $this->budget_failure( $session );
		}

		// Unknown outcome (timeout, Stripe outage): the money may have moved. Keep the order and the
		// session claim; the outcome is reconciled with Stripe before anything else happens.
		if ( ! $charge_result['success'] && ! empty( $charge_result['unknown'] ) ) {
			$order->update_meta_data( '_cucp_payment_unknown', 'yes' );
			$order->add_order_note( __( 'Google UCP: payment outcome unknown (gateway timeout or error). The checkout stays locked and is checked with Stripe before any retry; do not charge or cancel by hand.', 'coalition-google-ucp' ) );
			$order->save();
			$reason = (string) ( $charge_result['reason'] ?? '' );
			if ( in_array( $reason, self::MERCHANT_REASONS, true ) ) {
				SessionManager::flag_needs_merchant( (string) ( $session['id'] ?? '' ), $reason );
			}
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

		// 4. Handle Payment Declines (Soft Decline per Section 4).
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
				// A technical failure that Stripe confirmed charged nothing (an unknown outcome was
				// handled above): the buyer can try again. Google: severity decides terminal, and
				// unrecoverable would end the checkout. Not replayed for the same Idempotency-Key.
				Idempotency::do_not_store();
				$payload = $this->build_payment_error_payload(
					'payment_failed',
					__( 'Payment could not be processed and nothing was charged. Try again.', 'coalition-google-ucp' ),
					UcpMessages::SEVERITY_RECOVERABLE
				);
			}

			return [
				'is_payment_error' => true,
				'payload'          => $payload,
				'advance_attempt'  => ! empty( $charge_result['advance_attempt'] ),
			];
		}

		// 5. Payment Succeeded: finalize Order (only while the claim is still ours).
		if ( ! $this->finalize_paid_order( $order, $charge_result, $adapter->get_id(), $session, $prior_orders ) ) {
			return [
				'claim_lost' => true,
				'charged'    => true,
				'order_id'   => $order->get_id(),
			];
		}

		return [
			'is_payment_error' => false,
			'order_id'     => $order->get_id(),
			'order_number' => $order->get_order_number(),
			'order_url'    => $order->get_checkout_order_received_url(),
		];
	}

	/**
	 * The claim is lost, or has too little time left to charge safely: nothing was charged.
	 *
	 * @param array $session Internal session.
	 * @return array Completion result.
	 */
	private function budget_failure( array $session ): array {
		if ( ! self::holds_claim( $session ) ) {
			$this->logger->warning( 'Checkout claim lost before charging; nothing charged', [ 'session_id' => $session['id'] ?? '' ] );
			return [ 'claim_lost' => true ];
		}
		$this->logger->warning( 'Too little time left on the checkout lock to charge safely; nothing charged', [ 'session_id' => $session['id'] ?? '' ] );
		// "Try again" must not be replayed for a retry with the same Idempotency-Key (review round 3).
		Idempotency::do_not_store();
		return [
			'is_payment_error' => true,
			'payload'          => $this->build_payment_error_payload(
				'payment_failed',
				__( 'Payment could not be processed. Try again.', 'coalition-google-ucp' ),
				'recoverable'
			),
		];
	}

	/**
	 * Orders with a payment that succeeded after their checkout was released and that is not
	 * linked to a paid order yet (Overview alert: the buyer may have been charged with no paid
	 * order; link it with a new attempt for the same checkout, or refund it).
	 *
	 * @param int $limit Most orders returned.
	 * @return int[] Order ids, newest first.
	 */
	public static function charged_after_release_orders( int $limit = 20 ): array {
		$orders = wc_get_orders(
			[
				'limit'        => 200,
				'status'       => 'any',
				'orderby'      => 'date',
				'order'        => 'DESC',
				'meta_key'     => self::CHARGED_AFTER_RELEASE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_compare' => 'EXISTS',
			]
		);
		$open = array_filter( is_array( $orders ) ? $orders : [], static fn( \WC_Order $order ): bool => '' === (string) $order->get_meta( self::CHARGE_LINKED_META ) );
		return array_slice( array_values( array_map( static fn( \WC_Order $order ): int => $order->get_id(), $open ) ), 0, $limit );
	}

	/**
	 * Orders charged before the create-then-confirm flow (no PaymentIntent id, no flow marker):
	 * only these fall back to the Stripe Search/List lookup.
	 *
	 * @param \WC_Order[] $orders Orders of the session.
	 * @return \WC_Order[]
	 */
	public static function legacy_orders( array $orders ): array {
		return array_values(
			array_filter(
				$orders,
				static fn( \WC_Order $order ): bool => '' === (string) $order->get_meta( StripePaymentAdapter::INTENT_META )
					&& StripePaymentAdapter::FLOW_VERSION !== (string) $order->get_meta( StripePaymentAdapter::FLOW_META )
			)
		);
	}

	/**
	 * Start of the List API check: the oldest of these orders' creation times, minus a margin
	 * (the order is created before the charge). 0 when there are none (Search only).
	 *
	 * @param \WC_Order[] $orders Orders of the session.
	 * @return int Unix time.
	 */
	public static function lookup_since( array $orders ): int {
		$oldest = 0;
		foreach ( $orders as $order ) {
			$created = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
			$oldest  = $created > 0 && ( 0 === $oldest || $created < $oldest ) ? $created : $oldest;
		}
		return $oldest > 0 ? $oldest - StripePaymentAdapter::LIST_MARGIN : 0;
	}

	/**
	 * Whether the session's /complete claim is still held (always true for a session that carries
	 * no claim_version, e.g. a direct call outside /complete).
	 *
	 * @param array $session          Internal session.
	 * @param int   $min_seconds_left Seconds that must remain on the lock.
	 * @return bool
	 */
	private static function holds_claim( array $session, int $min_seconds_left = 0 ): bool {
		if ( ! isset( $session['claim_version'] ) ) {
			return true;
		}
		return SessionManager::claim_held( (string) ( $session['id'] ?? '' ), (int) $session['claim_version'], $min_seconds_left );
	}

	/**
	 * Orders of a session that were never paid: unpaid ones plus cancelled ones (newest first).
	 *
	 * @param string $session_id Session UUID.
	 * @return \WC_Order[]
	 */
	public static function session_orders( string $session_id ): array {
		if ( '' === $session_id ) {
			return [];
		}
		$orders = wc_get_orders(
			[
				// Every order of the session: the oldest attempt must be checked too (review round 3).
				'limit'      => -1,
				'status'     => [ 'pending', 'failed', 'on-hold', 'cancelled' ],
				'orderby'    => 'ID',
				'order'      => 'DESC',
				'meta_key'   => '_cucp_session_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $session_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]
		);
		return is_array( $orders ) ? array_values( $orders ) : [];
	}

	/**
	 * Whether any of these orders has no creation date (the List API window cannot be set).
	 *
	 * @param \WC_Order[] $orders Orders.
	 * @return bool
	 */
	public static function has_undated_order( array $orders ): bool {
		foreach ( $orders as $order ) {
			$created = $order->get_date_created();
			if ( ! $created || $created->getTimestamp() <= 0 ) {
				return true;
			}
		}
		return false;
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
				'limit'      => -1,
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
	 * Merchant action (Tools tab): the payments of a checkout that only the merchant can settle were
	 * handled in Stripe, so they stop blocking it. Each one is recorded on its order (accepted
	 * PaymentIntent id, order note) and skipped from then on; any other payment of the checkout is
	 * still checked as usual, so nothing that succeeded is ever ignored.
	 *
	 * @param string $session_id Session UUID.
	 * @return int Payments accepted.
	 */
	public static function accept_payment_issues( string $session_id ): int {
		$accepted = 0;
		$orders   = self::session_orders( $session_id );
		for ( $i = 0; $i < 10; $i++ ) {
			// The same expected amount as reconcile, so an "amount" reason is found here too.
			[ $expected, $currency ] = self::expected_payment( $session_id );
			$lookup                  = StripePaymentAdapter::lookup_orders_payment( $session_id, $orders, $expected, $currency );
			$intent_id = (string) ( $lookup['intent_id'] ?? '' );
			$reason    = (string) ( $lookup['reason'] ?? '' );
			if ( 'unconfirmed' !== $lookup['state'] || '' === $intent_id || ! in_array( $reason, self::MERCHANT_REASONS, true ) ) {
				break;
			}
			if ( ! SessionManager::record_payment_intent( $session_id, 'ok:' . $intent_id ) ) {
				break;
			}
			$owner = $orders[0] ?? null;
			foreach ( $orders as $order ) {
				$owner = $order->get_id() === (int) ( $lookup['order_id'] ?? 0 ) ? $order : $owner;
			}
			if ( null !== $owner ) {
				$owner->add_meta_data( StripePaymentAdapter::ACCEPTED_META, $intent_id );
				/* translators: 1: PaymentIntent id, 2: reason code (for example partly_refunded or amount). */
				$owner->add_order_note( sprintf( __( 'Google UCP: payment %1$s (%2$s) marked as handled in Stripe by the merchant; it no longer blocks this checkout.', 'coalition-google-ucp' ), $intent_id, $reason ) );
				$owner->save();
			}
			++$accepted;
			$orders = self::session_orders( $session_id );
		}
		return $accepted;
	}

	/**
	 * The amount (Stripe minor units) and currency a payment of this checkout must have: from its
	 * unpaid order (the latest attempt's), else no amount check.
	 *
	 * @param string         $session_id Session UUID.
	 * @param \WC_Order|null $order      The unpaid order, if the caller has it.
	 * @param string         $currency   The session's currency, if the caller has it.
	 * @return array{0: ?int, 1: string}
	 */
	private static function expected_payment( string $session_id, ?\WC_Order $order = null, string $currency = '' ): array {
		$order = $order ?? ( self::unpaid_orders( $session_id )[0] ?? null );
		if ( null === $order ) {
			return [ null, $currency ];
		}
		$currency = '' === $currency ? (string) $order->get_currency() : $currency;
		$expected = class_exists( '\WC_Stripe_Helper' ) ? (int) \WC_Stripe_Helper::get_stripe_amount( (float) $order->get_total( 'edit' ), strtolower( $currency ) ) : null;
		return [ $expected, $currency ];
	}

	/**
	 * Reconcile a session whose PaymentIntents are recorded but whose unpaid order is gone (the
	 * merchant deleted or trashed it). Each recorded PaymentIntent is fetched by id; "not paid" is
	 * only decided once Stripe says so. A payment that went through gets its order back right
	 * here (link_without_order), never a second charge.
	 *
	 * @param array $session Internal session.
	 * @return array{outcome: string, order_id?: int, reason?: string}
	 */
	private function reconcile_without_order( array $session ): array {
		$session_id = (string) ( $session['id'] ?? '' );
		$lookup     = StripePaymentAdapter::lookup_orders_payment( $session_id, self::session_orders( $session_id ) );
		$reason     = (string) ( $lookup['reason'] ?? '' );
		if ( 'succeeded' === $lookup['state'] && isset( $lookup['intent'] ) ) {
			return $this->link_without_order( $session, $lookup['intent'] );
		}
		if ( 'unconfirmed' === $lookup['state'] && in_array( $reason, self::MERCHANT_REASONS, true ) ) {
			return [
				'outcome' => 'needs_merchant',
				'reason'  => $reason,
			];
		}
		if ( 'none' === $lookup['state'] ) {
			$this->logger->info( 'Unknown payment outcome reconciled: not paid (order deleted; checked by id)', [ 'session_id' => $session_id ] );
			return [ 'outcome' => 'not_paid' ];
		}
		$this->logger->warning( 'Payment outcome still unknown (order deleted); session stays locked', [ 'session_id' => $session_id, 'state' => $lookup['state'] ] );
		return [ 'outcome' => 'unknown' ];
	}

	/**
	 * A payment of this checkout went through but its order is gone (review round 5, finding 1).
	 * Recovery creates the order from the approved session itself (same calculation as /complete),
	 * links the payment and marks it paid, which sends the order-created webhook; the session is
	 * then completed. Nothing waits for the buyer to call /complete again.
	 *
	 * If that cannot be done safely (the order would not match the approved checkout, or its total
	 * is not the amount paid), the session stays locked (so it cannot be cancelled, expire or be
	 * deleted by retention), is flagged paid_without_order for the merchant (Overview alert, Tools
	 * tab) and is no longer retried by the sweep.
	 *
	 * @param array  $session Internal session (holding the recovery's claim).
	 * @param object $intent  Succeeded PaymentIntent (charge checked).
	 * @return array{outcome: string, order_id?: int, reason?: string}
	 */
	private function link_without_order( array $session, object $intent ): array {
		$session_id = (string) ( $session['id'] ?? '' );
		$currency   = (string) ( $session['currency'] ?? '' );
		$order      = $this->create_wc_order_from_session( $session, [] );
		if ( is_wp_error( $order ) ) {
			return $this->paid_without_order( $session_id, 'order: ' . $order->get_error_code() );
		}
		$expected = class_exists( '\WC_Stripe_Helper' ) ? (int) \WC_Stripe_Helper::get_stripe_amount( (float) $order->get_total( 'edit' ), strtolower( $currency ) ) : -1;
		if ( (int) ( $intent->amount ?? -2 ) !== $expected || strtolower( (string) ( $intent->currency ?? '' ) ) !== strtolower( $currency ) ) {
			$order->delete( true );
			return $this->paid_without_order( $session_id, 'amount' );
		}
		$order->update_meta_data( '_cucp_payment_adapter', 'stripe' );
		$order->update_meta_data( '_cucp_payment_attempt', (string) max( 1, (int) ( $session['payment_attempt'] ?? 1 ) ) );
		$order->update_meta_data( StripePaymentAdapter::INTENT_META, (string) ( $intent->id ?? '' ) );
		/* translators: %s: PaymentIntent id. */
		$order->add_order_note( sprintf( __( 'Google UCP: created by payment recovery. Payment %s succeeded but the order of that checkout attempt had been deleted; this order carries that payment (no second charge).', 'coalition-google-ucp' ), (string) ( $intent->id ?? '' ) ) );
		$order->save();

		if ( ! $this->finalize_paid_order( $order, StripePaymentAdapter::linked_result( $intent, $currency ), 'stripe', $session, [] ) ) {
			return [ 'outcome' => 'unknown' ]; // Claim lost meanwhile: recorded on the order, alert shown.
		}
		$this->logger->warning( 'Paid checkout whose order was deleted: order re-created and linked to the payment', [ 'session_id' => $session_id, 'order_id' => $order->get_id() ] );
		return [
			'outcome'  => 'paid',
			'order_id' => $order->get_id(),
		];
	}

	/**
	 * The buyer paid but no order could be created safely: keep the session locked and alert the
	 * merchant (needs_merchant, reason paid_without_order).
	 *
	 * @param string $session_id Session UUID.
	 * @param string $why        Logged cause.
	 * @return array{outcome: string, reason: string}
	 */
	private function paid_without_order( string $session_id, string $why ): array {
		$this->logger->error( 'A Stripe payment for this checkout succeeded but no order could be created safely; session kept locked, merchant alerted', [ 'session_id' => $session_id, 'cause' => $why ] );
		return [
			'outcome' => 'needs_merchant',
			'reason'  => 'paid_without_order',
		];
	}

	/**
	 * Settle a session whose payment outcome is unknown (left in complete_in_progress).
	 *
	 * - A paid order exists: paid.
	 * - No unpaid order: the charge never started (the order is created before charging): not paid.
	 * - Stripe: each order's own PaymentIntent, fetched by id (one that never completed is cancelled
	 *   first); Search/List only for orders from before that flow. Succeeded: that order (or the
	 *   newest unpaid one) is marked paid with that PaymentIntent (no new charge). Processing or
	 *   lookup failed: unknown. None: not paid; the unpaid orders are cancelled.
	 * - Simulated payments: not paid. Other adapters: filter cucp_reconcile_payment (default unknown).
	 *
	 * @param array $session Internal session.
	 * @return array{outcome: string, order_id?: int, reason?: string} outcome: paid, not_paid,
	 *         unknown, or needs_merchant (a payment in MERCHANT_REASONS: Tools tab).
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
		if ( [] === $unpaid && [] === SessionManager::payment_intent_tokens( $session_id ) ) {
			// No order and no PaymentIntent was ever recorded: the charge never started.
			return [ 'outcome' => 'not_paid' ];
		}
		if ( [] === $unpaid ) {
			return $this->reconcile_without_order( $session );
		}

		$order      = $unpaid[0];
		$adapter_id = (string) $order->get_meta( '_cucp_payment_adapter' );
		$adapter_id = '' === $adapter_id ? 'stripe' : $adapter_id; // Orders from before this meta existed.
		$intent     = null;
		$lookup     = [];
		if ( 'stripe' === $adapter_id ) {
			$orders = self::session_orders( $session_id );
			if ( self::has_undated_order( self::legacy_orders( $orders ) ) ) {
				// No List API window can be set, and Search alone never decides "not paid".
				$this->logger->error( 'Order of this checkout has no creation date; payment outcome stays unknown', [ 'session_id' => $session_id ] );
				return [ 'outcome' => 'unknown' ];
			}
			[ $expected, $currency ] = self::expected_payment( $session_id, $order, (string) ( $session['currency'] ?? '' ) );
			// Each order's own PaymentIntent, by id; Search/List only for orders from before that.
			$lookup   = StripePaymentAdapter::lookup_orders_payment( $session_id, $orders, $expected, $currency );
			$outcome  = [
				'succeeded'     => 'paid',
				'none'          => 'not_paid',
				'processing'    => 'unknown',
				'unconfirmed'   => 'unknown',
				'lookup_failed' => 'unknown',
			][ $lookup['state'] ] ?? 'unknown';
			$reason = (string) ( $lookup['reason'] ?? '' );
			if ( 'unconfirmed' === $lookup['state'] && in_array( $reason, self::MERCHANT_REASONS, true ) ) {
				$this->logger->error( 'A Stripe payment for this checkout does not match it (refund, dispute, amount, charge status or another checkout); the merchant must settle it (Tools tab)', [ 'session_id' => $session_id, 'reason' => $reason ] );
				return [
					'outcome' => 'needs_merchant',
					'reason'  => $reason,
				];
			}
			if ( 'unconfirmed' === $lookup['state'] ) {
				$this->logger->error( 'A Stripe payment for this checkout could not be confirmed (amount, currency, refund, dispute or status); not linked', [ 'session_id' => $session_id, 'order_id' => $order->get_id(), 'reason' => (string) ( $lookup['reason'] ?? '' ) ] );
			}
			$intent  = $lookup['intent'] ?? null;
			// Complete the order the payment was made for, if it is still unpaid.
			foreach ( $unpaid as $index => $candidate ) {
				if ( $candidate->get_id() === (int) ( $lookup['order_id'] ?? 0 ) ) {
					$order  = $candidate;
					$unpaid = array_merge( [ $candidate ], array_slice( $unpaid, 0, $index ), array_slice( $unpaid, $index + 1 ) );
					break;
				}
			}
		} elseif ( 'simulated' === $adapter_id ) {
			$outcome = 'not_paid';
		} else {
			/**
			 * Reconcile an unknown payment outcome for a custom adapter.
			 *
			 * @param string    $outcome    paid (then return the charge result from the
			 *                              cucp_reconcile_charge_result filter), not_paid or unknown.
			 * @param string    $adapter_id Adapter id.
			 * @param \WC_Order $order      Newest unpaid order of the session.
			 */
			$outcome = (string) apply_filters( 'cucp_reconcile_payment', 'unknown', $adapter_id, $order );
		}

		$result = null;
		if ( 'paid' === $outcome && is_object( $intent ) ) {
			$result = StripePaymentAdapter::linked_result( $intent, (string) ( $session['currency'] ?? $order->get_currency() ) ) + [ 'source_order_id' => (int) ( $lookup['order_id'] ?? 0 ) ];
		} elseif ( 'paid' === $outcome ) {
			/**
			 * Charge result for a custom adapter that reconciled an unknown outcome as paid: the
			 * same array its charge() returns on success (success, transaction_id, and optionally
			 * payment_method and meta). Without one the outcome stays unknown.
			 *
			 * @param array|null $result     Charge result.
			 * @param string     $adapter_id Adapter id.
			 * @param \WC_Order  $order      Order to complete.
			 */
			$result = apply_filters( 'cucp_reconcile_charge_result', null, $adapter_id, $order );
			if ( ! is_array( $result ) || empty( $result['success'] ) || '' === (string) ( $result['transaction_id'] ?? '' ) ) {
				$this->logger->error( 'Payment adapter reported "paid" without a charge result (filter cucp_reconcile_charge_result); outcome stays unknown', [ 'session_id' => $session_id, 'adapter' => $adapter_id ] );
				return [ 'outcome' => 'unknown' ];
			}
		}

		if ( 'paid' === $outcome && is_array( $result ) ) {
			if ( ! $this->finalize_paid_order( $order, $result, $adapter_id, $session, array_slice( $unpaid, 1 ) ) ) {
				return [ 'outcome' => 'unknown' ];
			}
			$this->logger->warning( 'Unknown payment outcome reconciled: paid, order completed', [ 'session_id' => $session_id, 'order_id' => $order->get_id(), 'adapter' => $adapter_id ] );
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
	 * @return bool False if the claim was lost or the order is no longer unpaid: the order is then
	 *              never marked paid; the charge is recorded on it for the merchant instead.
	 */
	private function finalize_paid_order( \WC_Order $order, array $charge_result, string $adapter_id, array $session, array $prior_orders ): bool {
		// Re-check right before marking paid (review round 2, C): the claim must still be ours and
		// the order still unpaid, read fresh (recovery may have cancelled it in another process).
		$fresh  = self::fresh_order( $order->get_id() );
		$status = $fresh ? $fresh->get_status() : '';
		if ( ! self::holds_claim( $session ) || ! in_array( $status, [ 'pending', 'failed', 'on-hold' ], true ) ) {
			$this->record_charge_after_release( $fresh ? $fresh : $order, $charge_result, $session, $status );
			return false;
		}
		$order = $fresh;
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
		if ( 'stripe' === $adapter_id ) {
			StripePaymentAdapter::queue_describe( $order );
		}

		// A payment kept after its checkout was released is now linked: clear the Overview alert.
		$source = (int) ( $charge_result['source_order_id'] ?? 0 );
		foreach ( array_unique( array_filter( [ $source, $order->get_id() ] ) ) as $charged_id ) {
			$charged = $charged_id === $order->get_id() ? $order : wc_get_order( $charged_id );
			if ( $charged instanceof \WC_Order && '' !== (string) $charged->get_meta( self::CHARGED_AFTER_RELEASE_META ) ) {
				$charged->update_meta_data( self::CHARGE_LINKED_META, (string) $order->get_id() );
				$charged->save();
			}
		}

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
		return true;
	}

	/**
	 * The order as stored now, bypassing the in-process order cache.
	 *
	 * @param int $order_id Order id.
	 * @return \WC_Order|null
	 */
	public static function fresh_order( int $order_id ): ?\WC_Order {
		if ( class_exists( \Automattic\WooCommerce\Caches\OrderCache::class ) && function_exists( 'wc_get_container' ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
		}
		clean_post_cache( $order_id );
		$order = wc_get_order( $order_id );
		return $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * A charge succeeded but the checkout was no longer ours to complete (claim lost, order
	 * cancelled). The order is never marked paid, and it never gets the Stripe plugin's
	 * _stripe_intent_id: the Stripe plugin finds orders by that key and would refund a payment on
	 * a cancelled order on its own (wc_stripe_auto_refund_cancelled_order), after which a linked
	 * order would be paid with no money kept (review round 3, finding 2). The charge is recorded
	 * in this plugin's own meta: a new attempt for the same checkout links it (fetched by id), and
	 * the merchant is alerted on the Overview tab until then.
	 *
	 * @param \WC_Order $order         Order the charge was made for.
	 * @param array     $charge_result Adapter success result.
	 * @param array     $session       Internal session.
	 * @param string    $status        Order status when checked.
	 */
	private function record_charge_after_release( \WC_Order $order, array $charge_result, array $session, string $status ): void {
		$intent_id = (string) ( $charge_result['meta']['_stripe_intent_id'] ?? '' );
		if ( '' !== $intent_id && $order->is_paid() && (string) $order->get_meta( '_stripe_intent_id' ) === $intent_id ) {
			// Recovery (for example a forced release while this confirm was running) already marked
			// this order paid with this very payment: nothing to record, and no "refund it" note or
			// alert on a correctly paid order (review round 5, finding 3).
			$this->logger->info( 'Payment already linked to this paid order by recovery; nothing to record', [ 'session_id' => $session['id'] ?? '', 'order_id' => $order->get_id() ] );
			return;
		}
		if ( '' !== $intent_id && '' === (string) $order->get_meta( StripePaymentAdapter::INTENT_META ) ) {
			$order->update_meta_data( StripePaymentAdapter::INTENT_META, $intent_id );
		}
		$order->update_meta_data( self::CHARGED_AFTER_RELEASE_META, (string) ( $charge_result['transaction_id'] ?? '' ) );
		/* translators: %s: transaction id. */
		$order->add_order_note( sprintf( __( 'Google UCP: a payment (transaction %s) succeeded after this checkout attempt was released or cancelled. The order was not marked paid. A new attempt for the same checkout links this payment instead of charging again; otherwise refund it in Stripe.', 'coalition-google-ucp' ), (string) ( $charge_result['transaction_id'] ?? '' ) ) );
		$order->save();
		$this->logger->error( 'Payment succeeded after the checkout claim was lost; order not marked paid', [
			'session_id'   => $session['id'] ?? '',
			'order_id'     => $order->get_id(),
			'order_status' => $status,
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
		$order = null;
		try {
			$order = wc_create_order( [ 'created_via' => OrderAttribution::CREATED_VIA ] );
			if ( is_wp_error( $order ) ) {
				return $order;
			}

			$currency    = (string) $session['currency'];
			$buyer       = $session['buyer'] ?? [];
			$destination = is_array( $session['destination'] ?? null ) ? $session['destination'] : [];
			$filled      = false;

			// Recalculate with the same engine and inputs as the approved session, and copy that very
			// cart into the order (WooCommerce's own checkout helpers): line totals and taxes, fees,
			// the chosen shipping rate, tax lines and coupons. No order->calculate_totals(): it would
			// re-tax against the billing address instead of the address the buyer approved.
			$calc = CartCalculator::calculate(
				$session['line_items'],
				[] === $destination ? null : $destination,
				$session['discount_codes'] ?? [],
				$session['selected_fulfillment_option'] ?? null,
				(string) ( $buyer['email'] ?? '' ),
				function ( \WC_Cart $cart, array $keys, ?string $selected ) use ( $order, $session, &$filled ): void {
					$this->fill_order_from_cart( $order, $cart, $keys, $session, $selected );
					$filled = true;
				}
			);

			$billing = ! empty( $billing_address ) ? $billing_address : $destination;
			$order->set_address( self::to_wc_address( $destination, $buyer ), 'shipping' );
			$order->set_address(
				self::to_wc_address( $billing, $buyer ) + [
					'email' => (string) ( $buyer['email'] ?? '' ),
					'phone' => (string) ( $billing['phone_number'] ?? $buyer['phone_number'] ?? '' ),
				],
				'billing'
			);
			$order->set_currency( $currency );
			$order->set_payment_method( 'cucp_google_pay' );
			$order->set_payment_method_title( 'Google Pay (UCP)' );
			$order->update_meta_data( '_cucp_session_id', $session['id'] );
			$order->save();

			$mismatch = self::order_mismatch( $order, $session, $calc, $filled );
			if ( '' !== $mismatch ) {
				$order->delete( true );
				return new \WP_Error( 'cucp_totals_changed', $mismatch );
			}
			OrderAttribution::tag( $order, (string) $session['id'] );
			return $order;
		} catch ( \Exception $e ) {
			if ( $order instanceof \WC_Order && $order->get_id() ) {
				$order->delete( true );
			}
			$this->logger->error( 'Exception creating WC Order', [ 'error' => $e->getMessage() ] );
			return new \WP_Error( 'cucp_order_creation_failed', __( 'The order could not be created.', 'coalition-google-ucp' ), [ 'status' => 500 ] );
		}
	}

	/**
	 * Copy a calculated cart into the order, as WooCommerce's checkout does (WC_Checkout::
	 * set_data_from_cart), keeping the checkout line and item ids on each product line.
	 *
	 * @param \WC_Order   $order   Order.
	 * @param \WC_Cart    $cart    Calculated cart (live).
	 * @param array       $keys    Line id => cart item key.
	 * @param array       $session  Internal session.
	 * @param string|null $selected Shipping rate id used by the calculation.
	 */
	private function fill_order_from_cart( \WC_Order $order, \WC_Cart $cart, array $keys, array $session, ?string $selected ): void {
		$line_ids = array_flip( $keys );
		$item_ids = array_column( $session['line_items'], 'item_id', 'id' );
		$tag_line = static function ( $item, $cart_item_key ) use ( $line_ids, $item_ids ): void {
			$line_id = (string) ( $line_ids[ $cart_item_key ] ?? '' );
			if ( '' !== $line_id && $item instanceof \WC_Order_Item_Product ) {
				// Order webhooks use the same line and item ids as checkout.
				$item->update_meta_data( OrderEntity::LINE_ID_META, $line_id );
				$item->update_meta_data( OrderEntity::ITEM_ID_META, (string) ( $item_ids[ $line_id ] ?? '' ) );
			}
		};
		add_action( 'woocommerce_checkout_create_order_line_item', $tag_line, 10, 2 );
		try {
			$checkout = WC()->checkout();
			$checkout->create_order_line_items( $order, $cart );
			$checkout->create_order_fee_lines( $order, $cart );
			$checkout->create_order_shipping_lines( $order, null === $selected ? [] : [ $selected ], WC()->shipping()->get_packages() );
			$checkout->create_order_tax_lines( $order, $cart );
			$checkout->create_order_coupon_lines( $order, $cart );
		} finally {
			remove_action( 'woocommerce_checkout_create_order_line_item', $tag_line, 10 );
		}
		$order->set_prices_include_tax( 'yes' === get_option( 'woocommerce_prices_include_tax' ) );
		$order->set_shipping_total( (string) $cart->get_shipping_total() );
		$order->set_discount_total( (string) $cart->get_discount_total() );
		$order->set_discount_tax( (string) $cart->get_discount_tax() );
		$order->set_cart_tax( (string) ( (float) $cart->get_cart_contents_tax() + (float) $cart->get_fee_tax() ) );
		$order->set_shipping_tax( (string) $cart->get_shipping_tax() );
		$order->set_total( (string) $cart->get_total( 'edit' ) );
	}

	/**
	 * Why the order does not match the session the buyer approved ('' if it matches): an item
	 * problem, an approved discount code that no longer applies, or a different total.
	 *
	 * @param \WC_Order $order   Built order.
	 * @param array     $session Approved session.
	 * @param array     $calc    CartCalculator result used for the order.
	 * @param bool      $filled  Whether the order was filled from the cart.
	 * @return string
	 */
	private static function order_mismatch( \WC_Order $order, array $session, array $calc, bool $filled ): string {
		if ( ! $filled || ! empty( $calc['line_problems'] ) ) {
			return 'line items';
		}
		$normalize = static fn( $code ): string => wc_format_coupon_code( wc_strtolower( (string) $code ) );
		$approved  = array_map( $normalize, array_column( (array) ( $session['discounts_applied'] ?? [] ), 'code' ) );
		$applied   = array_map( $normalize, $order->get_coupon_codes() );
		if ( array_diff( $approved, $applied ) || array_diff( $applied, $approved ) ) {
			return 'discount codes';
		}
		$currency = (string) $session['currency'];
		if ( Money::to_minor( (float) $order->get_total( 'edit' ), $currency ) !== (int) ( $session['amounts']['total'] ?? -1 ) ) {
			return 'total';
		}
		return '';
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
