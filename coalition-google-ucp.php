<?php
/**
 * Plugin Name: Coalition Google UCP
 * Plugin URI: https://coalitiontechnologies.com
 * Description: Production-ready implementation of the Google Universal Commerce Protocol (UCP) for WooCommerce.
 * Version: 1.2.0
 * Author: Coalition
 * Author URI: https://coalitiontechnologies.com
 * Text Domain: coalition-google-ucp
 * Domain Path: /languages
 * Requires at least: 6.5
 * Requires PHP: 8.2
 * Requires Plugins: woocommerce
 * WC requires at least: 11.0
 * WC tested up to: 11.4
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

// Plugin constants.
define( 'CUCP_VERSION', '1.2.0' );
define( 'CUCP_PLUGIN_FILE', __FILE__ );
define( 'CUCP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CUCP_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'CUCP_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Declare WooCommerce High-Performance Order Storage (HPOS) and Checkout Blocks compatibility.
 */
add_action( 'before_woocommerce_init', function() {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CUCP_PLUGIN_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CUCP_PLUGIN_FILE, true );
	}
} );

/**
 * Autoloader for Coalition\GoogleUCP classes.
 */
spl_autoload_register( function( $class ) {
	$prefix = 'Coalition\\GoogleUCP\\';
	$base_dir = CUCP_PLUGIN_DIR;

	if ( strpos( $class, $prefix ) !== 0 ) {
		return;
	}

	$relative_class = substr( $class, strlen( $prefix ) );
	$parts          = explode( '\\', $relative_class );
	$raw_class      = array_pop( $parts );

	// Convert CamelCase to kebab-case (e.g., SessionManager -> session-manager, RestApi -> rest-api).
	$kebab     = strtolower( preg_replace( '/([a-z0-9])([A-Z])/', '$1-$2', str_replace( '_', '-', $raw_class ) ) );
	$file_name = 'class-' . $kebab . '.php';

	// Co-located interface and adapter classes within class-payment-handler.php.
	if ( in_array( $raw_class, [ 'PaymentAdapterInterface', 'StripePaymentAdapter' ], true ) ) {
		$file_name = 'class-payment-handler.php';
	}

	if ( empty( $parts ) ) {
		$path = $base_dir . 'includes/' . $file_name;
	} else {
		$sub_dir = strtolower( implode( '/', $parts ) );
		$path    = $base_dir . $sub_dir . '/' . $file_name;
		if ( ! file_exists( $path ) ) {
			$path = $base_dir . 'includes/' . $sub_dir . '/' . $file_name;
		}
	}

	if ( file_exists( $path ) ) {
		require_once $path;
	}
} );

/*
 * Staging build only: simulated payments and pre-switch wording (staging/), plugged in through
 * hooks that core fires. The production ZIP has no staging/ folder; core works the same without
 * it. CUCP_DISABLE_STAGING (wp-config.php or the test bootstrap) skips it on purpose.
 */
if ( ! ( defined( 'CUCP_DISABLE_STAGING' ) && constant( 'CUCP_DISABLE_STAGING' ) ) && is_readable( CUCP_PLUGIN_DIR . 'staging/bootstrap.php' ) ) {
	require_once CUCP_PLUGIN_DIR . 'staging/bootstrap.php';
}

/**
 * Main Plugin Coordinator.
 */
final class Plugin {

	/**
	 * Single instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Subsystem instances.
	 */
	public ?Activator $activator = null;
	public ?Discovery $discovery = null;
	public ?Auth $auth = null;
	public ?RestApi $rest_api = null;
	public ?SessionManager $session_manager = null;
	public ?PaymentHandler $payment_handler = null;
	public ?OrderWebhooks $order_webhooks = null;
	public ?SupplementaryFeed $feed = null;
	public ?Retention $retention = null;
	public ?Privacy $privacy = null;
	public ?Logger $logger = null;
	public ?Admin\Settings $settings = null;
	public ?Admin\Diagnostics $diagnostics = null;

	/**
	 * Retrieve singleton instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->register_lifecycle_hooks();
		add_action( 'plugins_loaded', [ $this, 'init' ] );
	}

	/**
	 * Register activation and deactivation hooks.
	 */
	private function register_lifecycle_hooks(): void {
		register_activation_hook( CUCP_PLUGIN_FILE, [ Activator::class, 'activate' ] );
		register_deactivation_hook( CUCP_PLUGIN_FILE, [ Activator::class, 'deactivate' ] );
	}

	/**
	 * Initialize plugin components after plugins have loaded.
	 */
	public function init(): void {
		// Verify PHP, WordPress, and WooCommerce dependencies.
		if ( ! $this->check_system_requirements() ) {
			return;
		}

		// One-time upgrade: plain-text API key in cucp_settings becomes a hash in cucp_security.
		Secrets::maybe_migrate();
		// One-time upgrade: the single cucp_settings option becomes one option per settings tab.
		Options::maybe_migrate();
		// Schema migration (new tables) when the plugin was updated without reactivation.
		Activator::maybe_upgrade();

		$this->logger          = new Logger();
		$this->auth            = new Auth();
		$this->discovery       = new Discovery( $this->auth );
		$this->session_manager = new SessionManager( $this->logger );
		$this->payment_handler = new PaymentHandler( $this->logger );
		$this->session_manager->set_reconciler( [ $this->payment_handler, 'reconcile_session' ] );
		$this->rest_api        = new RestApi( $this->session_manager, $this->payment_handler, $this->auth, $this->logger );
		$this->order_webhooks  = new OrderWebhooks( $this->logger, $this->auth );
		$this->feed            = new SupplementaryFeed( $this->logger );
		$this->retention       = new Retention( $this->logger );
		$this->privacy         = new Privacy();
		// WooCommerce emails during /complete are queued and sent after the answer (read on init).
		DeferredEmails::register();

		if ( is_admin() ) {
			$this->settings    = new Admin\Settings();
			$this->diagnostics = new Admin\Diagnostics( $this->discovery, $this->auth );
			new Admin\ProductFields();
			new Admin\OrderListFilter();
		}
	}

	/**
	 * Check if PHP, WordPress, and WooCommerce meet minimum requirements.
	 *
	 * @return bool
	 */
	private function check_system_requirements(): bool {
		global $wp_version;

		// 1. PHP 8.2+ check.
		if ( version_compare( PHP_VERSION, '8.2', '<' ) ) {
			add_action( 'admin_notices', function() {
				?>
				<div class="notice notice-error">
					<p><?php esc_html_e( 'Coalition Google UCP requires PHP 8.2 or higher. Please upgrade your PHP runtime.', 'coalition-google-ucp' ); ?></p>
				</div>
				<?php
			} );
			return false;
		}

		// 2. WordPress 6.5+ check.
		if ( version_compare( $wp_version, '6.5', '<' ) ) {
			add_action( 'admin_notices', function() {
				?>
				<div class="notice notice-error">
					<p><?php esc_html_e( 'Coalition Google UCP requires WordPress 6.5 or higher.', 'coalition-google-ucp' ); ?></p>
				</div>
				<?php
			} );
			return false;
		}

		// 3. WooCommerce active and 11.0+ (the WooCommerce Stripe Gateway used for Google Pay requires it).
		if ( ! class_exists( 'WooCommerce' ) || ! defined( 'WC_VERSION' ) || version_compare( (string) constant( 'WC_VERSION' ), '11.0', '<' ) ) {
			add_action( 'admin_notices', function() {
				?>
				<div class="notice notice-error">
					<p><?php esc_html_e( 'Coalition Google UCP requires WooCommerce 11.0 or higher to be installed and active.', 'coalition-google-ucp' ); ?></p>
				</div>
				<?php
			} );
			return false;
		}

		return true;
	}
}

// Bootstrap plugin instance.
Plugin::instance();
