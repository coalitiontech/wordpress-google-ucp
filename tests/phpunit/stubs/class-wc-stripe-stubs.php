<?php
/**
 * Offline stand-ins for the WooCommerce Stripe Gateway classes the plugin calls.
 *
 * Loaded by tests/bootstrap.php unless CUCP_STRIPE_LIVE=1 (then the real Stripe plugin is
 * loaded instead, in Stripe test mode). No network calls: every response is scripted.
 * "Connected" is off by default, so tests that do not opt in see no Stripe gateway.
 *
 * @package Coalition\GoogleUCP
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Commenting

class WC_Stripe_Exception extends Exception {}

class WC_Stripe_Mode {
	public static bool $test = true;

	public static function is_test() {
		return self::$test;
	}
}

class WC_Stripe_Helper {
	public static bool $connected = false;

	public static function is_connected( $mode = null ) {
		return self::$connected;
	}

	public static function get_stripe_settings() {
		return [
			'test_publishable_key' => 'pk_test_stub123',
			'publishable_key'      => 'pk_live_never_used',
		];
	}

	public static function get_stripe_amount( $total, $currency = '' ) {
		return (int) round( (float) $total * 100 );
	}
}

class WC_Stripe_API {
	/** @var array<int, array{0: string, 1: array, 2: string}> Every POST: [ api, request, idempotency key ]. */
	public static array $calls = [];
	/** @var object|null Next response of a confirm (default: the PaymentIntent succeeds). */
	public static $next = null;
	/** The next confirm throws before reaching Stripe (network error, nothing charged). */
	public static bool $throw = false;
	/** The next confirm charges, then throws (the response was lost: timeout after Stripe charged). */
	public static bool $throw_after_charge = false;
	/** @var object|null Next response of a create. */
	public static $create_next = null;
	/** The next create throws. */
	public static bool $create_throw = false;
	/** The cancel endpoint fails. */
	public static bool $cancel_fail = false;
	/** @var object|null PaymentIntent returned by the Search API. */
	public static $found = null;
	public static bool $search_fail = false;
	public static int $searches = 0;

	/** PaymentIntents the List API returns (it is consistent; Search may lag). */
	public static array $listed = [];

	/** Make the List API fail. */
	public static bool $list_fail = false;

	/** Paths retrieved. */
	public static array $paths = [];

	/** PaymentIntents by id (GET payment_intents/{id}); default: created ones, then $found or $listed. */
	public static array $by_id = [];

	/** @var array<string, object> PaymentIntents created through the API, by id. */
	public static array $intents = [];

	/** @var array<string, string> Create idempotency key => PaymentIntent id (Stripe replays them). */
	public static array $keys = [];

	/** @var array<string, array> Charge fields by charge id (refunded, amount_refunded, disputed, status). */
	public static array $charges = [];

	/** @var callable|null Called with ( api ) before each POST (another process acting meanwhile). */
	public static $on_request = null;

	/** @var callable|null Called with ( path ) before each GET. */
	public static $on_retrieve = null;

	public static function reset(): void {
		self::$calls                 = [];
		self::$next                  = null;
		self::$throw                 = false;
		self::$throw_after_charge    = false;
		self::$create_next           = null;
		self::$create_throw          = false;
		self::$cancel_fail           = false;
		self::$found                 = null;
		self::$search_fail           = false;
		self::$searches              = 0;
		self::$listed                = [];
		self::$list_fail             = false;
		self::$paths                 = [];
		self::$by_id                 = [];
		self::$intents               = [];
		self::$keys                  = [];
		self::$on_request            = null;
		self::$charges               = [];
		self::$on_retrieve           = null;
		WC_Stripe_Helper::$connected = false;
		WC_Stripe_Mode::$test        = true;
	}

	/** @return array Confirm calls (the only calls that can charge). */
	public static function confirms(): array {
		return array_values( array_filter( self::$calls, static fn( $c ) => str_ends_with( $c[0], '/confirm' ) ) );
	}

	/** @return array Create calls. */
	public static function creates(): array {
		return array_values( array_filter( self::$calls, static fn( $c ) => 'payment_intents' === $c[0] ) );
	}

	/** @return array Cancel calls. */
	public static function cancels(): array {
		return array_values( array_filter( self::$calls, static fn( $c ) => str_ends_with( $c[0], '/cancel' ) ) );
	}

	/** Mark a created PaymentIntent succeeded (the money moved). */
	public static function charge_intent( string $id ): object {
		self::$intents[ $id ]->status        = 'succeeded';
		self::$intents[ $id ]->latest_charge = 'ch_' . substr( $id, 3 );
		return self::$intents[ $id ];
	}

	/** Replace a latest_charge id with a charge object (as expand[]=latest_charge does). */
	private static function expand( $intent, bool $expand ) {
		if ( ! $expand || ! is_object( $intent ) || ! is_string( $intent->latest_charge ?? null ) || $intent instanceof WP_Error ) {
			return $intent;
		}
		$id                    = $intent->latest_charge;
		$intent->latest_charge = (object) array_merge(
			[
				'id'              => $id,
				'status'          => 'succeeded',
				'refunded'        => false,
				'amount_refunded' => 0,
				'disputed'        => false,
			],
			self::$charges[ $id ] ?? []
		);
		return $intent;
	}

	public static function retrieve( $api ) {
		self::$paths[] = (string) $api;
		if ( self::$on_retrieve ) {
			call_user_func( self::$on_retrieve, (string) $api );
		}
		if ( preg_match( '#^payment_intents/([^/?]+)(\?.*)?$#', (string) $api, $m ) && 'search' !== $m[1] ) {
			// Retrieve by id (strongly consistent), expand[]=latest_charge honoured.
			$expand = str_contains( (string) $api, 'expand[]=latest_charge' );
			if ( array_key_exists( $m[1], self::$by_id ) ) {
				return self::expand( self::$by_id[ $m[1] ], $expand );
			}
			if ( isset( self::$intents[ $m[1] ] ) ) {
				return self::expand( clone self::$intents[ $m[1] ], $expand );
			}
			foreach ( array_merge( self::$found ? [ self::$found ] : [], self::$listed ) as $intent ) {
				if ( is_object( $intent ) && ( $intent->id ?? '' ) === $m[1] ) {
					return self::expand( clone $intent, $expand );
				}
			}
			return (object) [ 'error' => (object) [ 'type' => 'invalid_request_error', 'code' => 'resource_missing' ] ];
		}
		if ( ! str_starts_with( (string) $api, 'payment_intents/search' ) ) {
			// List API (strongly consistent).
			if ( self::$search_fail || self::$list_fail ) {
				return new WP_Error( 'stripe_outage', 'List unavailable' );
			}
			return (object) [ 'data' => self::$listed, 'has_more' => false ];
		}
		++self::$searches;
		if ( self::$search_fail ) {
			return new WP_Error( 'stripe_outage', 'Search unavailable' );
		}
		return (object) [ 'data' => self::$found ? [ self::$found ] : [] ];
	}

	public static function request( $request, $api = 'charges', $method = 'POST' ) {
		$key           = (string) apply_filters( 'wc_stripe_idempotency_key', 'payment_intents' === $api ? 'random-uuid' : '', $request );
		self::$calls[] = [ (string) $api, (array) $request, $key ];
		if ( self::$on_request ) {
			call_user_func( self::$on_request, (string) $api );
		}

		if ( 'payment_intents' === $api ) {
			if ( self::$create_throw ) {
				throw new WC_Stripe_Exception( 'network error' );
			}
			if ( null !== self::$create_next ) {
				return self::$create_next;
			}
			if ( isset( self::$keys[ $key ] ) ) {
				return clone self::$intents[ self::$keys[ $key ] ]; // Idempotent replay.
			}
			$id                   = 'pi_stub_' . ( count( self::$intents ) + 1 );
			self::$intents[ $id ] = (object) [
				'id'            => $id,
				'status'        => 'requires_payment_method',
				'amount'        => (int) $request['amount'],
				'currency'      => (string) $request['currency'],
				'latest_charge' => null,
				'metadata'      => (object) (array) ( $request['metadata'] ?? [] ),
			];
			self::$keys[ $key ]   = $id;
			return clone self::$intents[ $id ];
		}

		if ( preg_match( '#^payment_intents/([^/]+)/cancel$#', (string) $api, $m ) ) {
			$intent = self::$intents[ $m[1] ] ?? null;
			if ( self::$cancel_fail ) {
				throw new WC_Stripe_Exception( 'network error' );
			}
			if ( ! $intent || ! in_array( $intent->status, [ 'requires_payment_method', 'requires_confirmation', 'requires_action' ], true ) ) {
				return (object) [ 'error' => (object) [ 'type' => 'invalid_request_error', 'code' => 'payment_intent_unexpected_state' ] ];
			}
			$intent->status = 'canceled';
			return clone $intent;
		}

		if ( preg_match( '#^payment_intents/([^/]+)/confirm$#', (string) $api, $m ) ) {
			$intent = self::$intents[ $m[1] ] ?? null;
			if ( self::$throw ) {
				throw new WC_Stripe_Exception( 'network error' );
			}
			if ( $intent && self::$throw_after_charge ) {
				self::charge_intent( $m[1] );
				throw new WC_Stripe_Exception( 'timeout after the charge' );
			}
			if ( $intent && 'succeeded' === $intent->status ) {
				return (object) [ 'error' => (object) [ 'type' => 'invalid_request_error', 'code' => 'payment_intent_unexpected_state', 'message' => 'Already succeeded.' ] ];
			}
			if ( null !== self::$next ) {
				if ( $intent && empty( self::$next->error ) && isset( self::$next->status ) ) {
					$intent->status = (string) self::$next->status;
					return clone $intent;
				}
				return self::$next;
			}
			return $intent ? clone self::charge_intent( $m[1] ) : (object) [ 'error' => (object) [ 'type' => 'invalid_request_error', 'code' => 'resource_missing' ] ];
		}

		return (object) [ 'error' => (object) [ 'type' => 'invalid_request_error', 'code' => 'unknown_endpoint' ] ];
	}
}
