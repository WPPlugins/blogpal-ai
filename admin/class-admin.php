<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class BlogPal_Admin {

    public function init() {
        add_action( 'admin_menu', array( $this, 'add_menu' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
        add_action( 'admin_post_blogpal_save_license', array( $this, 'save_license' ) );
        add_action( 'admin_post_blogpal_disconnect', array( $this, 'disconnect_site' ) );
        add_action( 'admin_post_blogpal_dismiss_notice', array( $this, 'dismiss_connect_notice' ) );
        add_action( 'admin_init', array( $this, 'handle_connect_callback' ) );
        add_action( 'admin_notices', array( $this, 'image_missing_notice' ) );
        add_action( 'admin_notices', array( $this, 'cron_health_notice' ) );
        add_action( 'admin_notices', array( $this, 'connect_nag' ) );
    }

    const NAG_DISMISSED_META = 'blogpal_connect_notice_dismissed';

    /**
     * True when the one-time "connect your site" notice should render for the current user on the
     * current screen: not yet connected, not already dismissed by this user, and only on the two
     * screens where a just-activated plugin is looked for (Dashboard and the Plugins list). The
     * plugin's own screen has the same call to action, so it never shows there.
     */
    private function should_show_connect_notice() {
        if ( ! current_user_can( 'manage_options' ) ) return false;
        if ( get_option( 'blogpal_account_connected' ) ) return false;
        if ( get_user_meta( get_current_user_id(), self::NAG_DISMISSED_META, true ) ) return false;
        $screen = get_current_screen();
        return $screen && in_array( $screen->id, array( 'dashboard', 'plugins' ), true );
    }

    /**
     * One dismissible prompt, shown only on the Dashboard and Plugins screens until the site is linked
     * to a BlogPal account (or the user dismisses it). It carries the data-disclosure text so the user
     * sees what the connector sends to the BlogPal service before they connect.
     */
    public function connect_nag() {
        if ( ! $this->should_show_connect_notice() ) return;
        $url     = admin_url( 'admin.php?page=blogpal-ai' );
        $dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=blogpal_dismiss_notice' ), 'blogpal_dismiss_notice' );
        echo '<div class="notice notice-info is-dismissible blogpal-connect-notice" data-dismiss-url="' . esc_url( $dismiss ) . '" style="padding:12px 16px">'
            . '<div style="display:flex;align-items:center;gap:14px">'
            . '<p style="margin:0;flex:1">' . esc_html__( 'BlogPal AI is installed. Connect this site to your BlogPal account to start publishing.', 'blogpal-ai' ) . '</p>'
            . '<a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html__( 'Connect now', 'blogpal-ai' ) . '</a>'
            . '<a href="' . esc_url( $dismiss ) . '" style="font-size:12px">' . esc_html__( 'Dismiss', 'blogpal-ai' ) . '</a>'
            . '</div>'
            . '<p style="margin:8px 0 0;font-size:12px;color:#646970">'
            . esc_html( $this->disclosure_text() )
            . ' <a href="https://blogpal.ai/terms" target="_blank" rel="noopener">' . esc_html__( 'Terms', 'blogpal-ai' ) . '</a>'
            . ' &middot; <a href="https://blogpal.ai/privacy" target="_blank" rel="noopener">' . esc_html__( 'Privacy Policy', 'blogpal-ai' ) . '</a>'
            . '</p>'
            . '</div>';
    }

    /** The one data-disclosure sentence shown wherever the user can start a connection. Matches readme.txt. */
    private function disclosure_text() {
        return __( 'BlogPal AI connects to the BlogPal service (blogpal.ai) to write and publish your articles. It sends your site address, license key, article titles, and (if you use WooCommerce) your product catalog. A free or paid account is required.', 'blogpal-ai' );
    }

    /** admin-post handler: remembers the dismissal per user, then returns to where the user was. */
    public function dismiss_connect_notice() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'Unauthorized', 'blogpal-ai' ) );
        check_admin_referer( 'blogpal_dismiss_notice' );
        update_user_meta( get_current_user_id(), self::NAG_DISMISSED_META, 1 );
        wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
        exit;
    }

    /**
     * When autopilot is ON but WordPress's request-gated cron looks disabled or
     * stalled (common on low-traffic sites), say so honestly instead of letting the
     * dashboard promise a next-run time the scheduler cannot actually deliver.
     */
    public function cron_health_notice() {
        $screen = get_current_screen();
        if ( ! $screen || false === strpos( $screen->id, 'blogpal-ai' ) ) return;
        $s = get_option( 'blogpal_settings', array() );
        if ( empty( $s['enabled'] ) ) return; // only relevant when autopilot is on

        $disabled = ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON );
        $next     = wp_next_scheduled( 'blogpal_generate_post_event' );
        $overdue  = ( $next && $next < ( time() - 2 * HOUR_IN_SECONDS ) );
        if ( ! $disabled && ! $overdue ) return;

        echo '<div class="notice notice-warning"><p><strong>BlogPal AI:</strong> ';
        echo esc_html__( "Autopilot is on, but WordPress's built-in scheduler does not appear to be running reliably on this site (common on low-traffic sites). Articles may publish late or not at all until a visitor or a real server cron triggers it.", 'blogpal-ai' );
        echo ' ' . esc_html__( 'If that happens, ask your host to enable a real WordPress cron.', 'blogpal-ai' );
        echo '</p></div>';
    }

    /**
     * M3: on BlogPal pages, warn when recent posts were published without a featured
     * image (image generation was busy). Self-clears the flag once an image exists.
     */
    public function image_missing_notice() {
        $screen = get_current_screen();
        if ( ! $screen || false === strpos( $screen->id, 'blogpal-ai' ) ) return;

        $q = new WP_Query( array(
            'post_type'      => 'post',
            'post_status'    => array( 'publish', 'future', 'draft', 'pending' ),
            'meta_key'       => '_blogpal_image_missing', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded (20 ids, no_found_rows) lookup of the plugin's own flag, admin screen only.
            'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            'posts_per_page' => 20,
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ) );

        $missing = array();
        foreach ( $q->posts as $pid ) {
            if ( has_post_thumbnail( $pid ) ) {
                delete_post_meta( $pid, '_blogpal_image_missing' ); // user added one; clear it
            } else {
                $missing[] = $pid;
            }
        }
        if ( empty( $missing ) ) return;

        $links = array();
        foreach ( array_slice( $missing, 0, 5 ) as $pid ) {
            $links[] = '<a href="' . esc_url( (string) get_edit_post_link( $pid ) ) . '">' . esc_html( get_the_title( $pid ) ) . '</a>';
        }

        echo '<div class="notice notice-warning is-dismissible"><p><strong>BlogPal AI:</strong> ';
        echo esc_html( sprintf(
            /* translators: %d: number of articles missing a featured image */
            _n(
                '%d recent article was published without a featured image (image generation was busy).',
                '%d recent articles were published without a featured image (image generation was busy).',
                count( $missing ),
                'blogpal-ai'
            ),
            count( $missing )
        ) );
        echo ' ' . esc_html__( 'Add one by editing:', 'blogpal-ai' ) . ' ';
        echo wp_kses_post( implode( ', ', $links ) );
        echo '</p></div>';
    }

    // -------------------------------------------------------------------------
    // CONNECT TO BLOGPAL (one-click account link, OAuth-style handshake)
    // -------------------------------------------------------------------------

    /**
     * URL that opens the BlogPal "authorize this site" page. Sends the site URL,
     * a callback back to this admin page, and a one-time state nonce (stored as a
     * durable option) that we verify when the browser returns.
     */
    private function connect_url() {
        // Reuse an unexpired state while a handshake may be in progress: rendering this page again (a
        // reload, a second tab, the admin notice) used to mint a NEW nonce, so the callback from the
        // click a moment earlier no longer matched and the user saw "I could not verify that connection".
        $stored = get_option( 'blogpal_connect_state' );
        if ( is_array( $stored ) && ! empty( $stored['nonce'] ) && ! empty( $stored['exp'] ) && (int) $stored['exp'] > time() ) {
            $state = (string) $stored['nonce'];   // an in-flight handshake keeps matching
        } else {
            $state = wp_generate_password( 24, false );
        }
        // Stored as a durable OPTION (not a transient) with an explicit expiry, so an object cache like LiteSpeed
        // cannot evict the nonce mid-connect. Rewritten on every render so the link always has a full 15 minutes.
        update_option( 'blogpal_connect_state', array( 'nonce' => $state, 'exp' => time() + 15 * MINUTE_IN_SECONDS ), false );
        $args = array(
            'site'     => get_site_url(),
            'callback' => admin_url( 'admin.php?page=blogpal-ai&blogpal_connect=callback' ),
            'state'    => $state,
        );
        return BLOGPAL_CONNECT_PAGE . '?' . http_build_query( $args );
    }

    /**
     * Catches the redirect back from BlogPal after the user authorizes the site:
     * verifies the state nonce, exchanges the one-time token for the license key,
     * stores it, and leaves a result notice. Hooked on admin_init.
     */
    public function handle_connect_callback() {
        if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) return;
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- cross-site redirect from blogpal.ai; it cannot carry a WordPress nonce. The single-use state value stored in connect_url() and checked with hash_equals() below plays that role.
        if ( ! isset( $_GET['blogpal_connect'] ) || 'callback' !== sanitize_key( wp_unslash( $_GET['blogpal_connect'] ) ) ) return;
        if ( ! isset( $_GET['token'], $_GET['state'] ) ) return;

        $token    = sanitize_text_field( wp_unslash( $_GET['token'] ) );
        $state    = sanitize_text_field( wp_unslash( $_GET['state'] ) );
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $stored   = get_option( 'blogpal_connect_state' );
        $expected = ( is_array( $stored ) && ! empty( $stored['exp'] ) && $stored['exp'] > time() ) ? ( isset( $stored['nonce'] ) ? $stored['nonce'] : '' ) : '';
        $redirect = admin_url( 'admin.php?page=blogpal-ai' );

        // Verify the state nonce BEFORE consuming it. Deleting the option only on a
        // successful match means a forged callback carrying a wrong state cannot burn a
        // legitimate in-progress connection (griefing); a genuine failed attempt just
        // leaves the pending state to be retried or to expire on its own.
        if ( ! $expected || ! hash_equals( (string) $expected, $state ) ) {
            set_transient( 'blogpal_connect_notice', array( 'ok' => false, 'msg' => __( 'I could not verify that connection. Please try connecting again.', 'blogpal-ai' ) ), 60 );
            wp_safe_redirect( $redirect ); exit;
        }

        // Matched: consume the nonce now so it is strictly single use.
        delete_option( 'blogpal_connect_state' );

        $resp = wp_remote_post( BLOGPAL_CONNECT_EXCHANGE, array(
            'timeout' => 20,
            'headers' => array( 'Content-Type' => 'application/json' ),
            'body'    => wp_json_encode( array( 'token' => $token, 'site_url' => get_site_url() ) ),
        ) );

        if ( is_wp_error( $resp ) ) {
            set_transient( 'blogpal_connect_notice', array( 'ok' => false, 'msg' => __( 'I could not reach BlogPal to finish connecting. Please try again.', 'blogpal-ai' ) ), 60 );
            wp_safe_redirect( $redirect ); exit;
        }

        $body = json_decode( wp_remote_retrieve_body( $resp ), true );
        if ( ! empty( $body['ok'] ) && ! empty( $body['license_key'] ) ) {
            $settings = get_option( 'blogpal_settings', array() );
            $settings['license_key'] = sanitize_text_field( $body['license_key'] );
            // Per-site release secret (never rendered): lets Disconnect prove this site owns the binding.
            if ( ! empty( $body['release_secret'] ) ) {
                $settings['release_secret'] = sanitize_text_field( $body['release_secret'] );
            }
            // The account this site now belongs to, shown on the screen as "Connected as ...".
            $settings['account_email'] = ! empty( $body['email'] ) ? sanitize_email( $body['email'] ) : '';
            update_option( 'blogpal_settings', $settings );
            delete_option( 'blogpal_disconnected' ); // reconnected
            update_option( 'blogpal_account_connected', 1 ); // drives the connect nag + connect-page state
            delete_transient( 'blogpal_license_status' );
            if ( class_exists( 'BlogPal_Catalog' ) ) BlogPal_Catalog::schedule_soon();
            // A first article written in the account BEFORE the plugin was connected lands here now, as a
            // draft, instead of waiting for the next cron tick (which low-traffic sites may not run soon).
            $landed = false;
            if ( ! empty( $body['pending'] ) && class_exists( 'BlogPal_Generator' ) ) {
                $before = get_option( 'blogpal_pulled_published', array() );
                $before = is_array( $before ) ? count( $before ) : 0;
                try { ( new BlogPal_Generator() )->pull_and_publish(); } catch ( \Throwable $e ) { $landed = false; }
                $after  = get_option( 'blogpal_pulled_published', array() );
                $landed = is_array( $after ) && count( $after ) > $before;
            }
            $msg = $settings['account_email']
                /* translators: %s: the email address of the BlogPal account this site is now linked to. */
                ? sprintf( __( 'Connected as %s. This site is now linked to your BlogPal account.', 'blogpal-ai' ), $settings['account_email'] )
                : __( 'Connected. This site is now linked to your BlogPal account.', 'blogpal-ai' );
            if ( $landed ) {
                $msg .= ' ' . __( 'Your first article is saved here as a draft for you to review.', 'blogpal-ai' );
            } elseif ( ! empty( $body['pending'] ) ) {
                $msg .= ' ' . __( 'Your first article is ready and will be saved here as a draft shortly. If it is not under Posts in a few minutes, reload this page.', 'blogpal-ai' );
                set_transient( 'blogpal_first_pending', 1, 30 * MINUTE_IN_SECONDS );   // render_connect_page retries the pull on each load
            }
            // Stay on THIS screen so the result is actually seen (the old redirect to blogpal.ai skipped it).
            set_transient( 'blogpal_connect_notice', array( 'ok' => true, 'msg' => $msg, 'landed' => $landed ), 60 );
            wp_safe_redirect( $redirect ); exit;
        } else {
            $msg = ! empty( $body['message'] ) ? sanitize_text_field( $body['message'] ) : __( 'That connection did not go through. Please try again.', 'blogpal-ai' );
            set_transient( 'blogpal_connect_notice', array( 'ok' => false, 'msg' => $msg ), 60 );
        }
        wp_safe_redirect( $redirect ); exit;
    }

    /**
     * The left-menu icon: the BlogPal owl as a single-color SVG data URI. WordPress shows menu icons
     * in the admin menu grey and keeps this crisp at any zoom; the old PNG was a faint, mostly
     * transparent image that WordPress could not recolor, so it was invisible on the dark menu.
     */
    private function menu_icon() {
        return 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCA0NjIuNCAzNjIuMyI+PHBhdGggZmlsbD0iI2E3YWFhZCIgZD0iTTQyMy42LDI4My43Yy0xMCwzMi0zMSw1My41LTYyLjEsNjUuNC0xNC45LDUuNy0zMC4xLDguNS00Ni4yLDEwLjEtMjYuMSwyLjYtNTEuNiwzLjItNzgsMy4yLTI1LjEsMC00OS40LS44LTc0LjItMy41LTUyLjgtNS43LTk0LjEtMjguNS0xMDkuNC04MS44LDExLTkuOSwxNC43LTI0LjEsMTcuOC0zOC40LDQuMS0yMy40LDQuMi00Ny4xLDAtNzAuNS0yLjEtOS40LTQuNS0xOC4xLTkuMi0yNi4yLTMuMS01LjYtNy0xMC4zLTEzLjEtMTMsMi44LTE0LjgsOC45LTI4LjEsMTkuMy0zOS4xLTEuMy0yMi42LTIuNy00NS44LjktNjgsMi4xLTEyLjIsNy44LTI0LDIwLjQtMjEuMyw0LjIuOSw3LjksMywxMS42LDUuMiwxMi45LDcuNiwyNS41LDE0LjksMzkuMiwyMS4yLDE0LjQsNi42LDI4LjksMTAuMSw0NS4xLDkuMiwzNi4zLTIuMSw3Mi0yLjEsMTA4LjQtLjUsOS43LjQsMTguNS0uOCwyNy41LTMuOSwxMS44LTQsMjIuNC05LjQsMzMuMi0xNS41bDI1LjEtMTQuMWM4LjItNC42LDE3LjQtMS4xLDIxLjIsNy40LDMuMyw3LjMsNC42LDE1LDUuMywyMy4yLDEuNiwxOS4xLjcsMzcuOS0uNCw1Ny4yLDE3LjIsMTcuNCwyMC45LDQwLjMsMjQuNSw2NCw0LjQsMzkuMSw0LjYsOTIuNi03LDEyOS45aDBaTTMwNC4zLDMwNC42bDMyLTMuOCwxNC4xLTQuMmM5LjktMy43LDE2LjktMTEsMjAuNS0yMSwzLjgtMTAuMyw1LjctMjAuOSw2LjUtMzIuMSwxLjgtMjMuNCwxLjgtNDYuNiwwLTcwLS45LTExLjQtMi43LTIyLjItNi41LTMyLjctMy41LTkuNy0xMC0xNi45LTE5LjUtMjAuNi03LjYtMy0xNS4zLTQuNi0yMy42LTUuNi0xOS40LTIuNC0zOC40LTMuMi01OC0zLjJoLTUyLjNjLTE2LjYsMC0zMi42LjgtNDksMi43LTguMywxLTE2LjEsMi41LTIzLjksNS4yLTEwLjQsMy42LTE3LjgsMTEtMjEuNSwyMS40cy01LjYsMjEuNC02LjQsMzIuOWMtMS43LDI0LTEuOCw0Ny43LDAsNzEuNy44LDEwLjQsMi44LDIwLjIsNi4yLDI5LjgsMy42LDEwLjIsMTAuOCwxNy41LDIwLjcsMjEuNSw3LjQsMi45LDE0LjcsNSwyMi43LDUuOGwyMS42LDIuMmMzOC43LDIuMSw3NywyLDExNi4xLDBoMFogTTUzLjMsMjY0LjhjLTcuNywxMS0yMyw4LjEtMzMtMS41LTYuNy02LjQtMTEuMy0xNC42LTE0LjMtMjMuNi03LjUtMjEuOS03LjktNDUuNS0xLjUtNjcuNyw0LjgtMTYuNiwxNS41LTM0LjYsMzMuMi0zNi40LDYuNy0uNywxMi40LDEuOSwxNi4xLDcuNiwxNiwyMy45LDE1LjgsNjguNSw5LjgsOTYuOC0xLjksOS4yLTUuMiwxNy41LTEwLjMsMjQuOGgwWk0zNi4zLDIzMS41YzUuNC0xOC41LDUuNi0zOC4xLS4yLTU2LjQtMS41LTQuOC0zLjktOS03LjQtMTIuMi0zLjYtMy4zLTguNy0zLjEtMTIsLjMtMy41LDMuNy01LjcsOC4xLTcuMiwxMy4yLTQuOSwxNy01LjEsMzUuMi0uOCw1Mi40LDIuMSw4LjMsNi45LDE4LjYsMTQuNCwxOC4yLDYuMy0uMywxMS4yLTguNSwxMy4yLTE1LjVoMFogTTQ2MC42LDE4Mi42YzQuMSwyMi40LDEuMSw0OC43LTExLjEsNjgtMy40LDUuNC03LjUsMTAuMy0xMy43LDEzLjQsNi4zLTQxLjksNS4zLTgxLjEtLjctMTIyLjgsMTQsNi45LDIyLjgsMjYuNywyNS41LDQxLjRoMFogTTI2LjQsMTc1LjNjMTIuMSwxNS4yLDcsNjAuMS00LjQsNTktNS40LS41LTguMi05LjgtOS41LTE2LjctMS45LTEwLjUtMS41LTIxLjEuOC0zMS40LDEuMi01LjUsNC43LTEyLjUsOC43LTEyLjgsMS40LDAsMy40LjUsNC41LDEuOWgwWiBNMzIxLjEsMjIxLjVjLTMsNi42LTkuMSwxMC44LTE1LjEsMTEuNi03LjIuOS0xMy45LTEuOS0xOC4yLTcuOC02LjItOC41LTYuMy0yMC40LS43LTI5LjIsMy44LTYsMTAuMi05LjMsMTYuOS05LDYuNS4yLDEyLjYsNCwxNi4xLDEwLDQuMiw3LjMsNC42LDE2LjUuOSwyNC40aDBaIE0yMDYuNywyMjUuOGMtMy44LDUtOS4yLDcuNC0xNC42LDcuNS01LjguMS0xMS40LTIuMy0xNS4zLTcuMS02LjktOC40LTcuMy0yMC43LTEuNS0yOS45LDMuNS01LjQsOS4xLTguNywxNS05LjEsNi41LS40LDEyLjUsMi4zLDE2LjYsNy44LDYuNyw4LjgsNi43LDIxLjctLjIsMzAuOGgwWiIvPjwvc3ZnPg==';
    }

    public function add_menu() {
        // The plugin is a THIN CONNECTOR. ALL configuration (articles, schedule, business profile,
        // SEO strategy, competitors, keywords, billing) lives in the blogpal.ai account, for every
        // user. The plugin's only job in wp-admin is connecting this site, so there is ONE page and
        // no config submenus.
        add_menu_page(
            'BlogPal AI',
            'BlogPal AI',
            'manage_options',
            'blogpal-ai',
            array( $this, 'render_connect_page' ),
            $this->menu_icon(),
            30
        );
    }

    // The single plugin screen: connect this site, or (once connected) jump to the account where
    // everything is managed. No configuration here by design.
    public function render_connect_page() {
        // A first article that did not land during the connect (slow host, publish lock busy) is retried on each
        // load of this screen while the flag stands, so nobody depends on WP-Cron to see it.
        if ( get_transient( 'blogpal_first_pending' ) && get_option( 'blogpal_account_connected' ) && class_exists( 'BlogPal_Generator' ) ) {
            $before = get_option( 'blogpal_pulled_published', array() );
            $before = is_array( $before ) ? count( $before ) : 0;
            try { ( new BlogPal_Generator() )->pull_and_publish(); } catch ( \Throwable $e ) { $before = -1; }
            $after = get_option( 'blogpal_pulled_published', array() );
            if ( $before >= 0 && is_array( $after ) && count( $after ) > $before ) {
                delete_transient( 'blogpal_first_pending' );
                set_transient( 'blogpal_connect_notice', array( 'ok' => true, 'msg' => __( 'Your first article is now saved here as a draft.', 'blogpal-ai' ), 'landed' => true ), 60 );
            }
        }
        $s       = get_option( 'blogpal_settings', array() );
        $key     = isset( $s['license_key'] ) ? $s['license_key'] : '';
        $license = class_exists( 'BlogPal_License' ) ? BlogPal_License::validate() : array();
        // Connected vs Connect keys off whether the site is linked to an ACCOUNT, not merely whether
        // a (possibly keyless free) license validates, so a fresh install always sees the Connect button.
        $connected = (bool) get_option( 'blogpal_account_connected' ) && '' !== trim( (string) $key );
        $account   = isset( $s['account_email'] ) ? (string) $s['account_email'] : '';
        $status  = isset( $license['status'] ) ? $license['status'] : '';
        $past_due  = ( $status === 'past_due' || $status === 'unpaid' );
        $cancelled = ( $status === 'cancelled' || $status === 'canceled' );
        $plan    = ! empty( $license['plan'] ) ? ucfirst( $license['plan'] ) : '';
        $cn = get_transient( 'blogpal_connect_notice' );
        if ( $cn ) { delete_transient( 'blogpal_connect_notice' ); }
        $post_url = admin_url( 'admin-post.php' );
        $logo     = BLOGPAL_URL . 'assets/images/logo_header.png';
        ?>
        <div class="wrap blogpal-connect">
            <h1>BlogPal AI</h1>
            <?php if ( $cn ) : ?>
                <div class="notice <?php echo ! empty( $cn['ok'] ) ? 'notice-success' : 'notice-error'; ?>" style="margin:14px 0;padding:12px 16px"><p style="margin:0"><?php echo esc_html( $cn['msg'] ); ?><?php if ( ! empty( $cn['landed'] ) ) : ?> <a href="<?php echo esc_url( admin_url( 'edit.php?post_status=draft&post_type=post' ) ); ?>"><?php esc_html_e( 'See the draft', 'blogpal-ai' ); ?> &rarr;</a><?php endif; ?></p></div>
            <?php endif; ?>
            <?php if ( $past_due ) : ?>
                <div class="notice notice-error" style="margin:14px 0;padding:12px 16px"><p style="margin:0"><strong><?php esc_html_e( 'Your last payment did not go through, so publishing is paused.', 'blogpal-ai' ); ?></strong> <a href="https://blogpal.ai/account/billing" target="_blank" rel="noopener"><?php esc_html_e( 'Update payment method', 'blogpal-ai' ); ?> &rarr;</a></p></div>
            <?php elseif ( $cancelled ) : ?>
                <div class="notice notice-warning" style="margin:14px 0;padding:12px 16px"><p style="margin:0"><strong><?php esc_html_e( 'Your plan is cancelled, so publishing is paused.', 'blogpal-ai' ); ?></strong> <a href="https://blogpal.ai/account/billing" target="_blank" rel="noopener"><?php esc_html_e( 'Reactivate', 'blogpal-ai' ); ?> &rarr;</a></p></div>
            <?php endif; ?>
            <div class="bpa-card">
                <div class="bpa-accent"></div>
                <div class="bpa-body">
                    <img class="bpa-logo" src="<?php echo esc_url( $logo ); ?>" alt="BlogPal AI">
                    <?php if ( $connected ) : ?>
                        <div class="bpa-badge">&#10003; <?php echo $account ? esc_html( sprintf( /* translators: %s: account email */ __( 'Connected as %s', 'blogpal-ai' ), $account ) ) : esc_html__( 'Connected', 'blogpal-ai' ); ?></div>
                        <div class="bpa-h" style="margin-top:14px"><?php esc_html_e( 'You&rsquo;re all set', 'blogpal-ai' ); ?></div>
                        <p class="bpa-sub"><?php esc_html_e( 'Your articles, schedule, business profile, and everything else live in your BlogPal account. There&rsquo;s nothing to set up here, I just publish what your account tells me to.', 'blogpal-ai' ); ?></p>
                        <a href="<?php echo esc_url( 'https://blogpal.ai/account/open?lk=' . rawurlencode( $key ) ); ?>" class="bpa-btn"><?php esc_html_e( 'Open your BlogPal dashboard', 'blogpal-ai' ); ?> &rarr;</a>
                        <?php if ( $plan ) : ?><p style="font-size:13px;color:#787c82;margin-top:14px"><?php esc_html_e( 'Plan:', 'blogpal-ai' ); ?> <strong><?php echo esc_html( $plan ); ?></strong></p><?php endif; ?>
                        <div class="bpa-div"></div>
                        <p class="bpa-keyl" style="font-weight:600"><?php esc_html_e( 'Connection', 'blogpal-ai' ); ?></p>
                        <form method="post" action="<?php echo esc_url( $post_url ); ?>" style="margin-top:10px">
                            <input type="hidden" name="action" value="blogpal_save_license">
                            <?php wp_nonce_field( 'blogpal_save_license' ); ?>
                            <p class="bpa-keyl"><?php esc_html_e( 'License key', 'blogpal-ai' ); ?></p>
                            <input type="text" name="license_key" value="<?php echo esc_attr( $key ); ?>" class="bpa-in">
                            <p style="margin-top:11px"><button type="submit" class="button bpa-ghost"><?php esc_html_e( 'Update', 'blogpal-ai' ); ?></button></p>
                        </form>
                        <form method="post" action="<?php echo esc_url( $post_url ); ?>" style="margin-top:16px;border-top:1px solid #efeaf9;padding-top:14px" onsubmit="return confirm('<?php echo esc_js( __( 'Disconnect this site from BlogPal? It will stop publishing here until you reconnect. Your articles and your account are not affected.', 'blogpal-ai' ) ); ?>');">
                            <input type="hidden" name="action" value="blogpal_disconnect">
                            <?php wp_nonce_field( 'blogpal_disconnect' ); ?>
                            <p class="bpa-keyl" style="margin-bottom:8px"><?php esc_html_e( 'Move this site to a different account, or stop using BlogPal here.', 'blogpal-ai' ); ?></p>
                            <button type="submit" class="button bpa-danger"><?php esc_html_e( 'Disconnect this site', 'blogpal-ai' ); ?></button>
                        </form>
                    <?php else : ?>
                        <div class="bpa-h"><?php esc_html_e( 'Connect this site to BlogPal', 'blogpal-ai' ); ?></div>
                        <p class="bpa-sub"><?php esc_html_e( 'If you already set up your account at blogpal.ai, your first article is waiting and lands here as a draft the moment you connect. Sign in with the code I email you if asked, then approve this site.', 'blogpal-ai' ); ?></p>
                        <a href="<?php echo esc_url( $this->connect_url() ); ?>" class="bpa-btn"><?php esc_html_e( 'Connect your site', 'blogpal-ai' ); ?> &rarr;</a>
                        <p class="bpa-disc" style="margin-top:12px"><?php esc_html_e( 'New to BlogPal? Start there first: I read your site and write your first SEO article, free, then you come back here and click Connect your site.', 'blogpal-ai' ); ?> <a href="<?php echo esc_url( 'https://blogpal.ai/?site=' . rawurlencode( (string) wp_parse_url( get_site_url(), PHP_URL_HOST ) ) ); ?>"><?php esc_html_e( 'Start free at blogpal.ai', 'blogpal-ai' ); ?> &rarr;</a></p>
                        <p class="bpa-disc"><?php echo esc_html( $this->disclosure_text() ); ?> <a href="https://blogpal.ai/terms" target="_blank" rel="noopener"><?php esc_html_e( 'Terms', 'blogpal-ai' ); ?></a> &middot; <a href="https://blogpal.ai/privacy" target="_blank" rel="noopener"><?php esc_html_e( 'Privacy Policy', 'blogpal-ai' ); ?></a></p>
                        <div class="bpa-div"></div>
                        <form method="post" action="<?php echo esc_url( $post_url ); ?>">
                            <input type="hidden" name="action" value="blogpal_save_license">
                            <?php wp_nonce_field( 'blogpal_save_license' ); ?>
                            <p class="bpa-keyl"><?php esc_html_e( 'Already have a license key? Paste it here:', 'blogpal-ai' ); ?></p>
                            <input type="text" name="license_key" value="<?php echo esc_attr( $key ); ?>" class="bpa-in" placeholder="BPA-...">
                            <p style="margin-top:11px"><button type="submit" class="button bpa-ghost"><?php esc_html_e( 'Save key', 'blogpal-ai' ); ?></button></p>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php
    }

    /** Brand styling for the single plugin screen, injected inline on that page only. */
    private function connect_styles() {
        return '
.blogpal-connect .bpa-card{max-width:600px;background:#fff;border:1px solid #e7defc;border-radius:16px;overflow:hidden;box-shadow:0 10px 34px rgba(30,20,70,.10);margin-top:16px}
.blogpal-connect .bpa-accent{height:5px;background:linear-gradient(90deg,#19A7FF,#6D4AFF 65%,#8B3DFF)}
.blogpal-connect .bpa-body{padding:30px 34px}
.blogpal-connect .bpa-logo{height:34px;width:auto;display:block;margin-bottom:20px}
.blogpal-connect .bpa-h{font-size:23px;font-weight:800;letter-spacing:-.01em;margin:0 0 8px;color:#14142b}
.blogpal-connect .bpa-sub{font-size:14.5px;line-height:1.62;color:#4a4a63;margin:0 0 22px;max-width:470px}
.blogpal-connect .bpa-btn{display:inline-flex;align-items:center;gap:9px;background:linear-gradient(135deg,#19A7FF,#6D4AFF 68%,#8B3DFF);color:#fff;font-weight:700;font-size:15.5px;padding:14px 28px;border-radius:12px;text-decoration:none;box-shadow:0 8px 20px rgba(109,74,255,.30)}
.blogpal-connect .bpa-btn:hover,.blogpal-connect .bpa-btn:focus{color:#fff;box-shadow:0 10px 26px rgba(109,74,255,.42)}
.blogpal-connect .bpa-disc{font-size:12px;line-height:1.55;color:#7a7a90;margin:16px 0 0;max-width:480px}
.blogpal-connect .bpa-disc a{color:#6D4AFF;text-decoration:none;font-weight:600}
.blogpal-connect .bpa-div{height:1px;background:#efeaf9;margin:24px 0 20px}
.blogpal-connect .bpa-keyl{font-size:13px;color:#7a7a90;margin:0 0 8px}
.blogpal-connect .bpa-in{max-width:320px;width:100%;padding:10px 13px;border:1px solid #d9d1ee;border-radius:10px;font-size:14px}
.blogpal-connect .bpa-badge{display:inline-flex;align-items:center;gap:8px;background:#e9f9ef;color:#16a34a;font-weight:600;font-size:13px;padding:5px 12px;border-radius:20px}
.blogpal-connect .bpa-ghost{background:#fff;border:1px solid #cbc0ea;color:#6D4AFF;font-weight:600;border-radius:9px}
.blogpal-connect .bpa-danger{background:#fff;border:1px solid #e3b1b1;color:#b32d2e;border-radius:9px}
';
    }

    public function enqueue( $hook ) {
        if ( in_array( $hook, array( 'index.php', 'plugins.php' ), true ) && $this->should_show_connect_notice() ) {
            wp_enqueue_script( 'blogpal-admin-notice', BLOGPAL_URL . 'assets/js/admin-notice.js', array(), BLOGPAL_VERSION, true );
        }
        if ( 'toplevel_page_blogpal-ai' === $hook ) {
            wp_add_inline_style( 'wp-admin', $this->connect_styles() );
        }
    }

    public function save_license() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'Unauthorized', 'blogpal-ai' ) );
        check_admin_referer( 'blogpal_save_license' );

        $settings = get_option( 'blogpal_settings', array() );
        $settings['license_key'] = sanitize_text_field( wp_unslash( $_POST['license_key'] ?? '' ) );
        update_option( 'blogpal_settings', $settings );
        delete_option( 'blogpal_disconnected' ); // a manual key means the user is (re)connecting
        delete_transient( 'blogpal_license_status' );
        // Validate the pasted key so we can confirm it honestly. A valid key means this site is linked to an
        // account, so mark it connected (the same state the OAuth connect sets) and show a success notice.
        $license = class_exists( 'BlogPal_License' ) ? BlogPal_License::validate( true ) : array();
        if ( ! empty( $license['valid'] ) ) {
            update_option( 'blogpal_account_connected', 1 );
            $plan = ! empty( $license['plan'] ) ? ucfirst( sanitize_text_field( $license['plan'] ) ) : '';
            set_transient( 'blogpal_connect_notice', array( 'ok' => true, 'msg' => $plan
                /* translators: %s: the subscription plan name, for example Pro or Agency. */
                ? sprintf( __( 'License saved and verified. You are on the %s plan.', 'blogpal-ai' ), $plan )
                : __( 'License saved and verified.', 'blogpal-ai' ) ), 60 );
        } else {
            set_transient( 'blogpal_connect_notice', array( 'ok' => false, 'msg' => __( 'I saved that key but could not verify it. Please double-check it, or click Connect your site above.', 'blogpal-ai' ) ), 60 );
        }
        wp_safe_redirect( admin_url( 'admin.php?page=blogpal-ai' ) );
        exit;
    }

    public function disconnect_site() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'Unauthorized', 'blogpal-ai' ) );
        check_admin_referer( 'blogpal_disconnect' );

        $settings = get_option( 'blogpal_settings', array() );
        $key = isset( $settings['license_key'] ) ? trim( (string) $settings['license_key'] ) : '';
        $secret = isset( $settings['release_secret'] ) ? (string) $settings['release_secret'] : '';

        // Tell the backend to unbind this site from its account (server-to-server). The per-site release
        // secret proves this is the real site, so a leaked license key alone cannot disconnect it. Best-effort:
        // even if it fails we still clear the local connection so the plugin reverts to the connect screen.
        if ( $key ) {
            wp_remote_post( BLOGPAL_CONNECT_RELEASE, array(
                'timeout' => 15,
                'headers' => array( 'Content-Type' => 'application/json' ),
                'body'    => wp_json_encode( array( 'license_key' => $key, 'site_url' => get_site_url(), 'release_secret' => $secret ) ),
            ) );
        }

        // Clear the local connection (including the release secret) and mark the site as deliberately disconnected
        // from instantly reconnecting, so the user lands on the connect screen. A fresh reconnect mints a new
        // secret, so dropping it here keeps reconnect clean.
        $settings['license_key'] = '';
        $settings['release_secret'] = '';
        $settings['account_email'] = '';
        update_option( 'blogpal_settings', $settings );
        update_option( 'blogpal_disconnected', 1 );
        delete_option( 'blogpal_account_connected' );
        delete_transient( 'blogpal_license_status' );

        set_transient( 'blogpal_connect_notice', array( 'ok' => true, 'msg' => __( 'This site has been disconnected from BlogPal. You can connect again any time.', 'blogpal-ai' ) ), 60 );
        wp_safe_redirect( admin_url( 'admin.php?page=blogpal-ai' ) );
        exit;
    }
}
