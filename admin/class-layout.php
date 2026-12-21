<?php
/**
 * Dashboard layout: tabs, the sections of each tab's settings form, and which fields are core
 * or Advanced (collapsed). See docs/staging-production-split.md (Decisions, Step 4).
 *
 * The layout only places fields. Field definitions and their sanitizing stay in Settings, and
 * every field is still saved in its own option (option group).
 *
 * @package Coalition\GoogleUCP\Admin
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Tab and section layout.
 */
final class Layout {

	/**
	 * Tabs of earlier versions => the tab that holds their settings now.
	 */
	public const LEGACY_TABS = [
		'diagnostics'  => 'overview',
		'general'      => 'setup',
		'capabilities' => 'setup',
		'checkout'     => 'setup',
		'payments'     => 'setup',
		'security'     => 'setup',
		'feed'         => 'products',
		'webhooks'     => 'orders',
		'logs'         => 'orders',
	];

	/**
	 * Option groups each tab's form saves, in save order. Payments and Checkout are saved before
	 * General, whose Production checks read the Google Pay merchant ID.
	 */
	public const TAB_SAVE_GROUPS = [
		'setup'    => [ 'cucp_payments', 'cucp_checkout', 'cucp_capabilities', 'cucp_auth', 'cucp_general' ],
		'products' => [ 'cucp_products', 'cucp_feed' ],
		'orders'   => [ 'cucp_webhooks', 'cucp_logs' ],
	];

	/**
	 * Tabs in display order: slug => label.
	 *
	 * @return array<string, string>
	 */
	public static function tabs(): array {
		return [
			'overview' => __( 'Overview', 'coalition-google-ucp' ),
			'setup'    => __( 'Setup', 'coalition-google-ucp' ),
			'products' => __( 'Products & feed', 'coalition-google-ucp' ),
			'orders'   => __( 'Orders & logs', 'coalition-google-ucp' ),
			'tools'    => __( 'Tools', 'coalition-google-ucp' ),
		];
	}

	/**
	 * The current tab of an old tab slug (unchanged when it is not an old one).
	 *
	 * @param string $tab Tab slug.
	 * @return string
	 */
	public static function current_tab( string $tab ): string {
		return self::LEGACY_TABS[ $tab ] ?? $tab;
	}

	/**
	 * Sections of a tab's settings form, in display order. Each section: id, title, advanced
	 * (collapsed), fields (list of [group, key]) and, optionally, block (a read-only block of
	 * Settings shown at the top of the section).
	 *
	 * @param string $tab Tab slug.
	 * @return array<int, array{id: string, title: string, advanced: bool, fields: array<int, array{0: string, 1: string}>, block?: string}>
	 */
	public static function sections( string $tab ): array {
		$layout = [
			'setup'    => [
				self::section( 'store', __( 'Store and environment', 'coalition-google-ucp' ), false, 'cucp_general', [ 'environment', 'partner_id' ] ),
				self::section( 'payments', __( 'Payments', 'coalition-google-ucp' ), false, 'cucp_payments', [ 'gpay_merchant_id' ], 'payment_status' ),
				self::section( 'checkout', __( 'Checkout', 'coalition-google-ucp' ), false, 'cucp_checkout', [ 'allowed_countries', 'privacy_policy_url', 'terms_of_service_url' ] ),
				self::section( 'protocol', __( 'Protocol', 'coalition-google-ucp' ), true, 'cucp_general', [ 'ucp_version', 'profile_cache_seconds', 'agent_profile_check', 'agent_profile_hosts', 'idempotency_required' ] ),
				self::section( 'capabilities', __( 'Capabilities', 'coalition-google-ucp' ), true, 'cucp_capabilities', [ 'cap_fulfillment', 'cap_discount', 'cap_order' ], 'capabilities_table' ),
				self::section( 'checkout-advanced', __( 'Checkout sessions', 'coalition-google-ucp' ), true, 'cucp_checkout', [ 'session_ttl_hours', 'complete_lock_timeout' ] ),
				self::section( 'security', __( 'Security', 'coalition-google-ucp' ), true, 'cucp_auth', [ 'oauth_token_lifetime', 'signature_verification' ] ),
			],
			'products' => [
				self::section( 'ids', __( 'Product IDs and eligibility', 'coalition-google-ucp' ), false, 'cucp_products', [ 'item_id_format' ], 'google_rules' ),
				self::section( 'feed', __( 'Merchant Center feed', 'coalition-google-ucp' ), false, 'cucp_feed', [ 'feed_enabled' ] ),
				self::section( 'ids-advanced', __( 'Product IDs and exclusions', 'coalition-google-ucp' ), true, 'cucp_products', [ 'product_id_mapping', 'custom_meta_field', 'excluded_product_types', 'excluded_categories' ] ),
				self::section( 'feed-advanced', __( 'Feed contents', 'coalition-google-ucp' ), true, 'cucp_feed', [ 'feed_format', 'feed_variant_options', 'feed_item_group', 'feed_cart_eligibility', 'feed_price', 'feed_interval_hours' ] ),
			],
			'orders'   => [
				self::section( 'webhooks', __( 'Order webhooks', 'coalition-google-ucp' ), false, 'cucp_webhooks', [ 'tracking_url_templates' ], 'webhook_endpoint' ),
				self::section( 'webhooks-advanced', __( 'Order webhooks', 'coalition-google-ucp' ), true, 'cucp_webhooks', [ 'webhook_url', 'webhook_retry_hours', 'webhook_events' ] ),
				self::section( 'logs', __( 'Logs and data retention', 'coalition-google-ucp' ), true, 'cucp_logs', [ 'debug_logging', 'log_retention_days' ] ),
			],
		];
		$sections = $layout[ $tab ] ?? [];

		// A field defined for a group of this tab but not placed above (e.g. one added by the
		// staging/ add-on) goes to the first section of its group, so every field is on a form.
		$fields = Settings::fields();
		$placed = [];
		foreach ( $layout as $tab_sections ) {
			foreach ( $tab_sections as $section ) {
				foreach ( $section['fields'] as [ $group, $key ] ) {
					$placed[ $group . '.' . $key ] = true;
				}
			}
		}
		foreach ( self::TAB_SAVE_GROUPS[ $tab ] ?? [] as $group ) {
			foreach ( array_keys( $fields[ $group ] ?? [] ) as $key ) {
				// Hidden fields (no longer on any form; their stored value is kept) are not placed.
				if ( isset( $placed[ $group . '.' . $key ] ) || ! empty( $fields[ $group ][ $key ]['hidden'] ) ) {
					continue;
				}
				foreach ( $sections as $i => $section ) {
					if ( isset( $section['fields'][0] ) && $group === $section['fields'][0][0] ) {
						$sections[ $i ]['fields'][] = [ $group, (string) $key ];
						break;
					}
				}
			}
		}

		// Drop fields that are not defined (none today; keeps the layout safe).
		foreach ( $sections as $i => $section ) {
			$sections[ $i ]['fields'] = array_values( array_filter( $section['fields'], static fn( $f ) => isset( $fields[ $f[0] ][ $f[1] ] ) ) );
		}
		return $sections;
	}

	/**
	 * One section.
	 *
	 * @param string   $id       Section id (HTML anchor cucp-section-<id>).
	 * @param string   $title    Title.
	 * @param bool     $advanced Collapsed under Advanced.
	 * @param string   $group    Option group of the fields.
	 * @param string[] $keys     Field keys.
	 * @param string   $block    Read-only block shown at the top ('' for none).
	 * @return array{id: string, title: string, advanced: bool, fields: array<int, array{0: string, 1: string}>, block?: string}
	 */
	private static function section( string $id, string $title, bool $advanced, string $group, array $keys, string $block = '' ): array {
		$section = [
			'id'       => $id,
			'title'    => $title,
			'advanced' => $advanced,
			'fields'   => array_map( static fn( $key ) => [ $group, $key ], $keys ),
		];
		if ( '' !== $block ) {
			$section['block'] = $block;
		}
		return $section;
	}
}
