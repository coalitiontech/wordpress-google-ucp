<?php
/**
 * Discovery profile.
 *
 * CHARACTERIZATION test: pins today's (non-spec) profile shape. It is rewritten with the profile
 * rework (docs/ucp-status.md, rank 7). Do not treat it as proof of spec compliance.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Auth;
use Coalition\GoogleUCP\Discovery;

class Test_Discovery extends Cucp_Test_Case {

	public function test_profile_has_ucp_2026_04_08_shape(): void {
		if ( ! Auth::generate_and_save_keypair() ) {
			$this->markTestSkipped( 'OpenSSL cannot create keys here. Define CUCP_OPENSSL_CONFIG.' );
		}

		$profile = ( new Discovery( new Auth() ) )->get_profile_data();
		$this->assertSame( '2026-04-08', $profile['ucp']['version'] );
		$this->assertArrayHasKey( 'dev.ucp.shopping.checkout', $profile['ucp']['capabilities'] );
		$this->assertArrayHasKey( 'dev.ucp.shopping.order', $profile['ucp']['capabilities'] );
		$this->assertArrayNotHasKey( 'dev.ucp.shopping.cart', $profile['ucp']['capabilities'] );
		$this->assertSame( untrailingslashit( rest_url( 'ucp/v1' ) ), $profile['ucp']['services']['dev.ucp.shopping'][0]['endpoint'] );
		$this->assertSame( 'gpay', $profile['ucp']['payment_handlers']['com.google.pay'][0]['id'] );
		$this->assertNotEmpty( $profile['signing_keys'] );
	}
}
