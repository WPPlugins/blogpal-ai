<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Handles communication with your licensing backend.
 * Validates the license key and reports the plan + remaining quota.
 */
class BlogPal_License {

    public static function validate( $force = false ) {
        $settings    = get_option( 'blogpal_settings' );
        $license_key = isset( $settings['license_key'] ) ? trim( $settings['license_key'] ) : '';

        if ( empty( $license_key ) ) {
            return array( 'valid' => false, 'message' => 'No license key entered.' );
        }

        // Cache validation for 6 hours to avoid hammering the server
        $cached = get_transient( 'blogpal_license_status' );
        if ( $cached && ! $force ) {
            return $cached;
        }

        $response = wp_remote_post( BLOGPAL_LICENSE_ENDPOINT, array(
            'timeout' => 20,
            'headers' => array( 'Content-Type' => 'application/json' ),
            'body'    => wp_json_encode( array(
                'license_key' => $license_key,
                'site_url'    => get_site_url(),
            ) ),
        ) );

        if ( is_wp_error( $response ) ) {
            return array( 'valid' => false, 'message' => 'Could not reach license server.' );
        }

        $body = json_decode( wp_remote_retrieve_body( $response ), true );

        // Web-side disconnect self-correction. The connector is pull-only (no push channel), so when a
        // user disconnects this site from their blogpal.ai account the backend deletes the binding but
        // leaves the (free) license active. It reports connected=false here; if we still believe we are
        // account-connected, reset back to the Connect screen. Only an explicit false triggers this (a
        // null/absent value from an older backend or a transient error is ignored), and it only fires when
        // blogpal_account_connected is set, so legacy license-key-paste installs are never affected.
        if ( is_array( $body ) && array_key_exists( 'connected', $body ) && $body['connected'] === false && get_option( 'blogpal_account_connected' ) ) {
            $settings['license_key'] = '';
            update_option( 'blogpal_settings', $settings );
            delete_option( 'blogpal_account_connected' );
            update_option( 'blogpal_disconnected', 1 ); // mark this as a deliberate unbind
            delete_transient( 'blogpal_license_status' );
            return array( 'valid' => false, 'message' => 'This site was disconnected from BlogPal. Reconnect to continue.' );
        }

        // Persist the per-site release secret the backend hands us so Disconnect can prove site ownership.
        // Never rendered anywhere; only sent back on release. Written only when it changes.
        if ( ! empty( $body['release_secret'] ) && ( ( $settings['release_secret'] ?? '' ) !== $body['release_secret'] ) ) {
            $settings['release_secret'] = sanitize_text_field( $body['release_secret'] );
            update_option( 'blogpal_settings', $settings );
        }

        $status = array(
            'valid'          => ! empty( $body['valid'] ),
            // The real backend status (active / past_due / cancelled / ...) carried
            // through the cache so the UI can show the correct billing message.
            'status'         => $body['status'] ?? ( ! empty( $body['valid'] ) ? 'active' : '' ),
            'plan'           => $body['plan'] ?? 'free',
            'monthly_limit'  => $body['monthly_limit'] ?? 1,
            'used_this_month'=> $body['used_this_month'] ?? 0,
            // When true, this site is managed from the web account: the BACKEND
            // schedules + generates, and the plugin only publishes. The plugin's own
            // autopilot stands down (BlogPal_Scheduler) so the two never both generate.
            'backend_managed'=> ! empty( $body['backend_managed'] ),
            'message'        => $body['message'] ?? '',
        );

        // Cache a valid plan for 6h, but a non-valid state only briefly so a customer
        // who updates a failed card (or upgrades) sees it reflected within minutes.
        $ttl = ! empty( $body['valid'] ) ? 6 * HOUR_IN_SECONDS : 15 * MINUTE_IN_SECONDS;
        set_transient( 'blogpal_license_status', $status, $ttl );
        return $status;
    }

    public static function can_generate() {
        $status = self::validate();
        if ( empty( $status['valid'] ) ) {
            return false;
        }
        return $status['used_this_month'] < $status['monthly_limit'];
    }
}
