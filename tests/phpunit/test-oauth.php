<?php
/**
 * Review round 3, finding 3: OAuth 2.0 client credentials. Google may send
 * "Authorization: Bearer <access token>" instead of X-API-Key; both are accepted.
 * https://developers.google.com/merchant/ucp/guides/overview/authentication
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Admin\Settings;
use Coalition\GoogleUCP\OAuth;
use Coalition\GoogleUCP\Secrets;

class Test_OAuth extends Cucp_Test_Case {

	/** @var array{client_id: string, client_secret: string} */
	private array $client;

	public function set_up(): void {
		parent::set_up();
		$this->client = OAuth::rotate_client();
	}

	/**
	 * POST /ucp/v1/oauth/token.
	 *
	 * @param array       $params Body parameters.
	 * @param string      $format form or json.
	 * @param string|null $basic  "id:secret" for an HTTP Basic header, or null.
	 * @return WP_REST_Response
	 */
	private function token_request( array $params, string $format = 'form', ?string $basic = null ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/ucp/v1' . OAuth::ROUTE );
		if ( 'json' === $format ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		} else {
			$request->set_header( 'content-type', 'application/x-www-form-urlencoded' );
			$request->set_body_params( $params );
		}
		if ( null !== $basic ) {
			$request->set_header( 'authorization', 'Basic ' . base64_encode( $basic ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		return rest_get_server()->dispatch( $request );
	}

	/** A valid access token (body credentials, form data). */
	private function token(): string {
		$response = $this->token_request(
			[
				'grant_type'    => 'client_credentials',
				'client_id'     => $this->client['client_id'],
				'client_secret' => $this->client['client_secret'],
			]
		);
		$this->assertSame( 200, $response->get_status() );
		return (string) $response->get_data()['access_token'];
	}

	/** GET a checkout session with only a bearer token (no X-API-Key). */
	private function get_with_bearer( string $session_id, string $token ): WP_REST_Response {
		return $this->rest( 'GET', '/ucp/v1/checkout-sessions/' . $session_id, [], null, [ 'authorization' => 'Bearer ' . $token ] );
	}

	public function test_basic_client_auth_with_form_body_issues_a_bearer_token(): void {
		$response = $this->token_request( [ 'grant_type' => 'client_credentials' ], 'form', $this->client['client_id'] . ':' . $this->client['client_secret'] );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'Bearer', $data['token_type'] );
		$this->assertSame( 3600, $data['expires_in'] );
		$this->assertGreaterThanOrEqual( 40, strlen( $data['access_token'] ) );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] ?? '' );

		$session = $this->create_ready_session();
		$this->assertSame( 200, $this->get_with_bearer( $session['id'], $data['access_token'] )->get_status(), 'The token authenticates UCP requests.' );
	}

	public function test_body_credentials_as_json_also_work(): void {
		$response = $this->token_request(
			[
				'grant_type'    => 'client_credentials',
				'client_id'     => $this->client['client_id'],
				'client_secret' => $this->client['client_secret'],
			],
			'json'
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Bearer', $response->get_data()['token_type'] );
	}

	public function test_token_endpoint_errors_follow_rfc_6749(): void {
		$wrong = $this->token_request( [ 'grant_type' => 'client_credentials' ], 'form', $this->client['client_id'] . ':wrong-secret' );
		$this->assertSame( 401, $wrong->get_status() );
		$this->assertSame( 'invalid_client', $wrong->get_data()['error'] );
		$this->assertStringStartsWith( 'Basic', $wrong->get_headers()['WWW-Authenticate'] ?? '' );

		$grant = $this->token_request( [ 'grant_type' => 'password' ], 'form', $this->client['client_id'] . ':' . $this->client['client_secret'] );
		$this->assertSame( 400, $grant->get_status() );
		$this->assertSame( 'unsupported_grant_type', $grant->get_data()['error'] );

		$missing = $this->token_request( [], 'form', $this->client['client_id'] . ':' . $this->client['client_secret'] );
		$this->assertSame( 'invalid_request', $missing->get_data()['error'] );

		$both = $this->token_request(
			[
				'grant_type' => 'client_credentials',
				'client_id'  => $this->client['client_id'],
			],
			'form',
			$this->client['client_id'] . ':' . $this->client['client_secret']
		);
		$this->assertSame( 400, $both->get_status() );
		$this->assertSame( 'invalid_request', $both->get_data()['error'], 'Only one client authentication method per request.' );

		OAuth::remove_client();
		$none = $this->token_request( [ 'grant_type' => 'client_credentials' ], 'form', $this->client['client_id'] . ':' . $this->client['client_secret'] );
		$this->assertSame( 401, $none->get_status() );
	}

	public function test_tokens_and_secrets_are_stored_as_hashes_only(): void {
		global $wpdb;
		$token = $this->token();
		$rows  = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}cucp_oauth_tokens", ARRAY_A );
		$this->assertCount( 1, $rows );
		$this->assertStringNotContainsString( $token, (string) wp_json_encode( $rows ) );
		$this->assertSame( 64, strlen( $rows[0]['token_hash'] ) );
		$this->assertStringNotContainsString( $this->client['client_secret'], (string) wp_json_encode( get_option( Secrets::OPTION ) ) );
	}

	public function test_expired_or_revoked_tokens_are_refused(): void {
		global $wpdb;
		$session = $this->create_ready_session();
		$token   = $this->token();
		$wpdb->query( "UPDATE {$wpdb->prefix}cucp_oauth_tokens SET expires_at = '2000-01-01 00:00:00'" );
		$expired = $this->get_with_bearer( $session['id'], $token );
		$this->assertSame( 401, $expired->get_status() );
		$this->assertSame( 1, OAuth::cleanup(), 'Expired tokens are removed by the retention job.' );

		$token = $this->token();
		OAuth::rotate_client();
		$this->assertSame( 401, $this->get_with_bearer( $session['id'], $token )->get_status(), 'Rotating the secret revokes every token.' );
	}

	public function test_token_lifetime_comes_from_the_security_tab(): void {
		$this->set_settings( [ 'oauth_token_lifetime' => 600 ] );
		$response = $this->token_request( [ 'grant_type' => 'client_credentials' ], 'form', $this->client['client_id'] . ':' . $this->client['client_secret'] );
		$this->assertSame( 600, $response->get_data()['expires_in'] );
	}

	public function test_token_lifetime_saved_from_the_security_tab_form_reaches_the_token_endpoint(): void {
		$user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $user )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $user );
		$settings = new Settings();
		$settings->register_settings();

		// The field is in the Setup tab's form (Advanced), under the cucp_auth option.
		$_GET['tab'] = 'setup';
		ob_start();
		$settings->render_page();
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );
		$this->assertMatchesRegularExpression( '#<form method="post" action="[^"]*admin-post\.php" class="cucp-settings-form">#', $html );
		$form_start = (int) strpos( $html, 'class="cucp-settings-form"' );
		$form       = substr( $html, $form_start, (int) strpos( $html, '</form>', $form_start ) - $form_start );
		$this->assertStringContainsString( 'name="cucp_auth[oauth_token_lifetime]"', $form, 'The lifetime field is in the Setup form.' );
		$this->assertStringContainsString( 'name="cucp_tab" value="setup"', $html );

		$basic = $this->client['client_id'] . ':' . $this->client['client_secret'];
		$cases = [
			'300'    => 300,
			'100'    => 300,
			'999999' => DAY_IN_SECONDS,
			''       => DAY_IN_SECONDS,
		];
		foreach ( $cases as $posted => $expected ) {
			// What the Setup tab's save handler does with the posted form.
			$settings->save_tab(
				'setup',
				[
					'cucp_auth' => [
						'oauth_token_lifetime'   => (string) $posted,
						'signature_verification' => 'off',
					],
				]
			);

			$this->assertSame( $expected, get_option( 'cucp_auth' )['oauth_token_lifetime'], "Stored for '$posted'." );
			$response = $this->token_request( [ 'grant_type' => 'client_credentials' ], 'form', $basic );
			$this->assertSame( $expected, $response->get_data()['expires_in'], "expires_in for '$posted' (an empty field keeps the stored value)." );
		}
	}

	public function test_x_api_key_keeps_working_and_either_credential_is_enough(): void {
		$session = $this->create_ready_session();
		$route   = '/ucp/v1/checkout-sessions/' . $session['id'];

		$this->assertSame( 200, $this->rest( 'GET', $route )->get_status(), 'X-API-Key alone.' );
		$this->assertSame( 200, $this->rest( 'GET', $route, [], self::API_KEY, [ 'authorization' => 'Bearer not-a-token' ] )->get_status(), 'A valid key is enough.' );

		$bad = $this->get_with_bearer( $session['id'], 'not-a-token' );
		$this->assertSame( 401, $bad->get_status() );
		$this->assertSame( 401, $this->rest( 'GET', $route, [], null )->get_status(), 'No credential at all.' );

		// Only OAuth configured (no API key): bearer tokens work, keys are refused.
		Secrets::update( [ 'api_key_hash' => '' ] );
		$this->assertSame( 200, $this->get_with_bearer( $session['id'], $this->token() )->get_status() );
		$this->assertSame( 401, $this->rest( 'GET', $route )->get_status() );
	}

	public function test_the_token_endpoint_needs_https(): void {
		unset( $_SERVER['HTTPS'] );
		$response = $this->token_request( [ 'grant_type' => 'client_credentials' ], 'form', $this->client['client_id'] . ':' . $this->client['client_secret'] );
		$this->assertSame( 403, $response->get_status() );
	}

	public function test_basic_auth_on_the_token_endpoint_is_not_taken_for_a_wordpress_application_password(): void {
		$app_password_error = new WP_Error( 'invalid_username', 'Unknown username.' );
		$original_uri       = $_SERVER['REQUEST_URI'] ?? null;

		$_SERVER['REQUEST_URI'] = '/wp-json/ucp/v1/oauth/token';
		$this->assertNull( OAuth::allow_client_basic_auth( $app_password_error ) );
		$other = new WP_Error( 'rest_cookie_invalid_nonce', 'x' );
		$this->assertSame( $other, OAuth::allow_client_basic_auth( $other ), 'Other errors are kept.' );

		$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/users/me';
		$this->assertSame( $app_password_error, OAuth::allow_client_basic_auth( $app_password_error ), 'Other routes are untouched.' );
		if ( null === $original_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $original_uri;
		}
	}
}
