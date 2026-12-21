<?php
/**
 * Build the production and staging release ZIPs from a git tag or commit.
 *
 * Usage (from the plugin folder):
 *
 *     php bin/build-release.php [<tag-or-commit>] [--out=<dir>] [--force]
 *
 * - <tag-or-commit>: what to build (default HEAD). Only committed files are used (git archive).
 * - --out: where the ZIPs go (default: the CUCP_RELEASE_DIR environment variable, else
 *   <home>/ucp-releases).
 * - --force: replace ZIPs that already exist (otherwise the build refuses).
 *
 * Writes:
 *
 * - wordpress-google-ucp-<version>-<shortsha>.zip (production): top folder wordpress-google-ucp,
 *   without staging/, tests and dev files.
 * - wordpress-google-ucp-main-<version>-<shortsha>.zip (staging): top folder
 *   wordpress-google-ucp-main, the production files plus staging/.
 *
 * Refuses to build from a dirty working tree, or when the plugin header's Version, CUCP_VERSION
 * and the version tag (if any) disagree. Verifies both ZIPs after writing them.
 *
 * A developer tool: not part of either ZIP, not loaded by WordPress.
 *
 * @package Coalition\GoogleUCP
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

const CUCP_BUILD_MAIN_FILE   = 'coalition-google-ucp.php';
const CUCP_BUILD_PROD_FOLDER = 'wordpress-google-ucp';
const CUCP_BUILD_STAG_FOLDER = 'wordpress-google-ucp-main';

/**
 * Files never shipped in either ZIP (paths relative to the plugin folder): tests, dev tooling,
 * agent files and internal docs. Keep in sync with docs/staging-production-split.md.
 */
const CUCP_BUILD_EXCLUDE = [
	// Folders.
	'#^tests/#',
	'#^bin/#',
	'#^vendor/#',
	'#^node_modules/#',
	'#^\.github/#',
	'#^\.claude/#',
	'#^\.phpunit\.cache/#',
	// Dev and config files.
	'#^composer\.(json|lock)$#',
	'#^package(-lock)?\.json$#',
	'#^\.?phpunit\.xml(\.dist)?$#',
	'#^\.?phpcs\.xml(\.dist)?$#',
	'#^phpstan[^/]*\.neon(\.dist)?$#',
	'#^\.git(ignore|attributes|modules)$#',
	'#^\.editorconfig$#',
	'#(^|/)\.env(\..*)?$#',
	'#(^|/)\.DS_Store$#',
	// Agent instructions.
	'#^AGENTS\.md$#',
	'#^CLAUDE\.md$#',
	'#^UCP_AUDIT_PROMPT\.md$#',
	// Internal docs (drafts, reviews, planning and the dev status tracker).
	'#^docs/review-round[^/]*\.md$#',
	'#^docs/staging-production-split\.md$#',
	'#^docs/ucp-status\.md$#',
];

/** Staging-only folder: in the staging ZIP only. */
const CUCP_BUILD_STAGING_PREFIX = 'staging/';

exit( cucp_build_main( array_slice( $argv, 1 ) ) );

/**
 * Run the build.
 *
 * @param string[] $args Command-line arguments.
 * @return int Exit code.
 */
function cucp_build_main( array $args ): int {
	$ref   = 'HEAD';
	$out   = '';
	$force = false;
	foreach ( $args as $arg ) {
		if ( '--force' === $arg ) {
			$force = true;
		} elseif ( str_starts_with( $arg, '--out=' ) ) {
			$out = substr( $arg, 6 );
		} elseif ( '--help' === $arg || '-h' === $arg ) {
			fwrite( STDOUT, "Usage: php bin/build-release.php [<tag-or-commit>] [--out=<dir>] [--force]\n" );
			return 0;
		} elseif ( str_starts_with( $arg, '-' ) ) {
			return cucp_build_fail( "Unknown option: $arg" );
		} else {
			$ref = $arg;
		}
	}

	$root = dirname( __DIR__ );
	if ( ! is_file( $root . '/' . CUCP_BUILD_MAIN_FILE ) ) {
		return cucp_build_fail( 'Run this from the plugin repository (main plugin file not found).' );
	}
	if ( ! class_exists( ZipArchive::class ) ) {
		return cucp_build_fail( 'The PHP zip extension is required.' );
	}

	// 1. Clean working tree only.
	[ $code, $status ] = cucp_build_git( $root, [ 'status', '--porcelain', '--untracked-files=normal' ] );
	if ( 0 !== $code ) {
		return cucp_build_fail( 'git status failed: ' . $status );
	}
	if ( '' !== trim( $status ) ) {
		$lines = array_slice( explode( "\n", rtrim( $status ) ), 0, 20 );
		return cucp_build_fail( "The working tree is not clean. Commit or stash first:\n  " . implode( "\n  ", $lines ) );
	}

	// 2. What to build.
	[ $code, $sha ] = cucp_build_git( $root, [ 'rev-parse', '--verify', '--quiet', $ref . '^{commit}' ] );
	$sha            = trim( $sha );
	if ( 0 !== $code || ! preg_match( '/^[0-9a-f]{40}$/', $sha ) ) {
		return cucp_build_fail( "Not a tag or commit: $ref" );
	}
	[ , $short ] = cucp_build_git( $root, [ 'rev-parse', '--short=7', $sha ] );
	$short       = trim( $short );

	// 3. Version: plugin header, CUCP_VERSION and the version tag must agree.
	[ $code, $main ] = cucp_build_git( $root, [ 'show', $sha . ':' . CUCP_BUILD_MAIN_FILE ] );
	if ( 0 !== $code ) {
		return cucp_build_fail( 'The main plugin file is not in ' . $short . '.' );
	}
	$version = cucp_build_header_version( $main );
	$const   = preg_match( "/define\(\s*'CUCP_VERSION',\s*'([^']+)'\s*\)/", $main, $m ) ? $m[1] : '';
	if ( '' === $version || ! preg_match( '/^\d+\.\d+\.\d+(?:[-.][0-9A-Za-z.]+)?$/', $version ) ) {
		return cucp_build_fail( 'No valid Version in the plugin header.' );
	}
	if ( $const !== $version ) {
		return cucp_build_fail( "Plugin header Version ($version) and CUCP_VERSION ($const) differ." );
	}
	[ $is_tag ] = cucp_build_git( $root, [ 'rev-parse', '--verify', '--quiet', 'refs/tags/' . $ref ] );
	[ , $tags ] = cucp_build_git( $root, [ 'tag', '--points-at', $sha ] );
	$tags       = array_filter( array_map( 'trim', explode( "\n", $tags ) ) );
	if ( 0 === $is_tag ) {
		$tags[] = $ref;
	}
	$version_tags = array_values( array_unique( array_filter( $tags, static fn( $t ) => (bool) preg_match( '/^v?\d+\.\d+\.\d+/', $t ) ) ) );
	if ( 0 === $is_tag && ! in_array( $ref, $version_tags, true ) ) {
		return cucp_build_fail( "Tag $ref is not a version tag (expected v$version)." );
	}
	foreach ( $version_tags as $tag ) {
		if ( ltrim( $tag, 'v' ) !== $version ) {
			return cucp_build_fail( "Tag $tag does not match the plugin version $version." );
		}
	}
	if ( [] === $version_tags ) {
		fwrite( STDOUT, "Note: no version tag points at $short; building version $version from a commit.\n" );
	} else {
		fwrite( STDOUT, 'Tag ' . implode( ', ', $version_tags ) . " matches version $version.\n" );
	}

	// 4. Output paths.
	$out = '' !== $out ? $out : (string) getenv( 'CUCP_RELEASE_DIR' );
	if ( '' === $out ) {
		$home = (string) ( getenv( 'USERPROFILE' ) ?: getenv( 'HOME' ) );
		if ( '' === $home ) {
			return cucp_build_fail( 'No output folder: pass --out=<dir>.' );
		}
		$out = $home . DIRECTORY_SEPARATOR . 'ucp-releases';
	}
	if ( ! is_dir( $out ) && ! mkdir( $out, 0755, true ) ) {
		return cucp_build_fail( "Cannot create $out" );
	}
	$out     = rtrim( (string) realpath( $out ), '\\/' );
	$targets = [
		'production' => [ CUCP_BUILD_PROD_FOLDER, $out . DIRECTORY_SEPARATOR . CUCP_BUILD_PROD_FOLDER . "-$version-$short.zip" ],
		'staging'    => [ CUCP_BUILD_STAG_FOLDER, $out . DIRECTORY_SEPARATOR . CUCP_BUILD_STAG_FOLDER . "-$version-$short.zip" ],
	];
	foreach ( $targets as [ , $file ] ) {
		if ( file_exists( $file ) && ! $force ) {
			return cucp_build_fail( "$file already exists. Pass --force to replace it." );
		}
	}

	// 5. Export the committed files (LF line endings, as committed).
	$tmp = tempnam( sys_get_temp_dir(), 'cucp' );
	if ( false === $tmp ) {
		return cucp_build_fail( 'Cannot create a temporary file.' );
	}
	try {
		[ $code, $err ] = cucp_build_git( $root, [ '-c', 'core.autocrlf=false', 'archive', '--format=zip', '-o', $tmp, $sha ] );
		if ( 0 !== $code ) {
			return cucp_build_fail( 'git archive failed: ' . $err );
		}
		$files = cucp_build_read_zip( $tmp );
	} finally {
		@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort.
	}

	$production = [];
	$staging    = [];
	foreach ( $files as $path => $content ) {
		if ( cucp_build_is_excluded( $path ) ) {
			continue;
		}
		$staging[ $path ] = $content;
		if ( ! str_starts_with( $path, CUCP_BUILD_STAGING_PREFIX ) ) {
			$production[ $path ] = $content;
		}
	}

	// 6. Write.
	foreach ( [ 'production' => $production, 'staging' => $staging ] as $build => $set ) {
		[ $folder, $file ] = $targets[ $build ];
		$error             = cucp_build_write_zip( $file, $folder, $set );
		if ( null !== $error ) {
			return cucp_build_fail( $error );
		}
	}

	// 7. Verify what was written.
	$problems = cucp_build_verify( $targets, $version, $production, $staging );
	foreach ( $targets as $build => [ $folder, $file ] ) {
		$zip   = new ZipArchive();
		$count = true === $zip->open( $file ) ? $zip->numFiles : 0;
		$zip->close();
		fwrite( STDOUT, sprintf( "%-10s %s\n           %d files, %s bytes\n", $build, $file, $count, number_format( (int) filesize( $file ) ) ) );
	}
	if ( [] !== $problems ) {
		foreach ( $targets as [ , $file ] ) {
			@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- remove a bad build.
		}
		return cucp_build_fail( "Verification failed; the ZIPs were deleted:\n  " . implode( "\n  ", $problems ) );
	}
	fwrite( STDOUT, "Verified:\n  - both ZIPs contain " . CUCP_BUILD_MAIN_FILE . " (Version $version) in their top folder\n  - the production ZIP has no staging/ file and no file referencing a staging class\n  - the staging ZIP is the production files plus staging/\n  - no test, dev or config file in either ZIP\n" );
	return 0;
}

/**
 * Run git in the repository, without a shell.
 *
 * @param string   $root Repository folder.
 * @param string[] $args Git arguments.
 * @return array{0: int, 1: string} Exit code and output (stdout, or stderr on failure).
 */
function cucp_build_git( string $root, array $args ): array {
	$process = proc_open( array_merge( [ 'git' ], $args ), [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, $root );
	if ( ! is_resource( $process ) ) {
		return [ 1, 'Cannot run git.' ];
	}
	$stdout = (string) stream_get_contents( $pipes[1] );
	$stderr = (string) stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$code = proc_close( $process );
	return [ $code, 0 === $code ? $stdout : trim( $stderr . $stdout ) ];
}

/**
 * The Version line of a plugin header.
 *
 * @param string $source Main plugin file.
 * @return string
 */
function cucp_build_header_version( string $source ): string {
	return preg_match( '/^[ \t\/*#@]*Version:\s*(\S+)/mi', $source, $m ) ? $m[1] : '';
}

/**
 * Whether a path is left out of both ZIPs.
 *
 * @param string $path Path relative to the plugin folder.
 * @return bool
 */
function cucp_build_is_excluded( string $path ): bool {
	foreach ( CUCP_BUILD_EXCLUDE as $pattern ) {
		if ( preg_match( $pattern, $path ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Files of a ZIP (directories skipped).
 *
 * @param string $file ZIP file.
 * @return array<string, string> Path => content, sorted by path.
 */
function cucp_build_read_zip( string $file ): array {
	$zip = new ZipArchive();
	if ( true !== $zip->open( $file ) ) {
		throw new RuntimeException( "Cannot open $file" );
	}
	$files = [];
	for ( $i = 0; $i < $zip->numFiles; $i++ ) {
		$name = (string) $zip->getNameIndex( $i );
		if ( '' === $name || str_ends_with( $name, '/' ) ) {
			continue;
		}
		$files[ $name ] = (string) $zip->getFromIndex( $i );
	}
	$zip->close();
	ksort( $files, SORT_STRING );
	return $files;
}

/**
 * Write a ZIP with every file under one top folder.
 *
 * @param string                $file   ZIP file.
 * @param string                $folder Top folder.
 * @param array<string, string> $files  Path => content.
 * @return string|null Error, or null.
 */
function cucp_build_write_zip( string $file, string $folder, array $files ): ?string {
	if ( file_exists( $file ) && ! unlink( $file ) ) {
		return "Cannot replace $file";
	}
	$zip = new ZipArchive();
	if ( true !== $zip->open( $file, ZipArchive::CREATE | ZipArchive::EXCL ) ) {
		return "Cannot create $file";
	}
	foreach ( $files as $path => $content ) {
		$zip->addFromString( $folder . '/' . $path, $content );
	}
	return $zip->close() ? null : "Cannot write $file";
}

/**
 * Check the written ZIPs.
 *
 * @param array<string, array{0: string, 1: string}> $targets    Build => [folder, file].
 * @param string                                     $version    Expected version.
 * @param array<string, string>                      $production Expected production files.
 * @param array<string, string>                      $staging    Expected staging files.
 * @return string[] Problems (empty when all is well).
 */
function cucp_build_verify( array $targets, string $version, array $production, array $staging ): array {
	$problems = [];
	$read     = [];
	foreach ( $targets as $build => [ $folder, $file ] ) {
		$entries = [];
		foreach ( cucp_build_read_zip( $file ) as $name => $content ) {
			if ( ! str_starts_with( $name, $folder . '/' ) || str_contains( $name, '..' ) || str_contains( $name, '\\' ) ) {
				$problems[] = "$build: unexpected entry $name";
				continue;
			}
			$entries[ substr( $name, strlen( $folder ) + 1 ) ] = $content;
		}
		$read[ $build ] = $entries;

		if ( ! isset( $entries[ CUCP_BUILD_MAIN_FILE ] ) ) {
			$problems[] = "$build: no $folder/" . CUCP_BUILD_MAIN_FILE;
		} elseif ( cucp_build_header_version( $entries[ CUCP_BUILD_MAIN_FILE ] ) !== $version ) {
			$problems[] = "$build: the main plugin file is not version $version";
		}
		foreach ( array_keys( $entries ) as $path ) {
			if ( cucp_build_is_excluded( $path ) ) {
				$problems[] = "$build: dev file $path";
			}
		}
	}

	$prod = $read['production'] ?? [];
	$stag = $read['staging'] ?? [];
	if ( $prod !== $production ) {
		$problems[] = 'production: the ZIP does not match the exported files';
	}
	if ( $stag !== $staging ) {
		$problems[] = 'staging: the ZIP does not match the exported files';
	}

	// Production: no staging/ file.
	foreach ( array_keys( $prod ) as $path ) {
		if ( str_starts_with( $path, CUCP_BUILD_STAGING_PREFIX ) ) {
			$problems[] = "production: staging file $path";
		}
	}

	// Staging: exactly the production files plus staging/.
	$staging_only = array_filter( $stag, static fn( $p ) => str_starts_with( $p, CUCP_BUILD_STAGING_PREFIX ), ARRAY_FILTER_USE_KEY );
	if ( array_diff_key( $stag, $staging_only ) !== $prod ) {
		$problems[] = 'staging: the files outside staging/ differ from the production ZIP';
	}
	if ( ! isset( $staging_only[ CUCP_BUILD_STAGING_PREFIX . 'bootstrap.php' ] ) ) {
		$problems[] = 'staging: no staging/bootstrap.php';
	}

	// Production: no file references a staging class (names read from the staging/ PHP files).
	$symbols = [];
	foreach ( $staging_only as $path => $content ) {
		if ( str_ends_with( $path, '.php' ) && preg_match_all( '/^\s*(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+([A-Za-z_][A-Za-z0-9_]*)/m', $content, $m ) ) {
			$symbols = array_merge( $symbols, $m[1] );
		}
	}
	$symbols = array_values( array_unique( $symbols ) );
	if ( [] === $symbols ) {
		$problems[] = 'staging: no class found in staging/ (cannot check the production ZIP)';
	}
	$patterns = array_map( static fn( $s ) => '/\b' . preg_quote( $s, '/' ) . '\b/', $symbols );
	$patterns[] = '/GoogleUCP\\\\+Staging\b/';
	foreach ( $prod as $path => $content ) {
		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $content ) ) {
				$problems[] = "production: $path references a staging class ($pattern)";
			}
		}
	}
	if ( [] === $problems ) {
		fwrite( STDOUT, 'Staging classes checked: ' . implode( ', ', $symbols ) . ", namespace Coalition\\GoogleUCP\\Staging.\n" );
	}
	return $problems;
}

/**
 * Print an error.
 *
 * @param string $message Message.
 * @return int Exit code.
 */
function cucp_build_fail( string $message ): int {
	fwrite( STDERR, "Build refused: $message\n" );
	return 1;
}
