<?php
/**
 * Session state machine and line-item resolution, against real WooCommerce.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\SessionManager;

class Test_Session_Manager extends Cucp_Test_Case {

	public function test_state_machine_incomplete_until_address_and_email_then_ready_for_complete(): void {
		$manager = new SessionManager( new Cucp_Recording_Logger() );

		$product = new WC_Product_Simple();
		$product->set_name( 'T-Shirt' );
		$product->set_regular_price( '25.00' );
		$product->set_status( 'publish' );
		$product->save();

		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( 'US' );
		$zone->add_location( 'US', 'country' );
		$zone->save();
		$zone->add_shipping_method( 'free_shipping' );

		$session = [
			'id'         => 'sess-test',
			'line_items' => [
				[
					'id'         => 'li_1',
					'item_id'    => (string) $product->get_id(),
					'product_id' => $product->get_id(),
					'title'      => 'T-Shirt',
					'quantity'   => 2,
					'unit_price' => 0,
					'is_virtual' => false,
				],
			],
		];

		$step1 = $manager->recalculate_session( $session );
		$this->assertSame( SessionManager::STATUS_INCOMPLETE, $step1['status'] );
		$this->assertSame( 5000, $step1['amounts']['subtotal'] );

		$step1['destination'] = [
			'id'              => 'dest_1',
			'postal_code'     => '90210',
			'address_country' => 'US',
			'address_region'  => 'CA',
		];
		$step2                = $manager->recalculate_session( $step1 );
		$this->assertSame( SessionManager::STATUS_INCOMPLETE, $step2['status'], 'Buyer email still missing.' );

		$step2['buyer'] = [ 'email' => 'buyer@example.org' ];
		$step3          = $manager->recalculate_session( $step2 );
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, $step3['status'] );
	}

	public function test_create_session_resolves_a_real_virtual_product(): void {
		$product = $this->create_virtual_product( '25.00' );

		$session = Plugin::instance()->session_manager->create_session(
			[
				'line_items' => [
					[
						'item'     => [ 'id' => (string) $product->get_id() ],
						'quantity' => 2,
					],
				],
				'buyer'      => [ 'email' => 'buyer@example.org' ],
			]
		);

		$this->assertIsArray( $session );
		$this->assertNotEmpty( $session['id'] );
		$this->assertSame( SessionManager::STATUS_READY_FOR_COMPLETE, $session['status'] );
		$this->assertSame( 5000, $session['amounts']['total'] );

		$stored = Plugin::instance()->session_manager->get_session( $session['id'] );
		$this->assertSame( $session['id'], $stored['id'] );
	}

	/**
	 * B19 (fixed): an unknown item used to be a fatal TypeError; now it is a UCP business error.
	 */
	public function test_unknown_product_is_rejected(): void {
		$result = Plugin::instance()->session_manager->create_session( [ 'line_items' => [ [ 'item' => [ 'id' => '99999999' ], 'quantity' => 1 ] ] ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( \Coalition\GoogleUCP\UcpMessages::WP_ERROR_CODE, $result->get_error_code() );
		$messages = $result->get_error_data()['ucp_messages'];
		$this->assertSame( 'item_unavailable', $messages[0]['code'] );
		$this->assertSame( 'unrecoverable', $messages[0]['severity'] );
	}
}
