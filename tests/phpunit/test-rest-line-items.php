<?php
/**
 * REST-level tests for item errors on POST /checkout-sessions and PUT /checkout-sessions/{id} (B19).
 *
 * Google: item errors are business errors, returned as HTTP 200 + messages[]. out_of_stock is
 * unrecoverable in a single-item checkout and recoverable (with path $.checkout.line_items[i])
 * in a multi-item checkout, where the buyer can remove the item. Google gives no example for
 * item_unavailable; the same rule is applied.
 * https://developers.google.com/merchant/ucp/guides/overview/error-codes
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Plugin;

class Test_Rest_Line_Items extends Cucp_Test_Case {

	private const UNKNOWN_ID = '99999999';

	private function out_of_stock_product( string $name = 'Sold Out Mug' ): WC_Product_Simple {
		$product = $this->create_virtual_product();
		$product->set_name( $name );
		$product->set_stock_status( 'outofstock' );
		$product->save();
		return $product;
	}

	private function count_sessions(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cucp_sessions" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function create( array $items ): WP_REST_Response {
		return $this->rest( 'POST', '/ucp/v1/checkout-sessions', [ 'line_items' => $items ] );
	}

	private function assert_ucp_error_envelope( WP_REST_Response $response ): array {
		$this->assertSame( 200, $response->get_status(), 'Item errors are business errors: HTTP 200.' );
		$data = $response->get_data();
		$this->assertSame( 'error', $data['ucp']['status'] );
		$this->assertSame( '2026-04-08', $data['ucp']['version'] );
		$this->assertArrayNotHasKey( 'id', $data, 'No checkout session may be returned.' );
		return $data['messages'];
	}

	public function test_single_unknown_item_is_item_unavailable_unrecoverable(): void {
		$before = $this->count_sessions();

		$messages = $this->assert_ucp_error_envelope( $this->create( [ [ 'item' => [ 'id' => self::UNKNOWN_ID ], 'quantity' => 1 ] ] ) );

		$this->assertCount( 1, $messages );
		$this->assertSame( 'error', $messages[0]['type'] );
		$this->assertSame( 'item_unavailable', $messages[0]['code'] );
		$this->assertSame( 'unrecoverable', $messages[0]['severity'] );
		$this->assertArrayNotHasKey( 'path', $messages[0], 'Single-item errors carry no path (Google example).' );
		$this->assertNotEmpty( $messages[0]['content'] );
		$this->assertSame( $before, $this->count_sessions(), 'No session row may be created.' );
	}

	public function test_single_out_of_stock_item_is_out_of_stock_unrecoverable(): void {
		$product = $this->out_of_stock_product();

		$messages = $this->assert_ucp_error_envelope( $this->create( [ [ 'item' => [ 'id' => (string) $product->get_id() ], 'quantity' => 1 ] ] ) );

		$this->assertCount( 1, $messages );
		$this->assertSame( 'out_of_stock', $messages[0]['code'] );
		$this->assertSame( 'unrecoverable', $messages[0]['severity'] );
		$this->assertArrayNotHasKey( 'path', $messages[0] );
		$this->assertStringContainsString( 'Sold Out Mug', $messages[0]['content'] );
	}

	public function test_multi_item_reports_every_bad_item_as_recoverable_with_its_index(): void {
		$good   = $this->create_virtual_product();
		$sold   = $this->out_of_stock_product();
		$before = $this->count_sessions();

		$messages = $this->assert_ucp_error_envelope(
			$this->create(
				[
					[ 'item' => [ 'id' => (string) $good->get_id() ], 'quantity' => 1 ],
					[ 'item' => [ 'id' => self::UNKNOWN_ID ], 'quantity' => 1 ],
					[ 'item' => [ 'id' => (string) $sold->get_id() ], 'quantity' => 2 ],
				]
			)
		);

		$this->assertCount( 2, $messages, 'All bad items are reported at once.' );

		$this->assertSame( 'item_unavailable', $messages[0]['code'] );
		$this->assertSame( '$.checkout.line_items[1]', $messages[0]['path'] );
		$this->assertSame( 'recoverable', $messages[0]['severity'] );

		$this->assertSame( 'out_of_stock', $messages[1]['code'] );
		$this->assertSame( '$.checkout.line_items[2]', $messages[1]['path'] );
		$this->assertSame( 'recoverable', $messages[1]['severity'] );

		$this->assertSame( $before, $this->count_sessions() );
	}

	public function test_multi_item_with_no_valid_item_left_is_unrecoverable(): void {
		$sold = $this->out_of_stock_product();

		$messages = $this->assert_ucp_error_envelope(
			$this->create(
				[
					[ 'item' => [ 'id' => self::UNKNOWN_ID ], 'quantity' => 1 ],
					[ 'item' => [ 'id' => (string) $sold->get_id() ], 'quantity' => 1 ],
				]
			)
		);

		$this->assertCount( 2, $messages );
		$this->assertSame( '$.checkout.line_items[0]', $messages[0]['path'] );
		$this->assertSame( '$.checkout.line_items[1]', $messages[1]['path'] );
		$this->assertSame( 'unrecoverable', $messages[0]['severity'], 'Removing the bad items would leave an empty cart.' );
		$this->assertSame( 'unrecoverable', $messages[1]['severity'] );
	}

	public function test_agent_supplied_id_is_not_echoed_back(): void {
		$messages = $this->assert_ucp_error_envelope( $this->create( [ [ 'item' => [ 'id' => '<script>alert(1)</script>' ], 'quantity' => 1 ] ] ) );

		$this->assertSame( 'item_unavailable', $messages[0]['code'] );
		$this->assertStringNotContainsString( 'script', wp_json_encode( $messages ) );
	}

	public function test_update_with_bad_item_returns_error_and_leaves_session_unchanged(): void {
		$session = $this->create_ready_session();
		$stored  = Plugin::instance()->session_manager->get_session( $session['id'] );
		$good    = $this->create_virtual_product();

		$response = $this->rest(
			'PUT',
			'/ucp/v1/checkout-sessions/' . $session['id'],
			[
				'line_items'       => [
					[ 'item' => [ 'id' => (string) $good->get_id() ], 'quantity' => 3 ],
					[ 'item' => [ 'id' => self::UNKNOWN_ID ], 'quantity' => 1 ],
				],
				'fulfillment'      => [
					'methods' => [
						[
							'type'         => 'shipping',
							'destinations' => [
								[
									'id'              => 'd1',
									'postal_code'     => '90210',
									'address_country' => 'US',
								],
							],
						],
					],
				],
			]
		);

		$messages = $this->assert_ucp_error_envelope( $response );
		$this->assertSame( 'item_unavailable', $messages[0]['code'] );
		$this->assertSame( '$.checkout.line_items[1]', $messages[0]['path'] );
		$this->assertSame( 'recoverable', $messages[0]['severity'] );

		$after = Plugin::instance()->session_manager->get_session( $session['id'] );
		$this->assertSame( $stored['line_items'], $after['line_items'], 'Line items unchanged.' );
		$this->assertSame( $stored['destination'] ?? null, $after['destination'] ?? null, 'The rest of a rejected update is not applied either.' );
		$this->assertSame( $stored['status'], $after['status'] );
	}

	public function test_valid_create_still_returns_201_with_a_session(): void {
		$product = $this->create_virtual_product();

		$response = $this->create( [ [ 'item' => [ 'id' => (string) $product->get_id() ], 'quantity' => 1 ] ] );

		$this->assertSame( 201, $response->get_status() );
		$this->assertNotEmpty( $response->get_data()['id'] );
		// No item errors; only the recoverable prompt for the buyer email that was not sent yet.
		$this->assertSame( [ 'missing_buyer_info' ], array_column( $response->get_data()['messages'], 'code' ) );
	}

	public function test_empty_line_items_is_still_a_protocol_error(): void {
		$response = $this->create( [] );
		$this->assertSame( 400, $response->get_status(), 'Unchanged in this fix (malformed request).' );
	}
}
