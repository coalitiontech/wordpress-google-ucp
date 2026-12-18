<?php
/**
 * Money helpers: UCP amounts are integers in ISO 4217 minor units (e.g. 2500 = 25.00 USD).
 *
 * The exponent comes from ISO 4217, not from the store's display decimals setting, so a store
 * that shows whole dollars still sends cents.
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

final class Money {

	/**
	 * ISO 4217 currencies whose minor unit is not 2.
	 */
	private const EXPONENTS = [
		'BIF' => 0,
		'CLP' => 0,
		'DJF' => 0,
		'GNF' => 0,
		'ISK' => 0,
		'JPY' => 0,
		'KMF' => 0,
		'KRW' => 0,
		'PYG' => 0,
		'RWF' => 0,
		'UGX' => 0,
		'UYI' => 0,
		'VND' => 0,
		'VUV' => 0,
		'XAF' => 0,
		'XOF' => 0,
		'XPF' => 0,
		'BHD' => 3,
		'IQD' => 3,
		'JOD' => 3,
		'KWD' => 3,
		'LYD' => 3,
		'OMR' => 3,
		'TND' => 3,
	];

	/**
	 * Minor-unit exponent for a currency.
	 *
	 * @param string|null $currency ISO 4217 code; defaults to the store currency.
	 * @return int
	 */
	public static function exponent( ?string $currency = null ): int {
		$currency = strtoupper( $currency ?? get_woocommerce_currency() );
		return self::EXPONENTS[ $currency ] ?? 2;
	}

	/**
	 * Major units (e.g. 25.00) to integer minor units (2500).
	 *
	 * @param float       $amount   Amount in major units.
	 * @param string|null $currency ISO 4217 code.
	 * @return int
	 */
	public static function to_minor( float $amount, ?string $currency = null ): int {
		return (int) round( $amount * ( 10 ** self::exponent( $currency ) ) );
	}

	/**
	 * Integer minor units to major units.
	 *
	 * @param int         $amount   Amount in minor units.
	 * @param string|null $currency ISO 4217 code.
	 * @return float
	 */
	public static function from_minor( int $amount, ?string $currency = null ): float {
		return $amount / ( 10 ** self::exponent( $currency ) );
	}
}
