<?php
/**
 * Simulated payments ("sandbox mode") and pre-switch wording for the staging build: the admin side.
 *
 * Plugs into hooks fired by core (admin/class-settings.php, admin/class-diagnostics.php,
 * admin/class-preflight.php). Without this file the dashboard has no Sandbox mode field, no
 * sandbox notices or rows, and no "Fix before switching to Production." wording. In the
 * "Preview production view" (StagingView) the field, rows, wording and the sandbox admin notices
 * are hidden too. The preview changes nothing stored: simulated payments stay as they are.
 *
 * @package Coalition\GoogleUCP\Staging
 */

namespace Coalition\GoogleUCP\Staging;

use Coalition\GoogleUCP\Admin\Settings;
use Coalition\GoogleUCP\Environment;
use Coalition\GoogleUCP\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Sandbox mode in the dashboard.
 */
final class SandboxAdmin {

	/**
	 * Register the hooks.
	 */
	public static function register(): void {
		add_filter( 'cucp_settings_fields', [ self::class, 'fields' ] );
		add_filter( 'cucp_sanitize_settings', [ self::class, 'sanitize' ], 10, 2 );
		add_action( 'admin_notices', [ self::class, 'render_notice' ] );
		add_action( 'cucp_payments_status_rows', [ self::class, 'render_status_row' ] );
		add_filter( 'cucp_health_checks', [ self::class, 'health_check' ] );
		add_filter( 'cucp_preflight_problem', [ self::class, 'preflight_problem' ] );
	}

	/**
	 * Filter cucp_settings_fields: the Sandbox mode checkbox on the Setup tab, and the note on
	 * simulated payments in the Environment help.
	 *
	 * @param mixed $fields Field definitions per option group.
	 * @return mixed
	 */
	public static function fields( $fields ) {
		if ( is_array( $fields ) && isset( $fields['cucp_general']['environment']['help'] ) && Settings::shows_staging_items() ) {
			$fields['cucp_general']['environment']['help'] .= ' ' . __( 'Simulated payments are only possible in sandbox with Stripe in test mode.', 'coalition-google-ucp' );
		}
		if ( is_array( $fields ) && isset( $fields['cucp_payments'] ) && is_array( $fields['cucp_payments'] ) ) {
			$fields['cucp_payments']['sandbox_mode'] = [
				'label'    => __( 'Sandbox mode', 'coalition-google-ucp' ),
				'type'     => 'checkbox',
				'checkbox' => __( 'Simulate payments when no real gateway is available (TEST ONLY)', 'coalition-google-ucp' ),
				'help'     => __( 'Off by default. When on and the Stripe gateway is not available, /complete skips the charge and marks the order as paid without taking money. When off, /complete returns payment_failed instead. Not allowed in Production. A real gateway is always used when available.', 'coalition-google-ucp' ),
				// Staging-only: hidden in the production preview (not posted, so kept as stored).
				'staging'  => true,
			];
		}
		return $fields;
	}

	/**
	 * Filter cucp_sanitize_settings: sandbox mode only in Sandbox with Stripe in test mode, and
	 * choosing Production turns it off.
	 *
	 * @param mixed  $clean Sanitized values.
	 * @param string $group Option group.
	 * @return mixed
	 */
	public static function sanitize( $clean, $group ) {
		if ( ! is_array( $clean ) ) {
			return $clean;
		}
		if ( 'cucp_payments' === $group && 'yes' === ( $clean['sandbox_mode'] ?? '' ) && ( ! Environment::is_sandbox() || 'test' !== Environment::stripe_mode() ) ) {
			$clean['sandbox_mode'] = 'no';
			Settings::notice( $group, 'cucp_sandbox_blocked', __( 'Simulated payments need the Sandbox environment and the WooCommerce Stripe Gateway in test mode. Sandbox mode was turned off.', 'coalition-google-ucp' ), 'error' );
		}
		if ( 'cucp_general' === $group && 'production' === ( $clean['environment'] ?? '' ) && 'yes' === Options::get( 'sandbox_mode', 'no' ) ) {
			Options::update( [ 'sandbox_mode' => 'no' ] );
			Settings::notice( $group, 'cucp_sandbox_blocked', __( 'Sandbox mode (simulated payments) is not allowed in Production. It was turned off.', 'coalition-google-ucp' ), 'warning' );
		}
		return $clean;
	}

	/**
	 * Persistent warning on every admin screen while simulated payments are on. Hidden in the
	 * "Preview production view", which shows the dashboard as the production build does.
	 */
	public static function render_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || 'yes' !== Options::get( 'sandbox_mode', 'no' ) || ! Settings::shows_staging_items() ) {
			return;
		}

		if ( ! SandboxPayments::is_active() ) {
			?>
			<div class="notice notice-error">
				<p><strong><?php esc_html_e( 'Google UCP: simulated payments are blocked.', 'coalition-google-ucp' ); ?></strong>
				<?php esc_html_e( 'Sandbox mode is switched on, but it only works in the Sandbox environment with the WooCommerce Stripe Gateway in test mode, so it is ignored. Turn sandbox mode off (Setup tab).', 'coalition-google-ucp' ); ?></p>
			</div>
			<?php
			return;
		}

		?>
		<div class="notice notice-warning">
			<p><strong><?php esc_html_e( 'Google UCP sandbox mode is ON.', 'coalition-google-ucp' ); ?></strong>
			<?php esc_html_e( 'When no real payment gateway is available, checkouts are simulated: no card is charged, but orders are marked as paid. For testing only. Turn it off before going live.', 'coalition-google-ucp' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Action cucp_payments_status_rows: whether simulated payments are active.
	 */
	public static function render_status_row(): void {
		if ( ! Settings::shows_staging_items() ) {
			return;
		}
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Simulated payments', 'coalition-google-ucp' ); ?></th>
			<td><?php echo SandboxPayments::is_active() ? esc_html__( 'Active', 'coalition-google-ucp' ) : esc_html__( 'Not active', 'coalition-google-ucp' ); ?></td>
		</tr>
		<?php
	}

	/**
	 * Filter cucp_health_checks: the Sandbox mode row.
	 *
	 * @param mixed $checks Health checks.
	 * @return mixed
	 */
	public static function health_check( $checks ) {
		if ( ! is_array( $checks ) || ! Settings::shows_staging_items() ) {
			return $checks;
		}
		$label = __( 'Sandbox mode', 'coalition-google-ucp' );
		if ( 'yes' === Options::get( 'sandbox_mode', 'no' ) && ! SandboxPayments::is_active() ) {
			$checks[] = [
				'label'   => $label,
				'status'  => 'fail',
				'message' => __( 'Sandbox mode is on but simulated payments are blocked: they need the Sandbox environment and Stripe in test mode. Turn it off.', 'coalition-google-ucp' ),
			];
		} elseif ( SandboxPayments::is_active() ) {
			$checks[] = [
				'label'   => $label,
				'status'  => 'warning',
				'message' => __( 'ON: when no real gateway is available, payments are simulated and orders are marked paid without charging. Test only.', 'coalition-google-ucp' ),
			];
		} else {
			$checks[] = [
				'label'   => $label,
				'status'  => 'ok',
				'message' => __( 'Off: /complete fails with payment_failed if no real gateway is available.', 'coalition-google-ucp' ),
			];
		}
		return $checks;
	}

	/**
	 * Filter cucp_preflight_problem: before the switch to Production each open item is marked
	 * "Fix before switching to Production."
	 *
	 * @param mixed $row Check row (label, status, message) with its Production severity.
	 * @return mixed
	 */
	public static function preflight_problem( $row ) {
		if ( ! is_array( $row ) || Environment::is_production() || ! Settings::shows_staging_items() ) {
			return $row;
		}
		$row['message'] = '<em>' . esc_html__( 'Fix before switching to Production.', 'coalition-google-ucp' ) . '</em> ' . (string) ( $row['message'] ?? '' );
		return $row;
	}
}
