<?php
/**
 * Authentication, Security, and Cryptographic Key Management (JWK).
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

class Auth {

	/**
	 * Signing keys (EC P-256 / ES256). Private keys encrypted with Secrets. Never autoloaded.
	 */
	public const SIGNING_KEYS_OPTION = 'cucp_signing_keys';

	/**
	 * Legacy RSA key option (removed on upgrade).
	 */
	public const LEGACY_KEYS_OPTION = 'cucp_jwk_keys';

	/**
	 * Days a retired key stays published after rotation (UCP: at least 7).
	 */
	public const ROTATION_OVERLAP_DAYS = 7;

	/**
	 * Verify if HTTPS is enforced according to environment.
	 *
	 * @return bool
	 */
	public function is_https_compliant(): bool {
		$settings = get_option( 'cucp_settings', [] );
		$is_production = isset( $settings['environment'] ) && 'production' === $settings['environment'];

		if ( $is_production && ! is_ssl() ) {
			return false;
		}

		return true;
	}

	/**
	 * Authenticate a UCP REST request (permission_callback).
	 *
	 * Google's API-key method: the platform sends the shared secret in the X-API-Key header.
	 * The key is compared in constant time against a stored hash (Secrets). The old
	 * "Authorization: Bearer <api key>" form is no longer accepted.
	 * https://developers.google.com/merchant/ucp/guides/overview/authentication
	 *
	 * Deferred (post-launch, see docs/ucp-status.md): OAuth 2.0 bearer tokens, RFC 9421 request
	 * signatures, failed-auth rate limiting.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function validate_rest_request( \WP_REST_Request $request ) {
		// Enforce HTTPS in production.
		if ( ! $this->is_https_compliant() ) {
			return new \WP_Error(
				'cucp_ssl_required',
				__( 'HTTPS is strictly required for UCP endpoints in production mode.', 'coalition-google-ucp' ),
				[ 'status' => 403 ]
			);
		}

		if ( ! Secrets::has_api_key() ) {
			// Fail closed: with no key configured nobody can call the endpoints.
			return new \WP_Error(
				'cucp_unauthorized',
				__( 'UCP API key is not configured on this store.', 'coalition-google-ucp' ),
				[ 'status' => 401 ]
			);
		}

		$api_key = trim( (string) $request->get_header( 'x_api_key' ) );
		if ( '' === $api_key ) {
			return new \WP_Error(
				'cucp_unauthorized',
				__( 'Missing X-API-Key header.', 'coalition-google-ucp' ),
				[ 'status' => 401 ]
			);
		}

		if ( ! Secrets::verify_api_key( $api_key ) ) {
			return new \WP_Error(
				'cucp_unauthorized',
				__( 'Invalid API key.', 'coalition-google-ucp' ),
				[ 'status' => 401 ]
			);
		}

		return true;
	}

	/**
	 * Make sure an active, usable ES256 signing key exists.
	 *
	 * Also removes the legacy RSA key, and replaces the active key when its private part can no
	 * longer be decrypted (encryption key or WordPress salts changed).
	 */
	public static function ensure_keys(): void {
		if ( false !== get_option( self::LEGACY_KEYS_OPTION ) ) {
			delete_option( self::LEGACY_KEYS_OPTION );
		}

		$store  = self::get_key_store();
		$active = $store['active'] ?? '';
		if ( '' !== $active && null !== self::get_private_pem( $active ) ) {
			return;
		}

		if ( '' !== $active ) {
			// Unusable key: unpublish it at once (nothing can be signed with it any more).
			unset( $store['keys'][ $active ] );
			$store['active'] = '';
			self::save_key_store( $store );
		}

		self::generate_and_save_keypair();
	}

	/**
	 * Add the OpenSSL config file to an options array, if one is configured.
	 *
	 * Some Windows PHP builds (XAMPP/WAMP CLI) cannot find openssl.cnf, so openssl_pkey_new()
	 * fails. Define CUCP_OPENSSL_CONFIG (in wp-config.php, or the test bootstrap) with the
	 * full path to openssl.cnf to fix that. Nothing changes when the constant is not defined.
	 *
	 * @param array $options openssl_* options.
	 * @return array
	 */
	public static function openssl_options( array $options = [] ): array {
		if ( defined( 'CUCP_OPENSSL_CONFIG' ) && is_string( CUCP_OPENSSL_CONFIG ) && is_readable( CUCP_OPENSSL_CONFIG ) ) {
			$options['config'] = CUCP_OPENSSL_CONFIG;
		}
		return $options;
	}

	/**
	 * Generate a new EC P-256 (ES256) key pair and make it the active signing key.
	 *
	 * The previous active key is retired: it stays published for ROTATION_OVERLAP_DAYS so
	 * platforms can still verify recent signatures, then it is removed.
	 * https://ucp.dev/2026-04-08/specification/signatures/
	 *
	 * @return bool
	 */
	public static function generate_and_save_keypair(): bool {
		$res = openssl_pkey_new(
			self::openssl_options(
				[
					'private_key_type' => OPENSSL_KEYTYPE_EC,
					'curve_name'       => 'prime256v1',
				]
			)
		);
		if ( ! $res ) {
			return false;
		}

		$private_pem = '';
		openssl_pkey_export( $res, $private_pem, null, self::openssl_options() );
		$details = openssl_pkey_get_details( $res );
		if ( '' === $private_pem || empty( $details['ec']['x'] ) || empty( $details['ec']['y'] ) ) {
			return false;
		}

		$x   = self::base64url_encode( str_pad( $details['ec']['x'], 32, "\0", STR_PAD_LEFT ) );
		$y   = self::base64url_encode( str_pad( $details['ec']['y'], 32, "\0", STR_PAD_LEFT ) );
		$kid = self::jwk_thumbprint( $x, $y );

		$encrypted = Secrets::encrypt( $private_pem );
		if ( '' === $encrypted ) {
			return false;
		}

		$store = self::get_key_store();
		$now   = time();
		if ( ! empty( $store['active'] ) && isset( $store['keys'][ $store['active'] ] ) ) {
			$store['keys'][ $store['active'] ]['retired_at'] = $now;
		}

		$store['keys'][ $kid ] = [
			'private'    => $encrypted,
			'jwk'        => [
				'kid' => $kid,
				'kty' => 'EC',
				'crv' => 'P-256',
				'x'   => $x,
				'y'   => $y,
				'use' => 'sig',
				'alg' => 'ES256',
			],
			'created_at' => $now,
			'retired_at' => null,
		];
		$store['active'] = $kid;

		self::save_key_store( self::prune_retired( $store ) );
		return true;
	}

	/**
	 * Public JWKs to publish in the profile's signing_keys[]: the active key plus retired keys
	 * still inside the overlap window. Never contains private material.
	 *
	 * @return array<int, array<string, string>>
	 */
	public function get_public_jwks(): array {
		self::ensure_keys();
		$store = self::prune_retired( self::get_key_store() );

		$jwks = [];
		foreach ( $store['keys'] ?? [] as $key ) {
			if ( ! empty( $key['jwk'] ) ) {
				$jwks[] = $key['jwk'];
			}
		}
		return $jwks;
	}

	/**
	 * Sign data with the active key (ES256). Returns the raw r||s signature (64 bytes) encoded
	 * base64url, as RFC 9421 / UCP require (not ASN.1 DER).
	 *
	 * @param string $payload Data to sign (e.g. an RFC 9421 signature base).
	 * @return string Base64url signature, or '' on failure.
	 */
	public function sign_payload( string $payload ): string {
		$raw = $this->sign_raw( $payload );
		return '' === $raw ? '' : self::base64url_encode( $raw );
	}

	/**
	 * Sign data with the active key (ES256), raw r||s bytes.
	 *
	 * @param string $payload Data to sign.
	 * @return string 64 raw bytes, or '' on failure.
	 */
	public function sign_raw( string $payload ): string {
		self::ensure_keys();
		$pem = self::get_private_pem( (string) ( self::get_key_store()['active'] ?? '' ) );
		if ( null === $pem ) {
			return '';
		}

		$private_key = openssl_pkey_get_private( $pem );
		if ( ! $private_key ) {
			return '';
		}

		$der = '';
		if ( ! openssl_sign( $payload, $der, $private_key, OPENSSL_ALGO_SHA256 ) ) {
			return '';
		}

		return self::ecdsa_der_to_raw( $der );
	}

	/**
	 * Active key ID (kid).
	 *
	 * @return string
	 */
	public function get_kid(): string {
		self::ensure_keys();
		return (string) ( self::get_key_store()['active'] ?? '' );
	}

	/**
	 * Active key metadata for the admin (no private material).
	 *
	 * @return array{kid: string, created_at: int}|null
	 */
	public static function get_active_key_info(): ?array {
		$store  = self::get_key_store();
		$active = (string) ( $store['active'] ?? '' );
		if ( '' === $active || empty( $store['keys'][ $active ] ) ) {
			return null;
		}
		return [
			'kid'        => $active,
			'created_at' => (int) $store['keys'][ $active ]['created_at'],
		];
	}

	/**
	 * Key store from the option.
	 *
	 * @return array{active?: string, keys?: array<string, array>}
	 */
	private static function get_key_store(): array {
		$store = get_option( self::SIGNING_KEYS_OPTION, [] );
		return is_array( $store ) ? $store : [];
	}

	/**
	 * Save the key store (autoload off).
	 *
	 * @param array $store Key store.
	 */
	private static function save_key_store( array $store ): void {
		if ( false === get_option( self::SIGNING_KEYS_OPTION ) ) {
			add_option( self::SIGNING_KEYS_OPTION, $store, '', false );
		} else {
			update_option( self::SIGNING_KEYS_OPTION, $store, false );
		}
	}

	/**
	 * Drop retired keys older than the overlap window.
	 *
	 * @param array $store Key store.
	 * @return array
	 */
	private static function prune_retired( array $store ): array {
		$cutoff = time() - ( self::ROTATION_OVERLAP_DAYS * DAY_IN_SECONDS );
		foreach ( $store['keys'] ?? [] as $kid => $key ) {
			if ( ! empty( $key['retired_at'] ) && (int) $key['retired_at'] < $cutoff ) {
				unset( $store['keys'][ $kid ] );
			}
		}
		return $store;
	}

	/**
	 * Decrypted private key PEM for a kid.
	 *
	 * @param string $kid Key ID.
	 * @return string|null
	 */
	private static function get_private_pem( string $kid ): ?string {
		$store = self::get_key_store();
		if ( '' === $kid || empty( $store['keys'][ $kid ]['private'] ) ) {
			return null;
		}
		return Secrets::decrypt( (string) $store['keys'][ $kid ]['private'] );
	}

	/**
	 * RFC 7638 JWK thumbprint (SHA-256, base64url) of an EC P-256 public key.
	 *
	 * @param string $x Base64url x coordinate.
	 * @param string $y Base64url y coordinate.
	 * @return string
	 */
	public static function jwk_thumbprint( string $x, string $y ): string {
		$canonical = '{"crv":"P-256","kty":"EC","x":"' . $x . '","y":"' . $y . '"}';
		return self::base64url_encode( hash( 'sha256', $canonical, true ) );
	}

	/**
	 * Convert an ASN.1 DER ECDSA signature (OpenSSL output) to raw r||s, 32 bytes each.
	 *
	 * @param string $der DER signature: SEQUENCE { INTEGER r, INTEGER s }.
	 * @return string 64 bytes, or '' if the input is malformed.
	 */
	public static function ecdsa_der_to_raw( string $der ): string {
		$offset = 0;
		if ( strlen( $der ) < 8 || "\x30" !== $der[ $offset++ ] ) {
			return '';
		}
		$seq_len = ord( $der[ $offset++ ] );
		if ( $seq_len & 0x80 ) {
			$offset += $seq_len & 0x7f; // Long form (not expected for P-256).
		}

		$parts = [];
		for ( $i = 0; $i < 2; $i++ ) {
			if ( ! isset( $der[ $offset + 1 ] ) || "\x02" !== $der[ $offset++ ] ) {
				return '';
			}
			$len = ord( $der[ $offset++ ] );
			$int = substr( $der, $offset, $len );
			$offset += $len;
			$int     = ltrim( $int, "\0" );
			if ( strlen( $int ) > 32 ) {
				return '';
			}
			$parts[] = str_pad( $int, 32, "\0", STR_PAD_LEFT );
		}

		return $parts[0] . $parts[1];
	}

	/**
	 * Attach legal links (Privacy Policy and Terms of Service) to session payload.
	 *
	 * @param array $payload
	 * @return array
	 */
	public function attach_legal_links( array $payload ): array {
		$settings = get_option( 'cucp_settings', [] );

		$privacy_url = ! empty( $settings['privacy_policy_url'] ) ? $settings['privacy_policy_url'] : get_privacy_policy_url();
		$terms_url   = ! empty( $settings['terms_of_service_url'] ) ? $settings['terms_of_service_url'] : wc_get_page_permalink( 'terms' );

		$payload['legal'] = [
			'privacy_policy_url'   => esc_url_raw( $privacy_url ),
			'terms_of_service_url' => esc_url_raw( $terms_url ),
		];

		return $payload;
	}

	/**
	 * Base64URL encoder without padding.
	 *
	 * @param string $data
	 * @return string
	 */
	public static function base64url_encode( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}
}
