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

	public function test_http_profiles_only_in_sandbox(): void {
		$this->profiles['http://localhost:8285/profiles/agent.json'] = [ 200, self::profile( '2026-04-08' ) ];
		$this->assertSame( 201, $this->create( 'profile="http://localhost:8285/profiles/agent.json"' )->get_status() );

		$this->set_settings( [ 'environment' => 'production' ] );
		$_SERVER['HTTPS'] = 'on'; // The store itself is on HTTPS; only the profile URL is not.
		$response         = $this->create( 'profile="http://localhost:8285/profiles/agent.json"' );
		unset( $_SERVER['HTTPS'] );
		$this->assertSame( 'invalid_profile_url', $response->get_data()['code'] );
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
