<?php
/**
 * Steps 2 and 3: secrets at rest, X-API-Key auth, ES256 signing keys and rotation.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Admin\Settings;
use Coalition\GoogleUCP\Auth;
use Coalition\GoogleUCP\Secrets;

class Test_Secrets_And_Keys extends Cucp_Test_Case {

	public function test_legacy_plain_api_key_is_migrated_to_a_hash(): void {
		global $wpdb;
		delete_option( Secrets::OPTION );
		update_option( 'cucp_settings', [ 'api_key' => 'legacy-key-1234', 'environment' => 'sandbox' ] );
		Secrets::maybe_migrate();

		$this->assertArrayNotHasKey( 'api_key', get_option( 'cucp_settings' ) );
		$this->assertTrue( Secrets::verify_api_key( 'legacy-key-1234' ) );
		$this->assertFalse( Secrets::verify_api_key( 'nope' ) );
		$this->assertSame( '1234', Secrets::get( 'api_key_last4' ) );
		$this->assertStringNotContainsString( 'legacy-key-1234', (string) wp_json_encode( get_option( Secrets::OPTION ) ) );
		$this->assertSame( 'off', $wpdb->get_var( "SELECT autoload FROM {$wpdb->options} WHERE option_name='cucp_security'" ) );
	}

	public function test_encryption_round_trip_and_tamper_detection(): void {
		$encrypted = Secrets::encrypt( 'hello' );
		$this->assertStringNotContainsString( 'hello', $encrypted );
		$this->assertSame( 'hello', Secrets::decrypt( $encrypted ) );
		$this->assertNull( Secrets::decrypt( substr( $encrypted, 0, -2 ) . 'AA' ) );
		$this->assertNull( Secrets::decrypt( 'not-encrypted' ) );
		$this->assertFalse( Secrets::key_changed() );
	}

	/**
	 * GET a session with a header.
	 *
	 * @param string $header Header name.
	 * @param string $value  Header value.
	 * @return int HTTP status.
	 */
	private function status_with( string $header, string $value ): int {
		$request = new WP_REST_Request( 'GET', '/ucp/v1/checkout-sessions/unknown' );
		$request->set_header( $header, $value );
		return rest_get_server()->dispatch( $request )->get_status();
	}

	public function test_x_api_key_is_accepted_bearer_is_not_and_no_key_fails_closed(): void {
		$this->assertSame( 404, $this->status_with( 'x-api-key', self::API_KEY ) );
		$this->assertSame( 401, $this->status_with( 'authorization', 'Bearer ' . self::API_KEY ) );
		$this->assertSame( 401, $this->status_with( 'x-api-key', 'wrong' ) );
		delete_option( Secrets::OPTION );
		$this->assertSame( 401, $this->status_with( 'x-api-key', self::API_KEY ), 'No key configured: every request is refused.' );
	}

	public function test_security_tab_shows_a_new_key_once_then_only_its_last_four(): void {
		$user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $user )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $user );
		$_GET['tab'] = 'security';
		$_POST       = [
			'cucp_generate_api_key' => 1,
			'cucp_security_nonce'   => wp_create_nonce( 'cucp_security_action' ),
		];
		$_REQUEST    = $_POST;

		$settings = new Settings();
		$settings->handle_form_actions();
		ob_start();
		$settings->render_page();
		$first = (string) ob_get_clean();

		$_POST    = [];
		$_REQUEST = [];
		ob_start();
		( new Settings() )->render_page();
		$second = (string) ob_get_clean();
		unset( $_GET['tab'] );

		$this->assertStringContainsString( 'shown once', $first );
		$this->assertStringNotContainsString( 'shown once', $second );
		$this->assertStringContainsString( 'Configured: key ending in', $second );
	}

	/**
	 * DER signature from raw r||s.
	 *
	 * @param string $raw 64 bytes.
	 * @return string
	 */
	private function raw_to_der( string $raw ): string {
		$int = static function ( string $i ): string {
			$i = ltrim( $i, "\x00" );
			if ( '' === $i || ord( $i[0] ) > 0x7f ) {
				$i = "\x00" . $i;
			}
			return "\x02" . chr( strlen( $i ) ) . $i;
		};
		$seq = $int( substr( $raw, 0, 32 ) ) . $int( substr( $raw, 32 ) );
		return "\x30" . chr( strlen( $seq ) ) . $seq;
	}

	/**
	 * PEM public key from a P-256 JWK.
	 *
	 * @param array $jwk JWK.
	 * @return string
	 */
	private function jwk_pem( array $jwk ): string {
		$b64 = static fn( string $v ): string => (string) base64_decode( strtr( $v, '-_', '+/' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$der = hex2bin( '3059301306072a8648ce3d020106082a8648ce3d030107034200' ) . "\x04" . $b64( $jwk['x'] ) . $b64( $jwk['y'] );
		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
	}

	public function test_signing_keys_are_encrypted_verify_rotate_and_self_heal(): void {
		global $wpdb;
		update_option( Auth::LEGACY_KEYS_OPTION, [ 'kid' => 'old' ] );
		delete_option( Auth::SIGNING_KEYS_OPTION );
		$auth = new Auth();
		$auth->sign_raw( 'warm-up' );
		$this->assertFalse( get_option( Auth::LEGACY_KEYS_OPTION ), 'Legacy key option removed.' );

		$jwk = $auth->get_public_jwks()[0];
		$this->assertSame( $jwk['kid'], $auth->get_kid() );
		$this->assertSame( [ 'EC', 'P-256', 'ES256' ], [ $jwk['kty'], $jwk['crv'], $jwk['alg'] ] );
		$this->assertArrayNotHasKey( 'd', $jwk, 'Private part never published.' );
		for ( $i = 0; $i < 10; $i++ ) {
			$this->assertSame( 1, openssl_verify( "msg$i", $this->raw_to_der( $auth->sign_raw( "msg$i" ) ), $this->jwk_pem( $jwk ), OPENSSL_ALGO_SHA256 ) );
		}
		$this->assertSame( 'off', $wpdb->get_var( "SELECT autoload FROM {$wpdb->options} WHERE option_name='cucp_signing_keys'" ) );
		$this->assertStringNotContainsString( 'PRIVATE', (string) get_option( Auth::SIGNING_KEYS_OPTION )['keys'][ $jwk['kid'] ]['private'] );

		Auth::generate_and_save_keypair();
		$this->assertCount( 2, $auth->get_public_jwks(), 'Old key stays published after rotation.' );
		$this->assertNotSame( $jwk['kid'], $auth->get_kid() );

		$store = get_option( Auth::SIGNING_KEYS_OPTION );
		$store['keys'][ $store['active'] ]['private'] = 'v1:garbage';
		update_option( Auth::SIGNING_KEYS_OPTION, $store, false );
		$this->assertSame( 64, strlen( $auth->sign_raw( 'x' ) ), 'Undecryptable active key is replaced.' );
	}
}
