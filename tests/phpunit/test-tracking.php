<?php
/**
 * Review round 3, finding 4: shipped events carry a tracking URL from WooCommerce Shipment
 * Tracking (custom link or the provider link it builds) or from a per-carrier template, and
 * shipped orders sent without tracking are listed on the Overview tab.
 *
 * @package Coalition\GoogleUCP
 */

use Coalition\GoogleUCP\OrderWebhooks;
use Coalition\GoogleUCP\Plugin;

if ( ! class_exists( 'WC_Shipment_Tracking_Actions' ) ) {
	// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Commenting
	/** Stand-in for WooCommerce Shipment Tracking: builds provider links like the real plugin. */
	class WC_Shipment_Tracking_Actions {
		public static bool $enabled = false;
		public static function get_instance() {
			return new self();
		}
		public function get_formatted_tracking_item( $order_id, $item ) {
			if ( ! self::$enabled || 'usps' !== ( $item['tracking_provider'] ?? '' ) ) {
				return [ 'formatted_tracking_provider' => '', 'formatted_tracking_link' => '' ];
			}
			return [
				'formatted_tracking_provider' => 'USPS',
				'formatted_tracking_link'     => 'https://tools.usps.com/go/TrackConfirmAction_input?qtc_tLabels1=' . rawurlencode( (string) $item['tracking_number'] ),
			];
		}
	}
	// phpcs:enable
}

class Test_Tracking extends Cucp_Test_Case {

	public function tear_down(): void {
		WC_Shipment_Tracking_Actions::$enabled = false;
		parent::tear_down();
	}

	/**
	 * A UCP order with Shipment Tracking items.
	 *
	 * @param array $item Tracking item ([] = none).
	 * @return WC_Order
	 */
	private function order_with( array $item ): WC_Order {
		$order = wc_create_order();
		$order->update_meta_data( '_cucp_session_id', 'sess-' . wp_generate_password( 8, false ) );
		if ( [] !== $item ) {
			$order->update_meta_data( '_wc_shipment_tracking_items', [ $item ] );
		}
		$order->save();
		return $order;
	}

	public function test_custom_link_comes_first(): void {
		$order = $this->order_with( [ 'tracking_number' => '1Z9', 'tracking_provider' => 'ups', 'custom_tracking_link' => 'https://track.example/1Z9' ] );
		$this->assertSame( 'https://track.example/1Z9', OrderWebhooks::tracking_for( $order )['tracking_url'] );
	}

	public function test_shipment_tracking_provider_link_is_used_for_built_in_carriers(): void {
		WC_Shipment_Tracking_Actions::$enabled = true;
		$order                                 = $this->order_with( [ 'tracking_number' => '9400 11', 'tracking_provider' => 'usps' ] );
		$tracking                              = OrderWebhooks::tracking_for( $order );
		$this->assertSame( 'https://tools.usps.com/go/TrackConfirmAction_input?qtc_tLabels1=9400%2011', $tracking['tracking_url'] );
		$this->assertSame( '9400 11', $tracking['tracking_number'] );
	}

	public function test_carrier_template_fills_in_the_number(): void {
		$order = $this->order_with( [ 'tracking_number' => '1Z 999', 'tracking_provider' => 'ups' ] );
		$this->assertSame( 'https://www.ups.com/track?tracknum=1Z%20999', OrderWebhooks::tracking_for( $order )['tracking_url'], 'Default UPS template, matched ignoring case.' );

		$this->set_settings( [ 'tracking_url_templates' => "Fed-Ex | https://fx.example/t/{tracking_number}\nAcme Post | https://acme.example/?n={tracking_number}" ] );
		$this->assertSame( 'https://fx.example/t/77', OrderWebhooks::template_url( 'fedex', '77' ) );
		$this->assertSame( 'https://acme.example/?n=A1', OrderWebhooks::template_url( 'acme-post', 'A1' ) );
		$this->assertSame( '', OrderWebhooks::template_url( 'ups', '1' ), 'Only the configured carriers.' );
		$this->assertSame( '', OrderWebhooks::tracking_for( $this->order_with( [] ) )['tracking_url'] );
	}

	public function test_template_lines_must_be_https_with_the_placeholder(): void {
		[ $templates, $dropped ] = OrderWebhooks::parse_tracking_templates( "UPS | https://u.example/{tracking_number}\nBad | http://x.example/{tracking_number}\nNoPlaceholder | https://x.example/\n | https://x.example/{tracking_number}\n\n" );
		$this->assertSame( [ [ 'carrier' => 'UPS', 'url' => 'https://u.example/{tracking_number}' ] ], $templates );
		$this->assertSame( 3, $dropped );
	}

	public function test_shipped_without_tracking_is_listed_until_tracking_is_sent(): void {
		$this->set_settings( [ 'tracking_url_templates' => '' ] );
		$order    = $this->order_with( [] );
		$webhooks = Plugin::instance()->order_webhooks;

		$webhooks->on_order_shipped( $order->get_id(), [] );
		$this->assertContains( $order->get_id(), OrderWebhooks::shipped_without_tracking() );
		$this->assertArrayHasKey( 'cucp_send_tracking', $webhooks->add_order_actions( [], wc_get_order( $order->get_id() ) ) );

		// Tracking added later, then sent with the order action.
		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( '_wc_shipment_tracking_items', [ [ 'tracking_number' => 'T1', 'custom_tracking_link' => 'https://track.example/T1' ] ] );
		$order->save();
		$webhooks->order_action_send_tracking( $order );

		$this->assertNotContains( $order->get_id(), OrderWebhooks::shipped_without_tracking() );
		$shipped = array_values( array_filter( \Coalition\GoogleUCP\OrderEntity::events( wc_get_order( $order->get_id() ) ), static fn( $e ) => 'shipped' === $e['type'] ) );
		$this->assertCount( 1, $shipped, 'The first shipped event gets the tracking; no second shipped event.' );
		$this->assertSame( 'https://track.example/T1', $shipped[0]['tracking_url'] );
		$this->assertSame( 'T1', $shipped[0]['tracking_number'] );

		// Sending again with the same tracking still leaves one shipped event.
		$webhooks->order_action_send_tracking( wc_get_order( $order->get_id() ) );
		$shipped = array_values( array_filter( \Coalition\GoogleUCP\OrderEntity::events( wc_get_order( $order->get_id() ) ), static fn( $e ) => 'shipped' === $e['type'] ) );
		$this->assertCount( 1, $shipped );

		// Each send queued the full order for Google (its snapshot carries the updated event).
		global $wpdb;
		$queued = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cucp_webhook_logs WHERE wc_order_id = %d AND event_type = 'shipped'", $order->get_id() ) );
		$this->assertSame( 3, $queued );
	}

	public function test_a_second_shipment_with_another_tracking_number_is_its_own_event(): void {
		$order    = $this->order_with( [ 'tracking_number' => 'T1', 'custom_tracking_link' => 'https://track.example/T1' ] );
		$webhooks = Plugin::instance()->order_webhooks;
		$webhooks->on_order_shipped( $order->get_id(), OrderWebhooks::tracking_for( $order ) );

		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( '_wc_shipment_tracking_items', [ [ 'tracking_number' => 'T2', 'custom_tracking_link' => 'https://track.example/T2' ] ] );
		$order->save();
		$webhooks->order_action_send_tracking( $order );

		$shipped = array_values( array_filter( \Coalition\GoogleUCP\OrderEntity::events( wc_get_order( $order->get_id() ) ), static fn( $e ) => 'shipped' === $e['type'] ) );
		$this->assertSame( [ 'T1', 'T2' ], array_column( $shipped, 'tracking_number' ) );
	}
}
