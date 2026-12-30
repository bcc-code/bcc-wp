<?php

class BCC_Login_Widgets {

    private BCC_Login_Settings $settings;
    private BCC_Login_Client $client;

    // The languages the widgets have texts for, by the first part of a code ("nb" and "nn" are Norwegian)
    private const WIDGET_LANGUAGES = array( 'no', 'nb', 'nn', 'en', 'de', 'fr', 'nl', 'fi', 'es' );

    // Set when [bcc-topbar-v2] has put the new topbar on the page, for the widgets that need a topbar's search
    private bool $topbar_v2_on_page = false;

    function __construct( BCC_Login_Settings $settings, BCC_Login_Client $client ) {
        $this->settings = $settings;
        $this->client = $client;

        add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
        add_action( 'wp_head', array( $this, 'render_topbar_and_analytics' ) );
        add_filter( 'body_class', array( $this, 'body_class' ) );
        add_action( 'init', array( $this, 'bcc_widgets_shortcodes' ) );
        add_action( 'rest_api_init', array( $this, 'add_fields_for_topbar_search' ) );
    }

    function enqueue_scripts() {
        $script_handle = 'bcc-login-widgets';
        $script_url = BCC_LOGIN_URL . 'src/custom-widgets.js';

        // A handle without a file, for the first topbar's inline styles below: the widgets' own stylesheet
        // (/styles/widgets.css) is long gone from the widgets servers, and was a 404 on every page.
        wp_register_style( $script_handle, false );
        wp_enqueue_style( $script_handle );

        if ( $this->should_show_topbar() ) {
            wp_add_inline_style( $script_handle, '@media screen and (max-width: 600px){.admin-bar .portal-top-bar{position:absolute;}}@media screen and (min-width: 850px){body{margin-top:48px!important;}.portal-top-bar-spacer{display:none;}.admin-bar .portal-top-bar{top:46px;}}' );
        }

        wp_register_script( $script_handle, '' );
        wp_enqueue_script( $script_handle );
        wp_add_inline_script( $script_handle, 'var bccLoginWidgetsVars = {"nonce":"' . wp_create_nonce('wp_rest') . '"};' );
    }

    function render_topbar_and_analytics() {
        // The BCC topbar v2, which the site chose in the settings: for every visitor, with the analytics in it
        if ( $this->should_show_topbar_v2() ) {
            echo $this->render_topbar_v2( $this->topbar_v2_settings() );
            return;
        }

        if ( $this->should_show_topbar() ) {
            // In the page's language, as [bcc-ask-ai] is: its texts, its search and its banner. Without one the
            // widgets have texts for, the member's profile language. Not the site's locale, as the v2 takes for its
            // visitors: this bar is only for members, who have a profile language.
            echo '<script id="script-bcc-topbar" '.($this->settings->track_clicks ? "data-click-analytics=true" : "data-click-analytics=false").' '.($this->settings->track_page_interaction ? "data-page-interaction-analytics=true" : "data-page-interaction-analytics=false").' '.($this->settings->track_page_load ? "data-page-load-analytics=true" : "data-page-load-analytics=false").' data-language="' . esc_attr( $this->get_page_language() ) . '" ' . $this->sign_in_attributes() . ' src="' . esc_url( $this->settings->widgets_base_url . '/widgets/TopbarJs' ) . '" defer></script>' . PHP_EOL;
        } else if ( $this->should_load_analytics() ) {
            echo '<script id="script-bcc-analytics" '.($this->settings->track_clicks ? "data-click-analytics=true" : "data-click-analytics=false").' '.($this->settings->track_page_interaction ? "data-page-interaction-analytics=true" : "data-page-interaction-analytics=false").' '.($this->settings->track_page_load ? "data-page-load-analytics=true" : "data-page-load-analytics=false").' ' . $this->sign_in_attributes() . ' src="' . esc_url( $this->settings->widgets_base_url . '/widgets/AnalyticsJs' ) . '" defer></script>' . PHP_EOL;
        }
    }

    function body_class( $body_class ) {
        if ( $this->should_show_topbar() ) {
            $body_class[] = 'bcc-widget-topbar';
        }
        // A theme can make room for the v2's own height (56px), or use --bcc-topbar-height
        if ( $this->should_show_topbar_v2() || $this->topbar_v2_on_page ) {
            $body_class[] = 'bcc-widget-topbar-v2';
        }
        return $body_class;
    }

    /** Whether the page gets the (first) BCC topbar: chosen in the settings, and only for signed-in users */
    function should_show_topbar() {
        return (
            1 === (int) $this->settings->topbar &&
            wp_get_current_user()->exists() &&
            ! wp_is_json_request() &&
            ! is_customize_preview()
        );
    }

    /** Whether the plugin adds the BCC topbar v2 to the page: chosen in the settings, for every visitor */
    function should_show_topbar_v2() {
        return (
            2 === (int) $this->settings->topbar &&
            ! wp_is_json_request() &&
            ! is_customize_preview()
        );
    }

    /**
     * How a widget gets the member's access token: from the token endpoint, at an address of its own for each token,
     * so that the browser can keep the answer (see BCC_Login_Client::get_access_token_url()). Without a valid session
     * the widget is told there is no token, instead of asking the endpoint for an empty one on every page.
     *
     * A REST request without a nonce has no user, even when a signed-in member's browser sends it. What it renders
     * asks the endpoint, which does know the member.
     *
     * @param string $prefix 'data-' for a widget's script, '' for its element.
     */
    private function sign_in_attributes( $prefix = 'data-' ) {
        $url = $this->client->get_access_token_url();
        if ( '' === $url && defined( 'REST_REQUEST' ) && REST_REQUEST ) {
            $url = site_url( '?bcc-login=access-token' );
        }
        if ( '' === $url ) {
            return $prefix . 'authentication-type="inline-access-token"';
        }
        return $prefix . 'authentication-type="WebApp" ' . $prefix . 'authentication-location="' . esc_url( $url ) . '"';
    }

    /** The settings page's choices for the BCC topbar v2, as the shortcode's attributes */
    private function topbar_v2_settings() {
        return array(
            'menu'             => (string) $this->settings->topbar_v2_menu,
            'drawer-menu'      => (string) $this->settings->topbar_v2_drawer_menu,
            'hide-sign-in'     => (bool) $this->settings->topbar_v2_hide_sign_in,
            'hide-site-search' => (bool) $this->settings->topbar_v2_hide_site_search,
        );
    }

   function should_load_analytics() {
        return (
            ($this->settings->track_clicks || $this->settings->track_page_load || $this->settings->track_page_interaction)  &&
            ! wp_is_json_request() &&
            ! is_customize_preview()
        );
    }

    function bcc_widgets_shortcodes() {
        add_shortcode( 'bcc-widgets-week-calendar', function ($attributes) {
            $attributes = array_change_key_case((array)$attributes, CASE_LOWER);

            $html =  '<div id="bcc-calendar-week"></div>';
            $html .= '<script id="script-bcc-calendar-week" ' . $this->sign_in_attributes() . ' ';
            $html .= 'data-language="' . esc_attr( $attributes['language'] ) . '" data-maxdays="' .  esc_attr( $attributes['maxdays'] ) . '" data-maxappointments="' . esc_attr( $attributes['maxappointments'] ) . '" ';
            $html .= 'data-calendars="' . esc_attr( $attributes['calendars'] ) .'" data-fullcalendarurl="' .  esc_attr( wp_kses_bad_protocol( $attributes['fullcalendarurl'] ?? '', wp_allowed_protocols() ) ) . '" ';
            $html .= 'src="'.$this->settings->widgets_base_url.'/widgets/CalendarWeekJs" defer></script>';

            return $html . PHP_EOL;
        } );

        add_shortcode( 'bcc-widgets-month-calendar', function ($attributes) {
            $attributes = array_change_key_case((array)$attributes, CASE_LOWER);

            $html =  '<div id="bcc-calendar-month"></div>';
            $html .= '<script id="script-bcc-calendar-month" ' . $this->sign_in_attributes() . ' ';
            $html .= 'data-language="' . esc_attr( $attributes['language'] ) . '" data-calendars="' . esc_attr( $attributes['calendars'] ) . '" ';
            $html .= 'src="'.$this->settings->widgets_base_url.'/widgets/CalendarMonthJs" defer></script>';
            
            return $html . PHP_EOL;
        } );

        add_shortcode( 'bcc-widgets-birthday', function ($attributes) {
            $attributes = array_change_key_case((array)$attributes, CASE_LOWER);

            $html = '<div id="bcc-birthday"></div>';
            $html .= '<script id="script-bcc-birthday" ' . $this->sign_in_attributes() . ' ';
            $html .= 'data-language="' . esc_attr( $attributes['language'] ) . '" data-churchname="' . esc_attr( $attributes['churchname'] ) . '" data-maxdays="' . esc_attr( $attributes['maxdays'] ) . '" ';
            $html .= 'src="'.$this->settings->widgets_base_url.'/widgets/BirthdayJs" defer></script>';

            return $html . PHP_EOL;
        } );

        add_shortcode( 'bcc-widgets-map', function ($attributes) {
            $attributes = array_change_key_case((array)$attributes, CASE_LOWER);

            $html = '<div id="bcc-map" style="height: 650px; background-color: rgb(229, 227, 223); position: relative;">';
                $html .= '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200" style="width: 75px; position: absolute; margin: auto; left: 0; right: 0; top: 0; bottom: 0;">';
                    $html .= '<circle fill="#30715E" stroke="#30715E" stroke-width="15" r="15" cx="40" cy="100">';
                        $html .= '<animate attributeName="opacity" calcMode="spline" dur="2" values="1;0;1;" keySplines=".5 0 .5 1;.5 0 .5 1" repeatCount="indefinite" begin="-.4"></animate>';
                    $html .= '</circle>';
                    $html .= '<circle fill="#30715E" stroke="#30715E" stroke-width="15" r="15" cx="100" cy="100">';
                        $html .= '<animate attributeName="opacity" calcMode="spline" dur="2" values="1;0;1;" keySplines=".5 0 .5 1;.5 0 .5 1" repeatCount="indefinite" begin="-.2"></animate></circle>';
                    $html .= '<circle fill="#30715E" stroke="#30715E" stroke-width="15" r="15" cx="160" cy="100">';
                        $html .= '<animate attributeName="opacity" calcMode="spline" dur="2" values="1;0;1;" keySplines=".5 0 .5 1;.5 0 .5 1" repeatCount="indefinite" begin="0"></animate>';
                    $html .= '</circle>';
                $html .= '</svg>';
            $html .= '</div>';
            $html .= '<script id="script-bcc-map" ';
            $html .= 'data-district="' . esc_attr( $attributes['district'] ?? '' ) . '" data-zoom="' . esc_attr( $attributes['zoom'] ?? '' ) . '" data-lat="' . esc_attr( $attributes['lat'] ?? '' ) . '" data-lng="' . esc_attr( $attributes['lng'] ?? '' ) . '" ';
            $html .= 'src="'.$this->settings->widgets_base_url.'/widgets/MapJs" defer></script>';

            return $html . PHP_EOL;
        } );

        add_shortcode( 'bcc-newsfeed-new', function () {
            $html = '<bcc-newsfeed-new ' . $this->sign_in_attributes( '' ) . ' ';
            $html .= 'language="' . get_culture() . '"></bcc-newsfeed-new>';

            return $html . PHP_EOL;
        } );

        add_shortcode( 'bcc-newsfeed-public', function () {
            $html =  '<div id="bcc-newsfeed-public"></div>';
            $html .= '<script id="script-bcc-newsfeed-public" data-language="' . esc_attr(get_culture()) . '" ';
            $html .= 'src="'.$this->settings->widgets_base_url.'/widgets/NewsFeedPublicJs" defer></script>';

            return $html . PHP_EOL;
        } );

        // "Fra Skjulte Skatter", optionally with language="en", hide-header="true" and still-pictures="true". The same
        // embed serves every visitor: a visitor who isn't signed in gets no token (sign_in_attributes()), and the
        // widget then shows its public layout.
        add_shortcode( 'bcc-hidden-treasures-highlights', function ($attributes) {
            $attributes = array_change_key_case((array)$attributes, CASE_LOWER);

            // Without a language here or one of the page's that the widgets have texts for, the widget shows Norwegian.
            $language = $attributes['language'] ?? '';
            if ( $language === '' ) {
                $language = $this->get_page_language();
            }

            $html =  '<div id="bcc-hidden-treasures-highlights"></div>';
            $html .= '<script id="script-bcc-hidden-treasures-highlights" ' . $this->sign_in_attributes() . ' ';
            $html .= 'data-language="' . esc_attr($language) . '" ';
            // The widget turns its flags on for any value, even "false", so only those that are on here are passed on.
            foreach ( array( 'hide-header', 'still-pictures' ) as $flag ) {
                if ( filter_var($attributes[$flag] ?? false, FILTER_VALIDATE_BOOLEAN) ) {
                    $html .= 'data-' . $flag . '="true" ';
                }
            }
            // This widget has no /widgets/...Js URL.
            $html .= 'src="' . esc_url($this->settings->widgets_base_url . '/scripts/hidden-treasures-highlights.js') . '" defer></script>';

            return $html . PHP_EOL;
        } );

        // "Hva lurer du på?": a greeting and a field for a question, answered under the field as the topbar's search
        // answers it on its AI tab. Optionally with language="en", examples="A first question?|A second question?",
        // and hide-header="true", hide-examples="true" and hide-disclaimer="true" for a page that builds those parts
        // itself around the field. Only where a topbar shows its search to a signed-in member
        // (member_has_topbar_search()): the first, the BCC topbar v2 chosen in the settings, or [bcc-topbar-v2]
        // earlier on the page. The widget logs through the topbar's analytics, and has nothing for a visitor who isn't
        // signed in.
        add_shortcode( 'bcc-ask-ai', function ($attributes) {
            if ( ! $this->member_has_topbar_search() ) {
                return '';
            }

            $attributes = array_change_key_case((array)$attributes, CASE_LOWER);

            // Without a language here or one of the page's that the widgets have texts for, the widget uses the
            // language of the member's BCC profile, as the first topbar does (the v2 takes the site's locale first).
            $language = $attributes['language'] ?? '';
            if ( $language === '' ) {
                $language = $this->get_page_language();
            }

            $html =  '<div id="bcc-ask-ai"></div>';
            $html .= '<script id="script-bcc-ask-ai" ' . $this->sign_in_attributes() . ' ';
            $html .= 'data-language="' . esc_attr($language) . '" ';
            // The site's own example questions, separated by "|", instead of the widget's
            $examples = trim($attributes['examples'] ?? '');
            if ( $examples !== '' ) {
                $html .= 'data-examples="' . esc_attr($examples) . '" ';
            }
            // The parts the page shows itself. Only those that are on here are passed on: the widget hides a part for
            // any value but "false", so an editor's hide-header="no" must not reach it.
            foreach ( array( 'hide-header', 'hide-examples', 'hide-disclaimer' ) as $flag ) {
                if ( filter_var($attributes[$flag] ?? false, FILTER_VALIDATE_BOOLEAN) ) {
                    $html .= 'data-' . $flag . '="true" ';
                }
            }
            // This widget has no /widgets/...Js URL.
            $html .= 'src="' . esc_url($this->settings->widgets_base_url . '/scripts/ask-ai.js') . '" defer></script>';

            return $html . PHP_EOL;
        } );

        // The JOIN banner: the action's heading, four shortcuts and a card with the signed-in member's status in the
        // action, made for bcc.no's front page. Optionally with language="en", and fonts="host" when the page loads the
        // banner's font (Plus Jakarta Sans) itself, instead of the banner loading it from Google Fonts. The same embed
        // serves every visitor: a visitor who isn't signed in gets no token (sign_in_attributes()), and the card then
        // shows no status. For members only, set the block's Block Audience to Members: Logged In also shows it to
        // signed-in users who aren't members.
        add_shortcode( 'bcc-join', function ($attributes) {
            $attributes = array_change_key_case((array)$attributes, CASE_LOWER);

            // The banner has no profile language to fall back to, only its default, Norwegian: so the site's own
            // language is the last resort here, and a page in a language the widgets have no texts for gets English.
            $language = trim($attributes['language'] ?? '');
            if ( $language === '' ) {
                $language = $this->get_page_language( true );
            }
            if ( $language === '' ) {
                $language = 'en';
            }

            $html =  '<div id="bcc-join"></div>';
            $html .= '<script id="script-bcc-join" ' . $this->sign_in_attributes() . ' ';
            $html .= 'data-language="' . esc_attr($language) . '" ';
            // "host" is the only value the banner knows: any other would still load the font from Google Fonts.
            if ( strtolower(trim($attributes['fonts'] ?? '')) === 'host' ) {
                $html .= 'data-fonts="host" ';
            }
            // This widget has no /widgets/...Js URL.
            $html .= 'src="' . esc_url($this->settings->widgets_base_url . '/scripts/join.js') . '" defer></script>';

            return $html . PHP_EOL;
        } );

        // The new topbar: a bar with the site's own menu and the page's languages, around the tools, the search and
        // the profile menu of the first topbar. A site chooses it in the plugin's settings (Topbar: BCC topbar v2),
        // which adds it to every page with the settings' menus; this shortcode then adds nothing. Without that choice,
        // a theme can add it itself: [bcc-topbar-v2 menu="primary"] takes a menu location of the theme, or
        // a menu's name, slug or id, or several of them separated by commas (menu="venstre-meny,hoyre-meny"), which
        // the bar shows one after the other; without one, the site's main menu (find_main_menu()). A theme puts it in its
        // header template: echo do_shortcode('[bcc-topbar-v2 menu="primary"]'). Optionally with:
        // - drawer-menu="venstre-meny,hoyre-meny": menus taken the same way, for a drawer behind a menu button at every
        //   width, where menu holds a few shortcuts for the bar. On a phone the drawer takes the menu's place.
        // - language="en", for the bar's own texts.
        // - hide-sign-in="true", for a site with a sign-in link of its own: no sign-in button for a visitor.
        // - hide-site-search="true": no search for a visitor, who otherwise gets the site's own search (/?s=).
        // - logo="https://…/logo-white.svg": another image than the theme's logo, which the bar shows by default (an
        //   attachment id or a path on the site work too); logo="" keeps the BCC logo. logo-href="/en/": where the
        //   site's logo goes instead of the front page.
        //
        // The same embed serves every visitor: a visitor who isn't signed in gets no token (sign_in_attributes()),
        // and the bar then shows the menu, the languages, the site's search and a sign-in button. The script puts the
        // bar first in <body>, and on a page that also has the first topbar the widget lets this one take its place.
        add_shortcode( 'bcc-topbar-v2', function ($attributes) {
            // With the BCC topbar v2 chosen in the settings, the plugin adds the bar itself, from the settings
            if ( wp_is_json_request() || is_customize_preview() || 2 === (int) $this->settings->topbar ) {
                return '';
            }
            return $this->render_topbar_v2( (array) $attributes );
        } );
    }

    /**
     * The BCC topbar v2's script, from the shortcode's attributes or the settings page's choices: menu, drawer-menu,
     * language, hide-sign-in, hide-site-search, logo and logo-href. With the setting chosen the shortcode prints nothing, so the two never
     * both print; a theme that renders its header twice (into a buffer first, say) gets the bar each time, and the
     * widget's script adds one bar to the page.
     */
    private function render_topbar_v2( $attributes ) {
        $attributes = array_change_key_case( $attributes, CASE_LOWER );

        // The visitor has no profile language, so the site's own language is the last resort here
        $language = trim($attributes['language'] ?? '');
        if ( $language === '' ) {
            $language = $this->get_page_language( true );
        }

        // A filter may drop or reorder entries: the widget takes lists, never keyed objects
        $menu = $this->as_topbar_list( apply_filters( 'bcc_topbar_v2_menu', $this->get_topbar_menu( (string) ( $attributes['menu'] ?? '' ) ), $attributes ) );
        $languages = $this->as_topbar_list( apply_filters( 'bcc_topbar_v2_languages', $this->get_topbar_languages(), $attributes ) );
        // Only when asked for: without a drawer menu the bar has no drawer
        $drawer_menus = trim( (string) ( $attributes['drawer-menu'] ?? '' ) );
        $drawer = $this->as_topbar_list( apply_filters( 'bcc_topbar_v2_drawer_menu', $drawer_menus === '' ? array() : $this->get_topbar_menu( $drawer_menus ), $attributes ) );

        $logo = $this->get_topbar_logo( $attributes );

        $hide_sign_in = filter_var( $attributes['hide-sign-in'] ?? false, FILTER_VALIDATE_BOOLEAN );
        $hide_site_search = filter_var( $attributes['hide-site-search'] ?? false, FILTER_VALIDATE_BOOLEAN );

        // Where the visitor comes back to after signing in: the page they are on, query string and all
        $login_url = wp_login_url( $this->get_current_page_url() );

        // JSON without quotes, ampersands or angle brackets in its strings: esc_attr() leaves entity-like text
        // alone, which the browser would otherwise decode into the JSON and break it
        $json_flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

        $html =  '<script id="script-bcc-topbar-v2" ' . $this->sign_in_attributes() . ' ';
        // The analytics settings, as on the first topbar
        $html .= 'data-click-analytics="' . ($this->settings->track_clicks ? 'true' : 'false') . '" ';
        $html .= 'data-page-interaction-analytics="' . ($this->settings->track_page_interaction ? 'true' : 'false') . '" ';
        $html .= 'data-page-load-analytics="' . ($this->settings->track_page_load ? 'true' : 'false') . '" ';
        $html .= 'data-language="' . esc_attr($language) . '" ';
        $html .= 'data-menu="' . esc_attr(wp_json_encode($menu, $json_flags)) . '" ';
        $html .= 'data-languages="' . esc_attr(wp_json_encode($languages, $json_flags)) . '" ';
        if ( $drawer ) {
            $html .= 'data-drawer-menu="' . esc_attr(wp_json_encode($drawer, $json_flags)) . '" ';
        }
        // Without the site's logo, the widget's own: the BCC logo, to bcc.no. Escaped first, so that an address
        // esc_url() refuses (a data: URI, say) leaves out the link and the name too.
        $logo_url = esc_url( $logo['url'] );
        if ( $logo_url !== '' ) {
            $html .= 'data-logo="' . $logo_url . '" ';
            $html .= 'data-logo-href="' . esc_url($logo['href']) . '" ';
            $html .= 'data-logo-alt="' . esc_attr($logo['alt']) . '" ';
        }
        if ( ! $hide_sign_in ) {
            $html .= 'data-login-url="' . esc_url($login_url) . '" ';
        }
        if ( ! $hide_site_search ) {
            $html .= 'data-site-search-url="' . esc_url($this->get_site_search_url()) . '" ';
        }
        // This widget has no /widgets/...Js URL.
        $html .= 'src="' . esc_url($this->settings->widgets_base_url . '/scripts/topbar-v2.js') . '" defer></script>';


        $this->topbar_v2_on_page = true;
        return $html . PHP_EOL;
    }

    /**
     * Whether the page has a topbar that shows its search to the signed-in member: the first one, the BCC topbar v2
     * chosen in the settings, or the v2 from [bcc-topbar-v2] earlier on the page (in the header, where it belongs).
     * The settings are asked, not only what was printed: a block theme renders the page's content before wp_head.
     */
    private function member_has_topbar_search() {
        return $this->should_show_topbar()
            || ( ( $this->should_show_topbar_v2() || $this->topbar_v2_on_page ) && wp_get_current_user()->exists() );
    }

    /**
     * The address of the page being shown, with its query string as the browser sent it (still percent-encoded, so a
     * search for "tro og håp" comes back as one), on the site's own host.
     */
    private function get_current_page_url() {
        $home = wp_parse_url( home_url() );
        $origin = ( $home['scheme'] ?? ( is_ssl() ? 'https' : 'http' ) ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
        $request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
        return $origin . '/' . ltrim( $request_uri, '/' );
    }

    /**
     * The site's logo for the BCC topbar v2: the theme's (Customizer → Site Identity; in a block theme the Site Logo
     * block, which WordPress returns as the same theme mod), to the front page in the page's language, named after
     * the site. An empty url keeps the BCC logo. The shortcode's `logo` gives the bar another image ("" for the BCC
     * logo) and `logo-href` another link; the filter `bcc_topbar_v2_logo` can change all three.
     */
    private function get_topbar_logo( $attributes ) {
        if ( array_key_exists( 'logo', $attributes ) ) {
            $url = $this->topbar_logo_address( $attributes['logo'] );
        } else {
            $url = $this->topbar_logo_address( (int) get_theme_mod( 'custom_logo' ) );
        }
        $href = $this->site_address( $attributes['logo-href'] ?? '' );

        $logo = apply_filters( 'bcc_topbar_v2_logo', array(
            'url'  => $url,
            'href' => $href !== '' ? $href : $this->get_front_page_url(),
            // Stored escaped (&amp;); esc_attr() escapes it once when it is printed
            'alt'  => html_entity_decode( wp_strip_all_tags( (string) get_bloginfo( 'name' ) ), ENT_QUOTES, 'UTF-8' ),
        ), $attributes );

        // What a filter gives back is checked like the rest: a value that isn't text counts as none
        $logo = is_array( $logo ) ? $logo : array();
        $text = function ( $key ) use ( $logo ) {
            return isset( $logo[ $key ] ) && is_scalar( $logo[ $key ] ) ? trim( (string) $logo[ $key ] ) : '';
        };
        return array(
            'url'  => $this->site_address( $text( 'url' ) ),
            'href' => $this->site_address( $text( 'href' ) ),
            'alt'  => $text( 'alt' ),
        );
    }

    /**
     * The logo's image: an attachment by id (the theme's logo, or logo="123"), else an address. The bar draws it at
     * most 200 pixels wide (400 on a sharp screen), so an image from the media library comes in the 768 pixel size
     * WordPress makes, where there is one, rather than as uploaded (an SVG has only the one).
     */
    private function topbar_logo_address( $logo ) {
        if ( is_int( $logo ) || ( is_string( $logo ) && ctype_digit( trim( $logo ) ) ) ) {
            $id = (int) $logo;
            return $id ? (string) wp_get_attachment_image_url( $id, 'medium_large' ) : '';
        }
        return is_scalar( $logo ) ? $this->site_address( (string) $logo ) : '';
    }

    /**
     * An address as the page's links take it: a path without a leading slash ("wp-content/…", "en/") is read from the
     * site's front page, where esc_url() would have made it "http://wp-content/…".
     */
    private function site_address( $address ) {
        $address = is_scalar( $address ) ? trim( (string) $address ) : '';
        if ( $address === '' || preg_match( '#^([a-z][a-z0-9+.-]*:|/|\?|\#)#i', $address ) ) {
            return $address;
        }
        return home_url( '/' . $address );
    }

    /** The site's front page in the page's language (Polylang or WPML), else its front page */
    private function get_front_page_url() {
        if ( function_exists( 'pll_home_url' ) ) {
            return (string) pll_home_url();
        }
        return (string) apply_filters( 'wpml_home_url', home_url( '/' ) );
    }

    /**
     * The site's own search page, in the page's language (the front page above: Polylang gives home_url() the
     * language's address only from a theme's files), with the search parameter last and empty: the widget adds the
     * encoded words to the end. Not add_query_arg(), which writes an empty parameter without its "=".
     */
    private function get_site_search_url() {
        $home = $this->get_front_page_url();
        return $home . ( false === strpos( $home, '?' ) ? '?' : '&' ) . 's=';
    }

    /** A list as the widget takes it: an array with keys 0, 1, 2…, its entries' children too. */
    private function as_topbar_list( $list ) {
        if ( ! is_array( $list ) ) {
            return array();
        }
        $list = array_values( array_filter( $list, 'is_array' ) );
        foreach ( $list as $index => $entry ) {
            if ( isset( $entry['children'] ) ) {
                $list[ $index ]['children'] = $this->as_topbar_list( $entry['children'] );
            }
        }
        return $list;
    }

    /**
     * The language of the page, for a widget's own texts: the site's get_culture(), or else WPML's or Polylang's
     * current language, or else, with $with_locale, the site's locale ("nb" for nb_NO). Empty when that is a language
     * the widgets have no texts for: each widget then falls back as it does without one (most to the language of the
     * member's BCC profile), not to English.
     */
    private function get_page_language( $with_locale = false ) {
        $language = function_exists('get_culture') ? (string) get_culture() : '';
        if ( $language === '' ) {
            $language = (string) apply_filters( 'wpml_current_language', null );
        }
        if ( $language === '' && function_exists('pll_current_language') ) {
            $language = (string) pll_current_language();
        }
        if ( $language === '' && $with_locale ) {
            $language = (string) get_locale();
        }

        $key = strtolower( preg_split( '/[-_]/', $language )[0] );
        return in_array( $key, self::WIDGET_LANGUAGES, true ) ? $language : '';
    }

    /**
     * WordPress menus as the new topbar takes them: a list of items with a label, a url and their children, and
     * "current" on the page the visitor is on and on the items above it, as the theme's own menu marks them.
     *
     * Read with wp_get_nav_menu_items(), so the items a visitor may not see are left out as in the theme's own menu
     * (BCC_Login_Visibility::filter_menu_items()), and so are the language switchers WPML and Polylang add to a menu:
     * the bar has its own.
     *
     * @param string $menus A menu location of the theme, or a menu's name, slug or id, or several separated by commas,
     *                      whose items the bar shows one after the other. Empty for the site's main menu.
     */
    private function get_topbar_menu( $menus ) {
        $locations = array_filter( (array) get_nav_menu_locations() );

        $names = array_values( array_filter( array_map( 'trim', explode( ',', $menus ) ), 'strlen' ) );
        if ( ! $names ) {
            $main = self::find_main_menu();
            $names = $main ? array( (string) $main ) : array();
        }

        $menu = array();
        foreach ( $names as $name ) {
            $menu = array_merge( $menu, $this->get_one_topbar_menu( $name, $locations ) );
        }
        return $menu;
    }

    /**
     * The site's main menu, for a bar told no menu: a theme location named like a main menu ("primary", "main",
     * "header", "menu-1" …), or else a menu named or slugged like one ("main-menu", "main", "hovedmeny", "primary"),
     * or else the first theme location with a menu, or else the site's only menu. Its term id, or 0 when nothing fits.
     * The settings page chooses it in the topbar v2's menu field until another is saved.
     */
    public static function find_main_menu() {
        $locations = array_filter( (array) get_nav_menu_locations() );
        foreach ( array( 'primary', 'main', 'main-menu', 'main_menu', 'primary-menu', 'primary_menu', 'header', 'header-menu', 'header_menu', 'menu-1' ) as $location ) {
            if ( ! empty( $locations[ $location ] ) ) {
                return (int) $locations[ $location ];
            }
        }

        $menus = (array) wp_get_nav_menus();
        foreach ( array( 'main-menu', 'main', 'main menu', 'hovedmeny', 'primary', 'primary menu' ) as $name ) {
            foreach ( $menus as $menu ) {
                if ( strtolower( $menu->slug ) === $name || strtolower( $menu->name ) === $name ) {
                    return (int) $menu->term_id;
                }
            }
        }

        if ( $locations ) {
            return (int) reset( $locations );
        }
        return count( $menus ) === 1 ? (int) reset( $menus )->term_id : 0;
    }

    private function get_one_topbar_menu( $name, $locations ) {
        if ( isset( $locations[ $name ] ) ) {
            $menu_id = (int) $locations[ $name ];
        } else if ( ctype_digit( $name ) ) {
            // A menu's id, as the settings page saves it and find_main_menu() gives it ("0" for none)
            $menu_id = (int) $name;
        } else {
            $menu_object = wp_get_nav_menu_object( $name );
            $menu_id = $menu_object ? (int) $menu_object->term_id : 0;
        }
        if ( ! $menu_id ) {
            return array();
        }

        // The menu of the page's language. WPML hands a location's menu over translated only in admin, and a menu
        // named here is one language's.
        $menu_id = (int) apply_filters( 'wpml_object_id', $menu_id, 'nav_menu', true );

        $items = wp_get_nav_menu_items( $menu_id );
        if ( ! $items ) {
            return array();
        }
        $items = array_values( array_filter( $items, array( $this, 'is_menu_link' ) ) );

        // Marks the page the visitor is on and the items above it, as wp_nav_menu() does for the theme's menu
        if ( function_exists( '_wp_menu_item_classes_by_context' ) ) {
            _wp_menu_item_classes_by_context( $items );
        }

        // By the parent's id as a string: the items WPML and Polylang add have ids such as "wpml-ls-2-en", which as a
        // number would be 0, the menu's top
        $items_by_parent = array();
        foreach ( $items as $item ) {
            $items_by_parent[ (string) $item->menu_item_parent ][] = $item;
        }

        return $this->build_topbar_menu( $items_by_parent, '0', 1 );
    }

    /** False for a language switcher that WPML or Polylang put in the menu */
    private function is_menu_link( $item ) {
        if ( 'wpml_ls_menu_item' === ( $item->type ?? '' ) || 'wpml_ls_menu_item' === ( $item->object ?? '' ) ) {
            return false;
        }
        if ( '#pll_switcher' === ( $item->url ?? '' ) || in_array( 'lang-item', (array) ( $item->classes ?? array() ), true ) ) {
            return false;
        }
        return true;
    }

    private function build_topbar_menu( $items_by_parent, $parent_id, $depth ) {
        $menu = array();

        foreach ( $items_by_parent[ $parent_id ] ?? array() as $item ) {
            // The widget shows the label as text, so it gets text: no markup, and no HTML entities
            $title = apply_filters( 'the_title', $item->title, $item->ID );
            $entry = array(
                'label' => html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES, 'UTF-8' ),
                'url'   => (string) $item->url,
            );
            if ( '_blank' === $item->target ) {
                $entry['target'] = '_blank';
            }
            if ( $this->is_current_menu_item( $item ) ) {
                $entry['current'] = true;
            }
            // The bar shows three levels: its items, their submenu, and the groups in a submenu
            if ( $depth < 3 ) {
                $children = $this->build_topbar_menu( $items_by_parent, (string) $item->ID, $depth + 1 );
                if ( $children ) {
                    $entry['children'] = $children;
                }
            }
            $menu[] = $entry;
        }

        return $menu;
    }

    /**
     * Whether the theme's menu highlights the item: the page the visitor is on, or one above it. Some of those are
     * marked by a class only: a page above one that isn't in the menu itself (current-page-ancestor), or the posts
     * page while a post is shown (current_page_parent).
     */
    private function is_current_menu_item( $item ) {
        if ( ! empty( $item->current ) || ! empty( $item->current_item_ancestor ) || ! empty( $item->current_item_parent ) ) {
            return true;
        }
        foreach ( (array) ( $item->classes ?? array() ) as $class ) {
            if ( is_string( $class ) && preg_match( '/^current[-_]/', $class ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The languages the page exists in, each with the page's address in that language, from WPML or Polylang. A
     * language the page isn't translated to goes to that language's front page. Empty without either plugin, and the
     * bar then has no language switcher.
     */
    private function get_topbar_languages() {
        $languages = array();

        if ( defined('ICL_SITEPRESS_VERSION') ) {
            $active = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
            foreach ( is_array($active) ? $active : array() as $code => $language ) {
                $languages[] = array(
                    'code'    => (string) ( $language['language_code'] ?? $code ),
                    'name'    => (string) ( $language['native_name'] ?? $code ),
                    'url'     => (string) ( $language['url'] ?? '' ),
                    'current' => ! empty( $language['active'] ),
                    // Used for a language the widget has no flag of its own for
                    'flag'    => (string) ( $language['country_flag_url'] ?? '' ),
                );
            }
        } else if ( function_exists('pll_the_languages') ) {
            $active = pll_the_languages( array( 'raw' => 1 ) );
            foreach ( is_array($active) ? $active : array() as $language ) {
                $languages[] = array(
                    'code'    => (string) ( $language['slug'] ?? '' ),
                    'name'    => (string) ( $language['name'] ?? '' ),
                    'url'     => (string) ( $language['url'] ?? '' ),
                    'current' => ! empty( $language['current_lang'] ),
                    'flag'    => (string) ( $language['flag'] ?? '' ),
                );
            }
        }

        return $languages;
    }

    function add_fields_for_topbar_search() {
        register_rest_field( 'search-result', 'link', array (
            'get_callback' => function ($post_arr, $field_name, $request) {
                // Only post results carry a post ID: for term and post-format results the ID is a term ID.
                if ( 'post' !== $request['type'] ) {
                    return null;
                }
                return get_permalink( $post_arr['id']) ;
            }
        ));
    
        register_rest_field( 'search-result', 'excerpt', array (
            'get_callback' => function ($post_arr, $field_name, $request) {
                // Only post results carry a post ID: for term and post-format results the ID is a term ID.
                if ( 'post' !== $request['type'] ) {
                    return null;
                }
                return get_the_excerpt( $post_arr['id'] );
            }
        ));
    
        register_rest_field( 'search-result', 'image', array (
            'get_callback' => function ($post_arr, $field_name, $request) {
                // Only post results carry a post ID: for term and post-format results the ID is a term ID.
                if ( 'post' !== $request['type'] ) {
                    return null;
                }
                return get_the_post_thumbnail_url( $post_arr['id'], 'full' );
            }
        ));
    
        register_rest_field( 'search-result', 'post_date', array (
            'get_callback' => function ($post_arr, $field_name, $request) {
                // Only post results carry a post ID: for term and post-format results the ID is a term ID.
                if ( 'post' !== $request['type'] ) {
                    return null;
                }
                return get_the_date( 'j. F Y', $post_arr['id'] );
            }
        ));
    }
}