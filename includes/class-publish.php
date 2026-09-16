<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Backend-push publishing endpoint. The backend POSTs a finished article straight to the site the
 * instant it is ready, instead of the site having to poll on WP-Cron (which is unreliable on
 * low-traffic sites). This is the platform-neutral "thin publisher" path: the backend is the brain,
 * the connector just publishes when told to. The WP-Cron pull stays as a safety net, so an article
 * is never lost if a push fails.
 *
 * Route: POST /wp-json/blogpalai/v1/publish
 * Auth:  X-BlogPal-Signature: sha256=<HMAC-SHA256(job_id, license_key)>. Only BlogPal and this
 *        install know the license key, so a valid signature proves the request is from BlogPal. The
 *        signature is bound to the job_id (an attacker cannot forge one or replay it onto a different
 *        article), and the license key itself never travels on the wire. HTTPS protects the body.
 */
class BlogPal_Publish {

    public static function init() {
        add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
    }

    public static function register() {
        register_rest_route( 'blogpalai/v1', '/publish', array(
            'methods'             => 'POST',
            'callback'            => array( __CLASS__, 'handle' ),
            'permission_callback' => array( __CLASS__, 'verify' ),
        ) );
        // Apply an edit made in the web dashboard's Article Studio to the already-published post.
        register_rest_route( 'blogpalai/v1', '/update', array(
            'methods'             => 'POST',
            'callback'            => array( __CLASS__, 'handle_update' ),
            'permission_callback' => array( __CLASS__, 'verify' ),
        ) );
    }

    private static function license_key() {
        $s = get_option( 'blogpal_settings' );
        return isset( $s['license_key'] ) ? trim( (string) $s['license_key'] ) : '';
    }

    /** Permission callback: verify the HMAC signature over the job_id, keyed by the license key. */
    public static function verify( $request ) {
        $key = self::license_key();
        if ( '' === $key ) return false;
        $sig = (string) $request->get_header( 'x_blogpal_signature' );
        $jid = (string) $request->get_param( 'job_id' );
        if ( '' === $sig || '' === $jid ) return false;
        $expected = 'sha256=' . hash_hmac( 'sha256', $jid, $key );
        return hash_equals( $expected, $sig );
    }

    /** Create the post from the pushed article, reusing the same path as the WP-Cron pull. */
    public static function handle( $request ) {
        // Publishing downloads and resizes two images and can outlast the backend's patience. If it
        // gives up and closes the connection, PHP would abort this request midway, leaving a created
        // post with none of its bookkeeping. Finish the work regardless of who is still listening.
        ignore_user_abort( true );
        $jid     = (string) $request->get_param( 'job_id' );
        $article = $request->get_param( 'article' );
        $pstatus = (string) $request->get_param( 'publish_status' );
        if ( ! is_array( $article ) ) {
            return new WP_REST_Response( array( 'ok' => false, 'error' => 'bad_article' ), 400 );
        }
        $post_id = ( new BlogPal_Generator() )->publish_pushed_article( $jid, $article, $pstatus );
        if ( -1 === $post_id ) {
            return new WP_REST_Response( array( 'ok' => true, 'duplicate' => true ), 200 );
        }
        if ( $post_id > 0 ) {
            $resp = array( 'ok' => true, 'post_id' => (int) $post_id );
            // Only a published post has a public permalink; a draft's is a non-public ?p=ID preview,
            // so omit it rather than have the backend store a dead URL in job_deliveries.
            if ( get_post_status( $post_id ) === 'publish' ) {
                $resp['post_url'] = get_permalink( $post_id );
            }
            return new WP_REST_Response( $resp, 200 );
        }
        return new WP_REST_Response( array( 'ok' => false, 'error' => 'publish_failed' ), 500 );
    }

    /** Apply a Studio edit to the existing post (HMAC-verified over job_id, same as publish). */
    public static function handle_update( $request ) {
        // Same reasoning as handle(): an edit that re-syncs the image does the same slow download and
        // resize work, and must not be abandoned midway leaving the post partly updated.
        ignore_user_abort( true );
        $jid     = (string) $request->get_param( 'job_id' );
        $pid     = (int) $request->get_param( 'post_id' );
        $purl    = (string) $request->get_param( 'post_url' );
        $mslug   = (string) $request->get_param( 'match_slug' );
        $mtitle  = (string) $request->get_param( 'match_title' );
        $publish = (bool) $request->get_param( 'publish' );
        $sync_image = (bool) $request->get_param( 'update_image' );
        $article = $request->get_param( 'article' );
        if ( ! is_array( $article ) ) {
            return new WP_REST_Response( array( 'ok' => false, 'error' => 'bad_article' ), 400 );
        }
        $post_id = ( new BlogPal_Generator() )->update_pushed_article( $jid, $pid, $purl, $mslug, $mtitle, $article, $publish, $sync_image );
        if ( -404 === $post_id ) {
            return new WP_REST_Response( array( 'ok' => false, 'error' => 'post_not_found' ), 404 );
        }
        if ( $post_id > 0 ) {
            $resp = array( 'ok' => true, 'post_id' => (int) $post_id );
            if ( get_post_status( $post_id ) === 'publish' ) {
                $resp['post_url'] = get_permalink( $post_id );
            }
            return new WP_REST_Response( $resp, 200 );
        }
        return new WP_REST_Response( array( 'ok' => false, 'error' => 'update_failed' ), 500 );
    }
}
