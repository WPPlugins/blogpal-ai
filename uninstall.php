<?php
/**
 * Uninstall cleanup for BlogPal AI.
 *
 * Runs only when a user deletes the plugin from the WordPress admin.
 * Removes the plugin's options, transients, user meta, post meta, cron events
 * and custom table so nothing is left orphaned in the database. Covers both
 * the current 'blogpal_' names and the pre-2.4.0 'aba_' names, so a site that
 * never ran the migration is cleaned up too.
 *
 * @package BlogPal_AI
 */

// Exit if this file is accessed directly (i.e. not during a real uninstall).
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$blogpal_prefixes = array( 'blogpal_', 'aba_' );

// Drop the plugin's custom table(s). The names are built from the trusted $wpdb->prefix plus a
// fixed literal (never request input), and DROP TABLE cannot be parameterized.
foreach ( $blogpal_prefixes as $blogpal_prefix ) {
	$blogpal_table = esc_sql( $wpdb->prefix . $blogpal_prefix . 'published_titles' );
	$wpdb->query( "DROP TABLE IF EXISTS `{$blogpal_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
}

// Every option the plugin (or an earlier version of it) can create.
$blogpal_option_suffixes = array(
	'settings',                 // includes the stored license key + connection secret
	'onboarding',
	'version',
	'account_connected',
	'disconnected',
	'activation_redirect',
	'logs',
	'pending_job',
	'pulled_published',
	'autopilot_attempts',
	'autopilot_jitter',
	'catalog_last_sync',
	'competitor_intel',
	'connect_state',
	'digest_last_sent',
	'digest_token',
	'focus_index',
	'job_claim',
	'last_business_autofill',
	'last_competitor_analysis',
	'last_run',
	'last_strategy_run',
	'whats_working_summary',
	'pull_lock',
);
foreach ( $blogpal_prefixes as $blogpal_prefix ) {
	foreach ( $blogpal_option_suffixes as $blogpal_suffix ) {
		delete_option( $blogpal_prefix . $blogpal_suffix );
	}
}

// Transients.
$blogpal_transient_suffixes = array(
	'license_status',
	'catalog_kick',
	'competitor_notice',
	'connect_notice',
	'first_pending',       // retry flag for a first article that did not land during connect
	'free_register_tried', // legacy, from the retired keyless free path
	'update_info',         // legacy, from the retired self-updater
);
foreach ( $blogpal_prefixes as $blogpal_prefix ) {
	foreach ( $blogpal_transient_suffixes as $blogpal_suffix ) {
		delete_transient( $blogpal_prefix . $blogpal_suffix );
	}
}

// Scheduled events.
foreach ( $blogpal_prefixes as $blogpal_prefix ) {
	foreach ( array( 'generate_post_event', 'check_job_event', 'digest_event', 'catalog_sync' ) as $blogpal_hook ) {
		wp_clear_scheduled_hook( $blogpal_prefix . $blogpal_hook );
	}
}

// Per-user notice dismissals.
delete_metadata( 'user', 0, 'blogpal_connect_notice_dismissed', '', true );

// Helper meta the plugin stored on the posts it created. The posts themselves, their featured
// images, and the SEO-plugin fields (Yoast, Rank Math, SEOPress, AIOSEO) are the site's content and
// are left untouched.
foreach ( array( 'schema', 'job_id', 'image_missing', 'featured_image_prompt', 'image_alt_suggestions', 'internal_link_suggestions' ) as $blogpal_suffix ) {
	delete_post_meta_by_key( '_blogpal_' . $blogpal_suffix );
	delete_post_meta_by_key( '_aba_' . $blogpal_suffix );
}
