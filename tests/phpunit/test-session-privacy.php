<?php
/**
 * Review finding 10: session PII encrypted at rest; WordPress personal data exporter and eraser.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\Activator;
use Coalition\GoogleUCP\OrderWebhooks;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\Privacy;
use Coalition\GoogleUCP\SessionManager;

class Test_Session_Privacy extends Cucp_Test_Case {

	private const EMAIL = 'Jane.Buyer@Example.org';

	/**
	 * Product of the last session_with_pii().
	 *
	 * @var int
	 */
	private int $product_id = 0;

	/**
	 * A session with buyer details and a shipping address in its payload.
	 *
	 * @return array
	 */
	private function session_with_pii(): array {
		$product          = $this->create_virtual_product();
		$this->product_id = $product->get_id();
		$session          = Plugin::instance()->session_manager->create_session(
			[
				'line_items' => [ [ 'item' => [ 'id' => (string) $product->get_id() ], 'quantity' => 1 ] ],
				'buyer'      => [ 'email' => self::EMAIL, 'first_name' => 'Jane', 'last_name' => 'Buyer', 'phone_number' => '+15550100' ],
			]
		);
		$this->assertIsArray( $session );
		return $session;
	}

	/**
	 * Raw stored row.
	 *
	 * @param string $session_id Session id.
	 * @return array
	 */
	private function raw( string $session_id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}cucp_sessions WHERE session_id = %s", $session_id ), ARRAY_A );
	}

	/**
	 * Store a destination address in a session (as a selected fulfillment option would).
	 *
	 * @param string $session_id Session id.
	 */
	private function add_address( string $session_id ): void {
		global $wpdb;
		$session                = Plugin::instance()->session_manager->get_session( $session_id );
		$session['destination'] = [ 'street_address' => '1 Main St', 'address_locality' => 'Springfield', 'postal_code' => '12345', 'address_country' => 'US' ];
		$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'payload' => SessionManager::encode_payload( $session ) ], [ 'session_id' => $session_id ] );
	}

	public function test_session_payload_is_encrypted_at_rest_and_still_readable(): void {
		$session = $this->session_with_pii();
		$raw     = $this->raw( $session['id'] );

		foreach ( [ 'Jane', 'Buyer', 'Example.org', '+15550100', '"line_items"' ] as $plain ) {
			$this->assertStringNotContainsString( $plain, (string) $raw['payload'] );
		}
		$this->assertSame( SessionManager::hash_email( 'jane.buyer@example.org' ), $raw['email_hash'], 'Email hash is case-insensitive.' );
		$this->assertSame( 64, strlen( (string) $raw['email_hash'] ) );

		$read = Plugin::instance()->session_manager->get_session( $session['id'] );
		$this->assertSame( 'Jane', $read['buyer']['first_name'] );

		// Updates stay encrypted.
		$response = $this->rest( 'PUT', '/ucp/v1/checkout-sessions/' . $session['id'], [ 'line_items' => [ [ 'item' => [ 'id' => (string) $this->product_id ], 'quantity' => 1 ] ], 'buyer' => [ 'email' => 'other@example.org', 'first_name' => 'Janet' ] ] );
		$this->assertSame( 200, $response->get_status() );
		$raw = $this->raw( $session['id'] );
		$this->assertStringNotContainsString( 'Janet', (string) $raw['payload'] );
		$this->assertSame( SessionManager::hash_email( 'other@example.org' ), $raw['email_hash'] );
	}

	public function test_upgrade_encrypts_existing_plain_payloads(): void {
		global $wpdb;
		$now     = current_time( 'mysql', true );
		$payload = [ 'id' => 'legacy-1', 'line_items' => [], 'buyer' => [ 'email' => 'old@example.org', 'first_name' => 'Olga' ], 'status' => 'incomplete' ];
		$wpdb->insert( $wpdb->prefix . 'cucp_sessions', [ 'session_id' => 'legacy-1', 'status' => 'incomplete', 'payload' => wp_json_encode( $payload ), 'created_at' => $now, 'updated_at' => $now, 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ] );
		$this->assertSame( 'Olga', SessionManager::decode_payload( (string) $this->raw( 'legacy-1' )['payload'] )['buyer']['first_name'], 'Plain rows are readable before the upgrade.' );

		update_option( 'cucp_db_version', '1.1.1' );
		Activator::maybe_upgrade();

		$raw = $this->raw( 'legacy-1' );
		$this->assertStringNotContainsString( 'Olga', (string) $raw['payload'] );
		$this->assertSame( SessionManager::hash_email( 'old@example.org' ), $raw['email_hash'] );
		$this->assertSame( 'Olga', SessionManager::decode_payload( (string) $raw['payload'] )['buyer']['first_name'] );
		$this->assertSame( Activator::DB_VERSION, get_option( 'cucp_db_version' ) );
	}

	public function test_payload_encryption_is_batch_limited_and_never_writes_an_empty_payload(): void {
		global $wpdb;
		$now  = current_time( 'mysql', true );
		$rows = [ 'legacy-a', 'legacy-bad', 'legacy-b', 'legacy-c' ];
		foreach ( $rows as $id ) {
			$payload = 'legacy-bad' === $id ? '{not json' : wp_json_encode( [ 'id' => $id, 'buyer' => [ 'email' => $id . '@example.org' ], 'status' => 'incomplete' ] );
			$wpdb->insert( $wpdb->prefix . 'cucp_sessions', [ 'session_id' => $id, 'status' => 'incomplete', 'payload' => $payload, 'created_at' => $now, 'updated_at' => $now, 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ] );
		}
		update_option( Activator::ENCRYPT_CURSOR, 0, false );

		$this->assertSame( 1, Activator::encrypt_session_payloads( 2 ), 'Two rows looked at; the undecodable one is skipped.' );
		$this->assertSame( '{not json', $this->raw( 'legacy-bad' )['payload'], 'Never replaced by an empty payload.' );
		$this->assertStringStartsWith( '{', (string) $this->raw( 'legacy-b' )['payload'], 'Not reached yet in this call.' );
		$this->assertNotFalse( get_option( Activator::ENCRYPT_CURSOR ), 'More to do: progress kept.' );

		Activator::continue_payload_encryption();
		foreach ( [ 'legacy-a', 'legacy-b', 'legacy-c' ] as $id ) {
			$this->assertSame( $id . '@example.org', SessionManager::decode_payload( (string) $this->raw( $id )['payload'] )['buyer']['email'] );
			$this->assertStringNotContainsString( '@example.org', (string) $this->raw( $id )['payload'] );
		}
		$this->assertFalse( get_option( Activator::ENCRYPT_CURSOR ), 'Done: progress removed.' );
		$this->assertSame( '{not json', $this->raw( 'legacy-bad' )['payload'] );
	}

	public function test_exporter_returns_the_persons_sessions_only(): void {
		$this->assertArrayHasKey( Privacy::EXPORTER_ID, apply_filters( 'wp_privacy_personal_data_exporters', [] ) );
		$mine = $this->session_with_pii();
		$this->add_address( $mine['id'] );
		$this->create_ready_session(); // Another buyer.

		$result = Plugin::instance()->privacy->export( 'jane.buyer@example.org', 1 );
		$this->assertTrue( $result['done'] );
		$this->assertCount( 1, $result['data'] );
		$values = wp_list_pluck( $result['data'][0]['data'], 'value', 'name' );
		$this->assertSame( $mine['id'], $values['Checkout session'] );
		$this->assertSame( self::EMAIL, $values['Email'] );
		$this->assertSame( 'Jane', $values['First name'] );
		$this->assertSame( '+15550100', $values['Phone'] );
		$this->assertSame( '1 Main St, Springfield, 12345, US', $values['Shipping address'] );

		$this->assertSame( [], Plugin::instance()->privacy->export( 'nobody@example.org', 1 )['data'] );
	}

	public function test_eraser_deletes_sessions_keeps_one_being_completed_and_masks_webhook_payloads(): void {
		global $wpdb;
		$this->assertArrayHasKey( Privacy::ERASER_ID, apply_filters( 'wp_privacy_personal_data_erasers', [] ) );
		$open = $this->session_with_pii();
		$busy = $this->session_with_pii();
		$wpdb->update( $wpdb->prefix . 'cucp_sessions', [ 'status' => SessionManager::STATUS_COMPLETE_IN_PROGRESS ], [ 'session_id' => $busy['id'] ] );
		$other = $this->create_ready_session();

		// An order of this person with one delivered-but-failed (encrypted) and one pending webhook.
		$order = wc_create_order();
		$order->set_billing_email( self::EMAIL );
		$order->set_billing_first_name( 'Jane' );
		$order->save();
		$table = $wpdb->prefix . 'cucp_webhook_logs';
		$now   = current_time( 'mysql', true );
		$body  = (string) wp_json_encode( [ 'id' => 'o1', 'buyer' => [ 'email' => self::EMAIL, 'first_name' => 'Jane' ], 'line_items' => [] ] );
		foreach ( [ 'evt_failed' => OrderWebhooks::STATE_FAILED, 'evt_pending' => OrderWebhooks::STATE_PENDING ] as $id => $state ) {
			$wpdb->insert( $table, [ 'event_id' => $id, 'idempotency_key' => 'cucp-' . $id, 'event_type' => 'order_created', 'wc_order_id' => $order->get_id(), 'state' => $state, 'request_payload' => \Coalition\GoogleUCP\Secrets::encrypt( $body ), 'created_at' => $now, 'updated_at' => $now ] );
		}

		$result = Plugin::instance()->privacy->erase( 'jane.buyer@example.org', 1 );
		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['items_retained'] );
		$this->assertTrue( $result['done'] );
		$this->assertCount( 2, $result['messages'] );

		$this->assertSame( [], $this->raw( $open['id'] ), 'Erased.' );
		$this->assertNotSame( [], $this->raw( $busy['id'] ), 'Kept while /complete runs.' );
		$this->assertNotSame( [], $this->raw( $other['id'] ), 'Other people untouched.' );

		$failed = (string) $wpdb->get_var( $wpdb->prepare( "SELECT request_payload FROM {$wpdb->prefix}cucp_webhook_logs WHERE event_id = %s", 'evt_failed' ) );
		$this->assertStringNotContainsString( 'Jane', $failed );
		$this->assertStringContainsString( '"line_items"', $failed, 'Masked JSON kept for support.' );
		$pending = (string) $wpdb->get_var( $wpdb->prepare( "SELECT request_payload FROM {$wpdb->prefix}cucp_webhook_logs WHERE event_id = %s", 'evt_pending' ) );
		$this->assertStringContainsString( 'Jane', (string) OrderWebhooks::payload_body( $pending ), 'Pending event still deliverable.' );
	}

	public function test_privacy_policy_text_is_suggested(): void {
		global $wp_current_filter;
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		set_current_screen( 'dashboard' ); // Makes is_admin() true.
		$wp_current_filter[] = 'admin_init'; // Policy text may only be added during admin_init.
		Plugin::instance()->privacy->add_policy_content();
		array_pop( $wp_current_filter );
		set_current_screen( 'front' );
		$content = new ReflectionProperty( WP_Privacy_Policy_Content::class, 'policy_content' );
		$content->setAccessible( true );
		$this->assertContains( 'Google UCP for WooCommerce', wp_list_pluck( (array) $content->getValue(), 'plugin_name' ) );
	}
}
