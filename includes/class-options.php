<?php
/**
 * Plugin settings: one option per settings tab (the tab's Settings API option group).
 *
 * Every tab of the admin page stores its fields in its own option (`cucp_general`,
 * `cucp_products`, ...). Code reads settings through Options::all() / Options::get(), which
 * merges the groups, so callers do not need to know which tab a field is on.
 *
 * Migration (options version 1): the single `cucp_settings` option of earlier versions is split
 * into the groups once. `cucp_settings` itself is left in place (read-only; deleted on uninstall)
 * so that an older plugin version still finds its settings after a rollback.
 *
 * @package Coalition\GoogleUCP
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Settings storage.
 */
final class Options {

	public const LEGACY_OPTION  = 'cucp_settings';
	public const VERSION_OPTION = 'cucp_options_version';
	public const VERSION        = 1;

	/**
	 * Option name => [ key => default ]. The option name is also the Settings API option group.
	 * These are the production defaults; read them through group_defaults(), which lets the
	 * staging/ add-on change a default (debug logging is on by default in staging).
	 */
	public const GROUPS = [
		'cucp_general'  => [
			'environment'           => '',
			'partner_id'            => '',
			'ucp_version'           => '2026-04-08',
			'profile_cache_seconds' => 3600,
			'agent_profile_check'   => 'when_sent',
			'agent_profile_hosts'   => 'ucp.goog, *.ucp.goog, google.com, *.google.com, *.googleapis.com',
			'idempotency_required'  => 'no',
		],
		'cucp_capabilities' => [
			'cap_fulfillment' => 'yes',
			'cap_discount'    => 'yes',
			'cap_order'       => 'yes',
		],
		'cucp_products' => [
			'product_id_mapping'     => 'format',
			'item_id_format'         => '{id}',
			'custom_meta_field'      => '',
			'excluded_product_types' => [ 'grouped', 'external', 'subscription', 'variable-subscription', 'booking', 'accommodation-booking' ],
			'excluded_categories'    => [],
			'exclusion_rules'        => [],
		],
		'cucp_checkout' => [
			'session_ttl_hours'     => 24,
			'complete_lock_timeout' => 180,
			'privacy_policy_url'    => '',
			'terms_of_service_url'  => '',
			'allowed_countries'     => [],
		],
		'cucp_payments' => [
			'gpay_merchant_id' => '',
			'sandbox_mode'     => 'no',
		],
		'cucp_webhooks' => [
			'webhook_url'          => '',
			'webhook_retry_hours'  => 24,
			'webhook_events'       => [ 'cancellation', 'refund', 'return', 'dispute' ],
			'tracking_url_templates' => "UPS | https://www.ups.com/track?tracknum={tracking_number}\nUSPS | https://tools.usps.com/go/TrackConfirmAction?tLabels={tracking_number}\nFedEx | https://www.fedex.com/fedextrack/?trknbr={tracking_number}\nDHL | https://www.dhl.com/global-en/home/tracking/tracking-express.html?tracking-id={tracking_number}",
		],
		'cucp_feed'     => [
			'feed_enabled'         => 'no',
			'feed_format'          => 'tsv',
			'feed_variant_options' => 'yes',
			'feed_item_group'      => 'yes',
			'feed_cart_eligibility' => 'true',
			'feed_price'           => 'no',
			'feed_interval_hours'  => 24,
		],
		'cucp_logs'     => [
			'debug_logging'      => 'no',
			'log_retention_days' => 30,
		],
		// Setup tab, Advanced (the secrets themselves are in Secrets::OPTION, never in a settings group).
		'cucp_auth'     => [
			'oauth_token_lifetime'   => 3600,
			'signature_verification' => 'off',
		],
	];

	/**
	 * All stored settings of every group, merged (keys without a stored value are absent, so
	 * callers keep their own defaults).
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		$all = [];
		foreach ( array_keys( self::GROUPS ) as $group ) {
			$values = get_option( $group, [] );
			if ( is_array( $values ) ) {
				$all = array_merge( $all, $values );
			}
		}
		return $all;
	}

	/**
	 * One setting, or its default when it is not stored (e.g. added by a later plugin version).
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function value( string $key ) {
		$group = self::group_of( $key );
		return self::get( $key, null !== $group ? ( self::group_defaults( $group )[ $key ] ?? null ) : null );
	}

	/**
	 * Defaults of one group (GROUPS, then the cucp_option_defaults filter).
	 *
	 * @param string $group Option name.
	 * @return array<string, mixed>
	 */
	public static function group_defaults( string $group ): array {
		$defaults = self::GROUPS[ $group ] ?? [];

		/**
		 * Filter the defaults of a settings group (internal: used by the staging/ add-on).
		 * Only known keys are kept, so the filter cannot add settings.
		 *
		 * @param array  $defaults Key => default.
		 * @param string $group    Option name.
		 */
		$filtered = (array) apply_filters( 'cucp_option_defaults', $defaults, $group );
		return array_merge( $defaults, array_intersect_key( $filtered, $defaults ) );
	}

	/**
	 * Whether a yes/no setting is on (its default when not stored).
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public static function enabled( string $key ): bool {
		return 'yes' === self::value( $key );
	}

	/**
	 * One setting.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Value when not stored.
	 * @return mixed
	 */
	public static function get( string $key, $default = null ) {
		$group  = self::group_of( $key );
		$values = null !== $group ? get_option( $group, [] ) : [];
		return is_array( $values ) && array_key_exists( $key, $values ) ? $values[ $key ] : $default;
	}

	/**
	 * Option (group) that holds a key; null for unknown keys.
	 *
	 * @param string $key Key.
	 * @return string|null
	 */
	public static function group_of( string $key ): ?string {
		foreach ( self::GROUPS as $group => $defaults ) {
			if ( array_key_exists( $key, $defaults ) ) {
				return $group;
			}
		}
		return null;
	}

	/**
	 * Defaults of every group, merged.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array_merge( ...array_map( [ self::class, 'group_defaults' ], array_keys( self::GROUPS ) ) );
	}

	/**
	 * Change some settings (each written to its group; unknown keys are ignored).
	 *
	 * @param array<string, mixed> $values Key => value.
	 */
	public static function update( array $values ): void {
		$by_group = [];
		foreach ( $values as $key => $value ) {
			$group = self::group_of( (string) $key );
			if ( null !== $group ) {
				$by_group[ $group ][ $key ] = $value;
			}
		}
		foreach ( $by_group as $group => $changes ) {
			$current = get_option( $group, [] );
			update_option( $group, array_merge( is_array( $current ) ? $current : [], $changes ) );
		}
	}

	/**
	 * Replace all settings with exactly these values (other keys are removed).
	 *
	 * @param array<string, mixed> $values Key => value.
	 */
	public static function replace( array $values ): void {
		foreach ( array_keys( self::GROUPS ) as $group ) {
			delete_option( $group );
		}
		self::update( $values );
	}

	/**
	 * Add each group with its defaults when it does not exist yet (activation).
	 *
	 * @param array<string, mixed> $overrides Defaults computed at runtime (e.g. privacy URL).
	 */
	public static function add_defaults( array $overrides = [] ): void {
		foreach ( array_keys( self::GROUPS ) as $group ) {
			$defaults = self::group_defaults( $group );
			if ( false === get_option( $group ) ) {
				add_option( $group, array_merge( $defaults, array_intersect_key( $overrides, $defaults ) ) );
			}
		}
	}

	/**
	 * One-time split of the legacy single option into the groups.
	 */
	public static function maybe_migrate(): void {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) >= self::VERSION ) {
			return;
		}
		$legacy = get_option( self::LEGACY_OPTION );
		if ( is_array( $legacy ) ) {
			// The legacy "sku"/"id" mapping values become id formats (ProductIds reads both).
			if ( in_array( $legacy['product_id_mapping'] ?? '', [ 'sku', 'id' ], true ) && empty( $legacy['item_id_format'] ) ) {
				$legacy['item_id_format'] = 'sku' === $legacy['product_id_mapping'] ? '{sku}' : '{id}';
			}
			if ( isset( $legacy['product_id_mapping'] ) && 'custom_meta' !== $legacy['product_id_mapping'] ) {
				$legacy['product_id_mapping'] = 'format';
			}
			foreach ( self::GROUPS as $group => $defaults ) {
				$values = array_intersect_key( $legacy, $defaults );
				if ( ! empty( $values ) ) {
					$current = get_option( $group, [] );
					update_option( $group, array_merge( is_array( $current ) ? $current : [], $values ) );
				}
			}
		}
		update_option( self::VERSION_OPTION, self::VERSION );
	}
}
