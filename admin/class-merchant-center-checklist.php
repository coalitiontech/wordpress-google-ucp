<?php
/**
 * Overview tab: Merchant Center setup checklist (manual items).
 *
 * These settings live in Merchant Center, which the plugin cannot read, so the merchant ticks
 * each one after checking it there. Items from Google's Merchant Center guide, "Merchant Center
 * settings", and the integration guide.
 * https://developers.google.com/merchant/ucp/guides/overview/merchant-center
 * https://developers.google.com/merchant/ucp/guides/merchant-center/integration
 *
 * @package Coalition\GoogleUCP\Admin
 */

declare( strict_types=1 );

namespace Coalition\GoogleUCP\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Manual Merchant Center checklist, stored with who confirmed each item and when.
 */
final class MerchantCenterChecklist {

	public const OPTION = 'cucp_mc_checklist';
	public const NONCE  = 'cucp_mc_checklist';

	/**
	 * Checklist items: key => [label, what to check, help URL].
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function items(): array {
		return [
			'return_policy'    => [
				__( 'Return policy set in Merchant Center', 'coalition-google-ucp' ),
				__( 'Return cost, return window and a link to the full policy. Required: Google shows it on the checkout screen (merchant of record).', 'coalition-google-ucp' ),
				'https://support.google.com/merchants/answer/14011730',
			],
			'customer_support' => [
				__( 'Customer support set in Merchant Center', 'coalition-google-ucp' ),
				__( 'At least one contact method (website, email or phone). Required: it becomes the "Contact merchant" link on the order confirmation.', 'coalition-google-ucp' ),
				'https://support.google.com/merchants/answer/13661344',
			],
			'account_standing' => [
				__( 'Account in good standing, products approved for free listings', 'coalition-google-ucp' ),
				__( 'Merchant Center > Products: no account-level issues, products approved for free listings.', 'coalition-google-ucp' ),
				'https://developers.google.com/merchant/ucp/guides/overview/merchant-center',
			],
			'user_roles'       => [
				__( 'Standard and Performance and insights roles', 'coalition-google-ucp' ),
				__( 'Your Merchant Center user has both roles (Settings > Access and services).', 'coalition-google-ucp' ),
				'https://developers.google.com/merchant/ucp/guides/merchant-center/integration',
			],
			'supplementary'    => [
				__( 'Supplementary feed added in Merchant Center', 'coalition-google-ucp' ),
				__( 'The feed URL from the Merchant Center feed tab is added as a scheduled-fetch supplementary source.', 'coalition-google-ucp' ),
				'https://support.google.com/merchants/answer/17251586',
			],
			'program_addendum' => [
				__( 'UCP Program Addendum agreed', 'coalition-google-ucp' ),
				__( 'Settings > UCP integration in Merchant Center.', 'coalition-google-ucp' ),
				'https://developers.google.com/merchant/ucp/guides/merchant-center/integration',
			],
		];
	}

	/**
	 * Confirmed items: key => [user => id, time => timestamp].
	 *
	 * @return array<string, array{user: int, time: int}>
	 */
	public static function state(): array {
		$state = get_option( self::OPTION, [] );
		$out   = [];
		foreach ( is_array( $state ) ? $state : [] as $key => $entry ) {
			if ( isset( self::items()[ $key ] ) && is_array( $entry ) ) {
				$out[ (string) $key ] = [
					'user' => (int) ( $entry['user'] ?? 0 ),
					'time' => (int) ( $entry['time'] ?? 0 ),
				];
			}
		}
		return $out;
	}

	/**
	 * Keys not confirmed yet.
	 *
	 * @return string[]
	 */
	public static function open_items(): array {
		return array_values( array_diff( array_keys( self::items() ), array_keys( self::state() ) ) );
	}

	/**
	 * Save the ticked items. Items already confirmed keep their original user and time.
	 *
	 * @param string[] $checked Ticked keys.
	 */
	public static function save( array $checked ): void {
		$state = self::state();
		$next  = [];
		foreach ( array_keys( self::items() ) as $key ) {
			if ( in_array( $key, $checked, true ) ) {
				$next[ $key ] = $state[ $key ] ?? [
					'user' => get_current_user_id(),
					'time' => time(),
				];
			}
		}
		update_option( self::OPTION, $next, false );
	}

	/**
	 * Handle the checklist form (capability and nonce checked).
	 */
	public static function handle_post(): void {
		if ( ! isset( $_POST['cucp_mc_checklist_save'] ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		check_admin_referer( self::NONCE, 'cucp_mc_checklist_nonce' );
		$checked = isset( $_POST['cucp_mc_checklist'] ) ? array_map( 'sanitize_key', array_map( 'strval', (array) wp_unslash( $_POST['cucp_mc_checklist'] ) ) ) : [];
		self::save( $checked );
		add_settings_error( 'cucp_messages', 'cucp_mc_checklist', __( 'Merchant Center checklist saved.', 'coalition-google-ucp' ), 'updated' );
	}

	/**
	 * Render the checklist form.
	 */
	public static function render(): void {
		$state = self::state();
		?>
		<h2><?php esc_html_e( 'Merchant Center setup (manual checks)', 'coalition-google-ucp' ); ?></h2>
		<p class="description"><?php esc_html_e( 'These are set in Merchant Center, which this plugin cannot read. Check each one there, then tick it.', 'coalition-google-ucp' ); ?></p>
		<form method="post">
			<?php wp_nonce_field( self::NONCE, 'cucp_mc_checklist_nonce' ); ?>
			<table class="widefat striped" style="max-width: 900px;">
				<tbody>
					<?php foreach ( self::items() as $key => [ $label, $text, $url ] ) : ?>
						<tr>
							<td style="width: 32px;"><input type="checkbox" id="<?php echo esc_attr( 'cucp_mc_' . $key ); ?>" name="cucp_mc_checklist[]" value="<?php echo esc_attr( $key ); ?>"<?php checked( isset( $state[ $key ] ) ); ?> /></td>
							<td>
								<label for="<?php echo esc_attr( 'cucp_mc_' . $key ); ?>"><strong><?php echo esc_html( $label ); ?></strong></label><br />
								<span class="description"><?php echo esc_html( $text ); ?></span>
								<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Help', 'coalition-google-ucp' ); ?></a>
							</td>
							<td style="width: 220px;">
								<?php
								if ( isset( $state[ $key ] ) ) {
									$user = get_userdata( $state[ $key ]['user'] );
									/* translators: 1: user display name, 2: date. */
									echo esc_html( sprintf( __( 'Confirmed by %1$s, %2$s', 'coalition-google-ucp' ), $user ? $user->display_name : '?', wp_date( (string) get_option( 'date_format' ), $state[ $key ]['time'] ) ) );
								}
								?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p><button type="submit" name="cucp_mc_checklist_save" value="1" class="button"><?php esc_html_e( 'Save checklist', 'coalition-google-ucp' ); ?></button></p>
		</form>
		<?php
	}
}
