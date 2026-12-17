<?php
/**
 * Auth / signing keys.
 *
 * CHARACTERIZATION tests: they pin today's RSA-2048 / RS256 behaviour. Google/UCP require ES256
 * (EC P-256). These tests are replaced in the auth rework (docs/ucp-status.md, rank 4).
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Auth;

class Test_Auth extends Cucp_Test_Case {

	public function set_up(): void {
		parent::set_up();
		// Keys live in an option, rolled back after each test.
		if ( ! Auth::generate_and_save_keypair() ) {
			$this->markTestSkipped( 'OpenSSL cannot create keys here. Define CUCP_OPENSSL_CONFIG (path to openssl.cnf).' );
		}
	}

	public function test_openssl_config_constant_is_picked_up_when_defined(): void {
		if ( ! defined( 'CUCP_OPENSSL_CONFIG' ) ) {
			$this->markTestSkipped( 'No openssl.cnf found by the bootstrap on this machine.' );
		}
		$options = Auth::openssl_options( [ 'private_key_bits' => 2048 ] );
		$this->assertSame( CUCP_OPENSSL_CONFIG, $options['config'] );
		$this->assertSame( 2048, $options['private_key_bits'] );
	}

	public function test_generates_rsa_2048_keypair_and_public_jwk(): void {
		$jwks = ( new Auth() )->get_public_jwks();
		$key  = $jwks['keys'][0] ?? [];

		$this->assertNotEmpty( $key['kid'] ?? '' );
		$this->assertSame( 'RSA', $key['kty'] );
		$this->assertSame( 'RS256', $key['alg'] );
		$this->assertNotEmpty( $key['n'] );
		$this->assertNotEmpty( $key['e'] );
		$this->assertArrayNotHasKey( 'd', $key, 'The private exponent must never be published.' );
	}

	public function test_signs_payload_with_rs256(): void {
		$signature = ( new Auth() )->sign_payload( wp_json_encode( [ 'event' => 'ORDER_CREATED' ] ) );
		$this->assertGreaterThan( 200, strlen( $signature ) );
	}
}
