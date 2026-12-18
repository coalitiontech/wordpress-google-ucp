<?php
/**
 * WooCommerce Admin Settings Page for Google UCP.
 *
 * @package Coalition\GoogleUCP\Admin
 */

namespace Coalition\GoogleUCP\Admin;

use Coalition\GoogleUCP\Auth;
use Coalition\GoogleUCP\PaymentHandler;
use Coalition\GoogleUCP\Secrets;

defined( 'ABSPATH' ) || exit;

class Settings {

	public const MENU_SLUG = 'cucp-settings';
	public const OPTION_NAME = 'cucp_settings';

	/**
	 * A newly generated API key, shown once on this request only. Never stored in plain text.
	 *
	 * @var string
	 */
	private string $new_api_key = '';

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_menu', [ $this, 'register_admin_menu' ], 99 );
		add_action( 'admin_init', [ $this, 'handle_form_actions' ] );
		add_action( 'admin_notices', [ $this, 'render_sandbox_notice' ] );
	}

	/**
	 * Persistent warning on every admin screen while simulated payments are on.
	 */
	public function render_sandbox_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$settings = get_option( self::OPTION_NAME, [] );
		if ( empty( $settings['sandbox_mode'] ) || 'yes' !== $settings['sandbox_mode'] ) {
			return;
		}

		if ( 'production' === ( $settings['environment'] ?? 'sandbox' ) ) {
			?>
			<div class="notice notice-error">
				<p><strong><?php esc_html_e( 'Google UCP: simulated payments are blocked.', 'coalition-google-ucp' ); ?></strong>
				<?php esc_html_e( 'Sandbox mode is switched on but the environment is Production, so it is ignored. Turn sandbox mode off.', 'coalition-google-ucp' ); ?></p>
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
	 * Register submenu under WooCommerce menu.
	 */
	public function register_admin_menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Google UCP Settings', 'coalition-google-ucp' ),
			__( 'Google UCP', 'coalition-google-ucp' ),
			'manage_woocommerce',
			self::MENU_SLUG,
			[ $this, 'render_page' ]
		);
	}

	/**
	 * Handle admin POST actions (save settings, key rotation).
	 */
	public function handle_form_actions(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// Handle Settings Save.
		if ( isset( $_POST['cucp_save_settings'] ) && check_admin_referer( 'cucp_settings_action', 'cucp_settings_nonce' ) ) {
			$current = get_option( self::OPTION_NAME, [] );

			$environment = sanitize_text_field( wp_unslash( $_POST['environment'] ?? 'sandbox' ) );
			$partner_id  = sanitize_text_field( wp_unslash( $_POST['partner_id'] ?? '' ) );
			$privacy_url = esc_url_raw( wp_unslash( $_POST['privacy_policy_url'] ?? '' ) );
			$terms_url   = esc_url_raw( wp_unslash( $_POST['terms_of_service_url'] ?? '' ) );

			$sanitized = [
				'environment'         => $environment,
				'ucp_version'         => sanitize_text_field( wp_unslash( $_POST['ucp_version'] ?? '2026-04-08' ) ),
				'partner_id'          => $partner_id,
				'gpay_merchant_id'    => sanitize_text_field( wp_unslash( $_POST['gpay_merchant_id'] ?? '' ) ),
				'session_ttl_hours'   => max( 1, min( 72, absint( $_POST['session_ttl_hours'] ?? 24 ) ) ),
				'product_id_mapping'  => sanitize_text_field( wp_unslash( $_POST['product_id_mapping'] ?? 'id' ) ),
				'custom_meta_field'   => sanitize_key( wp_unslash( $_POST['custom_meta_field'] ?? '' ) ),
				'privacy_policy_url'  => $privacy_url,
				'terms_of_service_url'=> $terms_url,
				'debug_logging'       => ! empty( $_POST['debug_logging'] ) ? 'yes' : 'no',
				'sandbox_mode'        => ! empty( $_POST['sandbox_mode'] ) ? 'yes' : 'no',
				'complete_lock_timeout' => max( 30, min( 3600, absint( $_POST['complete_lock_timeout'] ?? \Coalition\GoogleUCP\SessionManager::DEFAULT_LOCK_TIMEOUT ) ) ),
				'webhook_url'           => esc_url_raw( str_replace( '%7Bpartner_id%7D', '{partner_id}', wp_unslash( $_POST['webhook_url'] ?? '' ) ), [ 'https' ] ),
				'webhook_max_attempts'  => max( 1, min( 10, absint( $_POST['webhook_max_attempts'] ?? \Coalition\GoogleUCP\OrderWebhooks::DEFAULT_MAX_ATTEMPTS ) ) ),
			];

			// Simulated payments are never allowed in production.
			if ( 'production' === $environment && 'yes' === $sanitized['sandbox_mode'] ) {
				$sanitized['sandbox_mode'] = 'no';
				add_settings_error( 'cucp_messages', 'cucp_sandbox_blocked', __( 'Sandbox mode (simulated payments) cannot be enabled in Production. It was turned off.', 'coalition-google-ucp' ), 'error' );
			}

			// Production pre-flight validation warnings.
			if ( 'production' === $environment ) {
				if ( empty( $partner_id ) ) {
					add_settings_error( 'cucp_messages', 'cucp_missing_partner', __( 'Notice: Merchant Center Partner ID is missing. Google UCP requests will fail in Production.', 'coalition-google-ucp' ), 'warning' );
				}
				if ( ! is_ssl() ) {
					add_settings_error( 'cucp_messages', 'cucp_no_ssl', __( 'Warning: Production mode is active but your site is not using HTTPS. Production requests will be blocked.', 'coalition-google-ucp' ), 'error' );
				}
				if ( empty( $privacy_url ) || empty( $terms_url ) ) {
					add_settings_error( 'cucp_messages', 'cucp_missing_legal', __( 'Notice: Privacy Policy or Terms of Service URL is empty. Google UCP mandates legal links on checkout sessions.', 'coalition-google-ucp' ), 'warning' );
				}
			}

			update_option( self::OPTION_NAME, array_merge( $current, $sanitized ) );
			add_settings_error( 'cucp_messages', 'cucp_saved', __( 'Google UCP settings updated successfully.', 'coalition-google-ucp' ), 'updated' );
		}

		// Handle Generate / Rotate API Key (Security tab). The key is shown once, then only its hash is kept.
		if ( isset( $_POST['cucp_generate_api_key'] ) && check_admin_referer( 'cucp_security_action', 'cucp_security_nonce' ) ) {
			if ( Secrets::api_key_from_constant() ) {
				add_settings_error( 'cucp_messages', 'cucp_key_constant', __( 'The API key is defined in wp-config.php (CUCP_API_KEY). Change it there.', 'coalition-google-ucp' ), 'error' );
			} else {
				$this->new_api_key = Secrets::rotate_api_key();
				add_settings_error( 'cucp_messages', 'cucp_key_generated', __( 'New API key generated. Copy it now: it will not be shown again. The previous key stops working immediately.', 'coalition-google-ucp' ), 'updated' );
			}
		}

		// Google order-webhook API key (Security tab): stored encrypted, never shown again.
		if ( isset( $_POST['cucp_save_webhook_key'] ) ) {
			check_admin_referer( 'cucp_webhook_key_action', 'cucp_webhook_key_nonce' );
			$webhook_key = sanitize_text_field( wp_unslash( $_POST['cucp_webhook_api_key'] ?? '' ) );
			if ( '' === $webhook_key ) {
				Secrets::update( [ 'webhook_api_key' => '', 'webhook_api_key_last4' => '' ] );
				add_settings_error( 'cucp_messages', 'cucp_webhook_key', __( 'Google webhook API key removed.', 'coalition-google-ucp' ), 'updated' );
			} else {
				Secrets::update( [ 'webhook_api_key' => Secrets::encrypt( $webhook_key ), 'webhook_api_key_last4' => substr( $webhook_key, -4 ) ] );
				add_settings_error( 'cucp_messages', 'cucp_webhook_key', __( 'Google webhook API key saved (encrypted).', 'coalition-google-ucp' ), 'updated' );
			}
		}

		// Handle Key Rotation.
		if ( isset( $_POST['cucp_rotate_keys'] ) && check_admin_referer( 'cucp_rotate_keys_action', 'cucp_rotate_keys_nonce' ) ) {
			$rotated = Auth::generate_and_save_keypair();
			if ( $rotated ) {
				add_settings_error( 'cucp_messages', 'cucp_rotated', __( 'New ES256 signing key created. The previous key stays published for 7 days.', 'coalition-google-ucp' ), 'updated' );
			} else {
				add_settings_error( 'cucp_messages', 'cucp_rotate_failed', __( 'Failed to rotate keys. Please check OpenSSL support on your server.', 'coalition-google-ucp' ), 'error' );
			}
		}
	}

	/**
	 * Render settings page.
	 */
	public function render_page(): void {
		$active_tab  = sanitize_key( $_GET['tab'] ?? 'general' );
		$settings    = get_option( self::OPTION_NAME, [] );
		$environment = $settings['environment'] ?? 'sandbox';
		$is_prod     = 'production' === $environment;

		?>
		<div class="wrap cucp-admin-wrap">
			<h1 style="display: flex; align-items: center; gap: 10px;">
				<?php esc_html_e( 'Google Universal Commerce Protocol (UCP)', 'coalition-google-ucp' ); ?>
				<?php if ( $is_prod ) : ?>
					<span style="background: #46b450; color: #fff; padding: 3px 10px; border-radius: 4px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;"><?php esc_html_e( 'Production', 'coalition-google-ucp' ); ?></span>
				<?php else : ?>
					<span style="background: #dba617; color: #fff; padding: 3px 10px; border-radius: 4px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;"><?php esc_html_e( 'Sandbox', 'coalition-google-ucp' ); ?></span>
				<?php endif; ?>
			</h1>
			<p class="description">
				<?php esc_html_e( 'Configure Google UCP native checkout, product feed mappings, cryptographic keys, and diagnostics.', 'coalition-google-ucp' ); ?>
			</p>

			<?php settings_errors( 'cucp_messages' ); ?>

			<nav class="nav-tab-wrapper">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=general' ) ); ?>" class="nav-tab <?php echo 'general' === $active_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'General Settings', 'coalition-google-ucp' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=feed' ) ); ?>" class="nav-tab <?php echo 'feed' === $active_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Feed & Product Mapping', 'coalition-google-ucp' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=security' ) ); ?>" class="nav-tab <?php echo 'security' === $active_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Security', 'coalition-google-ucp' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=diagnostics' ) ); ?>" class="nav-tab <?php echo 'diagnostics' === $active_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Diagnostics & Logs', 'coalition-google-ucp' ); ?>
				</a>
			</nav>

			<div class="tab-content" style="margin-top: 20px;">
				<?php
				if ( 'feed' === $active_tab ) {
					$this->render_feed_tab( $settings );
				} elseif ( 'security' === $active_tab ) {
					$this->render_security_tab();
				} elseif ( 'diagnostics' === $active_tab ) {
					do_action( 'cucp_render_diagnostics_tab' );
				} else {
					$this->render_general_tab( $settings );
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render General tab.
	 */
	private function render_general_tab( array $settings ): void {
		$environment       = $settings['environment'] ?? 'sandbox';
		$ucp_version       = $settings['ucp_version'] ?? '2026-04-08';
		$partner_id        = $settings['partner_id'] ?? '';
		$gpay_merchant_id  = $settings['gpay_merchant_id'] ?? '';
		$privacy_url       = $settings['privacy_policy_url'] ?? get_privacy_policy_url();
		$terms_url         = $settings['terms_of_service_url'] ?? wc_get_page_permalink( 'terms' );
		$debug_logging     = ( $settings['debug_logging'] ?? 'yes' ) === 'yes';
		$sandbox_mode      = ( $settings['sandbox_mode'] ?? 'no' ) === 'yes';

		?>
		<form method="post" action="">
			<?php wp_nonce_field( 'cucp_settings_action', 'cucp_settings_nonce' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="environment"><?php esc_html_e( 'Environment Mode', 'coalition-google-ucp' ); ?></label></th>
					<td>
						<select name="environment" id="environment">
							<option value="sandbox" <?php selected( $environment, 'sandbox' ); ?>><?php esc_html_e( 'Sandbox (Testing / HTTP Allowed)', 'coalition-google-ucp' ); ?></option>
							<option value="production" <?php selected( $environment, 'production' ); ?>><?php esc_html_e( 'Production (Strict HTTPS Enforced)', 'coalition-google-ucp' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'Production mode strictly enforces HTTPS on all endpoints.', 'coalition-google-ucp' ); ?></p>
					</td>
				</tr>

				<tr>
					<th scope="row"><label for="ucp_version"><?php esc_html_e( 'UCP Version Tag', 'coalition-google-ucp' ); ?></label></th>
					<td>
						<input name="ucp_version" type="text" id="ucp_version" value="<?php echo esc_attr( $ucp_version ); ?>" class="regular-text" />
						<p class="description"><?php esc_html_e( 'Date-based UCP API version string (e.g. 2026-04-08).', 'coalition-google-ucp' ); ?></p>
					</td>
				</tr>

				<tr>
					<th scope="row"><label for="partner_id"><?php esc_html_e( 'Merchant Center Partner ID', 'coalition-google-ucp' ); ?></label></th>
					<td>
						<input name="partner_id" type="text" id="partner_id" value="<?php echo esc_attr( $partner_id ); ?>" class="regular-text" placeholder="e.g. 123456789" />
						<p class="description"><?php esc_html_e( 'Your Google Merchant Center Account ID.', 'coalition-google-ucp' ); ?></p>
					</td>
				</tr>

				<tr>
					<th scope="row"><label for="gpay_merchant_id"><?php esc_html_e( 'Google Pay Merchant ID', 'coalition-google-ucp' ); ?></label></th>
					<td>
						<input name="gpay_merchant_id" type="text" id="gpay_merchant_id" value="<?php echo esc_attr( $gpay_merchant_id ); ?>" class="regular-text" />
						<p class="description"><?php esc_html_e( 'Merchant ID obtained from Google Pay & Wallet Console.', 'coalition-google-ucp' ); ?></p>
					</td>
				</tr>

				<tr>
					<th scope="row"><label for="session_ttl_hours"><?php esc_html_e( 'Session Expiration (Hours)', 'coalition-google-ucp' ); ?></label></th>
					<td>
						<input name="session_ttl_hours" type="number" id="session_ttl_hours" min="1" max="72" value="<?php echo esc_attr( $settings['session_ttl_hours'] ?? 24 ); ?>" class="small-text" />
						<span class="description"><?php esc_html_e( 'Hours before an uncompleted checkout session expires (default: 24).', 'coalition-google-ucp' ); ?></span>
					</td>
				</tr>

				<tr>
					<th scope="row"><label for="complete_lock_timeout"><?php esc_html_e( 'Complete lock timeout (seconds)', 'coalition-google-ucp' ); ?></label></th>
					<td>
						<input name="complete_lock_timeout" type="number" id="complete_lock_timeout" min="30" max="3600" value="<?php echo esc_attr( (string) \Coalition\GoogleUCP\SessionManager::lock_timeout() ); ?>" class="small-text" />
						<p class="description"><?php esc_html_e( 'While a payment runs, the session is locked so it cannot be charged twice. If the request crashes, the lock is recovered after this time (default 120). Stuck sessions can also be released on the Diagnostics tab.', 'coalition-google-ucp' ); ?></p>
					</td>
				</tr>

				<tr>
					<th scope="row"><label for="webhook_url"><?php esc_html_e( 'Order webhook URL', 'coalition-google-ucp' ); ?></label></th>
					<td>
						<input name="webhook_url" type="url" id="webhook_url" value="<?php echo esc_attr( (string) ( $settings['webhook_url'] ?? '' ) ); ?>" class="large-text" placeholder="<?php echo esc_attr( \Coalition\GoogleUCP\OrderWebhooks::DEFAULT_URL ); ?>" />
						<p class="description"><?php esc_html_e( 'Leave empty for Google\'s endpoint. {partner_id} is replaced with the Merchant Center Partner ID. The API key Google gives you is set on the Security tab.', 'coalition-google-ucp' ); ?>
							<a href="https://developers.google.com/merchant/ucp/guides/overview/order-lifecycle" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Google: order lifecycle', 'coalition-google-ucp' ); ?></a></p>
					</td>
				</tr>

				<tr>
					<th scope="row"><label for="webhook_max_attempts"><?php esc_html_e( 'Webhook delivery attempts', 'coalition-google-ucp' ); ?></label></th>
					<td>
						<input name="webhook_max_attempts" type="number" id="webhook_max_attempts" min="1" max="10" value="<?php echo esc_attr( (string) \Coalition\GoogleUCP\OrderWebhooks::max_attempts() ); ?>" class="small-text" />
						<span class="description"><?php esc_html_e( 'Timeouts, 429 and 5xx are retried with exponential backoff (30 s, 60 s, 120 s, ...). Other 4xx are not retried. Default 5.', 'coalition-google-ucp' ); ?></span>
					</td>
				</tr>

				<tr>
					<th scope="row"><?php esc_html_e( 'Capabilities', 'coalition-google-ucp' ); ?></th>
					<td>
						<fieldset>
							<label style="margin-right: 15px;"><input type="checkbox" checked disabled /> <strong>checkout</strong></label>
							<label style="margin-right: 15px;"><input type="checkbox" checked disabled /> <strong>fulfillment</strong></label>
							<label style="margin-right: 15px;"><input type="checkbox" checked disabled /> <strong>discount</strong></label>
							<label style="margin-right: 15px;"><input type="checkbox" checked disabled /> <strong>order</strong></label>
							<p class="description"><?php esc_html_e( 'Advertised in /.well-known/ucp. Cart, catalog and identity linking are not supported (Google UCP checkout only).', 'coalition-google-ucp' ); ?></p>
						</fieldset>
					</td>
				</tr>

				<tr>
					<th scope="row"><label for="privacy_policy_url"><?php esc_html_e( 'Privacy Policy URL', 'coalition-google-ucp' ); ?></label></th>
					<td>
						<input name="privacy_policy_url" type="url" id="privacy_policy_url" value="<?php echo esc_attr( $privacy_url ); ?>" class="large-text" />
					</td>
				</tr>

				<tr>
					<th scope="row"><label for="terms_of_service_url"><?php esc_html_e( 'Terms of Service URL', 'coalition-google-ucp' ); ?></label></th>
					<td>
						<input name="terms_of_service_url" type="url" id="terms_of_service_url" value="<?php echo esc_attr( $terms_url ); ?>" class="large-text" />
					</td>
				</tr>

				<tr>
					<th scope="row"><?php esc_html_e( 'Sandbox mode', 'coalition-google-ucp' ); ?></th>
					<td>
						<label for="sandbox_mode">
							<input name="sandbox_mode" type="checkbox" id="sandbox_mode" value="1" <?php checked( $sandbox_mode ); ?> />
							<?php esc_html_e( 'Simulate payments when no real gateway is available (TEST ONLY)', 'coalition-google-ucp' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'Off by default. When on and no payment gateway (e.g. Stripe) is available, /complete skips the charge and marks the order as paid without taking money. When off, /complete returns a UCP payment_failed error instead. Not allowed in Production; the environment above must be Sandbox. A real gateway is always used when available.', 'coalition-google-ucp' ); ?></p>
					</td>
				</tr>

				<tr>
					<th scope="row"><?php esc_html_e( 'Logging', 'coalition-google-ucp' ); ?></th>
					<td>
						<label for="debug_logging">
							<input name="debug_logging" type="checkbox" id="debug_logging" value="1" <?php checked( $debug_logging ); ?> />
							<?php esc_html_e( 'Enable Detailed Debug Logging in WooCommerce Logs', 'coalition-google-ucp' ); ?>
						</label>
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Save UCP Settings', 'coalition-google-ucp' ), 'primary', 'cucp_save_settings' ); ?>
		</form>

		<?php
	}

	/**
	 * Render Security tab: API key status and rotation. Secrets are never printed, except a new
	 * key once, right after it is generated.
	 */
	private function render_security_tab(): void {
		$from_constant = Secrets::api_key_from_constant();
		$has_key       = Secrets::has_api_key();
		$last4         = (string) Secrets::get( 'api_key_last4', '' );
		$created       = (string) Secrets::get( 'api_key_created', '' );
		?>
		<?php if ( Secrets::key_changed() ) : ?>
			<div class="notice notice-error inline"><p>
				<?php esc_html_e( 'The encryption key changed (CUCP_ENCRYPTION_KEY or the WordPress salts). Stored secrets can no longer be read or verified: generate a new API key and update it in Google Merchant Center.', 'coalition-google-ucp' ); ?>
			</p></div>
		<?php endif; ?>

		<h2><?php esc_html_e( 'API key (X-API-Key)', 'coalition-google-ucp' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Google sends this shared secret in the X-API-Key header of every UCP request. Give it to Google in Merchant Center. Only a hash is stored, so the key cannot be shown again after it is generated.', 'coalition-google-ucp' ); ?>
			<a href="https://developers.google.com/merchant/ucp/guides/overview/authentication" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Google: authentication', 'coalition-google-ucp' ); ?></a>
		</p>

		<?php if ( '' !== $this->new_api_key ) : ?>
			<div class="notice notice-warning inline" style="padding: 12px;">
				<p><strong><?php esc_html_e( 'Your new API key (shown once):', 'coalition-google-ucp' ); ?></strong></p>
				<input type="text" readonly class="large-text code" value="<?php echo esc_attr( $this->new_api_key ); ?>" onclick="this.select();" autocomplete="off" />
			</div>
		<?php endif; ?>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Status', 'coalition-google-ucp' ); ?></th>
				<td>
					<?php if ( $from_constant ) : ?>
						<?php esc_html_e( 'Defined in wp-config.php (CUCP_API_KEY).', 'coalition-google-ucp' ); ?>
					<?php elseif ( $has_key ) : ?>
						<?php
						/* translators: 1: last 4 characters of the key, 2: creation date. */
						printf( esc_html__( 'Configured: key ending in %1$s, created %2$s.', 'coalition-google-ucp' ), '<code>' . esc_html( $last4 ) . '</code>', esc_html( $created ) );
						?>
					<?php else : ?>
						<strong style="color: #b32d2e;"><?php esc_html_e( 'Not set. All UCP requests are rejected until you generate a key.', 'coalition-google-ucp' ); ?></strong>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Encryption key', 'coalition-google-ucp' ); ?></th>
				<td>
					<?php if ( Secrets::uses_dedicated_key() ) : ?>
						<?php esc_html_e( 'CUCP_ENCRYPTION_KEY (wp-config.php).', 'coalition-google-ucp' ); ?>
					<?php else : ?>
						<?php esc_html_e( 'Derived from the WordPress salts. For a key you control, define CUCP_ENCRYPTION_KEY (at least 32 characters) in wp-config.php.', 'coalition-google-ucp' ); ?>
					<?php endif; ?>
				</td>
			</tr>
		</table>

		<?php if ( ! $from_constant ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=security' ) ); ?>">
				<?php wp_nonce_field( 'cucp_security_action', 'cucp_security_nonce' ); ?>
				<?php
				submit_button(
					$has_key ? __( 'Rotate API key', 'coalition-google-ucp' ) : __( 'Generate API key', 'coalition-google-ucp' ),
					'secondary',
					'cucp_generate_api_key',
					false,
					[ 'onclick' => "return confirm('" . esc_js( __( 'Generate a new API key? The current key stops working immediately; update it in Google Merchant Center.', 'coalition-google-ucp' ) ) . "');" ]
				);
				?>
			</form>
		<?php endif; ?>

		<hr style="margin: 30px 0;" />

		<h2><?php esc_html_e( 'Google order-webhook API key', 'coalition-google-ucp' ); ?></h2>
		<?php
		$webhook_last4    = (string) Secrets::get( 'webhook_api_key_last4', '' );
		$webhook_constant = defined( 'CUCP_WEBHOOK_API_KEY' ) && '' !== (string) constant( 'CUCP_WEBHOOK_API_KEY' );
		?>
		<p class="description"><?php esc_html_e( 'The API key Google gives you at onboarding for posting order webhooks. Sent in the X-Goog-Api-Key header. Stored encrypted; it can be replaced but not shown.', 'coalition-google-ucp' ); ?></p>
		<?php if ( $webhook_constant ) : ?>
			<p><?php esc_html_e( 'Defined in wp-config.php (CUCP_WEBHOOK_API_KEY).', 'coalition-google-ucp' ); ?></p>
		<?php else : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=security' ) ); ?>">
				<?php wp_nonce_field( 'cucp_webhook_key_action', 'cucp_webhook_key_nonce' ); ?>
				<p>
					<?php
					if ( '' !== $webhook_last4 ) {
						/* translators: %s: last four characters. */
						echo esc_html( sprintf( __( 'Set (ends in %s).', 'coalition-google-ucp' ), $webhook_last4 ) );
					} else {
						esc_html_e( 'Not set: order webhooks are queued but not sent.', 'coalition-google-ucp' );
					}
					?>
				</p>
				<input type="password" name="cucp_webhook_api_key" class="regular-text" autocomplete="off" value="" placeholder="<?php esc_attr_e( 'New key (empty = remove)', 'coalition-google-ucp' ); ?>" />
				<?php submit_button( __( 'Save webhook API key', 'coalition-google-ucp' ), 'secondary', 'cucp_save_webhook_key', false ); ?>
			</form>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Signing key (ES256)', 'coalition-google-ucp' ); ?></h2>
		<?php
		Auth::ensure_keys();
		$key_info = Auth::get_active_key_info();
		?>
		<p class="description">
			<?php esc_html_e( 'EC P-256 key used to sign order webhooks and responses. Its public part is published in /.well-known/ucp (signing_keys). The private key is stored encrypted and is never shown. After rotation the previous key stays published for 7 days.', 'coalition-google-ucp' ); ?>
			<a href="https://ucp.dev/2026-04-08/specification/signatures/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'UCP: signatures', 'coalition-google-ucp' ); ?></a>
		</p>
		<p>
			<strong><?php esc_html_e( 'Active key ID (kid):', 'coalition-google-ucp' ); ?></strong>
			<?php if ( null === $key_info ) : ?>
				<strong style="color: #b32d2e;"><?php esc_html_e( 'None (key generation failed; check OpenSSL support).', 'coalition-google-ucp' ); ?></strong>
			<?php else : ?>
				<code><?php echo esc_html( $key_info['kid'] ); ?></code>
				<span style="color: #646970; margin-left: 10px;">
					<?php
					/* translators: %s: date. */
					printf( esc_html__( '(created %s)', 'coalition-google-ucp' ), esc_html( gmdate( 'Y-m-d H:i', $key_info['created_at'] ) . ' UTC' ) );
					?>
				</span>
			<?php endif; ?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=security' ) ); ?>">
			<?php wp_nonce_field( 'cucp_rotate_keys_action', 'cucp_rotate_keys_nonce' ); ?>
			<?php submit_button( __( 'Rotate signing key', 'coalition-google-ucp' ), 'secondary', 'cucp_rotate_keys', false, [ 'onclick' => "return confirm('" . esc_js( __( 'Create a new signing key? The current key stays published for 7 days.', 'coalition-google-ucp' ) ) . "');" ] ); ?>
		</form>
		<?php
	}

	/**
	 * Render Feed & Product Mapping tab.
	 */
	private function render_feed_tab( array $settings ): void {
		$mapping_mode = $settings['product_id_mapping'] ?? 'id';
		$custom_meta  = $settings['custom_meta_field'] ?? '';

		?>
		<form method="post" action="">
			<?php wp_nonce_field( 'cucp_settings_action', 'cucp_settings_nonce' ); ?>
			<input type="hidden" name="environment" value="<?php echo esc_attr( $settings['environment'] ?? 'sandbox' ); ?>" />
			<input type="hidden" name="ucp_version" value="<?php echo esc_attr( $settings['ucp_version'] ?? '2026-04-08' ); ?>" />
			<input type="hidden" name="partner_id" value="<?php echo esc_attr( $settings['partner_id'] ?? '' ); ?>" />
			<input type="hidden" name="gpay_merchant_id" value="<?php echo esc_attr( $settings['gpay_merchant_id'] ?? '' ); ?>" />
			<input type="hidden" name="privacy_policy_url" value="<?php echo esc_attr( $settings['privacy_policy_url'] ?? '' ); ?>" />
			<input type="hidden" name="terms_of_service_url" value="<?php echo esc_attr( $settings['terms_of_service_url'] ?? '' ); ?>" />
			<input type="hidden" name="session_ttl_hours" value="<?php echo esc_attr( (string) ( $settings['session_ttl_hours'] ?? 24 ) ); ?>" />
			<input type="hidden" name="webhook_url" value="<?php echo esc_attr( (string) ( $settings['webhook_url'] ?? '' ) ); ?>" />
			<input type="hidden" name="webhook_max_attempts" value="<?php echo esc_attr( (string) \Coalition\GoogleUCP\OrderWebhooks::max_attempts() ); ?>" />
			<input type="hidden" name="complete_lock_timeout" value="<?php echo esc_attr( (string) \Coalition\GoogleUCP\SessionManager::lock_timeout() ); ?>" />
			<?php if ( ! empty( $settings['debug_logging'] ) && 'yes' === $settings['debug_logging'] ) : ?>
				<input type="hidden" name="debug_logging" value="1" />
			<?php endif; ?>
			<?php if ( ! empty( $settings['sandbox_mode'] ) && 'yes' === $settings['sandbox_mode'] ) : ?>
				<input type="hidden" name="sandbox_mode" value="1" />
			<?php endif; ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="product_id_mapping"><?php esc_html_e( 'Item ID Identifier Field', 'coalition-google-ucp' ); ?></label></th>
					<td>
						<select name="product_id_mapping" id="product_id_mapping">
							<option value="id" <?php selected( $mapping_mode, 'id' ); ?>><?php esc_html_e( 'WooCommerce Product ID (Default)', 'coalition-google-ucp' ); ?></option>
							<option value="sku" <?php selected( $mapping_mode, 'sku' ); ?>><?php esc_html_e( 'Product SKU', 'coalition-google-ucp' ); ?></option>
							<option value="custom_meta" <?php selected( $mapping_mode, 'custom_meta' ); ?>><?php esc_html_e( 'Custom Product Meta Key', 'coalition-google-ucp' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'Match the `id` field sent by Google Merchant Center feeds to your WooCommerce catalog.', 'coalition-google-ucp' ); ?></p>
					</td>
				</tr>

				<tr id="cucp-custom-meta-row" style="<?php echo 'custom_meta' === $mapping_mode ? '' : 'display:none;'; ?>">
					<th scope="row"><label for="custom_meta_field"><?php esc_html_e( 'Custom Meta Key', 'coalition-google-ucp' ); ?></label></th>
					<td>
						<input name="custom_meta_field" type="text" id="custom_meta_field" value="<?php echo esc_attr( $custom_meta ); ?>" class="regular-text" placeholder="e.g. _gmc_offer_id" />
						<p class="description"><?php esc_html_e( 'The postmeta key on products that holds the unique Google Merchant Center ID.', 'coalition-google-ucp' ); ?></p>
					</td>
				</tr>
			</table>

			<script>
				document.getElementById('product_id_mapping').addEventListener('change', function() {
					var row = document.getElementById('cucp-custom-meta-row');
					row.style.display = (this.value === 'custom_meta') ? '' : 'none';
				});
			</script>

			<?php submit_button( __( 'Save Feed Mapping', 'coalition-google-ucp' ), 'primary', 'cucp_save_settings' ); ?>
		</form>
		<?php
	}
}
