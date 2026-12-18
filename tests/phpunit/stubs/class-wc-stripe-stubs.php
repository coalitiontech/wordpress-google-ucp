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
	/** @var array<int, array{0: string, 1: array, 2: string}> [ api, request, idempotency key ] */
	public static array $calls = [];
	/** @var object|null Next response of request() (default: a succeeded PaymentIntent). */
	public static $next = null;
	public static bool $throw = false;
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

	/** PaymentIntents by id (GET payment_intents/{id}); default: the one in $found or $listed. */
	public static array $by_id = [];

	public static function reset(): void {
		self::$calls       = [];
		self::$next        = null;
		self::$throw       = false;
		self::$found       = null;
		self::$search_fail = false;
		self::$searches    = 0;
		self::$listed                = [];
		self::$list_fail             = false;
		self::$paths                 = [];
		self::$by_id                 = [];
		WC_Stripe_Helper::$connected = false;
		WC_Stripe_Mode::$test        = true;
	}

	public static function retrieve( $api ) {
		self::$paths[] = (string) $api;
		if ( preg_match( '#^payment_intents/([^/?]+)$#', (string) $api, $m ) && 'search' !== $m[1] ) {
			// Retrieve by id (strongly consistent).
			if ( array_key_exists( $m[1], self::$by_id ) ) {
				return self::$by_id[ $m[1] ];
			}
			foreach ( array_merge( self::$found ? [ self::$found ] : [], self::$listed ) as $intent ) {
				if ( is_object( $intent ) && ( $intent->id ?? '' ) === $m[1] ) {
					return $intent;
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
		$key           = (string) apply_filters( 'wc_stripe_idempotency_key', 'random-uuid', $request );
		self::$calls[] = [ (string) $api, (array) $request, $key ];
		if ( self::$throw ) {
			throw new WC_Stripe_Exception( 'network error' );
		}
		return self::$next ?? (object) [
			'id'            => 'pi_stub_' . count( self::$calls ),
			'status'        => 'succeeded',
			'latest_charge' => 'ch_stub_' . count( self::$calls ),
		];
	}
}
