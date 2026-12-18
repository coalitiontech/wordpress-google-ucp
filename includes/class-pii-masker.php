<?php
/**
 * Masks personal data and secrets before anything is written to a log or shown in the admin.
 *
 * Applied to every Logger entry, to stored webhook payloads once they are no longer needed for
 * delivery, and to session payloads shown on the Diagnostics tab.
 *
 * @package Coalition\GoogleUCP
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * PII and secret masking.
 */
final class PiiMasker {

	public const REDACTED = '[redacted]';

	/**
	 * Keys whose values are personal data or secrets (compared lowercase, "-" as "_").
	 */
	private const SENSITIVE_KEYS = [
		'email',
		'billing_email',
		'receipt_email',
		'phone',
		'phone_number',
		'billing_phone',
		'shipping_phone',
		'first_name',
		'last_name',
		'full_name',
		'company',
		'street_address',
		'extended_address',
		'address_1',
		'address_2',
		'address_locality',
		'city',
		'postal_code',
		'postcode',
		'token',
		'credential',
		'api_key',
		'x_api_key',
		'x_goog_api_key',
		'authorization',
		'password',
		'secret',
		'secret_key',
		'publishable_key',
		'card',
		'ip',
		'ip_address',
		'customer_ip_address',
		'user_agent',
		'tracking_number',
		'order_key',
	];

	/**
	 * Mask an array recursively.
	 *
	 * @param array $data Data.
	 * @return array
	 */
	public static function mask_array( array $data ): array {
		$out = [];
		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && self::is_sensitive_key( $key ) && null !== $value && '' !== $value && [] !== $value ) {
				$out[ $key ] = is_string( $value ) && str_contains( $value, '@' ) ? self::mask_email( $value ) : self::REDACTED;
			} elseif ( is_array( $value ) ) {
				$out[ $key ] = self::mask_array( $value );
			} elseif ( is_object( $value ) ) {
				$decoded     = json_decode( (string) wp_json_encode( $value ), true );
				$out[ $key ] = is_array( $decoded ) ? self::mask_array( $decoded ) : self::REDACTED;
			} elseif ( is_string( $value ) ) {
				$out[ $key ] = self::mask_string( $value );
			} else {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Mask emails, card-like numbers and phone numbers inside free text.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function mask_string( string $text ): string {
		$text = (string) preg_replace_callback(
			'/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
			static fn( array $m ): string => self::mask_email( $m[0] ),
			$text
		);
		// Card numbers (13-19 digits, optional spaces/dashes, Luhn-valid).
		$text = (string) preg_replace_callback(
			'/\b(?:\d[ \-]?){12,18}\d\b/',
			static fn( array $m ): string => self::luhn( (string) preg_replace( '/\D/', '', $m[0] ) ) ? '[card]' : $m[0],
			$text
		);
		// Phone numbers: "+" or separators with 9-15 digits; ISO dates and times are left alone.
		return (string) preg_replace_callback(
			'/(?<![\w\-:])\+?\(?\d[\d \t().\-]{7,}\d(?![\w:])/',
			static function ( array $m ): string {
				$digits = strlen( (string) preg_replace( '/\D/', '', $m[0] ) );
				if ( $digits < 9 || $digits > 15 || preg_match( '/^\d{4}-\d{2}-\d{2}/', $m[0] ) ) {
					return $m[0];
				}
				// A bare digit run without "+" or separators is an id or amount, not a phone.
				if ( ! str_starts_with( $m[0], '+' ) && ! preg_match( '/[ \t().\-]/', $m[0] ) ) {
					return $m[0];
				}
				return '[phone]';
			},
			self::mask_keys( $text )
		);
	}

	/**
	 * Mask Stripe-style secret and publishable keys inside text.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function mask_keys( string $text ): string {
		// Stripe keys, and WooCommerce order keys (they open the guest order page).
		$text = (string) preg_replace( '/\b(sk|pk|rk)_(live|test)_[A-Za-z0-9]{8,}/', '$1_$2_[redacted]', $text );
		return (string) preg_replace( '/\bwc_order_[A-Za-z0-9]+/', 'wc_order_[redacted]', $text );
	}

	/**
	 * Mask a JSON document (returns JSON); non-JSON input is masked as text.
	 *
	 * @param string $json JSON.
	 * @return string
	 */
	public static function mask_json( string $json ): string {
		$decoded = json_decode( $json, true );
		if ( ! is_array( $decoded ) ) {
			return self::mask_string( $json );
		}
		return (string) wp_json_encode( self::mask_array( $decoded ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * "jane.doe@example.com" -> "j***@e***.com".
	 *
	 * @param string $email Email.
	 * @return string
	 */
	public static function mask_email( string $email ): string {
		$at = strrpos( $email, '@' );
		if ( false === $at ) {
			return self::REDACTED;
		}
		$domain = substr( $email, $at + 1 );
		$dot    = strrpos( $domain, '.' );
		$tld    = false !== $dot ? substr( $domain, $dot ) : '';
		return substr( $email, 0, 1 ) . '***@' . substr( $domain, 0, 1 ) . '***' . $tld;
	}

	/**
	 * Luhn checksum.
	 *
	 * @param string $digits Digits only.
	 * @return bool
	 */
	private static function luhn( string $digits ): bool {
		$sum = 0;
		$alt = false;
		for ( $i = strlen( $digits ) - 1; $i >= 0; $i-- ) {
			$n = (int) $digits[ $i ];
			if ( $alt ) {
				$n *= 2;
				if ( $n > 9 ) {
					$n -= 9;
				}
			}
			$sum += $n;
			$alt  = ! $alt;
		}
		return 0 === $sum % 10;
	}

	/**
	 * Is this key sensitive?
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	private static function is_sensitive_key( string $key ): bool {
		return in_array( str_replace( '-', '_', strtolower( $key ) ), self::SENSITIVE_KEYS, true );
	}
}
