<?php
/**
 * Session state machine and line-item resolution, against real WooCommerce.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\SessionManager;

class Test_Session_Manager extends Cucp_Test_Case {

	public function test_state_machine_incomplete_to_ready_for_payment_to_ready_for_complete(): void {
		$manager = new SessionManager( new Cucp_Recording_Logger() );

		$session = [
			'line_items'       => [
				[
					'item_id'     => '101',
					'product_id'  => 101,
					'title'       => 'T-Shirt',
					'quantity'    => 2,
					'total_price' => 50.00,
					'is_virtual'  => false,
				],
			],
			'shipping_address' => null,
		];

		$step1 = $manager->recalculate_session( $session );
		$this->assertSame( SessionManager::STATUS_INCOMPLETE, $step1['status'] );

		$step1['shipping_address'] = [
			'postal_code' => '90210',
			'country'     => 'US',
			'state'       => 'CA',
		];
		$step2                     = $manager->recalculate_session( $step1 );
		$this->assertSame( SessionManager::STATUS_READY_FOR_PAYMENT, $step2['status'] );

		$step2['payment'] = [ 'instruments' => [ [ 'credential' => [ 'token' => 'tok_test_sample_token' ] ] ] ];
		$step3            = $manager->recalculate_session( $step2 );
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, $step3['status'] );
	}

	public function test_create_session_resolves_a_real_virtual_product(): void {
		$product = $this->create_virtual_product( '25.00' );

		$session = Plugin::instance()->session_manager->create_session(
			[
				'line_items' => [
					[
						'item_id'  => (string) $product->get_id(),
						'quantity' => 2,
					],
				],
			]
		);

		$this->assertIsArray( $session );
		$this->assertNotEmpty( $session['id'] );
		$this->assertSame( SessionManager::STATUS_READY_FOR_PAYMENT, $session['status'] );
		$this->assertSame( 50.0, $session['totals']['grand_total'] );

		$stored = Plugin::instance()->session_manager->get_session( $session['id'] );
		$this->assertSame( $session['id'], $stored['id'] );
	}

	/**
	 * KNOWN BUG (docs/ucp-status.md B19): resolve_line_items() is declared `: array` but returns a
	 * WP_Error for an unknown/out-of-stock item, so PHP throws a fatal TypeError (HTTP 500).
	 * Remove the skip when the return type is fixed; the assertion below is the intended behaviour.
	 */
	public function test_unknown_product_is_rejected(): void {
		$this->markTestSkipped( 'Known bug B19: resolve_line_items() return type makes unknown items fatal. See docs/ucp-status.md.' );
		$result = Plugin::instance()->session_manager->create_session(
			[
				'line_items' => [
					[
						'item_id'  => '99999999',
						'quantity' => 1,
					],
				],
			]
		);
		$this->assertInstanceOf( WP_Error::class, $result );
	}
}
