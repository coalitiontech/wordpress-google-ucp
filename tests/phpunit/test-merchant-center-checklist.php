<?php
/**
 * Overview tab: Merchant Center setup checklist (manual items such as return policy and
 * customer support, which the plugin cannot read from Merchant Center).
 * https://developers.google.com/merchant/ucp/guides/overview/merchant-center
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Admin\MerchantCenterChecklist;

class Test_Merchant_Center_Checklist extends Cucp_Test_Case {

	public function set_up(): void {
		parent::set_up();
		delete_option( MerchantCenterChecklist::OPTION );
		global $wp_settings_errors;
		$wp_settings_errors = [];
	}

	public function tear_down(): void {
		$_POST    = [];
		$_REQUEST = [];
		parent::tear_down();
	}

	/**
	 * Log in a user with or without manage_woocommerce.
	 *
	 * @param bool $manager Grant manage_woocommerce.
	 * @return int User id.
	 */
	private function login( bool $manager ): int {
		$user = self::factory()->user->create( [ 'role' => $manager ? 'administrator' : 'subscriber' ] );
		if ( $manager ) {
			get_user_by( 'id', $user )->add_cap( 'manage_woocommerce' );
		}
		wp_set_current_user( $user );
		return $user;
	}

	/**
	 * Post the checklist form with a valid nonce.
	 *
	 * @param string[] $checked Ticked keys.
	 */
	private function post( array $checked ): void {
		$_POST    = [
			'cucp_mc_checklist_save'  => '1',
			'cucp_mc_checklist_nonce' => wp_create_nonce( MerchantCenterChecklist::NONCE ),
			'cucp_mc_checklist'       => $checked,
		];
		$_REQUEST = $_POST;
		MerchantCenterChecklist::handle_post();
	}

	public function test_return_policy_and_customer_support_are_on_the_list(): void {
		$items = MerchantCenterChecklist::items();
		$this->assertArrayHasKey( 'return_policy', $items );
		$this->assertArrayHasKey( 'customer_support', $items );
		$this->assertSame( array_keys( $items ), MerchantCenterChecklist::open_items(), 'Nothing is confirmed by default.' );
	}

	public function test_ticked_items_are_stored_with_user_and_time(): void {
		$user = $this->login( true );
		$this->post( [ 'return_policy', 'customer_support', 'bogus' ] );

		$state = MerchantCenterChecklist::state();
		$this->assertSame( [ 'return_policy', 'customer_support' ], array_keys( $state ) );
		$this->assertSame( $user, $state['return_policy']['user'] );
		$this->assertGreaterThan( 0, $state['return_policy']['time'] );
		$this->assertNotContains( 'return_policy', MerchantCenterChecklist::open_items() );

		// Saving again keeps the first confirmation; unticking removes it.
		update_option( MerchantCenterChecklist::OPTION, [ 'return_policy' => [ 'user' => $user, 'time' => 1000 ], 'customer_support' => [ 'user' => $user, 'time' => 1000 ] ], false );
		$this->post( [ 'return_policy' ] );
		$state = MerchantCenterChecklist::state();
		$this->assertSame( 1000, $state['return_policy']['time'] );
		$this->assertArrayNotHasKey( 'customer_support', $state );
	}

	public function test_users_without_manage_woocommerce_cannot_save(): void {
		$this->login( false );
		$this->post( [ 'return_policy' ] );
		$this->assertSame( [], MerchantCenterChecklist::state() );
	}

	public function test_a_bad_nonce_is_rejected(): void {
		$this->login( true );
		$_POST    = [
			'cucp_mc_checklist_save'  => '1',
			'cucp_mc_checklist_nonce' => 'bad',
			'cucp_mc_checklist'       => [ 'return_policy' ],
		];
		$_REQUEST = $_POST;
		add_filter( 'wp_die_handler', static fn() => static function () {
			throw new RuntimeException( 'wp_die' );
		} );
		try {
			MerchantCenterChecklist::handle_post();
			$this->fail( 'Expected wp_die.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'wp_die', $e->getMessage() );
		}
		$this->assertSame( [], MerchantCenterChecklist::state() );
	}

	public function test_render_shows_items_and_who_confirmed(): void {
		$this->login( true );
		$this->post( [ 'customer_support' ] );
		ob_start();
		MerchantCenterChecklist::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Return policy set in Merchant Center', $html );
		$this->assertStringContainsString( 'Customer support set in Merchant Center', $html );
		$this->assertStringContainsString( 'Confirmed by', $html );
		$this->assertStringContainsString( 'name="cucp_mc_checklist_nonce"', $html );
	}
}
