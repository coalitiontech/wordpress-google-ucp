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
	 * Option key for JWK key pairs.
	 */
	public const KEYS_OPTION = 'cucp_jwk_keys';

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
	 * Ensure RSA/JWK keys are generated and persisted.
	 */
	public static function ensure_keys(): void {
		$keys = get_option( self::KEYS_OPTION, [] );
		if ( empty( $keys['private_key'] ) || empty( $keys['public_key'] ) ) {
			self::generate_and_save_keypair();
		}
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
	 * Generate an RSA 2048 keypair and store it.
	 *
	 * NOTE: RS256 is not what Google/UCP requires. The auth rework must switch to ES256
	 * (EC P-256) and reuse openssl_options().
	 *
	 * @return bool
	 */
	public static function generate_and_save_keypair(): bool {
		$config = self::openssl_options( [
			'digest_alg'       => 'sha256',
			'private_key_bits' => 2048,
			'private_key_type' => OPENSSL_KEYTYPE_RSA,
		] );

		$res = openssl_pkey_new( $config );
		if ( ! $res ) {
			return false;
		}

		openssl_pkey_export( $res, $private_key, null, self::openssl_options() );
		$key_details = openssl_pkey_get_details( $res );

		if ( empty( $private_key ) || empty( $key_details['key'] ) ) {
			return false;
		}

		$kid = 'cucp-' . substr( md5( $key_details['key'] ), 0, 12 );

		$keys_data = [
			'kid'         => $kid,
			'private_key' => $private_key,
			'public_key'  => $key_details['key'],
			'rsa_details' => [
				'n' => self::base64url_encode( $key_details['rsa']['n'] ),
				'e' => self::base64url_encode( $key_details['rsa']['e'] ),
			],
			'created_at'  => current_time( 'mysql' ),
		];

		update_option( self::KEYS_OPTION, $keys_data );
		return true;
	}

	/**
	 * Retrieve public JWKs array for discovery.
	 *
	 * @return array
	 */
	public function get_public_jwks(): array {
		self::ensure_keys();
		$keys = get_option( self::KEYS_OPTION, [] );

		if ( empty( $keys['kid'] ) || empty( $keys['rsa_details'] ) ) {
			return [];
		}

		return [
			'keys' => [
				[
					'kty' => 'RSA',
					'use' => 'sig',
					'alg' => 'RS256',
					'kid' => $keys['kid'],
					'n'   => $keys['rsa_details']['n'],
					'e'   => $keys['rsa_details']['e'],
				],
			],
		];
	}

	/**
	 * Sign payload using private RSA key (RS256).
	 *
	 * @param string $payload
	 * @return string Base64url-encoded signature or empty string on failure.
	 */
	public function sign_payload( string $payload ): string {
		self::ensure_keys();
		$keys = get_option( self::KEYS_OPTION, [] );

		if ( empty( $keys['private_key'] ) ) {
			return '';
		}

		$private_key = openssl_pkey_get_private( $keys['private_key'] );
		if ( ! $private_key ) {
			return '';
		}

		$signature = '';
		$success = openssl_sign( $payload, $signature, $private_key, OPENSSL_ALGO_SHA256 );

		if ( ! $success ) {
			return '';
		}

		return self::base64url_encode( $signature );
	}

	/**
	 * Retrieve active Key ID (kid).
	 *
	 * @return string
	 */
	public function get_kid(): string {
		self::ensure_keys();
		$keys = get_option( self::KEYS_OPTION, [] );
		return $keys['kid'] ?? 'cucp-default';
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
