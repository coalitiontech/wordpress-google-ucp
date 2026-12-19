<?php
/**
 * MemorySession: WooCommerce's whole session API, in memory (no database, no cookies).
 * Other plugins call standard session methods on WC()->session during UCP requests; a missing
 * method was a fatal error on a store with PixelYourSite (save_data()).
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\MemorySession;

class Test_Memory_Session extends Cucp_Test_Case {

	/**
	 * Cookies WooCommerce tried to set (woocommerce_set_cookie_enabled runs for each).
	 *
	 * @var string[]
	 */
	private array $cookies = [];

	/**
	 * Queries that touched WooCommerce's sessions table.
	 *
	 * @var string[]
	 */
	private array $session_queries = [];

	public function set_up(): void {
		parent::set_up();
		$this->cookies         = [];
		$this->session_queries = [];
		add_filter( 'woocommerce_set_cookie_enabled', [ $this, 'record_cookie' ], 10, 2 );
		add_filter( 'query', [ $this, 'record_query' ] );
	}

	public function tear_down(): void {
		remove_filter( 'woocommerce_set_cookie_enabled', [ $this, 'record_cookie' ], 10 );
		remove_filter( 'query', [ $this, 'record_query' ] );
		parent::tear_down();
	}

	public function record_cookie( $enabled, $name ) {
		$this->cookies[] = (string) $name;
		return $enabled;
	}

	public function record_query( $query ) {
		if ( str_contains( (string) $query, 'woocommerce_sessions' ) ) {
			$this->session_queries[] = (string) $query;
		}
		return $query;
	}

	/**
	 * Public methods of WooCommerce's session handler (and its base class).
	 *
	 * @return ReflectionMethod[]
	 */
	private function handler_methods(): array {
		return array_filter(
			( new ReflectionClass( WC_Session_Handler::class ) )->getMethods( ReflectionMethod::IS_PUBLIC ),
			static fn( ReflectionMethod $m ) => ! $m->isStatic() && '__construct' !== $m->getName()
		);
	}

	public function test_it_is_a_woocommerce_session_handler(): void {
		$session = new MemorySession();
		$this->assertInstanceOf( WC_Session_Handler::class, $session );
		$this->assertInstanceOf( WC_Session::class, $session );
	}

	public function test_every_method_of_the_handler_is_overridden_here(): void {
		// The base class's data accessors work on memory already; everything WC_Session_Handler adds
		// (cookies, storage) must be answered here, so a new WooCommerce method is a failing test,
		// not a database write or a cookie.
		$memory_only = [ 'get', 'set', '__get', '__set', '__isset', '__unset', 'get_customer_id' ];
		foreach ( $this->handler_methods() as $method ) {
			if ( in_array( $method->getName(), $memory_only, true ) ) {
				continue;
			}
			$this->assertSame(
				MemorySession::class,
				( new ReflectionMethod( MemorySession::class, $method->getName() ) )->getDeclaringClass()->getName(),
				$method->getName() . '() is inherited from WooCommerce: override it as an in-memory no-op.'
			);
		}
	}

	public function test_every_public_method_of_the_handler_runs_without_database_or_cookies(): void {
		global $wpdb;
		$table   = $wpdb->prefix . 'woocommerce_sessions';
		$before  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->session_queries = [];
		$session = new MemorySession();
		$session->set( 'cart', [ 'a' => 1 ] );

		$called = [];
		foreach ( $this->handler_methods() as $method ) {
			$name = $method->getName();
			$args = [];
			foreach ( $method->getParameters() as $param ) {
				if ( $param->isOptional() ) {
					break;
				}
				$args[] = match ( $param->getName() ) {
					'key'         => 'cucp_probe',
					'value'       => 'x',
					'set'         => true,
					'uid'         => 0,
					'action'      => 'probe',
					'customer_id' => 't_someone_else',
					'timestamp'   => time(),
					default       => 'x',
				};
			}
			$session->{$name}( ...$args );
			$called[] = $name;
		}

		foreach ( [ 'save_data', 'set_customer_session_cookie', 'has_session', 'get_customer_id', 'forget_session', 'destroy_session', 'init', 'init_session_cookie', 'maybe_set_customer_session_cookie', 'cleanup_sessions', 'get_session', 'delete_session', 'update_session_timestamp', 'destroy_session_if_empty', 'get_session_cookie', 'get_session_data', 'get_customer_unique_id', 'generate_customer_id', 'set_session_expiration' ] as $expected ) {
			$this->assertContains( $expected, $called );
		}
		$this->assertSame( [], $this->cookies, 'No cookie was set.' );
		$this->assertSame( [], $this->session_queries, 'The sessions table was never queried.' );
		$this->assertSame( $before, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function test_data_lives_in_memory_only(): void {
		$session = new MemorySession();
		$this->assertTrue( $session->has_session() );
		$this->assertStringStartsWith( 't_', $session->get_customer_id() );
		$this->assertSame( $session->get_customer_id(), $session->get_customer_unique_id() );
		$this->assertFalse( $session->get_session_cookie() );

		$session->set( 'chosen_shipping_methods', [ 'flat_rate:1' ] );
		$session->save_data();
		$this->assertSame( [ 'flat_rate:1' ], $session->get( 'chosen_shipping_methods' ) );
		$this->assertArrayHasKey( 'chosen_shipping_methods', $session->get_session_data() );
		$this->assertFalse( ( new MemorySession() )->get( 'chosen_shipping_methods', false ), 'Nothing shared or stored.' );
		$this->assertFalse( $session->get_session( $session->get_customer_id() ), 'Stored sessions are never read.' );

		$session->forget_session();
		$this->assertNull( $session->get( 'chosen_shipping_methods' ) );
	}

	public function test_an_unknown_method_is_a_no_op_not_a_fatal_error(): void {
		$session = new MemorySession();
		$this->assertNull( $session->some_method_from_another_session_handler( 1, 2 ) ); // @phpstan-ignore method.notFound
		$this->assertNull( $session->init_session(), 'A private method of the parent is not reachable either.' ); // @phpstan-ignore method.private
	}
}
