<?php

class BCC_Login_Feed {
    // The most items a feed gives at once when "max-results" asks for more. Each item can render its page (its full
    // text for <content:encoded>), so an unlimited number let one request run until PHP's time limit. The widgets' sync
    // asks for 50 at a time and pages with "page". A site can change it with the bcc_login_feed_max_results filter,
    // which takes a positive number: -1 does not mean "no limit" here, it keeps MAX_RESULTS, as does any value below 1.
    // The limit is never below the number the feed gives without "max-results" (see max_results()).
    const MAX_RESULTS = 100;

    private BCC_Login_Settings $_settings;
    private BCC_Login_Client $_client;

    function __construct( BCC_Login_Settings $settings, BCC_Login_Client $client ) {
        $this->_settings = $settings;
        $this->_client = $client;
        add_action( 'pre_get_posts', array( $this, 'add_paging_support') );
        add_filter('the_excerpt_rss', array( $this, 'add_image_to_rss' ));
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

            // Check for the "updated-min" parameter and modify the query. An empty one is left out: DateTime reads ''
            // as now, which gave an empty feed. A value that isn't a date, or a list (updated-min[]=..., which
            // sanitize_text_field() makes ''), is left out too, so the feed gives every item: that misses nothing for a
            // sync, where refusing the request would make it get none. A response header says it was left out.
            if ( isset( $_GET['updated-min'] ) && ! is_string( $_GET['updated-min'] ) ) {
                $this->updated_min_ignored( $query );
            }
            $updated_min = isset( $_GET['updated-min'] ) ? sanitize_text_field( $_GET['updated-min'] ) : '';
            if ( '' !== $updated_min ) {
                // PHP reads a "+" in a query string as a space, so in an RFC 3339 or RFC 2822 date whose "+" wasn't
                // sent as %2B the offset arrives after a space: "2026-06-01T02:00:00 02:00", which DateTime can't read,
                // or "2026-06-01T02:00:00 0200", which it reads as the year 0200. Only in those two formats, and only
                // when the offset (hours 00 to 14) ends the value, is the space put back as "+". Anything else, such as
                // a year after the time in "Mon Jun 1 00:00:00 2026", is read as before.
                $updated_min = preg_replace(
                    '/^(\d{4}-\d{2}-\d{2}[Tt ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?|(?:[A-Za-z]{3}, )?\d{1,2} [A-Za-z]{3} \d{4} \d{2}:\d{2}(?::\d{2})?) ((?:0\d|1[0-4])(?::?[0-5]\d)?)$/',
                    '$1+$2',
                    $updated_min
                );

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
                } else {
                    $this->updated_min_ignored( $query );
                }
            }

            // Check for the "max-results" parameter and modify the number of posts, up to max_results(). A number
            // below 1 is left out: WordPress reads a negative one as its absolute value, which got past the limit.
            if ( isset( $_GET['max-results'] ) && is_numeric( $_GET['max-results'] ) ) {
                $max_results = (int) $_GET['max-results'];
                if ( $max_results > 0 ) {
                    $query->set( 'posts_per_rss', min( $max_results, $this->max_results( $query ) ) );
                }
            }

            // Check if the "page" parameter exists in the URL. A number below 1 is left out: WordPress reads a negative
            // "paged" as its absolute value, so -3 gave page 3.
            if ( isset( $_GET['page'] ) && is_numeric( $_GET['page'] ) ) {
                $page = (int) $_GET['page'];
                if ( $page > 0 ) {
                    // Set the 'paged' parameter to the value of the 'page' parameter
                    $query->set( 'paged', $page );
                }
            }
        }
    }

    // The most items "max-results" can ask for: MAX_RESULTS, or a positive number from the bcc_login_feed_max_results
    // filter (anything else, like -1 or a callback without a return, keeps MAX_RESULTS). Never below the number the
    // feed gives without "max-results": the query's own page size (the attachments feed sets 50), else the site's
    // "Syndication feeds show the most recent" setting. So asking for more items never gives fewer than asking for none.
    private function max_results( $query ) {
        $limit = (int) apply_filters( 'bcc_login_feed_max_results', self::MAX_RESULTS );
        if ( $limit < 1 ) {
            $limit = self::MAX_RESULTS;
        }
        $without = (int) $query->get( 'posts_per_rss' );
        if ( $without < 1 ) {
            $without = (int) get_option( 'posts_per_rss' );
        }
        return max( $limit, $without );
    }

    // Tells the caller that "updated-min" wasn't a date and was left out, so the feed gives every item, as if all had
    // changed since then. Only for the feed's own query (not a feed query that a page runs), and only before anything
    // has been sent.
    private function updated_min_ignored( $query ) {
        if ( $query->is_main_query() && ! headers_sent() ) {
            header( 'X-BCC-Feed-Warning: updated-min is not a date and was ignored' );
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
