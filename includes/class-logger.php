<?php
/**
 * Structured Logger for UCP operations.
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Structured logger; every entry is masked by PiiMasker before it is written.
 */
class Logger {

	/**
	 * Log source identifier.
	 */
	public const SOURCE = 'coalition-google-ucp';

	/**
	 * WooCommerce logger instance.
	 *
	 * @var \WC_Logger|null
	 */
	private ?\WC_Logger $wc_logger = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		if ( function_exists( 'wc_get_logger' ) ) {
			$this->wc_logger = wc_get_logger();
		}
	}

	/**
	 * Check if debug logging is enabled.
	 *
	 * @return bool
	 */
	public function is_debug_enabled(): bool {
		$settings = get_option( 'cucp_settings', [] );
		return isset( $settings['debug_logging'] ) && 'yes' === $settings['debug_logging'];
	}

	/**
	 * Log a message with structured context.
	 *
	 * @param string $level Level: debug, info, notice, warning, error, critical.
	 * @param string $message Main message.
	 * @param array  $context Additional context data.
	 */
	public function log( string $level, string $message, array $context = [] ): void {
		if ( 'debug' === $level && ! $this->is_debug_enabled() ) {
			return;
		}

		// Every entry is masked: no names, emails, addresses, phones, tokens or keys reach the log.
		$context           = PiiMasker::mask_array( $context );
		$message           = PiiMasker::mask_string( $message );
		$formatted_context = ! empty( $context ) ? wp_json_encode( $context, JSON_UNESCAPED_SLASHES ) : '';
		$entry             = sprintf( '[%s] %s %s', strtoupper( $level ), $message, $formatted_context );

		if ( $this->wc_logger ) {
			$this->wc_logger->log( $level, $entry, [ 'source' => self::SOURCE ] );
		} else {
			error_log( sprintf( 'CUCP %s', $entry ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Log at debug level.
	 *
	 * @param string $message Message.
	 * @param array  $context Context (masked before writing).
	 */
	public function debug( string $message, array $context = [] ): void {
		$this->log( 'debug', $message, $context );
	}

	/**
	 * Log at info level.
	 *
	 * @param string $message Message.
	 * @param array  $context Context (masked before writing).
	 */
	public function info( string $message, array $context = [] ): void {
		$this->log( 'info', $message, $context );
	}

	/**
	 * Log at warning level.
	 *
	 * @param string $message Message.
	 * @param array  $context Context (masked before writing).
	 */
	public function warning( string $message, array $context = [] ): void {
		$this->log( 'warning', $message, $context );
	}

	/**
	 * Log at error level.
	 *
	 * @param string $message Message.
	 * @param array  $context Context (masked before writing).
	 */
	public function error( string $message, array $context = [] ): void {
		$this->log( 'error', $message, $context );
	}
}
