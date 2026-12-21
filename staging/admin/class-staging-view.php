<?php
/**
 * The staging build's dashboard view: staging items are shown, and a "Preview production view"
 * toggle above the tabs hides them to show what the production build looks like.
 *
 * The preview is view only. It lives in the URL (Settings::PREVIEW_ARG) and is never stored:
 * no setting, option or user meta changes, and the Environment is not touched.
 *
 * @package Coalition\GoogleUCP\Staging
 */

namespace Coalition\GoogleUCP\Staging;

use Coalition\GoogleUCP\Admin\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Staging view and production preview.
 */
final class StagingView {

	/**
	 * Register the hooks.
	 */
	public static function register(): void {
		add_filter( 'cucp_admin_view', [ self::class, 'view' ] );
		add_action( 'cucp_admin_before_tabs', [ self::class, 'render_toggle' ] );
		add_filter( 'cucp_option_defaults', [ self::class, 'defaults' ], 10, 2 );
	}

	/**
	 * Whether this request asks for the production preview.
	 *
	 * @return bool
	 */
	public static function is_preview(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view only, changes nothing.
		return isset( $_GET[ Settings::PREVIEW_ARG ] ) && '1' === sanitize_key( wp_unslash( $_GET[ Settings::PREVIEW_ARG ] ) );
	}

	/**
	 * Filter cucp_admin_view: staging, or preview while the toggle is on.
	 *
	 * @param mixed $view View from core (production).
	 * @return string
	 */
	public static function view( $view ): string {
		unset( $view );
		return self::is_preview() ? 'preview' : 'staging';
	}

	/**
	 * Filter cucp_option_defaults: debug logging stays on by default in the staging build
	 * (decision 9: the production default is off).
	 *
	 * @param mixed  $defaults Key => default.
	 * @param string $group    Option name.
	 * @return mixed
	 */
	public static function defaults( $defaults, $group ) {
		if ( 'cucp_logs' === $group && is_array( $defaults ) ) {
			$defaults['debug_logging'] = 'yes';
		}
		return $defaults;
	}

	/**
	 * Action cucp_admin_before_tabs: the "Preview production view" toggle (a link).
	 *
	 * @param string $active_tab Active tab slug.
	 */
	public static function render_toggle( $active_tab ): void {
		$tab  = '' !== (string) $active_tab ? (string) $active_tab : 'overview';
		$base = admin_url( 'admin.php?page=' . Settings::MENU_SLUG . '&tab=' . $tab );
		?>
		<div class="cucp-view-toggle" style="margin: 12px 0; padding: 8px 12px; max-width: 1100px; background: <?php echo esc_attr( self::is_preview() ? '#f0f6fc' : '#fcf9e8' ); ?>; border-left: 4px solid <?php echo esc_attr( self::is_preview() ? '#2271b1' : '#dba617' ); ?>;">
			<?php if ( self::is_preview() ) : ?>
				<strong><?php esc_html_e( 'Previewing the production view.', 'coalition-google-ucp' ); ?></strong>
				<?php esc_html_e( 'Staging-only items are hidden. This changes nothing: no setting and not the Environment.', 'coalition-google-ucp' ); ?>
				<a class="button button-small" href="<?php echo esc_url( $base ); ?>"><?php esc_html_e( 'Back to the staging view', 'coalition-google-ucp' ); ?></a>
			<?php else : ?>
				<strong><?php esc_html_e( 'Staging build.', 'coalition-google-ucp' ); ?></strong>
				<?php esc_html_e( 'Staging-only items are shown.', 'coalition-google-ucp' ); ?>
				<a class="button button-small" href="<?php echo esc_url( $base . '&' . Settings::PREVIEW_ARG . '=1' ); ?>"><?php esc_html_e( 'Preview production view', 'coalition-google-ucp' ); ?></a>
			<?php endif; ?>
		</div>
		<?php
	}
}
