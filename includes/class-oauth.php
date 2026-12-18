<?php
/**
 * OAuth 2.0 client credentials for Google's UCP requests.
 *
 * Google's UCP authentication guide lists API keys or OAuth 2.0 bearer tokens ("recommended"):
 * Google requests an access token with the merchant's client id and secret (RFC 6749; HTTP Basic
 * or body credentials, form data or JSON), then sends "Authorization: Bearer <Access Token>" on
 * checkout calls. https://developers.google.com/merchant/ucp/guides/overview/authentication
 *
 * The token endpoint implements the client_credentials grant (RFC 6749 section 4.4). The client
 * secret is stored as a keyed hash (or kept in wp-config constants); access tokens are random,
 * stored only as keyed hashes, and expire. Rotating the client secret revokes every token.
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * OAuth 2.0 token endpoint and bearer-token checks.
 */
class OAuth {

	/**
	 * Access token table (without prefix).
	 */
	public const TABLE = 'cucp_oauth_tokens';

	/**
	 * REST route of the token endpoint (in the ucp/v1 namespace).
	 */
	public const ROUTE = '/oauth/token';

	/**
	 * Minimum length of a client secret kept in CUCP_OAUTH_CLIENT_SECRET.
	 */
	public const MIN_SECRET_LENGTH = 32;

	/**
	 * Token endpoint URL (give it to Google with the client id and secret).
	 *
	 * @return string
	 */
	public static function token_url(): string {
		return rest_url( RestApi::REST_NAMESPACE . self::ROUTE );
	}

	/**
	 * Access token lifetime in seconds (Security tab, 300 to 86400).
	 *
	 * @return int
	 */
	public static function lifetime(): int {
		return max( 300, min( DAY_IN_SECONDS, (int) Options::value( 'oauth_token_lifetime' ) ) );
	}

	/**
	 * Whether the client comes from the CUCP_OAUTH_CLIENT_ID / CUCP_OAUTH_CLIENT_SECRET constants.
	 *
	 * @return bool
	 */
	public static function client_from_constants(): bool {
		$id     = defined( 'CUCP_OAUTH_CLIENT_ID' ) ? constant( 'CUCP_OAUTH_CLIENT_ID' ) : null;
		$secret = defined( 'CUCP_OAUTH_CLIENT_SECRET' ) ? constant( 'CUCP_OAUTH_CLIENT_SECRET' ) : null;
		return is_string( $id ) && '' !== $id && is_string( $secret ) && strlen( $secret ) >= self::MIN_SECRET_LENGTH;
	}

	/**
	 * Whether constants are defined but unusable (secret too short or one of the two missing).
	 *
	 * @return bool
	 */
	public static function constants_invalid(): bool {
		return ( defined( 'CUCP_OAUTH_CLIENT_ID' ) || defined( 'CUCP_OAUTH_CLIENT_SECRET' ) ) && ! self::client_from_constants();
	}

	/**
	 * The client id ('' when no client is configured).
	 *
	 * @return string
	 */
	public static function client_id(): string {
		if ( self::client_from_constants() ) {
			return (string) constant( 'CUCP_OAUTH_CLIENT_ID' );
		}
		return '' !== (string) Secrets::get( 'oauth_client_secret_hash', '' ) ? (string) Secrets::get( 'oauth_client_id', '' ) : '';
	}

	/**
	 * Whether an OAuth client is configured.
	 *
	 * @return bool
	 */
	public static function is_configured(): bool {
		return '' !== self::client_id();
	}

	/**
	 * Check client credentials (constant time).
	 *
	 * @param string $id     Client id.
	 * @param string $secret Client secret.
	 * @return bool
	 */
	public static function verify_client( string $id, string $secret ): bool {
		$expected = self::client_id();
		if ( '' === $expected || '' === $id || '' === $secret || ! hash_equals( $expected, $id ) ) {
			return false;
		}
		if ( self::client_from_constants() ) {
			return hash_equals( (string) constant( 'CUCP_OAUTH_CLIENT_SECRET' ), $secret );
		}
		return Secrets::verify( $secret, (string) Secrets::get( 'oauth_client_secret_hash', '' ) );
	}

	/**
	 * Create a new client id and secret (the secret is returned once and stored as a hash only).
	 * Every access token issued before is revoked.
	 *
	 * @return array{client_id: string, client_secret: string}
	 */
	public static function rotate_client(): array {
		$id     = (string) Secrets::get( 'oauth_client_id', '' );
		$id     = '' !== $id ? $id : 'cucp-' . bin2hex( random_bytes( 12 ) );
		$secret = Secrets::generate();
		Secrets::update(
			[
				'oauth_client_id'          => $id,
				'oauth_client_secret_hash' => Secrets::hash( $secret ),
				'oauth_client_last4'       => substr( $secret, -4 ),
				'oauth_client_created'     => gmdate( 'c' ),
			]
		);
		self::revoke_all();
		return [
			'client_id'     => $id,
			'client_secret' => $secret,
		];
	}

	/**
	 * Remove the stored client and revoke its tokens.
	 */
	public static function remove_client(): void {
		Secrets::update(
			[
				'oauth_client_id'          => '',
				'oauth_client_secret_hash' => '',
				'oauth_client_last4'       => '',
				'oauth_client_created'     => '',
			]
		);
		self::revoke_all();
	}

	/**
	 * Issue an access token for the client.
	 *
	 * @param string $client_id Client id.
	 * @return array{access_token: string, expires_in: int}|null Null when it could not be stored.
	 */
	public static function issue_token( string $client_id ): ?array {
		global $wpdb;
		$token    = Secrets::generate();
		$lifetime = self::lifetime();
		$stored   = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->prefix . self::TABLE,
			[
				'token_hash' => Secrets::hash( 'oauth:' . $token ),
				'client_id'  => $client_id,
				'expires_at' => gmdate( 'Y-m-d H:i:s', time() + $lifetime ),
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			]
		);
		if ( 1 !== $stored ) {
			return null;
		}
		return [
			'access_token' => $token,
			'expires_in'   => $lifetime,
		];
	}

	/**
	 * Whether a bearer token is a live access token of the current client.
	 *
	 * @param string $token Access token.
	 * @return bool
	 */
	public static function verify_token( string $token ): bool {
		global $wpdb;
		$client = self::client_id();
		if ( '' === $token || '' === $client || strlen( $token ) > 200 ) {
			return false;
		}
		$table = $wpdb->prefix . self::TABLE;
		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT client_id FROM {$table} WHERE token_hash = %s AND expires_at > %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Secrets::hash( 'oauth:' . $token ),
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		return is_string( $found ) && hash_equals( $client, $found );
	}

	/**
	 * Revoke every access token.
	 */
	public static function revoke_all(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}" . self::TABLE ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Delete expired access tokens (retention job).
	 *
	 * @return int Rows deleted.
	 */
	public static function cleanup(): int {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE;
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires_at <= %s", gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * The bearer token of a request ('' if none).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string
	 */
	public static function bearer_token( \WP_REST_Request $request ): string {
		$header = trim( (string) $request->get_header( 'authorization' ) );
		return preg_match( '/^Bearer\s+([A-Za-z0-9\-._~+\/]+=*)$/i', $header, $m ) ? $m[1] : '';
	}

	/**
	 * POST /oauth/token: client_credentials grant (RFC 6749 section 4.4). Client credentials in
	 * an HTTP Basic header or in the body; body as form data or JSON.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function token_endpoint( \WP_REST_Request $request ) {
		$problem = Environment::problem();
		if ( null !== $problem ) {
			return $problem;
		}
		$params = $request->get_json_params();
		$params = is_array( $params ) && [] !== $params ? $params : (array) $request->get_body_params();

		[ $id, $secret, $basic ] = self::client_credentials( $request, $params );
		if ( null === $id ) {
			return self::error( 'invalid_request', __( 'Send the client credentials in one way only: an HTTP Basic header or the request body.', 'coalition-google-ucp' ), 400 );
		}
		if ( ! self::is_configured() || ! self::verify_client( $id, (string) $secret ) ) {
			self::log( 'warning', 'OAuth token request with invalid client credentials', [ 'basic' => $basic ] );
			$response = self::error( 'invalid_client', __( 'Client authentication failed.', 'coalition-google-ucp' ), 401 );
			$response->header( 'WWW-Authenticate', 'Basic realm="ucp"' );
			return $response;
		}
		$grant = (string) ( $params['grant_type'] ?? '' );
		if ( '' === $grant ) {
			return self::error( 'invalid_request', __( 'grant_type is required.', 'coalition-google-ucp' ), 400 );
		}
		if ( 'client_credentials' !== $grant ) {
			return self::error( 'unsupported_grant_type', __( 'Only the client_credentials grant is supported.', 'coalition-google-ucp' ), 400 );
		}
		$token = self::issue_token( $id );
		if ( null === $token ) {
			return self::error( 'server_error', __( 'The access token could not be stored.', 'coalition-google-ucp' ), 500 );
		}
		self::log( 'info', 'OAuth access token issued', [ 'expires_in' => $token['expires_in'] ] );
		return self::no_store(
			new \WP_REST_Response(
				[
					'access_token' => $token['access_token'],
					'token_type'   => 'Bearer',
					'expires_in'   => $token['expires_in'],
				],
				200
			)
		);
	}

	/**
	 * Client id and secret from the Basic header or the body.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param array            $params  Body parameters.
	 * @return array{0: string|null, 1: string|null, 2: bool} id (null = both methods used), secret, Basic used.
	 */
	private static function client_credentials( \WP_REST_Request $request, array $params ): array {
		$header  = trim( (string) $request->get_header( 'authorization' ) );
		$in_body = isset( $params['client_id'] ) || isset( $params['client_secret'] );
		if ( preg_match( '/^Basic\s+([A-Za-z0-9+\/=]+)$/i', $header, $m ) ) {
			if ( $in_body ) {
				return [ null, null, true ];
			}
			$decoded = base64_decode( $m[1], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$parts   = is_string( $decoded ) ? explode( ':', $decoded, 2 ) : [];
			// RFC 6749 section 2.3.1: id and secret are form-encoded before Basic encoding.
			return [ urldecode( (string) ( $parts[0] ?? '' ) ), urldecode( (string) ( $parts[1] ?? '' ) ), true ];
		}
		return [ is_scalar( $params['client_id'] ?? null ) ? (string) $params['client_id'] : '', is_scalar( $params['client_secret'] ?? null ) ? (string) $params['client_secret'] : '', false ];
	}

	/**
	 * RFC 6749 section 5.2 error response.
	 *
	 * @param string $error       Error code.
	 * @param string $description Description.
	 * @param int    $status      HTTP status.
	 * @return \WP_REST_Response
	 */
	private static function error( string $error, string $description, int $status ): \WP_REST_Response {
		return self::no_store(
			new \WP_REST_Response(
				[
					'error'             => $error,
					'error_description' => $description,
				],
				$status
			)
		);
	}

	/**
	 * Token responses must not be cached (RFC 6749 section 5.1).
	 *
	 * @param \WP_REST_Response $response Response.
	 * @return \WP_REST_Response
	 */
	private static function no_store( \WP_REST_Response $response ): \WP_REST_Response {
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	/**
	 * WordPress tries HTTP Basic credentials as an application password on every REST request and
	 * rejects the request when they are not a WordPress user. Basic on the token endpoint carries
	 * the OAuth client instead: ignore that application-password error there only.
	 *
	 * @param \WP_Error|null|true $errors Authentication result so far.
	 * @return \WP_Error|null|true
	 */
	public static function allow_client_basic_auth( $errors ) {
		if ( ! is_wp_error( $errors ) || ! self::is_token_request() ) {
			return $errors;
		}
		$app_password_codes = [ 'invalid_username', 'incorrect_password', 'invalid_email', 'application_passwords_disabled', 'application_passwords_disabled_for_user', 'empty_username', 'empty_password' ];
		return in_array( $errors->get_error_code(), $app_password_codes, true ) ? null : $errors;
	}

	/**
	 * Whether the current HTTP request is for the token endpoint.
	 *
	 * @return bool
	 */
	private static function is_token_request(): bool {
		$route = RestApi::REST_NAMESPACE . self::ROUTE;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
		$rest_route = isset( $_GET['rest_route'] ) ? (string) wp_unslash( $_GET['rest_route'] ) : '';
		$uri        = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		return untrailingslashit( $rest_route ) === '/' . $route || str_ends_with( untrailingslashit( $path ), '/' . rest_get_url_prefix() . '/' . $route );
	}

	/**
	 * Log through the plugin logger (never tokens or secrets).
	 *
	 * @param string $level   Level.
	 * @param string $message Message.
	 * @param array  $context Context.
	 */
	private static function log( string $level, string $message, array $context ): void {
		$logger = Plugin::instance()->logger;
		if ( $logger ) {
			$logger->log( $level, $message, $context );
		}
	}
}
