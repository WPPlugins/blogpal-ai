<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class BlogPal_Generator {

    private $settings;

    public function __construct() {
        $this->settings = get_option( 'blogpal_settings' );
    }

    /**
     * Step 1: Queue the job on the backend and store the job_id.
     * Returns immediately -- WP Cron will poll for the result.
     */
    public function queue_job( $requested_topic = '' ) {
        $published  = $this->get_published_titles();
        $next_focus = $this->get_next_focus_type();
        $s          = $this->settings;

        $payload = array(
            'license_key'     => trim( $s['license_key'] ?? '' ),
            'site_url'        => get_site_url(),
            'business'        => array(
                'company_name'         => $s['company_name'] ?? '',
                'business_description' => $s['business_description'] ?? '',
                'target_audience'      => $s['target_audience'] ?? '',
                'target_location'      => $s['target_location'] ?? '',
                'business_services'    => $s['business_services'] ?? '',
                'article_instructions' => $s['article_instructions'] ?? '',
                'brand_tone'           => $s['brand_tone'] ?? '',
                'publishing_language'  => $s['publishing_language'] ?? 'English',
                'default_cta'          => $s['default_cta'] ?? '',
                'competitor_keywords'  => $s['competitor_keywords'] ?? '',
                'proven_winners'       => $s['proven_winners'] ?? '',
                'internal_pages'       => $s['internal_pages'] ?? '',
                'website_url'          => get_site_url(),
            ),
            'focus_type'       => $next_focus,
            'allowed_types'    => array_values( (array) ( $s['ecom_type_rotation'] ?? array() ) ),
            'published_titles' => $published,
            'requested_topic'  => trim( (string) $requested_topic ),
            'generate_featured_prompt' => ! empty( $s['generate_featured_prompt'] ),
            'generate_second_image'    => ! empty( $s['generate_second_image'] ),
        );

        $response = wp_remote_post( BLOGPAL_API_ENDPOINT, array(
            'timeout' => 20,
            'headers' => array( 'Content-Type' => 'application/json' ),
            'body'    => wp_json_encode( $payload ),
        ) );

        if ( is_wp_error( $response ) ) {
            $this->log( 'Backend request error: ' . $response->get_error_message() );
            return false;
        }

        $code = wp_remote_retrieve_response_code( $response );
        $body = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( $code === 402 ) {
            $this->log( 'Monthly limit reached. Upgrade your plan for more articles.' );
            return false;
        }
        if ( $code === 401 ) {
            $this->log( 'License invalid or expired.' );
            return false;
        }
        if ( $code !== 200 || empty( $body['job_id'] ) ) {
            $this->log( 'Backend returned an error. Code: ' . $code );
            return false;
        }

        update_option( 'blogpal_pending_job', array(
            'job_id'     => $body['job_id'],
            'focus_type' => $next_focus,
            'queued_at'  => time(),
        ) );
        delete_option( 'blogpal_job_claim' );   // clear the completion claim from the previous job

        $this->log( 'Article queued. Generating in background... (Job: ' . $body['job_id'] . ')' );
        return 'queued';
    }

    /**
     * Step 2: Called by WP Cron every minute.
     * Checks the job status and creates the post when ready.
     */
    public function check_pending_job() {
        $pending = get_option( 'blogpal_pending_job' );

        if ( empty( $pending['job_id'] ) ) {
            return;
        }

        // Keep polling well past a single article's worst case AND past the backend's
        // stalled-job reaper window, publishing whenever it completes. Abandoning early
        // while the backend later finishes the article would burn a credit with nothing
        // published (charged-but-not-delivered). Only give up at a generous ceiling.
        if ( time() - $pending['queued_at'] > 3600 ) {
            $this->log( 'This article is taking unusually long. If it used a credit, that will be honored. It will publish automatically if it finishes; contact support if it does not appear.' );
            delete_option( 'blogpal_pending_job' );
            return;
        }

        $lic_key    = trim( $this->settings['license_key'] ?? '' );
        $status_url = BLOGPAL_STATUS_ENDPOINT . '/' . rawurlencode( $pending['job_id'] ) . '?license_key=' . rawurlencode( $lic_key );
        $response   = wp_remote_get( $status_url, array( 'timeout' => 15 ) );

        if ( is_wp_error( $response ) ) {
            return;
        }

        $body   = json_decode( wp_remote_retrieve_body( $response ), true );
        $status = $body['status'] ?? 'unknown';

        if ( $status === 'complete' && ! empty( $body['result']['article'] ) ) {
            // Atomic claim: the minutely cron AND the dashboard's status polling
            // can both land here at the same moment. add_option() is an INSERT,
            // so exactly one caller wins and creates the post; the other bails.
            if ( ! add_option( 'blogpal_job_claim', $pending['job_id'], '', 'no' ) ) {
                return;
            }
            $article_data = $body['result']['article'];
            $post_id      = ( new BlogPal_Poster() )->create_post( $article_data, null, $pending['job_id'] );

            if ( $post_id ) {
                $this->ack_job( $pending['job_id'], $post_id );
                $this->log_published_title(
                    $article_data['title'],
                    $article_data['primary_keyword'] ?? '',
                    $article_data['focus_type'] ?? $pending['focus_type'],
                    $post_id
                );
                $this->log( 'Article published: ' . $article_data['title'] );
                update_option( 'blogpal_last_run', time() );
                delete_transient( 'blogpal_license_status' );
            } else {
                $this->log( 'The article was generated but could not be published to your site. A security plugin or user permissions may be blocking new posts. This used one article credit, if it keeps happening, check your security plugins or contact support and we will credit it back.' );
            }

            delete_option( 'blogpal_pending_job' );

        } elseif ( $status === 'failed' ) {
            $error = $body['result']['error'] ?? 'Unknown error';
            $this->log( 'Generation failed: ' . $error );
            delete_option( 'blogpal_pending_job' );
        }
    }

    public function generate_and_post() {
        return $this->queue_job();
    }

    private function get_published_titles() {
        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'blogpal_published_titles' );
        $rows  = $wpdb->get_results( "SELECT post_title, primary_keyword FROM $table ORDER BY created_at DESC LIMIT 100", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table is a trusted {$wpdb->prefix} literal, read-only cron/generation query

        if ( empty( $rows ) ) return array();

        $list = array();
        foreach ( $rows as $r ) {
            $list[] = array(
                'title'   => $r['post_title'],
                'keyword' => $r['primary_keyword'],
            );
        }
        return $list;
    }

    private function get_next_focus_type() {
        $rotation = $this->settings['focus_rotation'] ?? array( 'local', 'service', 'comparison', 'cost', 'faq' );
        if ( empty( $rotation ) ) return 'general';

        $index = (int) get_option( 'blogpal_focus_index', 0 );
        $focus = $rotation[ $index % count( $rotation ) ];
        update_option( 'blogpal_focus_index', $index + 1 );
        return $focus;
    }

    private function log_published_title( $title, $keyword, $focus, $post_id ) {
        global $wpdb;
        $table = $wpdb->prefix . 'blogpal_published_titles';
        $wpdb->insert( $table, array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- write to the plugin's own published-titles table; there is no core API for a custom table.
            'post_title'      => $title,
            'primary_keyword' => $keyword,
            'focus_type'      => $focus,
            'post_id'         => $post_id,
            'created_at'      => current_time( 'mysql' ),
        ) );
    }

    /**
     * Publish an article the BACKEND PUSHED to this site (the platform-neutral path that replaces
     * the WP-Cron pull). Shares the pull's publish lock so the two paths never double-publish,
     * idempotent (a re-push of the same job_id never double-publishes), honors the publish mode,
     * records the title, and self-acks the delivery to the backend.
     * Returns the new post id, -1 if it was already published (duplicate), or 0 on failure / deferral.
     */
    public function publish_pushed_article( $job_id, $article, $publish_status ) {
        $jid = (string) $job_id;
        if ( empty( $jid ) || empty( $article ) || empty( $article['title'] ) || empty( $article['content'] ) ) {
            return 0;
        }
        // Serialize against the WP-Cron pull. The pull (pull_and_publish) and this push handler run in
        // SEPARATE PHP processes; without a shared lock both can pass the published-set check and both
        // call create_post(), publishing the SAME article twice. Take the same lock the pull uses. If
        // it is held (a pull or another push is publishing right now), do nothing: the pull is the
        // safety net and will deliver this job, so we never double-post.
        if ( ! $this->acquire_publish_lock() ) {
            return 0; // best-effort: defer to the connector pull
        }
        $post_id = 0;
        try {
            // Fresh read WHILE holding the lock. The previous holder records the publish into this set
            // BEFORE releasing the lock, so this read is authoritative: it catches a job the pull (or a
            // prior push) already published and makes the re-push an idempotent no-op.
            $published = get_option( 'blogpal_pulled_published', array() );
            if ( ! is_array( $published ) ) $published = array();
            if ( in_array( $jid, $published, true ) ) {
                return -1; // already published; idempotent no-op (finally still releases the lock)
            }
            // Durable second check: a previous attempt may have created the post and then been killed
            // before it could record anything. The post itself carries the job id, so it still counts.
            if ( $this->post_id_for_job( $jid ) ) {
                $this->ack_job( $jid, $this->post_id_for_job( $jid ) );
                return -1;
            }
            // Fail safe to DRAFT: only an explicit live opt-in publishes. Anything else (including an
            // empty or unknown status) stays a draft, matching the backend default and the draft-first rule.
            $status  = ( $publish_status === 'publish' || $publish_status === 'live' ) ? 'publish' : 'draft';
            // Claim FIRST. If this request is killed during the image sideload, the claim is already
            // stored, so the pull safety net does not publish the same article again. On failure the
            // claim is withdrawn below so a genuine failure can still be retried.
            $published[] = $jid;
            $published   = array_slice( $published, -200 );
            update_option( 'blogpal_pulled_published', $published, 'no' );
            $post_id = ( new BlogPal_Poster() )->create_post( $article, $status, $jid );
            if ( ! $post_id ) {
                $published = array_values( array_diff( $published, array( $jid ) ) );
                update_option( 'blogpal_pulled_published', $published, 'no' );
            }
            if ( $post_id ) {
                $this->log_published_title(
                    $article['title'] ?? 'Article',
                    $article['primary_keyword'] ?? '',
                    $article['focus_type'] ?? 'general',
                    $post_id
                );
                $this->log( 'Published a pushed article: ' . ( $article['title'] ?? '' ) );
                // Self-confirm the delivery to the backend so the pull path is excluded immediately,
                // even if the worker dies before it records the delivery. Idempotent server-side.
                $this->ack_job( $jid, $post_id );
            }
        } finally {
            $this->release_publish_lock();
        }
        return $post_id ? (int) $post_id : 0;
    }

    /**
     * Apply an edit made in the web dashboard's Article Studio to the already-published post.
     * HMAC-verified at the REST layer (same as the publish push). Targets the post by the post_id
     * the backend stored, or falls back to url_to_postid() for posts published before this version.
     * Returns the post id on success, 0 on failure, or -404 when no matching post can be found.
     */
    public function update_pushed_article( $job_id, $post_id, $post_url, $match_slug, $match_title, $article, $publish = false, $sync_image = false ) {
        $jid = (string) $job_id;
        if ( empty( $jid ) || empty( $article ) || empty( $article['title'] ) || empty( $article['content'] ) ) {
            return 0;
        }
        $pid = (int) $post_id;
        // Prefer the explicit post id, then the stored URL.
        if ( $pid <= 0 && ! empty( $post_url ) ) {
            $pid = (int) url_to_postid( (string) $post_url );
        }
        // Posts created before live editing have no stored post_id, and as drafts no public URL, so
        // locate them by the job link, then the original slug, then the title. One match is enough,
        // we then stamp the job id on the post so every future edit resolves instantly.
        if ( $pid <= 0 ) {
            $linked = get_posts( array( 'post_type' => 'post', 'post_status' => 'any', 'numberposts' => 1, 'no_found_rows' => true,
                'meta_key' => '_blogpal_job_id', 'meta_value' => $jid ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- single-row lookup by the plugin's own job id; fallback for posts created before the post id was stored.
            if ( ! empty( $linked ) ) $pid = (int) $linked[0]->ID;
        }
        if ( $pid <= 0 && ! empty( $match_slug ) ) {
            $found = get_posts( array( 'name' => sanitize_title( $match_slug ), 'post_type' => 'post', 'numberposts' => 1, 'no_found_rows' => true,
                'post_status' => array( 'publish', 'draft', 'pending', 'future', 'private' ) ) );
            if ( ! empty( $found ) ) $pid = (int) $found[0]->ID;
        }
        if ( $pid <= 0 && ! empty( $match_title ) ) {
            $by_title = get_posts( array( 'post_type' => 'post', 'title' => (string) $match_title, 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'DESC',
                'fields' => 'ids', 'no_found_rows' => true, 'post_status' => array( 'publish', 'draft', 'pending', 'future', 'private' ) ) );
            if ( ! empty( $by_title ) ) $pid = (int) $by_title[0];
        }
        if ( $pid <= 0 ) {
            return -404;
        }
        $updated = ( new BlogPal_Poster() )->update_post( $pid, $article, $publish, $sync_image );
        if ( $updated ) {
            update_post_meta( $pid, '_blogpal_job_id', $jid );
            return (int) $pid;
        }
        return 0;
    }

    /**
     * Has this job already produced a post on this site? Checked against post meta rather than an
     * option, so it still answers correctly when a publish was interrupted after the post was
     * created but before any bookkeeping ran. Returns the post id, or 0.
     */
    private function post_id_for_job( $job_id ) {
        $jid = (string) $job_id;
        if ( '' === $jid ) return 0;
        $found = get_posts( array( 'post_type' => 'post', 'post_status' => 'any', 'numberposts' => 1,
            'no_found_rows' => true, 'fields' => 'ids',
            'meta_key' => '_blogpal_job_id', 'meta_value' => $jid ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- single-row lookup by the plugin's own job id.
        return empty( $found ) ? 0 : (int) $found[0];
    }

    /**
     * Acquire the shared publish lock that serializes ALL article publishing on this site, so the
     * backend-push REST endpoint (publish_pushed_article) and the WP-Cron pull (pull_and_publish),
     * which run in separate PHP processes, can never both create the same post. Atomic and self-
     * healing: (1) add_option() is an atomic INSERT, so the uncontended caller wins outright; (2) if
     * a lock row already exists, steal it ONLY if it is STALE (older than 5 minutes, i.e. a previous
     * run died mid-publish) via a single conditional UPDATE whose affected-row count elects exactly
     * one winner. Returns true only if THIS caller now holds the lock.
     */
    private function acquire_publish_lock() {
        global $wpdb;
        $now = time();
        if ( add_option( 'blogpal_pull_lock', (string) $now, '', 'no' ) ) {
            return true;
        }
        $stolen = $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- atomic compare-and-set on the plugin's own lock option; update_option() cannot do a conditional write, and the option cache is cleared below.
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d",
            (string) $now, 'blogpal_pull_lock', $now - 300
        ) );
        if ( 1 === $stolen ) {
            wp_cache_delete( 'blogpal_pull_lock', 'options' );
            return true;
        }
        return false; // a fresh lock is held, or another run stole it first
    }

    private function release_publish_lock() {
        delete_option( 'blogpal_pull_lock' );
    }

    /**
     * Confirm to the backend that this job's article was actually published, so a
     * completed-but-undelivered article can be auto-credited server-side. Best-effort
     * with a short timeout: if it never lands, the backend sweeper simply errs toward
     * crediting the customer.
     */
    private function ack_job( $job_id, $post_id = 0 ) {
        $lic = trim( $this->settings['license_key'] ?? '' );
        if ( empty( $job_id ) || empty( $lic ) ) return;
        $payload = array( 'license_key' => $lic, 'job_id' => $job_id );
        // Send the WP post id so the web dashboard's Article Studio can push edits to this exact post.
        if ( $post_id ) $payload['post_id'] = (int) $post_id;
        // Send the live permalink so the web dashboard can link the published article to the real
        // post. Only for a PUBLISHED post: a draft's permalink is a non-public ?p=ID preview link,
        // and the backend would pin it permanently (COALESCE never overwrites), so we send nothing
        // for drafts rather than store a dead URL.
        if ( $post_id && get_post_status( $post_id ) === 'publish' ) {
            $url = get_permalink( $post_id );
            if ( $url ) $payload['post_url'] = $url;
        }
        wp_remote_post( BLOGPAL_ACK_ENDPOINT, array(
            'timeout' => 10,
            'headers' => array( 'Content-Type' => 'application/json' ),
            'body'    => wp_json_encode( $payload ),
        ) );
    }

    /**
     * Phase 3 (web control plane): pull any articles the BACKEND generated on its own
     * schedule and publish them, then confirm delivery. Additive and a no-op until a site
     * is switched to backend scheduling (the endpoint returns nothing otherwise). A local
     * published-set keeps publishing idempotent even if an ack is lost, so an article is
     * never posted twice.
     */
    public function pull_and_publish() {
        $lic = trim( $this->settings['license_key'] ?? '' );
        if ( empty( $lic ) ) return;

        // Serialize publishing with the SAME lock the push endpoint uses (acquire_publish_lock), so a
        // pull and a push, or two overlapping minutely cron spawns, never both publish the same article.
        // If we cannot get it, a push or another pull is publishing right now; bail and let it finish.
        if ( ! $this->acquire_publish_lock() ) return;

        try {
            $url      = BLOGPAL_PENDING_ENDPOINT . '?license_key=' . rawurlencode( $lic ) . '&site_url=' . rawurlencode( get_site_url() );
            $response = wp_remote_get( $url, array( 'timeout' => 15 ) );
            if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) return;
            $body     = json_decode( wp_remote_retrieve_body( $response ), true );
            $articles = ( is_array( $body ) && ! empty( $body['articles'] ) ) ? $body['articles'] : array();
            if ( empty( $articles ) ) return;
            $articles = array_slice( $articles, 0, 5 );   // self-limit regardless of the response size

            $published = get_option( 'blogpal_pulled_published', array() );
            if ( ! is_array( $published ) ) $published = array();

            foreach ( $articles as $item ) {
                $jid     = isset( $item['job_id'] ) ? (string) $item['job_id'] : '';
                $article = isset( $item['article'] ) ? $item['article'] : null;
                if ( empty( $jid ) || empty( $article ) || empty( $article['title'] ) || empty( $article['content'] ) ) continue;
                // Already published locally (a prior ack may have been lost): just re-ack, never repost.
                if ( in_array( $jid, $published, true ) ) { $this->ack_job( $jid ); continue; }
                $existing = $this->post_id_for_job( $jid );
                if ( $existing ) { $this->ack_job( $jid, $existing ); continue; }

                // Honor the publish mode chosen on blogpal.ai (Autopilot page): 'publish'/'live' puts
                // the article live without the owner opening WordPress, anything else saves a draft for
                // review. Fail safe to DRAFT (matches the push path and the draft-first rule): only an
                // explicit live opt-in publishes. The backend always sends an explicit status; the draft
                // default only matters if it is ever missing. Only backend-scheduled articles reach here.
                $status  = ( isset( $item['publish_status'] ) && ( $item['publish_status'] === 'publish' || $item['publish_status'] === 'live' ) ) ? 'publish' : 'draft';
                // Claim FIRST, for the same reason as the push path above.
                $published[] = $jid;
                $published   = array_slice( $published, -200 );
                update_option( 'blogpal_pulled_published', $published, 'no' );
                $post_id = ( new BlogPal_Poster() )->create_post( $article, $status, $jid );
                if ( ! $post_id ) {
                    $published = array_values( array_diff( $published, array( $jid ) ) );
                    update_option( 'blogpal_pulled_published', $published, 'no' );
                }
                if ( $post_id ) {
                    $this->log_published_title(
                        $article['title'] ?? 'Article',
                        $article['primary_keyword'] ?? '',
                        $article['focus_type'] ?? 'general',
                        $post_id
                    );
                    $this->log( 'Published a scheduled article: ' . ( $article['title'] ?? '' ) );
                    $this->ack_job( $jid, $post_id );
                }
                // If create_post fails, do NOT ack -> the article stays pending and the backend
                // sweeper credits it back if it is never delivered.
            }
        } finally {
            $this->release_publish_lock();
        }
    }

    public function log( $message ) {
        $logs   = get_option( 'blogpal_logs', array() );
        $logs[] = array( 'time' => current_time( 'mysql' ), 'message' => $message );
        if ( count( $logs ) > 50 ) {
            $logs = array_slice( $logs, -50 );
        }
        update_option( 'blogpal_logs', $logs, false ); // never autoloaded: this is a support trail, not page-load state
    }
}
