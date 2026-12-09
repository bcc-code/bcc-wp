<?php

class BCC_Login_Feed {
    // Where an item without a description gets the page's text: put in by mark_missing_description(), replaced by
    // describe_from_page().
    const DESCRIPTION_MARKER = '<!--bcc-login-description-->';

    /** @var array|null The page's text for the marker in the item's excerpt: the post's ID and the text. */
    private $page_text_for = null;

    private BCC_Login_Settings $_settings;
    private BCC_Login_Client $_client;

    function __construct( BCC_Login_Settings $settings, BCC_Login_Client $client ) {
        $this->_settings = $settings;
        $this->_client = $client;
        add_action( 'pre_get_posts', array( $this, 'add_paging_support') );
        add_filter('the_excerpt_rss', array( $this, 'add_image_to_rss' ));
        add_filter( 'the_excerpt_rss', array( $this, 'mark_missing_description' ), 9 );
        add_filter( 'the_excerpt_rss', array( $this, 'describe_from_page' ), 20 );
        add_filter( 'the_category_rss', array( $this, 'add_internal_category_to_member_items'), 10, 2 ); 
        // Runs before the visibility filter (priority 10), so that filter decides on
        // the post types this feed lists rather than the post type named in its URL.
        add_action('pre_get_posts', array( $this,'include_custom_post_types_in_feed'), 9);
        add_filter( 'rss2_ns', array( $this, 'add_custom_bcc_namespace'));
        add_filter( 'rss2_item', array( $this, 'add_custom_elements_to_items')); 
    }



    function add_paging_support( $query ) {
        // Only target feed queries
        if ( $query->is_feed()) {

            // Check for the "updated-min" parameter and modify the query
            if ( isset( $_GET['updated-min'] ) ) {
                $updated_min = sanitize_text_field( $_GET['updated-min'] );

                // Parse RFC3339 date-time and convert to GMT
                try {
                    $date = new DateTime( $updated_min );
                    $date->setTimezone( new DateTimeZone('UTC') ); // Convert to UTC (GMT)
                    $updated_min_gmt = $date->format('Y-m-d H:i:s'); // Convert to WordPress-readable format (Y-m-d H:i:s)
                } catch (Exception $e) {
                    // Handle parsing error (invalid date format)
                    $updated_min_gmt = false;
                }

                if ( $updated_min_gmt ) {
                    $query->set('date_query', array(
                        array(
                            'column' => 'post_modified_gmt', // Use post modified date
                            'after'  => $updated_min_gmt, // Date after the 'updated-min' value (in GMT)
                            'inclusive' => true,
                        ),
                    ));
                }
            }

            // Check for the "max-results" parameter and modify the number of posts
            if ( isset( $_GET['max-results'] ) && is_numeric( $_GET['max-results'] ) ) {
                $max_results = (int) $_GET['max-results'];
                $query->set('posts_per_rss', $max_results);
            }

            // Check if the "page" parameter exists in the URL
            if ( isset( $_GET['page'] ) && is_numeric( $_GET['page'] ) ) {
                $page = (int) $_GET['page'];
                
                // Set the 'paged' parameter to the value of the 'page' parameter
                $query->set( 'paged', $page );
            }
        }
    }
    

    function add_custom_bcc_namespace() {
        echo 'xmlns:bcc="https://developer.bcc.no/bcc-widgets/integration/news" ';
    }

    // Allow post_types to be specified via query string
    function include_custom_post_types_in_feed($query) {
        // Check if it's the main query and a feed
        if ($query->is_main_query() && $query->is_feed()) {

            // Default post types if no query string is provided
            $post_types = array('post');

            // Check if the 'post_types' query parameter exists in the URL
            if (isset($_GET['post_types'])) {
                // Get the post types from the query string and split them by comma.
                // WP_Query sanitizes post types in parse_query(), before
                // 'pre_get_posts', so not the ones set here: sanitize them the same
                // way and - as WordPress does for a post type in the URL - accept
                // only publicly viewable ones. Reusable blocks (core's and Flatsome's
                // UX Blocks) and contact forms are left out even where a theme makes
                // them public (as bcc-forbund does): they aren't content, and a form
                // holds its mail settings, addresses included.
                $requested  = is_string($_GET['post_types']) ? explode(',', wp_unslash($_GET['post_types'])) : array();
                $post_types = array_diff(array_map('sanitize_key', $requested), array('wp_block', 'blocks', 'wpcf7_contact_form'));
                $post_types = array_values(array_unique(array_filter($post_types, 'is_post_type_viewable')));

                // None of them can be listed: an empty feed, as an unknown post type
                // gave before, rather than the posts.
                if (empty($post_types)) {
                    $post_types = array('post');
                    $query->set('post__in', array(0));
                }
            }

            // Modify the query to include the specified post types
            $query->set('post_type', $post_types);
        }
    }


    function add_image_to_rss($content) {
        global $post;
        if ( has_post_thumbnail( $post->ID ) )
            $content = '<div>' . get_the_post_thumbnail( $post->ID, 'large') . '</div>' . $content;
        return $content;
    }

    // A page built with a page builder (Flatsome's UX Builder on event.bcc.no), or with blocks WordPress leaves out of
    // excerpts, has no text of its own for an excerpt. Without one written for it, WordPress makes the feed's
    // <description> from the post's text with the shortcodes and those blocks taken out (wp_trim_excerpt), and nothing
    // is left: such pages had an empty description, so the widgets' search showed their address instead. The
    // description is then made from the page as it renders, shortened as WordPress shortens excerpts.
    //
    // In two steps, around the other the_excerpt_rss filters (add_image_to_rss, Yoast's RSS footer and TranslatePress,
    // all at 10):
    // - At 9, before they add anything, an item whose excerpt has no words and that has no excerpt of its own with words
    //   gets its page's text made, and a marker in place of the excerpt (at most a "&nbsp;" left between shortcodes).
    //   Not attachments: their text is their caption and description. An item whose page has no text either gets no
    //   marker, so its description is as WordPress makes it: Yoast's wpautop() would have left an empty paragraph
    //   where a marker was.
    // - At 20, the marker is replaced with the text, so the image and Yoast's footer stay around it, and
    //   TranslatePress, which translates the page's text as it renders (see page_text()), doesn't translate it again.
    //   If a filter in between dropped the marker, the description stays as WordPress made it.
    //
    // A feed set to summaries (rss_use_excerpt) gets it too: WordPress shows any other post's first words there.
    function mark_missing_description( $excerpt ) {
        $post = get_post();
        if ( ! is_feed()
            || ! $post instanceof WP_Post
            || 'attachment' === $post->post_type
            || $this->has_words( $post->post_excerpt )
            || $this->has_words( $excerpt ) ) {
            return $excerpt;
        }

        $text = $this->page_text();
        if ( '' === $text ) {
            return $excerpt;
        }

        // Core's ent2ncr() (at 8) and convert_chars() (at 10) run on the excerpt, so they run on the text too. The feed
        // puts the description in a CDATA section, which "]]>" in the page's text would end.
        $this->page_text_for = array( $post->ID, str_replace( ']]>', ']]&gt;', convert_chars( ent2ncr( $text ) ) ) );
        return self::DESCRIPTION_MARKER;
    }

    function describe_from_page( $excerpt ) {
        $for                 = $this->page_text_for;
        $this->page_text_for = null;
        if ( null === $for || false === strpos( $excerpt, self::DESCRIPTION_MARKER ) ) {
            return $excerpt;
        }

        return str_replace( self::DESCRIPTION_MARKER, get_the_ID() === $for[0] ? $for[1] : '', $excerpt );
    }

    // The start of the item's page as text, shortened as WordPress shortens excerpts, or '' when it has no words.
    //
    // The page renders as for <content:encoded>: get_the_content_feed() runs the_content, with bcc-login's block
    // visibility, then the_content_feed, where TranslatePress translates it. Left out of this render:
    // - the images' srcset and lazy loading, as wp_trim_excerpt() leaves them out: the tags are stripped, and in a feed
    //   with the full text the page renders again for <content:encoded>. The filter is put back as wp_trim_excerpt()
    //   puts it back, so it then runs after the other the_content filters at its priority (12);
    // - Yoast's RSS footer, which Yoast adds to the content as well as to the excerpt: the excerpt has it already, and a
    //   page without text would get only the footer.
    // Unlike wp_trim_excerpt(), this render runs the page's shortcodes and blocks. One that lists other posts and doesn't
    // reset the post after it leaves the item on another post, and the rest of the item (its visibility and groups, its
    // <content:encoded>) would be that post's: the item's post is put back.
    private function page_text() {
        $item_post    = $GLOBALS['post'] ?? null;
        $no_footer    = function () {
            return false;
        };
        $content_tags = has_filter( 'the_content', 'wp_filter_content_tags' );
        add_filter( 'wpseo_include_rss_footer', $no_footer, PHP_INT_MAX );
        if ( false !== $content_tags ) {
            remove_filter( 'the_content', 'wp_filter_content_tags', $content_tags );
        }
        try {
            $html = get_the_content_feed( $this->feed_type() );
        } finally {
            if ( false !== $content_tags ) {
                add_filter( 'the_content', 'wp_filter_content_tags', $content_tags );
            }
            remove_filter( 'wpseo_include_rss_footer', $no_footer, PHP_INT_MAX );
            if ( $item_post instanceof WP_Post && ( $GLOBALS['post'] ?? null ) !== $item_post ) {
                $GLOBALS['post'] = $item_post;
                setup_postdata( $item_post );
            }
        }

        // What isn't prose goes, with its contents: styles and scripts (Flatsome's pages start with a style block),
        // forms (a contact form's labels and options), and players and embeds (a video's fallback link). A button
        // outside a form stays: an accordion's question is one. An element can close itself (an icon's <svg/>), and
        // can hold another of its kind (an <svg> in an <svg>): the innermost go first, until none are left. One that
        // isn't closed stays, and its tags are stripped. A custom element such as <form-row> isn't one of these.
        $not_prose = 'style|script|noscript|template|form|select|textarea|video|audio|iframe|object|svg|canvas';
        $html      = preg_replace( '@<(?:' . $not_prose . ')(?![-\w])[^>]*/>@i', ' ', $html );
        $element   = '@<(' . $not_prose . ')(?![-\w])[^>]*+>(?:[^<]++|<(?!/?\1(?![-\w])))*+</\1\s*>@i';
        for ( $i = 0; null !== $html && $i < 10; $i++ ) {
            $html = preg_replace( $element, ' ', $html, -1, $removed );
            if ( 0 === $removed ) {
                break;
            }
        }
        // A space before the tags of blocks and <br>, or words they separate run together ("MOSS<br>E-post" read
        // "MOSSE-post"), and before links, buttons, labels, fields and images (two buttons side by side read
        // "PåmeldingProgram"). None before other inline tags: "<b>B</b>CC" stays "BCC".
        $blocks = 'br|hr|p|div|h[1-6]|ul|ol|li|dl|dt|dd|table|thead|tbody|tfoot|tr|th|td|caption|section|article|aside'
            . '|header|footer|nav|main|blockquote|figure|figcaption|pre|address|details|summary|fieldset|legend';
        $html   = null === $html ? null : preg_replace(
            '@<(?=(?:/?(?:' . $blocks . ')|a|button|label|input|img)(?![-\w]))@i',
            ' <',
            $html
        );
        if ( null === $html ) {
            return '';
        }

        // A no-break space counts as a space: wp_trim_words() counts words between spaces, and text pasted from Word can
        // have one between every word. Addresses on their own aren't prose, such as a link that shows its URL: they end
        // at a space, so no-break spaces are made spaces first.
        $text = str_ireplace( array( '&nbsp;', '&#160;', '&#xa0;', "\u{a0}" ), ' ', wp_strip_all_tags( $html ) );
        $text = preg_replace( '@\bhttps?://\S+@i', ' ', $text );

        $excerpt_length = (int) apply_filters( 'excerpt_length', (int) _x( '55', 'excerpt_length' ) );
        $excerpt_more   = apply_filters( 'excerpt_more', ' [&hellip;]' );
        $text           = wp_trim_words( (string) $text, $excerpt_length, $excerpt_more );

        return $this->has_words( $text ) ? $text : '';
    }

    // The feed being made, named as do_feed() names it: without the underscores it can start with, and "feed" in the
    // address is the default feed.
    private function feed_type() {
        $feed = (string) preg_replace( '/^_+/', '', (string) get_query_var( 'feed' ) );
        return ( '' === $feed || 'feed' === $feed ) ? get_default_feed() : $feed;
    }

    // Whether a text has a letter or a digit: a page-built page's excerpt can be just "&nbsp;" left between shortcodes.
    // A text that isn't valid UTF-8 counts as having words, and is left as it is.
    private function has_words( $text ) {
        return 0 !== preg_match( '/[\p{L}\p{N}]/u', html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' ) );
    }

    function add_internal_category_to_member_items($the_list, $type) {
        global $post;
        $result = '';
        $visibility = (int) get_post_meta( $post->ID, 'bcc_login_visibility', true );
        if (!$visibility) {
            $visibility = $this->_settings->default_visibility;
        }
        if ($visibility == BCC_Login_Visibility::VISIBILITY_MEMBER) {
            $result = $result . "<category>internal</category>";
        }
        return $result;
    }

    function add_custom_elements_to_items($the_list) {
       $this->add_visibility_and_groups_to_items($the_list); 
       $this->add_post_type_to_items($the_list);
       $this->add_original_language_to_items($the_list);
    }

    function add_visibility_and_groups_to_items($the_list) {
        global $post;
        $visibility = $this->_settings->default_visibility;

        if ( $bcc_login_visibility = (int) get_post_meta( $post->ID, 'bcc_login_visibility', true ) ) {
            $visibility = $bcc_login_visibility;
        }

        if ( !empty($this->_settings->site_groups)) {
            // Get groups that are checked on post
            $post_target_groups = get_post_meta($post->ID, 'bcc_groups', false);
            $post_visibility_groups = get_post_meta($post->ID, 'bcc_visibility_groups', false);

            // Make sure posts with a group set don't have public visibility
            if ( !empty($post_target_groups) || !empty($post_visibility_groups) )
            {
                if ($visibility == BCC_Login_Visibility::VISIBILITY_PUBLIC) {
                    $visibility = BCC_Login_Visibility::VISIBILITY_SUBSCRIBER;
                }
            }
        }

        $this->add_visibility_to_items($the_list, $visibility);
        $this->add_groups_to_items($the_list, $visibility);
    }

    // Include basic visibility settings in feed: 
    // - public (no authentication required)
    // - user (requires authentication)
    // - internal:{district name} (requires affiliation with organization in specified district)
    function add_visibility_to_items($the_list, $visibility) {
        if ($visibility == BCC_Login_Visibility::VISIBILITY_PUBLIC) {
            echo "<bcc:visibility>public</bcc:visibility>\n"; 
        } else if ($visibility == BCC_Login_Visibility::VISIBILITY_SUBSCRIBER) {
            echo "<bcc:visibility>user</bcc:visibility>\n"; 
        } else if ($visibility == BCC_Login_Visibility::VISIBILITY_MEMBER) {
            echo "<bcc:visibility>internal:" . $this->_settings->member_organization_name . "</bcc:visibility>\n"; 
        }
    }
    
    // Include group uid for each group that the post is targeted at or visible for
    // E.g.:
    // <bcc:targetGroup>d4c434a7-504a-4246-9a10-def7dbfa982c</bcc:targetGroup>
    // <bcc:visibilityGroup>d4c434a7-504a-4246-9a10-def7dbfa982c</bcc:visibilityGroup>
    // <bcc:visibilityGroup>25f5bc4d-48e0-4a6e-bf05-6b2a15d70861</bcc:visibilityGroup>
    function add_groups_to_items($the_list, $visibility) {
        global $post;
        $result = '';

        if ( !empty($this->_settings->site_groups) || !empty($this->_settings->full_content_access_groups) ) {
            $post_target_groups = get_post_meta($post->ID, 'bcc_groups', false);
            $post_visibility_groups = get_post_meta($post->ID, 'bcc_visibility_groups', false);

            if ($visibility == BCC_Login_Visibility::VISIBILITY_PUBLIC) {
                return; // No groups for public posts
            }

            // Target Groups: the primary groups that the KPIs are measured for
            if (is_array($post_target_groups)) {
                foreach ($post_target_groups as $group) {
                    $result .= "\t\t<bcc:targetGroup>" . $this->escape_xml($group) . "</bcc:targetGroup>\n";
                }
            }

            // Visibility Groups: the secondary groups which can view the post
            if (is_array($post_visibility_groups) && count($post_visibility_groups)) {
                $visibility_groups = $this->_settings->array_union($post_visibility_groups, $this->_settings->full_content_access_groups);

                foreach ($visibility_groups as $group) {
                    $result .= "\t\t<bcc:visibilityGroup>" . $this->escape_xml($group) . "</bcc:visibilityGroup>\n";
                }
            }
        }

        echo $result;
    }

    // Include post type element (e.g. <bcc:type>post</bcc:type>)
    function add_post_type_to_items($the_list) {
        global $post;
        echo "\t\t<bcc:type>" . $post->post_type . "</bcc:type>\n";
    }

    function escape_xml($string) {
        return htmlspecialchars($string, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    // Add meta data relating to the orginal post (language). If this is the orginal,
    // then the values will match the Guid, Url on the current item.
    // Example:
    // <bcc:translatedFrom language="no" guid="https://bcc.no/?p=2343" url="https://bcc.no/en-eller-annen-artikkel" title="Hello verden!" />
    function add_original_language_to_items($the_list) {
        global $post;
        $post_type = get_post_type( $post );
        $post_id = $post->ID;
        
        $wpml_installed = defined('ICL_SITEPRESS_VERSION');

        // 4. Handle multilingual posts (in WMPL)
        if ($wpml_installed) {
            // WPML is installed and active.

            // Get default language for site
            $current_language = apply_filters( 'wpml_current_language', null );

            // Check if post has been translated
            $has_translations = apply_filters('wpml_element_has_translations', '', $post_id, $post_type);
            if ($has_translations) {

                $is_multilinguage_post = true;
                $trid = apply_filters('wpml_element_trid', NULL, $post_id, 'post_' . $post_type);
                $translations = apply_filters('wpml_get_element_translations', NULL, $trid, 'post_' . $post_type);

                foreach ($translations as $lang_code => $details) {
                    if ($details->element_id == $post_id) {
                        continue; // Current translation is the original language
                    }

                    if ($details->original == "1") {
                        // Another language is original
                        $original_post = get_post($details->element_id); // Get post object by ID

                        // Only point to the original when it's published with the same audience
                        // as this item. WPML copies those settings to translations, but where they
                        // differ, the reader may not be allowed to see the original's title or link.
                        if ( ! $original_post || 'publish' !== $original_post->post_status || ! $this->has_same_audience( $post_id, $original_post->ID ) ) {
                            break;
                        }

                        $original_post_guid = $original_post->guid; // Extract the GUID
                        do_action('wpml_switch_language', $lang_code);
                        $original_post_permalink = get_permalink($details->element_id);
                        do_action('wpml_switch_language', $current_language);

                        echo "\t\t<bcc:translatedFrom language=\"" . $lang_code . "\" guid=\"" . $this->escape_xml($original_post_guid) . "\" url=\"" . $this->escape_xml($original_post_permalink) . "\" title=\"" . $this->escape_xml($original_post->post_title) . "\"/>\n";

                        break;
                    }
                }
            }
        }

    }

    /**
     * Whether two posts have the same audience: visibility and groups.
     *
     * @param int $post_id
     * @param int $other_post_id
     * @return bool
     */
    private function has_same_audience( $post_id, $other_post_id ) {
        foreach ( array( 'bcc_login_visibility', 'bcc_groups', 'bcc_visibility_groups' ) as $meta_key ) {
            $values       = (array) get_post_meta( $post_id, $meta_key, false );
            $other_values = (array) get_post_meta( $other_post_id, $meta_key, false );

            sort( $values );
            sort( $other_values );

            if ( $values != $other_values ) {
                return false;
            }
        }

        return true;
    }
}
