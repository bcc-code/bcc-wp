<?php

class BCC_Login_Settings {
    public $token_endpoint;
    public $authorization_endpoint;
    public $client_id;
    public $client_secret;
    public $scope;
    public $redirect_uri;
    public $create_missing_users;
    public $member_organization_name;
    public $member_organization_claim_type;
    public $has_membership_claim_type;
    // Which topbar the plugin adds to the site's pages: 0 none, 1 the BCC topbar, 2 the BCC topbar v2
    public $topbar;
    // For the BCC topbar v2: its menus (theme menu locations or menu names, comma-separated), and what it leaves out
    public $topbar_v2_menu = '';
    public $topbar_v2_drawer_menu = '';
    public $topbar_v2_hide_sign_in = false;
    public $topbar_v2_hide_site_search = false;
    public $default_visibility;
    public $feed_key;
    public $show_protected_menu_items;
    public $site_group_tags = array();
    public $site_groups = array();
    public $visibility_groups = array();
    public $notification_languages = array();
    public $notification_templates = array();
    public $notification_post_types = array();
    public $notification_dry_run = 0;
    public $notification_email_config_name = '';
    public $full_content_access_groups = array();
    public $coreapi_audience;
    public $coreapi_base_url;
    public $disable_pubsub;
    public $widgets_base_url;
    public $widgets_audience;
    public $track_clicks;
    public $track_page_load;
    public $track_page_interaction;

    public function array_union($x, $y) {
        if (empty($x) && empty($y)) {
            return [];
        }

        if (empty($x)) {
            return $y;
        }

        if (empty($y)) {
            return $x;
        }

        // Use array_merge to combine three arrays:
        // 1. Intersection of $x and $y
        // 2. Elements in $x that are not in $y
        // 3. Elements in $y that are not in $x
        $aunion = array_merge(
            array_intersect($x, $y),   // Intersection of $x and $y
            array_diff($x, $y),        // Elements in $x but not in $y
            array_diff($y, $x)         // Elements in $y but not in $x
        );

        // Return the resulting array representing the union
        return $aunion;
    }
}

/**
 * Provides settings
 */
class BCC_Login_Settings_Provider {
    private BCC_Login_Settings $_settings;
    private BCC_Coreapi_Client $_coreapi;
    private BCC_Storage $_storage;
    private bool $_use_groups_settings = false;

    protected $option_name = 'bcc_login_settings';
    protected $options_page = 'bcc_login';

    // The settings a constant or an environment variable gives, which the settings page can't change
    private $_from_environment = array();
    // A BCC_TOPBAR that isn't one of the choices, and was left out
    private $_topbar_environment_ignored = '';

    /**
     * List of settings that can be defined by environment variables.
     *
     * @var array<string,string>
     */
    private $environment_variables = array(
        'client_id'                 => 'OIDC_CLIENT_ID',
        'client_secret'             => 'OIDC_CLIENT_SECRET',
        'authorization_endpoint'    => 'OIDC_ENDPOINT_LOGIN_URL',
        'token_endpoint'            => 'OIDC_ENDPOINT_TOKEN_URL',
        'scope'                     => 'OIDC_SCOPE',
        'create_missing_users'      => 'OIDC_CREATE_USERS',
        'default_visibility'        => 'OIDC_DEFAULT_VISIBILITY',
        'redirect_uri'              => 'OIDC_REDIRECT_URL',
        'member_organization_name'  => 'BCC_WP_MEMBER_ORGANIZATION_NAME',
        'feed_key'                  => 'BCC_WP_FEED_KEY',
        'show_protected_menu_items' => 'BCC_WP_SHOW_PROTECTED_MENU_ITEMS',
        'coreapi_audience'          => 'BCC_COREAPI_AUDIENCE',
        'coreapi_base_url'          => 'BCC_COREAPI_BASE_URL',
        'widgets_base_url'          => 'BCC_WIDGETS_BASE_URL',
        'widgets_audience'          => 'BCC_WIDGETS_AUDIENCE',
        'topbar'                     => 'BCC_TOPBAR',
        'topbar_v2_menu'             => 'BCC_TOPBAR_V2_MENU',
        'topbar_v2_drawer_menu'      => 'BCC_TOPBAR_V2_DRAWER_MENU',
        'topbar_v2_hide_sign_in'     => 'BCC_TOPBAR_V2_HIDE_SIGN_IN',
        'topbar_v2_hide_site_search' => 'BCC_TOPBAR_V2_HIDE_SITE_SEARCH',
    );

    function __construct () {
        // Set default settings.
        $settings = new BCC_Login_Settings();
        $settings->token_endpoint = 'https://login.bcc.no/oauth/token';
        $settings->authorization_endpoint = 'https://login.bcc.no/authorize';
        $settings->scope = 'email openid profile church';
        $settings->redirect_uri = 'oidc-authorize';
        $settings->create_missing_users = false;
        $settings->member_organization_claim_type = 'https://login.bcc.no/claims/churchName';
        $settings->has_membership_claim_type = 'https://login.bcc.no/claims/hasMembership';
        $settings->topbar = get_option( 'bcc_topbar', 1 );
        $settings->topbar_v2_menu = (string) get_option( 'bcc_topbar_v2_menu', '' );
        $settings->topbar_v2_drawer_menu = (string) get_option( 'bcc_topbar_v2_drawer_menu', '' );
        $settings->topbar_v2_hide_sign_in = get_option( 'bcc_topbar_v2_hide_sign_in', false );
        $settings->topbar_v2_hide_site_search = get_option( 'bcc_topbar_v2_hide_site_search', false );
        $settings->show_protected_menu_items = get_option( 'show_protected_menu_items', 0);
        $settings->feed_key = get_option('bcc_feed_key', get_option('private_newsfeed_link', '') );
        $settings->coreapi_audience = 'api.bcc.no';
        $settings->coreapi_base_url = 'https://api.bcc.no';
        $settings->disable_pubsub = false;
        $settings->widgets_base_url = 'https://widgets.bcc.no';
        $settings->widgets_audience = 'https://widgets.brunstad.org';
        $settings->track_clicks = false;
        $settings->track_page_load = true;
        $settings->track_page_interaction = true;

        // Set settings from environment variables.
        foreach ( $this->environment_variables as $key => $constant ) {
            $value = $this->environment_value( $key );
            if ( $value !== null ) {
                $settings->$key = $value;
                $this->_from_environment[ $key ] = true;
            }
        }

        // The topbar as a number. The option used to be a checkbox, which saved "1" or "" (unticked), so a site keeps
        // what it had. A BCC_TOPBAR that isn't one of the choices is left out, and the settings page says so: a typo
        // mustn't take the topbar off a whole site.
        $topbar = self::topbar_version( $settings->topbar );
        if ( $topbar === null && isset( $this->_from_environment['topbar'] ) ) {
            $this->_topbar_environment_ignored = (string) $settings->topbar;
            unset( $this->_from_environment['topbar'] );
            $topbar = self::topbar_version( get_option( 'bcc_topbar', 1 ) );
        }
        $settings->topbar = $topbar ?? 1;
        $settings->topbar_v2_hide_sign_in = filter_var( $settings->topbar_v2_hide_sign_in, FILTER_VALIDATE_BOOLEAN );
        $settings->topbar_v2_hide_site_search = filter_var( $settings->topbar_v2_hide_site_search, FILTER_VALIDATE_BOOLEAN );

        // Set settings from options
        $settings->default_visibility = get_option( 'bcc_default_visibility', $settings->default_visibility ?? 2 ); // default to authenticated users
        $settings->member_organization_name = get_option( 'bcc_member_organization_name', $settings->member_organization_name );

        $site_group_tags_option = get_option('bcc_site_group_tags');
        if ($site_group_tags_option) {
            $settings->site_group_tags = explode(",", $site_group_tags_option);
        }

        $site_groups_option = get_option('bcc_site_groups');
        if ($site_groups_option) {
            $settings->site_groups = explode(",", $site_groups_option);
        }

        $visibility_groups_option = get_option('bcc_visibility_groups');
        if ($visibility_groups_option) {
            $settings->visibility_groups = explode(",", $visibility_groups_option);
        }

        $settings->disable_pubsub = get_option('bcc_disable_pubsub');

        $full_content_access_groups_option = get_option('bcc_full_content_access_groups');
        if ($full_content_access_groups_option) {
            $settings->full_content_access_groups = explode(",", $full_content_access_groups_option);
        }

        $settings->notification_dry_run = get_option('bcc_notification_dry_run', 0);
        $settings->notification_email_config_name = trim( (string) get_option('bcc_notification_email_config_name', '') );
        
        $notification_post_types_option = get_option('bcc_notification_post_types');
        if ($notification_post_types_option) {
            $settings->notification_post_types = explode(",", $notification_post_types_option);
        } else {
            $settings->notification_post_types = array('post', 'page');
        }

        $notification_languages_option = get_option('bcc_notification_languages');
        if ($notification_languages_option) {
            $settings->notification_languages = explode(",", $notification_languages_option);
        }

        foreach ( $settings->notification_languages as $key => $language ) {
            $settings->notification_templates[ $language ] = array();
            $settings->notification_templates[ $language ]['language'] = $language;

            $email_body_option = get_option('bcc_notification_' . $language . '_email_body');
            $settings->notification_templates[ $language ]['email_body'] = $email_body_option ? $email_body_option : '';
            
            $email_subject_option = get_option('bcc_notification_' . $language . '_email_subject');
            $settings->notification_templates[ $language ]['email_subject'] = $email_subject_option ? $email_subject_option : '';  

            $email_title_option = get_option('bcc_notification_' . $language . '_email_title');
            $settings->notification_templates[ $language ]['email_title'] = $email_title_option ? $email_title_option : ''; 
        }

        $track_clicks_option = get_option('bcc_track_clicks', -1);
        if ($track_clicks_option != -1) {
            $settings->track_clicks = $track_clicks_option;
        }

        $track_page_load_option = get_option('bcc_track_page_load', -1);
        if ($track_page_load_option != -1) {
            $settings->track_page_load = $track_page_load_option;
        }

        $track_page_interaction_option = get_option('bcc_track_page_interaction', -1);
        if ($track_page_interaction_option != -1) {
            $settings->track_page_interaction = $track_page_interaction_option;
        }

        // Backwards compatibility with old plugin configuration.
        if ( ! isset( $settings->client_id ) ) {
            $old_oidc_settings = (array) get_option( 'openid_connect_generic_settings', array () );
            if ( isset( $old_oidc_settings['client_id'] ) ) {
                $settings->client_id = $old_oidc_settings['client_id'];
            }
            if ( isset( $old_oidc_settings['client_secret'] ) ) {
                $settings->client_secret = $old_oidc_settings['client_secret'];
            }
        }       
        if ( empty( $settings->member_organization_name )) {
            $settings->member_organization_name = get_option('bcc_local_church'); // Replaced by bcc_member_organization_name
        }

        // Set defaults
        $settings->member_organization_name = $settings->member_organization_name ? $settings->member_organization_name :  get_bloginfo( 'blog_name' );

        // Generate feed key if not assigned. random_bytes() reads the operating
        // system's cryptographically secure source; 16 bytes give 32 lowercase
        // hex characters, the format feed keys have always had.
        if ( empty($settings->feed_key) ) {
            $settings->feed_key = bin2hex(random_bytes(16));
            update_option('bcc_feed_key', $settings->feed_key);   
        }

        $this->_settings = $settings;

        $this->_storage = new BCC_Storage($this->_settings->client_secret );
        $this->_coreapi = new BCC_Coreapi_Client($this->_settings, $this->_storage );

        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_bcc_login_config_script' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_topbar_setting_script' ) );
        add_action( 'admin_menu', array( $this, 'add_options_page' ) );
        add_action( 'admin_init', array( $this, 'register_settings' ) );
    }

    /**
     * A setting's value from its constant in wp-config.php or else its environment variable, or null when neither
     * gives one. The topbar's constants also count when they are false or 0 ("off"), which the older settings skip.
     */
    private function environment_value( $key ) {
        $name = $this->environment_variables[ $key ];
        if ( defined( $name ) ) {
            $value = constant( $name );
            $given = strpos( $key, 'topbar' ) === 0 ? ( $value !== '' && $value !== null ) : $value != '';
            if ( $given ) {
                return $value;
            }
        }
        $env = getenv( $name );
        return ( $env !== false && $env != '' ) ? $env : null;
    }

    /**
     * The topbar a value asks for: 2 for the BCC topbar v2 ("2", "v2"), 1 for the BCC topbar ("1", "v1", "true", …),
     * 0 for none ("0", "", "false", …), or null for anything else.
     */
    public static function topbar_version( $value ) {
        $value = strtolower( trim( (string) $value ) );
        if ( in_array( $value, array( '2', 'v2' ), true ) ) {
            return 2;
        }
        if ( in_array( $value, array( '1', 'v1', 'true', 'on', 'yes' ), true ) ) {
            return 1;
        }
        if ( in_array( $value, array( '0', '', 'false', 'off', 'no', 'none' ), true ) ) {
            return 0;
        }
        return null;
    }

    /** Keeps the topbar option to the three values the settings page offers */
    function sanitize_topbar( $value ) {
        return (string) ( self::topbar_version( $value ) ?? 1 );
    }

    /**
     * A list of menus as a field gives it: plain text, the commas between the names tidied. Unlike
     * sanitize_text_field() it keeps percent-encoded slugs, which a menu with a name in another script has.
     */
    function sanitize_menu_list( $value ) {
        return trim( preg_replace( '/\s*,\s*/', ',', preg_replace( '/[\r\n\t]+/', ' ', wp_strip_all_tags( (string) $value ) ) ) );
    }

    /** Whether a setting comes from a constant or an environment variable, which the settings page can't change */
    private function is_set_by_environment( $key ) {
        return isset( $this->_from_environment[ $key ] );
    }

    /**
     * What a field shows: the option as stored, when the environment sets the setting, so that saving the page
     * keeps the stored value instead of writing the environment's into it. Otherwise the setting.
     */
    private function field_value( $key, $option, $default = '' ) {
        return $this->is_set_by_environment( $key ) ? get_option( $option, $default ) : $this->_settings->$key;
    }

    /** The note under a field the environment sets, or that a BCC_TOPBAR was left out */
    private function environment_note( $key ) {
        if ( $key === 'topbar' && $this->_topbar_environment_ignored !== '' ) {
            return ' <strong>' . sprintf(
                /* translators: 1: the constant's name, 2: its value */
                esc_html__( '%1$s is "%2$s", which isn’t one of the choices (0, 1, 2, v1, v2), so it is left out.', 'bcc-login' ),
                '<code>BCC_TOPBAR</code>',
                esc_html( $this->_topbar_environment_ignored )
            ) . '</strong>';
        }
        return $this->is_set_by_environment( $key )
            ? ' <strong>' . sprintf( esc_html__( 'Set by %s, which wins over this field.', 'bcc-login' ), '<code>' . esc_html( $this->environment_variables[ $key ] ) . '</code>' ) . '</strong>'
            : '';
    }

    /**
     * Shows the BCC topbar v2's settings only while it is chosen: by the field, or by BCC_TOPBAR when that sets it.
     * Only on this plugin's settings page.
     */
    function enqueue_topbar_setting_script( $hook_suffix ) {
        if ( 'settings_page_' . $this->options_page !== $hook_suffix ) {
            return;
        }
        $forced = $this->is_set_by_environment( 'topbar' ) ? (int) $this->_settings->topbar : null;
        wp_register_script( 'bcc-login-topbar-setting', false, array(), false, true );
        wp_enqueue_script( 'bcc-login-topbar-setting' );
        wp_add_inline_script(
            'bcc-login-topbar-setting',
            '(function(){var forced=' . wp_json_encode( $forced ) . ';'
            . 'function toggle(){var select=document.getElementById("bcc_topbar");'
            . 'var v2=forced!==null?forced===2:!!select&&select.value==="2";'
            . 'document.querySelectorAll("tr.bcc-topbar-v2-setting").forEach(function(row){row.style.display=v2?"":"none"})}'
            . 'document.addEventListener("DOMContentLoaded",function(){toggle();var select=document.getElementById("bcc_topbar");'
            . 'if(select)select.addEventListener("change",toggle)})})();'
        );
    }

    /**
     * The menu in the topbar v2: a list of the site's menus, with the main menu chosen until another is saved
     * (BCC_Login_Widgets::find_main_menu()). A value the list doesn't have, such as several menus typed in an earlier
     * version, stays as it is.
     */
    function render_topbar_menu_field( $args ) {
        $saved = $args['value'];
        $main = BCC_Login_Widgets::find_main_menu();
        $selected = ( $saved === false || $saved === '' || $saved === null ) ? (string) $main : (string) $saved;

        $choices = array( '0' => __( 'No menu in the bar', 'bcc-login' ) );
        foreach ( (array) wp_get_nav_menus() as $menu ) {
            $choices[ (string) $menu->term_id ] = $menu->name . ( (int) $menu->term_id === $main ? ' ' . __( '(the main menu)', 'bcc-login' ) : '' );
        }
        if ( ! array_key_exists( $selected, $choices ) ) {
            /* translators: %s: a saved value, such as menu names */
            $choices[ $selected ] = sprintf( __( 'Saved: %s', 'bcc-login' ), $selected );
        }
        ?>
        <select id="<?php echo esc_attr( $args['name'] ); ?>" name="<?php echo esc_attr( $args['name'] ); ?>">
            <?php foreach ( $choices as $value => $label ) : ?>
                <option value="<?php echo esc_attr( $value ); ?>" <?php selected( (string) $value, $selected ); ?>><?php echo esc_html( $label ); ?></option>
            <?php endforeach; ?>
        </select>
        <?php
        $this->render_field_description( array(
            'description' => $main
                ? __( 'The site’s main menu is chosen until you pick another.', 'bcc-login' ) . ( $args['description'] ?? '' )
                : __( 'This site has no menu that looks like a main menu (a theme location such as “primary” or a menu called “main-menu”), so pick one.', 'bcc-login' ) . ( $args['description'] ?? '' ),
        ) );
    }

    /** The drawer's menus: names typed in order, with the site's menus and the theme's locations listed to choose from */
    function render_topbar_drawer_field( $args ) {
        $menus = array_map(
            function ( $menu ) { return '<code>' . esc_html( $menu->slug ) . '</code> (' . esc_html( $menu->name ) . ')'; },
            (array) wp_get_nav_menus()
        );
        $locations = array_map(
            function ( $location ) { return '<code>' . esc_html( $location ) . '</code>'; },
            array_keys( (array) get_registered_nav_menus() )
        );
        $args['description'] = __( 'Optional. Menus behind a menu button at every width, separated by commas and shown in that order: the menu above then holds a few shortcuts for the bar. On a phone the drawer takes the menu’s place.', 'bcc-login' )
            . ' ' . sprintf(
                /* translators: 1: this site's menus, 2: the theme's menu locations */
                __( 'This site’s menus: %1$s. The theme’s menu locations: %2$s.', 'bcc-login' ),
                $menus ? implode( ', ', $menus ) : '–',
                $locations ? implode( ', ', $locations ) : '–'
            )
            . ( $args['description'] ?? '' );
        $this->render_text_field( $args );
    }

    function enqueue_bcc_login_config_script() {
        wp_enqueue_style( 'primereact-css', BCC_LOGIN_URL . 'src/primereact/fluent-light/theme.css' );

        $script_path    = BCC_LOGIN_PATH . 'build/settings.asset.php';
        $script_url     = BCC_LOGIN_URL . 'build/settings.js';
        $script_handle = 'bcc-login-settings';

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
    }

    /**
     * Registers the settings page under the «Settings» section.
     */
    function add_options_page() {
        add_options_page(
            __( 'BCC Login Settings', 'bcc-login' ),
            'BCC Login',
            'manage_options',
            $this->options_page,
            array( $this, 'render_options_page' )
        );
    }

    /**
     * Registers settings for the settings page.
     */
    function register_settings() {
        register_setting( $this->option_name, 'bcc_topbar', array( 'sanitize_callback' => array( $this, 'sanitize_topbar' ) ) );
        register_setting( $this->option_name, 'bcc_topbar_v2_menu', array( 'sanitize_callback' => array( $this, 'sanitize_menu_list' ) ) );
        register_setting( $this->option_name, 'bcc_topbar_v2_drawer_menu', array( 'sanitize_callback' => array( $this, 'sanitize_menu_list' ) ) );
        register_setting( $this->option_name, 'bcc_topbar_v2_hide_sign_in' );
        register_setting( $this->option_name, 'bcc_topbar_v2_hide_site_search' );
        register_setting( $this->option_name, 'bcc_default_visibility' );
        register_setting( $this->option_name, 'bcc_member_organization_name' );
        register_setting( $this->option_name, 'bcc_feed_key' );
        register_setting( $this->option_name, 'bcc_site_group_tags' );
        register_setting( $this->option_name, 'bcc_site_groups' );
        register_setting( $this->option_name, 'bcc_visibility_groups' );
        register_setting( $this->option_name, 'bcc_disable_pubsub' );
        register_setting( $this->option_name, 'bcc_notification_languages' );
        register_setting( $this->option_name, 'bcc_notification_post_types' );
        register_setting( $this->option_name, 'bcc_notification_dry_run' );
        register_setting( $this->option_name, 'bcc_notification_email_config_name', array( 'sanitize_callback' => 'sanitize_text_field' ) );
        register_setting( $this->option_name, 'bcc_full_content_access_groups' );
        register_setting( $this->option_name, 'show_protected_menu_items' );
        register_setting( $this->option_name, 'bcc_track_clicks' );
        register_setting( $this->option_name, 'bcc_track_page_load' );
        register_setting( $this->option_name, 'bcc_track_page_interaction' );

        // Only needed for the settings page; admin_init also runs for admin-ajax.php and admin-post.php.
        $use_groups_settings = !empty($this->_settings->site_groups) || ( current_user_can( 'manage_options' ) && BCC_Coreapi_Client::check_groups_access(
            $this->_settings->token_endpoint,
            $this->_settings->client_id,
            $this->_settings->client_secret,
            $this->_settings->coreapi_audience
        ) );
        $this->_use_groups_settings = $use_groups_settings;
        $use_notification_settings = $use_groups_settings; // Tie notification settings to groupsettings for now

        add_settings_section( 'general', '', null, $this->options_page );
        if ( $use_groups_settings )
        {
            add_settings_section( 'groups', __( 'Groups', 'bcc-login' ), null, $this->options_page );
        }
        if ( $use_notification_settings )
        {
            add_settings_section( 'notifications', __( 'Notifications', 'bcc-login' ), null, $this->options_page );
        }
        add_settings_section( 'analytics', __( 'Analytics', 'bcc-login' ), null, $this->options_page );

        add_settings_field(
            'client_id',
            __( 'ClientID', 'bcc-login' ),
            array( $this, 'render_text_field' ),
            $this->options_page,
            'general',
            array(
                'name' => 'client_id',
                'value' => $this->_settings->client_id,
                'label' => __( 'ClientID', 'bcc-login' ),
                'readonly' => 1,
                'description' => 'OIDC variables can be configured using environment variables or constants in wp-config.php. Commonly used variables: <i>OIDC_CLIENT_ID, OIDC_CLIENT_SECRET, OIDC_SCOPE</i>'
            )
        );
        
        add_settings_field(
            'bcc_default_visibility',
            __( 'Default Content Access', 'bcc-login' ),
            array( $this, 'render_select_field' ),
            $this->options_page,
            'general',
            array(
                'name' => 'bcc_default_visibility',
                'value' => $this->_settings->default_visibility,
                'values' => array(
                    1 => __( 'Public', 'bcc-login' ),
                    2 => __( 'Logged In', 'bcc-login' ),    
                    3 => __( 'Members', 'bcc-login' ),   
                    -1 => __( 'Not Logged In', 'bcc-login' ),                
                )
            )
        );

        add_settings_field(
            'bcc_member_organization_name',
            __( 'Member Organization', 'bcc-login' ),
            array( $this, 'render_tag_input_field' ),
            $this->options_page,
            'general',
            array(
                'name' => 'bcc_member_organization_name',
                'value' => $this->_settings->member_organization_name,
                'description' => 'List of locations'
            )
        );

        add_settings_field(
            'bcc_feed_key',
            __( 'Feed Key', 'bcc-login' ),
            array( $this, 'render_text_field' ),
            $this->options_page,
            'general',
            array(
                'name' => 'bcc_feed_key',
                'value' => $this->_settings->feed_key,
                'label' => __( 'Feed', 'bcc-login' ),
                'readonly' => 0,
                'description' => 'The following link can be used to retrieve protected content: <a target="_blank" href="' . esc_url( get_site_url(null,'/feed') . '?id=' . $this->_settings->feed_key ) . '">' . esc_html( get_site_url(null,'/feed') . '?id=' . $this->_settings->feed_key ) . '</a>'
            )
        );

        add_settings_field(
            'bcc_topbar',
            __( 'Topbar', 'bcc-login' ),
            array( $this, 'render_select_field' ),
            $this->options_page,
            'general',
            array(
                'name' => 'bcc_topbar',
                'value' => $this->is_set_by_environment( 'topbar' ) ? ( self::topbar_version( get_option( 'bcc_topbar', 1 ) ) ?? 1 ) : $this->_settings->topbar,
                'values' => array(
                    0 => __( 'None', 'bcc-login' ),
                    1 => __( 'BCC topbar', 'bcc-login' ),
                    2 => __( 'BCC topbar v2', 'bcc-login' ),
                ),
                'description' => __( 'The BCC topbar shows to signed-in users. The BCC topbar v2 shows to every visitor, with the site’s own menu and languages: signed-in members also get the BCC search, their tools and their profile, and other visitors a search of this site and a sign-in button.', 'bcc-login' )
                    . $this->environment_note( 'topbar' ),
            )
        );

        // The BCC topbar v2's own settings, shown while it is chosen (enqueue_topbar_setting_script). The menu fields
        // list the site's menus when the page is drawn, not here: admin_init also runs for admin-ajax.php.
        add_settings_field(
            'bcc_topbar_v2_menu',
            __( 'Topbar v2: menu', 'bcc-login' ),
            array( $this, 'render_topbar_menu_field' ),
            $this->options_page,
            'general',
            array(
                'name' => 'bcc_topbar_v2_menu',
                'value' => get_option( 'bcc_topbar_v2_menu', false ),
                'class' => 'bcc-topbar-v2-setting',
                'description' => $this->environment_note( 'topbar_v2_menu' ),
            )
        );

        add_settings_field(
            'bcc_topbar_v2_drawer_menu',
            __( 'Topbar v2: drawer', 'bcc-login' ),
            array( $this, 'render_topbar_drawer_field' ),
            $this->options_page,
            'general',
            array(
                'name' => 'bcc_topbar_v2_drawer_menu',
                'value' => (string) $this->field_value( 'topbar_v2_drawer_menu', 'bcc_topbar_v2_drawer_menu' ),
                'class' => 'bcc-topbar-v2-setting',
                'description' => $this->environment_note( 'topbar_v2_drawer_menu' ),
            )
        );

        add_settings_field(
            'bcc_topbar_v2_hide_sign_in',
            __( 'Topbar v2: sign-in', 'bcc-login' ),
            array( $this, 'render_checkbox_field' ),
            $this->options_page,
            'general',
            array(
                'name' => 'bcc_topbar_v2_hide_sign_in',
                'value' => filter_var( $this->field_value( 'topbar_v2_hide_sign_in', 'bcc_topbar_v2_hide_sign_in', false ), FILTER_VALIDATE_BOOLEAN ),
                'class' => 'bcc-topbar-v2-setting',
                'label' => __( 'Hide the sign-in button, for a site with a sign-in link of its own', 'bcc-login' ),
                'description' => $this->is_set_by_environment( 'topbar_v2_hide_sign_in' ) ? trim( $this->environment_note( 'topbar_v2_hide_sign_in' ) ) : null,
            )
        );

        add_settings_field(
            'bcc_topbar_v2_hide_site_search',
            __( 'Topbar v2: search', 'bcc-login' ),
            array( $this, 'render_checkbox_field' ),
            $this->options_page,
            'general',
            array(
                'name' => 'bcc_topbar_v2_hide_site_search',
                'value' => filter_var( $this->field_value( 'topbar_v2_hide_site_search', 'bcc_topbar_v2_hide_site_search', false ), FILTER_VALIDATE_BOOLEAN ),
                'class' => 'bcc-topbar-v2-setting',
                'label' => __( 'Hide the search for visitors who aren’t signed in (it goes to this site’s own search page)', 'bcc-login' ),
                'description' => $this->is_set_by_environment( 'topbar_v2_hide_site_search' ) ? trim( $this->environment_note( 'topbar_v2_hide_site_search' ) ) : null,
            )
        );

        if ($use_groups_settings) {
            $all_groups = $this->_coreapi->get_translated_all_groups();

            add_settings_field(
                'bcc_site_group_tags',
                'Group Tags',
                array( $this, 'render_tag_input_field' ),
                $this->options_page,
                'groups',
                array(
                    'name' => 'bcc_site_group_tags',
                    'value' => join(",", $this->_settings->site_group_tags),
                    'description' => 'List of tags to retrieve groups for. When adding tags, remember to first save before being able to select the new groups under Site Groups.'
                )
            );

            add_settings_field(
                'bcc_site_groups',
                'Site Groups',
                array( $this, 'render_group_selector_field' ),
                $this->options_page,
                'groups',
                array(
                    'groupsName' => 'bcc_site_groups',
                    'groupsValue' => join(",", $this->_settings->site_groups),
                    'description' => 'Provide group uids for groups you\'re going to use.',
                    'options' => $all_groups,
                    'tags' => $this->_settings->site_group_tags
                )
            );

            add_settings_field(
                'bcc_disable_pubsub',
                'Disable pubsub',
                array( $this, 'render_checkbox_field' ),
                $this->options_page,
                'groups',
                array(
                    'name' => 'bcc_disable_pubsub',
                    'value' => $this->_settings->disable_pubsub,
                    'label' => 'This will make the post group access settings only update once a day. Only use in very resource limited environments (staging)'
                )
            );

            add_settings_field(
                'bcc_full_content_access_groups',
                'Full Content Access Groups',
                array( $this, 'render_group_selector_field' ),
                $this->options_page,
                'groups',
                array(
                    'groupsName' => 'bcc_full_content_access_groups',
                    'groupsValue' => join(",", $this->_settings->full_content_access_groups),
                    'description' => 'Groups that always can see published content regardless of group settings on content.',
                    'options' => $all_groups,
                    'tags' => $this->_settings->site_group_tags
                )
            );
        }

        if ($use_notification_settings) {
            add_settings_field(
                'bcc_notification_post_types',
                'Notification Post Types',
                array( $this, 'render_tag_input_field' ),
                $this->options_page,
                'notifications',
                array(
                    'name' => 'bcc_notification_post_types',
                    'value' => join(",", $this->_settings->notification_post_types),
                    'description' => 'Post types that may receive notifications.'
                )
            );

            add_settings_field(
                'bcc_notification_dry_run',
                'Notification Dry Run',
                array( $this, 'render_checkbox_field' ),
                $this->options_page,
                'notifications',
                array(
                    'name' => 'bcc_notification_dry_run',
                    'value' => $this->_settings->notification_dry_run,
                    'label' => 'Don\'t actually send notifications, just simulate them.'
                )
            );

            add_settings_field(
                'bcc_notification_email_config_name',
                'Notification Email Branding',
                array( $this, 'render_text_field' ),
                $this->options_page,
                'notifications',
                array(
                    'name' => 'bcc_notification_email_config_name',
                    'value' => $this->_settings->notification_email_config_name,
                    'description' => 'Config name of the branding BCC Notifications uses for emails from this site: the colours, and the logo, organisation name, address and contact email in the footer. Ask the Notifications team which one to use; sending fails with a config of an organisation this site may not send for. Leave empty to let BCC Notifications choose.',
                    'example' => 'bcc-forbundet'
                )
            );

            add_settings_field(
                'bcc_notification_languages',
                'Notification Languages',
                array( $this, 'render_tag_input_field' ),
                $this->options_page,
                'notifications',
                array(
                    'name' => 'bcc_notification_languages',
                    'value' => join(",", $this->_settings->notification_languages),
                    'description' => 'List of languages that are supported for notification templates. E.g. nb_NO, en_US, de_DE, nl_NL, fr_FR etc.'
                )
            );

            foreach ($this->_settings->notification_languages as $language) {
                register_setting( $this->option_name, 'bcc_notification_' . $language . '_email_subject');
                register_setting( $this->option_name, 'bcc_notification_' . $language . '_email_title');
                register_setting( $this->option_name, 'bcc_notification_' . $language . '_email_body');

                add_settings_field(
                    'bcc_notification_' . $language . '_email_subject',
                    'Email Subject (' . $language . ')',
                    array( $this, 'render_text_field' ),
                    $this->options_page,
                    'notifications',
                    array(
                        'name' => 'bcc_notification_' . $language . '_email_subject',
                        'value' => array_key_exists($language, $this->_settings->notification_templates) ? $this->_settings->notification_templates[$language]["email_subject"] : '',
                        'description' => 'Email subject template for ' . $language . '. Use parameters like [firstName], [lastName], [postTitle], [postExcerpt]'
                    )
                );

                add_settings_field(
                    'bcc_notification_' . $language . '_email_title',
                    'Email Title (' . $language . ')',
                    array( $this, 'render_text_field' ),
                    $this->options_page,
                    'notifications',
                    array(
                        'name' => 'bcc_notification_' . $language . '_email_title',
                        'value' => array_key_exists($language, $this->_settings->notification_templates) ? $this->_settings->notification_templates[$language]["email_title"] : '',
                        'description' => 'Email subject template for ' . $language . '. Use parameters like [firstName], [lastName], [postTitle], [postExcerpt]'
                    )
                );

                add_settings_field(
                    'bcc_notification_' . $language . '_email_body',
                    'Email Body (' . $language . ')',
                    array( $this, 'render_textarea_field' ),
                    $this->options_page,
                    'notifications',
                    array(
                        'name' => 'bcc_notification_' . $language . '_email_body',
                        'value' => array_key_exists($language, $this->_settings->notification_templates) ? $this->_settings->notification_templates[$language]["email_body"] : '',
                        'description' => 'Email body template for ' . $language . '. Use parameters like [firstName], [lastName], [cta link="" text=""], [postTitle], [postExcerpt], [postUrl], [postImageUrl]'
                    )
                );

            }
        }

        add_settings_field(
            'show_protected_menu_items',
            __( 'Show Protected Menu Items', 'bcc-login' ),
            array( $this, 'render_checkbox_field' ),
            $this->options_page,
            'general',
            array(
                'name' => 'show_protected_menu_items',
                'value' => $this->_settings->show_protected_menu_items,
                'label' => __( 'Show protected menu items to all/public users.', 'bcc-login' )
            )
        );

        add_settings_field(
            'bcc_track_clicks',
            __( 'Track Clicks', 'bcc-login' ),
            array( $this, 'render_checkbox_field' ),
            $this->options_page,
            'analytics',
            array(
                'name' => 'bcc_track_clicks',
                'value' => $this->_settings->track_clicks,
                'label' => __( 'Track analytics for buttons and links', 'bcc-login' )
            )
        );

        add_settings_field(
            'bcc_track_page_load',
            __( 'Track Page Load', 'bcc-login' ),
            array( $this, 'render_checkbox_field' ),
            $this->options_page,
            'analytics',
            array(
                'name' => 'bcc_track_page_load',
                'value' => $this->_settings->track_page_load,
                'label' => __( 'Track analytics for page url, referrer etc.', 'bcc-login' )
            )
        );

        add_settings_field(
            'bcc_track_page_interaction',
            __( 'Track Page Interaction', 'bcc-login' ),
            array( $this, 'render_checkbox_field' ),
            $this->options_page,
            'analytics',
            array(
                'name' => 'bcc_track_page_interaction',
                'value' => $this->_settings->track_page_interaction,
                'label' => __( 'Track analytics for time spent on page', 'bcc-login' )
            )
        );
    }

    /**
     * Renders the options page.
     */
    function render_options_page() { ?>
        <div class="wrap">
            <h1><?php _e( 'BCC Login Settings', 'bcc-login' ); ?></h1>
            <form method="post" action="options.php">
                <?php settings_fields( $this->option_name ); ?>
                <?php do_settings_sections( $this->options_page ); ?>
                <?php submit_button(); ?>
            </form>
            <?php $this->render_flush_groups_cache_button( ); ?>
            <?php settings_errors('groups_cache_flushed'); ?>
            <?php $this->render_delete_subscribers_button( ); ?>
            <?php settings_errors('subscribers_deleted'); ?>
            <?php do_action( 'bcc_login_settings_maintenance' ); ?>
        </div>
        <?php
    }

    /**
     * Renders a button for flushing groups cache
     */
    function render_flush_groups_cache_button() {
        if ( ! current_user_can('manage_options') || ! $this->_use_groups_settings )
            return;
        ?>
            <hr>
            <h2><?php _e( 'Groups Cache', 'bcc-login' ); ?></h2>
            <p><?php _e( 'Flush the cached groups data. This will force groups to be re-fetched from the API on the next page load.', 'bcc-login') ?></p>
            <?php // Posts to the page without the #… "Send site report now" leaves in the address, so it comes back at the top, where its notice is. ?>
            <form method="post" action="<?php echo esc_url( admin_url( 'options-general.php?page=' . $this->options_page ) ); ?>">
                <?php wp_nonce_field( 'flush_groups_cache', 'flush_groups_cache_nonce' ); ?>
                <input type="hidden" name="flush_groups_cache" value="true">
                <?php submit_button( __( 'Flush Groups Cache', 'bcc-login' ), 'secondary', 'flush_groups_cache_btn', false ); ?>
            </form>
        <?php
        $this->flush_groups_cache_handler();
    }

    /**
     * Handles flushing groups cache
     */
    function flush_groups_cache_handler() {
        if ( ! isset( $_POST['flush_groups_cache'] ) || $_POST['flush_groups_cache'] !== 'true' ) {
            return;
        }

        if ( ! isset( $_POST['flush_groups_cache_nonce'] ) || ! wp_verify_nonce( $_POST['flush_groups_cache_nonce'], 'flush_groups_cache' ) ) {
            return;
        }

        if ( ! current_user_can('manage_options') ) {
            return;
        }

        delete_transient('coreapi_groups');
        delete_transient('coreapi_all_groups');

        add_settings_error(
            'groups_cache_flushed',
            'groups_cache_flushed',
            __( 'Groups cache has been flushed successfully.', 'bcc-login' ),
            'success'
        );
    }

    /**
     * Renders a button for deleting subscribers
     */
    function render_delete_subscribers_button () {
        if ( ! current_user_can('administrator') )
            return;        
        ?> 	
            <hr>
            <h2><?php _e( 'Maintenance', 'bcc-login' ); ?></h2>		
            <p><?php _e( 'We recommend deleting subscribers that were automatically generated by earlier versions of the login plugin.', 'bcc-login') ?></p>
            <p><?php _e( 'This also removes the tokens and login data stored by earlier versions for all users, and expired transients.', 'bcc-login') ?></p>
            <?php if ( is_multisite() && $this->_settings->create_missing_users ) : ?>
                <p><?php _e( 'On a network, subscribers who also belong to another site are kept: with OIDC_CREATE_USERS on, they couldn\'t log in here again after only leaving this site. Network administrators are left alone. Only a network administrator can delete user accounts.', 'bcc-login' ) ?></p>
            <?php elseif ( is_multisite() ) : ?>
                <p><?php _e( 'On a network, subscribers who also belong to another site only leave this site, and network administrators are left alone. Only a network administrator can delete user accounts.', 'bcc-login' ) ?></p>
            <?php endif; ?>
            <?php // Posts to the page without the #… "Send site report now" leaves in the address, so it comes back at the top, where its notice is. ?>
            <form method="post" action="<?php echo esc_url( admin_url( 'options-general.php?page=' . $this->options_page ) ); ?>">
				<?php wp_nonce_field( 'delete_subscribers', 'delete_subscribers_nonce' ); ?>
				<?php submit_button('Delete subscribers', 'delete', 'delete_subscribers', false, array(
					'onclick' => 'return confirm("Are you sure you want to delete all the subscribers?");'
				)); ?>
			</form> 
            <br />
        <?php
        $this->delete_subscribers_handler();
    }

    /**
     * Handles deletion of subscribers
     */
    function delete_subscribers_handler() {
        // Only run for the form above, submitted by an administrator. The nonce stops other sites
        // from submitting it on behalf of a logged-in administrator.
        if (
            isset( $_POST['delete_subscribers'], $_POST['delete_subscribers_nonce'] ) &&
            wp_verify_nonce( $_POST['delete_subscribers_nonce'], 'delete_subscribers' ) &&
            current_user_can( 'administrator' )
        ) {
            global $wpdb;

            // Users whose only role on this site is subscriber. On a network the users and usermeta tables are
            // shared by all sites, and the role is in this site's capabilities meta.
            $capabilities_key = $wpdb->get_blog_prefix() . 'capabilities';
            $subscriber_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
                "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value = %s",
                $capabilities_key,
                'a:1:{s:10:"subscriber";b:1;}'
            ) ) );

            // Null when the query above failed. Read before the lookups below, whose queries reset the last error.
            $member_ids = '' === $wpdb->last_error ? array() : null;

            // The plugin's shared accounts are left alone: deleting the shared subscriber account would log out
            // everyone signed in with it.
            foreach ( BCC_Login_Users::get_logins() as $info ) {
                $common_user = get_user_by( 'login', $info['login'] );
                if ( $common_user ) {
                    $subscriber_ids = array_values( array_diff( $subscriber_ids, array( $common_user->ID ) ) );
                }
            }

            // Of those, the ones who also belong to another site of the network. Null when a query failed.
            if ( is_multisite() && null !== $member_ids ) {
                // Network administrators are left alone, whatever their role on this site.
                $subscriber_ids = array_values( array_diff( $subscriber_ids, $this->get_network_admin_ids() ) );
                $member_ids = $this->get_other_sites_member_ids( $subscriber_ids, $capabilities_key );
            }

            // On a network, subscribers who also belong to another site keep their account and only leave this
            // site, and only network administrators may delete accounts. With OIDC_CREATE_USERS on, the login
            // can't add an existing account back to a site, so nobody only leaves: they're kept until they can
            // be deleted.
            $can_delete = ! is_multisite() || current_user_can( 'delete_users' );
            $deleted_ids = array();
            $removed_ids = array();
            if ( null !== $member_ids ) {
                $deleted_ids = $can_delete ? array_values( array_diff( $subscriber_ids, $member_ids ) ) : array();
                $removed_ids = $this->_settings->create_missing_users ? array() : array_values( array_diff( $subscriber_ids, $deleted_ids ) );
            }
            $kept_ids = array_values( array_diff( $subscriber_ids, $deleted_ids, $removed_ids ) );

            // Their logins, email addresses and slugs, to clear them from the object cache afterwards.
            $cached_users = $this->get_cache_keys_of_users( array_merge( $deleted_ids, $removed_ids ) );

            // Accounts first: if that fails, they're still subscribers, so deleting them again finds them.
            // Nothing changes when the users couldn't be looked up.
            $subscribers_deleted = null !== $member_ids && $this->delete_users( $deleted_ids ) && $this->remove_users_from_site( $removed_ids );

            $this->clean_users_cache( $cached_users );

            if ( ! $subscribers_deleted ) {
                add_settings_error(
                    'subscribers_deleted',
                    'subscribers_not_deleted',
                    __( 'The subscribers could not be deleted.', 'bcc-login' ),
                    'error'
                );
            }

            // Deleting an account above leaves its meta, so remove all meta (e.g. openid-connect-generic-*)
            // of users that no longer exist.
            $orphaned_meta_deleted = BCC_Login_Cleanup::delete_orphaned_user_meta();

            if ( false === $orphaned_meta_deleted ) {
                add_settings_error(
                    'subscribers_deleted',
                    'orphaned_user_meta_not_deleted',
                    __( 'Not all user meta of deleted users could be deleted.', 'bcc-login' ),
                    'error'
                );
            }

            // Remove tokens and claims stored by the old OpenID Connect Generic plugin for the remaining users (e.g. admins and editors).
            $legacy_meta_deleted = BCC_Login_Cleanup::delete_legacy_user_meta();

            if ( false === $legacy_meta_deleted ) {
                add_settings_error(
                    'subscribers_deleted',
                    'legacy_user_meta_not_deleted',
                    __( 'Not all OpenID Connect Generic user meta could be deleted.', 'bcc-login' ),
                    'error'
                );
            }

            // Remove options and transients left behind by the old OpenID Connect Generic plugin (states, logs, version).
            // 'openid_connect_generic_settings' is kept, as it's still used as fallback for the client id and secret.
            $legacy_options = $wpdb->get_col(
                "SELECT option_name FROM {$wpdb->prefix}options WHERE option_name LIKE '%openid-connect-generic%'"
            );

            foreach ( $legacy_options as $legacy_option ) {
                delete_option( $legacy_option );
            }

            // Remove the tokens that older versions of this plugin stored in plain text (oidc_* transients).
            $legacy_tokens_deleted = BCC_Login_Cleanup::delete_legacy_token_transients();

            if ( false === $legacy_tokens_deleted ) {
                add_settings_error(
                    'subscribers_deleted',
                    'legacy_tokens_not_deleted',
                    __( 'Not all tokens stored by older versions of BCC Login could be deleted.', 'bcc-login' ),
                    'error'
                );
            }

            // Remove the group memberships that older versions cached per person in plain text (coreapi_user_groups_*).
            $legacy_group_caches_deleted = BCC_Login_Cleanup::delete_legacy_group_caches();

            if ( false === $legacy_group_caches_deleted ) {
                add_settings_error(
                    'subscribers_deleted',
                    'legacy_group_caches_not_deleted',
                    __( 'Not all group memberships cached by older versions of BCC Login could be deleted.', 'bcc-login' ),
                    'error'
                );
            }

            // Remove expired transients, e.g. the sealed tokens of ended sessions. WP does this daily via WP-Cron,
            // but skips the database when an object cache is in use, so force it here.
            delete_expired_transients( true );

            // Only report the steps that succeeded, the others have an error notice.
            $messages = array();

            if ( $subscribers_deleted ) {
                if ( ! is_multisite() ) {
                    $messages[] = __( 'All subscribers were successfully deleted.' );
                } else {
                    if ( $can_delete ) {
                        $messages[] = sprintf( _n( 'Deleted %d subscriber.', 'Deleted %d subscribers.', count( $deleted_ids ), 'bcc-login' ), count( $deleted_ids ) );
                    }

                    if ( $removed_ids ) {
                        $messages[] = $can_delete
                            ? sprintf(
                                _n(
                                    '%d subscriber belongs to another site of the network, so they were only removed from this site.',
                                    '%d subscribers belong to another site of the network, so they were only removed from this site.',
                                    count( $removed_ids ),
                                    'bcc-login'
                                ),
                                count( $removed_ids )
                            )
                            : sprintf( _n( 'Removed %d subscriber from this site.', 'Removed %d subscribers from this site.', count( $removed_ids ), 'bcc-login' ), count( $removed_ids ) );
                    }

                    if ( $kept_ids ) {
                        $messages[] = sprintf(
                            _n(
                                '%d subscriber was kept: with OIDC_CREATE_USERS on, they couldn\'t log in here again after only leaving this site.',
                                '%d subscribers were kept: with OIDC_CREATE_USERS on, they couldn\'t log in here again after only leaving this site.',
                                count( $kept_ids ),
                                'bcc-login'
                            ),
                            count( $kept_ids )
                        );
                    }

                    if ( ! $can_delete ) {
                        $messages[] = __( 'Only a network administrator can delete user accounts.', 'bcc-login' );
                    }
                }
            }

            if ( false !== $orphaned_meta_deleted ) {
                $messages[] = sprintf( __( 'Removed %d user meta rows of deleted users.', 'bcc-login' ), $orphaned_meta_deleted );
            }

            if ( false !== $legacy_meta_deleted ) {
                $messages[] = sprintf( __( 'Removed %d OpenID Connect Generic user meta rows.', 'bcc-login' ), $legacy_meta_deleted );
            }

            $messages[] = sprintf( __( 'Removed %d OpenID Connect Generic options.', 'bcc-login' ), count( $legacy_options ) );

            if ( null === $legacy_tokens_deleted ) {
                $messages[] = __( 'Kept the tokens stored by older versions of BCC Login, as BCC Signon or OpenID Connect Generic is active and stores its tokens under the same names.', 'bcc-login' );
            } elseif ( false !== $legacy_tokens_deleted ) {
                $messages[] = sprintf( __( 'Removed %d rows of tokens stored by older versions of BCC Login.', 'bcc-login' ), $legacy_tokens_deleted );
            }

            if ( false !== $legacy_group_caches_deleted ) {
                $messages[] = sprintf( __( 'Removed %d rows of group memberships cached by older versions of BCC Login.', 'bcc-login' ), $legacy_group_caches_deleted );
            }

            // delete_expired_transients() only removes the network's (site transients) on the main site.
            if ( is_multisite() && ! ( is_main_site() && is_main_network() ) ) {
                $messages[] = __( 'Removed the expired transients of this site. Those of the network are removed on the main site.', 'bcc-login' );
            } else {
                $messages[] = __( 'Removed expired transients.', 'bcc-login' );
            }

            add_settings_error(
                'subscribers_deleted',
                'subscribers_deleted',
                implode( ' ', $messages ),
                'success'
            );
        }
    }

    /**
     * The user ids of the network administrators.
     */
    private function get_network_admin_ids() {
        $ids = array();

        foreach ( get_super_admins() as $login ) {
            $user = get_user_by( 'login', $login );
            if ( $user ) {
                $ids[] = $user->ID;
            }
        }

        return $ids;
    }

    /**
     * Of the given users, those who belong to another site of the network: they have its capabilities meta,
     * with or without a role. Null when a query failed.
     */
    private function get_other_sites_member_ids( $user_ids, $capabilities_key ) {
        global $wpdb;

        $member_ids = array();
        $any_site_capabilities = '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(\d+_)?capabilities$/';

        foreach ( array_chunk( $user_ids, 1000 ) as $chunk ) {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT user_id, meta_key FROM {$wpdb->usermeta}
                WHERE user_id IN (" . implode( ',', $chunk ) . ") AND meta_key LIKE %s AND meta_key != %s",
                $wpdb->esc_like( $wpdb->base_prefix ) . '%capabilities',
                $capabilities_key
            ) );

            if ( '' !== $wpdb->last_error ) {
                return null;
            }

            foreach ( $rows as $row ) {
                if ( preg_match( $any_site_capabilities, $row->meta_key ) ) {
                    $member_ids[] = (int) $row->user_id;
                }
            }
        }

        return array_values( array_intersect( $user_ids, $member_ids ) );
    }

    /**
     * The ids, logins, slugs and email addresses of the given users, which the object cache keys users by.
     */
    private function get_cache_keys_of_users( $user_ids ) {
        global $wpdb;

        $users = array();

        foreach ( array_chunk( $user_ids, 1000 ) as $chunk ) {
            $users = array_merge( $users, $wpdb->get_results(
                "SELECT ID, user_login, user_nicename, user_email FROM {$wpdb->users} WHERE ID IN (" . implode( ',', $chunk ) . ')'
            ) );
        }

        return $users;
    }

    /**
     * Removes the given users from the object cache, as clean_user_cache() does for one user, which would
     * load each user and their meta first.
     */
    private function clean_users_cache( $users ) {
        foreach ( $users as $user ) {
            wp_cache_delete( $user->ID, 'users' );
            wp_cache_delete( $user->ID, 'user_meta' );
            wp_cache_delete( $user->user_login, 'userlogins' );
            wp_cache_delete( $user->user_nicename, 'userslugs' );

            if ( ! empty( $user->user_email ) ) {
                wp_cache_delete( $user->user_email, 'useremail' );
            }
        }

        // Cached user queries, e.g. the users list (WordPress 6.3+).
        if ( $users && function_exists( 'wp_cache_set_users_last_changed' ) ) {
            wp_cache_set_users_last_changed();
        }
    }

    /**
     * Deletes the accounts of the given users, in bulk: there can be thousands, too many for wp_delete_user()
     * or wpmu_delete_user(), which would also delete any posts they wrote. So their posts are kept, and
     * WordPress's user deletion hooks don't run (nothing in BCC's plugins uses them). Their meta is removed
     * afterwards, with the meta of all users that no longer exist.
     */
    private function delete_users( $user_ids ) {
        global $wpdb;

        foreach ( array_chunk( $user_ids, 1000 ) as $chunk ) {
            if ( false === $wpdb->query( "DELETE FROM {$wpdb->users} WHERE ID IN (" . implode( ',', $chunk ) . ')' ) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Removes the given users from this site, as WordPress does: their role and user level on the site.
     */
    private function remove_users_from_site( $user_ids ) {
        global $wpdb;

        $blog_prefix = $wpdb->get_blog_prefix();

        foreach ( array_chunk( $user_ids, 1000 ) as $chunk ) {
            $removed = $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$wpdb->usermeta} WHERE meta_key IN (%s, %s) AND user_id IN (" . implode( ',', $chunk ) . ')',
                $blog_prefix . 'capabilities',
                $blog_prefix . 'user_level'
            ) );

            if ( false === $removed ) {
                return false;
            }
        }

        return true;
    }

    function render_group_selector_field( $args ) { ?>
        <div id="<?php echo $args['groupsName']; ?>-container"></div>
        <script type="text/javascript">
            document.addEventListener('DOMContentLoaded', function() {
                window.renderGroupSelector('<?php echo $args['groupsName']; ?>-container', {
                    tags: <?php echo json_encode($args['tags']); ?>,
                    options: <?php echo json_encode($args['options']); ?>,
                    label: '<?php echo isset($args['label']) ? $args['label'] : ''; ?>',
                    groupsName: '<?php echo $args['groupsName']; ?>',
                    groupsValue: <?php echo json_encode($args['groupsValue']); ?>,
                    readonly: <?php echo isset($args['readonly']) && $args['readonly'] ? 'true' : 'false'; ?>,
                });
            });
        </script>
        <?php
        $this->render_field_description($args);
    }

    function render_tag_input_field( $args ) { ?>
        <div id="<?php echo $args['name']; ?>-container"></div>
        <script type="text/javascript">
            document.addEventListener('DOMContentLoaded', function() {
                window.renderTagInput('<?php echo $args['name']; ?>-container', {
                    name: '<?php echo $args['name']; ?>',
                    label: '<?php echo isset($args['label']) ? $args['label'] : ''; ?>',
                    value: <?php echo json_encode($args['value']); ?>,
                    readonly: <?php echo isset($args['readonly']) && $args['readonly'] ? 'true' : 'false'; ?>
                });
            });
        </script>
        <?php
        $this->render_field_description($args);
    }

    /**
     * Renders a checkbox field in settings page.
     */
    function render_checkbox_field( $args ) { ?>
        <label>
            <input
                type="checkbox"
                id="<?php echo $args['name']; ?>"
                name="<?php echo $args['name']; ?>"
                <?php checked($args['value']); ?>
                value="1"
                <?php echo isset( $args['readonly'] ) && $args['readonly'] ? 'readonly onclick="return false;"' : ''; ?>
            >
            <?php echo isset( $args['label'] ) ? $args['label'] : ''; ?>
        </label>
        <?php
        $this->render_field_description( $args );
    }

    /**
     * Renders a text box in settings page.
     */
    function render_text_field( $args ) { ?>
        <input
            type="<?php echo isset( $args['numberOnly'] ) && $args['numberOnly'] ? 'number' : 'text'; ?>"
            id="<?php echo $args['name']; ?>"
            name="<?php echo $args['name']; ?>"   
            class="large-text"             
            value="<?php echo htmlspecialchars($args['value']); ?>"
            <?php echo isset( $args['readonly'] ) && $args['readonly'] ? 'readonly onclick="return false;"' : ''; ?>
            <?php echo isset( $args['numberOnly'] ) && $args['numberOnly'] ? 'min="0"' : ''; ?>
        >
        <?php
        $this->render_field_description( $args );
    }

    /**
     * Renders a text box in settings page.
     */
    function render_textarea_field( $args ) { ?>
        <textarea
            id="<?php echo $args['name']; ?>"
            name="<?php echo $args['name']; ?>"   
            class="large-text"
            <?php echo isset( $args['readonly'] ) && $args['readonly'] ? 'readonly onclick="return false;"' : ''; ?>
            rows="10"
         ><?php echo htmlspecialchars($args['value']); ?></textarea>
        <?php
        $this->render_field_description( $args );
    }

    /**
     * Renders a select field in settings page.
     */
    function render_select_field( $args ) { ?>
        <label for="<?php echo $args['name']; ?>">
            <select
                id="<?php echo $args['name']; ?>"
                name="<?php echo $args['name']; ?>"
                <?php echo isset( $args['readonly'] ) && $args['readonly'] ? 'readonly onclick="return false;"' : ''; ?>
            >
            <?php
                foreach($args['values'] as $value => $label) {
                    if ( $value == $args['value'] ) {
                        echo '<option selected value="' . $value . '">' . htmlspecialchars($label) . '</option>';
                    } else {
                        echo '<option value="' . $value . '">' . htmlspecialchars($label) . '</option>';
                    }
                }
            ?>
            </select>
        </label>
        <?php
        $this->render_field_description( $args );
    }

    /**
     * Renders the description for a field.
     */
    function render_field_description( $args ) {
        if ( isset( $args['description'] ) ) : ?>
            <p class="description">
                <?php echo $args['description']; ?>
                <?php if ( isset( $args['example'] ) ) : ?>
                    <br/><strong><?php _e( 'Example', 'bcc-login' ); ?>: </strong>
                    <code><?php echo $args['example']; ?></code>
                <?php endif; ?>
            </p>
        <?php endif;
    }

    /**
     * Get signon settings
     *
     * @return Sign-on settings
     */
    public function get_settings() : BCC_Login_Settings {
        return $this->_settings;
    }
}
