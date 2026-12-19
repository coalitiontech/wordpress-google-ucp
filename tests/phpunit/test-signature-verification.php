<?php
/**
 * RFC 9421 request signature verification (Security tab, "Request signature verification").
 *
 * - https://ucp.dev/2026-04-08/specification/signatures/ (REST Request Verification, Error Handling)
 * - https://developers.google.com/merchant/ucp/guides/overview/authentication (all keys trusted,
 *   Cache-Control, re-fetch before rejecting)
 * - https://www.rfc-editor.org/rfc/rfc9421 Appendix B.2 (test vectors), RFC 9530 (Content-Digest)
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Admin\Diagnostics;
use Coalition\GoogleUCP\AgentProfile;
use Coalition\GoogleUCP\Auth;
use Coalition\GoogleUCP\SignatureVerifier;

class Test_Signature_Verification extends Cucp_Test_Case {

	private const PROFILE = 'https://platform.example/.well-known/ucp';
	private const AGENT   = 'profile="https://platform.example/.well-known/ucp"';
	private const HOST    = 'shop.example';
	private const ROUTE   = '/ucp/v1/checkout-sessions';

	/**
	 * RFC 9421 B.2: the test request.
	 */
	private const RFC_DATE = 'Tue, 20 Apr 2021 02:07:55 GMT';
	private const RFC_BODY = '{"hello": "world"}';

	/**
	 * RFC 9421 B.1.3 test-key-ecc-p256 (public part).
	 */
	private const RFC_P256 = [
		'kid' => 'test-key-ecc-p256',
		'kty' => 'EC',
		'crv' => 'P-256',
		'x'   => 'qIVYZVLCrPZHGHjP17CTW0_-D9Lfw0EkjqF7xB4FivA',
		'y'   => 'Mc4nN9LTDOBhfoUeg8Ye9WedFRhnZXZJA12Qp0zZ6F0',
	];

	/**
	 * Fake platform profiles: URL => [ status, body, cache-control ].
	 *
	 * @var array<string, array{0: int, 1: string, 2?: string}>
	 */
	private array $profiles = [];

	/**
	 * Profile fetches made.
	 *
	 * @var string[]
	 */
	private array $fetched = [];

	/**
	 * Signing keys of the fake platform: [ private key, public JWK ].
	 *
	 * @var array<string, array{0: \OpenSSLAsymmetricKey, 1: array<string, string>}>
	 */
	private static array $keys = [];

	public function set_up(): void {
		parent::set_up();
		$this->profiles = [];
		$this->fetched  = [];
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( ! isset( $this->profiles[ $url ] ) ) {
					return $pre;
				}
				$this->fetched[] = $url;
				return [
					'headers'  => [ 'cache-control' => $this->profiles[ $url ][2] ?? 'public, max-age=86400' ],
					'body'     => $this->profiles[ $url ][1],
					'response' => [ 'code' => $this->profiles[ $url ][0], 'message' => '' ],
					'cookies'  => [],
				];
			},
			20,
			3
		);
		$this->serve_keys( [ 'key-a' ] );
	}

	public function tear_down(): void {
		unset( $_SERVER['REQUEST_URI'] );
		parent::tear_down();
	}

	/**
	 * Settings with the fake platform trusted.
	 *
	 * @param array $overrides Settings to override.
	 */
	protected function set_settings( array $overrides ): void {
		parent::set_settings( $overrides + [ 'agent_profile_hosts' => 'platform.example' ] );
	}

	/**
	 * A P-256 key pair of the fake platform (generated once per run).
	 *
	 * @param string $kid Key id.
	 * @return array{0: \OpenSSLAsymmetricKey, 1: array<string, string>}
	 */
	private static function key( string $kid ): array {
		if ( ! isset( self::$keys[ $kid ] ) ) {
			$private = openssl_pkey_new(
				Auth::openssl_options(
					[
						'private_key_type' => OPENSSL_KEYTYPE_EC,
						'curve_name'       => 'prime256v1',
					]
				)
			);
			self::assertNotFalse( $private, 'P-256 key generation' );
			$ec = openssl_pkey_get_details( $private )['ec'];

			self::$keys[ $kid ] = [
				$private,
				[
					'kid' => $kid,
					'kty' => 'EC',
					'crv' => 'P-256',
					'x'   => self::b64url( str_pad( $ec['x'], 32, "\0", STR_PAD_LEFT ) ),
					'y'   => self::b64url( str_pad( $ec['y'], 32, "\0", STR_PAD_LEFT ) ),
					'alg' => 'ES256',
					'use' => 'sig',
				],
			];
		}
		return self::$keys[ $kid ];
	}

	private static function b64url( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	/**
	 * Serve the platform profile with these keys (all published at once, as during rotation).
	 *
	 * @param string[] $kids  Key ids.
	 * @param array    $extra Extra JWKs.
	 * @param string   $cache Cache-Control.
	 */
	private function serve_keys( array $kids, array $extra = [], string $cache = 'public, max-age=86400' ): void {
		$jwks = array_map( static fn( string $kid ): array => self::key( $kid )[1], $kids );
		$this->profiles[ self::PROFILE ] = [
			200,
			(string) wp_json_encode(
				[
					'ucp'          => [ 'version' => '2026-04-08' ],
					'signing_keys' => array_merge( $jwks, $extra ),
				]
			),
			$cache,
		];
	}

	/**
	 * Make the cached profile look older than a just-fetched one (so a failure re-fetches it).
	 */
	private function age_profile_cache(): void {
		$key    = AgentProfile::CACHE_PREFIX . md5( self::PROFILE );
		$cached = get_transient( $key );
		$this->assertIsArray( $cached );
		$cached['fetched'] -= 120;
		set_transient( $key, $cached, 300 );
	}

	/**
	 * Build a request signed the way a platform signs it. The signature base is built here,
	 * independently of the verifier.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $route  REST route.
	 * @param array|null $body   JSON body, or null for none.
	 * @param array      $opts   key, kid, components, extra_components, params, headers, api_key,
	 *                           agent, query, digest, unsigned.
	 * @return WP_REST_Request
	 */
	private function signed( string $method, string $route, ?array $body, array $opts = [] ): WP_REST_Request {
		$query = $opts['query'] ?? '';
		$path  = '/wp-json' . $route;
		$_SERVER['REQUEST_URI'] = $path . ( '' !== $query ? '?' . $query : '' );

		$request = new WP_REST_Request( $method, $route );
		$headers = [ 'host' => self::HOST ];
		if ( array_key_exists( 'agent', $opts ) ? null !== $opts['agent'] : true ) {
			$headers['ucp-agent'] = $opts['agent'] ?? self::AGENT;
		}
		$raw = null === $body ? '' : (string) wp_json_encode( $body );
		if ( '' !== $raw ) {
			$headers['content-type']   = 'application/json';
			$headers['content-digest'] = $opts['digest'] ?? 'sha-256=:' . base64_encode( hash( 'sha256', $raw, true ) ) . ':';
			$request->set_body( $raw );
		}
		$headers = ( $opts['headers'] ?? [] ) + $headers;
		$api_key = array_key_exists( 'api_key', $opts ) ? $opts['api_key'] : self::API_KEY;
		if ( null !== $api_key ) {
			$headers['x-api-key'] = $api_key;
		}
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		if ( ! empty( $opts['unsigned'] ) ) {
			return $request;
		}

		$components = $opts['components'] ?? array_values(
			array_filter(
				[ '@method', '@authority', '@path', '' !== $query ? '@query' : null, '' !== $raw ? 'content-digest' : null, '' !== $raw ? 'content-type' : null, isset( $headers['ucp-agent'] ) ? 'ucp-agent' : null, isset( $headers['idempotency-key'] ) ? 'idempotency-key' : null ]
			)
		);
		$values = [
			'@method'    => $method,
			'@authority' => self::HOST,
			'@path'      => $path,
			'@query'     => '?' . $query,
		] + $headers;

		[ $private, $jwk ] = self::key( $opts['key'] ?? 'key-a' );
		$kid    = $opts['kid'] ?? $jwk['kid'];
		$params = '(' . implode( ' ', array_map( static fn( string $c ): string => '"' . $c . '"', $components ) ) . ');created=' . time() . ';keyid="' . $kid . '"' . ( $opts['params'] ?? '' );
		$lines  = array_map( static fn( string $c ): string => '"' . $c . '": ' . $values[ $c ], $components );
		$base   = implode( "\n", array_merge( $lines, [ '"@signature-params": ' . $params ] ) );

		$this->assertTrue( openssl_sign( $base, $der, $private, OPENSSL_ALGO_SHA256 ) );
		$signature = Auth::ecdsa_der_to_raw( $der );
		if ( isset( $opts['tamper'] ) ) {
			$signature[10] = chr( ord( $signature[10] ) ^ 0x01 );
		}
		$request->set_header( 'signature-input', 'sig1=' . $params );
		$request->set_header( 'signature', 'sig1=:' . base64_encode( $signature ) . ':' );
		return $request;
	}

	private function dispatch( WP_REST_Request $request ): WP_REST_Response {
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A create body for a fresh product.
	 *
	 * @return array
	 */
	private function create_body(): array {
		$product = $this->create_virtual_product();
		return [ 'line_items' => [ [ 'item' => [ 'id' => (string) $product->get_id() ], 'quantity' => 1 ] ] ];
	}

	private function assert_error( string $code, int $status, WP_REST_Response $response, string $message = '' ): void {
		$this->assertSame( $status, $response->get_status(), $message );
		$this->assertSame( $code, $response->get_data()['code'], $message );
	}

	// ---------------------------------------------------------------------------------------
	// RFC 9421 / RFC 9530 test vectors.
	// ---------------------------------------------------------------------------------------

	public function test_rfc9421_b24_es256_vector_verifies(): void {
		$inputs = SignatureVerifier::parse_signature_input( 'sig-b24=("@status" "content-type" "content-digest" "content-length");created=1618884473;keyid="test-key-ecc-p256"' );
		$this->assertNotNull( $inputs );
		$sig      = $inputs['sig-b24'];
		$response = [
			'@status'        => '200',
			'content-type'   => 'application/json',
			'content-digest' => 'sha-512=:mEWXIS7MaLRuGgxOBdODa3xqM1XdEvxoYhvlCFJ41QJgJc4GTsPp29l5oGX69wWdXymyU0rjJuahq4l5aGgfLQ==:',
			'content-length' => '23',
		];
		$base = SignatureVerifier::signature_base( $sig['items'], SignatureVerifier::serialize_inner_list( $sig['items'], $sig['params'] ), static fn( string $name ): ?string => $response[ $name ] ?? null );

		$this->assertSame(
			"\"@status\": 200\n\"content-type\": application/json\n\"content-digest\": sha-512=:mEWXIS7MaLRuGgxOBdODa3xqM1XdEvxoYhvlCFJ41QJgJc4GTsPp29l5oGX69wWdXymyU0rjJuahq4l5aGgfLQ==:\n\"content-length\": 23\n\"@signature-params\": (\"@status\" \"content-type\" \"content-digest\" \"content-length\");created=1618884473;keyid=\"test-key-ecc-p256\"",
			$base
		);

		$signature = SignatureVerifier::parse_dictionary( 'sig-b24=:wNmSUAhwb5LxtOtOpNa6W5xj067m5hFrj0XQ4fvpaCLx0NKocgPquLgyahnzDnDAUy5eCdlYUEkLIj+32oiasw==:' )['sig-b24'];
		$this->assertSame( 'bytes', $signature['type'] );
		$this->assertTrue( SignatureVerifier::verify_es256( (string) $base, $signature['value'], self::RFC_P256 ), 'RFC 9421 B.2.4 ES256 signature' );

		$this->assertFalse( SignatureVerifier::verify_es256( $base . ' ', $signature['value'], self::RFC_P256 ), 'Changed base' );
		$this->assertFalse( SignatureVerifier::verify_es256( (string) $base, substr( $signature['value'], 0, 63 ), self::RFC_P256 ), 'Not 64 bytes' );
		$this->assertFalse( SignatureVerifier::verify_es256( (string) $base, $signature['value'], [ 'x' => self::RFC_P256['y'] ] + self::RFC_P256 ), 'Not a point on the curve' );
	}

	/**
	 * The RFC 9421 test request (B.2), as this store would receive it.
	 *
	 * @return WP_REST_Request
	 */
	private function rfc_request(): WP_REST_Request {
		$_SERVER['REQUEST_URI'] = '/foo?param=Value&Pet=dog';
		$request                = new WP_REST_Request( 'POST', '/foo' );
		$request->set_header( 'host', 'example.com' );
		$request->set_header( 'date', self::RFC_DATE );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'content-digest', 'sha-512=:WZDPaVn/7XgHaAy8pmojAkGWoRx2UFChF41A2svX+TaPm+AbwAgBWnrIiYllu7BNNyealdVLvRwEmTHWXvJwew==:' );
		$request->set_header( 'content-length', '18' );
		$request->set_body( self::RFC_BODY );
		return $request;
	}

	/**
	 * Signature base of a request for a Signature-Input member.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $input   Signature-Input header.
	 * @param string          $label   Label.
	 * @return string|null
	 */
	private static function request_base( WP_REST_Request $request, string $input, string $label ): ?string {
		$sig = SignatureVerifier::parse_signature_input( $input )[ $label ];
		return SignatureVerifier::signature_base( $sig['items'], SignatureVerifier::serialize_inner_list( $sig['items'], $sig['params'] ), static fn( string $name ): ?string => SignatureVerifier::request_component( $request, $name ) );
	}

	public function test_rfc9421_b26_ed25519_request_base_built_from_the_request(): void {
		$base = self::request_base( $this->rfc_request(), 'sig-b26=("date" "@method" "@path" "@authority" "content-type" "content-length");created=1618884473;keyid="test-key-ed25519"', 'sig-b26' );
		$this->assertSame(
			"\"date\": Tue, 20 Apr 2021 02:07:55 GMT\n\"@method\": POST\n\"@path\": /foo\n\"@authority\": example.com\n\"content-type\": application/json\n\"content-length\": 18\n\"@signature-params\": (\"date\" \"@method\" \"@path\" \"@authority\" \"content-type\" \"content-length\");created=1618884473;keyid=\"test-key-ed25519\"",
			$base
		);
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			$this->markTestIncomplete( 'sodium not available: the base matched; the Ed25519 signature was not checked.' );
		}
		$public    = base64_decode( strtr( 'JrQLj5P_89iXES9-vFgrIy29clF9CC_oPPsw3c5D0bs', '-_', '+/' ) . '=' );
		$signature = SignatureVerifier::parse_dictionary( 'sig-b26=:wqcAqbmYJ2ji2glfAMaRy4gruYYnx2nEFN2HN6jrnDnQCK1u02Gb04v9EDgwUPiu4A0w6vuQv5lIp5WPpBKRCw==:' )['sig-b26']['value'];
		$this->assertTrue( sodium_crypto_sign_verify_detached( $signature, (string) $base, $public ), 'RFC 9421 B.2.6: the base built from the request matches what the signer signed.' );
	}

	public function test_rfc9421_b25_hmac_request_base_and_b23_query(): void {
		$request = $this->rfc_request();
		$base    = self::request_base( $request, 'sig-b25=("date" "@authority" "content-type");created=1618884473;keyid="test-shared-secret"', 'sig-b25' );
		$secret  = base64_decode( 'uzvJfB4u3N0Jy4T7NZ75MDVcr8zSTInedJtkgcu46YW4XByzNJjxBdtjUkdJPBtbmHhIDi6pcl8jsasjlTMtDQ==' );
		$this->assertSame( 'pxcQw6G3AjtMBQjwo8XzkZf/bws5LelbaMk5rGIGtE8=', base64_encode( hash_hmac( 'sha256', (string) $base, $secret, true ) ), 'RFC 9421 B.2.5' );

		$this->assertSame( '?param=Value&Pet=dog', SignatureVerifier::request_component( $request, '@query' ), 'RFC 9421 B.2.3 / 2.2.7' );
		$this->assertSame( '/foo?param=Value&Pet=dog', SignatureVerifier::request_component( $request, '@request-target' ) );
		$this->assertSame( 'https://example.com/foo?param=Value&Pet=dog', SignatureVerifier::request_component( $request, '@target-uri' ) );
		$this->assertNull( SignatureVerifier::request_component( $request, '@status' ), '@status is a response component' );
		$this->assertNull( SignatureVerifier::request_component( $request, 'x-missing' ) );

		$request->set_header( 'host', 'Example.COM:443' );
		$this->assertSame( 'example.com', SignatureVerifier::request_component( $request, '@authority' ), 'Lowercase, default port removed' );
	}

	public function test_rfc9530_content_digest(): void {
		$this->assertTrue( SignatureVerifier::digest_matches( 'sha-256=:X48E9qOokqqrvdts8nOJRJN3OWDUoyWxBf7kbu9DBPE=:', self::RFC_BODY ), 'RFC 9530 example' );
		$this->assertTrue( SignatureVerifier::digest_matches( 'sha-512=:WZDPaVn/7XgHaAy8pmojAkGWoRx2UFChF41A2svX+TaPm+AbwAgBWnrIiYllu7BNNyealdVLvRwEmTHWXvJwew==:, sha-256=:X48E9qOokqqrvdts8nOJRJN3OWDUoyWxBf7kbu9DBPE=:', self::RFC_BODY ) );
		$this->assertFalse( SignatureVerifier::digest_matches( 'sha-256=:X48E9qOokqqrvdts8nOJRJN3OWDUoyWxBf7kbu9DBPE=:', '{"hello":"world"}' ), 'Other bytes' );
		$this->assertFalse( SignatureVerifier::digest_matches( 'sha-512=:WZDPaVn/7XgHaAy8pmojAkGWoRx2UFChF41A2svX+TaPm+AbwAgBWnrIiYllu7BNNyealdVLvRwEmTHWXvJwew==:', self::RFC_BODY ), 'sha-256 is required' );
		$this->assertFalse( SignatureVerifier::digest_matches( 'sha-256="X48E9qOokqqrvdts8nOJRJN3OWDUoyWxBf7kbu9DBPE="', self::RFC_BODY ), 'Not a byte sequence' );
	}

	public function test_structured_field_parsing_and_serialization(): void {
		$header = 'sig1=("@method" "@authority" "@path" "content-digest");created=1618884473;keyid="k\"1";alg="ecdsa-p256-sha256";tag="web-bot-auth", sig2=("@method");created=1';
		$inputs = SignatureVerifier::parse_signature_input( $header );
		$this->assertSame( [ 'sig1', 'sig2' ], array_keys( $inputs ) );
		$this->assertSame( [ '@method', '@authority', '@path', 'content-digest' ], $inputs['sig1']['components'] );
		$this->assertSame( 'k"1', $inputs['sig1']['params']['keyid']['value'] );
		$this->assertSame( 1618884473, $inputs['sig1']['params']['created']['value'] );
		$this->assertSame( '("@method" "@authority" "@path" "content-digest");created=1618884473;keyid="k\"1";alg="ecdsa-p256-sha256";tag="web-bot-auth"', SignatureVerifier::serialize_inner_list( $inputs['sig1']['items'], $inputs['sig1']['params'] ), 'Round trip' );

		$dict = SignatureVerifier::parse_dictionary( 'a=?0, b, c=1.25;x, d=tok/en:1' );
		$this->assertSame( [ 'boolean', false ], [ $dict['a']['type'], $dict['a']['value'] ] );
		$this->assertSame( [ 'boolean', true ], [ $dict['b']['type'], $dict['b']['value'] ] );
		$this->assertSame( 'decimal', $dict['c']['type'] );
		$this->assertTrue( $dict['c']['params']['x']['value'] );
		$this->assertSame( 'tok/en:1', $dict['d']['value'] );

		foreach ( [ 'a=1,', 'A=1', 'a=(1', 'a="x', 'a=:@@:', 'a=1 b=2', 'sig1=1' ] as $invalid ) {
			$this->assertTrue( null === SignatureVerifier::parse_dictionary( $invalid ) || null === SignatureVerifier::parse_signature_input( $invalid ), $invalid );
		}
		$this->assertNull( SignatureVerifier::parse_signature_input( 'sig1=(@method)' ), 'Components are strings' );
		$this->assertNull( SignatureVerifier::signature_base( [ [ 'content-type', [ 'sf' => [ 'type' => 'boolean', 'value' => true ] ] ] ], '()', static fn() => 'x' ), 'Component parameters are not supported' );
		$this->assertNull( SignatureVerifier::signature_base( [ [ '@method', [] ], [ '@method', [] ] ], '()', static fn() => 'GET' ), 'Repeated component' );
	}

	// ---------------------------------------------------------------------------------------
	// End to end through the REST API.
	// ---------------------------------------------------------------------------------------

	public function test_off_by_default_ignores_signatures(): void {
		$this->assertSame( 'off', SignatureVerifier::mode() );
		$this->assertSame( 201, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'tamper' => true ] ) )->get_status(), 'Off: an invalid signature is not checked' );
		$this->assertSame( [], SignatureVerifier::last_result() );
	}

	public function test_when_present_allows_unsigned_and_verifies_signed_requests(): void {
		$this->set_settings( [ 'signature_verification' => 'when_present' ] );

		$this->assertSame( 201, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'unsigned' => true ] ) )->get_status() );
		$this->assertSame( 'unsigned', SignatureVerifier::last_result()['result'] );

		$created = $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'headers' => [ 'idempotency-key' => 'idem-1' ] ] ) );
		$this->assertSame( 201, $created->get_status() );
		$last = SignatureVerifier::last_result();
		$this->assertSame( [ 'verified', 'key-a', 'platform.example' ], [ $last['result'], $last['kid'], $last['host'] ] );

		// GET: no body, so no Content-Digest to cover.
		$id = $created->get_data()['id'];
		$this->assertSame( 200, $this->dispatch( $this->signed( 'GET', self::ROUTE . '/' . $id, null ) )->get_status() );
		$this->assertSame( 200, $this->dispatch( $this->signed( 'GET', self::ROUTE . '/' . $id, null, [ 'query' => 'a=1' ] ) )->get_status(), '@query covered' );

		$this->assert_error( 'signature_invalid', 401, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'tamper' => true ] ) ), 'When present: an invalid signature is rejected' );
		$this->assertCount( 1, $this->fetched, 'The profile was fetched once and cached (Cache-Control max-age=86400).' );
	}

	public function test_required_rejects_unsigned_requests(): void {
		$this->set_settings( [ 'signature_verification' => 'required' ] );
		$this->assert_error( 'signature_missing', 401, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'unsigned' => true ] ) ) );

		$half = $this->signed( 'POST', self::ROUTE, $this->create_body() );
		$half->remove_header( 'signature' );
		$this->assert_error( 'signature_missing', 401, $this->dispatch( $half ), 'Signature-Input without Signature' );

		$other_label = $this->signed( 'POST', self::ROUTE, $this->create_body() );
		$other_label->set_header( 'signature', 'sig2=:' . base64_encode( str_repeat( 'a', 64 ) ) . ':' );
		$this->assert_error( 'signature_missing', 401, $this->dispatch( $other_label ), 'No matching label' );

		$garbage = $this->signed( 'POST', self::ROUTE, $this->create_body() );
		$garbage->set_header( 'signature-input', 'sig1=not a list' );
		$this->assert_error( 'signature_invalid', 401, $this->dispatch( $garbage ) );

		$this->assertSame( 201, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body() ) )->get_status() );
		$this->assertSame( 'signature_invalid', SignatureVerifier::last_result()['last_failure']['result'], 'The last rejection is kept after a success' );
	}

	public function test_the_api_key_or_oauth_check_still_applies(): void {
		$this->set_settings( [ 'signature_verification' => 'required' ] );
		$response = $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'api_key' => null ] ) );
		$this->assertSame( 401, $response->get_status(), 'A valid signature does not replace the API key' );
		$this->assertNotSame( 'verified', SignatureVerifier::last_result()['result'] ?? '', 'Credentials are checked first' );

		$this->assertSame( 401, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'api_key' => 'wrong' ] ) )->get_status() );
	}

	public function test_every_published_key_is_trusted(): void {
		$this->set_settings( [ 'signature_verification' => 'required' ] );
		$this->serve_keys( [ 'key-a', 'key-b', 'key-c' ] );
		foreach ( [ 'key-a', 'key-b', 'key-c' ] as $kid ) {
			$this->assertSame( 201, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'key' => $kid ] ) )->get_status(), $kid );
			$this->assertSame( $kid, SignatureVerifier::last_result()['kid'] );
		}
		$this->assertCount( 1, $this->fetched );
	}

	public function test_unknown_key_refetches_the_profile_once_then_rejects(): void {
		$this->set_settings( [ 'signature_verification' => 'required' ] );
		$this->assertSame( 201, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body() ) )->get_status() );
		$this->assertCount( 1, $this->fetched );

		// Rotation: the platform publishes key-b after this store cached its profile.
		$this->serve_keys( [ 'key-a', 'key-b' ] );
		$this->age_profile_cache();
		$this->assertSame( 201, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'key' => 'key-b' ] ) )->get_status(), 'Re-fetched, then verified' );
		$this->assertCount( 2, $this->fetched );

		// An unknown kid: one re-fetch, then 401 key_not_found.
		$this->age_profile_cache();
		$this->assert_error( 'key_not_found', 401, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'key' => 'key-x' ] ) ) );
		$this->assertCount( 2, $this->fetched, 'Within 30 s of the last forced re-fetch the cache is used' );

		delete_transient( 'cucp_sig_refetch_' . md5( self::PROFILE ) );
		$this->age_profile_cache();
		$this->assert_error( 'key_not_found', 401, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'key' => 'key-x' ] ) ) );
		$this->assertCount( 3, $this->fetched, 'Re-fetched once before rejecting' );
		$this->assertSame( [ 'key_not_found', 'key-x' ], [ SignatureVerifier::last_result()['result'], SignatureVerifier::last_result()['kid'] ] );
	}

	public function test_a_just_fetched_profile_is_not_fetched_again(): void {
		$this->set_settings( [ 'signature_verification' => 'required' ] );
		$this->assert_error( 'signature_invalid', 401, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'tamper' => true ] ) ) );
		$this->assertCount( 1, $this->fetched );
	}

	public function test_failed_checks(): void {
		$this->set_settings( [ 'signature_verification' => 'required' ] );

		$response = $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'tamper' => true ] ) );
		$this->assert_error( 'signature_invalid', 401, $response, 'Bad signature' );
		$this->assertStringContainsString( 'kid=key-a', $response->get_data()['message'] );

		$this->assert_error( 'digest_mismatch', 400, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'digest' => 'sha-256=:' . base64_encode( hash( 'sha256', 'other', true ) ) . ':' ] ) ), 'Digest of other bytes, signed' );

		$tampered = $this->signed( 'POST', self::ROUTE, $this->create_body() );
		$tampered->set_body( (string) wp_json_encode( $this->create_body() ) );
		$this->assert_error( 'digest_mismatch', 400, $this->dispatch( $tampered ), 'Body changed after signing' );

		$this->assert_error( 'signature_invalid', 401, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'components' => [ '@method', '@authority', '@path', 'content-type', 'ucp-agent' ] ] ) ), 'content-digest not covered' );
		$this->assert_error( 'signature_invalid', 401, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'headers' => [ 'idempotency-key' => 'k' ], 'components' => [ '@method', '@authority', '@path', 'content-digest', 'content-type', 'ucp-agent' ] ] ) ), 'idempotency-key not covered' );
		$this->assert_error( 'signature_invalid', 401, $this->dispatch( $this->signed( 'GET', self::ROUTE . '/x', null, [ 'query' => 'a=1', 'components' => [ '@method', '@authority', '@path', 'ucp-agent' ] ] ) ), '@query not covered' );

		$this->assert_error( 'signature_invalid', 401, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'params' => ';tag="other"' ] ) ), 'Unknown tag' );
		$this->assert_error( 'signature_invalid', 401, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'params' => ';tag="web-bot-auth"' ] ) ), 'web-bot-auth keyid must be the thumbprint' );

		$this->assert_error( 'key_not_found', 401, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'agent' => null ] ) ), 'No UCP-Agent: no key source' );
		$this->assert_error( 'invalid_profile_url', 400, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'agent' => 'profile="https://evil.example/.well-known/ucp"' ] ) ), 'Untrusted host' );
		$this->assertSame( 'invalid_profile_url', SignatureVerifier::last_result()['result'] );
		$this->assertNotContains( 'https://evil.example/.well-known/ucp', $this->fetched );
	}

	public function test_web_bot_auth_with_a_thumbprint_keyid(): void {
		$this->set_settings( [ 'signature_verification' => 'required' ] );
		$jwk        = self::key( 'key-a' )[1];
		$thumbprint = Auth::jwk_thumbprint( $jwk['x'], $jwk['y'] );
		$this->serve_keys( [], [ [ 'kid' => $thumbprint ] + $jwk ] );
		$this->assertSame( 201, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'kid' => $thumbprint, 'params' => ';tag="web-bot-auth"' ] ) )->get_status() );
	}

	public function test_unsupported_algorithms_are_400(): void {
		$this->set_settings( [ 'signature_verification' => 'required' ] );
		$jwk = self::key( 'key-a' )[1];
		$this->serve_keys(
			[ 'key-a' ],
			[
				[ 'kid' => 'ed', 'kty' => 'OKP', 'crv' => 'Ed25519', 'x' => 'JrQLj5P_89iXES9-vFgrIy29clF9CC_oPPsw3c5D0bs' ],
				[ 'kid' => 'p384', 'alg' => 'ES384', 'crv' => 'P-384' ] + $jwk,
			]
		);
		$this->assert_error( 'algorithm_unsupported', 400, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'kid' => 'ed' ] ) ), 'Ed25519 key' );
		$this->assert_error( 'algorithm_unsupported', 400, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'kid' => 'p384' ] ) ), 'P-384 key' );
		$this->assert_error( 'algorithm_unsupported', 400, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'params' => ';alg="rsa-pss-sha512"' ] ) ), 'alg parameter' );
		$this->assertSame( 201, $this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'params' => ';alg="ecdsa-p256-sha256"' ] ) )->get_status(), 'alg ecdsa-p256-sha256' );
	}

	public function test_profile_keys_keep_public_members_only(): void {
		$keys = AgentProfile::signing_keys(
			[
				'signing_keys' => [
					[ 'kid' => 'a', 'kty' => 'EC', 'crv' => 'P-256', 'x' => 'x', 'y' => 'y', 'd' => 'secret' ],
					[ 'kty' => 'EC' ],
					'not a key',
				],
			]
		);
		$this->assertCount( 1, $keys );
		$this->assertArrayNotHasKey( 'd', $keys[0] );
		$this->assertSame( 'b', AgentProfile::signing_keys( [ 'keys' => [ [ 'kid' => 'b', 'kty' => 'EC' ] ] ] )[0]['kid'], 'JWK Set keys[] when signing_keys[] is absent' );
	}

	public function test_overview_health_check_shows_mode_and_last_result(): void {
		$check = Diagnostics::signature_check();
		$this->assertSame( 'ok', $check['status'] );
		$this->assertStringContainsString( 'Off', $check['message'] );

		$this->set_settings( [ 'signature_verification' => 'when_present' ] );
		$this->assertStringContainsString( 'No request checked yet', Diagnostics::signature_check()['message'] );

		$this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'unsigned' => true ] ) );
		$this->assertSame( 'warning', Diagnostics::signature_check()['status'], 'Unsigned traffic while verifying' );

		$this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body() ) );
		$check = Diagnostics::signature_check();
		$this->assertSame( 'ok', $check['status'] );
		$this->assertStringContainsString( 'Verify when present', $check['message'] );
		$this->assertStringContainsString( 'key-a', $check['message'] );
		$this->assertStringContainsString( 'platform.example', $check['message'] );

		$this->dispatch( $this->signed( 'POST', self::ROUTE, $this->create_body(), [ 'tamper' => true ] ) );
		$check = Diagnostics::signature_check();
		$this->assertSame( 'fail', $check['status'] );
		$this->assertStringContainsString( 'signature_invalid', $check['message'] );
	}
}
