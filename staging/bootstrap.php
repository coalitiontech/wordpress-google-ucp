<?php
/**
 * Staging build only: loaded by the main plugin file when this file exists.
 *
 * Adds simulated payments ("sandbox mode"), the "Fix before switching to Production" wording,
 * the switchable Order webhooks capability, the debug logging default "on" and the
 * "Preview production view" toggle, through hooks that core fires (internal hooks). The production ZIP leaves the whole staging/ folder out; core
 * works the same without it, except that simulation is then impossible.
 *
 * @package Coalition\GoogleUCP\Staging
 */

defined( 'ABSPATH' ) || exit;

/**
 * Set once the staging extras are loaded.
 */
define( 'CUCP_STAGING_LOADED', true );

require_once __DIR__ . '/includes/class-simulated-payment-adapter.php';
require_once __DIR__ . '/includes/class-sandbox-payments.php';
require_once __DIR__ . '/admin/class-sandbox-admin.php';
require_once __DIR__ . '/admin/class-staging-view.php';

\Coalition\GoogleUCP\Staging\SandboxPayments::register();
\Coalition\GoogleUCP\Staging\SandboxAdmin::register();
\Coalition\GoogleUCP\Staging\StagingView::register();
