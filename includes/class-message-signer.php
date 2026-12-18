<?php
/**
 * Outbound HTTP Message Signatures (RFC 9421) with the ES256 business key.
 *
 * UCP profile: ES256, fixed-width raw r||s signature, label sig1, keyid = kid published in
 * /.well-known/ucp signing_keys, Content-Digest (RFC 9530, sha-256 only).
 * https://ucp.dev/specification/signatures/
 * https://www.rfc-editor.org/rfc/rfc9421
 *
 * @package Coalition\GoogleUCP
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Signs outbound requests (order webhooks).
 */
final class MessageSigner {

	public const LABEL = 'sig1';

	/**
	 * Headers covered when present on the request (lowercase), after the derived components.
	 */
	private const COVERED_HEADERS = [ 'content-digest', 'content-type', 'ucp-agent', 'idempotency-key', 'webhook-id', 'webhook-timestamp' ];

	/**
	 * RFC 9530 Content-Digest of a body.
	 *
	 * @param string $body Raw body bytes.
	 * @return string
	 */
	public static function content_digest( string $body ): string {
		return 'sha-256=:' . base64_encode( hash( 'sha256', $body, true ) ) . ':'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Sign a request. Adds Content-Digest (when there is a body), Signature-Input and Signature.
	 *
	 * @param Auth   $auth    Holder of the active ES256 key.
	 * @param string $method  HTTP method.
	 * @param string $url     Full request URL.
	 * @param array  $headers Request headers (name => value); covered ones are signed.
	 * @param string $body    Raw body.
	 * @param int    $created Signature creation time (unix); 0 = now.
	 * @return array|\WP_Error Headers to add, or an error if signing failed.
	 */
	public static function sign( Auth $auth, string $method, string $url, array $headers, string $body, int $created = 0 ) {
		if ( '' !== $body ) {
			$headers['Content-Digest'] = self::content_digest( $body );
		}

		$kid = $auth->get_kid();
		if ( '' === $kid ) {
			return new \WP_Error( 'cucp_no_signing_key', 'No signing key available.' );
		}

		$base = self::signature_base( $method, $url, $headers, $kid, $created > 0 ? $created : time() );
		$raw  = $auth->sign_raw( $base['base'] );
		if ( 64 !== strlen( $raw ) ) {
			return new \WP_Error( 'cucp_signing_failed', 'Signing failed.' );
		}

		$added = [
			'Signature-Input' => self::LABEL . '=' . $base['params'],
			'Signature'       => self::LABEL . '=:' . base64_encode( $raw ) . ':', // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		];
		if ( isset( $headers['Content-Digest'] ) ) {
			$added['Content-Digest'] = $headers['Content-Digest'];
		}
		return $added;
	}

	/**
	 * RFC 9421 signature base and the serialized signature parameters.
	 *
	 * @param string $method  HTTP method.
	 * @param string $url     Full URL.
	 * @param array  $headers Headers (any case).
	 * @param string $kid     Key id.
	 * @param int    $created Unix time.
	 * @return array{base: string, params: string}
	 */
	public static function signature_base( string $method, string $url, array $headers, string $kid, int $created ): array {
		$parts     = wp_parse_url( $url );
		$host      = strtolower( (string) ( $parts['host'] ?? '' ) );
		$scheme    = strtolower( (string) ( $parts['scheme'] ?? 'https' ) );
		$port      = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		$authority = ( $port && ! ( ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port ) ) ) ? $host . ':' . $port : $host;
		$path      = (string) ( $parts['path'] ?? '/' );

		$lines      = [];
		$components = [];
		$add        = static function ( string $name, string $value ) use ( &$lines, &$components ): void {
			$components[] = '"' . $name . '"';
			$lines[]      = '"' . $name . '": ' . $value;
		};

		$add( '@method', strtoupper( $method ) );
		$add( '@authority', $authority );
		$add( '@path', '' !== $path ? $path : '/' );
		if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
			$add( '@query', '?' . $parts['query'] );
		}

		$lower = array_change_key_case( $headers, CASE_LOWER );
		foreach ( self::COVERED_HEADERS as $name ) {
			if ( isset( $lower[ $name ] ) ) {
				$add( $name, trim( (string) $lower[ $name ] ) );
			}
		}

		$params  = '(' . implode( ' ', $components ) . ');created=' . $created . ';keyid="' . $kid . '"';
		$lines[] = '"@signature-params": ' . $params;

		return [
			'base'   => implode( "\n", $lines ),
			'params' => $params,
		];
	}
}
