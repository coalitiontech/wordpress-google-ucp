<?php
/**
 * Production pre-flight checks (Overview tab): the setup a store needs before it switches the
 * UCP environment to Production. Step-by-step instructions: docs/production-checklist.md.
 *
 * In Production a problem is a Fail (Google checkout breaks) or a Notice (it works, but less
 * reliably or less safely). In Sandbox every problem is a Notice: fix it before switching.
 *
 * @package Coalition\GoogleUCP
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP\Admin;

use Coalition\GoogleUCP\Environment;
use Coalition\GoogleUCP\Options;
use Coalition\GoogleUCP\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Production pre-flight checks.
 */
final class Preflight {

	/**
	 * Plugin folder name of production installs (release ZIPs are built with it).
	 */
	public const FOLDER = 'wordpress-google-ucp';

	/**
	 * A scheduled event this many seconds late means no cron is running.
	 */
	public const CRON_GRACE = 15 * MINUTE_IN_SECONDS;

	/**
	 * Every pre-flight check, in go-live order.
	 *
	 * @return array<int, array{label: string, status: string, message: string}>
	 */
	public static function checks(): array {
		return [
			self::environment_check(),
			Diagnostics::google_pay_merchant_check(),
			self::encryption_key_check(),
			self::wp_rocket_check(),
			self::cron_check(),
			self::ship_to_check(),
			self::folder_check(),
		];
	}

	/**
	 * Environment chosen and matching the WooCommerce Stripe Gateway mode (the UCP endpoints
	 * answer 503 otherwise).
	 *
	 * @return array{label: string, status: string, message: string}
	 */
	public static function environment_check(): array {
		$label       = __( 'Environment and Stripe mode', 'coalition-google-ucp' );
		$environment = Environment::current();
		$fix         = __( 'How to fix: set WooCommerce > Settings > Payments > Stripe to live mode with live keys, then choose Production on the Setup tab (Sandbox goes with Stripe test mode).', 'coalition-google-ucp' );
		if ( '' === $environment ) {
			return self::row( $label, 'fail', __( 'No environment chosen: the UCP endpoints answer 503.', 'coalition-google-ucp' ) . ' ' . $fix );
		}
		if ( Environment::mismatch() ) {
			return self::row( $label, 'fail', Environment::mismatch_message( $environment ) . ' ' . __( 'The UCP endpoints answer 503.', 'coalition-google-ucp' ) . ' ' . $fix );
		}
		if ( ! Environment::is_production() ) {
			return self::row( $label, 'warning', __( 'Sandbox, Stripe in test mode: Google Pay runs in TEST and nobody is charged.', 'coalition-google-ucp' ) . ' ' . $fix );
		}
		return self::row( $label, 'ok', __( 'Production, Stripe in live mode.', 'coalition-google-ucp' ) );
	}

	/**
	 * CUCP_ENCRYPTION_KEY in wp-config.php (else secrets are encrypted with a key derived from
	 * the WordPress salts, and changing the salts makes them unreadable).
	 *
	 * @return array{label: string, status: string, message: string}
	 */
	public static function encryption_key_check(): array {
		$label = __( 'Encryption key (CUCP_ENCRYPTION_KEY)', 'coalition-google-ucp' );
		if ( Secrets::uses_dedicated_key() ) {
			return self::row( $label, 'ok', __( 'Defined in wp-config.php.', 'coalition-google-ucp' ) );
		}
		return self::problem(
			$label,
			'warning',
			__( 'CUCP_ENCRYPTION_KEY is not defined in wp-config.php. The API key, OAuth secret, signing key and checkout sessions are encrypted with a key derived from the WordPress salts, so changing the salts (a common security step) makes them unreadable and Google requests fail.', 'coalition-google-ucp' ),
			__( 'Add define( \'CUCP_ENCRYPTION_KEY\', \'...\' ); with at least 32 random characters to wp-config.php, before going live. Adding it changes the key: afterwards generate a new API key and OAuth client secret and rotate the signing key (Setup and Tools tabs), enter the Google webhook API key again (Setup tab), and update Merchant Center. Open checkouts are lost.', 'coalition-google-ucp' )
		);
	}

	/**
	 * WP Rocket must not cache the UCP profile or the UCP REST API.
	 *
	 * @return array{label: string, status: string, message: string}
	 */
	public static function wp_rocket_check(): array {
		$label = __( 'WP Rocket cache exclusions', 'coalition-google-ucp' );
		if ( ! self::wp_rocket_active() ) {
			return self::row( $label, 'ok', __( 'WP Rocket is not active.', 'coalition-google-ucp' ) );
		}
		$regex   = self::wp_rocket_reject_regex();
		$missing = null === $regex ? self::ucp_paths() : self::paths_not_matched( $regex, self::ucp_paths(), self::home_path() );
		if ( [] === $missing ) {
			return self::row( $label, 'ok', __( 'The UCP profile and REST API are excluded from the WP Rocket cache.', 'coalition-google-ucp' ) );
		}
		return self::problem(
			$label,
			'fail',
			/* translators: %s: paths. */
			sprintf( __( 'WP Rocket is active and does not exclude %s from its cache. A cached response can give Google an old profile or another buyer\'s checkout.', 'coalition-google-ucp' ), implode( ', ', $missing ) ),
			__( 'In WP Rocket > Settings > Advanced Rules > "Never Cache URL(s)", add the two lines /.well-known/ucp and /wp-json/ucp/(.*), save, then clear the WP Rocket cache.', 'coalition-google-ucp' )
		);
	}

	/**
	 * A real server cron (WP-Cron only runs when someone visits the site).
	 *
	 * @return array{label: string, status: string, message: string}
	 */
	public static function cron_check(): array {
		$label = __( 'Server cron', 'coalition-google-ucp' );
		$fix   = __( 'Ask the host for a server cron job that runs every minute: wp cron event run --due-now (WP-CLI) or a request to https://your-site/wp-cron.php?doing_wp_cron, then add define( \'DISABLE_WP_CRON\', true ); to wp-config.php.', 'coalition-google-ucp' );
		if ( ! ( defined( 'DISABLE_WP_CRON' ) && constant( 'DISABLE_WP_CRON' ) ) ) {
			return self::problem(
				$label,
				'warning',
				__( 'Only WP-Cron runs background jobs: order updates to Google, the Stripe order details, the feed and stuck-checkout recovery run only when someone visits the site, and are late at quiet times.', 'coalition-google-ucp' ),
				$fix
			);
		}
		$overdue = self::overdue_events( function_exists( '_get_cron_array' ) ? _get_cron_array() : [], time(), self::CRON_GRACE );
		if ( $overdue > 0 ) {
			return self::problem(
				$label,
				'warning',
				/* translators: 1: number of events, 2: minutes. */
				sprintf( __( 'DISABLE_WP_CRON is set, but %1$d scheduled event(s) are more than %2$d minutes late: the server cron does not seem to run.', 'coalition-google-ucp' ), $overdue, (int) ( self::CRON_GRACE / MINUTE_IN_SECONDS ) ),
				$fix
			);
		}
		return self::row( $label, 'ok', __( 'DISABLE_WP_CRON is set and scheduled events run on time.', 'coalition-google-ucp' ) );
	}

	/**
	 * Google UCP checkout serves United States buyers: the store should ship to the US only.
	 *
	 * @return array{label: string, status: string, message: string}
	 */
	public static function ship_to_check(): array {
		$label     = __( 'Ship-to countries', 'coalition-google-ucp' );
		$countries = self::ship_to_countries();
		if ( [ 'US' ] === $countries ) {
			return self::row( $label, 'ok', __( 'United States only.', 'coalition-google-ucp' ) );
		}
		$shown = array_slice( $countries, 0, 10 );
		$list  = [] === $countries ? __( 'none', 'coalition-google-ucp' ) : implode( ', ', $shown ) . ( count( $countries ) > count( $shown ) ? ', ...' : '' );
		return self::problem(
			$label,
			'warning',
			/* translators: 1: number of countries, 2: country codes. */
			sprintf( __( 'Google checkout ships to %1$d countries (%2$s). Google UCP checkout serves buyers in the United States, and every country here must have working shipping and tax.', 'coalition-google-ucp' ), count( $countries ), $list ),
			__( 'On the Setup tab set "Ship to countries" to United States (this limits Google checkout only), or in WooCommerce > Settings > General set "Shipping location(s)" to "Ship to specific countries only" with United States.', 'coalition-google-ucp' )
		);
	}

	/**
	 * Plugin folder: wordpress-google-ucp (a release ZIP with another folder installs a second
	 * copy instead of updating the plugin).
	 *
	 * @param string|null $basename Plugin basename (default: this plugin's).
	 * @return array{label: string, status: string, message: string}
	 */
	public static function folder_check( ?string $basename = null ): array {
		$label  = __( 'Plugin folder name', 'coalition-google-ucp' );
		$folder = dirname( $basename ?? CUCP_PLUGIN_BASENAME );
		if ( self::FOLDER === $folder ) {
			/* translators: %s: folder name. */
			return self::row( $label, 'ok', sprintf( __( 'Installed in %s.', 'coalition-google-ucp' ), '<code>' . esc_html( $folder ) . '</code>' ) );
		}
		return self::problem(
			$label,
			'warning',
			/* translators: 1: current folder, 2: expected folder. */
			sprintf( __( 'Installed in %1$s, not %2$s. Production release ZIPs use %2$s, so uploading one installs a second copy of the plugin instead of updating this one.', 'coalition-google-ucp' ), '<code>' . esc_html( $folder ) . '</code>', '<code>' . self::FOLDER . '</code>' ),
			/* translators: %s: expected folder. */
			sprintf( __( 'Deactivate the plugin, rename its folder to %s with the file manager or SFTP, then activate it again. Never delete the plugin to do this: deleting removes all its settings and keys.', 'coalition-google-ucp' ), '<code>' . self::FOLDER . '</code>' )
		);
	}

	/**
	 * Whether WP Rocket is active.
	 *
	 * @return bool
	 */
	public static function wp_rocket_active(): bool {
		return defined( 'WP_ROCKET_VERSION' ) || function_exists( 'get_rocket_option' );
	}

	/**
	 * WP Rocket's "never cache" pattern (its defaults, the merchant's rules and other plugins'
	 * filters), or the saved rules when the function is missing; null when it cannot be read.
	 *
	 * @return string|null Alternation of URI regexes (without delimiters).
	 */
	public static function wp_rocket_reject_regex(): ?string {
		if ( function_exists( 'get_rocket_cache_reject_uri' ) ) {
			try {
				$uris = get_rocket_cache_reject_uri();
				return is_string( $uris ) ? $uris : null;
			} catch ( \Throwable $e ) {
				return null;
			}
		}
		$settings = get_option( 'wp_rocket_settings', [] );
		$rules    = is_array( $settings ) && is_array( $settings['cache_reject_uri'] ?? null ) ? $settings['cache_reject_uri'] : [];
		$rules    = array_values( array_filter( array_map( 'trim', array_map( 'strval', $rules ) ) ) );
		return [] === $rules ? '' : implode( '|', $rules );
	}

	/**
	 * The paths (of $paths) that a "never cache" regex does not match. Paths are tried with
	 * and without the site's home path, as WP Rocket adds it to the rules of a subfolder site.
	 *
	 * @param string   $regex     Alternation of URI regexes (WP Rocket's format).
	 * @param string[] $paths     Paths, starting with "/".
	 * @param string   $home_path Home path ('' for a site at the domain root).
	 * @return string[]
	 */
	public static function paths_not_matched( string $regex, array $paths, string $home_path = '' ): array {
		$missing = [];
		foreach ( $paths as $path ) {
			$matched = false;
			if ( '' !== $regex ) {
				foreach ( array_unique( [ $path, $home_path . $path ] ) as $candidate ) {
					if ( 1 === @preg_match( '#^(' . $regex . ')$#', $candidate ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a merchant rule can be an invalid regex.
						$matched = true;
						break;
					}
				}
			}
			if ( ! $matched ) {
				$missing[] = $path;
			}
		}
		return $missing;
	}

	/**
	 * Scheduled events more than $grace seconds late.
	 *
	 * @param array<int|string, mixed> $crons Cron array (timestamp => hooks).
	 * @param int                      $now   Now.
	 * @param int                      $grace Seconds.
	 * @return int
	 */
	public static function overdue_events( array $crons, int $now, int $grace ): int {
		$count = 0;
		foreach ( $crons as $timestamp => $hooks ) {
			if ( is_numeric( $timestamp ) && (int) $timestamp < $now - $grace && is_array( $hooks ) ) {
				foreach ( $hooks as $events ) {
					$count += is_array( $events ) ? count( $events ) : 0;
				}
			}
		}
		return $count;
	}

	/**
	 * Countries Google checkout ships to: "Ship to countries" (Setup tab), or WooCommerce's
	 * shipping countries when it is empty (as CartCalculator::country_allowed()).
	 *
	 * @return string[] Sorted ISO 3166-1 alpha-2 codes.
	 */
	public static function ship_to_countries(): array {
		$countries = array_map( 'strval', (array) Options::value( 'allowed_countries' ) );
		if ( [] === $countries && function_exists( 'WC' ) ) {
			$countries = array_map( 'strval', array_keys( WC()->countries->get_shipping_countries() ) );
		}
		$countries = array_values( array_unique( array_map( 'strtoupper', $countries ) ) );
		sort( $countries );
		return $countries;
	}

	/**
	 * Paths that must never be cached: the profile and the UCP REST API.
	 *
	 * @return string[]
	 */
	private static function ucp_paths(): array {
		return [ '/.well-known/ucp', '/' . rest_get_url_prefix() . '/ucp/v1/checkout-sessions' ];
	}

	/**
	 * Path of the home URL without the trailing slash ('' at the domain root).
	 *
	 * @return string
	 */
	private static function home_path(): string {
		return untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
	}

	/**
	 * A problem row: in Production with its severity, in Sandbox a Notice.
	 *
	 * @param string $label    Label.
	 * @param string $severity Status in Production: warning or fail.
	 * @param string $problem  What is wrong and why it matters (may contain <code>).
	 * @param string $fix      How to fix it (may contain <code>).
	 * @return array{label: string, status: string, message: string}
	 */
	private static function problem( string $label, string $severity, string $problem, string $fix ): array {
		$production = Environment::is_production();
		$message    = $problem . ' <strong>' . esc_html__( 'How to fix:', 'coalition-google-ucp' ) . '</strong> ' . $fix;
		$row        = self::row( $label, $production ? $severity : 'warning', $message );

		/**
		 * Filter a pre-flight problem row (internal: the staging/ add-on adds its "Fix before
		 * switching to Production" wording here).
		 *
		 * @param array  $row      Row: label, status and message.
		 * @param string $severity Status in Production: warning or fail.
		 */
		return (array) apply_filters( 'cucp_preflight_problem', $row, $severity ) + $row;
	}

	/**
	 * A check row.
	 *
	 * @param string $label   Label.
	 * @param string $status  ok, warning or fail.
	 * @param string $message Message (HTML allowed by wp_kses_post).
	 * @return array{label: string, status: string, message: string}
	 */
	private static function row( string $label, string $status, string $message ): array {
		return [
			'label'   => $label,
			'status'  => $status,
			'message' => $message,
		];
	}
}
