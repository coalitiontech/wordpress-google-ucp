<?php
/**
 * Errors thrown during UCP requests, with the plugin, theme or file they came from.
 *
 * UCP requests run WooCommerce's cart, order and payment hooks, so any plugin on the store can
 * run code inside them (tracking, caching, checkout plugins). When that code throws, the request
 * answers a proper UCP error instead of HTTP 500 (see RestApi), the error is logged with its
 * source, and the last ones are kept for the Overview health check.
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Records and summarizes errors thrown during UCP requests.
 */
final class ThirdPartyErrors {

	/**
	 * Option: the last errors (newest last), not autoloaded.
	 */
	public const OPTION = 'cucp_third_party_errors';

	/**
	 * How many errors are kept.
	 */
	public const KEEP = 50;

	/**
	 * Log, store and return one error.
	 *
	 * @param \Throwable $error   The error.
	 * @param string     $context Where it happened (create, update, complete, sweep...).
	 * @return array{time: string, context: string, kind: string, slug: string, name: string, file: string, line: int, class: string, message: string}
	 */
	public static function record( \Throwable $error, string $context ): array {
		$source = self::source_of( $error );
		$entry  = [
			'time'    => gmdate( 'Y-m-d H:i:s' ),
			'context' => sanitize_key( $context ),
			'kind'    => $source['kind'],
			'slug'    => $source['slug'],
			'name'    => $source['name'],
			'file'    => $source['file'],
			'line'    => $source['line'],
			'class'   => get_class( $error ),
			'message' => PiiMasker::mask_string( mb_substr( $error->getMessage(), 0, 300 ) ),
		];

		$logger = Plugin::instance()->logger ?? new Logger();
		$logger->error(
			'self' === $entry['kind'] ? 'Error in this plugin during a UCP request' : 'Error from another plugin during a UCP request',
			[
				'context' => $entry['context'],
				'source'  => $entry['name'],
				'file'    => $entry['file'] . ':' . $entry['line'],
				'error'   => $entry['class'] . ': ' . $entry['message'],
			]
		);

		$all   = get_option( self::OPTION, [] );
		$all   = is_array( $all ) ? $all : [];
		$all[] = $entry;
		update_option( self::OPTION, array_slice( $all, -self::KEEP ), false );
		return $entry;
	}

	/**
	 * Errors of the last days, newest first.
	 *
	 * @param int $days Days.
	 * @return array<int, array>
	 */
	public static function recent( int $days = 7 ): array {
		$all    = get_option( self::OPTION, [] );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$recent = array_filter( is_array( $all ) ? $all : [], static fn( $e ) => is_array( $e ) && (string) ( $e['time'] ?? '' ) >= $cutoff );
		return array_reverse( array_values( $recent ) );
	}

	/**
	 * Recent errors grouped by source: name, count and the latest one.
	 *
	 * @param int $days Days.
	 * @return array<int, array{name: string, kind: string, count: int, last: array}>
	 */
	public static function summary( int $days = 7 ): array {
		$groups = [];
		foreach ( self::recent( $days ) as $entry ) {
			$key = (string) ( $entry['kind'] ?? '' ) . ':' . (string) ( $entry['slug'] ?? '' );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = [
					'name'  => (string) ( $entry['name'] ?? '' ),
					'kind'  => (string) ( $entry['kind'] ?? '' ),
					'count' => 0,
					'last'  => $entry,
				];
			}
			++$groups[ $key ]['count'];
		}
		return array_values( $groups );
	}

	/**
	 * Where an error came from: the first file in its stack (the error's own file first) that
	 * belongs to another plugin, a must-use plugin or a theme. If none does, WooCommerce, this
	 * plugin or WordPress core.
	 *
	 * @param \Throwable $error The error.
	 * @return array{kind: string, slug: string, name: string, file: string, line: int}
	 */
	public static function source_of( \Throwable $error ): array {
		$frames = [ [ $error->getFile(), $error->getLine() ] ];
		foreach ( $error->getTrace() as $frame ) {
			if ( isset( $frame['file'] ) ) {
				$frames[] = [ (string) $frame['file'], (int) ( $frame['line'] ?? 0 ) ];
			}
		}

		$fallback = null;
		foreach ( $frames as [ $file, $line ] ) {
			$where = self::locate( (string) $file );
			if ( null === $where ) {
				continue;
			}
			$where['line'] = (int) $line;
			if ( in_array( $where['kind'], [ 'plugin', 'mu-plugin', 'theme' ], true ) ) {
				return $where;
			}
			$fallback ??= $where;
		}
		return $fallback ?? [
			'kind' => 'unknown',
			'slug' => '',
			'name' => __( 'Unknown', 'coalition-google-ucp' ),
			'file' => wp_basename( $error->getFile() ),
			'line' => $error->getLine(),
		];
	}

	/**
	 * The plugin, theme or other part of the site a file belongs to.
	 *
	 * @param string $file Absolute path.
	 * @return array{kind: string, slug: string, name: string, file: string, line: int}|null
	 */
	private static function locate( string $file ): ?array {
		$file = wp_normalize_path( $file );
		$own  = wp_normalize_path( trailingslashit( CUCP_PLUGIN_DIR ) );
		if ( str_starts_with( $file, $own ) ) {
			return self::where( 'self', 'coalition-google-ucp', __( 'Coalition Google UCP (this plugin)', 'coalition-google-ucp' ), substr( $file, strlen( $own ) ) );
		}
		foreach ( self::roots() as $kind => $root ) {
			$root = self::matching_root( $file, $root );
			if ( null === $root ) {
				continue;
			}
			$relative = substr( $file, strlen( $root ) );
			$slug     = strtok( $relative, '/' );
			$slug     = 'mu-plugin' === $kind && ! str_contains( $relative, '/' ) ? basename( $relative, '.php' ) : (string) $slug;
			if ( 'plugin' === $kind && 'woocommerce' === $slug ) {
				return self::where( 'woocommerce', 'woocommerce', 'WooCommerce', $relative );
			}
			return self::where( $kind, $slug, self::name_of( $kind, $slug, $root ), $relative );
		}
		if ( defined( 'ABSPATH' ) && str_starts_with( $file, wp_normalize_path( ABSPATH ) ) ) {
			return self::where( 'core', 'core', 'WordPress', substr( $file, strlen( wp_normalize_path( ABSPATH ) ) ) );
		}
		return null;
	}

	/**
	 * The folder as the file's path starts with it: as configured, or its real path (PHP reports
	 * files of symlinked plugins by their real path).
	 *
	 * @param string $file Normalized absolute path.
	 * @param string $root Folder.
	 * @return string|null Normalized folder with a trailing slash, or null when the file is not in it.
	 */
	private static function matching_root( string $file, string $root ): ?string {
		if ( '' === $root ) {
			return null;
		}
		$real = realpath( $root );
		foreach ( array_unique( array_filter( [ $root, false !== $real ? $real : '' ] ) ) as $candidate ) {
			$candidate = wp_normalize_path( trailingslashit( $candidate ) );
			if ( '/' !== $candidate && str_starts_with( $file, $candidate ) ) {
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * Folders of other code on the site, by kind.
	 *
	 * @return array<string, string>
	 */
	private static function roots(): array {
		$roots = [
			'plugin'    => defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '',
			'mu-plugin' => defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : '',
			'theme'     => function_exists( 'get_theme_root' ) ? get_theme_root() : '',
		];
		/**
		 * Filter the folders searched for the source of an error (kind => absolute path).
		 *
		 * @param array<string, string> $roots Folders.
		 */
		return array_filter( (array) apply_filters( 'cucp_third_party_roots', $roots ), 'is_string' );
	}

	/**
	 * Display name of a plugin or theme: the "Plugin Name" header of its main file (read from the
	 * folder it was found in), the theme's name, or else its folder name.
	 *
	 * @param string $kind plugin, mu-plugin or theme.
	 * @param string $slug Folder (or file) name.
	 * @param string $root Folder of that kind (normalized, with a trailing slash).
	 * @return string
	 */
	private static function name_of( string $kind, string $slug, string $root ): string {
		if ( 'theme' === $kind && function_exists( 'wp_get_theme' ) ) {
			$theme = wp_get_theme( $slug );
			return $theme->exists() ? (string) $theme->get( 'Name' ) : $slug;
		}
		$files = is_dir( $root . $slug ) ? (array) glob( $root . $slug . '/*.php' ) : [ $root . $slug . '.php' ];
		foreach ( $files as $file ) {
			if ( is_string( $file ) && is_readable( $file ) ) {
				$header = get_file_data( $file, [ 'name' => 'Plugin Name' ] );
				if ( '' !== trim( (string) $header['name'] ) ) {
					return trim( (string) $header['name'] );
				}
			}
		}
		return $slug;
	}

	/**
	 * Build a source.
	 *
	 * @param string $kind     Kind.
	 * @param string $slug     Slug.
	 * @param string $name     Display name.
	 * @param string $relative File, relative to its folder.
	 * @return array{kind: string, slug: string, name: string, file: string, line: int}
	 */
	private static function where( string $kind, string $slug, string $name, string $relative ): array {
		return [
			'kind' => $kind,
			'slug' => $slug,
			'name' => $name,
			'file' => $relative,
			'line' => 0,
		];
	}
}
