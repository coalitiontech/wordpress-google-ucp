<?php
/**
 * Store environment (sandbox or production) and the checks that depend on it.
 *
 * There is no default: until the merchant picks an environment on the General tab, the UCP
 * endpoints answer 503. The choice must match the Stripe mode (sandbox = Stripe test,
 * production = Stripe live), because the Google Pay environment in the profile follows it.
 * HTTPS is required in every environment, except when the site runs on localhost.
 *
 * @package Coalition\GoogleUCP
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Environment helpers.
 */
final class Environment {

	public const SANDBOX    = 'sandbox';
	public const PRODUCTION = 'production';

	/**
	 * The chosen environment: sandbox, production, or '' when none was chosen yet.
	 *
	 * @return string
	 */
	public static function current(): string {
		$value = (string) Options::value( 'environment' );
		return in_array( $value, [ self::SANDBOX, self::PRODUCTION ], true ) ? $value : '';
	}

	/**
	 * Production chosen.
	 *
	 * @return bool
	 */
	public static function is_production(): bool {
		return self::PRODUCTION === self::current();
	}

	/**
	 * Sandbox chosen.
	 *
	 * @return bool
	 */
	public static function is_sandbox(): bool {
		return self::SANDBOX === self::current();
	}

	/**
	 * Stripe mode of the WooCommerce Stripe Gateway: test, live, or '' when it is not installed.
	 *
	 * @return string
	 */
	public static function stripe_mode(): string {
		if ( class_exists( '\WC_Stripe_Mode' ) ) {
			return \WC_Stripe_Mode::is_test() ? 'test' : 'live';
		}
		if ( class_exists( '\WC_Stripe_Helper' ) ) {
			$settings = (array) \WC_Stripe_Helper::get_stripe_settings();
			return 'yes' === ( $settings['testmode'] ?? 'no' ) ? 'test' : 'live';
		}
		return '';
	}

	/**
	 * Stripe mode an environment needs.
	 *
	 * @param string $environment sandbox or production.
	 * @return string test or live.
	 */
	public static function stripe_mode_for( string $environment ): string {
		return self::PRODUCTION === $environment ? 'live' : 'test';
	}

	/**
	 * Whether an environment conflicts with the Stripe mode (Google Pay TEST with Stripe live keys,
	 * or Google Pay PRODUCTION with Stripe test keys). No Stripe plugin: no conflict.
	 *
	 * @param string|null $environment Environment to check (default: the chosen one).
	 * @return bool
	 */
	public static function mismatch( ?string $environment = null ): bool {
		$environment = $environment ?? self::current();
		$stripe      = self::stripe_mode();
		return '' !== $environment && '' !== $stripe && self::stripe_mode_for( $environment ) !== $stripe;
	}

	/**
	 * Whether the site runs on the local machine (localhost, *.localhost, loopback addresses).
	 *
	 * @return bool
	 */
	public static function is_local_host(): bool {
		$host  = strtolower( trim( (string) wp_parse_url( home_url(), PHP_URL_HOST ), '[]' ) );
		$local = 'localhost' === $host || str_ends_with( $host, '.localhost' ) || '::1' === $host
			|| ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) && str_starts_with( $host, '127.' ) );
		/**
		 * Filter whether the site counts as local (HTTPS not required).
		 *
		 * @param bool   $local Local.
		 * @param string $host  Host of home_url().
		 */
		return (bool) apply_filters( 'cucp_is_local_host', $local, $host );
	}

	/**
	 * HTTPS is required everywhere except on localhost.
	 *
	 * @return bool
	 */
	public static function https_ok(): bool {
		return is_ssl() || self::is_local_host();
	}

	/**
	 * Why the UCP endpoints cannot serve requests, or null when they can.
	 *
	 * @return \WP_Error|null
	 */
	public static function problem(): ?\WP_Error {
		if ( ! self::https_ok() ) {
			return new \WP_Error( 'cucp_ssl_required', __( 'HTTPS is required for UCP endpoints.', 'coalition-google-ucp' ), [ 'status' => 403 ] );
		}
		if ( '' === self::current() ) {
			return new \WP_Error( 'cucp_environment_not_set', __( 'The store has not chosen a UCP environment yet.', 'coalition-google-ucp' ), [ 'status' => 503 ] );
		}
		if ( self::mismatch() ) {
			return new \WP_Error( 'cucp_environment_mismatch', __( 'The store\'s payment configuration is incomplete.', 'coalition-google-ucp' ), [ 'status' => 503 ] );
		}
		return null;
	}

	/**
	 * Admin text explaining a mismatch.
	 *
	 * @param string $environment Environment.
	 * @return string
	 */
	public static function mismatch_message( string $environment ): string {
		return self::PRODUCTION === $environment
			? __( 'Production needs the WooCommerce Stripe Gateway in live mode (Google Pay PRODUCTION cannot be charged with Stripe test keys). Switch Stripe to live mode first.', 'coalition-google-ucp' )
			: __( 'Sandbox needs the WooCommerce Stripe Gateway in test mode (Google Pay TEST tokens cannot be charged with Stripe live keys). Switch Stripe to test mode first.', 'coalition-google-ucp' );
	}
}
