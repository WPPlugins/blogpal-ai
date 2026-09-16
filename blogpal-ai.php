<?php
/**
 * Plugin Name: BlogPal AI
 * Plugin URI: https://blogpal.ai
 * Description: Automatically generates and publishes SEO-optimized blog articles tailored to your business. Set it once and let it run.
 * Version: 2.4.3
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author: Epic Twelve Studios
 * Author URI: https://epic12studios.com
 * License: GPL-2.0+
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: blogpal-ai
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'BLOGPAL_VERSION', '2.4.3' );
define( 'BLOGPAL_PATH', plugin_dir_path( __FILE__ ) );
define( 'BLOGPAL_URL', plugin_dir_url( __FILE__ ) );

// The backend server that holds the API key and validates licenses.
// This is the ONLY place that talks to the AI service. The plugin never sees the API key.
define( 'BLOGPAL_API_ENDPOINT', 'https://api.blogpal.ai/v1/generate' );
define( 'BLOGPAL_STATUS_ENDPOINT', 'https://api.blogpal.ai/v1/status' );
define( 'BLOGPAL_ACK_ENDPOINT', 'https://api.blogpal.ai/v1/ack' );
define( 'BLOGPAL_PENDING_ENDPOINT', 'https://api.blogpal.ai/v1/pending-articles' );
define( 'BLOGPAL_LICENSE_ENDPOINT', 'https://api.blogpal.ai/v1/license/validate' );
define( 'BLOGPAL_CONNECT_PAGE', 'https://blogpal.ai/account/connect' );
define( 'BLOGPAL_CONNECT_EXCHANGE', 'https://blogpal.ai/account/connect/exchange' );
define( 'BLOGPAL_CONNECT_RELEASE', 'https://blogpal.ai/account/connect/release' );
define( 'BLOGPAL_CATALOG_SYNC_ENDPOINT', 'https://api.blogpal.ai/v1/catalog/sync' );

require_once BLOGPAL_PATH . 'includes/class-scheduler.php';
require_once BLOGPAL_PATH . 'includes/class-generator.php';
require_once BLOGPAL_PATH . 'includes/class-poster.php';
require_once BLOGPAL_PATH . 'includes/class-license.php';
require_once BLOGPAL_PATH . 'includes/class-catalog.php';
require_once BLOGPAL_PATH . 'includes/class-publish.php';
require_once BLOGPAL_PATH . 'admin/class-admin.php';

function blogpal_init() {
    ( new BlogPal_Admin() )->init();
    ( new BlogPal_Scheduler() )->init();
    ( new BlogPal_Catalog() )->init();
    BlogPal_Publish::init();
    BlogPal_Poster::register_schema_output();
    BlogPal_Poster::register_author_guard();
}
add_action( 'plugins_loaded', 'blogpal_init' );

// Free access is provisioned through the BlogPal account connect flow (see admin/class-admin.php).

// One-time post-activation redirect to the plugin's connect screen. Skipped on bulk activations.
function blogpal_activation_redirect() {
    if ( ! get_option( 'blogpal_activation_redirect' ) ) return;
    delete_option( 'blogpal_activation_redirect' );
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of a core bulk-activation flag, no state change.
    if ( isset( $_GET['activate-multi'] ) ) return;
    if ( ! current_user_can( 'manage_options' ) ) return;
    wp_safe_redirect( admin_url( 'admin.php?page=blogpal-ai' ) );
    exit;
}
// Priority 1 so the redirect fires early on the first post-activation admin load. A durable option
// (not a short transient) survives object-cache eviction between activation and the next load.
add_action( 'admin_init', 'blogpal_activation_redirect', 1 );

/**
 * Runs once per plugin version (WordPress does not fire the activation hook on updates):
 * migrates data from the pre-2.4 'aba_' prefix, makes sure the table and cron events exist,
 * and kicks a catalog sync so a just-updated site never waits for the daily run. Hooked on
 * init (not admin_init) so an auto-updated site keeps publishing from cron and REST requests
 * even if nobody opens wp-admin; the first line makes it free on every other request.
 */
function blogpal_version_sync_check() {
    if ( get_option( 'blogpal_version' ) === BLOGPAL_VERSION ) return; // autoloaded, no query
    blogpal_migrate_legacy_prefix();
    $prev = get_option( 'blogpal_version' );
    if ( $prev !== BLOGPAL_VERSION ) {
        // One-time backfill so the connect prompt never bothers a site that connected BEFORE the
        // account-connected flag existed. A FRESH install ($prev empty) is intentionally skipped,
        // so it still gets prompted to connect.
        if ( $prev && false === get_option( 'blogpal_account_connected' ) ) {
            $s = get_option( 'blogpal_settings', array() );
            if ( ! empty( $s['license_key'] ) && ! get_option( 'blogpal_disconnected' ) ) {
                update_option( 'blogpal_account_connected', 1 );
            }
        }
        blogpal_install_table();
        blogpal_schedule_events();
        update_option( 'blogpal_version', BLOGPAL_VERSION );
        if ( class_exists( 'BlogPal_Catalog' ) ) BlogPal_Catalog::schedule_soon();
    }
}
add_action( 'init', 'blogpal_version_sync_check' );

/**
 * One-time migration from the pre-2.4.0 'aba_' prefix to 'blogpal_'. Copies every option this
 * plugin ever stored (the license key and connection secret live in the settings array), renames
 * the titles table and the post meta keys, drops the old cron events, and deletes the old keys so
 * nothing is left behind. Idempotent: it only runs while the legacy settings option still exists.
 */
function blogpal_migrate_legacy_prefix() {
    $none = '__blogpal_none__';
    if ( $none === get_option( 'aba_settings', $none ) ) return;

    global $wpdb;

    // Options that keep living under the new prefix. Keys map to the suffix shared by both prefixes;
    // the value is the autoload flag for the new row.
    $carry = array(
        'settings'           => 'yes',
        'version'            => 'yes',
        'account_connected'  => 'yes',
        'disconnected'       => 'yes',
        'activation_redirect'=> 'yes',
        'autopilot_jitter'   => 'yes',
        'autopilot_attempts' => 'yes',
        'catalog_last_sync'  => 'yes',
        'connect_state'      => 'no',
        'focus_index'        => 'yes',
        'last_run'           => 'yes',
        'pending_job'        => 'yes',
        'pulled_published'   => 'no',
        'logs'               => 'no',
    );
    foreach ( $carry as $suffix => $autoload ) {
        $value = get_option( 'aba_' . $suffix, $none );
        if ( $none !== $value ) {
            // add_option() never overwrites, so a value already stored under the new prefix wins.
            add_option( 'blogpal_' . $suffix, $value, '', $autoload );
        }
        delete_option( 'aba_' . $suffix );
    }

    // Options from retired features (old wizard, competitor pages, email digest): delete only.
    $drop = array( 'aba_onboarding', 'aba_job_claim', 'aba_pull_lock', 'aba_competitor_intel', 'aba_last_business_autofill',
        'aba_last_competitor_analysis', 'aba_last_strategy_run', 'aba_whats_working_summary', 'aba_digest_last_sent', 'aba_digest_token' );
    foreach ( $drop as $name ) delete_option( $name );

    // Transients simply regenerate under the new names.
    foreach ( array( 'aba_license_status', 'aba_catalog_kick', 'aba_competitor_notice', 'aba_connect_notice', 'aba_free_register_tried', 'aba_update_info' ) as $t ) {
        delete_transient( $t );
    }

    // Old cron events would fire into the void (nothing is hooked to them any more).
    foreach ( array( 'aba_generate_post_event', 'aba_check_job_event', 'aba_digest_event', 'aba_catalog_sync' ) as $hook ) {
        wp_clear_scheduled_hook( $hook );
    }

    // Titles table (the coverage map that stops the writer from repeating topics): create the new
    // table, copy the rows across, and drop the old one only after a successful copy, so no row is
    // ever lost even if the copy fails. Both names are trusted {$wpdb->prefix} literals.
    $old_table = esc_sql( $wpdb->prefix . 'aba_published_titles' );
    $new_table = esc_sql( $wpdb->prefix . 'blogpal_published_titles' );
    if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old_table ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time existence check of the plugin's own legacy table during the 2.4.0 migration.
        blogpal_install_table();
        $copied = $wpdb->query( "INSERT INTO `{$new_table}` (post_title, primary_keyword, focus_type, post_id, created_at) SELECT post_title, primary_keyword, focus_type, post_id, created_at FROM `{$old_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time copy between the plugin's own tables; names are escaped prefix literals.
        if ( false !== $copied ) {
            $wpdb->query( "DROP TABLE IF EXISTS `{$old_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching -- drop the legacy table only after its rows were copied.
        }
    }

    // Post meta written by earlier versions (schema for the JSON-LD output, job links, image flags).
    foreach ( array( 'schema', 'job_id', 'image_missing', 'featured_image_prompt', 'image_alt_suggestions', 'internal_link_suggestions' ) as $suffix ) {
        $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_key = %s WHERE meta_key = %s", '_blogpal_' . $suffix, '_aba_' . $suffix ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time bulk key rename of this plugin's own meta.
    }
    wp_cache_flush();
}

/** Creates (or updates) the published-titles table. Safe to call on every version change. */
function blogpal_install_table() {
    global $wpdb;
    $table   = $wpdb->prefix . 'blogpal_published_titles';
    $charset = $wpdb->get_charset_collate();
    // dbDelta() format: no IF NOT EXISTS, and two spaces after PRIMARY KEY.
    $sql = "CREATE TABLE $table (
        id mediumint(9) NOT NULL AUTO_INCREMENT,
        post_title varchar(500) NOT NULL,
        primary_keyword varchar(255),
        focus_type varchar(50),
        post_id bigint(20),
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (id)
    ) $charset;";
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta( $sql );
}

/** Schedules the plugin's recurring events if they are not scheduled yet. */
function blogpal_schedule_events() {
    if ( ! wp_next_scheduled( 'blogpal_generate_post_event' ) ) {
        wp_schedule_event( time(), 'hourly', 'blogpal_generate_post_event' );
    }
    if ( ! wp_next_scheduled( 'blogpal_check_job_event' ) ) {
        wp_schedule_event( time(), 'blogpal_every_minute', 'blogpal_check_job_event' );
    }
}

// WP Cron: check pending background job every minute
add_action( 'blogpal_check_job_event', 'blogpal_check_pending_job' );
function blogpal_check_pending_job() {
    $gen = new BlogPal_Generator();
    $gen->check_pending_job();
    $gen->pull_and_publish();
}

// Register one-minute interval
add_filter( 'cron_schedules', 'blogpal_add_cron_intervals' );
function blogpal_add_cron_intervals( $schedules ) {
    $schedules['blogpal_every_minute'] = array(
        'interval' => 60,
        'display'  => __( 'Every Minute (BlogPal AI)', 'blogpal-ai' ),
    );
    return $schedules;
}

register_activation_hook( __FILE__, 'blogpal_activate' );
function blogpal_activate() {
    blogpal_migrate_legacy_prefix();

    // Send the user to the connect screen on the next admin load after activation.
    update_option( 'blogpal_activation_redirect', 1 );
    if ( ! get_option( 'blogpal_settings' ) ) {
        update_option( 'blogpal_settings', array(
            'license_key'        => '',
            'company_name'       => '',
            'target_audience'    => '',
            'target_location'    => '',
            'business_services'  => '',
            'article_instructions' => '',
            'brand_tone'         => '',
            'default_cta'        => '',
            'competitor_keywords'=> '',
            'internal_pages'     => '',
            'post_category'      => 0,
            'post_status'        => 'draft',
            'focus_rotation'     => array( 'local', 'service', 'comparison', 'cost', 'faq' ),
            'generate_featured_prompt' => true,
            'schedule_days'      => array( 'monday' ),
            'schedule_time'      => '09:00',
            'enabled'            => false,
        ) );
    }

    blogpal_schedule_events();
    blogpal_install_table();
}

register_deactivation_hook( __FILE__, 'blogpal_deactivate' );
function blogpal_deactivate() {
    wp_clear_scheduled_hook( 'blogpal_generate_post_event' );
    wp_clear_scheduled_hook( 'blogpal_check_job_event' );
    wp_clear_scheduled_hook( 'blogpal_catalog_sync' );
}
