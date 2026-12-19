<?php
/**
 * Admin Diagnostics, Health Checks, and Logs UI.
 *
 * @package Coalition\GoogleUCP\Admin
 */

namespace Coalition\GoogleUCP\Admin;

use Coalition\GoogleUCP\Discovery;
use Coalition\GoogleUCP\Auth;
use Coalition\GoogleUCP\OrderWebhooks;
use Coalition\GoogleUCP\PaymentHandler;
use Coalition\GoogleUCP\Retention;
use Coalition\GoogleUCP\Plugin;
use Coalition\GoogleUCP\SessionManager;
use Coalition\GoogleUCP\StripePaymentAdapter;

defined( 'ABSPATH' ) || exit;

class Diagnostics {

	private Discovery $discovery;
	private Auth $auth;

	/**
	 * Constructor.
	 *
	 * @param Discovery $discovery
	 * @param Auth      $auth
	 */
	public function __construct( Discovery $discovery, Auth $auth ) {
		$this->discovery = $discovery;
		$this->auth      = $auth;

		add_action( 'admin_init', [ $this, 'handle_log_actions' ] );
	}

	/**
	 * Handle manual retry or clearing of webhook logs.
	 */
	public function handle_log_actions(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// Manual Retry Action.
		// Manual resend (B16: continues the attempt count instead of restarting at 1).
		// By log row id: event ids from older versions may repeat.
		if ( isset( $_GET['cucp_retry_log'] ) ) {
			$log_id = absint( $_GET['cucp_retry_log'] );
			check_admin_referer( 'cucp_retry_' . $log_id );
			$webhooks = \Coalition\GoogleUCP\Plugin::instance()->order_webhooks;
			if ( $log_id > 0 && null !== $webhooks && $webhooks->retry_now( $log_id ) ) {
				/* translators: %d: webhook log row id. */
				add_settings_error( 'cucp_messages', 'cucp_retried', sprintf( __( 'Webhook event #%d queued for sending.', 'coalition-google-ucp' ), $log_id ), 'updated' );
			}
		}

		// Release a stuck /complete session (admin decision: ignores the lock timeout).
		if ( isset( $_POST['cucp_release_session'] ) ) {
			check_admin_referer( 'cucp_release_session_action', 'cucp_release_session_nonce' );
			$session_id = sanitize_text_field( wp_unslash( $_POST['cucp_release_session'] ) );
			$manager    = Plugin::instance()->session_manager;
			$outcome    = $manager ? $manager->recover_stuck_session( $session_id, true ) : 'not_stuck';
			add_settings_error( 'cucp_messages', 'cucp_release_session', self::release_message( $outcome ), in_array( $outcome, [ 'not_stuck', 'unknown', 'needs_merchant' ], true ) ? 'warning' : 'updated' );
		}

		// A payment that only the merchant can settle was handled in Stripe: stop it blocking the session.
		if ( isset( $_POST['cucp_accept_payment_issue'] ) ) {
			check_admin_referer( 'cucp_release_session_action', 'cucp_release_session_nonce' );
			$session_id = sanitize_text_field( wp_unslash( $_POST['cucp_accept_payment_issue'] ) );
			$accepted   = PaymentHandler::accept_payment_issues( $session_id );
			$manager    = Plugin::instance()->session_manager;
			$outcome    = $manager ? $manager->recover_stuck_session( $session_id, true ) : 'not_stuck';
			/* translators: %d: number of payments. */
			$message = sprintf( _n( '%d payment marked as handled.', '%d payments marked as handled.', $accepted, 'coalition-google-ucp' ), $accepted ) . ' ' . self::release_message( $outcome );
			add_settings_error( 'cucp_messages', 'cucp_accept_payment_issue', $message, in_array( $outcome, [ 'not_stuck', 'unknown', 'needs_merchant' ], true ) ? 'warning' : 'updated' );
		}

		// Flush Rewrite Rules Action.
		if ( isset( $_POST['cucp_flush_rewrites'] ) && check_admin_referer( 'cucp_flush_rewrites_action', 'cucp_flush_rewrites_nonce' ) ) {
			flush_rewrite_rules();
			add_settings_error( 'cucp_messages', 'cucp_flushed', __( 'WordPress rewrite rules flushed successfully.', 'coalition-google-ucp' ), 'updated' );
		}

		// Run the data retention cleanup now.
		if ( isset( $_POST['cucp_run_retention'] ) ) {
			check_admin_referer( 'cucp_run_retention_action', 'cucp_run_retention_nonce' ); // Dies on a bad nonce.
			$retention = Plugin::instance()->retention;
			$result    = $retention ? $retention->cleanup() : [ 'webhook_logs' => 0, 'sessions' => 0, 'idempotency_keys' => 0 ];
			/* translators: 1: days, 2: webhook log rows, 3: sessions, 4: expired idempotency keys. */
			add_settings_error( 'cucp_messages', 'cucp_retention', sprintf( __( 'Retention cleanup (%1$d days): %2$d webhook log rows, %3$d sessions and %4$d expired idempotency keys deleted.', 'coalition-google-ucp' ), Retention::days(), $result['webhook_logs'], $result['sessions'], $result['idempotency_keys'] ), 'updated' );
		}
	}

	/**
	 * Why a session waits for the merchant, in words.
	 *
	 * @param string $reason Reason (SessionManager::needs_merchant()).
	 * @return string
	 */
	public static function reason_label( string $reason ): string {
		$labels = [
			'paid_without_order' => __( 'The buyer paid, but the order was deleted and could not be re-created safely (the checkout no longer matches the payment). Re-create the order by hand and link the payment, or refund it in Stripe; then release.', 'coalition-google-ucp' ),
			'partly_refunded'    => __( 'A payment for this checkout is partly refunded.', 'coalition-google-ucp' ),
			'disputed'           => __( 'A payment for this checkout is disputed.', 'coalition-google-ucp' ),
			'amount'             => __( 'A payment for this checkout has another amount or currency than the order.', 'coalition-google-ucp' ),
			'charge_status'      => __( 'A payment for this checkout has a charge that did not succeed.', 'coalition-google-ucp' ),
			'other_session'      => __( 'An order of this checkout carries a payment of another checkout.', 'coalition-google-ucp' ),
		];
		return '' === $reason ? '' : ( $labels[ $reason ] ?? $reason );
	}

	/**
	 * Admin message for a release outcome.
	 *
	 * @param string $outcome recover_stuck_session() outcome.
	 * @return string
	 */
	private static function release_message( string $outcome ): string {
		$messages = [
			'completed'      => __( 'The payment was confirmed (paid order, or a succeeded payment in Stripe), so the session was marked completed.', 'coalition-google-ucp' ),
			'released'       => __( 'Session released: Stripe confirmed that no payment was taken. The buyer can complete it again.', 'coalition-google-ucp' ),
			'unknown'        => __( 'Not released: the payment could not be confirmed with Stripe (unreachable, or a payment is still processing). Try again later; nothing was changed.', 'coalition-google-ucp' ),
			'needs_merchant' => __( 'Not released: a payment for this checkout needs you (see "Waiting for you" on the Tools tab). Settle it in Stripe, then release again.', 'coalition-google-ucp' ),
			'not_stuck'      => __( 'This session is no longer in progress.', 'coalition-google-ucp' ),
		];
		return $messages[ $outcome ] ?? $messages['not_stuck'];
	}

	/**
	 * Health checks table (Overview tab).
	 */
	public function render_health_checks(): void {
		self::render_checks_table( $this->run_health_checks() );
	}

	/**
	 * A table of checks (label, Pass / Notice / Fail, details).
	 *
	 * @param array<int, array{label: string, status: string, message: string}> $checks Checks.
	 */
	public static function render_checks_table( array $checks ): void {
		?>
		<table class="widefat striped" style="max-width: 900px; margin-bottom: 30px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Component', 'coalition-google-ucp' ); ?></th>
					<th><?php esc_html_e( 'Status', 'coalition-google-ucp' ); ?></th>
					<th><?php esc_html_e( 'Details', 'coalition-google-ucp' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $checks as $check ) : ?>
					<tr>
						<td><strong><?php echo esc_html( $check['label'] ); ?></strong></td>
						<td>
							<?php if ( 'ok' === $check['status'] ) : ?>
								<span class="dashicons dashicons-yes-alt" style="color: #46b450;"></span> <strong style="color: #46b450;"><?php esc_html_e( 'Pass', 'coalition-google-ucp' ); ?></strong>
							<?php elseif ( 'warning' === $check['status'] ) : ?>
								<span class="dashicons dashicons-warning" style="color: #ffb900;"></span> <strong style="color: #ffb900;"><?php esc_html_e( 'Notice', 'coalition-google-ucp' ); ?></strong>
							<?php else : ?>
								<span class="dashicons dashicons-dismiss" style="color: #dc3232;"></span> <strong style="color: #dc3232;"><?php esc_html_e( 'Fail', 'coalition-google-ucp' ); ?></strong>
							<?php endif; ?>
						</td>
						<td><?php echo wp_kses_post( $check['message'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Tools tab: stuck sessions, maintenance actions, live profile.
	 */
	public function render_tools(): void {
		?>
		<h2><?php esc_html_e( 'Sessions stuck in complete_in_progress', 'coalition-google-ucp' ); ?></h2>
		<?php $this->render_stuck_sessions(); ?>

		<hr style="margin: 30px 0;" />

		<h2><?php esc_html_e( 'Maintenance', 'coalition-google-ucp' ); ?></h2>
		<form method="post" action="" style="display: inline-block; margin-right: 8px;">
			<?php wp_nonce_field( 'cucp_flush_rewrites_action', 'cucp_flush_rewrites_nonce' ); ?>
			<?php submit_button( __( 'Flush rewrite rules', 'coalition-google-ucp' ), 'secondary', 'cucp_flush_rewrites', false ); ?>
		</form>
		<form method="post" action="" style="display: inline-block;">
			<?php wp_nonce_field( 'cucp_run_retention_action', 'cucp_run_retention_nonce' ); ?>
			<?php submit_button( __( 'Run data retention cleanup now', 'coalition-google-ucp' ), 'secondary', 'cucp_run_retention', false ); ?>
		</form>
		<p class="description"><?php esc_html_e( 'Flush rewrite rules if /.well-known/ucp returns 404. The retention cleanup also runs daily (Logs & debugging tab).', 'coalition-google-ucp' ); ?></p>

		<hr style="margin: 30px 0;" />

		<h2><?php esc_html_e( 'Live /.well-known/ucp profile', 'coalition-google-ucp' ); ?></h2>
		<pre style="background: #f0f0f1; padding: 15px; border-radius: 4px; overflow-x: auto; max-width: 900px;"><?php echo esc_html( (string) wp_json_encode( $this->discovery->get_profile_data(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); ?></pre>
		<?php
	}

	/**
	 * Health check: errors thrown during UCP requests in the last 7 days, by plugin. Such a
	 * request answered a UCP error instead of HTTP 500, and /complete reconciled its payment.
	 *
	 * @return array{label: string, status: string, message: string}
	 */
	public static function third_party_errors_check(): array {
		$groups = \Coalition\GoogleUCP\ThirdPartyErrors::summary( 7 );
		if ( [] === $groups ) {
			return [
				'label'   => __( 'Errors from other plugins', 'coalition-google-ucp' ),
				'status'  => 'ok',
				'message' => __( 'No errors during UCP requests in the last 7 days.', 'coalition-google-ucp' ),
			];
		}
		$lines = [];
		foreach ( $groups as $group ) {
			$last    = $group['last'];
			$lines[] = sprintf(
				/* translators: 1: plugin or theme name, 2: number of errors, 3: file and line, 4: error, 5: request, 6: time (UTC). */
				__( '%1$s: %2$d error(s). Last: %3$s, %4$s (during %5$s, %6$s UTC).', 'coalition-google-ucp' ),
				'<strong>' . esc_html( $group['name'] ) . '</strong>',
				$group['count'],
				'<code>' . esc_html( (string) ( $last['file'] ?? '' ) . ':' . (int) ( $last['line'] ?? 0 ) ) . '</code>',
				esc_html( (string) ( $last['class'] ?? '' ) . ': ' . (string) ( $last['message'] ?? '' ) ),
				esc_html( (string) ( $last['context'] ?? '' ) ),
				esc_html( (string) ( $last['time'] ?? '' ) )
			);
		}
		return [
			'label'   => __( 'Errors from other plugins', 'coalition-google-ucp' ),
			'status'  => 'warning',
			'message' => esc_html__( 'Errors were thrown during UCP requests in the last 7 days. Each request answered a UCP error instead of crashing, and payments were reconciled with Stripe. Ask the plugin\'s developer, or check its settings:', 'coalition-google-ucp' ) . '<br>' . implode( '<br>', $lines ),
		];
	}

	/**
	 * Health check: the request signature verification mode and the last result.
	 *
	 * @return array{label: string, status: string, message: string}
	 */
	public static function signature_check(): array {
		$label = __( 'Request signature verification', 'coalition-google-ucp' );
		$mode  = \Coalition\GoogleUCP\SignatureVerifier::mode();
		$names = [
			'off'          => __( 'Off', 'coalition-google-ucp' ),
			'when_present' => __( 'Verify when present', 'coalition-google-ucp' ),
			'required'     => __( 'Required', 'coalition-google-ucp' ),
		];
		/* translators: %s: mode. */
		$text = sprintf( esc_html__( 'Mode: %s.', 'coalition-google-ucp' ), '<strong>' . esc_html( $names[ $mode ] ?? $mode ) . '</strong>' );
		if ( 'off' === $mode ) {
			return [
				'label'   => $label,
				'status'  => 'ok',
				'message' => $text . ' ' . esc_html__( 'Requests are authenticated by the API key or OAuth token only.', 'coalition-google-ucp' ),
			];
		}

		$last   = \Coalition\GoogleUCP\SignatureVerifier::last_result();
		$result = (string) ( $last['result'] ?? '' );
		if ( '' === $result ) {
			return [
				'label'   => $label,
				'status'  => 'ok',
				'message' => $text . ' ' . esc_html__( 'No request checked yet.', 'coalition-google-ucp' ),
			];
		}

		$when = gmdate( 'Y-m-d H:i:s', (int) ( $last['time'] ?? 0 ) );
		if ( 'verified' === $result ) {
			/* translators: 1: key id, 2: profile host, 3: time (UTC). */
			$detail = sprintf( esc_html__( 'Last request: signature verified (key %1$s from %2$s), %3$s UTC.', 'coalition-google-ucp' ), '<code>' . esc_html( (string) ( $last['kid'] ?? '' ) ) . '</code>', esc_html( (string) ( $last['host'] ?? '' ) ), esc_html( $when ) );
		} elseif ( 'unsigned' === $result ) {
			/* translators: %s: time (UTC). */
			$detail = sprintf( esc_html__( 'Last request: unsigned (allowed in this mode), %s UTC.', 'coalition-google-ucp' ), esc_html( $when ) );
		} else {
			/* translators: 1: error code, 2: message, 3: time (UTC). */
			$detail = sprintf( esc_html__( 'Last request: rejected, %1$s (%2$s), %3$s UTC.', 'coalition-google-ucp' ), '<code>' . esc_html( $result ) . '</code>', esc_html( (string) ( $last['message'] ?? '' ) ), esc_html( $when ) );
		}
		$failure = is_array( $last['last_failure'] ?? null ) ? $last['last_failure'] : [];
		if ( [] !== $failure && in_array( $result, [ 'verified', 'unsigned' ], true ) ) {
			/* translators: 1: error code, 2: time (UTC). */
			$detail .= ' ' . sprintf( esc_html__( 'Last rejection: %1$s, %2$s UTC.', 'coalition-google-ucp' ), '<code>' . esc_html( (string) ( $failure['result'] ?? '' ) ) . '</code>', esc_html( gmdate( 'Y-m-d H:i:s', (int) ( $failure['time'] ?? 0 ) ) ) );
		}
		$status = 'verified' === $result ? 'ok' : ( 'unsigned' === $result ? ( 'required' === $mode ? 'fail' : 'warning' ) : 'fail' );
		return [
			'label'   => $label,
			'status'  => $status,
			'message' => $text . ' ' . $detail,
		];
	}

	/**
	 * Google Pay merchant ID: required in the PRODUCTION environment, optional (and ignored) in
	 * TEST. https://developers.google.com/pay/api/universal-commerce-protocol/google-pay-payment-handler
	 *
	 * @return array{label: string, status: string, message: string}
	 */
	public static function google_pay_merchant_check(): array {
		$label = __( 'Google Pay merchant ID', 'coalition-google-ucp' );
		$id    = trim( (string) \Coalition\GoogleUCP\Options::value( 'gpay_merchant_id' ) );
		if ( '' !== $id ) {
			return [
				'label'   => $label,
				'status'  => 'ok',
				'message' => __( 'Set (Payments tab); published in the Google Pay handler.', 'coalition-google-ucp' ),
			];
		}
		if ( \Coalition\GoogleUCP\Environment::is_production() ) {
			return [
				'label'   => $label,
				'status'  => 'fail',
				'message' => __( 'Missing. Google Pay requires a merchant ID with production access (Google Pay & Wallet Console) in the PRODUCTION environment: set it on the Payments tab.', 'coalition-google-ucp' ),
			];
		}
		return [
			'label'   => $label,
			'status'  => 'warning',
			'message' => __( 'Not set. Optional in TEST; required before switching to Production (Payments tab).', 'coalition-google-ucp' ),
		];
	}

	/**
	 * Run and compile system health checks.
	 *
	 * @return array
	 */
	private function run_health_checks(): array {
		$checks = [];
		$settings = \Coalition\GoogleUCP\Options::all();

		// 0. Environment: chosen, and matching the Stripe mode.
		$is_production = \Coalition\GoogleUCP\Environment::is_production();
		$environment   = \Coalition\GoogleUCP\Environment::current();
		$checks[]      = [
			'label'   => __( 'Environment', 'coalition-google-ucp' ),
			'status'  => '' !== $environment && ! \Coalition\GoogleUCP\Environment::mismatch() ? 'ok' : 'fail',
			'message' => '' === $environment
				? __( 'Not chosen: the UCP endpoints answer 503 until you choose Sandbox or Production (General tab).', 'coalition-google-ucp' )
				: ( \Coalition\GoogleUCP\Environment::mismatch()
					? \Coalition\GoogleUCP\Environment::mismatch_message( $environment ) . ' ' . __( 'The UCP endpoints answer 503.', 'coalition-google-ucp' )
					/* translators: 1: environment, 2: Stripe mode. */
					: sprintf( __( '%1$s, Stripe in %2$s mode.', 'coalition-google-ucp' ), ucfirst( $environment ), '' !== \Coalition\GoogleUCP\Environment::stripe_mode() ? \Coalition\GoogleUCP\Environment::stripe_mode() : __( 'no', 'coalition-google-ucp' ) ) ),
		];

		// 1. SSL / HTTPS (required everywhere except localhost).
		if ( is_ssl() ) {
			$checks[] = [
				'label'   => __( 'SSL / HTTPS', 'coalition-google-ucp' ),
				'status'  => 'ok',
				'message' => __( 'Site is loaded over secure HTTPS.', 'coalition-google-ucp' ),
			];
		} elseif ( \Coalition\GoogleUCP\Environment::is_local_host() ) {
			$checks[] = [
				'label'   => __( 'SSL / HTTPS', 'coalition-google-ucp' ),
				'status'  => 'warning',
				'message' => __( 'HTTP on localhost: allowed for local testing only.', 'coalition-google-ucp' ),
			];
		} else {
			$checks[] = [
				'label'   => __( 'SSL / HTTPS', 'coalition-google-ucp' ),
				'status'  => 'fail',
				'message' => __( 'HTTPS is required. UCP requests are rejected.', 'coalition-google-ucp' ),
			];
		}

		// 2. WooCommerce HPOS.
		$hpos_enabled = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$checks[] = [
			'label'   => __( 'WooCommerce HPOS', 'coalition-google-ucp' ),
			'status'  => $hpos_enabled ? 'ok' : 'warning',
			'message' => $hpos_enabled ? __( 'High-Performance Order Storage (HPOS) active.', 'coalition-google-ucp' ) : __( 'HPOS is not active or in legacy post mode.', 'coalition-google-ucp' ),
		];

		// 3. Cryptographic Keys.
		$key_info = Auth::get_active_key_info();
		$checks[] = [
			'label'   => __( 'Signing key (ES256)', 'coalition-google-ucp' ),
			'status'  => null !== $key_info ? 'ok' : 'fail',
			/* translators: %s: key ID. */
			'message' => null !== $key_info ? sprintf( __( 'Key ready. Active Key ID: <code>%s</code>', 'coalition-google-ucp' ), esc_html( $key_info['kid'] ) ) : __( 'No usable signing key. Open the Security tab to create one.', 'coalition-google-ucp' ),
		];
		$checks[] = [
			'label'   => __( 'Secrets encryption key', 'coalition-google-ucp' ),
			'status'  => \Coalition\GoogleUCP\Secrets::key_changed() ? 'fail' : 'ok',
			'message' => \Coalition\GoogleUCP\Secrets::key_changed() ? __( 'The encryption key or WordPress salts changed: generate a new API key on the Security tab.', 'coalition-google-ucp' ) : __( 'Stored secrets can be read.', 'coalition-google-ucp' ),
		];

		if ( \Coalition\GoogleUCP\Secrets::api_key_constant_too_short() ) {
			$checks[] = [
				'label'   => __( 'API key (CUCP_API_KEY)', 'coalition-google-ucp' ),
				'status'  => 'fail',
				/* translators: %d: minimum length. */
				'message' => sprintf( __( 'CUCP_API_KEY is shorter than %d characters and is refused. Set a longer key in wp-config.php.', 'coalition-google-ucp' ), \Coalition\GoogleUCP\Secrets::MIN_API_KEY_LENGTH ),
			];
		}

		// 4. Action Scheduler.
		$has_as = function_exists( 'as_schedule_single_action' );
		$checks[] = [
			'label'   => __( 'Action Scheduler', 'coalition-google-ucp' ),
			'status'  => $has_as ? 'ok' : 'fail',
			'message' => $has_as ? __( 'Action Scheduler is operational for async webhooks.', 'coalition-google-ucp' ) : __( 'Action Scheduler functions missing.', 'coalition-google-ucp' ),
		];

		// 5. Payment Gateway (WooCommerce Stripe Gateway: charges the Google Pay token).
		$stripe_ready = ( new StripePaymentAdapter() )->is_available();
		$checks[]     = [
			'label'   => __( 'WooCommerce Stripe Gateway', 'coalition-google-ucp' ),
			'status'  => $stripe_ready ? 'ok' : ( $is_production ? 'fail' : 'warning' ),
			'message' => $stripe_ready
				? ( class_exists( '\WC_Stripe_Mode' ) && \WC_Stripe_Mode::is_test() ? __( 'Connected in Stripe TEST mode. Google Pay environment must be TEST.', 'coalition-google-ucp' ) : __( 'Connected in Stripe LIVE mode.', 'coalition-google-ucp' ) )
				: __( 'The WooCommerce Stripe Gateway plugin is not active or not connected. Google Pay payments cannot be charged.', 'coalition-google-ucp' ),
		];
		$pk       = StripePaymentAdapter::publishable_key();
		$checks[] = [
			'label'   => __( 'Google Pay tokenization', 'coalition-google-ucp' ),
			'status'  => '' !== $pk ? 'ok' : ( $is_production ? 'fail' : 'warning' ),
			'message' => '' !== $pk ? __( 'Profile publishes gateway "stripe" with the Stripe publishable key.', 'coalition-google-ucp' ) : __( 'No Stripe publishable key: Google Pay cannot tokenize cards for this store.', 'coalition-google-ucp' ),
		];
		$checks[]      = self::google_pay_merchant_check();
		$webhook_ready = '' !== OrderWebhooks::endpoint() && '' !== OrderWebhooks::api_key();
		$checks[]      = [
			'label'   => __( 'Order webhooks', 'coalition-google-ucp' ),
			'status'  => $webhook_ready ? 'ok' : ( $is_production ? 'fail' : 'warning' ),
			'message' => $webhook_ready ? __( 'Endpoint and Google API key configured; events are signed with the ES256 key.', 'coalition-google-ucp' ) : __( 'Set the Merchant Center account ID (General tab) and the Google webhook API key (Webhooks tab). Until then events are kept and retried, not sent.', 'coalition-google-ucp' ),
		];
		$problems = OrderWebhooks::delivery_problems();
		$checks[] = [
			'label'   => __( 'Order webhook delivery', 'coalition-google-ucp' ),
			'status'  => $problems['failed'] > 0 ? 'fail' : ( $problems['retrying'] > 0 ? 'warning' : 'ok' ),
			'message' => 0 === $problems['failed'] + $problems['retrying']
				? __( 'No failing events.', 'coalition-google-ucp' )
				/* translators: 1: failed events, 2: days, 3: events being retried. */
				: sprintf( __( '%1$d event(s) failed in the last %2$d days and %3$d are being retried. See Logs & debugging; "Retry now" sends a failed event again.', 'coalition-google-ucp' ), $problems['failed'], OrderWebhooks::ALERT_DAYS, $problems['retrying'] ),
		];
		$feed_settings = \Coalition\GoogleUCP\SupplementaryFeed::settings();
		$feed_state    = \Coalition\GoogleUCP\SupplementaryFeed::state();
		$feed_age      = time() - (int) ( $feed_state['built_at'] ?? 0 );
		$feed_ok       = $feed_settings['enabled'] && ! empty( $feed_state['built_at'] ) && $feed_age < 2 * $feed_settings['interval_hours'] * HOUR_IN_SECONDS;
		$checks[]      = [
			'label'   => __( 'Supplementary feed', 'coalition-google-ucp' ),
			'status'  => $feed_ok ? 'ok' : 'warning',
			'message' => ! $feed_settings['enabled']
				? __( 'Off. Without native_commerce(checkout_eligibility) no product is eligible for Google checkout (Merchant Center feed tab).', 'coalition-google-ucp' )
				/* translators: 1: rows, 2: eligible. */
				: ( $feed_ok ? sprintf( __( 'Built: %1$d items, %2$d eligible.', 'coalition-google-ucp' ), (int) ( $feed_state['rows'] ?? 0 ), (int) ( $feed_state['eligible'] ?? 0 ) ) : __( 'Enabled but not built recently. Check Action Scheduler (WooCommerce > Status > Scheduled Actions, group cucp).', 'coalition-google-ucp' ) ),
		];
		$stuck    = count( SessionManager::in_progress_sessions() );
		$waiting  = count( SessionManager::needs_merchant() );
		$checks[] = [
			'label'   => __( 'Stuck /complete sessions', 'coalition-google-ucp' ),
			'status'  => 0 === $stuck ? 'ok' : ( $waiting > 0 ? 'error' : 'warning' ),
			/* translators: 1: number of sessions, 2: sessions with a payment only the merchant can settle. */
			'message' => 0 === $stuck ? __( 'None.', 'coalition-google-ucp' ) : sprintf( __( '%1$d session(s) in complete_in_progress, %2$d waiting for you (a payment that needs your decision). See the Tools tab.', 'coalition-google-ucp' ), $stuck, $waiting ),
		];

		// 6. Sandbox mode (simulated payments).
		$sandbox_flag = ( $settings['sandbox_mode'] ?? 'no' ) === 'yes';
		if ( $sandbox_flag && ! PaymentHandler::is_sandbox_mode_active() ) {
			$checks[] = [
				'label'   => __( 'Sandbox mode', 'coalition-google-ucp' ),
				'status'  => 'fail',
				'message' => __( 'Sandbox mode is on but simulated payments are blocked: they need the Sandbox environment and Stripe in test mode. Turn it off.', 'coalition-google-ucp' ),
			];
		} elseif ( PaymentHandler::is_sandbox_mode_active() ) {
			$checks[] = [
				'label'   => __( 'Sandbox mode', 'coalition-google-ucp' ),
				'status'  => 'warning',
				'message' => __( 'ON: when no real gateway is available, payments are simulated and orders are marked paid without charging. Test only.', 'coalition-google-ucp' ),
			];
		} else {
			$checks[] = [
				'label'   => __( 'Sandbox mode', 'coalition-google-ucp' ),
				'status'  => 'ok',
				'message' => __( 'Off: /complete fails with payment_failed if no real gateway is available.', 'coalition-google-ucp' ),
			];
		}

		// Merchant Center settings the plugin cannot read (Overview checklist).
		$open     = MerchantCenterChecklist::open_items();
		$checks[] = [
			'label'   => __( 'Merchant Center setup', 'coalition-google-ucp' ),
			'status'  => [] === $open ? 'ok' : 'warning',
			/* translators: %d: number of items. */
			'message' => [] === $open ? __( 'All manual checks confirmed.', 'coalition-google-ucp' ) : sprintf( __( '%d manual check(s) not confirmed yet (return policy, customer support and others): see "Merchant Center setup" above.', 'coalition-google-ucp' ), count( $open ) ),
		];

		// Errors thrown during UCP requests (usually another plugin's WooCommerce hook).
		$checks[] = self::third_party_errors_check();

		// Request signature verification (Security tab).
		$checks[] = self::signature_check();

		// Order webhooks: Google requires order updates after checkout.
		$checks[] = \Coalition\GoogleUCP\Options::enabled( 'cap_order' )
			? [
				'label'   => __( 'Order webhooks', 'coalition-google-ucp' ),
				'status'  => 'ok',
				'message' => __( 'On: order created, shipped and delivered are sent to Google.', 'coalition-google-ucp' ),
			]
			: [
				'label'   => __( 'Order webhooks', 'coalition-google-ucp' ),
				'status'  => $is_production ? 'fail' : 'warning',
				'message' => __( 'Off (Capabilities tab). Google requires order updates after checkout.', 'coalition-google-ucp' ),
			];

		return $checks;
	}

	/**
	 * List sessions locked by /complete, with a Release button each.
	 */
	private function render_stuck_sessions(): void {
		$sessions = SessionManager::in_progress_sessions();
		$waiting  = SessionManager::needs_merchant();
		if ( empty( $sessions ) ) {
			echo '<p>' . esc_html__( 'None.', 'coalition-google-ucp' ) . '</p>';
			return;
		}
		/* translators: %d: lock timeout in seconds. */
		echo '<p class="description">' . esc_html( sprintf( __( 'A /complete request locks its session while the payment runs. Locks older than %d seconds are checked with Stripe automatically (every 5 minutes, and on the next /complete). Release does the same check now: a confirmed payment completes the session, a confirmed non-payment returns it to ready_for_complete, and an unconfirmed outcome leaves it locked.', 'coalition-google-ucp' ), SessionManager::lock_timeout() ) ) . '</p>';
		?>
		<table class="widefat striped" style="max-width: 900px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Session ID', 'coalition-google-ucp' ); ?></th>
					<th><?php esc_html_e( 'Locked since (UTC)', 'coalition-google-ucp' ); ?></th>
					<th><?php esc_html_e( 'Waiting for you', 'coalition-google-ucp' ); ?></th>
					<th></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $sessions as $sess ) : ?>
					<tr>
						<td><code><?php echo esc_html( $sess['session_id'] ); ?></code></td>
						<td><?php echo esc_html( $sess['updated_at'] ); ?></td>
						<td>
							<?php
							$reason = $waiting[ $sess['session_id'] ] ?? '';
							echo esc_html( self::reason_label( $reason ) );
							?>
						</td>
						<td>
							<form method="post" action="">
								<?php wp_nonce_field( 'cucp_release_session_action', 'cucp_release_session_nonce' ); ?>
								<button type="submit" class="button" name="cucp_release_session" value="<?php echo esc_attr( $sess['session_id'] ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Release this session? Only do this if the payment request is no longer running.', 'coalition-google-ucp' ) ); ?>');"><?php esc_html_e( 'Release stuck session', 'coalition-google-ucp' ); ?></button>
								<?php if ( in_array( $reason, PaymentHandler::MERCHANT_REASONS, true ) ) : ?>
									<button type="submit" class="button" name="cucp_accept_payment_issue" value="<?php echo esc_attr( $sess['session_id'] ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Only after you settled this payment in Stripe (refunded it, or answered the dispute). It is then ignored for this checkout and the buyer can pay again. Continue?', 'coalition-google-ucp' ) ); ?>');"><?php esc_html_e( 'Payment handled in Stripe, release', 'coalition-google-ucp' ); ?></button>
								<?php endif; ?>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render recent checkout sessions table.
	 */
	public function render_recent_sessions(): void {
		global $wpdb;

		$table_sessions = $wpdb->prefix . 'cucp_sessions';
		$sessions = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table_sessions} ORDER BY id DESC LIMIT %d", 10 ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		if ( empty( $sessions ) ) {
			echo '<p>' . esc_html__( 'No checkout sessions created yet.', 'coalition-google-ucp' ) . '</p>';
			return;
		}

		?>
		<table class="widefat striped" style="max-width: 1000px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Session ID', 'coalition-google-ucp' ); ?></th>
					<th><?php esc_html_e( 'Status', 'coalition-google-ucp' ); ?></th>
					<th><?php esc_html_e( 'WC Order ID', 'coalition-google-ucp' ); ?></th>
					<th><?php esc_html_e( 'Created / Expires', 'coalition-google-ucp' ); ?></th>
					<th><?php esc_html_e( 'Payload', 'coalition-google-ucp' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $sessions as $sess ) :
					$decoded_payload = json_decode( \Coalition\GoogleUCP\PiiMasker::mask_json( (string) wp_json_encode( SessionManager::decode_payload( (string) $sess['payload'] ) ?? [] ) ) );
				?>
					<tr>
						<td><code><?php echo esc_html( $sess['session_id'] ); ?></code></td>
						<td><span class="cucp-badge cucp-status-<?php echo esc_attr( $sess['status'] ); ?>"><?php echo esc_html( strtoupper( $sess['status'] ) ); ?></span></td>
						<td>
							<?php if ( ! empty( $sess['wc_order_id'] ) ) : ?>
								<a href="<?php echo esc_url( get_edit_post_link( $sess['wc_order_id'] ) ); ?>">#<?php echo esc_html( $sess['wc_order_id'] ); ?></a>
							<?php else : ?>
								&mdash;
							<?php endif; ?>
						</td>
						<td>
							<small><?php echo esc_html( $sess['created_at'] ); ?><br />&rarr; <?php echo esc_html( $sess['expires_at'] ); ?></small>
						</td>
						<td>
							<details>
								<summary style="cursor: pointer; color: #2271b1; font-weight: 500;"><?php esc_html_e( 'View JSON', 'coalition-google-ucp' ); ?></summary>
								<pre style="max-height: 200px; max-width: 380px; overflow: auto; background: #fff; padding: 8px; border: 1px solid #ccd0d4; font-size: 11px; margin-top: 5px;"><?php echo esc_html( wp_json_encode( $decoded_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); ?></pre>
							</details>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render recent webhook logs table with search support.
	 */
	public function render_webhook_logs(): void {
		global $wpdb;

		$table_logs   = $wpdb->prefix . 'cucp_webhook_logs';
		$search_query = isset( $_GET['cucp_search'] ) ? sanitize_text_field( wp_unslash( $_GET['cucp_search'] ) ) : '';

		if ( ! empty( $search_query ) ) {
			$wildcard = '%' . $wpdb->esc_like( $search_query ) . '%';
			$order_id_num = is_numeric( $search_query ) ? absint( $search_query ) : 0;
			$logs = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table_logs} WHERE event_id LIKE %s OR idempotency_key LIKE %s OR wc_order_id = %d ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$wildcard,
					$wildcard,
					$order_id_num,
					50
				),
				ARRAY_A
			);
		} else {
			$logs = $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM {$table_logs} ORDER BY id DESC LIMIT %d", 20 ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			);
		}

		?>
		<form method="get" action="" style="margin-bottom: 15px;">
			<input type="hidden" name="page" value="<?php echo esc_attr( Settings::MENU_SLUG ); ?>" />
			<input type="hidden" name="tab" value="logs" />
			<input type="search" name="cucp_search" value="<?php echo esc_attr( $search_query ); ?>" placeholder="<?php esc_attr_e( 'Search by Event ID, Idempotency Key, or Order #...', 'coalition-google-ucp' ); ?>" class="regular-text" style="width: 320px;" />
			<button type="submit" class="button button-secondary"><?php esc_html_e( 'Search Webhook Logs', 'coalition-google-ucp' ); ?></button>
			<?php if ( ! empty( $search_query ) ) : ?>
				<a href="<?php echo esc_url( Settings::tab_url( 'logs' ) ); ?>" class="button button-link" style="margin-left: 8px;">
					<?php esc_html_e( 'Clear Filter', 'coalition-google-ucp' ); ?>
				</a>
			<?php endif; ?>
		</form>

		<?php if ( empty( $logs ) ) : ?>
			<p><?php echo ! empty( $search_query ) ? esc_html__( 'No webhook logs found matching your search query.', 'coalition-google-ucp' ) : esc_html__( 'No outbound webhook events dispatched yet.', 'coalition-google-ucp' ); ?></p>
		<?php else : ?>
			<table class="widefat striped" style="max-width: 1100px;">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Event ID', 'coalition-google-ucp' ); ?></th>
						<th><?php esc_html_e( 'Type', 'coalition-google-ucp' ); ?></th>
						<th><?php esc_html_e( 'Idempotency Key', 'coalition-google-ucp' ); ?></th>
						<th><?php esc_html_e( 'Order', 'coalition-google-ucp' ); ?></th>
						<th><?php esc_html_e( 'HTTP Status / error', 'coalition-google-ucp' ); ?></th>
						<th><?php esc_html_e( 'Attempts', 'coalition-google-ucp' ); ?></th>
						<th><?php esc_html_e( 'Last Updated (UTC)', 'coalition-google-ucp' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'coalition-google-ucp' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $logs as $log ) :
						$retry_url = wp_nonce_url(
							Settings::tab_url( 'logs' ) . '&cucp_retry_log=' . (int) $log['id'],
							'cucp_retry_' . (int) $log['id']
						);
						$is_success = ( (int) $log['http_status'] >= 200 && (int) $log['http_status'] < 300 );
					?>
						<tr>
							<td><code><?php echo esc_html( $log['event_id'] ); ?></code></td>
							<td><strong><?php echo esc_html( $log['event_type'] ); ?></strong></td>
							<td><code style="font-size: 11px;"><?php echo esc_html( $log['idempotency_key'] ); ?></code></td>
							<td>#<?php echo esc_html( $log['wc_order_id'] ); ?></td>
							<td>
								<?php if ( $is_success ) : ?>
									<span style="color: #46b450; font-weight: bold;"><?php echo esc_html( $log['http_status'] ); ?></span>
								<?php else : ?>
									<span style="color: #dc3232; font-weight: bold;"><?php echo esc_html( strtoupper( (string) ( $log['state'] ?? '' ) ) . ( (int) $log['http_status'] ? ' ' . $log['http_status'] : '' ) ); ?></span>
									<?php if ( OrderWebhooks::STATE_PENDING === ( $log['state'] ?? '' ) && ! empty( $log['next_attempt_at'] ) ) : ?>
										<br /><small><?php /* translators: %s: UTC time. */ echo esc_html( sprintf( __( 'Next attempt %s', 'coalition-google-ucp' ), $log['next_attempt_at'] ) ); ?></small>
									<?php endif; ?>
									<?php if ( ! empty( $log['error_message'] ) ) : ?>
										<br /><small><?php echo esc_html( (string) $log['error_message'] ); ?></small>
									<?php endif; ?>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( $log['attempts'] ); ?></td>
							<td><?php echo esc_html( $log['updated_at'] ); ?></td>
							<td>
								<a href="<?php echo esc_url( $retry_url ); ?>" class="button button-small">
									<?php esc_html_e( 'Retry Now', 'coalition-google-ucp' ); ?>
								</a>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}
}
