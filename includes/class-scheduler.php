<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class BlogPal_Scheduler {

    public function init() {
        add_action( 'blogpal_generate_post_event', array( $this, 'maybe_generate' ) );
    }

    public function maybe_generate() {
        $settings = get_option( 'blogpal_settings' );

        if ( empty( $settings['enabled'] ) || empty( $settings['license_key'] ) ) {
            return;
        }

        // NOTE: the backend-managed stand-down is enforced FRESH right before we would
        // generate (the BlogPal_License::validate( true ) check further down), NOT here off the
        // cached license status. A cached check here would lag up to the cache lifetime, so a
        // site just switched back to self-managed could stall for hours before its own
        // autopilot resumed. The fresh check makes BOTH directions take effect immediately,
        // and it only runs on the rare tick that is actually about to generate.

        $schedule_days = $settings['schedule_days'] ?? array( 'monday' );
        $current_day   = strtolower( current_time( 'l' ) );

        if ( ! in_array( $current_day, $schedule_days ) ) {
            return;
        }

        // Run at most once per scheduled day. Checked FIRST so a single run per day
        // is guaranteed regardless of how often (or erratically) WP-Cron fires.
        $last_run = get_option( 'blogpal_last_run' );
        if ( $last_run && gmdate( 'Y-m-d', $last_run ) === current_time( 'Y-m-d' ) ) {
            return;
        }

        // CATCH-UP, not a tight window: WP-Cron is request-gated, so on a low-traffic
        // blog the tick rarely lands exactly at the chosen time. Fire on ANY tick at or
        // after the effective time (skip only if we are still earlier in the day), so a
        // late cron still delivers the day's article instead of silently skipping it.
        //
        // Per-site JITTER: many sites share a default time (09:00), and if 1000 autopilot
        // sites all fire on the same minute they converge on the one shared backend worker.
        // A stable random 0-59 minute offset per site smears the burst across the hour
        // after the chosen time (still "around 9am"), without ever crossing midnight.
        $schedule_time = $settings['schedule_time'] ?? '09:00';
        $jitter = (int) get_option( 'blogpal_autopilot_jitter', -1 );
        if ( $jitter < 0 || $jitter > 59 ) {
            $jitter = wp_rand( 0, 59 );
            update_option( 'blogpal_autopilot_jitter', $jitter );
        }
        $parts     = array_pad( explode( ':', $schedule_time ), 2, 0 );
        $sched_min = ( (int) $parts[0] ) * 60 + (int) $parts[1];
        $eff_min   = min( $sched_min + $jitter, 23 * 60 + 59 );
        $now_min   = (int) current_time( 'G' ) * 60 + (int) current_time( 'i' );
        if ( $now_min < $eff_min ) {
            return;
        }

        // Do not queue a second job while one is still in flight for this site.
        if ( get_option( 'blogpal_pending_job' ) ) {
            return;
        }

        // We are now seriously about to generate (right day, past the chosen time, none in
        // flight). Re-check backend_managed FRESH here (forcing past the up-to-6h license
        // cache) so a site the owner JUST switched to "run automatically" from the web
        // account stands down immediately, instead of double-generating alongside the backend
        // scheduler for as long as the cached license status is stale. The cached early-out
        // at the top of this method still handles the steady-state managed case cheaply.
        $fresh = BlogPal_License::validate( true );
        if ( ! empty( $fresh['backend_managed'] ) ) {
            return;
        }

        // A queued-then-FAILED job must NOT burn the scheduled day: blogpal_last_run is set
        // only on a CONFIRMED publish (BlogPal_Generator::check_pending_job), never here on
        // queue, so a later tick retries the same day. Cap retries at a few per day so a
        // persistently failing setup cannot loop hourly and waste generation cost.
        $today    = current_time( 'Y-m-d' );
        $attempts = get_option( 'blogpal_autopilot_attempts', array( 'date' => '', 'n' => 0 ) );
        if ( ! is_array( $attempts ) || ( $attempts['date'] ?? '' ) !== $today ) {
            $attempts = array( 'date' => $today, 'n' => 0 );
        }
        if ( (int) $attempts['n'] >= 3 ) {
            return;
        }

        // Quota check via license server
        if ( ! BlogPal_License::can_generate() ) {
            ( new BlogPal_Generator() )->log( 'Monthly article limit reached or license invalid. Skipping.' );
            return;
        }

        $attempts['n'] = (int) $attempts['n'] + 1;
        update_option( 'blogpal_autopilot_attempts', $attempts );

        // No blogpal_last_run here on purpose: it is set on the confirmed publish, so an
        // async pipeline failure never silently skips the whole scheduled day.
        ( new BlogPal_Generator() )->generate_and_post();
    }
}
