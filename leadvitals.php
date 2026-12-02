<?php

/**
 * Plugin Name:       LeadVitals
 * Description:       Lead magnet for local marketing agencies. Grades a local business's Google listing, mobile speed, website basics and AI-search readiness, then gates the full report behind a lead form.
 * Version:           2.3.3
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Jareds Digital Agency
 * Author URI:        https://jaredsdigitalagency.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       leadvitals
 */
defined( 'ABSPATH' ) || exit;
/*
 * Freemius licensing and updates. If the free and Pro copies are both installed,
 * the first one loaded owns the SDK and the second steps aside here.
 */
if ( function_exists( 'lea_fs' ) ) {
    lea_fs()->set_basename( false, __FILE__ );
    return;
}
if ( !function_exists( 'lea_fs' ) ) {
    /**
     * The Freemius instance for this plugin.
     */
    function lea_fs() {
        global $lea_fs;
        if ( !isset( $lea_fs ) ) {
            require_once dirname( __FILE__ ) . '/vendor/freemius/start.php';
            $lea_fs = fs_dynamic_init( array(
                'id'               => '41937',
                'slug'             => 'leadvitals',
                'type'             => 'plugin',
                'public_key'       => 'pk_c25c35feba1509515f6d34242360c',
                'is_premium'       => false,
                'premium_suffix'   => 'Pro',
                'has_addons'       => false,
                'has_paid_plans'   => true,
                'is_org_compliant' => true,
                'menu'             => array(
                    'slug'    => 'leadvitals',
                    'parent'  => array(
                        'slug' => 'options-general.php',
                    ),
                    'contact' => false,
                    'support' => false,
                ),
                'is_live'          => true,
            ) );
        }
        return $lea_fs;
    }

    lea_fs();
    do_action( 'lea_fs_loaded' );
}
/**
 * Runs when the plugin is deleted from the Plugins screen (Freemius's
 * after_uninstall hook; the SDK needs this instead of an uninstall.php file).
 * Leads and settings are kept unless the site owner ticked "Delete data on uninstall".
 */
function leadvitals_uninstall_cleanup() {
    $settings = get_option( 'leadvitals_settings', array() );
    if ( !is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
        return;
    }
    global $wpdb;
    $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}leadvitals_leads" );
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    delete_option( 'leadvitals_settings' );
    delete_option( 'leadvitals_db_version' );
    // Cached audits, report tokens and rate-limit counters.
    $wpdb->query( 
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_leadvitals_' ) . '%', $wpdb->esc_like( '_transient_timeout_leadvitals_' ) . '%' )
     );
}

lea_fs()->add_action( 'after_uninstall', 'leadvitals_uninstall_cleanup' );
define( 'LEADVITALS_VERSION', '2.3.3' );
define( 'LEADVITALS_PLUGIN_FILE', __FILE__ );
define( 'LEADVITALS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'LEADVITALS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'LEADVITALS_BRAND_NAME', 'LeadVitals' );
define( 'LEADVITALS_SHORTCODE', 'leadvitals' );
/**
 * Autoload LeadVitals_Some_Class from includes/class-some-class.php
 */
spl_autoload_register( static function ( $class ) {
    if ( 0 !== strpos( $class, 'LeadVitals_' ) ) {
        return;
    }
    $slug = strtolower( str_replace( '_', '-', substr( $class, 11 ) ) );
    $file = LEADVITALS_PLUGIN_DIR . 'includes/class-' . $slug . '.php';
    if ( is_readable( $file ) ) {
        require_once $file;
    }
} );
/* pro-loader:start */
/*
 * Pro features live in files whose names contain "__premium_only". The free
 * build leaves those files and this loader out entirely, so the free plugin
 * carries no Pro code. In the Pro build the file loads only with a valid
 * license or trial; the filter lets the test kit stand in for Freemius.
 */
$leadvitals_licensed = function_exists( 'lea_fs' ) && lea_fs()->can_use_premium_code();
if ( apply_filters( 'leadvitals_pro_licensed', $leadvitals_licensed ) && is_readable( LEADVITALS_PLUGIN_DIR . 'includes/class-pro__premium_only.php' ) ) {
    require_once LEADVITALS_PLUGIN_DIR . 'includes/class-pro__premium_only.php';
}
unset($leadvitals_licensed);
/* pro-loader:end */
/**
 * True when the Pro features are present.
 */
function leadvitals_is_pro() {
    return defined( 'LEADVITALS_PRO' ) && LEADVITALS_PRO;
}

/**
 * The leads table name.
 */
function leadvitals_table() {
    global $wpdb;
    return $wpdb->prefix . 'leadvitals_leads';
}

/**
 * Create the leads table.
 */
function leadvitals_activate() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = leadvitals_table();
    $charset = $wpdb->get_charset_collate();
    $sql = "CREATE TABLE {$table} (\n\t\tid bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n\t\tcreated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',\n\t\tbusiness_name varchar(255) NOT NULL DEFAULT '',\n\t\ttarget_city varchar(100) NOT NULL DEFAULT '',\n\t\tindustry varchar(30) NOT NULL DEFAULT '',\n\t\tis_unlisted tinyint(1) NOT NULL DEFAULT 0,\n\t\tlead_name varchar(100) NOT NULL DEFAULT '',\n\t\tlead_email varchar(150) NOT NULL DEFAULT '',\n\t\tlead_phone varchar(50) NOT NULL DEFAULT '',\n\t\toverall_score int(11) NOT NULL DEFAULT 0,\n\t\taudit_json longtext NOT NULL,\n\t\twebhook_status varchar(50) NOT NULL DEFAULT 'pending',\n\t\tPRIMARY KEY  (id),\n\t\tKEY created_at (created_at),\n\t\tKEY lead_email (lead_email)\n\t) {$charset};";
    dbDelta( $sql );
    update_option( 'leadvitals_db_version', LEADVITALS_VERSION );
}

register_activation_hook( __FILE__, 'leadvitals_activate' );
/**
 * Boot the plugin.
 */
function leadvitals_init() {
    // Re-run the table setup if the plugin was updated without re-activation.
    if ( get_option( 'leadvitals_db_version' ) !== LEADVITALS_VERSION ) {
        leadvitals_activate();
    }
    new LeadVitals_Admin_Settings();
    new LeadVitals_REST_API();
    new LeadVitals_Frontend();
    new LeadVitals_Setup_Helper();
}

add_action( 'plugins_loaded', 'leadvitals_init' );