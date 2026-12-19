<?php
/**
 * Verification of signed requests from the platform (RFC 9421 HTTP Message Signatures).
 *
 * Optional (Security tab, "Request signature verification"): off, verify when present, or
 * required. It works together with the API key / OAuth check: a request must pass both.
 *
 * Spec:
 *  - https://ucp.dev/2026-04-08/specification/signatures/ (REST Request Verification, Error
 *    Handling) and https://ucp.dev/2026-04-08/specification/overview/ (Identity Resolution
 *    Algorithm): keys from the signer's profile named in UCP-Agent (signing_keys[]); covered
 *    components must include @method, @authority, @path, @query when there is a query string,
 *    content-digest and content-type when there is a body, and idempotency-key, ucp-agent and
 *    signature-agent when those headers are sent; ES256 signatures are raw r||s (64 bytes);
 *    Content-Digest is sha-256 (RFC 9530) over the raw body bytes.
 *  - https://developers.google.com/merchant/ucp/guides/overview/authentication: trust every key
 *    in Google's profile, cache it per Cache-Control (at most 24 hours), and re-fetch the profile
 *    before rejecting an unknown kid or a failed check.
 *  - https://www.rfc-editor.org/rfc/rfc9421 (signature base), RFC 8941 (structured fields).
 *
 * Errors (UCP): 401 signature_missing / signature_invalid / key_not_found, 400 digest_mismatch /
 * algorithm_unsupported; profile errors as in AgentProfile (400 invalid_profile_url, 424
 * profile_unreachable).
 *
 * @package Coalition\GoogleUCP
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Verifies RFC 9421 signatures on incoming UCP requests.
 */
final class SignatureVerifier {

	public const MODE_OFF          = 'off';
	public const MODE_WHEN_PRESENT = 'when_present';
	public const MODE_REQUIRED     = 'required';

	/**
	 * Option: the last verification result (time, result, kid, host, message).
	 */
	public const LAST_OPTION = 'cucp_signature_last';

	/**
	 * Seconds between writes of an unchanged last result (no database write on every request).
	 */
	private const LAST_WRITE_INTERVAL = 60;

	/**
	 * Transient prefix and seconds: at most one forced profile re-fetch per profile URL in that
	 * time, so unknown key ids cannot make the store fetch the profile on every request.
	 */
	private const REFETCH_PREFIX   = 'cucp_sig_refetch_';
	private const REFETCH_INTERVAL = 30;

	/**
	 * Signature parameter value of ES256 (RFC 9421 section 3.3.4).
	 */
	private const ALG_ES256 = 'ecdsa-p256-sha256';

	/**
	 * DER prefix of a P-256 SubjectPublicKeyInfo, followed by the uncompressed point 04||x||y.
	 */
	private const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

	/**
	 * Current mode (setting signature_verification).
	 *
	 * @return string
	 */
	public static function mode(): string {
		$mode = (string) Options::value( 'signature_verification' );
		return in_array( $mode, [ self::MODE_WHEN_PRESENT, self::MODE_REQUIRED ], true ) ? $mode : self::MODE_OFF;
	}

	/**
	 * Check a request's signature according to the mode.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function verify( \WP_REST_Request $request ) {
		$mode = self::mode();
		if ( self::MODE_OFF === $mode ) {
			return true;
		}

		$input     = trim( (string) $request->get_header( 'signature_input' ) );
		$signature = trim( (string) $request->get_header( 'signature' ) );
		if ( '' === $input && '' === $signature ) {
			if ( self::MODE_REQUIRED === $mode ) {
				return self::fail( 'signature_missing', __( 'This store requires signed requests: the Signature-Input and Signature headers are missing.', 'coalition-google-ucp' ), 401 );
			}
			self::record( 'unsigned' );
			return true;
		}
		if ( '' === $input || '' === $signature ) {
			return self::fail( 'signature_missing', __( 'Both the Signature-Input and the Signature header are required on a signed request.', 'coalition-google-ucp' ), 401 );
		}

		$inputs = self::parse_signature_input( $input );
		$values = self::parse_dictionary( $signature );
		if ( null === $inputs || null === $values || [] === $inputs ) {
			return self::fail( 'signature_invalid', __( 'The Signature-Input or Signature header could not be parsed.', 'coalition-google-ucp' ), 401 );
		}
		$labels = array_values( array_intersect( array_keys( $inputs ), array_keys( $values ) ) );
		if ( [] === $labels ) {
			return self::fail( 'signature_missing', __( 'No signature in the Signature header matches a label in Signature-Input.', 'coalition-google-ucp' ), 401 );
		}

		// Keys come from the profile named in UCP-Agent (the default UCP key lookup).
		$agent = trim( (string) $request->get_header( 'ucp_agent' ) );
		if ( '' === $agent ) {
			return self::fail( 'key_not_found', __( 'A signed request needs the UCP-Agent header naming the profile that publishes its signing key.', 'coalition-google-ucp' ), 401 );
		}
		$url = AgentProfile::resolve( $agent );
		if ( is_wp_error( $url ) ) {
			return self::fail_with( $url );
		}
		$profile = AgentProfile::fetch( $url );
		if ( is_wp_error( $profile ) ) {
			return self::fail_with( $profile );
		}

		$result = self::verify_labels( $request, $inputs, $values, $labels, $profile['keys'] );
		$cached = time() - (int) $profile['fetched'] > 5;
		if ( $cached && is_wp_error( $result ) && in_array( $result->get_error_code(), [ 'key_not_found', 'signature_invalid' ], true ) && self::may_refetch( $url ) ) {
			// Google rotates keys: re-fetch a cached profile once before rejecting.
			$profile = AgentProfile::fetch( $url, true );
			if ( ! is_wp_error( $profile ) ) {
				$result = self::verify_labels( $request, $inputs, $values, $labels, $profile['keys'] );
			}
		}

		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( is_wp_error( $result ) ) {
			$data = (array) $result->get_error_data();
			return self::fail( $result->get_error_code(), $result->get_error_message(), (int) ( $data['status'] ?? 401 ), (string) ( $data['kid'] ?? '' ), $host );
		}
		self::record( 'verified', $result, $host );
		return true;
	}

	/**
	 * Verify the signatures of a request; the first one that verifies authenticates it.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param array            $inputs  Parsed Signature-Input (label => definition).
	 * @param array            $values  Parsed Signature (label => item).
	 * @param string[]         $labels  Labels present in both headers.
	 * @param array            $keys    Signer's public keys (JWK).
	 * @return string|\WP_Error The kid that verified, or the first signature's error.
	 */
	private static function verify_labels( \WP_REST_Request $request, array $inputs, array $values, array $labels, array $keys ) {
		$first = null;
		foreach ( $labels as $label ) {
			$result = self::verify_one( $request, $inputs[ $label ], $values[ $label ], $keys );
			if ( ! is_wp_error( $result ) ) {
				return $result;
			}
			$first = $first ?? $result;
		}
		return $first ?? self::error( 'signature_invalid', __( 'No signature could be verified.', 'coalition-google-ucp' ), 401 );
	}

	/**
	 * Verify one signature (UCP REST Request Verification, in its order).
	 *
	 * @param \WP_REST_Request $request    Request.
	 * @param array            $definition Parsed Signature-Input member: components, params.
	 * @param array            $value      Parsed Signature member.
	 * @param array            $keys       Signer's public keys (JWK).
	 * @return string|\WP_Error The kid, or an error.
	 */
	public static function verify_one( \WP_REST_Request $request, array $definition, array $value, array $keys ) {
		$params = $definition['params'];
		$kid    = isset( $params['keyid'] ) && 'string' === $params['keyid']['type'] ? (string) $params['keyid']['value'] : '';
		if ( '' === $kid ) {
			return self::error( 'signature_invalid', __( 'The signature has no keyid.', 'coalition-google-ucp' ), 401 );
		}
		if ( 'bytes' !== $value['type'] || ! empty( $value['params'] ) ) {
			return self::error( 'signature_invalid', __( 'The Signature header value is not a byte sequence.', 'coalition-google-ucp' ), 401, $kid );
		}
		$tag = isset( $params['tag'] ) ? (string) $params['tag']['value'] : '';
		if ( '' !== $tag && 'web-bot-auth' !== $tag ) {
			return self::error( 'signature_invalid', __( 'The signature carries a tag this store does not accept.', 'coalition-google-ucp' ), 401, $kid );
		}

		// 1. The key: any key of the signer's profile with this kid.
		$jwk = null;
		foreach ( $keys as $candidate ) {
			if ( hash_equals( (string) $candidate['kid'], $kid ) ) {
				$jwk = $candidate;
				break;
			}
		}
		if ( null === $jwk ) {
			/* translators: %s: key id. */
			return self::error( 'key_not_found', sprintf( __( 'Key %s is not in the signer\'s published keys.', 'coalition-google-ucp' ), $kid ), 401, $kid );
		}

		// 2. Algorithm: derived from the JWK; ES256 is the one this store verifies.
		$alg_param = isset( $params['alg'] ) ? (string) $params['alg']['value'] : '';
		if ( ! self::is_es256_key( $jwk ) || ( '' !== $alg_param && self::ALG_ES256 !== $alg_param ) ) {
			/* translators: %s: key id. */
			return self::error( 'algorithm_unsupported', sprintf( __( 'The signature algorithm of key %s is not supported (ES256 only).', 'coalition-google-ucp' ), $kid ), 400, $kid );
		}
		if ( 'web-bot-auth' === $tag && ! hash_equals( Auth::jwk_thumbprint( (string) $jwk['x'], (string) $jwk['y'] ), $kid ) ) {
			return self::error( 'signature_invalid', __( 'A web-bot-auth signature\'s keyid must be the key\'s JWK thumbprint.', 'coalition-google-ucp' ), 401, $kid );
		}

		// 3. Covered components: the request target, the body and the integrity headers.
		$components = $definition['components'];
		$missing    = array_values( array_diff( self::required_components( $request ), $components ) );
		if ( [] !== $missing ) {
			/* translators: %s: component names. */
			return self::error( 'signature_invalid', sprintf( __( 'The signature does not cover %s.', 'coalition-google-ucp' ), implode( ', ', $missing ) ), 401, $kid );
		}

		// 4. Body digest (sha-256 over the raw body bytes).
		if ( in_array( 'content-digest', $components, true ) && ! self::digest_matches( (string) $request->get_header( 'content_digest' ), (string) $request->get_body() ) ) {
			return self::error( 'digest_mismatch', __( 'The request body does not match its Content-Digest (sha-256).', 'coalition-google-ucp' ), 400, $kid );
		}

		// 5. Signature base and the signature itself.
		$base = self::signature_base(
			$definition['items'],
			self::serialize_inner_list( $definition['items'], $params ),
			static fn( string $name ): ?string => self::request_component( $request, $name )
		);
		if ( null === $base ) {
			return self::error( 'signature_invalid', __( 'A covered component is missing from the request or not supported.', 'coalition-google-ucp' ), 401, $kid );
		}
		if ( ! self::verify_es256( $base, (string) $value['value'], $jwk ) ) {
			/* translators: %s: key id. */
			return self::error( 'signature_invalid', sprintf( __( 'Request signature verification failed for key kid=%s.', 'coalition-google-ucp' ), $kid ), 401, $kid );
		}
		return $kid;
	}

	/**
	 * Components a request signature must cover (UCP coverage rule).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string[]
	 */
	public static function required_components( \WP_REST_Request $request ): array {
		$required = [ '@method', '@authority', '@path' ];
		if ( '' !== self::request_target( $request )['query'] ) {
			$required[] = '@query';
		}
		if ( '' !== (string) $request->get_body() ) {
			$required[] = 'content-digest';
			$required[] = 'content-type';
		}
		foreach ( [ 'idempotency-key', 'ucp-agent', 'signature-agent' ] as $header ) {
			if ( null !== $request->get_header( $header ) ) {
				$required[] = $header;
			}
		}
		return $required;
	}

	/**
	 * RFC 9421 signature base (section 2.5).
	 *
	 * @param array    $items  Covered components: [ name, params ] each.
	 * @param string   $params Serialized signature parameters (the @signature-params value).
	 * @param callable $value  Component name => value, or null when the message lacks it.
	 * @return string|null Null when a component is missing, repeated or has parameters.
	 */
	public static function signature_base( array $items, string $params, callable $value ): ?string {
		$lines = [];
		$seen  = [];
		foreach ( $items as [ $name, $component_params ] ) {
			// Component parameters (;sf, ;key, ;req, ;bs, ;tr, ;name) are not supported.
			if ( [] !== $component_params || '@signature-params' === $name || isset( $seen[ $name ] ) ) {
				return null;
			}
			$seen[ $name ] = true;
			$component     = $value( $name );
			if ( null === $component ) {
				return null;
			}
			$lines[] = '"' . $name . '": ' . $component;
		}
		$lines[] = '"@signature-params": ' . $params;
		return implode( "\n", $lines );
	}

	/**
	 * The value of a covered component in a request (RFC 9421 sections 2.1 and 2.2).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param string           $name    Component name (lowercase).
	 * @return string|null Null when the request lacks it or it does not apply to requests.
	 */
	public static function request_component( \WP_REST_Request $request, string $name ): ?string {
		$target = self::request_target( $request );
		switch ( $name ) {
			case '@method':
				return strtoupper( $request->get_method() );
			case '@authority':
				return self::authority( $request );
			case '@scheme':
				return is_ssl() ? 'https' : 'http';
			case '@path':
				return $target['path'];
			case '@query':
				return '?' . $target['query'];
			case '@request-target':
				return $target['path'] . ( '' !== $target['query'] ? '?' . $target['query'] : '' );
			case '@target-uri':
				return ( is_ssl() ? 'https' : 'http' ) . '://' . self::authority( $request ) . $target['path'] . ( '' !== $target['query'] ? '?' . $target['query'] : '' );
		}
		if ( str_starts_with( $name, '@' ) ) {
			return null; // @status, @query-param (needs a parameter) and unknown derived components.
		}
		$header = $request->get_header( $name );
		if ( null === $header ) {
			return null;
		}
		// Field values: leading and trailing whitespace removed, obs-fold lines joined.
		return trim( (string) preg_replace( '/\s*\r?\n\s*/', ' ', (string) $header ) );
	}

	/**
	 * Path and query of the request as sent (REQUEST_URI), raw, not decoded.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{path: string, query: string}
	 */
	public static function request_target( \WP_REST_Request $request ): array {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared byte for byte with the signed value.
		if ( '' === $uri ) {
			$uri = (string) wp_parse_url( rest_url( ltrim( $request->get_route(), '/' ) ), PHP_URL_PATH );
		}
		$parts = explode( '?', $uri, 2 );
		$path  = '' !== $parts[0] ? $parts[0] : '/';
		return [
			'path'  => $path,
			'query' => $parts[1] ?? '',
		];
	}

	/**
	 * The request's authority: the Host header, lowercase, without a default port.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string
	 */
	private static function authority( \WP_REST_Request $request ): string {
		$host = strtolower( trim( (string) $request->get_header( 'host' ) ) );
		if ( '' === $host ) {
			$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			$port = wp_parse_url( home_url(), PHP_URL_PORT );
			$host = $port ? $host . ':' . $port : $host;
		}
		$default = is_ssl() ? ':443' : ':80';
		return str_ends_with( $host, $default ) ? substr( $host, 0, -strlen( $default ) ) : $host;
	}

	/**
	 * Whether a Content-Digest header's sha-256 member matches a body (RFC 9530).
	 *
	 * @param string $header Content-Digest header.
	 * @param string $body   Raw body bytes.
	 * @return bool
	 */
	public static function digest_matches( string $header, string $body ): bool {
		$digests = self::parse_dictionary( $header );
		$sha256  = $digests['sha-256'] ?? null;
		if ( ! is_array( $sha256 ) || 'bytes' !== $sha256['type'] ) {
			return false;
		}
		return hash_equals( hash( 'sha256', $body, true ), (string) $sha256['value'] );
	}

	/**
	 * Whether a JWK is an EC P-256 key with 32-byte coordinates.
	 *
	 * @param array $jwk JWK.
	 * @return bool
	 */
	private static function is_es256_key( array $jwk ): bool {
		return 'EC' === ( $jwk['kty'] ?? '' ) && 'P-256' === ( $jwk['crv'] ?? '' )
			&& ( ! isset( $jwk['alg'] ) || 'ES256' === $jwk['alg'] )
			&& 32 === strlen( self::base64url_decode( (string) ( $jwk['x'] ?? '' ) ) )
			&& 32 === strlen( self::base64url_decode( (string) ( $jwk['y'] ?? '' ) ) );
	}

	/**
	 * Verify an ES256 signature: raw r||s (64 bytes, RFC 9421 section 3.3.4) over the base.
	 *
	 * @param string $base Signature base.
	 * @param string $raw  Signature bytes.
	 * @param array  $jwk  EC P-256 public key.
	 * @return bool
	 */
	public static function verify_es256( string $base, string $raw, array $jwk ): bool {
		if ( 64 !== strlen( $raw ) || ! self::is_es256_key( $jwk ) ) {
			return false;
		}
		$point = "\x04" . self::base64url_decode( (string) $jwk['x'] ) . self::base64url_decode( (string) $jwk['y'] );
		$pem   = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( (string) hex2bin( self::P256_SPKI_PREFIX ) . $point ), 64, "\n" ) . "-----END PUBLIC KEY-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$key   = openssl_pkey_get_public( $pem );
		if ( false === $key ) {
			return false; // Not a point on the curve.
		}
		return 1 === openssl_verify( $base, self::raw_to_der( $raw ), $key, OPENSSL_ALGO_SHA256 );
	}

	/**
	 * ECDSA raw r||s to the DER SEQUENCE OpenSSL expects.
	 *
	 * @param string $raw 64 bytes.
	 * @return string
	 */
	private static function raw_to_der( string $raw ): string {
		$int = static function ( string $bytes ): string {
			$bytes = ltrim( $bytes, "\x00" );
			if ( '' === $bytes || ord( $bytes[0] ) > 0x7f ) {
				$bytes = "\x00" . $bytes;
			}
			return "\x02" . chr( strlen( $bytes ) ) . $bytes;
		};
		$body = $int( substr( $raw, 0, 32 ) ) . $int( substr( $raw, 32, 32 ) );
		return "\x30" . chr( strlen( $body ) ) . $body;
	}

	/**
	 * Base64url decode ('' when invalid).
	 *
	 * @param string $data Data.
	 * @return string
	 */
	private static function base64url_decode( string $data ): string {
		if ( ! preg_match( '/^[A-Za-z0-9_-]*$/', $data ) ) {
			return '';
		}
		$decoded = base64_decode( strtr( $data, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		return false === $decoded ? '' : $decoded;
	}

	/**
	 * Parse Signature-Input: each member an inner list of component names (sf-strings).
	 *
	 * @param string $header Header.
	 * @return array<string, array{items: array, components: string[], params: array}>|null
	 */
	public static function parse_signature_input( string $header ): ?array {
		$members = self::parse_dictionary( $header );
		if ( null === $members ) {
			return null;
		}
		$inputs = [];
		foreach ( $members as $label => $member ) {
			if ( 'inner' !== $member['type'] ) {
				return null;
			}
			$items = [];
			foreach ( $member['value'] as $item ) {
				if ( 'string' !== $item['type'] ) {
					return null;
				}
				$items[] = [ (string) $item['value'], $item['params'] ];
			}
			$inputs[ $label ] = [
				'items'      => $items,
				'components' => array_column( $items, 0 ),
				'params'     => $member['params'],
			];
		}
		return $inputs;
	}

	/**
	 * Serialize an inner list of components with its parameters (RFC 8941 section 4.1.1.1), as
	 * the @signature-params value.
	 *
	 * @param array $items  [ name, params ] each.
	 * @param array $params Signature parameters.
	 * @return string
	 */
	public static function serialize_inner_list( array $items, array $params ): string {
		$parts = [];
		foreach ( $items as [ $name, $item_params ] ) {
			$parts[] = self::serialize_bare( 'string', $name ) . self::serialize_params( $item_params );
		}
		return '(' . implode( ' ', $parts ) . ')' . self::serialize_params( $params );
	}

	/**
	 * Serialize parameters.
	 *
	 * @param array $params name => [ type, value ].
	 * @return string
	 */
	private static function serialize_params( array $params ): string {
		$out = '';
		foreach ( $params as $name => $param ) {
			$out .= ';' . $name;
			if ( ! ( 'boolean' === $param['type'] && true === $param['value'] ) ) {
				$out .= '=' . self::serialize_bare( $param['type'], $param['value'] );
			}
		}
		return $out;
	}

	/**
	 * Serialize a bare item.
	 *
	 * @param string $type  Type.
	 * @param mixed  $value Value.
	 * @return string
	 */
	private static function serialize_bare( string $type, $value ): string {
		switch ( $type ) {
			case 'string':
				return '"' . str_replace( [ '\\', '"' ], [ '\\\\', '\\"' ], (string) $value ) . '"';
			case 'bytes':
				return ':' . base64_encode( (string) $value ) . ':'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			case 'boolean':
				return $value ? '?1' : '?0';
			default: // integer, decimal (kept as sent), token.
				return (string) $value;
		}
	}

	/**
	 * Parse an RFC 8941 dictionary (section 4.2.2).
	 *
	 * @param string $header Header value.
	 * @return array<string, array{type: string, value: mixed, params: array}>|null Null when invalid.
	 */
	public static function parse_dictionary( string $header ): ?array {
		$input = ltrim( $header, ' ' );
		$pos   = 0;
		$len   = strlen( $input );
		$out   = [];
		while ( $pos < $len ) {
			$key = self::parse_key( $input, $pos );
			if ( null === $key ) {
				return null;
			}
			if ( $pos < $len && '=' === $input[ $pos ] ) {
				++$pos;
				$member = self::parse_item_or_inner_list( $input, $pos );
				if ( null === $member ) {
					return null;
				}
			} else {
				$params = self::parse_parameters( $input, $pos );
				if ( null === $params ) {
					return null;
				}
				$member = [
					'type'   => 'boolean',
					'value'  => true,
					'params' => $params,
				];
			}
			$out[ $key ] = $member;
			$pos        += strspn( $input, " \t", $pos );
			if ( $pos >= $len ) {
				return $out;
			}
			if ( ',' !== $input[ $pos ] ) {
				return null;
			}
			++$pos;
			$pos += strspn( $input, " \t", $pos );
			if ( $pos >= $len ) {
				return null; // Trailing comma.
			}
		}
		return $out;
	}

	/**
	 * Parse an item or an inner list (with parameters).
	 *
	 * @param string $input Input.
	 * @param int    $pos   Position (advanced).
	 * @return array|null
	 */
	private static function parse_item_or_inner_list( string $input, int &$pos ): ?array {
		if ( $pos < strlen( $input ) && '(' === $input[ $pos ] ) {
			++$pos;
			$items = [];
			$len   = strlen( $input );
			while ( $pos < $len ) {
				$pos += strspn( $input, ' ', $pos );
				if ( $pos < $len && ')' === $input[ $pos ] ) {
					++$pos;
					$params = self::parse_parameters( $input, $pos );
					return null === $params ? null : [
						'type'   => 'inner',
						'value'  => $items,
						'params' => $params,
					];
				}
				$item = self::parse_item( $input, $pos );
				if ( null === $item ) {
					return null;
				}
				$items[] = $item;
				if ( $pos < $len && ! in_array( $input[ $pos ], [ ' ', ')' ], true ) ) {
					return null;
				}
			}
			return null; // No closing parenthesis.
		}
		return self::parse_item( $input, $pos );
	}

	/**
	 * Parse an item with its parameters.
	 *
	 * @param string $input Input.
	 * @param int    $pos   Position (advanced).
	 * @return array|null
	 */
	private static function parse_item( string $input, int &$pos ): ?array {
		$bare = self::parse_bare_item( $input, $pos );
		if ( null === $bare ) {
			return null;
		}
		$params = self::parse_parameters( $input, $pos );
		return null === $params ? null : [
			'type'   => $bare[0],
			'value'  => $bare[1],
			'params' => $params,
		];
	}

	/**
	 * Parse parameters (section 4.2.3.2).
	 *
	 * @param string $input Input.
	 * @param int    $pos   Position (advanced).
	 * @return array<string, array{type: string, value: mixed}>|null
	 */
	private static function parse_parameters( string $input, int &$pos ): ?array {
		$params = [];
		$len    = strlen( $input );
		while ( $pos < $len && ';' === $input[ $pos ] ) {
			++$pos;
			$pos += strspn( $input, ' ', $pos );
			$key  = self::parse_key( $input, $pos );
			if ( null === $key ) {
				return null;
			}
			$value = [ 'boolean', true ];
			if ( $pos < strlen( $input ) && '=' === $input[ $pos ] ) {
				++$pos;
				$value = self::parse_bare_item( $input, $pos );
				if ( null === $value ) {
					return null;
				}
			}
			$params[ $key ] = [
				'type'  => $value[0],
				'value' => $value[1],
			];
		}
		return $params;
	}

	/**
	 * Parse a key (section 4.2.3.3).
	 *
	 * @param string $input Input.
	 * @param int    $pos   Position (advanced).
	 * @return string|null
	 */
	private static function parse_key( string $input, int &$pos ): ?string {
		if ( ! preg_match( '/\G[a-z*][a-z0-9_\-.*]*/', $input, $m, 0, $pos ) ) {
			return null;
		}
		$pos += strlen( $m[0] );
		return $m[0];
	}

	/**
	 * Parse a bare item: string, byte sequence, integer or decimal, boolean, token.
	 *
	 * @param string $input Input.
	 * @param int    $pos   Position (advanced).
	 * @return array{0: string, 1: mixed}|null
	 */
	private static function parse_bare_item( string $input, int &$pos ): ?array {
		if ( $pos >= strlen( $input ) ) {
			return null;
		}
		$c = $input[ $pos ];
		if ( '"' === $c ) {
			if ( ! preg_match( '/\G"((?:[\x20\x21\x23-\x5b\x5d-\x7e]|\\\\["\\\\])*)"/', $input, $m, 0, $pos ) ) {
				return null;
			}
			$pos += strlen( $m[0] );
			return [ 'string', (string) preg_replace( '/\\\\(["\\\\])/', '$1', $m[1] ) ];
		}
		if ( ':' === $c ) {
			if ( ! preg_match( '/\G:([A-Za-z0-9+\/=]*):/', $input, $m, 0, $pos ) ) {
				return null;
			}
			$decoded = base64_decode( $m[1], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $decoded ) {
				return null;
			}
			$pos += strlen( $m[0] );
			return [ 'bytes', $decoded ];
		}
		if ( '?' === $c ) {
			if ( ! preg_match( '/\G\?([01])/', $input, $m, 0, $pos ) ) {
				return null;
			}
			$pos += 2;
			return [ 'boolean', '1' === $m[1] ];
		}
		if ( preg_match( '/\G-?\d{1,15}(\.\d{1,3})?/', $input, $m, 0, $pos ) ) {
			$pos += strlen( $m[0] );
			return isset( $m[1] ) ? [ 'decimal', $m[0] ] : [ 'integer', (int) $m[0] ];
		}
		if ( preg_match( '/\G[A-Za-z*][!#$%&\'*+\-.^_`|~0-9A-Za-z:\/]*/', $input, $m, 0, $pos ) ) {
			$pos += strlen( $m[0] );
			return [ 'token', $m[0] ];
		}
		return null;
	}

	/**
	 * Whether a forced profile re-fetch is allowed now (one per URL per REFETCH_INTERVAL).
	 *
	 * @param string $url Profile URL.
	 * @return bool
	 */
	private static function may_refetch( string $url ): bool {
		$key = self::REFETCH_PREFIX . md5( $url );
		if ( false !== get_transient( $key ) ) {
			return false;
		}
		set_transient( $key, 1, self::REFETCH_INTERVAL );
		return true;
	}

	/**
	 * Error for one signature (the kid is kept for the log and the Overview).
	 *
	 * @param string $code    UCP code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @param string $kid     Key id.
	 * @return \WP_Error
	 */
	private static function error( string $code, string $message, int $status, string $kid = '' ): \WP_Error {
		return new \WP_Error(
			$code,
			$message,
			[
				'status' => $status,
				'kid'    => $kid,
			]
		);
	}

	/**
	 * Reject the request: record, log and return the UCP error.
	 *
	 * @param string $code    UCP code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @param string $kid     Key id.
	 * @param string $host    Profile host.
	 * @return \WP_Error
	 */
	private static function fail( string $code, string $message, int $status, string $kid = '', string $host = '' ): \WP_Error {
		self::record( $code, $kid, $host, $message );
		( new Logger() )->warning(
			'Request signature rejected',
			[
				'code' => $code,
				'kid'  => $kid,
				'host' => $host,
				'mode' => self::mode(),
			]
		);
		return new \WP_Error( $code, $message, [ 'status' => $status ] );
	}

	/**
	 * Reject with a profile error (invalid or untrusted URL, unreachable profile).
	 *
	 * @param \WP_Error $error Error from AgentProfile.
	 * @return \WP_Error
	 */
	private static function fail_with( \WP_Error $error ): \WP_Error {
		$data = (array) $error->get_error_data();
		return self::fail( (string) $error->get_error_code(), $error->get_error_message(), (int) ( $data['status'] ?? 400 ) );
	}

	/**
	 * Save the last result (shown on the Overview). An unchanged result is written at most once
	 * a minute.
	 *
	 * @param string $result  verified, unsigned, or an error code.
	 * @param string $kid     Key id.
	 * @param string $host    Profile host.
	 * @param string $message Error message.
	 */
	private static function record( string $result, string $kid = '', string $host = '', string $message = '' ): void {
		$last = get_option( self::LAST_OPTION, [] );
		$last = is_array( $last ) ? $last : [];
		$same = ( $last['result'] ?? '' ) === $result && ( $last['kid'] ?? '' ) === $kid && ( $last['host'] ?? '' ) === $host;
		if ( $same && time() - (int) ( $last['time'] ?? 0 ) < self::LAST_WRITE_INTERVAL ) {
			return;
		}
		$entry = [
			'time'    => time(),
			'result'  => $result,
			'kid'     => $kid,
			'host'    => $host,
			'message' => $message,
		];
		if ( ! in_array( $result, [ 'verified', 'unsigned' ], true ) ) {
			$entry['last_failure'] = [ 'time' => time() ] + $entry;
		} elseif ( isset( $last['last_failure'] ) ) {
			$entry['last_failure'] = $last['last_failure'];
		}
		update_option( self::LAST_OPTION, $entry, false );
	}

	/**
	 * The last recorded result ([] when none).
	 *
	 * @return array
	 */
	public static function last_result(): array {
		$last = get_option( self::LAST_OPTION, [] );
		return is_array( $last ) ? $last : [];
	}
}
