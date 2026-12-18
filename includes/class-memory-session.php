<?php
/**
 * In-memory WooCommerce session used by CartCalculator: never saved, never sends a cookie.
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

final class MemorySession extends \WC_Session {

	/**
	 * Mark the session as active so WooCommerce code that checks it keeps working.
	 *
	 * @return bool
	 */
	public function has_session() {
		return true;
	}
}
