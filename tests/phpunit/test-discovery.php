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

	public function test_profile_has_todays_shape(): void {
		if ( ! Auth::generate_and_save_keypair() ) {
			$this->markTestSkipped( 'OpenSSL cannot create keys here. Define CUCP_OPENSSL_CONFIG.' );
		}

		$profile = ( new Discovery( new Auth() ) )->get_profile_data();

		$this->assertSame( '2026-04-08', $profile['version'] );
		$this->assertContains( 'checkout', $profile['capabilities'] );
		$this->assertContains( 'order', $profile['capabilities'] );
		$this->assertSame( rest_url( 'ucp/v1' ), $profile['service']['base_url'] );
		$this->assertSame( 'google_pay', $profile['payment_handlers'][0]['id'] );
		$this->assertNotEmpty( $profile['keys']['keys'] );
	}
}
