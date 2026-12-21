<?php
/**
 * Staging build only: loaded by the main plugin file when this file exists.
 *
 * Adds simulated payments ("sandbox mode") and the "Fix before switching to Production" wording
 * through hooks that core fires. The production ZIP leaves the whole staging/ folder out; core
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

\Coalition\GoogleUCP\Staging\SandboxPayments::register();
\Coalition\GoogleUCP\Staging\SandboxAdmin::register();
