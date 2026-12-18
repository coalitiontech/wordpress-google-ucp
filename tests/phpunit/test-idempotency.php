<?php
/**
 * Idempotency-Key on state-changing checkout requests: replay, 409 on a different body (not run),
 * no caching of server errors, expiry, encryption at rest.
 * https://ucp.dev/2026-04-08/specification/checkout-rest/
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Idempotency;
use Coalition\GoogleUCP\Retention;

class Test_Idempotency extends Cucp_Test_Case {

	/**
	 * Product.
	 *
	 * @var WC_Product_Simple
	 */
	private WC_Product_Simple $product;

	public function set_up(): void {
		parent::set_up();
		$this->product = $this->create_virtual_product( '10.00' );
	}

	/**
	 * Create body.
	 *
	 * @param int $quantity Quantity.
	 * @return array
	 */
	private function body( int $quantity = 1 ): array {
		return [ 'line_items' => [ [ 'item' => [ 'id' => (string) $this->product->get_id() ], 'quantity' => $quantity ] ] ];
	}

	/**
	 * POST create with a key.
	 *
	 * @param string $key  Idempotency-Key.
	 * @param array  $body Body.
	 * @return WP_REST_Response
	 */
	private function create( string $key, array $body ): WP_REST_Response {
		return $this->rest( 'POST', '/ucp/v1/checkout-sessions', $body, self::API_KEY, [ 'idempotency-key' => $key ] );
	}

	/**
	 * Sessions stored.
	 *
	 * @return int
	 */
	private function sessions(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cucp_sessions" );
	}

	public function test_same_key_and_body_returns_the_stored_result_without_running_again(): void {
		$first  = $this->create( 'key-1', $this->body() );
		$before = $this->sessions();
		$second = $this->create( 'key-1', $this->body() );

		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( 201, $second->get_status() );
		$this->assertSame( $first->get_data(), $second->get_data() );
		$this->assertSame( $before, $this->sessions(), 'The replay created no second session.' );
	}

	public function test_same_key_with_a_different_body_is_409_and_not_executed(): void {
		$this->create( 'key-2', $this->body( 1 ) );
		$before   = $this->sessions();
		$conflict = $this->create( 'key-2', $this->body( 2 ) );

		$this->assertSame( 409, $conflict->get_status() );
		$this->assertSame( 'idempotency_conflict', $conflict->get_data()['code'] );
		$this->assertSame( $before, $this->sessions() );
	}

	public function test_key_order_and_whitespace_do_not_change_the_body(): void {
		$first   = $this->create( 'key-3', [ 'line_items' => [ [ 'quantity' => 1, 'item' => [ 'id' => (string) $this->product->get_id() ] ] ] ] );
		$reorder = $this->create( 'key-3', $this->body() );
		$this->assertSame( $first->get_data(), $reorder->get_data() );
	}

	public function test_without_a_key_every_request_runs(): void {
		$a = $this->rest( 'POST', '/ucp/v1/checkout-sessions', $this->body() );
		$b = $this->rest( 'POST', '/ucp/v1/checkout-sessions', $this->body() );
		$this->assertNotSame( $a->get_data()['id'], $b->get_data()['id'] );
	}

	public function test_keys_are_scoped_by_route_and_update_conflicts_leave_the_checkout_unchanged(): void {
		$created = $this->rest( 'POST', '/ucp/v1/checkout-sessions', $this->body() )->get_data();
		$route   = '/ucp/v1/checkout-sessions/' . $created['id'];
		$update  = static fn( int $qty ) => [ 'id' => $created['id'], 'line_items' => [ [ 'id' => $created['line_items'][0]['id'], 'item' => [ 'id' => $created['line_items'][0]['item']['id'] ], 'quantity' => $qty ] ] ];

		$this->assertSame( 200, $this->rest( 'PUT', $route, $update( 2 ), self::API_KEY, [ 'idempotency-key' => 'same' ] )->get_status() );
		$this->assertSame( 409, $this->rest( 'PUT', $route, $update( 3 ), self::API_KEY, [ 'idempotency-key' => 'same' ] )->get_status() );
		$this->assertSame( 2, $this->rest( 'GET', $route )->get_data()['line_items'][0]['quantity'], 'The rejected update was not applied.' );

		// The same key on another route is a different operation.
		$this->assertSame( 201, $this->create( 'same', $this->body() )->get_status() );
	}

	public function test_server_errors_are_not_stored_so_a_retry_runs_again(): void {
		$fail = static fn() => new WP_Error( 'boom', 'Server error', [ 'status' => 503 ] );
		$request = new WP_REST_Request( 'POST', '/ucp/v1/checkout-sessions' );
		$request->set_header( 'idempotency-key', 'key-5xx' );
		$request->set_body( '{}' );

		$this->assertSame( 503, Idempotency::handle( $request, $fail )->get_error_data()['status'] );
		$ran = false;
		Idempotency::handle(
			$request,
			static function () use ( &$ran ) {
				$ran = true;
				return new WP_REST_Response( [ 'ok' => true ], 200 );
			}
		);
		$this->assertTrue( $ran, 'A 5xx result was not cached; the retry ran.' );
	}

	public function test_stored_responses_are_encrypted_and_expire(): void {
		global $wpdb;
		$this->create( 'key-6', $this->body() + [ 'buyer' => [ 'email' => 'secret.buyer@example.org' ] ] );
		$stored = (string) $wpdb->get_var( "SELECT response FROM {$wpdb->prefix}cucp_idempotency" );
		$this->assertStringNotContainsString( 'secret.buyer@example.org', $stored );

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}cucp_idempotency SET created_at = %s", gmdate( 'Y-m-d H:i:s', time() - 49 * HOUR_IN_SECONDS ) ) );
		$result = ( new Retention( new \Coalition\GoogleUCP\Logger() ) )->cleanup();
		$this->assertSame( 1, $result['idempotency_keys'] );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cucp_idempotency" ) );
	}

	public function test_an_expired_key_runs_as_new(): void {
		global $wpdb;
		$first = $this->create( 'key-7', $this->body() )->get_data();
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}cucp_idempotency SET created_at = %s", gmdate( 'Y-m-d H:i:s', time() - 49 * HOUR_IN_SECONDS ) ) );
		$again = $this->create( 'key-7', $this->body( 2 ) );
		$this->assertSame( 201, $again->get_status() );
		$this->assertNotSame( $first['id'], $again->get_data()['id'] );
	}

	/**
	 * Make the next idempotency INSERT fail as a broken database would.
	 *
	 * @return callable The filter (remove it after use).
	 */
	private function break_inserts(): callable {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$filter = static function ( string $query ) use ( $wpdb ): string {
			return str_starts_with( $query, 'INSERT IGNORE INTO ' . $wpdb->prefix . Idempotency::TABLE ) ? 'SELECT * FROM cucp_table_that_does_not_exist' : $query;
		};
		add_filter( 'query', $filter );
		return $filter;
	}

	public function test_a_storage_failure_is_503_and_nothing_runs(): void {
		global $wpdb;
		$before = $this->sessions();
		$filter = $this->break_inserts();
		$response = $this->create( 'key-503', $this->body() );
		remove_filter( 'query', $filter );
		$wpdb->suppress_errors( false );

		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'idempotency_unavailable', $response->get_data()['code'] );
		$this->assertSame( $before, $this->sessions(), 'Fail closed: the request did not run.' );

		$this->assertSame( 201, $this->create( 'key-503', $this->body() )->get_status(), 'Once storage works the same key runs.' );
	}

	public function test_an_unreadable_stored_result_is_503_not_409(): void {
		global $wpdb;
		$this->create( 'key-tamper', $this->body() );
		$wpdb->query( "UPDATE {$wpdb->prefix}cucp_idempotency SET response = 'not-decryptable'" );

		$response = $this->create( 'key-tamper', $this->body() );
		$this->assertSame( 503, $response->get_status() );
	}

	public function test_a_409_is_not_stored_so_the_retry_sees_the_final_state(): void {
		$this->use_adapter( new Cucp_Fake_Real_Adapter() );
		$session = $this->create_ready_session();
		$manager = \Coalition\GoogleUCP\Plugin::instance()->session_manager;
		$route   = '/ucp/v1/checkout-sessions/' . $session['id'] . '/complete';
		$headers = [ 'idempotency-key' => 'key-complete' ];

		// Another request holds the claim: this one gets 409 "already being completed".
		$manager->claim_for_completion( $session['id'], 'ready_for_complete' );
		$this->assertSame( 409, $this->rest( 'POST', $route, $this->complete_body(), self::API_KEY, $headers )->get_status() );

		// The other request ends without paying; the retry with the same key now completes.
		$manager->release_completion_claim( $session['id'], 'ready_for_complete' );
		$retry = $this->rest( 'POST', $route, $this->complete_body(), self::API_KEY, $headers );
		$this->assertSame( 200, $retry->get_status() );
		$this->assertSame( 'completed', $retry->get_data()['status'] );
	}

	public function test_a_missing_key_is_logged_and_rejected_only_when_required(): void {
		$logger = new Cucp_Recording_Logger();
		$plugin = \Coalition\GoogleUCP\Plugin::instance();
		$old    = $plugin->logger;
		$plugin->logger = $logger;

		$before = $this->sessions();
		$this->assertSame( 201, $this->rest( 'POST', '/ucp/v1/checkout-sessions', $this->body() )->get_status(), 'Default: still runs.' );
		$this->set_settings( [ 'idempotency_required' => 'yes' ] );
		$rejected = $this->rest( 'POST', '/ucp/v1/checkout-sessions', $this->body() );
		$plugin->logger = $old;

		$this->assertSame( 400, $rejected->get_status() );
		$this->assertSame( 'idempotency_key_required', $rejected->get_data()['code'] );
		$this->assertSame( $before + 1, $this->sessions(), 'The rejected request did not run.' );
		$logged = array_filter( $logger->entries, static fn( $e ) => 'Idempotency-Key missing on a state-changing request' === $e[1] );
		$this->assertCount( 2, $logged );
		$this->assertSame( 201, $this->create( 'key-ok', $this->body() )->get_status(), 'With a key it runs.' );
	}
}
