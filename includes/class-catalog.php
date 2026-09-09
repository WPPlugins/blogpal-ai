<?php
/**
 * BlogPal Product Catalog Connector (WooCommerce -> canonical schema).
 *
 * This is a DUMB PIPE by design: it detects WooCommerce, maps the catalog to
 * the platform-agnostic canonical schema, and pages it to the backend daily.
 * No policy lives here (no truncation decisions, no sampling, no caps beyond
 * paging); the backend applies all of that. Sites without WooCommerce send a
 * single lightweight "commerce: false" ping so the backend can classify them.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class BlogPal_Catalog {

    const CRON_HOOK = 'blogpal_catalog_sync';
    const PAGE_SIZE = 100;

    public function init() {
        add_action( self::CRON_HOOK, array( $this, 'run_sync' ) );
        add_action( 'admin_init', array( $this, 'maybe_schedule' ) );
    }

    public function maybe_schedule() {
        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time() + 300, 'daily', self::CRON_HOOK );
        }
        // Self-heal: a licensed site that has never completed a sync gets one
        // shortly, covering installs whose first scheduled run fired before the
        // license existed. Transient guard keeps this from re-queueing each load.
        if ( '' !== $this->license_key() && ! get_option( 'blogpal_catalog_last_sync' ) && ! get_transient( 'blogpal_catalog_kick' ) ) {
            set_transient( 'blogpal_catalog_kick', 1, 10 * MINUTE_IN_SECONDS );
            self::schedule_soon();
        }
    }

    /**
     * Queues a one-off sync in ~15 seconds. Called right after a license lands
     * (Connect or manual save) and after plugin updates, so the catalog never
     * waits for the next daily run. The daily event keeps it fresh after that.
     */
    public static function schedule_soon() {
        wp_schedule_single_event( time() + 15, self::CRON_HOOK );
    }

    private function license_key() {
        $settings = get_option( 'blogpal_settings', array() );
        return isset( $settings['license_key'] ) ? trim( $settings['license_key'] ) : '';
    }

    public function run_sync() {
        $license_key = $this->license_key();
        if ( '' === $license_key ) return;

        if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_products' ) ) {
            // No store on this site: one tiny ping so the backend can classify.
            $ping = $this->post_page( array(
                'schema_version' => 1,
                'license_key'    => $license_key,
                'site_url'       => home_url(),
                'source'         => 'woocommerce',
                'sync_id'        => uniqid( 'nosync', true ),
                'page'           => 1,
                'total_pages'    => 1,
                'commerce'       => false,
                'products'       => array(),
                'collections'    => array(),
            ) );
            if ( is_array( $ping ) ) update_option( 'blogpal_catalog_last_sync', time() );
            return;
        }

        $sync_id = uniqid( 'sync', true );
        $locale  = get_locale();

        // Collections: every product category, full hierarchy, raw counts.
        $collections = array();
        $terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
        if ( ! is_wp_error( $terms ) ) {
            foreach ( $terms as $t ) {
                $link = get_term_link( $t );
                $collections[] = array(
                    'external_id'        => (string) $t->term_id,
                    'name'               => $t->name,
                    'url'                => is_wp_error( $link ) ? '' : $link,
                    'parent_external_id' => $t->parent ? (string) $t->parent : null,
                    'kind'               => 'category',
                    'product_count'      => (int) $t->count,
                    'locale'             => $locale,
                );
            }
        }

        // Enumerate by post type rather than wc_get_products(): custom product
        // types (rentals, bookings, etc.) are excluded from wc_get_products()
        // by default, which would make those stores sync as empty.
        $counts      = wp_count_posts( 'product' );
        $total       = isset( $counts->publish ) ? (int) $counts->publish : 0;
        $total_pages = max( 1, (int) ceil( $total / self::PAGE_SIZE ) );

        for ( $page = 1; $page <= $total_pages; $page++ ) {
            $products = array();
            $ids = get_posts( array(
                'post_type'      => 'product',
                'post_status'    => 'publish',
                'fields'         => 'ids',
                'posts_per_page' => self::PAGE_SIZE,
                'paged'          => $page,
                'orderby'        => 'ID',
                'order'          => 'ASC',
            ) );

            foreach ( $ids as $pid ) {
                $product = wc_get_product( $pid );
                if ( ! is_object( $product ) ) continue;
                $summary = $product->get_short_description();
                if ( '' === trim( wp_strip_all_tags( (string) $summary ) ) ) {
                    $summary = $product->get_description();
                }
                $cat_ids = array_map( 'strval', (array) $product->get_category_ids() );
                $created = $product->get_date_created();

                $products[] = array(
                    'external_id' => (string) $product->get_id(),
                    'title'       => $product->get_name(),
                    'url'         => get_permalink( $product->get_id() ),
                    'summary'     => wp_strip_all_tags( (string) $summary ),
                    'brand'       => $this->product_brand( $product ),
                    'collections' => $cat_ids,
                    'locale'      => $locale,
                    'signals'     => array(
                        'featured'   => (bool) $product->get_featured(),
                        'in_stock'   => $product->is_in_stock(),
                        'sales'      => (int) $product->get_total_sales(),
                        'created_at' => $created ? $created->date( 'Y-m-d' ) : null,
                    ),
                );
            }

            $resp = $this->post_page( array(
                'schema_version' => 1,
                'license_key'    => $license_key,
                'site_url'       => home_url(),
                'source'         => 'woocommerce',
                'sync_id'        => $sync_id,
                'page'           => $page,
                'total_pages'    => $total_pages,
                'commerce'       => true,
                'products'       => $products,
                'collections'    => ( 1 === $page ) ? $collections : array(),
            ) );

            // Transient failure after retries: reschedule a fresh full sync soon, so the
            // stale tail is reclaimed by a new sync_id rather than waiting for tomorrow.
            if ( 'transient' === $resp ) { self::schedule_soon(); return; }
            // Terminal stop (catalog cap or 4xx): end this run quietly, no reschedule.
            if ( false === $resp ) return;
        }

        update_option( 'blogpal_catalog_last_sync', time() );
    }

    /**
     * Brand from the common 'pa_brand' attribute when a store uses one. Optional
     * signal: null is perfectly fine, the backend degrades gracefully.
     */
    private function product_brand( $product ) {
        $terms = get_the_terms( $product->get_id(), 'pa_brand' );
        if ( is_array( $terms ) && ! empty( $terms ) && isset( $terms[0]->name ) ) {
            return $terms[0]->name;
        }
        return null;
    }

    /**
     * Posts one page, retrying TRANSIENT failures (network error, 5xx, 429) a few
     * times before giving up, so a single blip no longer abandons the whole sync.
     * Returns: the decoded body on success; the string 'transient' when a transient
     * failure persisted after retries (caller should reschedule a fresh sync soon);
     * or false on a terminal stop (4xx, or the backend's accepted:false catalog cap)
     * where retrying would not help.
     */
    private function post_page( $payload ) {
        $max = 3;
        for ( $attempt = 1; $attempt <= $max; $attempt++ ) {
            $resp = wp_remote_post( BLOGPAL_CATALOG_SYNC_ENDPOINT, array(
                'timeout' => 30,
                'headers' => array( 'Content-Type' => 'application/json' ),
                'body'    => wp_json_encode( $payload ),
            ) );

            if ( is_wp_error( $resp ) ) {
                if ( $attempt < $max ) { sleep( $attempt ); continue; }
                return 'transient';
            }
            $code = (int) wp_remote_retrieve_response_code( $resp );
            if ( 429 === $code || $code >= 500 ) {
                if ( $attempt < $max ) { sleep( $attempt ); continue; }
                return 'transient';
            }
            if ( $code < 200 || $code >= 300 ) return false; // 4xx: terminal, retry won't help
            $body = json_decode( wp_remote_retrieve_body( $resp ), true );
            if ( is_array( $body ) && isset( $body['accepted'] ) && false === $body['accepted'] ) return false; // cap
            return is_array( $body ) ? $body : array();
        }
        return 'transient';
    }
}
