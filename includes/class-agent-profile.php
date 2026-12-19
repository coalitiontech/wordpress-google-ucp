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
 * accepted unless "Require the UCP-Agent header" is chosen (General tab). Profile URLs must be
 * HTTPS on a trusted host in every environment.
 *
 * The same cached fetch supplies the platform's signing keys (`signing_keys[]`) to
 * SignatureVerifier (https://ucp.dev/2026-04-08/specification/signatures/).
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
	public const MAX_BYTES       = 65536;
	public const DEFAULT_HOSTS   = 'ucp.goog, *.ucp.goog, google.com, *.google.com, *.googleapis.com';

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

		$url = self::resolve( $header );
		if ( is_wp_error( $url ) ) {
			return $url;
		}

		$profile = self::fetch( $url );
		if ( is_wp_error( $profile ) ) {
			return $profile;
		}
		$version = $profile['version'];
		if ( '' === $version ) {
			return self::error( 'profile_malformed', __( 'The platform profile does not declare a valid ucp.version.', 'coalition-google-ucp' ), 422 );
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
	 * The profile URL of a UCP-Agent header, if it may be fetched: a valid HTTPS URL on a trusted
	 * host.
	 *
	 * @param string $header UCP-Agent header value.
	 * @return string|\WP_Error URL, or invalid_profile_url (400).
	 */
	public static function resolve( string $header ) {
		$url = self::profile_url( $header );
		if ( null === $url || ! self::url_allowed( $url ) ) {
			return self::error( 'invalid_profile_url', __( 'The UCP-Agent profile URL is not valid.', 'coalition-google-ucp' ), 400 );
		}
		if ( ! self::host_trusted( (string) wp_parse_url( $url, PHP_URL_HOST ) ) ) {
			return self::error( 'invalid_profile_url', __( 'The UCP-Agent profile URL is not on a host this business trusts.', 'coalition-google-ucp' ), 400 );
		}
		return $url;
	}

	/**
	 * HTTPS only, in every environment; no user info and no port other than 443.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function url_allowed( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) ) {
			return false;
		}
		return ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) && ( ! isset( $parts['port'] ) || 443 === (int) $parts['port'] );
	}

	/**
	 * Trusted platform hosts (setting agent_profile_hosts): exact names, or "*.example.com" for
	 * any subdomain.
	 *
	 * @return string[]
	 */
	public static function trusted_hosts(): array {
		$value = (string) Options::value( 'agent_profile_hosts' );
		/**
		 * Filter the hosts platform profiles may be fetched from.
		 *
		 * @param string[] $hosts Host patterns.
		 */
		return array_values( array_map( 'strval', (array) apply_filters( 'cucp_agent_profile_hosts', self::parse_hosts( $value ) ) ) );
	}

	/**
	 * Parse a comma or whitespace separated host list; invalid entries are dropped.
	 *
	 * @param string $value List.
	 * @return string[]
	 */
	public static function parse_hosts( string $value ): array {
		$hosts = [];
		foreach ( (array) preg_split( '/[\s,]+/', strtolower( $value ) ) as $host ) {
			$host = rtrim( trim( (string) $host ), '.' );
			if ( preg_match( '/^(\*\.)?([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/', $host ) ) {
				$hosts[] = $host;
			}
		}
		return array_values( array_unique( $hosts ) );
	}

	/**
	 * Whether a host is on the trusted list.
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	public static function host_trusted( string $host ): bool {
		$host = rtrim( strtolower( $host ), '.' );
		if ( '' === $host ) {
			return false;
		}
		foreach ( self::trusted_hosts() as $pattern ) {
			if ( str_starts_with( $pattern, '*.' ) ? str_ends_with( $host, substr( $pattern, 1 ) ) : $host === $pattern ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What this business uses from a platform profile, from the cache or a fresh fetch: its
	 * protocol version ('' when it declares none valid) and every key in its signing_keys[]
	 * (all of them are trusted, so key rotation never breaks verification). Cached for the
	 * profile's Cache-Control max-age, at least 60 s and at most 24 hours.
	 * https://developers.google.com/merchant/ucp/guides/overview/authentication
	 *
	 * @param string $url   Profile URL (from resolve()).
	 * @param bool   $fresh Bypass the cache (a key was not found or a signature did not verify).
	 * @return array{version: string, keys: array<int, array<string, string>>, fetched: int}|\WP_Error
	 */
	public static function fetch( string $url, bool $fresh = false ) {
		$key = self::CACHE_PREFIX . md5( $url );
		if ( ! $fresh ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) && isset( $cached['version'], $cached['keys'] ) ) {
				return $cached;
			}
		}

		// wp_safe_remote_get() refuses private, loopback and reserved addresses (also after DNS).
		$response = wp_safe_remote_get(
			$url,
			[
				'timeout'             => self::TIMEOUT_SECONDS,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BYTES,
				'headers'             => [ 'Accept' => 'application/json' ],
			]
		);
		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return self::error( 'profile_unreachable', __( 'Unable to fetch the platform profile.', 'coalition-google-ucp' ), 424 );
		}

		$profile = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $profile ) ) {
			return self::error( 'profile_malformed', __( 'The platform profile is not a JSON object.', 'coalition-google-ucp' ), 422 );
		}
		$version = isset( $profile['ucp']['version'] ) && is_string( $profile['ucp']['version'] ) ? $profile['ucp']['version'] : '';
		$data    = [
			'version' => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $version ) ? $version : '',
			'keys'    => self::signing_keys( $profile ),
			'fetched' => time(),
		];

		set_transient( $key, $data, self::ttl( (string) wp_remote_retrieve_header( $response, 'cache-control' ) ) );
		return $data;
	}

	/**
	 * The public keys of a profile: signing_keys[] (the canonical UCP field, read when keys are
	 * resolved through UCP-Agent), or the top-level JWK Set keys[] when a profile has no
	 * signing_keys[]. Entries without a kid or kty are dropped; only public members are kept.
	 * https://ucp.dev/2026-04-08/specification/overview/ (Profile Structure, Key Discovery)
	 *
	 * @param array $profile Decoded profile.
	 * @return array<int, array<string, string>>
	 */
	public static function signing_keys( array $profile ): array {
		$list = $profile['signing_keys'] ?? ( $profile['keys'] ?? [] );
		$keys = [];
		foreach ( is_array( $list ) ? $list : [] as $jwk ) {
			if ( ! is_array( $jwk ) || ! isset( $jwk['kid'], $jwk['kty'] ) || ! is_string( $jwk['kid'] ) || '' === $jwk['kid'] || ! is_string( $jwk['kty'] ) ) {
				continue;
			}
			$keys[] = array_map( 'strval', array_filter( array_intersect_key( $jwk, array_flip( [ 'kid', 'kty', 'crv', 'x', 'y', 'alg', 'use' ] ) ), 'is_string' ) );
		}
		return $keys;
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
