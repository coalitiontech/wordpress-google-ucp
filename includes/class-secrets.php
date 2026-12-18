<?php
/**
 * Secrets at rest: encryption, one-way hashes, and the security option.
 *
 * Key source: the CUCP_ENCRYPTION_KEY constant (wp-config.php) when defined, otherwise derived
 * from the WordPress salts (wp_salt), which also live in wp-config.php. A database dump alone is
 * therefore not enough to read the private signing key or to recover the API key.
 *
 * Changing CUCP_ENCRYPTION_KEY or the WordPress salts makes stored secrets unreadable. The
 * plugin detects this (key_changed()) so the admin can generate a new API key and signing key.
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

final class Secrets {

	/**
	 * Option holding security data (hashes, encrypted keys). Never autoloaded.
	 */
	public const OPTION = 'cucp_security';

	/**
	 * Minimum length of an API key kept in CUCP_API_KEY (review round 3).
	 */
	public const MIN_API_KEY_LENGTH = 32;

	private const CIPHER         = 'aes-256-gcm';
	private const VERSION_PREFIX = 'v1:';

	/**
	 * Read the security option.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_all(): array {
		$value = get_option( self::OPTION, [] );
		return is_array( $value ) ? $value : [];
	}

	/**
	 * Read one value from the security option.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	public static function get( string $key, $default = null ) {
		$all = self::get_all();
		return $all[ $key ] ?? $default;
	}

	/**
	 * Merge values into the security option (stored with autoload off).
	 *
	 * @param array<string, mixed> $values Values to set; null removes the key.
	 */
	public static function update( array $values ): void {
		$all = self::get_all();
		foreach ( $values as $key => $value ) {
			if ( null === $value ) {
				unset( $all[ $key ] );
			} else {
				$all[ $key ] = $value;
			}
		}
		$all['key_check'] = self::key_check();

		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, $all, '', false );
		} else {
			update_option( self::OPTION, $all, false );
		}
	}

	/**
	 * Whether a dedicated CUCP_ENCRYPTION_KEY constant is used (instead of the WordPress salts).
	 *
	 * @return bool
	 */
	public static function uses_dedicated_key(): bool {
		$value = defined( 'CUCP_ENCRYPTION_KEY' ) ? constant( 'CUCP_ENCRYPTION_KEY' ) : null;
		return is_string( $value ) && strlen( $value ) >= 32;
	}

	/**
	 * Derive a 32-byte key for a purpose.
	 *
	 * @param string $purpose Purpose label (enc, hmac, check).
	 * @return string Raw bytes.
	 */
	private static function derive_key( string $purpose ): string {
		$material = self::uses_dedicated_key() ? (string) CUCP_ENCRYPTION_KEY : wp_salt( 'secure_auth' );
		return hash_hmac( 'sha256', 'cucp|' . $purpose, $material, true );
	}

	/**
	 * Short fingerprint of the current key material (not secret on its own).
	 *
	 * @return string
	 */
	private static function key_check(): string {
		return substr( bin2hex( self::derive_key( 'check' ) ), 0, 16 );
	}

	/**
	 * True when secrets were stored with a key that no longer matches (salts or constant changed).
	 *
	 * @return bool
	 */
	public static function key_changed(): bool {
		$stored = self::get( 'key_check' );
		return is_string( $stored ) && '' !== $stored && ! hash_equals( $stored, self::key_check() );
	}

	/**
	 * Encrypt a string (AES-256-GCM).
	 *
	 * @param string $plaintext Secret.
	 * @return string Encoded ciphertext, or '' on failure.
	 */
	public static function encrypt( string $plaintext ): string {
		$iv  = random_bytes( 12 );
		$tag = '';
		$ct  = openssl_encrypt( $plaintext, self::CIPHER, self::derive_key( 'enc' ), OPENSSL_RAW_DATA, $iv, $tag );
		if ( false === $ct ) {
			return '';
		}
		return self::VERSION_PREFIX . base64_encode( $iv . $tag . $ct ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a string made by encrypt().
	 *
	 * @param string $encoded Encoded ciphertext.
	 * @return string|null Plaintext, or null when it cannot be decrypted (wrong key, tampered).
	 */
	public static function decrypt( string $encoded ): ?string {
		if ( ! str_starts_with( $encoded, self::VERSION_PREFIX ) ) {
			return null;
		}
		$raw = base64_decode( substr( $encoded, strlen( self::VERSION_PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return null;
		}
		$pt = openssl_decrypt( substr( $raw, 28 ), self::CIPHER, self::derive_key( 'enc' ), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return false === $pt ? null : $pt;
	}

	/**
	 * One-way keyed hash for secrets that only need to be verified (API keys).
	 *
	 * @param string $secret Secret.
	 * @return string Hex HMAC-SHA256.
	 */
	public static function hash( string $secret ): string {
		return hash_hmac( 'sha256', $secret, self::derive_key( 'hmac' ) );
	}

	/**
	 * Constant-time check of a candidate secret against a stored hash.
	 *
	 * @param string $candidate   Secret from the request.
	 * @param string $stored_hash Hash from hash().
	 * @return bool
	 */
	public static function verify( string $candidate, string $stored_hash ): bool {
		if ( '' === $candidate || '' === $stored_hash ) {
			return false;
		}
		return hash_equals( $stored_hash, self::hash( $candidate ) );
	}

	/**
	 * Generate a random secret (URL-safe, 256 bits).
	 *
	 * @return string
	 */
	public static function generate(): string {
		return Auth::base64url_encode( random_bytes( 32 ) );
	}

	// ---------------------------------------------------------------------------------------
	// API key (X-API-Key).
	// ---------------------------------------------------------------------------------------

	/**
	 * Whether the API key comes from the CUCP_API_KEY constant.
	 *
	 * @return bool
	 */
	public static function api_key_from_constant(): bool {
		$value = defined( 'CUCP_API_KEY' ) ? constant( 'CUCP_API_KEY' ) : null;
		return is_string( $value ) && '' !== $value;
	}

	/**
	 * Whether any API key is configured.
	 *
	 * @return bool
	 */
	public static function has_api_key(): bool {
		if ( self::api_key_from_constant() ) {
			return self::api_key_long_enough( (string) constant( 'CUCP_API_KEY' ) );
		}
		return '' !== (string) self::get( 'api_key_hash', '' );
	}

	/**
	 * Whether an API key is long enough to be used (CUCP_API_KEY; generated keys have 43
	 * characters). A shorter constant is refused: no key works until it is fixed (fail closed).
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public static function api_key_long_enough( string $key ): bool {
		return strlen( $key ) >= self::MIN_API_KEY_LENGTH;
	}

	/**
	 * Whether CUCP_API_KEY is defined but too short (refused).
	 *
	 * @return bool
	 */
	public static function api_key_constant_too_short(): bool {
		return self::api_key_from_constant() && ! self::api_key_long_enough( (string) constant( 'CUCP_API_KEY' ) );
	}

	/**
	 * Check an API key from a request.
	 *
	 * @param string $candidate Key from the X-API-Key header.
	 * @return bool
	 */
	public static function verify_api_key( string $candidate ): bool {
		if ( '' === $candidate ) {
			return false;
		}
		if ( self::api_key_from_constant() ) {
			// The constant governs; a too-short one matches nothing.
			return self::api_key_long_enough( (string) CUCP_API_KEY ) && hash_equals( (string) CUCP_API_KEY, $candidate );
		}
		return self::verify( $candidate, (string) self::get( 'api_key_hash', '' ) );
	}

	/**
	 * Store a new API key (hash + last 4 characters only).
	 *
	 * @param string $key Plain key. The caller shows it once; it is never stored.
	 */
	public static function set_api_key( string $key ): void {
		self::update(
			[
				'api_key_hash'    => self::hash( $key ),
				'api_key_last4'   => substr( $key, -4 ),
				'api_key_created' => gmdate( 'c' ),
			]
		);
	}

	/**
	 * Generate, store and return a new API key.
	 *
	 * @return string Plain key, to show once.
	 */
	public static function rotate_api_key(): string {
		$key = self::generate();
		self::set_api_key( $key );
		return $key;
	}

	/**
	 * One-time upgrade: move a plain-text API key out of cucp_settings into a hash.
	 *
	 * Keeps an already configured integration working.
	 */
	public static function maybe_migrate(): void {
		$settings = get_option( 'cucp_settings', [] );
		if ( ! is_array( $settings ) || ! array_key_exists( 'api_key', $settings ) ) {
			return;
		}

		$plain = (string) $settings['api_key'];
		if ( '' !== $plain && '' === (string) self::get( 'api_key_hash', '' ) ) {
			self::set_api_key( $plain );
		}

		unset( $settings['api_key'] );
		update_option( 'cucp_settings', $settings );
	}
}
