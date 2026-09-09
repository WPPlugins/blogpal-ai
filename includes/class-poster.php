<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class BlogPal_Poster {

    public function create_post( $article_data, $force_status = null ) {
        $settings    = get_option( 'blogpal_settings' );
        // A forced status (used by the backend-managed pull path, which always publishes
        // live per the web "Run automatically" choice) overrides the local draft/publish
        // setting; otherwise honor the site's own setting (default draft).
        $post_status = $force_status ? $force_status : ( $settings['post_status'] ?? 'draft' );
        $category    = intval( $settings['post_category'] ?? 0 );

        $clean_title = html_entity_decode( (string) $article_data['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $clean_title = sanitize_text_field( $clean_title );

        $body = $this->clean_content( $article_data['content'] );
        $body = $this->strip_duplicate_title( $body, $clean_title );

        // If a second (mid-article) image was generated, sideload it and insert it
        // at the midpoint of the content so it breaks up the text naturally.
        if ( ! empty( $article_data['second_image_url'] ) ) {
            $body = $this->insert_mid_article_image(
                $body,
                $article_data['second_image_url'],
                $clean_title,
                $article_data['primary_keyword'] ?? '',
                $article_data['image_filename'] ?? ''
            );
        }

        $post_args = array(
            'post_title'   => $clean_title,
            'post_content' => wp_kses_post( $body ),
            'post_status'  => $post_status,
            'post_name'    => sanitize_title( $article_data['slug'] ?? $clean_title ),
            'post_type'    => 'post',
            'post_author'  => $this->author_id(),
        );

        if ( $category > 0 ) {
            $post_args['post_category'] = array( $category );
        }

        $post_id = wp_insert_post( $post_args );

        if ( is_wp_error( $post_id ) ) {
            return false;
        }

        // SEO meta for Yoast, Rank Math, SEOPress (post meta) + AIOSEO (custom table, written below) -- enforcing 60 char title / 160 char description limits
        $meta_title = ! empty( $article_data['meta_title'] )
            ? sanitize_text_field( mb_substr( $article_data['meta_title'], 0, 60 ) )
            : '';
        $meta_desc  = ! empty( $article_data['meta_description'] )
            ? sanitize_text_field( mb_substr( $article_data['meta_description'], 0, 160 ) )
            : '';
        $focus_kw   = ! empty( $article_data['primary_keyword'] )
            ? sanitize_text_field( $article_data['primary_keyword'] )
            : '';

        if ( $meta_title ) {
            update_post_meta( $post_id, '_yoast_wpseo_title',      $meta_title );
            update_post_meta( $post_id, 'rank_math_title',          $meta_title );
            update_post_meta( $post_id, '_seopress_titles_title',   $meta_title );
        }
        if ( $meta_desc ) {
            update_post_meta( $post_id, '_yoast_wpseo_metadesc',    $meta_desc );
            update_post_meta( $post_id, 'rank_math_description',    $meta_desc );
            update_post_meta( $post_id, '_seopress_titles_desc',    $meta_desc );
        }
        if ( $focus_kw ) {
            update_post_meta( $post_id, '_yoast_wpseo_focuskw',          $focus_kw );
            update_post_meta( $post_id, 'rank_math_focus_keyword',        $focus_kw );
            update_post_meta( $post_id, '_seopress_analysis_target_kw',   $focus_kw );
        }

        // All in One SEO (AIOSEO) keeps its data in a custom table, not post meta.
        $this->write_aioseo_meta( $post_id, $meta_title, $meta_desc, $focus_kw );

        // Store helper data
        if ( ! empty( $article_data['featured_image_prompt'] ) ) {
            update_post_meta( $post_id, '_blogpal_featured_image_prompt', sanitize_text_field( $article_data['featured_image_prompt'] ) );
        }

        // Store JSON-LD schema as meta only. It is output in the page <head> via the
        // wp_head hook (see register_schema_output). We deliberately do NOT append it to
        // post_content, because raw JSON renders as visible text and <script> tags get
        // stripped from content by WordPress/page builders.
        if ( ! empty( $article_data['schema'] ) ) {
            $schema = $this->clean_schema( $article_data['schema'] );
            if ( $schema ) {
                update_post_meta( $post_id, '_blogpal_schema', $schema );
            }
        }
        if ( ! empty( $article_data['image_alt_suggestions'] ) ) {
            update_post_meta( $post_id, '_blogpal_image_alt_suggestions', $this->sanitize_meta_value( $article_data['image_alt_suggestions'] ) );
        }
        if ( ! empty( $article_data['internal_link_suggestions'] ) ) {
            update_post_meta( $post_id, '_blogpal_internal_link_suggestions', $this->sanitize_meta_value( $article_data['internal_link_suggestions'] ) );
        }

        // Download the AI-generated image and set it as the featured image. This runs LAST, after
        // every other write to the post, so no later save cycle can clear the thumbnail.
        if ( ! empty( $article_data['image_url'] ) ) {
            $attachment_id = $this->set_featured_image_from_url(
                $article_data['image_url'],
                $post_id,
                $article_data['title'],
                $article_data['primary_keyword'] ?? '',
                $article_data['image_filename'] ?? ''
            );
            if ( $attachment_id ) {
                set_post_thumbnail( $post_id, $attachment_id );
            }
        }

        // M3: flag posts that shipped without a featured image (the backend always
        // attempts one, so an empty image_url or a failed sideload means image
        // generation was busy/failed). The dashboard surfaces these so they are not
        // published hero-less unnoticed; the flag clears itself once an image exists.
        if ( ! has_post_thumbnail( $post_id ) ) {
            update_post_meta( $post_id, '_blogpal_image_missing', 1 );
        }

        return $post_id;
    }

    /**
     * Author for generated posts: user 1 when it exists (the site owner on nearly every install, and
     * what earlier versions always used), otherwise the first administrator, so a site whose first
     * user was deleted still gets a valid author instead of an orphaned post.
     */
    private function author_id() {
        if ( get_userdata( 1 ) ) return 1;
        $admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID', 'orderby' => 'ID', 'order' => 'ASC' ) );
        return ! empty( $admins ) ? (int) $admins[0] : 0;
    }

    /**
     * Update an EXISTING post from an article edited in the web dashboard's Article Studio.
     * Mirrors create_post's title / content / slug / SEO-meta handling but uses wp_update_post and
     * PRESERVES the current post status (an edit never silently publishes a draft or vice versa).
     * Featured image and mid-article image are left untouched (an edit changes text, not the image).
     * Returns the post id on success, false on failure.
     */
    public function update_post( $post_id, $article_data, $publish = false, $sync_image = false ) {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 || empty( $article_data['title'] ) || empty( $article_data['content'] ) ) {
            return false;
        }
        $existing = get_post( $post_id );
        if ( ! $existing || $existing->post_type !== 'post' ) {
            return false;
        }

        $clean_title = html_entity_decode( (string) $article_data['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $clean_title = sanitize_text_field( $clean_title );

        $body = $this->clean_content( $article_data['content'] );
        $body = $this->strip_duplicate_title( $body, $clean_title );

        $post_args = array(
            'ID'           => $post_id,
            'post_title'   => $clean_title,
            'post_content' => wp_kses_post( $body ),
        );
        if ( ! empty( $article_data['slug'] ) ) {
            $post_args['post_name'] = sanitize_title( $article_data['slug'] );
        }
        // Only ever transition a draft TO published on an explicit publish; an edit never silently
        // unpublishes a live post (we do not pass post_status when $publish is false).
        if ( $publish ) {
            $post_args['post_status'] = 'publish';
        }
        $res = wp_update_post( $post_args, true );
        if ( is_wp_error( $res ) ) {
            return false;
        }

        // Refresh SEO meta exactly as create_post writes it.
        $meta_title = ! empty( $article_data['meta_title'] )
            ? sanitize_text_field( mb_substr( $article_data['meta_title'], 0, 60 ) )
            : '';
        $meta_desc  = ! empty( $article_data['meta_description'] )
            ? sanitize_text_field( mb_substr( $article_data['meta_description'], 0, 160 ) )
            : '';
        $focus_kw   = ! empty( $article_data['primary_keyword'] )
            ? sanitize_text_field( $article_data['primary_keyword'] )
            : '';
        if ( $meta_title ) {
            update_post_meta( $post_id, '_yoast_wpseo_title',      $meta_title );
            update_post_meta( $post_id, 'rank_math_title',          $meta_title );
            update_post_meta( $post_id, '_seopress_titles_title',   $meta_title );
        }
        if ( $meta_desc ) {
            update_post_meta( $post_id, '_yoast_wpseo_metadesc',    $meta_desc );
            update_post_meta( $post_id, 'rank_math_description',    $meta_desc );
            update_post_meta( $post_id, '_seopress_titles_desc',    $meta_desc );
        }
        if ( $focus_kw ) {
            update_post_meta( $post_id, '_yoast_wpseo_focuskw',          $focus_kw );
            update_post_meta( $post_id, 'rank_math_focus_keyword',        $focus_kw );
            update_post_meta( $post_id, '_seopress_analysis_target_kw',   $focus_kw );
        }
        $this->write_aioseo_meta( $post_id, $meta_title, $meta_desc, $focus_kw );

        // Only re-download/replace the featured image when explicitly asked (the Studio "Regenerate
        // image" action). A normal text edit must NOT re-sideload the image on every save.
        if ( $sync_image && ! empty( $article_data['image_url'] ) ) {
            $attachment_id = $this->set_featured_image_from_url(
                $article_data['image_url'],
                $post_id,
                $article_data['title'] ?? '',
                $article_data['primary_keyword'] ?? '',
                $article_data['image_filename'] ?? ''
            );
            if ( $attachment_id ) {
                set_post_thumbnail( $post_id, $attachment_id );
                delete_post_meta( $post_id, '_blogpal_image_missing' );
            }
        }

        return $post_id;
    }

    /**
     * Cleans article content before saving.
     * Replaces em dashes and en dashes with commas.
     */
    private function clean_content( $content ) {
        $content = trim( (string) $content );
        // Strip any markdown code fence the AI wraps the article in (```html ... ```),
        // otherwise the fence lines render as literal text in the post.
        $content = preg_replace( '/^\s*```[a-z]*\s*\n?/i', '', $content );
        $content = preg_replace( '/\n?\s*```\s*$/', '', $content );
        $content = str_replace( '—', ', ', $content ); // em dash
        $content = str_replace( '–', ', ', $content ); // en dash
        $content = str_replace( ' , ', ', ', $content ); // fix double spaces before comma
        // Fix over-encoded ampersands the AI sometimes returns (&amp;amp; collapsing to &)
        $content = preg_replace( '/&amp;(amp;)+/i', '&', $content );
        return trim( $content );
    }

    /**
     * The writer sometimes opens the article with the title repeated as an <h1>/<h2>,
     * which then appears twice because WordPress already renders the post title.
     * Strip up to two leading headings whose text matches the post title.
     */
    private function strip_duplicate_title( $content, $title ) {
        $norm = static function ( $s ) {
            $s = wp_strip_all_tags( (string) $s );
            $s = html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
            return strtolower( trim( preg_replace( '/\s+/', ' ', $s ) ) );
        };
        $want = $norm( $title );
        if ( $want !== '' ) {
            for ( $i = 0; $i < 2; $i++ ) {
                if ( preg_match( '/^\s*<(h[1-3])\b[^>]*>(.*?)<\/\1>\s*/is', $content, $m ) && $norm( $m[2] ) === $want ) {
                    $content = ltrim( substr( $content, strlen( $m[0] ) ) );
                } else {
                    break;
                }
            }
        }
        // The post title is always the page's H1, so the body must never contain one.
        // Demote any stray <h1> to <h2> (keeps the content, fixes the heading level).
        $content = preg_replace( '/<(\/?)h1\b/i', '<$1h2', $content );
        return $content;
    }

    /**
     * All in One SEO (AIOSEO) stores its SEO data in a custom table, not post meta, so we
     * write through its Post model. Fully guarded and wrapped: it only runs when AIOSEO is
     * active, and any internal API change is caught so it can never break post creation.
     * Worst case the AIOSEO fields are skipped and the post still publishes normally.
     */
    private function write_aioseo_meta( $post_id, $meta_title, $meta_desc, $focus_kw ) {
        $model = '\\AIOSEO\\Plugin\\Common\\Models\\Post';
        if ( ! class_exists( $model ) || ! method_exists( $model, 'getPost' ) ) {
            return; // AIOSEO is not active on this site.
        }
        try {
            $aioseo_post = $model::getPost( (int) $post_id );
            if ( ! is_object( $aioseo_post ) ) {
                return;
            }
            if ( '' !== $meta_title ) {
                $aioseo_post->title = $meta_title;
            }
            if ( '' !== $meta_desc ) {
                $aioseo_post->description = $meta_desc;
            }
            if ( '' !== $focus_kw ) {
                // The model decodes keyphrases to an object on load and re-encodes to JSON on
                // save, so we set the structure as an array (not a pre-encoded JSON string).
                $aioseo_post->keyphrases = array(
                    'focus'      => array(
                        'keyphrase' => $focus_kw,
                        'score'     => 0,
                        'analysis'  => array(),
                    ),
                    'additional' => array(),
                );
            }
            if ( method_exists( $aioseo_post, 'save' ) ) {
                $aioseo_post->save();
            }
        } catch ( \Throwable $e ) {
            // AIOSEO internal model differs in this version. Skip silently; never break publishing.
        }
    }

    /**
     * Recursively sanitizes a value coming from the backend before it is stored
     * as post meta. Handles both scalars and arrays (the alt/link suggestions can
     * be either) so nothing untrusted is persisted verbatim.
     */
    private function sanitize_meta_value( $value ) {
        if ( is_array( $value ) ) {
            return array_map( array( $this, 'sanitize_meta_value' ), $value );
        }
        return sanitize_text_field( (string) $value );
    }

    /**
     * Normalizes the schema string returned by the optimizer.
     * Strips markdown code fences and any stray <script> wrapper so we store
     * pure JSON. Returns '' if the result is not valid JSON.
     */
    private function clean_schema( $schema ) {
        $schema = trim( $schema );
        // Remove markdown code fences like ```json ... ```
        $schema = preg_replace( '/^```[a-z]*\s*/i', '', $schema );
        $schema = preg_replace( '/```\s*$/', '', $schema );
        $schema = trim( $schema );
        // Validate AND canonicalize: decode, then re-encode to a pure, well-formed
        // JSON string. This drops any stray markup the model added and guarantees
        // the stored value can never contain a raw </script>. Output is escaped
        // again at render time (output_schema_head), so this is defense in depth.
        if ( $schema === '' ) {
            return '';
        }
        $decoded = json_decode( $schema );
        if ( null === $decoded ) {
            return '';
        }
        $canonical = wp_json_encode( $decoded, JSON_UNESCAPED_UNICODE );
        return ( false === $canonical ) ? '' : $canonical;
    }

    /**
     * Registers the wp_head hook that prints stored JSON-LD on single posts.
     * Called once from the main plugin bootstrap.
     */
    public static function register_schema_output() {
        add_action( 'wp_head', array( __CLASS__, 'output_schema_head' ), 20 );
    }

    public static function output_schema_head() {
        if ( ! is_singular( 'post' ) ) {
            return;
        }
        $schema = get_post_meta( get_queried_object_id(), '_blogpal_schema', true );
        if ( empty( $schema ) ) {
            return;
        }
        // Escape on output: re-encode with JSON_HEX_TAG (and hex amp/quote/apos)
        // so no string value can contain a literal < or > and break out of the
        // <script> block. Slashes stay escaped (json default), so even </script
        // variants cannot terminate the element. Still valid JSON-LD for crawlers.
        $data = json_decode( $schema );
        if ( null === $data ) {
            return;
        }
        $safe = wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE );
        if ( false === $safe ) {
            return;
        }
        echo "\n<script type=\"application/ld+json\">" . $safe . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- value is JSON re-encoded with JSON_HEX_TAG above
    }

    /**
     * Returns true only if a slug looks like real readable Latin words, not the
     * percent-encoded hex that sanitize_title produces from Greek/Arabic/etc.
     * Encoded junk is a LONG pure-hex run (each non-Latin char becomes 2+ hex
     * digits, so even a short word yields 12+ chars like "cf83cf85cf87"). Short
     * real English words that happen to use only a-f letters (cafe, bed, deck)
     * must still pass, so we only reject pure-hex strings of 10+ characters.
     */
    private function is_clean_slug( $slug ) {
        if ( $slug === '' ) return false;
        $bare = str_replace( '-', '', $slug );
        if ( $bare === '' ) return false;
        // Long pure-hex run = encoded non-Latin junk.
        if ( strlen( $bare ) >= 10 && preg_match( '/^[a-f0-9]+$/', $bare ) ) return false;
        // Must contain at least one real letter (not only digits).
        if ( ! preg_match( '/[a-z]/', $bare ) ) return false;
        return true;
    }

    /**
     * SSRF guard for backend-supplied image URLs.
     *
     * The backend response is trusted today, but if it were ever spoofed or
     * compromised an attacker could point an image URL at internal infrastructure
     * (cloud metadata at 169.254.169.254, a 10./192.168. host, etc.) and have the
     * WordPress server fetch it via download_url(). We therefore only ever fetch
     * images whose host is on a fixed allowlist: the fal.ai image CDN (fal.media
     * and its subdomains, e.g. v3.fal.media) and our own first-party hosts
     * (blogpal.ai / api.blogpal.ai and their subdomains, for any future re-hosting).
     *
     * The host is taken ONLY from wp_parse_url's host component (never a substring
     * search), normalized (lowercase, one trailing dot stripped), and suffix-matched
     * with a mandatory leading dot so lookalikes like "evilfal.media" or
     * "fal.media.attacker.com" are rejected. download_url() follows redirects, so
     * this validates the INITIAL URL only; download_image_to_temp() pins the request
     * to no redirects so the redirect path cannot reach an internal address.
     *
     * @param mixed $url Untrusted URL from a backend JSON image field.
     * @return bool True only if $url is http/https with an allowlisted host.
     */
    private function is_allowed_image_url( $url ) {
        if ( ! is_string( $url ) || '' === $url ) {
            return false;
        }

        // Reject any control char, space, tab, CR, LF, NUL or DEL anywhere in the
        // URL before parsing. Legit CDN URLs never contain these; their presence
        // signals tampering and can cause parser disagreement / host smuggling.
        if ( preg_match( '/[\x00-\x20\x7f]/', $url ) ) {
            return false;
        }

        // Scheme must be exactly http or https (kills file://, data:, php://,
        // gopher://, and scheme-relative //host which parses to a null scheme).
        $scheme = wp_parse_url( $url, PHP_URL_SCHEME );
        if ( ! is_string( $scheme ) ) {
            return false;
        }
        $scheme = strtolower( $scheme );
        if ( 'http' !== $scheme && 'https' !== $scheme ) {
            return false;
        }

        // Host comes ONLY from wp_parse_url's host component. It returns the
        // authority host AFTER any userinfo, so "fal.media@169.254.169.254"
        // resolves to host "169.254.169.254", not "fal.media".
        $host = wp_parse_url( $url, PHP_URL_HOST );
        if ( ! is_string( $host ) || '' === $host ) {
            return false;
        }

        // Normalize: lowercase, strip exactly one trailing dot (FQDN root form).
        $host = strtolower( $host );
        if ( '.' === substr( $host, -1 ) ) {
            $host = substr( $host, 0, -1 );
        }
        if ( '' === $host ) {
            return false;
        }

        // Reject anything that is not a syntactically legal hostname (letters, digits,
        // dot, hyphen). This closes a parser-disagreement class where a host like
        // "169.254.169.254\.fal.media" textually ends in an allowed suffix but a lenient
        // HTTP client could split the authority at the junk char. Every real allowlisted
        // host (v3.fal.media, cdn.blogpal.ai) is plain letters/digits/dot/hyphen.
        if ( ! preg_match( '/^[a-z0-9.-]+$/', $host ) ) {
            return false;
        }

        // Exact host matches.
        $allowed_exact = array( 'fal.media', 'blogpal.ai', 'api.blogpal.ai' );
        if ( in_array( $host, $allowed_exact, true ) ) {
            return true;
        }

        // Subdomain matches. The leading dot forces a real label boundary, so
        // "evilfal.media" is rejected while "v3.fal.media" / "cdn.blogpal.ai" pass.
        $allowed_suffixes = array( '.fal.media', '.blogpal.ai' );
        foreach ( $allowed_suffixes as $suffix ) {
            $len = strlen( $suffix );
            if ( strlen( $host ) > $len && substr( $host, -$len ) === $suffix ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Downloads an (already allowlisted) image URL to a temp file with the HTTP
     * request pinned so the host allowlist in is_allowed_image_url() cannot be
     * sidestepped: no redirects are followed (the only host ever contacted is the
     * allowlisted one, closing the 302-to-internal-address vector that WordPress
     * core's own redirect check leaves open for 169.254.x and IPv6 targets), and
     * reject_unsafe_urls re-validates the URL against private/reserved IP ranges.
     * Returns the temp file path, or a WP_Error on failure (same contract as
     * download_url(), so callers keep their existing is_wp_error() handling).
     *
     * @param string $image_url Allowlisted image URL.
     * @return string|WP_Error Temp file path on success, WP_Error on failure.
     */
    private function download_image_to_temp( $image_url ) {
        $harden = static function ( $args ) {
            $args['reject_unsafe_urls'] = true; // block private/reserved IP targets
            $args['redirection']        = 0;    // never redirect off the allowlisted host
            return $args;
        };
        add_filter( 'http_request_args', $harden );
        $tmp = download_url( $image_url, 30 );
        remove_filter( 'http_request_args', $harden );
        return $tmp;
    }

    /**
     * Sideloads the second image into the media library and inserts it at the
     * midpoint of the article (between top-level paragraphs/sections), so it
     * breaks up long content. Falls back to returning content unchanged on any failure.
     */
    private function insert_mid_article_image( $content, $image_url, $title, $keyword, $image_filename = '' ) {
        // SSRF guard: only sideload images from the allowlisted CDN / first-party hosts.
        if ( ! $this->is_allowed_image_url( $image_url ) ) {
            return $content;
        }

        if ( ! function_exists( 'media_handle_sideload' ) ) {
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }

        // Build a clean Latin filename (reuse the same logic as the featured image).
        $slug = sanitize_title( $image_filename );
        if ( ! $this->is_clean_slug( $slug ) ) $slug = sanitize_title( $keyword );
        if ( ! $this->is_clean_slug( $slug ) ) $slug = 'article-image';
        $slug = substr( $slug, 0, 80 ) . '-2';

        $tmp = $this->download_image_to_temp( $image_url );
        if ( is_wp_error( $tmp ) ) return $content;

        $ext = 'jpg';
        $path = wp_parse_url( $image_url, PHP_URL_PATH );
        if ( $path && preg_match( '/\.(jpg|jpeg|png|webp)$/i', $path, $m ) ) $ext = strtolower( $m[1] );

        $file_array = array( 'name' => $slug . '.' . $ext, 'tmp_name' => $tmp );
        $attach_id  = media_handle_sideload( $file_array, 0, $title );
        if ( is_wp_error( $attach_id ) ) {
            wp_delete_file( $tmp );
            return $content;
        }

        $img_src = wp_get_attachment_image_url( $attach_id, 'large' );
        if ( ! $img_src ) return $content;

        $alt  = esc_attr( $title );
        $html = "\n<figure class=\"wp-block-image size-large\"><img src=\"" . esc_url( $img_src ) . "\" alt=\"" . $alt . "\" class=\"wp-image-" . intval( $attach_id ) . "\" /></figure>\n";

        // Find the midpoint by splitting on closing block tags (paragraphs / headings).
        // Insert before the heading nearest the middle so it never splits a heading from its text.
        if ( preg_match_all( '/<\/(p|h2|h3|ul|ol|table|figure)>/i', $content, $matches, PREG_OFFSET_CAPTURE ) ) {
            $closers = $matches[0];
            $count   = count( $closers );
            if ( $count >= 4 ) {
                // Prefer an <h2> near the middle so the image sits at a section break.
                $mid_index = intval( floor( $count / 2 ) );
                $insert_pos = $closers[ $mid_index ][1] + strlen( $closers[ $mid_index ][0] );

                // Try to snap to the next <h2> at or after the midpoint for a cleaner break.
                if ( preg_match( '/<h2[ >]/i', $content, $h2m, PREG_OFFSET_CAPTURE, $insert_pos ) ) {
                    $insert_pos = $h2m[0][1];
                }
                return substr( $content, 0, $insert_pos ) . $html . substr( $content, $insert_pos );
            }
        }
        // Too short to split sensibly: append at the end.
        return $content . $html;
    }

    private function set_featured_image_from_url( $image_url, $post_id, $title, $keyword, $image_filename = '' ) {
        // SSRF guard: only sideload images from the allowlisted CDN / first-party hosts.
        if ( ! $this->is_allowed_image_url( $image_url ) ) {
            return false;
        }

        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        // Download the image to a temp file (request pinned: no redirects + reject unsafe IPs).
        $tmp = $this->download_image_to_temp( $image_url );

        if ( is_wp_error( $tmp ) ) {
            return false;
        }

        // Determine file extension from URL or default to jpg
        $ext  = 'jpg';
        $path = wp_parse_url( $image_url, PHP_URL_PATH );
        if ( $path ) {
            $info = pathinfo( $path );
            if ( ! empty( $info['extension'] ) ) {
                $ext = strtolower( $info['extension'] );
            }
        }

        // Build a clean Latin filename. Prefer the AI-provided Latin image_filename,
        // then the keyword, then a generic fallback. sanitize_title on non-Latin text
        // (Greek, Arabic, etc.) produces long percent-encoded hex strings; those happen
        // to contain a-z0-9 so a naive check passes. is_clean_slug() rejects hex-like
        // junk and anything without real word characters.
        $slug = sanitize_title( $image_filename );
        if ( ! $this->is_clean_slug( $slug ) ) {
            $slug = sanitize_title( $keyword );
        }
        if ( ! $this->is_clean_slug( $slug ) ) {
            $slug = 'article-image-' . $post_id;
        }
        // Guard against an over-long filename
        $slug = substr( $slug, 0, 80 );

        $filename = $slug . '.' . $ext;

        $file_array = array(
            'name'     => $filename,
            'tmp_name' => $tmp,
        );

        // Upload to media library and attach to post
        $attachment_id = media_handle_sideload( $file_array, $post_id, $title );

        // Clean up temp file if something went wrong
        if ( is_wp_error( $attachment_id ) ) {
            wp_delete_file( $tmp );
            return false;
        }

        // Set alt text to primary keyword for SEO
        if ( $keyword ) {
            update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $keyword ) );
        }

        return $attachment_id;
    }
}
