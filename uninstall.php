<?php
/**
 * Uninstall: removes everything the plugin stores, except order data.
 *
 * Removed: the cucp_sessions, cucp_webhook_logs, cucp_idempotency and cucp_oauth_tokens tables, all cucp_* options (settings,
 * encrypted secrets, signing keys, feed state, DB version), the plugin's transients, its
 * Action Scheduler jobs, the generated feed files and the per-product exclude flag.
 *
 * Kept: order meta (_cucp_* on WooCommerce orders), because it is part of the order history.
 *
 * To keep all data (for example before a reinstall), define in wp-config.php:
 *     define( 'CUCP_KEEP_DATA_ON_UNINSTALL', true );
 *
 * @package Coalition\GoogleUCP
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( defined( 'CUCP_KEEP_DATA_ON_UNINSTALL' ) && constant( 'CUCP_KEEP_DATA_ON_UNINSTALL' ) ) {
	return;
}

/**
 * Remove the plugin's data from the current site.
 */
function cucp_uninstall_site(): void {
	global $wpdb;

	// Tables.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}cucp_sessions" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}cucp_webhook_logs" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}cucp_idempotency" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}cucp_oauth_tokens" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange

	// Options: one per settings tab, the legacy single option, encrypted secrets, signing keys,
	// feed state, schema and options versions.
	$options = [
		'cucp_general',
		'cucp_capabilities',
		'cucp_products',
		'cucp_checkout',
		'cucp_payments',
		'cucp_webhooks',
		'cucp_feed',
		'cucp_logs',
		'cucp_settings',
		'cucp_options_version',
		'cucp_security',
		'cucp_auth',
		'cucp_needs_merchant',
		'cucp_third_party_errors',
		'cucp_signature_last',
		'cucp_signing_keys',
		'cucp_jwk_keys',
		'cucp_feed_state',
		'cucp_mc_checklist',
		'cucp_db_version',
	];
	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// Transients.
	foreach ( [ 'cucp_feed_schedule_checked', 'cucp_retention_checked', 'cucp_sweep_checked' ] as $transient ) {
		delete_transient( $transient );
	}

	// Background jobs (Action Scheduler ships with WooCommerce; skip if it is not loaded).
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		foreach ( [ 'cucp_dispatch_order_webhook', 'cucp_feed_schedule', 'cucp_feed_build', 'cucp_retention_cleanup', 'cucp_recover_stuck_sessions' ] as $hook ) {
			as_unschedule_all_actions( $hook, [], 'cucp' );
		}
	}

	// Per-product "exclude from Google checkout" flag.
	delete_post_meta_by_key( '_cucp_exclude' );

	// Generated feed files.
	$uploads = wp_upload_dir( null, false );
	$dir     = trailingslashit( (string) $uploads['basedir'] ) . 'cucp-feed';
	if ( is_dir( $dir ) ) {
		foreach ( (array) scandir( $dir ) as $name ) {
			$file = $dir . '/' . $name;
			if ( is_string( $name ) && is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( [ 'fields' => 'ids', 'number' => 0 ] ) as $cucp_site_id ) {
		switch_to_blog( (int) $cucp_site_id );
		cucp_uninstall_site();
		restore_current_blog();
	}
} else {
	cucp_uninstall_site();
}

flush_rewrite_rules();
