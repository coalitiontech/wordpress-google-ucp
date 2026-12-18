<?php
/**
 * Version negotiation via the UCP-Agent platform profile.
 * https://ucp.dev/2026-04-08/specification/overview/ (Negotiation, Request-Time Validation)
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\AgentProfile;

class Test_Agent_Profile extends Cucp_Test_Case {

	/**
	 * Fake platform profiles: URL => [ status, body, cache-control ].
	 *
	 * @var array<string, array{0: int, 1: string, 2?: string}>
	 */
	private array $profiles = [];

	/**
	 * Fetches made.
	 *
	 * @var string[]
	 */
	private array $fetched = [];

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
				[ $status, $body ] = $this->profiles[ $url ];
				$this->assertSame( 0, $args['redirection'], 'Redirects are never followed.' );
				return [
					'headers'  => [ 'cache-control' => $this->profiles[ $url ][2] ?? 'public, max-age=120' ],
					'body'     => $body,
					'response' => [ 'code' => $status, 'message' => '' ],
					'cookies'  => [],
				];
			},
			20,
			3
		);
	}

	/**
	 * Settings with the fake platform's hosts trusted (unless a test sets its own list).
	 *
	 * @param array $overrides Settings to override.
	 */
	protected function set_settings( array $overrides ): void {
		parent::set_settings( $overrides + [ 'agent_profile_hosts' => 'platform.example' ] );
	}

	/**
	 * Create a session with a UCP-Agent header.
	 *
	 * @param string|null $agent Header value, or null for none.
	 * @return WP_REST_Response
	 */
	private function create( ?string $agent ): WP_REST_Response {
		$product = $this->create_virtual_product();
		return $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => [ [ 'item' => [ 'id' => (string) $product->get_id() ], 'quantity' => 1 ] ] ], self::API_KEY, null === $agent ? [] : [ 'ucp-agent' => $agent ] );
	}

	/**
	 * A profile body declaring a version.
	 *
	 * @param string $version Version.
	 * @return string
	 */
	private static function profile( string $version ): string {
		return (string) wp_json_encode( [ 'ucp' => [ 'version' => $version ] ] );
	}

	public function test_supported_version_proceeds_and_the_profile_is_cached(): void {
		$this->profiles['https://platform.example/.well-known/ucp'] = [ 200, self::profile( '2026-04-08' ) ];
		$this->assertSame( 201, $this->create( 'profile="https://platform.example/.well-known/ucp"' )->get_status() );
		$this->assertSame( 201, $this->create( 'profile="https://platform.example/.well-known/ucp"' )->get_status() );
		$this->assertCount( 1, $this->fetched, 'The second request used the cached profile.' );
	}

	public function test_unsupported_version_is_422_version_unsupported(): void {
		$this->profiles['https://platform.example/new'] = [ 200, self::profile( '2099-01-01' ) ];
		$response = $this->create( 'profile="https://platform.example/new"' );
		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'version_unsupported', $response->get_data()['code'] );
		$this->assertStringContainsString( '2026-04-08', $response->get_data()['message'] );
	}

	public function test_unreachable_malformed_and_invalid_profiles(): void {
		$this->profiles['https://platform.example/down']   = [ 503, '' ];
		$this->profiles['https://platform.example/moved']  = [ 301, '' ];
		$this->profiles['https://platform.example/broken'] = [ 200, '{"ucp":{}}' ];

		$this->assertSame( 424, $this->create( 'profile="https://platform.example/down"' )->get_status() );
		$this->assertSame( 'profile_unreachable', $this->create( 'profile="https://platform.example/moved"' )->get_data()['code'], 'A redirect is not followed.' );
		$this->assertSame( 'profile_malformed', $this->create( 'profile="https://platform.example/broken"' )->get_data()['code'] );
		$this->assertSame( 'invalid_profile_url', $this->create( 'agent="x"' )->get_data()['code'] );
	}

	public function test_profiles_are_fetched_over_https_from_trusted_hosts_only_in_every_environment(): void {
		$this->profiles['http://platform.example/agent.json']  = [ 200, self::profile( '2026-04-08' ) ];
		$this->profiles['https://evil.example/agent.json']     = [ 200, self::profile( '2026-04-08' ) ];
		$this->profiles['https://api.platform.example/a.json'] = [ 200, self::profile( '2026-04-08' ) ];

		foreach ( [ 'sandbox' => true, 'production' => false ] as $environment => $stripe_test ) {
			WC_Stripe_Mode::$test = $stripe_test;
			$this->set_settings( [ 'environment' => $environment, 'agent_profile_hosts' => 'platform.example, *.platform.example' ] );
			$this->assertSame( 'invalid_profile_url', $this->create( 'profile="http://platform.example/agent.json"' )->get_data()['code'], "$environment: HTTP refused" );
			$this->assertSame( 'invalid_profile_url', $this->create( 'profile="https://evil.example/agent.json"' )->get_data()['code'], "$environment: untrusted host" );
			$this->assertSame( 'invalid_profile_url', $this->create( 'profile="https://platform.example:8443/agent.json"' )->get_data()['code'], "$environment: other port" );
			$this->assertSame( 'invalid_profile_url', $this->create( 'profile="https://user:pw@platform.example/agent.json"' )->get_data()['code'], "$environment: user info" );
			$this->assertSame( 201, $this->create( 'profile="https://api.platform.example/a.json"' )->get_status(), "$environment: wildcard subdomain" );
		}
		$this->assertSame( [ 'https://api.platform.example/a.json' ], $this->fetched, 'Refused URLs are never fetched.' );
	}

	public function test_fetch_refuses_private_addresses_and_limits_the_size(): void {
		$seen = [];
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$seen ) {
				$seen[] = $args;
				return $pre;
			},
			5,
			3
		);
		$this->set_settings( [ 'agent_profile_hosts' => 'localhost.platform.example' ] );
		$this->create( 'profile="https://localhost.platform.example/p.json"' );
		$this->assertNotEmpty( $seen );
		$this->assertTrue( $seen[0]['reject_unsafe_urls'], 'wp_safe_remote_get: no private or loopback addresses.' );
		$this->assertSame( AgentProfile::MAX_BYTES, $seen[0]['limit_response_size'] );
		$this->assertSame( 0, $seen[0]['redirection'] );
	}

	public function test_trusted_host_list_parsing_and_default(): void {
		$this->assertSame( [ 'ucp.goog', '*.ucp.goog', 'google.com', '*.google.com', '*.googleapis.com' ], AgentProfile::parse_hosts( AgentProfile::DEFAULT_HOSTS ) );
		$this->assertSame( AgentProfile::DEFAULT_HOSTS, \Coalition\GoogleUCP\Options::defaults()['agent_profile_hosts'] );
		$this->assertSame( [ 'a.example', '*.b.example' ], AgentProfile::parse_hosts( "A.Example., *.b.example\n bad_host, http://x.example, 10.0.0.1, *" ) );
		$this->set_settings( [ 'agent_profile_hosts' => AgentProfile::DEFAULT_HOSTS ] );
		$this->assertTrue( AgentProfile::host_trusted( 'ucp.goog' ) );
		$this->assertTrue( AgentProfile::host_trusted( 'shopping.google.com' ) );
		$this->assertTrue( AgentProfile::host_trusted( 'google.com' ) );
		$this->assertFalse( AgentProfile::host_trusted( 'evilgoogle.com' ) );
		$this->assertFalse( AgentProfile::host_trusted( 'google.com.evil.example' ) );
	}

	public function test_header_absent_and_modes(): void {
		$this->assertSame( 201, $this->create( null )->get_status(), 'Default: no header, no check.' );

		$this->set_settings( [ 'agent_profile_check' => 'required' ] );
		$this->assertSame( 400, $this->create( null )->get_status() );

		$this->set_settings( [ 'agent_profile_check' => 'off' ] );
		$this->assertSame( 201, $this->create( 'profile="https://platform.example/never-fetched"' )->get_status() );
		$this->assertSame( [], $this->fetched );
	}

	public function test_header_parsing_and_cache_ttl(): void {
		$this->assertSame( 'https://a.example/p.json', AgentProfile::profile_url( 'profile="https://a.example/p.json"' ) );
		$this->assertSame( 'https://a.example/p.json', AgentProfile::profile_url( 'v=1, profile="https://a.example/p.json"' ) );
		$this->assertNull( AgentProfile::profile_url( 'profile=https://a.example' ) );
		$this->assertSame( 60, AgentProfile::ttl( 'public, max-age=5' ), 'TTL floor of 60 s.' );
		$this->assertSame( 600, AgentProfile::ttl( 'public, max-age=600' ) );
		$this->assertSame( DAY_IN_SECONDS, AgentProfile::ttl( 'max-age=99999999' ) );
	}
}
