<?php
/**
 * Plugin Name: GF MailChimp Unsubscriber
 * Plugin URI:  https://rfsdev.co.uk
 * Description: Allows site admins to designate specific Gravity Forms checkbox choices as MailChimp unsubscribe triggers.
 * Version:     1.1.0
 * Author:      RFS Dev
 * Author URI:  https://rfsdev.co.uk
 * License:     GPL-2.0+
 * Text Domain: gf-mailchimp-unsubscriber
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'GFMCU_VERSION', '1.1.0' );
define( 'GFMCU_PLUGIN_FILE', __FILE__ );
define( 'GFMCU_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'GFMCU_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'GFMCU_OPTION_KEY', 'gfmcu_unsubscribe_rules' );
define( 'GFMCU_NOTIFY_OPTION_KEY', 'gfmcu_notification_settings' );

/**
 * Activation hook — bail if dependencies are missing.
 */
function gfmcu_activate() {
    if ( ! gfmcu_dependencies_met() ) {
        deactivate_plugins( plugin_basename( __FILE__ ) );
        wp_die(
            esc_html( gfmcu_missing_dependency_message() ),
            'Plugin Activation Error',
            array( 'back_link' => true )
        );
    }
}
register_activation_hook( __FILE__, 'gfmcu_activate' );

/**
 * Check whether both Gravity Forms and GF MailChimp Add-On are active.
 */
function gfmcu_dependencies_met() {
    return class_exists( 'GFForms' ) && class_exists( 'GFMailChimp' );
}

/**
 * Build a human-readable string naming whichever dependency is missing.
 */
function gfmcu_missing_dependency_message() {
    $missing = array();
    if ( ! class_exists( 'GFForms' ) ) {
        $missing[] = 'Gravity Forms';
    }
    if ( ! class_exists( 'GFMailChimp' ) ) {
        $missing[] = 'Gravity Forms MailChimp Add-On';
    }
    return sprintf(
        'GF MailChimp Unsubscriber requires the following plugin(s) to be active: %s.',
        implode( ', ', $missing )
    );
}

/**
 * Runtime dependency check — fires on every admin page load.
 */
function gfmcu_admin_dependency_check() {
    if ( ! gfmcu_dependencies_met() ) {
        add_action( 'admin_notices', 'gfmcu_dependency_notice' );
    }
}
add_action( 'admin_init', 'gfmcu_admin_dependency_check' );

/**
 * Show a persistent dismissible admin notice when a dependency is missing.
 */
function gfmcu_dependency_notice() {
    ?>
    <div class="notice notice-error is-dismissible">
        <p><strong>GF MailChimp Unsubscriber:</strong> <?php echo esc_html( gfmcu_missing_dependency_message() ); ?></p>
    </div>
    <?php
}

/**
 * Bootstrap the plugin only when dependencies are available.
 */
function gfmcu_init() {
    if ( ! gfmcu_dependencies_met() ) {
        return;
    }

    require_once GFMCU_PLUGIN_DIR . 'includes/class-gfmcu-helpers.php';
    require_once GFMCU_PLUGIN_DIR . 'includes/class-gfmcu-mailchimp.php';
    require_once GFMCU_PLUGIN_DIR . 'includes/class-gfmcu-handler.php';

    if ( is_admin() ) {
        require_once GFMCU_PLUGIN_DIR . 'includes/class-gfmcu-admin.php';
        GFMCU_Admin::get_instance();
    }

    GFMCU_Handler::get_instance();
}
add_action( 'plugins_loaded', 'gfmcu_init', 20 );
