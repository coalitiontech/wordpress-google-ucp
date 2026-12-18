<?php
/**
 * Version negotiation: the platform's profile (UCP-Agent header) is fetched and its protocol
 * version checked on every request.
 *
 * Spec (https://ucp.dev/2026-04-08/specification/overview/, Negotiation / Request-Time Validation):
 *  - Platforms send `UCP-Agent: profile="https://..."` (RFC 8941 dictionary).
 *  - Businesses fetch and validate the profile unless cached (TTL floor 60 s), do not follow
 *    redirects, and accept HTTPS only.
 *  - The platform's `ucp.version` must equal the business version or be in its supported
 *    versions, otherwise 422 `version_unsupported`.
 *  - Unfetchable profile: 424 `profile_unreachable`; bad URL: 400 `invalid_profile_url`;
 *    malformed profile: 422 `profile_malformed`.
 * Google's docs do not say which UCP-Agent value Google sends, so a request without the header is
 * accepted unless "Require the UCP-Agent header" is chosen (General tab). Plain HTTP and local
 * profile URLs are accepted in the Sandbox environment only (local testing).
 *
 * @package Coalition\GoogleUCP
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Fetches, caches and checks platform profiles.
 */
final class AgentProfile {

	public const CACHE_PREFIX    = 'cucp_agent_profile_';
	public const MIN_TTL         = 60;
	public const DEFAULT_TTL     = 300;
	public const TIMEOUT_SECONDS = 5;

	/**
	 * Check the request's platform profile.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function validate( \WP_REST_Request $request ) {
		$mode = (string) Options::value( 'agent_profile_check' );
		if ( 'off' === $mode ) {
			return true;
		}

		$header = trim( (string) $request->get_header( 'ucp_agent' ) );
		if ( '' === $header ) {
			return 'required' === $mode
				? self::error( 'invalid_profile_url', __( 'The UCP-Agent header with the platform profile URL is required.', 'coalition-google-ucp' ), 400 )
				: true;
		}

		$url = self::profile_url( $header );
		if ( null === $url || ! self::url_allowed( $url ) ) {
			return self::error( 'invalid_profile_url', __( 'The UCP-Agent profile URL is not valid.', 'coalition-google-ucp' ), 400 );
		}

		$version = self::platform_version( $url );
		if ( is_wp_error( $version ) ) {
			return $version;
		}

		$supported = self::supported_versions();
		if ( ! in_array( $version, $supported, true ) ) {
			return self::error(
				'version_unsupported',
				/* translators: 1: platform version, 2: supported versions. */
				sprintf( __( 'Protocol version %1$s is not supported. This business supports versions %2$s.', 'coalition-google-ucp' ), $version, implode( ', ', $supported ) ),
				422
			);
		}
		return true;
	}

	/**
	 * Protocol versions this business accepts.
	 *
	 * @return string[]
	 */
	public static function supported_versions(): array {
		/**
		 * Filter the UCP versions accepted from platforms.
		 *
		 * @param string[] $versions Versions (YYYY-MM-DD).
		 */
		return array_values( array_map( 'strval', (array) apply_filters( 'cucp_supported_versions', [ Discovery::UCP_VERSION ] ) ) );
	}

	/**
	 * The `profile` member of the UCP-Agent dictionary (RFC 8941 sf-string), or null.
	 *
	 * @param string $header Header value.
	 * @return string|null
	 */
	public static function profile_url( string $header ): ?string {
		if ( ! preg_match( '/(?:^|,)\s*profile\s*=\s*"((?:[^"\\\\]|\\\\.)*)"/', $header, $m ) ) {
			return null;
		}
		$url = stripcslashes( $m[1] );
		return '' === $url ? null : $url;
	}

	/**
	 * HTTPS only, except in Sandbox (local testing).
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function url_allowed( string $url ): bool {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' === $host ) {
			return false;
		}
		return 'https' === $scheme || ( self::is_sandbox() && 'http' === $scheme );
	}

	/**
	 * Whether the store runs in the Sandbox environment.
	 *
	 * @return bool
	 */
	private static function is_sandbox(): bool {
		return 'production' !== Options::value( 'environment' );
	}

	/**
	 * The platform's protocol version, from the cache or a fresh fetch.
	 *
	 * @param string $url Profile URL.
	 * @return string|\WP_Error
	 */
	private static function platform_version( string $url ) {
		$key    = self::CACHE_PREFIX . md5( $url );
		$cached = get_transient( $key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		$args     = [
			'timeout'     => self::TIMEOUT_SECONDS,
			'redirection' => 0,
			'headers'     => [ 'Accept' => 'application/json' ],
		];
		$response = self::is_sandbox() ? wp_remote_get( $url, $args ) : wp_safe_remote_get( $url, $args );
		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return self::error( 'profile_unreachable', __( 'Unable to fetch the platform profile.', 'coalition-google-ucp' ), 424 );
		}

		$profile = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$version = is_array( $profile ) && isset( $profile['ucp']['version'] ) && is_string( $profile['ucp']['version'] ) ? $profile['ucp']['version'] : '';
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $version ) ) {
			return self::error( 'profile_malformed', __( 'The platform profile does not declare a valid ucp.version.', 'coalition-google-ucp' ), 422 );
		}

		set_transient( $key, $version, self::ttl( (string) wp_remote_retrieve_header( $response, 'cache-control' ) ) );
		return $version;
	}

	/**
	 * Cache lifetime: max-age from Cache-Control, at least 60 s (spec floor), at most a day.
	 *
	 * @param string $cache_control Cache-Control header.
	 * @return int
	 */
	public static function ttl( string $cache_control ): int {
		$seconds = preg_match( '/max-age\s*=\s*(\d+)/i', $cache_control, $m ) ? (int) $m[1] : self::DEFAULT_TTL;
		return max( self::MIN_TTL, min( DAY_IN_SECONDS, $seconds ) );
	}

	/**
	 * Protocol error with a status code.
	 *
	 * @param string $code    UCP code.
	 * @param string $content Message.
	 * @param int    $status  HTTP status.
	 * @return \WP_Error
	 */
	private static function error( string $code, string $content, int $status ): \WP_Error {
		return new \WP_Error( $code, $content, [ 'status' => $status ] );
	}
}
