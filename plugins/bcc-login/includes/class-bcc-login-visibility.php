<?php

class BCC_Login_Visibility {

    private BCC_Login_Settings $_settings;
    private BCC_Login_Client $_client;
    private BCC_Coreapi_Client $_coreapi;

    public const VISIBILITY_PUBLIC_ONLY = -1;
    public const VISIBILITY_DEFAULT = 0;
    public const VISIBILITY_PUBLIC = 1;
    public const VISIBILITY_SUBSCRIBER = 2;
    public const VISIBILITY_MEMBER = 3;

    private const POST_VISIBILITY_GROUPS_IMPLEMENTATION_DATE = '2025-12-15 20:00:00';

    // The query vars the query filters set to pass state between their hooks.
    private const INTERNAL_QUERY_VARS = array(
        'bcc_login_visibility_filter_added',
        'bcc_login_visibility_rules',
        'bcc_login_unsupported_post_types',
        'bcc_login_skipped_unsupported',
    );

    // A mapping of role -> level.
    private $levels = array(
        'bcc-login-member' => self::VISIBILITY_MEMBER,
        'subscriber'       => self::VISIBILITY_SUBSCRIBER,
        'public'           => self::VISIBILITY_PUBLIC,
        'public-only'      => self::VISIBILITY_PUBLIC_ONLY
    );

    // A mapping of level -> title.
    private $titles = array(
        self::VISIBILITY_PUBLIC => 'Public',
        self::VISIBILITY_SUBSCRIBER => 'Logged In',
        self::VISIBILITY_MEMBER => 'Members',
        self::VISIBILITY_PUBLIC_ONLY => 'Not Logged In',
    );

    private $visibility_post_types = array( 'post', 'page', 'attachment', 'nav_menu_item' );
    private $post_types_allowing_filtering = array( 'post', 'page' );

    /** @var bool Whether the query filters stand aside, while 'get_post_by_url()' looks a post up. */
    private $_finding_post_by_url = false;

    /** @var int|null Per-request cache for the visitor's level. */
    private $_request_user_level = null;

    /** @var string[]|null Per-request cache for the visitor's groups. */
    private $_request_user_groups = null;

    /** @var string[] The groups 'get_current_user_groups()' loaded, and for which person UID. */
    private $_current_user_groups = array();
    private $_current_user_groups_for = null;

    function __construct( BCC_Login_Settings $settings, BCC_Login_Client $client, BCC_Coreapi_Client $groups ) {
        $this->_settings = $settings;
        $this->_client = $client;
        $this->_coreapi = $groups;

        add_action( 'init', array( $this, 'on_init' ) );
        add_action( 'wp_loaded', array( $this, 'register_block_attributes' ) );
        add_action( 'template_redirect', array( $this, 'on_template_redirect' ), 0 );
        // Both while WPML has the REST request's language set (from priority 10
        // before the route's callback until priority 10 after it), so the posts
        // checked are the ones the route serves.
        add_filter( 'rest_request_before_callbacks', array( $this, 'filter_rest_single_post' ), 20, 3 );
        add_filter( 'rest_request_after_callbacks', array( $this, 'filter_rest_yoast_head' ), 5, 3 );
        add_action( 'rest_api_init', array( $this, 'on_rest_api_init' ) );
        add_filter( 'rest_post_search_query', array( $this, 'filter_rest_post_search' ), PHP_INT_MAX );
        add_filter( 'embed_oembed_html', array( $this, 'filter_embed_html' ), 10, 2 );

        add_action( 'added_post_meta', array( $this, 'on_meta_saved' ), 10, 4 );
        add_action( 'updated_post_meta', array( $this, 'on_meta_saved' ), 10, 4 );
        add_action( 'enqueue_block_editor_assets', array( $this, 'on_block_editor_assets' ) );
        add_action( 'pre_get_posts', array( $this, 'filter_pre_get_posts' ) );
        add_filter( 'posts_where', array( $this, 'filter_posts_where' ), 10, 2 );
        add_filter( 'the_posts', array( $this, 'filter_the_posts' ), 20, 2 );
        add_action( 'pre_get_posts', array( $this, 'recheck_unsupported_query' ), PHP_INT_MAX );
        add_filter( 'searchwp\query\mods', array( $this, 'filter_searchwp_mods' ), 10, 2 );
        add_filter( 'searchwp\query', array( $this, 'filter_searchwp_query' ), 10, 2 );
        add_filter( 'wp_get_nav_menu_items', array( $this, 'filter_menu_items' ), 20, 3 );
        add_filter( 'render_block', array( $this, 'on_render_block' ), 10, 2 );
        add_filter( 'get_the_excerpt', array( $this, 'on_get_the_excerpt' ), 9, 2 );

        add_action( 'wp_nav_menu_item_custom_fields', array( $this, 'on_render_menu_item' ), 0, 5 );
        add_action( 'wp_update_nav_menu_item', array( $this, 'on_update_menu_item' ), 10, 3 );

        add_action( 'quick_edit_custom_box', array( $this, 'quick_edit_fields'), 10, 2 );
        add_action( 'save_post', array( $this, 'bcc_quick_edit_save' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'bcc_enqueue_visibility_scripts' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'bcc_enqueue_quick_edit_scripts' ) );

        add_shortcode( 'filtering_groups', array( $this, 'get_filtering_groups_list' ) );
        add_shortcode( 'post_group_tags_widget', array( $this, 'post_group_tags_widget' ) );
        add_shortcode( 'get_bcc_group_name', array( $this, 'get_bcc_group_name_by_id' ) );
        add_shortcode( 'bcc_my_roles', array( $this, 'bcc_my_roles_for_widget' ) );
        add_shortcode( 'bcc_get_all_my_roles', array( $this, 'bcc_get_all_my_roles' ) );
        add_shortcode( 'has_bcc_role_with_full_content_access', array( $this, 'has_bcc_role_with_full_content_access' ) );
        add_shortcode( 'bcc_magic_link', array( $this, 'bcc_magic_link' ) );

        add_action( 'add_meta_boxes', array( $this, 'add_visibility_meta_box_to_attachments' ) );
        add_action( 'attachment_updated', array( $this, 'save_visibility_to_attachments' ), 10, 3 );
    }

    /**
     * Registers the `bcc_login_visibility` meta for posts and pages.
     */
    function on_init() {
        $this->visibility_post_types = apply_filters( 'visibility_post_types_filter', $this->visibility_post_types );
        $this->post_types_allowing_filtering = apply_filters( 'post_types_for_filtering_target_groups', $this->post_types_allowing_filtering );

        foreach ( $this->visibility_post_types as $post_type ) {
            add_filter( "manage_{$post_type}_posts_columns", array( $this, 'add_post_audience_column' ) );
            add_action( "manage_{$post_type}_posts_custom_column", array( $this, 'populate_post_audience_column'), 10, 2 );

            register_post_meta( $post_type, 'bcc_login_visibility', array(
                'show_in_rest' => true,
                'single'       => true,
                'type'         => 'number',
                'default'      => self::VISIBILITY_DEFAULT,
            ) );

            register_post_meta( $post_type, 'bcc_groups', array(
                'show_in_rest' => true,
                'single'       => false,
                'type'         => 'string'
            ) );

            register_post_meta( $post_type, 'bcc_groups_email', array(
                'show_in_rest' => true,
                'single'       => true,
                'type'         => 'boolean',
                'default'      => true,
            ) );

            register_post_meta( $post_type, 'bcc_visibility_groups', array(
                'show_in_rest' => true,
                'single'       => false,
                'type'         => 'string'
            ) );

            register_post_meta( $post_type, 'bcc_visibility_groups_email', array(
                'show_in_rest' => true,
                'single'       => true,
                'type'         => 'boolean',
                'default'      => false,
            ) );

            register_post_meta( $post_type, 'sent_notifications', array(
                'show_in_rest' => [
                    'schema' => [
                        'type'  => 'array',
                        'items' => [
                            'type'       => 'object',
                            'properties' => [
                                'id' => ['type' => 'string'],
                                'type' => ['type' => 'string'],

                                'date' => [
                                    'type'   => 'string',
                                    'format' => 'date-time', // ISO-8601 like 2025-12-12T09:15:00Z
                                ],

                                'refresh_date' => [
                                    'type'   => 'string',
                                    'format' => 'date-time', // ISO-8601 like 2025-12-12T09:15:00Z
                                ],
                                'notification_groups' => [
                                    'type'  => 'array',
                                    'items' => [
                                        'type' => 'string',
                                    ],
                                ],
                                'total' => ['type' => 'number'],
                                'sent' => ['type' => 'number'],
                                'delivered' => ['type' => 'number'],
                                'error' => ['type' => 'number'],
                            ],
                            'required' => [ 'date' ],
                        ],
                    ],
                ],
                'single'            => true,
                'type'              => 'array',
                'default'           => [],
            ) );
        }
    }

    /**
     * Registers the `bccLoginVisibility` attribute server-side to make
     * the `<ServerSideRender />` component render correctly in the Block Editor.
     */
    function register_block_attributes() {
        $registered_blocks = WP_Block_Type_Registry::get_instance()->get_all_registered();

        foreach( $registered_blocks as $name => $block ) {
            $block->attributes['bccLoginVisibility'] = array(
                'type'    => 'number',
                'default' => self::VISIBILITY_DEFAULT,
            );

            $block->attributes['bccGroups'] = array(
                'type'    => 'array',
                'default' => array(),
            );
        }
    }

    /**
     * Redirects current user to login if the post requires a higher level.
     *
     * @return void
     */
    function on_template_redirect() {
        global $wp, $wp_query;

        if ($this->should_skip_auth()) {
            return;
        }

        // Not content: bcc-login's own endpoints - only the names it serves, which
        // 'BCC_Login_Endpoints::serve_endpoint()' answers right after this, before
        // anything else the URL asks for is rendered. They also answer when the
        // session has expired: a token endpoint then returns '', which a widget's
        // fetch can handle, rather than redirecting it to the login.
        if ( in_array( get_query_var( 'bcc-login' ), BCC_Login_Endpoints::ENDPOINTS, true ) ) {
            return;
        }

        $visited_url = add_query_arg( $wp->query_vars, home_url( $wp->request ) );

        // Include magic link token from URL to the visited URL
        $token_name = 'bcc_mt';
        $param_token = isset($_GET[$token_name]) ? sanitize_text_field(wp_unslash($_GET[$token_name])) : '';

        if ( $param_token ) {
            $visited_url = add_query_arg( $token_name, $param_token, $visited_url );
        }

        $session_is_valid = $this->_client->is_session_valid();

        // Initiate new login if session has expired. Its tokens are kept: if they only couldn't be read
        // (e.g. the object cache was briefly unavailable), they're still there for the next request.
        if ( is_user_logged_in() && !$session_is_valid ) {
            $this->_client->end_login( false );
            wp_safe_redirect( wp_login_url($visited_url) );
            exit;
        }

        // Show everything to editors
        if ( current_user_can( 'edit_posts' ) ) {
            if ($param_token) {
                // Clean URL if token is also present
                if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
                nocache_headers();

                wp_safe_redirect(remove_query_arg($token_name));
                exit;
            }

            return;
        }

        // Not content either: the site's robots.txt and favicon.ico. Not '?robots=1'
        // on another URL: what that renders is up to other handlers, core's
        // sitemaps for one.
        $is_robots = ( is_robots() || is_favicon() ) && in_array( $wp->request, array( 'robots.txt', 'favicon.ico' ), true );

        if ( $is_robots ) {
            return;
        }

        $post_id = 0;
        if ( is_home () ) {
            $post_id =  get_option('page_for_posts');
        } else if ( is_front_page() ) {
            $post_id =  get_option('page_on_front');
        }

        // Only a singular view has a post of its own. On an archive or a search
        // page 'get_post()' returns the first row of the result set, which the
        // visitor never asked for - gating on it sent anonymous searchers
        // straight to the login screen whenever a restricted article happened
        // to rank first.
        if ( $post_id ) {
            $post = get_post( $post_id );
        } elseif ( is_singular() ) {
            $post = get_post();
        } else {
            $post = null;
        }

        // A listing - archive, search, the posts page, a feed in a core format - is
        // served if it was filtered for the visitor and holds posts they may see.
        // Anything else falls back to the site's default visibility: an empty or
        // unfiltered listing (e.g. of a post type without visibility support), a
        // comment feed, whose comments aren't filtered, and views another handler
        // renders from a query of its own - feeds of other formats, trackbacks and
        // core's sitemaps.
        $is_core_feed = is_feed() && ! is_comment_feed()
            && in_array( get_query_var( 'feed' ), array( 'feed', 'rss', 'rss2', 'atom', 'rdf' ), true );
        $is_listing   = ( is_archive() || is_search() || is_home() || $is_core_feed )
            && ( ! is_feed() || $is_core_feed )
            && ! is_trackback()
            && ! get_query_var( 'sitemap' ) && ! get_query_var( 'sitemap-stylesheet' );

        if ( ! $post && $is_listing && $this->listing_has_visible_posts( $wp_query ) ) {
            return;
        }

        $level      = $this->_client->get_current_user_level();
        $visibility = (int)$this->_settings->default_visibility;        

        // Get visibility from current post
        if ($post) {
            $post_visibility = (int) get_post_meta( $post->ID, 'bcc_login_visibility', true );
            if ( $post_visibility ) {
                $visibility = $post_visibility;
            }
        }

        if ( $visibility && $visibility > $level ) {                
            if ( is_user_logged_in() ) {
                return $this->not_allowed_to_view_page($visited_url);
            } else {
                wp_safe_redirect( wp_login_url($visited_url) );
                exit;
            }
        }

        if (!$post) {
            return;
        }

        // Magic link access (cookie / token -> redirect)

        // 1) If we already have a cookie, verify it and allow
        $cookie_name = $token_name . '_' . (int) $post->ID;
        $cookie_token = isset($_COOKIE[$cookie_name]) ? (string) $_COOKIE[$cookie_name] : '';

        if ($cookie_token) {
            $claims = $this->bcc_verify_magic_token($cookie_token);

            if ($claims && $claims['post_id'] === (int) $post->ID) {
                if ($param_token) {
                    // Clean URL if token is also present
                    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
                    nocache_headers();
                
                    wp_safe_redirect(remove_query_arg($token_name));
                    exit;
                }

                // The page is only visible because of this cookie, so it must not end up in a page cache.
                if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
                nocache_headers();

                return; // Allow access without needing the query arg
            }
        }

        // 2) If token is present in URL, verify it, set cookie, then redirect to clean URL
        if ($param_token) {
            $claims = $this->bcc_verify_magic_token($param_token);

            if ($claims && $claims['post_id'] === (int) $post->ID) {
                if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
                nocache_headers();

                $exp    = (int) $claims['exp'];
                $secure = is_ssl();

                // PHP 7.3+ supports options array (recommended)
                if (PHP_VERSION_ID >= 70300) {
                    setcookie($cookie_name, $param_token, [
                        'expires'  => $exp,
                        'path'     => '/',
                        'secure'   => $secure,
                        'httponly' => true,
                        'samesite' => 'Lax',
                    ]);
                } else {
                    // Fallback (no SameSite support here)
                    setcookie($cookie_name, $param_token, $exp, '/', '', $secure, true);
                }

                wp_safe_redirect(remove_query_arg($token_name));
                exit;
            }
            else {
                return $this->incorrect_token_for_page();
            }
        }

        if ( !empty($this->_settings->site_groups) ) {
            $post_target_groups = get_post_meta($post->ID, 'bcc_groups', false);
            $post_visibility_groups = get_post_meta($post->ID, 'bcc_visibility_groups', false);

            if (!$post_target_groups && !$post_visibility_groups) {
                return;
            }

            if ( !is_user_logged_in() ) {
                wp_safe_redirect( wp_login_url($visited_url) );
                exit;
            }

            $user_groups = $this->get_current_user_groups();
            if (!$user_groups) {
                return $this->not_allowed_to_view_page($visited_url);
            }

            $visibility_groups = $this->_settings->array_union($post_target_groups, $post_visibility_groups);
            $visibility_groups = $this->_settings->array_union($visibility_groups, $this->_settings->full_content_access_groups);

            if (count(array_intersect($visibility_groups, $user_groups)) == 0)
            {
                return $this->not_allowed_to_view_page($visited_url);
            }
        }
    }

    /**
     * Whether a listing was filtered for the visitor and holds only posts they
     * may see. Posts of a type without visibility support pass the filter
     * unchecked, and their own pages fall back to the site's default visibility,
     * so a listing that holds any doesn't count.
     *
     * @param WP_Query $query
     * @return bool
     */
    private function listing_has_visible_posts( $query ) {
        if ( ! $query->get( 'bcc_login_visibility_filter_added' ) ) {
            return false;
        }

        $unsupported_post_types = (array) $query->get( 'bcc_login_unsupported_post_types' );
        $has_posts              = false;

        foreach ( (array) $query->posts as $post ) {
            if ( ! $post instanceof WP_Post ) {
                continue;
            }

            if ( in_array( $post->post_type, $unsupported_post_types, true ) ) {
                return false;
            }

            $has_posts = true;
        }

        return $has_posts;
    }

    /**
     * Refuses a single post over the REST API to a visitor who may not view the
     * post's own page.
     *
     * The routes in 'get_rest_requested_post()' load the post without a query,
     * so the query filters never see it, and they let anyone read a published
     * post: restricted posts were served to anonymous visitors. Runs before the
     * route's callback, so a refused post isn't rendered at all.
     *
     * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response
     * @param array           $handler
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_HTTP_Response|WP_Error|mixed
     */
    function filter_rest_single_post( $response, $handler, $request ) {
        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $post = $this->get_rest_requested_post( $handler, $request );

        if ( ! $post || $this->can_view_post( $post ) ) {
            return $response;
        }

        return $this->rest_forbidden();
    }

    /**
     * The post a REST API route serves on its own, if it's one of these: a
     * single post from the posts controllers (core's and their subclasses), or
     * the oEmbed data of a post ('/oembed/1.0/embed'), which holds its title,
     * author and featured image.
     *
     * @param array           $handler
     * @param WP_REST_Request $request
     * @return WP_Post|null
     */
    private function get_rest_requested_post( $handler, $request ) {
        $callback = $handler['callback'] ?? null;

        if ( ! is_array( $callback ) || 'get_item' !== ( $callback[1] ?? null ) ) {
            return null;
        }

        if ( ( $callback[0] ?? null ) instanceof WP_REST_Posts_Controller ) {
            // The post the controller serves: an 'id' in the query string
            // overrides the one in the route.
            return get_post( (int) $request['id'] );
        }

        if ( ( $callback[0] ?? null ) instanceof WP_oEmbed_Controller ) {
            return $this->get_post_by_url( $request['url'] );
        }

        return null;
    }

    /**
     * The post one of the site's URLs points to, found as WordPress finds the
     * post of an oEmbed ('WP_oEmbed_Controller::get_item()',
     * 'get_oembed_response_data_for_url()'), but whoever the visitor is.
     *
     * Unless a plugin such as WPML turns the URL into a post ID first,
     * 'url_to_postid()' finds the post with a query, which the query filters
     * would empty for a visitor who may not view the post - so nothing would be
     * left to refuse.
     *
     * @param string $url
     * @return WP_Post|null
     */
    private function get_post_by_url( $url ) {
        $this->_finding_post_by_url = true;

        try {
            $post_id = apply_filters( 'oembed_request_post_id', url_to_postid( $url ), $url );
        } finally {
            $this->_finding_post_by_url = false;
        }

        return $post_id ? get_post( $post_id ) : null;
    }

    /**
     * Refuses the head Yoast SEO's 'get_head' route ('/yoast/v1/get_head?url=')
     * returns for a post the visitor may not view: its title and description,
     * which Yoast takes from the content when there's no excerpt.
     *
     * Checked once Yoast has answered, on the post Yoast's own lookup finds for
     * the URL. A head that lookup can't place is refused rather than served, in
     * case a Yoast update reads the URL differently.
     *
     * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response
     * @param array           $handler
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_HTTP_Response|WP_Error|mixed
     */
    function filter_rest_yoast_head( $response, $handler, $request ) {
        $callback = $handler['callback'] ?? null;

        if (
            ! $response instanceof WP_REST_Response
            || 200 !== $response->get_status() // Yoast's 404 head says nothing about a post.
            || ! is_array( $callback )
            || ! is_a( $callback[0] ?? null, 'Yoast\WP\SEO\Routes\Indexables_Head_Route' )
            || 'get_head' !== ( $callback[1] ?? null )
            || current_user_can( 'edit_posts' )
        ) {
            return $response;
        }

        // As Indexables_Head_Route::get_head() and Indexable_Head_Action::for_url() do.
        $url  = esc_url_raw( utf8_uri_encode( (string) $request['url'] ) );
        $meta = false;

        if ( function_exists( 'YoastSEO' ) ) {
            $meta = trailingslashit( get_home_url() ) === $url
                ? YoastSEO()->meta->for_home_page()
                : YoastSEO()->meta->for_url( $url );
        }

        $indexable   = $meta ? $meta->indexable : null;
        $object_type = is_object( $indexable ) ? ( $indexable->object_type ?? null ) : null;

        // Not a post: an archive, a term, the home page listing the latest posts.
        if ( is_string( $object_type ) && 'post' !== $object_type ) {
            return $response;
        }

        $post = 'post' === $object_type ? get_post( (int) $indexable->object_id ) : null;

        if ( $post && is_post_publicly_viewable( $post ) && $this->can_view_post( $post ) ) {
            return $response;
        }

        return $this->rest_forbidden();
    }

    /**
     * The REST API's answer to a visitor who may not view a post: core's own
     * 401 when logged out, 403 when logged in.
     *
     * @return WP_Error
     */
    private function rest_forbidden() {
        return new WP_Error(
            'rest_forbidden',
            __( 'Sorry, you are not allowed to do that.' ),
            array( 'status' => rest_authorization_required_code() )
        );
    }

    /**
     * Whether the visitor may view a single post: the rules 'on_template_redirect()'
     * applies to the post's page, less the magic links, which only open the page.
     *
     * The visitor is the user WordPress authenticated. Over the REST API that
     * takes the REST nonce the site's own scripts send - without it, a member
     * counts as logged out, as in the API's post lists.
     *
     * @param WP_Post $post
     * @return bool
     */
    private function can_view_post( WP_Post $post ) {
        if ( current_user_can( 'edit_posts' ) ) {
            return true;
        }

        $visibility = (int) get_post_meta( $post->ID, 'bcc_login_visibility', true );
        if ( ! $visibility ) {
            $visibility = (int) $this->_settings->default_visibility;
        }

        if ( $visibility > $this->_client->get_current_user_level() ) {
            return false;
        }

        if ( empty( $this->_settings->site_groups ) ) {
            return true;
        }

        $post_groups = $this->_settings->array_union(
            get_post_meta( $post->ID, 'bcc_groups', false ),
            get_post_meta( $post->ID, 'bcc_visibility_groups', false )
        );

        if ( empty( $post_groups ) ) {
            return true;
        }

        $user_groups = is_user_logged_in() ? (array) $this->get_current_user_groups() : array();

        return ! empty( $user_groups ) && count( array_intersect(
            $this->_settings->array_union( $post_groups, $this->_settings->full_content_access_groups ),
            $user_groups
        ) ) > 0;
    }

    /**
     * Adds 'filter_rest_post_list()' to the REST API's post lists.
     *
     * @return void
     */
    function on_rest_api_init() {
        foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $post_type ) {
            add_filter( "rest_{$post_type}_query", array( $this, 'filter_rest_post_list' ), PHP_INT_MAX );
        }
    }

    /**
     * Applies the site's default visibility to a REST API post list of a post type
     * without visibility support: empties it for visitors below that visibility.
     *
     * The query filters let those post types through unchecked - their posts have
     * no visibility of their own - so the lists showed every post to anyone, while
     * their pages, archives and single posts over the API fall back to the site's
     * default visibility. Runs last, so no other filter widens the list again.
     *
     * @param array $args
     * @return array
     */
    function filter_rest_post_list( $args ) {
        $post_type = $args['post_type'] ?? '';

        // Post types with visibility support are filtered in 'filter_pre_get_posts()',
        // menu items in 'filter_menu_items()'.
        if ( 'nav_menu_item' !== $post_type && $this->is_unsupported_post_type( $post_type ) && $this->is_below_default_visibility() ) {
            $args['post__in'] = array( 0 );
        }

        return $args;
    }

    /**
     * Leaves post types without visibility support out of the REST API's search
     * ('/wp/v2/search') for visitors below the site's default visibility, as
     * 'filter_rest_post_list()' does for their lists. Done in the query, so the
     * totals and paging agree with the results.
     *
     * @param array $query_args
     * @return array
     */
    function filter_rest_post_search( $query_args ) {
        if ( ! $this->is_below_default_visibility() ) {
            return $query_args;
        }

        $post_types = array_values( array_filter(
            (array) ( $query_args['post_type'] ?? array() ),
            function ( $post_type ) {
                return ! $this->is_unsupported_post_type( $post_type );
            }
        ) );

        if ( $post_types ) {
            $query_args['post_type'] = $post_types;
        } else {
            // No post types left would mean any post type to WP_Query.
            $query_args['post__in'] = array( 0 );
        }

        return $query_args;
    }

    /**
     * Whether the visitor's level is below the site's default visibility, the
     * visibility of posts of a type without visibility support.
     *
     * @return bool
     */
    private function is_below_default_visibility() {
        return ! current_user_can( 'edit_posts' )
            && (int) $this->_settings->default_visibility > $this->_client->get_current_user_level();
    }

    /**
     * Shows a link instead of the embed of one of the site's own posts that the
     * visitor may not view: the embed shows the post's title, author and
     * featured image.
     *
     * Decided here, as the embed is output: WordPress caches it in the
     * embedding post for every visitor, so whoever rendered it first would
     * otherwise decide what everyone gets.
     *
     * @param string|false $html
     * @param string       $url
     * @return string|false
     */
    function filter_embed_html( $html, $url ) {
        global $wp_embed;

        // Feeds read with the key list restricted posts in full, embeds included.
        if ( $this->has_feed_key() ) {
            return $html;
        }

        $post = $this->get_post_by_url( $url );

        if ( ! $post || $this->can_view_post( $post ) ) {
            return $html;
        }

        return $wp_embed instanceof WP_Embed ? $wp_embed->maybe_make_link( $url ) : '';
    }

    private function not_allowed_to_view_page($visited_url = "") {
        wp_die(
            sprintf(
                '%s<br><br>%s<br><a href="%s">%s</a><br><br><a href="%s">%s</a>',
                __( 'Sorry, you are not allowed to view this page.', 'bcc-login' ),
                __( 'Are you logged in with the correct user?', 'bcc-login' ),
                wp_login_url($visited_url, true),
                __( 'Login with your user', 'bcc-login' ),
                site_url(),
                __( 'Go to the front page', 'bcc-login' )
            ),
            __( 'Unauthorized' ),
            array(
                'response' => 401,
            )
        );
    }

    private function incorrect_token_for_page() {
        wp_die(
            sprintf(
                '%s<br><br>%s<br><br><a href="%s">%s</a>',
                __( 'Sorry, the token for the magic link is either expired or incorrect.', 'bcc-login' ),
                __( 'Make sure you are using the correct link or ask for a new one.', 'bcc-login' ),
                site_url(),
                __( 'Go to the front page', 'bcc-login' )
            ),
            __( 'Unauthorized' ),
            array(
                'response' => 401,
            )
        );
    }

    /**
     * Determines whether authentication should be skipped for this action
     */
    function should_skip_auth() {
        global $pagenow;

        if ( $this->has_feed_key() ) {
            return true;
        }

        $login_action = get_query_var( 'bcc-login' );

        if (
            $login_action == 'logout'
        ) {
            return true;
        }

        return false;
    }

    /**
     * Whether the request is for a feed and carries the key that unlocks the
     * private feeds. Only feeds: added to any other URL, '?id=<key>' would
     * open a restricted page.
     *
     * @return bool
     */
    private function has_feed_key() {
        if ( ! is_feed() || ! isset( $_GET['id'] ) ) {
            return false;
        }

        $feed_key = $this->_settings->feed_key;
        $given_key = $_GET['id'];

        // hash_equals() only takes strings, and '?id[]=…' makes 'id' an array.
        if ( empty( $feed_key ) || ! is_string( $feed_key ) || ! is_string( $given_key ) ) {
            return false;
        }

        // hash_equals() takes the same time wherever a guess differs from the
        // key, so response times can't reveal how much of a guess was right.
        // It also compares the strings as they are, whereas '==' compares
        // numeric strings as numbers: it let '?id=0' through for a key such as
        // '0e' followed by only digits.
        return hash_equals( $feed_key, $given_key );
    }

    /**
     * Removes the default level from the database.
     *
     * @param int    $mid
     * @param int    $post_id
     * @param string $key
     * @param int    $value
     * @return void
     */
    function on_meta_saved( $mid, $post_id, $key, $value ) {
        if ( $key == 'bcc_login_visibility' && (int) $value == self::VISIBILITY_DEFAULT ) {
            delete_post_meta( $post_id, $key );
        }
    }

    /**
     * Loads the `src/visibility.js` script in Gutenberg.
     */
    function on_block_editor_assets() {
        $script_path    = BCC_LOGIN_PATH . 'build/visibility.asset.php';
        $script_url     = BCC_LOGIN_URL . 'build/visibility.js';
        $script_handle = 'bcc-login-visibility';

        if ( ! file_exists( $script_path ) ) {
            return;
        }

        $script_asset = require $script_path;

        wp_enqueue_script(
            $script_handle,
            $script_url,
            $script_asset['dependencies'],
            $script_asset['version'],
            true
        );

        wp_add_inline_script(
            $script_handle,
            'var bccLoginPostVisibility = ' . json_encode( array(
                'localName'    => $this->_settings->member_organization_name,
                'defaultLevel' => self::VISIBILITY_DEFAULT,
                'levels'       => $this->levels,
            ) ),
            'before'
        );

        if (!empty($this->_settings->site_groups) ) {
            wp_add_inline_script(
                $script_handle,
                'var siteGroups = ' . json_encode($this->_coreapi->get_translated_site_groups()),
                'before'
            );
        } else {
            wp_add_inline_script(
                $script_handle,
                'var siteGroups = []',
                'before'
            );
        }

        if (!empty($this->_settings->site_group_tags) ) {
            wp_add_inline_script(
                $script_handle,
                'var siteGroupTags = ' . json_encode($this->_settings->site_group_tags),
                'before'
            );
        } else {
            wp_add_inline_script(
                $script_handle,
                'var siteGroupTags = []',
                'before'
            );
        }

        wp_add_inline_script(
            $script_handle,
            'var bccLoginNotificationDryRun = ' . ($this->_settings->notification_dry_run ? 'true' : 'false'),
            'before'
        );

        wp_add_inline_script(
            $script_handle,
            'var bccLoginNotificationPostTypes = ' . json_encode($this->_settings->notification_post_types),
            'before'
        );

        // Whether the current user may send notifications for the post being edited, to show the button only then.
        $post = get_post();
        wp_add_inline_script(
            $script_handle,
            'var bccLoginCanSendNotifications = ' . ( $post && BCC_Notifications::can_send_notifications_for( $post->ID ) ? 'true' : 'false' ),
            'before'
        );

        $current_user = wp_get_current_user();
        wp_add_inline_script(
            $script_handle,
            'var bccLoginCurrentUserEmail = ' . json_encode($current_user->user_email ?: null),
            'before'
        );
    }

    /**
     * Filters out posts that the current user shouldn't see. This filter
     * applies to category lists and REST API results.
     *
     * @param WP_Query $query
     * @return void
     */
    function filter_pre_get_posts( $query ) {
        // Those query vars only count when set here. Some plugins pass request
        // parameters straight into a query - Contextual Related Posts' REST API
        // does - so a visitor could otherwise mark the query as filtered already,
        // or its post types as unsupported, and get restricted posts unfiltered.
        foreach ( self::INTERNAL_QUERY_VARS as $var ) {
            if ( is_array( $query->query ) && array_key_exists( $var, $query->query ) ) {
                unset( $query->query[ $var ], $query->query_vars[ $var ] );
            }
        }

        // A lookup of the post a URL points to, which is then checked on its own.
        if ( $this->_finding_post_by_url ) {
            return;
        }

        // Don't filter posts for Phrase
        if ( $this->is_phrase_request() ) {
            return;
        }

        // Single post views are handled in 'on_template_redirect()'. Secondary
        // queries for a single post (e.g. 'p' => 123) still need filtering.
        if ( current_user_can( 'edit_posts' ) || ( $query->is_singular && $query->is_main_query() ) ) {
            return;
        }

        // A search that a search integration can take over is filtered whatever
        // post types it asks for: SearchWP's native search drops the query's post
        // type and searches every Source of its engine. Its SQL is filtered in
        // 'filter_searchwp_mods()' and 'filter_searchwp_query()'; filtering the
        // query here as well keeps 'filter_the_posts()' as the backstop for it and
        // for other integrations. Not with 'suppress_filters' (as get_posts() does):
        // that backstop doesn't run then, and the meta query fallback would hide
        // every post type without visibility support.
        $is_takeover_search = $query->is_search && ! $query->get('suppress_filters');

        // Don't filter posts for not supported post types
        // Menu items are e.g. handled in 'filter_menu_items()'
        if ( ! $is_takeover_search && ! $this->supports_visibility_filter( $query ) ) {
            // Looked at again in 'recheck_unsupported_query()', once every
            // 'pre_get_posts' callback has had its say about the post types.
            $query->set( 'bcc_login_skipped_unsupported', 1 );
            return;
        }

        // Allow feeds to be accessed using key
        if ( $query->is_feed && $this->has_feed_key() ) {
            return;
        }

        // Check if visibility filters have already been added
        if ($query->get('bcc_login_visibility_filter_added')) {
            // Visibility filter has already been added - return
            return;
        }

        $rules = $this->get_visibility_rules();

        // Indicate that this set of rules is for the visibility filter
        $query->set('bcc_login_visibility_filter_added', 1);

        $unsupported_post_types = $this->get_unsupported_post_types( $query );

        // The rules are normally added as a subquery in 'filter_posts_where()'.
        // That keeps them out of the caller's own meta query, lets post types
        // without visibility support skip them - those never store
        // 'bcc_login_visibility', so the rules would otherwise hide all of them -
        // and avoids the joins and GROUP BY that a merged meta query adds, which
        // measured about twice as fast on a post archive.
        //
        // A search that SearchWP takes over never runs this SQL; the same rules
        // reach SearchWP's own query through 'filter_searchwp_mods()' and
        // 'filter_searchwp_query()'.
        //
        // 'posts_where' is skipped for queries using 'suppress_filters' (as
        // get_posts() does), so those fall back to the meta query rather than
        // being left unfiltered. Unsupported post types are hidden in that case.
        if ( ! $query->get('suppress_filters') ) {
            $query->set('bcc_login_visibility_rules', $rules);
            $query->set('bcc_login_unsupported_post_types', $unsupported_post_types);
            return;
        }

        // Add all the rules to the original meta query
        $meta_query = array(
            'relation' => 'AND',
            (array)$query->get('meta_query'),
            $rules,
        );

        // Set the meta query to the complete, altered query
        $query->set('meta_query', $meta_query);
    }

    /**
     * Looks again at a query 'filter_pre_get_posts()' let through because none of
     * its post types support visibility, once every other 'pre_get_posts' callback
     * has run. A callback that switches the query to a supported post type later
     * on would otherwise get those posts unfiltered - as the feed's '?post_types='
     * did. It can only add the rules, never lift them.
     *
     * @param WP_Query $query
     * @return void
     */
    function recheck_unsupported_query( $query ) {
        if ( ! $query->get( 'bcc_login_skipped_unsupported' ) || $query->get( 'bcc_login_visibility_filter_added' ) ) {
            return;
        }

        $query->set( 'bcc_login_skipped_unsupported', 0 );
        $this->filter_pre_get_posts( $query );
    }

    /**
     * Builds the visibility rules for the current visitor, as a meta query
     * clause group.
     *
     * @return array
     */
    private function get_visibility_rules() {
        $user_level = $this->_client->get_current_user_level();
        $visibility_clause = array();

        if ( is_user_logged_in() ) {
            // If user is logged in, they shouldn't see the public-only posts (-1)
            $visibility_clause = array(
                'key'   => 'bcc_login_visibility',
                'value' => array( 0, $user_level ),
                'type'  => 'NUMERIC',
                'compare' => 'BETWEEN',
            );
        } else {
            $visibility_clause = array(
                'key'     => 'bcc_login_visibility',
                'value'   => $user_level,
                'type'    => 'NUMERIC',
                'compare' => '<=',
            );
        }

        // Default: just the visibility clause, wrapped as a clause group.
        // Every branch below keeps $rules a group: WP_Meta_Query expects one and
        // silently drops a bare clause, which would leave a query unfiltered.
        $visibility_rules = array( $visibility_clause );

        // Include also posts where visibility isn't specified based on the Default Content Access
        if ( $user_level >= $this->_settings->default_visibility ) {
            $visibility_rules = array(
                'relation' => 'OR',
                array(
                    'key'     => 'bcc_login_visibility',
                    'compare' => 'NOT EXISTS'
                ),
                $visibility_clause
            );
        }

        // Default: only visibility rules
        $rules = $visibility_rules;

        $user_groups = $this->get_current_user_groups();

        // Filter posts which user should have access to - except when user has full content access
        if (empty($user_groups) || !$this->has_bcc_role_with_full_content_access()) {
            $group_rules = array();

            // Use case when no group filters have been set
            $no_post_groups_rule = array(
                'relation' => 'AND',
                array(
                    'key' => 'bcc_groups',
                    'compare' => 'NOT EXISTS',
                ),
                array(
                    'key' => 'bcc_visibility_groups',
                    'compare' => 'NOT EXISTS'
                )
            );

            if (empty($user_groups)) {
                // If user has no groups - just check that no group filters have been set
                $group_rules = $no_post_groups_rule;
            } else {
                // If user has groups - check if no group filters have been set OR if user has access to the groups
                $group_rules = array(
                    'relation' => 'OR',
                    $no_post_groups_rule,
                    // Use case when user_groups is either in bcc_groups or bcc_visibility_groups
                    array(
                        'relation' => 'OR',
                        array(
                            'key' => 'bcc_groups',
                            'compare' => 'IN',
                            'value' => $user_groups
                        ),
                        array(
                            'key' => 'bcc_visibility_groups',
                            'compare' => 'IN',
                            'value' => $user_groups
                        )
                    )
                );
            }

            $rules = array(
                'relation' => 'AND',
                $visibility_rules,
                $group_rules,
            );
        }

        return $rules;
    }

    /**
     * Whether the request comes from Phrase (Memsource) with a valid token.
     * Phrase fetches content to translate, so it sees all posts.
     *
     * @return bool
     */
    private function is_phrase_request() {
        // Check if Phrase (Memsource) is installed
        if ( ! class_exists('\Memsource\Utils\AuthUtils') ) {
            return false;
        }

        // Check if there's any token in the request, then validate it
        return \Memsource\Utils\AuthUtils::getTokenFromRequest() != false
            && \Memsource\Utils\AuthUtils::validateTokenInRequest();
    }

    /**
     * Applies the visibility rules to SearchWP's own queries.
     *
     * SearchWP answers the site search through 'posts_pre_query' with SQL of its
     * own, so 'filter_posts_where()' never applies to it, and 'filter_the_posts()'
     * can only trim the page afterwards, leaving totals and paging off. Its live
     * search, REST API and shortcodes don't use WP_Query at all, so neither sees
     * their rows. The rules are therefore added to SearchWP's own query, as a
     * plain condition on the post IDs. They used to reach it as a meta query, but
     * SearchWP joins that per postmeta row and repeats the joins in its relevance
     * sums, so every result's score was multiplied by its number of meta rows -
     * scrambling the ranking and making searches several times slower.
     *
     * A Mod with only a WHERE clause adds no JOIN: SearchWP puts the clause in
     * the WHERE of its index query, so restricted posts add no weight to results.
     *
     * @param \SearchWP\Mod[] $mods
     * @param \SearchWP\Query $query
     * @return \SearchWP\Mod[]
     */
    function filter_searchwp_mods( $mods, $query ) {
        if ( ! class_exists( '\SearchWP\Mod' ) || empty( \SearchWP::$index ) ) {
            return $mods;
        }

        $condition = $this->get_searchwp_visibility_sql( \SearchWP::$index->get_alias() );

        if ( null === $condition ) {
            return $mods;
        }

        $mod = new \SearchWP\Mod();
        $mod->raw_where_sql( $condition );

        $mods   = (array) $mods;
        $mods[] = $mod;

        return $mods;
    }

    /**
     * Applies the visibility rules to the results of SearchWP's queries as well.
     *
     * SearchWP can transfer a match's weight to another post - an attachment's
     * or a comment's to its parent, for one - after the index query has been
     * filtered by 'filter_searchwp_mods()'. A post the visitor may see could then
     * surface a parent they may not, so the transferred results are checked too,
     * in the outer WHERE, where SearchWP checks transferred IDs itself
     * ('Post::prevent_invalid_post_ids()').
     *
     * @param array $sql    The query, as SearchWP builds it.
     * @param array $params
     * @return array
     */
    function filter_searchwp_query( $sql, $params ) {
        $condition = $this->get_searchwp_visibility_sql( $params['index_alias'] );

        if ( null !== $condition ) {
            $sql['where']['bcc_login_visibility'] = "( {$condition} )";
        }

        return $sql;
    }

    /**
     * Returns the SQL condition that limits SearchWP's rows to posts the visitor
     * may see, or null if the visitor may see everything.
     *
     * @param string $alias SearchWP's alias for its index rows.
     * @return string|null
     */
    private function get_searchwp_visibility_sql( $alias ) {
        // The request-wide exemptions of 'filter_pre_get_posts()': editors, Phrase
        // with a valid token, and feeds read with the feed key.
        if ( current_user_can( 'edit_posts' ) || $this->is_phrase_request() || $this->has_feed_key() ) {
            return null;
        }

        // Rows of any post type get the rules, as in a WordPress search that names
        // no post type. Other Sources - terms, users, comments ('post.comment',
        // holding comment IDs) - are left alone.
        $post_sources = array();
        foreach ( array_diff( get_post_types(), array( 'nav_menu_item' ) ) as $post_type ) {
            $post_sources[] = "'" . esc_sql( 'post' . SEARCHWP_SEPARATOR . $post_type ) . "'";
        }

        $visible_posts = $this->get_visible_posts_sql( $this->get_visibility_rules() );

        // The visible posts are this site's. SearchWP runs the whole query through
        // $wpdb->prepare(), so any literal '%' must be escaped.
        return str_replace( '%', '%%',
            "{$alias}.source NOT IN ( " . implode( ', ', $post_sources ) . ' )'
            . " OR ( {$alias}.site = " . (int) get_current_blog_id() . " AND {$alias}.id IN ( {$visible_posts} ) )"
        );
    }

    /**
     * Removes posts the visitor may not see from a result set.
     *
     * 'filter_posts_where()' normally does this in SQL, but an integration can
     * hand WP_Query its results directly through 'posts_pre_query', in which
     * case the SQL - and the visibility subquery inside it - is never run.
     * SearchWP does exactly that for site searches, which is how restricted
     * articles ended up in search results for logged-out visitors.
     *
     * This is the backstop for that whole class of bypass, not for SearchWP
     * specifically: whatever produced the rows of a query 'filter_pre_get_posts()'
     * set up for filtering, they are checked here. SearchWP's own SQL is filtered
     * in 'filter_searchwp_mods()' and 'filter_searchwp_query()'.
     *
     * @param WP_Post[] $posts
     * @param WP_Query $query
     * @return WP_Post[]
     */
    function filter_the_posts( $posts, $query ) {
        if ( empty( $posts ) || ! is_array( $posts ) ) {
            return $posts;
        }

        // Only check the queries 'filter_pre_get_posts()' set up for filtering, so
        // the two agree on which queries are filtered: whatever it exempts (e.g.
        // editors, requests carrying a valid Phrase token, feeds read with the key,
        // single post views) stays exempt here as well. Re-checking an exempted
        // query undoes the exemption - Phrase lost every restricted post from its
        // list that way.
        if ( ! $query->get( 'bcc_login_visibility_filter_added' ) ) {
            return $posts;
        }

        // 'filter_posts_where()' lets post types without visibility support
        // through, so they are let through here as well.
        $unsupported_post_types = (array) $query->get( 'bcc_login_unsupported_post_types' );

        $level           = $this->get_request_user_level();
        $user_groups     = $this->get_request_user_groups();
        $has_full_access = ! empty( $user_groups )
            && count( array_intersect( $this->_settings->full_content_access_groups, $user_groups ) ) > 0;

        $filtered = array();

        foreach ( $posts as $post ) {
            if ( ! $post instanceof WP_Post || in_array( $post->post_type, $unsupported_post_types, true ) ) {
                $filtered[] = $post;
                continue;
            }

            if ( $this->is_post_visible( $post, $level, $user_groups, $has_full_access ) ) {
                $filtered[] = $post;
            }
        }

        $removed = count( $posts ) - count( $filtered );

        if ( $removed > 0 ) {
            // 'found_posts' was filtered before this runs, so the total can only
            // be corrected by what was removed from the rows in hand. It stays
            // approximate when a bypassed query spans several pages - an
            // over-counted total is a lesser problem than a leaked article.
            if ( isset( $query->found_posts ) ) {
                $query->found_posts = max( 0, (int) $query->found_posts - $removed );

                $per_page = (int) $query->get( 'posts_per_page' );
                if ( $per_page > 0 ) {
                    $query->max_num_pages = (int) ceil( $query->found_posts / $per_page );
                }
            }
        }

        return array_values( $filtered );
    }

    /**
     * Whether a single post is visible at the given level and group membership.
     *
     * Mirrors the rules 'get_visibility_rules()' builds as a meta query, so the
     * two agree about who may see what.
     *
     * @param WP_Post $post
     * @param int $level
     * @param string[] $user_groups
     * @param bool $has_full_access
     * @return bool
     */
    private function is_post_visible( WP_Post $post, $level, array $user_groups, $has_full_access ) {
        $raw = get_post_meta( $post->ID, 'bcc_login_visibility', true );

        // 'on_meta_saved()' deletes the meta when it equals VISIBILITY_DEFAULT,
        // so both "absent" and 0 mean "inherit the site default".
        $visibility = ( '' === $raw || null === $raw || false === $raw ) ? 0 : (int) $raw;

        if ( self::VISIBILITY_DEFAULT === $visibility ) {
            $visibility = (int) $this->_settings->default_visibility;
        }

        if ( is_user_logged_in() ) {
            // Logged-in visitors never see posts aimed only at logged-out ones.
            if ( $visibility < self::VISIBILITY_DEFAULT || $visibility > $level ) {
                return false;
            }
        } elseif ( $visibility > $level ) {
            return false;
        }

        if ( $has_full_access || empty( $this->_settings->site_groups ) ) {
            return true;
        }

        $post_groups = $this->_settings->array_union(
            (array) get_post_meta( $post->ID, 'bcc_groups', false ),
            (array) get_post_meta( $post->ID, 'bcc_visibility_groups', false )
        );

        if ( empty( $post_groups ) ) {
            return true;
        }

        if ( empty( $user_groups ) ) {
            return false;
        }

        return count( array_intersect( $post_groups, $user_groups ) ) > 0;
    }

    /**
     * Current user level, resolved once per request.
     *
     * @return int
     */
    private function get_request_user_level() {
        if ( ! isset( $this->_request_user_level ) ) {
            $this->_request_user_level = (int) $this->_client->get_current_user_level();
        }

        return $this->_request_user_level;
    }

    /**
     * Current user's groups, resolved once per request.
     *
     * 'get_current_user_groups()' is cached per person, but 'the_posts' fires
     * for every query on a page, so memoise it here as well.
     *
     * @return string[]
     */
    private function get_request_user_groups() {
        if ( ! isset( $this->_request_user_groups ) ) {
            $this->_request_user_groups = (array) $this->get_current_user_groups();
        }

        return $this->_request_user_groups;
    }

    /**
     * Applies the visibility rules to queries that also span post types without
     * visibility support, leaving those post types visible.
     *
     * The rules are added as a subquery rather than merged into the meta query,
     * both so they can be skipped per post type and so they don't leak into the
     * conditions the caller asked for.
     *
     * @param string   $where
     * @param WP_Query $query
     * @return string
     */
    function filter_posts_where( $where, $query ) {
        $rules                  = $query->get('bcc_login_visibility_rules');
        $unsupported_post_types = (array) $query->get('bcc_login_unsupported_post_types');

        if ( empty( $rules ) ) {
            return $where;
        }

        global $wpdb;

        $subquery = "{$wpdb->posts}.ID IN ( " . $this->get_visible_posts_sql( $rules, $query ) . ' )';

        // Post types without visibility support skip the rules entirely.
        if ( ! empty( $unsupported_post_types ) ) {
            $placeholders = implode( ', ', array_fill( 0, count( $unsupported_post_types ), '%s' ) );
            $escape       = $wpdb->prepare(
                "{$wpdb->posts}.post_type IN ( {$placeholders} )",
                $unsupported_post_types
            );

            return $where . " AND ( {$escape} OR {$subquery} )";
        }

        return $where . " AND ( {$subquery} )";
    }

    /**
     * Returns SQL selecting the IDs of the posts the rules let through, for use
     * in "ID IN ( ... )".
     *
     * @param array         $rules
     * @param WP_Query|null $query The query being filtered, if any.
     * @return string
     */
    private function get_visible_posts_sql( $rules, $query = null ) {
        global $wpdb;

        // 'get_visibility_rules()' always builds a clause group, but guard anyway:
        // WP_Meta_Query expects a group and silently drops a bare clause, which
        // would leave the query unfiltered. Same test as its own
        // WP_Meta_Query::is_first_order_clause().
        if ( isset( $rules['key'] ) || isset( $rules['value'] ) ) {
            $rules = array( $rules );
        }

        // Build the rules against an aliased copy of the posts table, so the
        // generated postmeta joins stay scoped to the subquery and can't collide
        // with the joins of the query we're filtering.
        $meta_query = new WP_Meta_Query( $rules );
        $clauses    = $meta_query->get_sql( 'post', 'bcc_visibility_posts', 'ID', $query );

        return "SELECT bcc_visibility_posts.ID FROM {$wpdb->posts} AS bcc_visibility_posts"
            . " {$clauses['join']} WHERE 1=1 {$clauses['where']}";
    }

    /**
     * Filters out menu items that the current users shouldn't see, and the items under them.
     *
     * Only menus being shown are filtered. The admin screens that edit menus, and the lists WordPress asks for with
     * drafts (the menu editor, saving a menu, placing a new item, adding new pages to a menu), get every item: saving
     * a menu deletes the items its list has and the editor didn't send, and the save numbers its items 1, 2, 3…
     * instead of by their ids.
     *
     * @param WP_Post[] $items
     * @param WP_Term   $menu
     * @param array     $args The arguments wp_get_nav_menu_items() was called with
     * @return WP_Post[]
     */
    function filter_menu_items( $items, $menu = null, $args = array() ) {
        if ( ( is_admin() && ! wp_doing_ajax() ) || ( isset( $args['post_status'] ) && 'publish' !== $args['post_status'] ) ) {
            return $items;
        }

        $level   = $this->_client->get_current_user_level();
        $hidden  = array();
        $parents = array();

        // First each item on its own, keyed by its id as a string: an item's menu_item_parent comes from post meta as
        // a string ("105"), while the ids are integers (105).
        foreach ( $items as $item ) {
            $id = $this->menu_item_key( $item );
            $parents[ $id ] = (string) $item->menu_item_parent;
            if ( $this->is_menu_item_hidden( $item, $level ) ) {
                $hidden[ $id ] = true;
            }
        }

        // Then the items under a hidden one, however deep and wherever they are in the list (a preview or another
        // order can list a child before its parent). Without this a theme's menu shows them at the top level.
        foreach ( $items as $key => $item ) {
            $id   = $this->menu_item_key( $item );
            $seen = array();
            // Up to the top (parent "0"), an item that isn't in the list, or an item met before (a menu can point an
            // item at itself)
            while ( isset( $parents[ $id ] ) && ! isset( $seen[ $id ] ) ) {
                if ( isset( $hidden[ $id ] ) ) {
                    unset( $items[ $key ] );
                    break;
                }
                $seen[ $id ] = true;
                $id = $parents[ $id ];
            }
        }

        return $items;
    }

    /**
     * The id a menu item's children name as their menu_item_parent. That is the database id: a list asked for with
     * output_key "ID" numbers the items' ID 1, 2, 3…, while db_id stays. The items WPML and Polylang add have ids that
     * aren't numbers ("wpml-ls-2-en", "123-en"), which are their own.
     */
    private function menu_item_key( $item ) {
        if ( is_numeric( $item->ID ) && ! empty( $item->db_id ) ) {
            return (string) $item->db_id;
        }
        return (string) $item->ID;
    }

    /** Whether the user may not see the menu item itself, by the visibility of what it links to */
    private function is_menu_item_hidden( $item, $level ) {
        if ( $item->object != 'custom' && ! in_array( $item->object, $this->visibility_post_types, true ) ) {
            return false;
        }

        $visibility = (int) get_post_meta( $item->object_id, 'bcc_login_visibility', true );
        if (!$visibility) {
            $visibility = $this->_settings->default_visibility;
        }

        // Hide public-only menu items for users who are logged in (including editors), but not in the Admin Dashboard
        if ( $visibility == self::VISIBILITY_PUBLIC_ONLY && is_user_logged_in() && !is_admin() ) {
            return true;
        }

        // Otherwise, show everything to editors
        if ( current_user_can( 'edit_posts' ) || $this->_settings->show_protected_menu_items ) {
            return false;
        }

        // TODO: Check group-based visibility
        return $visibility && $visibility > $level;
    }

    /**
     * The site groups the current visitor is in.
     *
     * Cached per person for a day, encrypted with a key derived from their person UID, so any of their sessions can
     * read it but the database (or a copy of it) doesn't say who is in which group. Kept for the rest of the request
     * as well, as the role shortcodes ask for it many times. A person-update event makes it load again (see
     * endpoints/invalidate-person-cache.php).
     *
     * @return string[] Group UIDs.
     */
    private function get_current_user_groups() {
        if (empty($this->_settings->site_groups)) {
            return array();
        }

        $person_uid = $this->_client->get_current_user_person_uid();
        if (!$person_uid) {
            return array();
        }

        if ( $this->_current_user_groups_for !== $person_uid ) {
            $coreapi = $this->_coreapi;
            $this->_current_user_groups = (array) $this->_client->remember_for_person(
                'groups|' . implode( ',', $this->_settings->site_groups ),
                DAY_IN_SECONDS,
                function () use ( $coreapi, $person_uid ) {
                    return array_values( (array) $coreapi->get_groups_for_user( $person_uid ) );
                }
            );
            $this->_current_user_groups_for = $person_uid;
        }

        return $this->_current_user_groups;
    }

    // Get only Central Key Roles
    private function get_groups_of_the_roles_tag() {
        $site_groups = $this->_coreapi->get_translated_site_groups();
        $roles_tag_groups = array();

        // Take site groups belonging to "Roles" group tag
        foreach ($site_groups as $site_group) {
            if (in_array('Roles', $site_group->tags)) {
                $roles_tag_groups[] = $site_group;
            }
        }

        // Sort by name
        usort($roles_tag_groups, fn($a, $b) => $a->name <=> $b->name);

        return $roles_tag_groups;
    }

    // Get only BCC Norge Key Roles
    private function get_groups_of_the_norway_tag() {
        $site_groups = $this->_coreapi->get_translated_site_groups();
        $norway_key_roles = array();

        // Take site groups belonging to "BCC Norge" group tag
        foreach ($site_groups as $site_group) {
            if (in_array('BCC Norge', $site_group->tags)) {
                $norway_key_roles[] = $site_group;
            }
        }

        // Sort by name
        usort($norway_key_roles, fn($a, $b) => $a->name <=> $b->name);

        return $norway_key_roles;
    }

    public function get_filtering_groups_list() {
        $roles_tag_groups = $this->get_groups_of_the_roles_tag();

        if (current_user_can('edit_posts')) {
            // Show all site groups for admins
            return json_encode($roles_tag_groups);
        }

        $user_groups = $this->get_current_user_groups();

        if (!$user_groups) {
            return json_encode(array());
        }

        if ($this->has_bcc_role_with_full_content_access()) {
            // Show all site groups for full content access users
            return json_encode($roles_tag_groups);
        }

        $user_site_groups = array();

        foreach ($roles_tag_groups as $group) {
            if (in_array($group->uid, $user_groups)) {
                $user_site_groups[] = $group;
            }
        }

        return json_encode($user_site_groups);
    }

    private function get_user_groups_list() {
        $roles_tag_groups = $this->get_groups_of_the_roles_tag();
        $user_groups = $this->get_current_user_groups();

        if (!$user_groups) {
            return array();
        }

        $user_site_groups = array();

        foreach ($roles_tag_groups as $group) {
            if (in_array($group->uid, $user_groups)) {
                $user_site_groups[] = $group;
            }
        }

        return $user_site_groups;
    }

    public function bcc_my_roles_for_widget() {
        return json_encode($this->get_user_groups_list());
    }

    private function get_complete_user_groups_list() {
        $roles_tag_groups = $this->get_groups_of_the_roles_tag();
        $norway_key_roles = $this->get_groups_of_the_norway_tag();
        $user_groups = $this->get_current_user_groups();

        if (!$user_groups) {
            return array();
        }

        $user_site_groups = array();

        foreach ($roles_tag_groups as $group) {
            if (in_array($group->uid, $user_groups)) {
                $user_site_groups[] = $group;
            }
        }

        foreach ($norway_key_roles as $group) {
            if (in_array($group->uid, $user_groups)) {
                $user_site_groups[] = $group;
            }
        }

        return $user_site_groups;
    }

    public function bcc_get_all_my_roles() {
        return json_encode($this->get_complete_user_groups_list());
    }

    public function has_bcc_role_with_full_content_access() {
        $user_groups = $this->get_current_user_groups();

        if (!$user_groups) {
            return false;
        }

        if (count(array_intersect($this->_settings->full_content_access_groups, $user_groups)) > 0) {
            return true;
        }

        return false;
    }

    /**
     * Checks the `bccLoginVisibility` attribute and hides the block if
     * the current users shouldn't be allowed to see it.
     *
     * @param string $block_content
     * @param array $block
     * @return string
     */
    function on_render_block( $block_content, $block ) {

        $visibility_set = false;
        if ( isset( $block['attrs']['bccLoginVisibility'] ) ) {
            $visibility = (int) $block['attrs']['bccLoginVisibility'];
            $visibility_set = true;
        }

        // Hide public-only blocks for users who are logged in (including editors)
        if ( $visibility_set && $visibility == self::VISIBILITY_PUBLIC_ONLY && is_user_logged_in() ) {
            return '';
        }

        // Editors can see all other blocks
        if ( current_user_can( 'edit_posts' ) ) {
            return $block_content;
        }

        if ( $visibility_set ) {
            if (!$visibility) {
                $visibility = $this->_settings->default_visibility;
            }

            $level = $this->_client->get_current_user_level();

            if ( $visibility && $visibility > $level ) {
                return '';
            }
        }

        if ( isset( $block['attrs']['bccGroups'] ) ) {
            $block_groups = $block['attrs']['bccGroups'];
            if (empty($block_groups)) {
                return $block_content;
            }

            $user_groups = $this->get_current_user_groups();

            if (!$user_groups) {
                return '';
            }

            // Filter blocks which user should have access to 
            //- users with "full access" will still not be able to see blocks they are not in a group for (even if they can see the post)
            if (count(array_intersect($block_groups, $user_groups)) == 0) //&& !$this->has_bcc_role_with_full_content_access()
            {
                return '';
            }
        }

        return $block_content;
    }

    /**
     * Builds the automatic excerpt without the blocks the visitor may not see.
     *
     * Block audience and groups are enforced in on_render_block(). Core's excerpt_remove_blocks()
     * renders the inner blocks of Group, Columns and Column blocks directly, so the same checks are
     * applied here before the excerpt is built. Runs before wp_trim_excerpt() (priority 10), and
     * only when the post has no manual excerpt and hides something for this visitor.
     *
     * @param string       $excerpt
     * @param WP_Post|null $post
     * @return string
     */
    function on_get_the_excerpt( $excerpt, $post = null ) {
        if ( '' !== $excerpt || ! $post instanceof WP_Post || ! has_blocks( $post->post_content ) ) {
            return $excerpt;
        }

        $blocks  = parse_blocks( $post->post_content );
        $visible = $this->remove_hidden_blocks( $blocks );
        if ( $visible === $blocks ) {
            return $excerpt;
        }

        $filtered_post = clone $post;
        $filtered_post->post_content = serialize_blocks( $visible );
        $filtered_post->filter = 'raw'; // So get_post() returns this copy instead of reloading the post.

        $excerpt = wp_trim_excerpt( '', $filtered_post );

        // Nothing this visitor may see is left. Given an empty excerpt, core's wp_trim_excerpt() would
        // build one again from the whole post, so it is skipped for this call.
        if ( '' === trim( $excerpt ) ) {
            $this->skip_core_excerpt_once();
        }

        return $excerpt;
    }

    /**
     * Takes core's wp_trim_excerpt() off get_the_excerpt for the call in progress, and puts it back
     * at the next priority, after its turn has passed.
     */
    private function skip_core_excerpt_once() {
        $priority = has_filter( 'get_the_excerpt', 'wp_trim_excerpt' );
        if ( false === $priority ) {
            return;
        }

        remove_filter( 'get_the_excerpt', 'wp_trim_excerpt', $priority );
        $restore = function ( $excerpt ) use ( &$restore, $priority ) {
            remove_filter( 'get_the_excerpt', $restore, $priority + 1 );
            add_filter( 'get_the_excerpt', 'wp_trim_excerpt', $priority, 2 );
            return $excerpt;
        };
        add_filter( 'get_the_excerpt', $restore, $priority + 1 );
    }

    /**
     * Removes, at any depth, the blocks on_render_block() would hide for the current visitor.
     *
     * @param array[] $blocks Parsed blocks.
     * @return array[]
     */
    private function remove_hidden_blocks( array $blocks ) : array {
        $visible = array();
        foreach ( $blocks as $block ) {
            if ( '' === $this->on_render_block( '-', $block ) ) {
                continue;
            }
            if ( ! empty( $block['innerBlocks'] ) ) {
                // innerContent holds a null placeholder for each inner block, in order: keep them in step.
                $inner_blocks  = array();
                $inner_content = array();
                $index         = 0;
                foreach ( $block['innerContent'] as $chunk ) {
                    if ( null !== $chunk ) {
                        $inner_content[] = $chunk;
                        continue;
                    }
                    $kept = $this->remove_hidden_blocks( array( $block['innerBlocks'][ $index++ ] ) );
                    if ( $kept ) {
                        $inner_blocks[]  = $kept[0];
                        $inner_content[] = null;
                    }
                }
                $block['innerBlocks']  = $inner_blocks;
                $block['innerContent'] = $inner_content;
            }
            $visible[] = $block;
        }
        return $visible;
    }

    /**
     * Shows "Menu Item Audience" options for custom menu items.
     *
     * @param int      $item_id Menu item ID.
     * @param WP_Post  $item    Menu item data object.
     * @param int      $depth   Depth of menu item. Used for padding.
     * @param stdClass $args    An object of menu item arguments.
     * @param int      $id      Nav menu ID.
     */
    function on_render_menu_item( $item_id, $item, $depth, $args, $id ) {
        if ( $item->type != 'custom' ) {
            // This only applies to custom menu items because items for posts
            // and pages are controlled by the post meta for the particular post.
            return;
        }
        $visibility = (int) get_post_meta( $item_id, 'bcc_login_visibility', true );
        if ( empty( $visibility ) ) {
            $visibility = self::VISIBILITY_DEFAULT;
        }
        ?>
            <p class="description description-wide">
                <strong><?php _e( 'Menu Item Audience', 'bcc-login' ) ?></strong>
                <?php foreach ( $this->levels as $key => $level ) : ?>
                <label class="description description-wide">
                    <input type="radio" name="creo-menu-item-visibility[<?php echo $item_id; ?>]" value="<?php echo esc_attr( $level ); ?>"<?php checked( $level == $visibility ); ?>>
                    <?php echo $this->titles[ $level ]; ?>
                </label>
                <?php endforeach; ?>
            <p>
        <?php
    }

    /**
     * @param int   $menu_id         ID of the updated menu.
     * @param int   $menu_item_db_id ID of the updated menu item.
     * @param array $args            An array of arguments used to update a menu item.
     */
    function on_update_menu_item( $menu_id, $menu_item_db_id, $args ) {
        $key = 'creo-menu-item-visibility';

        if ( isset( $_POST[ $key ][ $menu_item_db_id ] ) ) {
            $value = (int) $_POST[ $key ][ $menu_item_db_id ];
            if ( $value == self::VISIBILITY_DEFAULT ) {
                delete_post_meta( $menu_item_db_id, 'bcc_login_visibility' );
            } else {
                update_post_meta( $menu_item_db_id, 'bcc_login_visibility', $value );
            }
        }
    }

    // Quick Edit
    function add_post_audience_column( $columns ) {
        $columns['post_audience'] = __( 'Post Audience', 'bcc-login' );
        $columns['post_audience_name'] = __( 'Post Audience', 'bcc-login' );

        if (empty($this->_settings->site_groups)) {
            return $columns;
        }

        $columns['post_groups'] = __( 'Action required', 'bcc-login' );
        $columns['post_groups_name'] = __( 'Action required', 'bcc-login' );

        $columns['post_visibility_groups'] = __( 'For information', 'bcc-login' );
        $columns['post_visibility_groups_name'] = __( 'For information', 'bcc-login' );

        return $columns;
    }

    function populate_post_audience_column( $column_name, $id ) {
        if ($column_name == 'post_audience') {
            echo esc_html( get_post_meta( $id, 'bcc_login_visibility', true ) );
            return;
        }

        if ($column_name == 'post_audience_name') {
            $visibility = $this->_settings->default_visibility;
            if ( $bcc_login_visibility = (int) get_post_meta( $id, 'bcc_login_visibility', true ) ) {
                $visibility = $bcc_login_visibility;
            }
            echo $this->titles[ $visibility ];
            return;
        }

        if (empty($this->_settings->site_groups)) {
            return;
        }

        if ($column_name == 'post_groups') {
            $post_target_groups = get_post_meta( $id, 'bcc_groups', false );
            $active_target_groups = array_intersect($post_target_groups, $this->_settings->site_groups);

            if (!$active_target_groups) {
                return;
            }

            echo esc_html( join(",", $active_target_groups) );
        }

        if ($column_name == 'post_visibility_groups') {
            $post_visibility_groups = get_post_meta( $id, 'bcc_visibility_groups', false );

            if ($post_visibility_groups) {
                $groups_string = join(",", $post_visibility_groups);
                echo esc_html( $groups_string );
            }

            return;
        }

        if ($column_name == 'post_groups_name') {
            $post_target_groups = get_post_meta( $id, 'bcc_groups', false );
            $active_target_groups = array_intersect($post_target_groups, $this->_settings->site_groups);

            if (!$active_target_groups) {
                return;
            }

            $group_names = array();

            foreach ($active_target_groups as $post_group) {
                array_push($group_names, '<span class="group-name">' . esc_html( $this->get_group_name($post_group) ) . '</span>');
            }

            echo join(", ", $group_names);
        }

        if ($column_name == 'post_visibility_groups_name') {
            $post_visibility_groups = get_post_meta( $id, 'bcc_visibility_groups', false );
            $active_visibility_groups = array_intersect($post_visibility_groups, $this->_settings->site_groups);

            if (!$active_visibility_groups) {
                return;
            }

            $group_names = array();

            foreach ($active_visibility_groups as $post_group) {
                array_push($group_names, '<span class="group-name">' . esc_html( $this->get_group_name($post_group) ) . '</span>');
            }

            echo join(", ", $group_names);
        }
    }

    function quick_edit_fields( $column_name, $post_type ) {
        if ($column_name == 'post_audience') {
            wp_nonce_field( 'bcc_q_edit_nonce', 'bcc_nonce' );

            echo '<fieldset class="inline-edit-col-right bcc-quick-edit">
                <div class="inline-edit-col">
                    <div class="inline-edit-group wp-clearfix">
                        <label class="post-audience">
                            <span class="title">Post Audience</span>
                            <span>';
                                foreach ($this->titles as $level => $title) {
                                    echo '<input type="radio" name="bcc_login_visibility" id="option-'. $level .'" value="'. $level .'">
                                        <label for="option-'. $level .'">'. $title .'</label>';
                                }
                            echo '</span>
                        </label>
                    </div>
                </div>
            </fieldset>';
        }
    }

    function bcc_quick_edit_save( $post_id ){
        if ( !current_user_can( 'edit_post', $post_id ) ) {
            return;
        }

        if ( !isset( $_POST['bcc_nonce'] ) || !wp_verify_nonce( $_POST['bcc_nonce'], 'bcc_q_edit_nonce' ) ) {
            return;
        }

        if ( isset( $_POST['bcc_login_visibility'] ) ) {
            update_post_meta( $post_id, 'bcc_login_visibility', (int) $_POST['bcc_login_visibility'] );
        }
    }

    function bcc_enqueue_visibility_scripts() {
        wp_enqueue_style( 'visibility-css', BCC_LOGIN_URL . 'src/visibility.css', false, date("ymd-Gis", filemtime(__DIR__ . '/../src/visibility.css')) );
    }

    function bcc_enqueue_quick_edit_scripts( $pagehook ) {
        // do nothing if we are not on the target pages
        if ( 'edit.php' != $pagehook ) {
            return;
        }

        wp_enqueue_style( 'quick-edit-css', BCC_LOGIN_URL . 'src/quick-edit.css', false, date("ymd-Gis", filemtime(__DIR__ . '/../src/quick-edit.css')) );
        wp_enqueue_script( 'quick-edit-js', BCC_LOGIN_URL . 'src/quick-edit.js', array( 'jquery' ) );
    }
    // end Quick Edit

    function get_group_name($group_uid) {
        if ($group_uid == 'all-members') {
            return __('All members', 'bcc-login');
        }

        foreach ($this->_coreapi->get_translated_site_groups() as $group) {
            if ($group->uid === $group_uid) {
                return $group->name;
            }
        }
        
        return "";
    }

    function post_group_tags_widget($atts) {
        $post_id = get_the_ID();
        if (!$post_id) return false;

        $attributes = shortcode_atts(
            array(
                'limit' => 100,
                'link' => '',
                'only_user_groups' => false
            ),
            $atts
        );

        // Convert to actual boolean
        $only_user_groups = filter_var($attributes['only_user_groups'], FILTER_VALIDATE_BOOLEAN);

        $post_target_groups_uids = get_post_meta($post_id, 'bcc_groups', false);
        $post_visibility_groups_uids = get_post_meta($post_id, 'bcc_visibility_groups', false);

        $central_key_roles = $this->get_groups_of_the_roles_tag();
        $norway_key_roles = $this->get_groups_of_the_norway_tag();

        // If only_user_groups is set, filter out groups which the current user is not in
        if ($only_user_groups) {
            $user_groups = $this->get_current_user_groups();

            foreach ($central_key_roles as $key => $group) {
                if (!in_array($group->uid, $user_groups)) {
                    unset($central_key_roles[$key]);
                }
            }
        }

        $post_target_groups = array();
        $post_visibility_groups = array();

        // Get post groups which are in Central Key Roles
        // + Norwegian roles if the Global corresponding ones are not present
        foreach ($central_key_roles as $role) {
            // Target groups
            if (in_array($role->uid, $post_target_groups_uids)) {
                $post_target_groups[] = $role;
            }
            else {
                $norway_role = $this->get_corresponding_role_for_norway($role->uid, $norway_key_roles);
                if ($norway_role && in_array($norway_role->uid, $post_target_groups_uids)) {
                    $post_target_groups[] = $norway_role;
                }
            }

            // Visibility groups
            if (in_array($role->uid, $post_visibility_groups_uids)) {
                $post_visibility_groups[] = $role;
            }
            else {
                $norway_role = $this->get_corresponding_role_for_norway($role->uid, $norway_key_roles);
                if ($norway_role && in_array($norway_role->uid, $post_visibility_groups_uids)) {
                    $post_visibility_groups[] = $norway_role;
                }
            }
        }

        // If limit is set, slice the arrays
        $post_target_groups = array_slice($post_target_groups, 0, $attributes['limit']);
        $post_visibility_groups = array_slice($post_visibility_groups, 0, $attributes['limit']);

        $html = '';
        $post_published_date = get_the_date('Y-m-d H:i:s', $post_id);

        if (count($post_target_groups)) {
            $html .= '<div class="bcc-target-groups">';
                // Show label only if post was published after the post visibility groups functionality was implemented
                if ($post_published_date > self::POST_VISIBILITY_GROUPS_IMPLEMENTATION_DATE) {
                    $html .= '<strong>' . __('Action required', 'bcc-login') . ':</strong>';
                }

                foreach ($post_target_groups as $role) {
                    $link = $attributes['link'] . '?target-groups[]=' . $role->uid;
                    $html .= '<a href="'. esc_attr( wp_kses_bad_protocol( $link, wp_allowed_protocols() ) ) . '"><span class="member-overview__role-badge">' . esc_html( $role->name ) . '</span></a>';
                }
            $html .= '</div>';
        }

        if (count($post_visibility_groups)) {
            $html .= '<div class="bcc-visibility-groups">';
                // Show label only if post was published after the post visibility groups functionality was implemented
                if ($post_published_date > self::POST_VISIBILITY_GROUPS_IMPLEMENTATION_DATE) {
                    $html .= '<strong>' . __('For information', 'bcc-login') . ':</strong>';
                }

                foreach ($post_visibility_groups as $role) {
                    $link = $attributes['link'] . '?target-groups[]=' . $role->uid;
                    $html .= '<a href="'. esc_attr( wp_kses_bad_protocol( $link, wp_allowed_protocols() ) ) . '"><span class="member-overview__role-badge">' . esc_html( $role->name ) . '</span></a>';
                }
            $html .= '</div>';
        }

        return $html;
    }

    private function get_corresponding_role_for_norway($role_uid, $norway_key_roles) {
        if ($role_uid == '5dabf96b-0a5c-42d4-aa67-3df3a43257cc') { // Board Member
            return $this->get_role_by_uid($norway_key_roles, '50a624ea-fbc3-4ffb-9891-53ab6bbd7f6f'); // Board Member - Norway
        }
        else if ($role_uid == '65360793-95f6-442d-9afc-a1c9da3a74ae') { // Chairman of the Board
            return $this->get_role_by_uid($norway_key_roles, '3c0cb369-a497-4b23-9ae8-75f230292064'); // Chairman of the Board - Norway
        }
        else if ($role_uid == '184d4e81-0cb6-4133-8397-6e7803846328') { // Communications Contact
            return $this->get_role_by_uid($norway_key_roles, 'd9a47fde-ca8f-46c6-8e28-95ad343e5800'); // Communications Contact - Norway
        }
        else if ($role_uid == '2ae8f8c7-c319-4d03-978b-bd82017819c0') { // Donation Model Contact
            return $this->get_role_by_uid($norway_key_roles, 'e7aac0bc-4038-4d50-8947-3f848af2fa74'); // Donation Model Contact - Norway
        }
        else if ($role_uid == 'c4039ef3-1a93-4699-9c3d-63f148c1f019') { // Finance Manager
            return $this->get_role_by_uid($norway_key_roles, '6e906efa-4515-44ab-a959-4961e436c02b'); // Finance Manager - Norway
        }
        else if ($role_uid == '95b99360-198c-43ff-9dd4-28c2bce362c2') { // Local Church Elder
            return $this->get_role_by_uid($norway_key_roles, 'da1d210b-742e-4fd0-ba7b-4ce1cb800d18'); // Local Church Elder - Norway
        }
        else if ($role_uid == 'acc1b388-3df1-46b2-9ed4-f8808e04d8b5') { // Member Admin
            return $this->get_role_by_uid($norway_key_roles, '5abfa57b-7dc0-4c83-ad9c-c8047ce20061'); // Member Admin - Norway
        }

        return null;
    }

    private function get_role_by_uid($roles, $uid) {
        foreach ($roles as $role) {
            if ($role->uid === $uid) {
                return $role;
            }
        }

        return null;
    }

    function get_bcc_group_name_by_id($atts) {
        $attributes = shortcode_atts(array('uid' => ''), $atts);
        $uid = $attributes['uid'];
        if (!$uid)
            return;

        return $this->get_group_name($uid);
    }

    /**
     * Whether the query lists any post type with visibility support.
     *
     * Decided on the query vars as they stand when 'filter_pre_get_posts()' runs,
     * not on the ones the query was created with, so earlier 'pre_get_posts'
     * callbacks count: the feed lists the post types in '?post_types=' - or
     * 'post' - whatever post type its URL names, so a feed URL of an unsupported
     * post type served restricted posts. A later callback that switches the query
     * to a supported post type is caught by 'recheck_unsupported_query()'.
     *
     * @param WP_Query $query
     * @return bool
     */
    function supports_visibility_filter($query) {
        $post_types = $query->get( 'post_type' );

        // No post type given: WP_Query defaults to 'post', which we do filter.
        // 'any' spans the public post types, so it needs filtering as well.
        if ( empty( $post_types ) || 'any' === $post_types ) {
            return true;
        }

        foreach ( (array) $post_types as $post_type ) {
            // Menu items are handled in 'filter_menu_items()'.
            if ( 'nav_menu_item' !== $post_type && ! $this->is_unsupported_post_type( $post_type ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the queried post types that don't support visibility.
     *
     * @param WP_Query $query
     * @return string[]
     */
    private function get_unsupported_post_types($query) {
        $post_types = $query->get( 'post_type' );

        // No post type given: WP_Query picks them later - 'post', 'any' for a
        // search, the queried taxonomies' post types on a taxonomy archive - and
        // every row gets the rules then.
        if ( empty( $post_types ) ) {
            return array();
        }

        // 'any' resolves to the post types WP_Query itself searches.
        if ( 'any' === $post_types ) {
            $post_types = array_keys( get_post_types( array( 'exclude_from_search' => false ) ) );
        }

        $unsupported_post_types = array();

        foreach ( (array) $post_types as $post_type ) {
            // Menu items are handled separately in 'filter_menu_items()'.
            if ( 'nav_menu_item' !== $post_type && $this->is_unsupported_post_type( $post_type ) ) {
                $unsupported_post_types[] = $post_type;
            }
        }

        return array_values( array_unique( $unsupported_post_types ) );
    }

    /**
     * Whether posts of a queried post type may skip the visibility rules.
     *
     * Fails closed on a name that isn't in WordPress's sanitized form: post types
     * set by a 'pre_get_posts' callback aren't sanitized again, and MySQL
     * compares them case-insensitively - 'POST' still returns posts.
     *
     * @param mixed $post_type
     * @return bool
     */
    private function is_unsupported_post_type( $post_type ) {
        return is_string( $post_type )
            && '' !== $post_type
            && sanitize_key( $post_type ) === $post_type
            && ! in_array( $post_type, $this->visibility_post_types, true );
    }

    function supports_target_groups_filtering($query) {
        return array_key_exists('post_type', $query->query) && in_array($query->query['post_type'], $this->post_types_allowing_filtering);
    }

    /**
     * Registers visibility meta box for attachment.
     */
    function add_visibility_meta_box_to_attachments() {
        add_meta_box(
            'meta_box-bcc_login_visibility',
            __( 'Attachment Content Access', 'bcc-login' ),
            array( $this, 'render_visibility_meta_box_to_attachments' ),
            'attachment',
            'side'
        );
    }

    function render_visibility_meta_box_to_attachments( $post ) {
        $visibility = (int) get_post_meta( $post->ID, 'bcc_login_visibility', true );

        echo '<fieldset class="inline-edit-col-right bcc-quick-edit">
            <div class="inline-edit-col">
                <div class="inline-edit-group wp-clearfix">
                    <label class="post-audience">';
                        foreach ($this->titles as $level => $title) {
                            echo '<p class="bcc-login-visibility__choice">
                                <input type="radio" name="bcc_login_visibility" id="option-'. $level .'" value="'. $level .'"' . ($level == $visibility ? ' checked' : '') . '>
                                <label for="option-'. $level .'">'. $title .'</label>
                            </p>';
                        }
                    echo '</label>
                </div>
            </div>
        </fieldset>';

        wp_nonce_field( 'bcc_q_edit_nonce', 'bcc_nonce' );
    }

    /**
     * Save visibility value to attachments.
     */
    function save_visibility_to_attachments( $attach_id, $post_after, $post_before ) {
        if ( !current_user_can( 'edit_post', $attach_id ) ) {
            return;
        }

        if ( !isset( $_POST['bcc_nonce'] ) || !wp_verify_nonce( $_POST['bcc_nonce'], 'bcc_q_edit_nonce' ) ) {
            return;
        }

        if ( isset( $_POST['bcc_login_visibility'] ) ) {
            update_post_meta( $attach_id, 'bcc_login_visibility', (int) $_POST['bcc_login_visibility'] );
        }
    }

    /**
     * Deletes all `bcc_login_visibility` values from the database.
     */
    static function on_uninstall() {
        delete_metadata( 'post', 0, 'bcc_login_visibility', '', true );
    }

    /**
     * Magic token functions
     */

    public function bcc_magic_link() {
        $post_id = get_the_ID();
        if (!$post_id) return;

        // Generate token valid for 60 days
        $token = $this->bcc_make_magic_token($post_id, 60 * DAY_IN_SECONDS);

        $url = add_query_arg(
            ['bcc_mt' => $token],
            get_permalink($post_id)
        );

        return $url;
    }

    private function bcc_base64url_encode($bin) {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private function bcc_base64url_decode($str) {
        $pad = strlen($str) % 4;
        if ($pad) {
            $str .= str_repeat('=', 4 - $pad);
        }

        $out = base64_decode(strtr($str, '-_', '+/'), true);

        if ($out === false) {
            return false;
        }

        return $out;
    }

    private function bcc_make_magic_token($post_id, $ttl_seconds = 900) {
        $exp = time() + $ttl_seconds;

        // prevents deterministic tokens (same post_id at same time)
        $nonce = bin2hex(random_bytes(16));

        // v1|postId|exp|nonce
        $payload = 'v1' . '|' . (string)$post_id . '|' . (string)$exp . '|' . $nonce;

        // Uses keys/salts from wp-config.php (+ DB secret) via wp_salt
        $secret = wp_salt('secure_auth');
        $sig    = hash_hmac('sha256', $payload, $secret);

        return $this->bcc_base64url_encode($payload . '|' . $sig);
    }

    private function bcc_verify_magic_token($token) {
        $raw = $this->bcc_base64url_decode($token);
        if ($raw === false) {
            return false;
        }

        $parts = explode('|', $raw);

        // v1|postId|exp|nonce|sig  => 5 parts
        if (count($parts) !== 5) {
            return false;
        }

        $v       = $parts[0];
        $post_id = $parts[1];
        $exp     = $parts[2];
        $nonce   = $parts[3];
        $sig     = $parts[4];

        if ($v !== 'v1') {
            return false;
        }

        if (!ctype_digit($post_id) || !ctype_digit($exp)) {
            return false;
        }

        if ((int)$exp < time()) {
            return false;
        }

        $payload = $v . '|' . $post_id . '|' . $exp . '|' . $nonce;

        $secret = wp_salt('secure_auth');
        $calc   = hash_hmac('sha256', $payload, $secret);

        if (!hash_equals($calc, $sig)) {
            return false;
        }

        return array(
            'post_id' => (int)$post_id,
            'exp'     => (int)$exp,
        );
    }
}
