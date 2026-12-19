<?php
/**
 * In-memory WooCommerce session used while the plugin calculates a checkout: never saved,
 * never sends a cookie, never reads or writes the sessions table.
 *
 * Other plugins hook into the cart and call the standard session API on WC()->session during
 * our requests (for example PixelYourSite calls save_data()). So this is a WC_Session_Handler:
 * every public method of WooCommerce's handler exists here as a safe in-memory version, and
 * `instanceof \WC_Session_Handler` checks and type hints pass. A method that a newer WooCommerce
 * or another session handler adds is answered by __call() instead of a fatal error.
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce's session API in memory (see the file header).
 */
final class MemorySession extends \WC_Session_Handler {

	/**
	 * Methods called on this session that it does not have (logged once each per request).
	 *
	 * @var array<string, true>
	 */
	private static array $unknown_calls = [];

	/**
	 * In-memory only. The parent constructor is not called: it reads the cookie name and the
	 * sessions table and runs filters, none of which this session uses.
	 */
	public function __construct() {
		$this->_customer_id = 't_' . substr( md5( wp_generate_password( 32, false ) ), 2 );
		$this->_data        = [];
		$this->_dirty       = false;
	}

	/**
	 * Nothing to load and no hooks to add: the session starts empty.
	 *
	 * @return void
	 */
	public function init(): void {}

	/**
	 * No cookie is read or set.
	 *
	 * @return void
	 */
	public function init_session_cookie(): void {}

	/**
	 * No cookie is set.
	 *
	 * @return void
	 */
	public function maybe_set_customer_session_cookie(): void {}

	/**
	 * No cookie is set.
	 *
	 * @param bool $set Whether the cookie should be set (ignored).
	 * @return void
	 */
	public function set_customer_session_cookie( $set ): void {}

	/**
	 * Active, so WooCommerce code that checks it keeps working.
	 *
	 * @return bool
	 */
	public function has_session(): bool {
		return true;
	}

	/**
	 * Nothing expires: the session lives for one calculation.
	 *
	 * @return void
	 */
	public function set_session_expiration(): void {}

	/**
	 * A guest id that is never stored.
	 *
	 * @return string
	 */
	public function generate_customer_id(): string {
		return (string) $this->_customer_id;
	}

	/**
	 * The in-memory guest id.
	 *
	 * @return string
	 */
	public function get_customer_unique_id(): string {
		return (string) $this->_customer_id;
	}

	/**
	 * There is no cookie.
	 *
	 * @return array|false
	 */
	public function get_session_cookie(): array|false {
		return false;
	}

	/**
	 * The in-memory data.
	 *
	 * @return array
	 */
	public function get_session_data(): array {
		return $this->_data;
	}

	/**
	 * The in-memory data (there is no storage).
	 *
	 * @return array
	 */
	public function get_session_data_from_storage(): array {
		return $this->_data;
	}

	/**
	 * Nothing is written to the database.
	 *
	 * @param string $old_session_key Ignored.
	 * @return void
	 */
	public function save_data( $old_session_key = '' ): void {
		$this->_dirty = false;
	}

	/**
	 * Clears the in-memory data; no cookie, no database.
	 *
	 * @return void
	 */
	public function destroy_session(): void {
		$this->forget_session();
	}

	/**
	 * Clears the in-memory data; no cookie, no database.
	 *
	 * @return void
	 */
	public function forget_session(): void {
		$this->_data  = [];
		$this->_dirty = false;
	}

	/**
	 * WooCommerce uses this as a nonce_user_logged_out filter: the user id is returned unchanged.
	 *
	 * @param mixed $uid    User id.
	 * @param mixed $action Nonce action (ignored).
	 * @return mixed
	 */
	public function maybe_update_nonce_user_logged_out( $uid, $action ): mixed {
		return $uid;
	}

	/**
	 * Nothing to clean up: no stored sessions.
	 *
	 * @return void
	 */
	public function cleanup_sessions(): void {}

	/**
	 * Other customers' sessions are never read.
	 *
	 * @param mixed $customer_id   Customer id.
	 * @param mixed $default_value Returned as is.
	 * @return mixed
	 */
	public function get_session( $customer_id, $default_value = false ): mixed {
		return $default_value;
	}

	/**
	 * No stored session is deleted.
	 *
	 * @param mixed $customer_id Customer id.
	 * @return void
	 */
	public function delete_session( $customer_id ): void {}

	/**
	 * No stored session is touched.
	 *
	 * @param mixed $customer_id Customer id.
	 * @param mixed $timestamp   Timestamp.
	 * @return void
	 */
	public function update_session_timestamp( $customer_id, $timestamp ): void {}

	/**
	 * No cookie and no database: the in-memory data is kept.
	 *
	 * @return void
	 */
	public function destroy_session_if_empty(): void {}

	/**
	 * Secure-cookie choice is irrelevant: no cookie is set.
	 *
	 * @return bool
	 */
	protected function use_secure_cookie(): bool {
		return false;
	}

	/**
	 * No hooks are added.
	 *
	 * @return void
	 */
	protected function init_hooks(): void {}

	/**
	 * A method this session does not have (added by a newer WooCommerce, or from another session
	 * handler): a no-op returning null instead of a fatal error, logged once per method.
	 *
	 * @param string $name      Method name.
	 * @param array  $arguments Arguments (ignored).
	 * @return null
	 */
	public function __call( $name, $arguments ) {
		if ( ! isset( self::$unknown_calls[ $name ] ) ) {
			self::$unknown_calls[ $name ] = true;
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->info( 'In-memory session: unknown method ' . sanitize_key( $name ) . '() called by another plugin; ignored', [ 'source' => Logger::SOURCE ] );
			}
		}
		return null;
	}
}
