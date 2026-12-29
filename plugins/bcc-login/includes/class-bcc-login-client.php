<?php

class BCC_Login_Client {

    /** The 'oidc_token_id' cookie that themes see for a logged-in visitor, see add_legacy_token_compat(). */
    const LEGACY_TOKEN_ID = 'current';

    private BCC_Login_Settings $_settings;
    private BCC_Login_Session_Vault $_vault;
    private $STATE_TIME_LIMIT = 180;

    /** The current visitor's session (see get_session()), and who it was loaded for. */
    private $_session = null;
    private $_session_for = null;

    function __construct( BCC_Login_Settings $settings) {
        $this->_settings = $settings;
        $this->_vault = new BCC_Login_Session_Vault( $settings->client_id . ' ' . $settings->scope );
        add_action( 'parse_request', array( $this, 'on_parse_request' ) );
        add_action( 'init', array( $this, 'add_legacy_token_compat' ), 1 );
        add_shortcode( 'bcc_person_uid', array( $this, 'get_current_user_person_uid' ) );
    }

    function start_login($reauth = false) {
        $state = $this->create_authentication_state();
        $auth_url = $this->get_authorization_url( $state, $reauth );

        // WP Engine doesn't cache pages with wordpress_* cookie set
        setcookie('wordpress_nocache', 'true');
        // The browser may come straight here with the cookie of a login that has ended, and the next one replaces it
        $this->clear_browser_cache( wp_get_session_token() );
        wp_redirect( $auth_url );
        exit;
    }

    /**
     * @param bool $delete_tokens False to keep the session's tokens, e.g. when the login is only started again
     *                            because they couldn't be loaded: a failed read then doesn't lose them, and the
     *                            new login replaces them anyway.
     */
    function end_login( $delete_tokens = true ) {
        // At 'wp_logout' WordPress has already ended its session and forgotten the user, but the request
        // still carries the login cookie, so the session's tokens can still be found.
        $wp_token = wp_get_session_token();
        if ( $delete_tokens ) {
            $this->_vault->delete( $wp_token );
        }

        // Also when the tokens are kept: login.bcc.no may have ended the session, and this is the first answer to
        // the browser since.
        $this->clear_browser_cache( $wp_token );
        $this->reset_session();
        $this->clear_has_user_logged_in_previously();
    }

    /**
     * Clears the browser's cache of the site, which may still have the access token of the login in the request's
     * cookie, see get_access_token_max_age().
     *
     * @param string $wp_token The session token from the login cookie, '' if there is none.
     */
    private function clear_browser_cache( $wp_token ) {
        if ( '' !== $wp_token && ! headers_sent() ) {
            header( 'Clear-Site-Data: "cache"' );
        }
    }

    /**
     * Determines if the visitor's WordPress login has a valid session: its tokens are stored and haven't
     * expired, and the session hasn't been ended via a global backchannel sign-out.
     */
    function is_session_valid( ) {
        return null !== $this->get_session();
    }

    /**
     * Ends the sessions of a login.bcc.no session (backchannel logout), in every browser that uses it.
     *
     * @param string $sid
     * @return bool Whether the sessions are ended (or there were none).
     */
    function end_session_by_sid( $sid ) {
        $ended = $this->_vault->end_sid( $sid );
        $this->reset_session();
        return $ended;
    }

    /**
     * Ends the sessions of the login with this state (the old backchannel logout).
     *
     * @param string $state
     * @return bool Whether the sessions are ended (or there were none).
     */
    function end_session_by_state( $state ) {
        $ended = $this->_vault->end_state( $state );
        $this->reset_session();
        return $ended;
    }


    private function create_authentication_state() : Auth_State{
        // New state w/ timestamp.
        $obj_state = new Auth_State();
        $obj_state->state = md5( openssl_random_pseudo_bytes(16) . microtime( true ) );
        $obj_state->return_url = $this->get_current_url();
        set_transient( 'oidc_auth_state_' . $obj_state->state, $obj_state, $this->STATE_TIME_LIMIT );

        // Bind the state to the browser that started the login.
        setcookie( $this->state_cookie_name( $obj_state->state ), '1', array(
            'expires'  => time() + $this->STATE_TIME_LIMIT,
            'path'     => '/',
            'secure'   => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax', // Sent on the identity provider's redirect back (a top-level GET).
        ) );

        return $obj_state;
    }

    private function state_cookie_name( $state ) {
        return 'bcc_login_state_' . $state;
    }

    /**
     * A parameter of the request's query string, or '' if it's missing or not a string.
     *
     * Read from the query string itself: when a rewrite rule matches the request, as one does for
     * the redirect URI with pretty permalinks, WordPress removes $_GET['error'] while parsing the
     * request, before 'parse_request' runs.
     */
    private function get_query_param( $name ) {
        $params = $_GET;
        if ( isset( $_SERVER['QUERY_STRING'] ) && is_string( $_SERVER['QUERY_STRING'] ) ) {
            parse_str( $_SERVER['QUERY_STRING'], $params );
        }
        return isset( $params[ $name ] ) && is_string( $params[ $name ] ) ? $params[ $name ] : '';
    }

    /**
     * Shows that the identity provider ended the login with an error, e.g. 'access_denied' when the
     * person cancelled or isn't allowed in. Only codes made of lowercase letters and underscores,
     * as OAuth's are, are shown, so a crafted link can't put other text on the page.
     */
    private function show_login_error( $error ) {
        if ( ! preg_match( '/^[a-z_]{1,64}$/', $error ) ) {
            $error = 'unknown_error';
        }

        wp_die(
            sprintf(
                '%s<br><br><a href="%s">%s</a><br><br><a href="%s">%s</a>',
                /* translators: %s: the error code from the identity provider, e.g. access_denied */
                esc_html( sprintf( __( 'The login could not be completed (%s).', 'bcc-login' ), $error ) ),
                esc_url( wp_login_url() ),
                esc_html__( 'Try again', 'bcc-login' ),
                esc_url( home_url() ),
                esc_html__( 'Go to the front page', 'bcc-login' )
            ),
            esc_html__( 'Login failed', 'bcc-login' ),
            array(
                'response' => 401,
            )
        );
    }

    function on_parse_request( $query ){
        if ( $this->is_redirect_url() ) {
           $this->complete_login();
           exit;
        }
    }

    function is_redirect_url( ){
        $current_url = $this->get_current_url();
        if ( strpos( $current_url, $this->_settings->redirect_uri ) ) {
           return true;
        }
    }

    private function complete_login() {
        $code = $this->get_query_param( 'code' );
        $state = $this->get_query_param( 'state' );

        // The identity provider sends 'error' instead of 'code' when the login failed or was cancelled.
        $error = $this->get_query_param( 'error' );
        if ( '' !== $error ) {
            $this->show_login_error( $error );
        }

        $obj_state = '' !== $state ? get_transient( 'oidc_auth_state_' . $state ) : false;

        // Only complete a login started in this browser, and only once. The cookie name comes from
        // the stored state, which this site generated, not from the query string.
        if ( is_object( $obj_state ) && empty( $_COOKIE[ $this->state_cookie_name( $obj_state->state ) ] ) ) {
            $obj_state = false;
        }

        if ( is_object( $obj_state ) && '' !== $code ) {
            delete_transient( 'oidc_auth_state_' . $obj_state->state );
            setcookie( $this->state_cookie_name( $obj_state->state ), '', array(
                'expires'  => time() - HOUR_IN_SECONDS,
                'path'     => '/',
                'secure'   => is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ) );

            $tokens = $this->request_tokens( $code );
            $id_token = $tokens['id_token'] ?? '';
            $access_token = $tokens['access_token'] ?? '';

            $id_token_claims = BCC_Login_Token_Utility::get_token_claims( $id_token );
            $this->login_user( $id_token_claims, $access_token, $id_token, $state );
            $this->set_has_user_logged_in_previously();

            wp_redirect( $obj_state->return_url );
        } else {
            wp_redirect( home_url() );
        }
    }

    private function login_user( $id_token_claims, $access_token, $id_token, $state  ) {
        $person_id = $id_token_claims['https://login.bcc.no/claims/personId'];
        $email = $id_token_claims['email'];
        $sid = $id_token_claims['sid'] ?? '';

        $email_verified = $id_token_claims['email_verified'] ?? null;
        $user = $this->get_user_by_identity( $person_id, $email, $email_verified );

        if ( ! $user ) {
            if ( $id_token_claims['https://login.bcc.no/claims/hasMembership'] == false ) {
                echo 'Invalid user.';
                exit;
            }
            if ( $this->_settings->create_missing_users ) {
                $user = $this->create_new_user( $person_id, $this->email_for_new_user( $email, $email_verified ), $id_token_claims );
            } else {
                $user = $this->get_common_login( $id_token_claims );
            }
        } else {
            // Allow plugins / themes to take action using current claims on existing user (e.g. update role).
            // do_action( 'openid-connect-generic-update-user-using-current-claim', $user, $user_claim );
        }

        if ( ! is_a( $user, 'WP_User' ) || ! $user->exists() ) {
            wp_die( 'User does not exist.' );
        }

        // Login the found / created user.
        $expiration = (int) $id_token_claims['exp'];
        $manager = WP_Session_Tokens::get_instance( $user->ID );

        // The person may already be logged in to WordPress in this browser, e.g. when a site of the network that
        // logs in with another client needs tokens of its own. They keep that session: a new one would replace
        // the login cookie, and with it the tokens of the other sites, which would then have to log in again.
        $person = $this->_vault->person( $id_token_claims['sub'] ?? '' );
        $token = $this->get_session_token_of_person( $manager, $person, $expiration );
        $is_new_session = '' === $token;

        if ( $is_new_session ) {
            $attach_person = function ( $session ) use ( $person ) {
                $session['bcc_login_person'] = $person;
                return $session;
            };
            add_filter( 'attach_session_information', $attach_person );
            $token = $manager->create( $expiration );
            remove_filter( 'attach_session_information', $attach_person );
        }

        // Seal the tokens with the session's token, which only the login cookie carries. Without them the
        // session wouldn't be valid, and the next page would start the login again.
        if ( ! $this->_vault->save( $token, $user->ID, $sid, $state, $access_token, $id_token, $expiration ) ) {
            if ( $is_new_session ) {
                $manager->destroy( $token );
            }
            error_log( 'BCC Login: Could not store the tokens of a login (a token is missing, the ID token has expired or encryption failed).' );
            wp_die( esc_html__( 'The login could not be completed. Please try again later.', 'bcc-login' ) );
        }
        $this->reset_session();

        // You did great, have a cookie!
        wp_set_auth_cookie( $user->ID, false, '', $token );
        do_action( 'wp_login', $user->user_login, $user );
    }

    
    /**
     * The token of the WordPress session this browser already has, if it's one of the user's and the same
     * person logged in to it. It then lasts at least until the new tokens expire. '' otherwise.
     *
     * @param WP_Session_Tokens $manager    The user's sessions.
     * @param string            $person     Who the login is for, see BCC_Login_Session_Vault::person().
     * @param int               $expiration When the new tokens expire.
     * @return string
     */
    private function get_session_token_of_person( $manager, $person, $expiration ) {
        $token = wp_get_session_token();
        $session = '' !== $person && '' !== $token ? $manager->get( $token ) : null;

        if ( ! is_array( $session ) || ! hash_equals( $person, (string) ( $session['bcc_login_person'] ?? '' ) ) ) {
            return '';
        }

        if ( (int) ( $session['expiration'] ?? 0 ) < $expiration ) {
            $session['expiration'] = $expiration;
            $manager->update( $token, $session );

            // update() returns nothing, so read it back. If the session couldn't be extended, it would end
            // before the new tokens: a new session lasts as long as they do.
            $updated = $manager->get( $token );
            if ( ! is_array( $updated ) || (int) ( $updated['expiration'] ?? 0 ) < $expiration ) {
                return '';
            }
        }

        return $token;
    }

    /** Set a long-lived cookie indicating that the user has logged in previously */
    function set_has_user_logged_in_previously() {
        $cookieName = 'wp_has_logged_in';
        $cookieValue =  time();
        $expirationTime = time() + (10 * 365 * 24 * 60 * 60); // 10 years from now
        $path = '/'; // The cookie will be available across the entire domain

        setcookie($cookieName, $cookieValue, $expirationTime, $path);
    }

    /** Read cookie to determine whether user has logged in previously */
    function has_user_logged_in_previously() {
        $cookieName = 'wp_has_logged_in';
        if (isset($_COOKIE[$cookieName])) {
            $cookieValue = $_COOKIE[$cookieName];
            if (!empty($cookieValue)) {
                return true;
            }
        } 
        return false;
    }

    function clear_has_user_logged_in_previously() {
        $cookieName = 'wp_has_logged_in';
        $expirationTime = time() + 3600; // An hour in the past
        $path = '/'; // The cookie will be available across the entire domain
        setcookie($cookieName, '', $expirationTime, $path);
    }

    function create_new_user( $person_id, $email, $id_token_claims ) {
        // Default username & email to the subject identity.
        $username = $person_id;
        $email = $email;
        $nickname = $id_token_claims['given_name'];
        $displayname = $id_token_claims['name'];
        $values_missing = false;

        $user_data = array(
            'user_login' => $username,
            'user_pass' => wp_generate_password( 32, true, true ),
            'user_email' => $email,
            'display_name' => $displayname,
            'nickname' => $nickname,
            'first_name' => isset( $id_token_claims['given_name'] ) ? $id_token_claims['given_name'] : '',
            'last_name' => isset( $id_token_claims['family_name'] ) ? $id_token_claims['family_name'] : '',
        );

        // Create the new user.
        $uid = wp_insert_user( $user_data );

        // Make sure we didn't fail in creating the user.
        if ( is_wp_error( $uid ) ) {
            echo 'User creation failed.';
            exit;
        }

        // Retrieve our new user.
        return get_user_by( 'id', $uid );
    }

    function get_common_login( $user_claim ) {
        if ( $user_claim[$this->_settings->member_organization_claim_type] == $this->_settings->member_organization_name ) {
            return BCC_Login_Users::get_member();
        }

        return BCC_Login_Users::get_subscriber();
    }

    /**
     * Finds the WordPress user for a login: by person ID in the login field, then by email.
     *
     * Both lookups are exact (ignoring case). get_user_by( 'login' ) passes the value through
     * sanitize_user(), which drops characters, so a user only counts if their stored login or
     * email is the claimed value. On a network, only users of this site count, as with the
     * WP_User_Query search used before. An email the identity provider marks as unverified is
     * never used to link an account.
     */
    function get_user_by_identity( $person_id, $email, $email_verified = null ){
        $find = function ( $field, $value ) {
            $user = get_user_by( $field, $value );
            $stored = $user ? ( 'email' === $field ? $user->user_email : $user->user_login ) : '';
            if ( ! $user || strtolower( (string) $stored ) !== strtolower( (string) $value ) ) {
                return false;
            }
            return ( ! is_multisite() || is_user_member_of_blog( $user->ID ) ) ? $user : false;
        };

        // 1. Lookup by person_id in user login field
        if ( ! empty( $person_id ) ) {
            $user = $find( 'login', $person_id );
            if ( $user ) {
                return $user;
            }
        }

        // 2. Lookup by email (in the email or login field), unless the provider says it's unverified
        if ( ! empty( $email ) && ! $this->is_email_unverified( $email_verified ) ) {
            $user = $find( 'email', $email ) ?: $find( 'login', $email );
            if ( $user ) {
                return $user;
            }
        }

        return false;
    }

    /**
     * Whether the identity provider marks the email as unverified (`email_verified` false or "false").
     * A missing claim (null) doesn't count as unverified.
     */
    private function is_email_unverified( $email_verified ) {
        return null !== $email_verified
            && false === filter_var( $email_verified, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
    }

    /**
     * The email to give a new user. An unverified email that already belongs to another account
     * is left out, so the new account can still be created (WordPress requires unique emails);
     * the person is found by their person ID next time.
     */
    private function email_for_new_user( $email, $email_verified ) {
        if ( $this->is_email_unverified( $email_verified ) && ! empty( $email ) && email_exists( $email ) ) {
            return '';
        }
        return $email;
    }

    private function get_full_redirect_url() {
        return trim( site_url(), '/' ) . '/' . ltrim( $this->_settings->redirect_uri, '/' );
    }

    private function get_current_url() {
        global $wp;
        if(isset($_GET['redirect_to'])) {
            if( $this->parse_url_origin($_GET['redirect_to']) !==  $this->parse_url_origin(site_url()) ) {
                return "/";
            }
            
            return $_GET['redirect_to'];
        }

        // If the Permalink Structure is set to Plain we use the old solution with $_SERVER
        if( get_option('permalink_structure') != "") {
            return add_query_arg( $_SERVER['QUERY_STRING'], '', home_url( $wp->request ) );
        }
        else {
            // We replace 'wp-login.php' to 'wp-admin' to avoid the redirect loop when logging through SSO directly to the admin dashboard
            return $_SERVER['REQUEST_SCHEME'] . '://' . $_SERVER['HTTP_HOST'] . str_replace('wp-login.php', 'wp-admin', $_SERVER['REQUEST_URI']);
        }
    }

    private function parse_url_origin($url) {
        $origin = "";

        $parsed = parse_url($url);

        if ($parsed === false) {
            return $origin;
        }
        if(isset($parsed['scheme']))
            $origin .= $parsed['scheme'] . "://";

        if(isset($parsed['host']))
            $origin .= $parsed['host'];

        if(isset($parsed['port']))
            $origin .= ":" . $parsed['port'];

        return $origin;
    }

    private function get_authorization_url( Auth_State $state, $reauth = false ) {
        $url = sprintf(
            '%1$s%2$sresponse_type=code&scope=%3$s&client_id=%4$s&state=%5$s&redirect_uri=%6$s&audience=%7$s',
            $this->_settings->authorization_endpoint,
            '?',
            rawurlencode( $this->_settings->scope ),
            rawurlencode( $this->_settings->client_id ),
            $state->state,
            rawurlencode( $this->get_full_redirect_url() ),
            rawurlencode( 'https://widgets.brunstad.org' )
        );
        if ($reauth) {
            $url = $url . "&prompt=login";
        }
        return $url;
    }

    private function request_tokens( $code ) {
        $parsed_url = parse_url( $this->_settings->token_endpoint );
        $host = $parsed_url['host'];

        $request = array(
            'body' => array(
                'code'          => $code,
                'client_id'     => $this->_settings->client_id,
                'client_secret' => $this->_settings->client_secret,
                'redirect_uri'  => $this->get_full_redirect_url(),
                'grant_type'    => 'authorization_code',
                'scope'         => $this->_settings->scope,
            ),
            'headers' => array( 'Host' => $host ),
        );

        $response = wp_remote_post( $this->_settings->token_endpoint, $request );

        if ( is_wp_error( $response ) ) {
            wp_die( $response->get_error_message() );
        }

        if ( ! isset( $response['body'] ) ) {
            wp_die( 'Token body is missing' );
        }

        // Extract the token response from token.
        $result = json_decode( $response['body'], true );

        // Check that the token response body was able to be parsed.
        if ( is_null( $result ) ) {
            wp_die( 'Invalid token' );
        }

        if ( isset( $result['error'] ) ) {
            $error = $result['error'];
            $error_description = $error;

            if ( isset( $result['error_description'] ) ) {
                $error_description = $result['error_description'];
            }

            echo esc_html( $error . ': ' . $error_description );

            exit;
        }

        return $result;
    }

    /**
     * The current visitor's session: the tokens of their WordPress login and the claims in them, or null if
     * they aren't logged in or their login has no valid session (see is_session_valid()).
     *
     * The visibility checks ask for it many times per request, so it's decrypted once and loaded again only
     * when the user or their login changes. It has no side effects, so it's safe while a page is rendered.
     *
     * @return array{access_token: string, id_token: string, access_claims: array, id_claims: array}|null
     */
    private function get_session() {
        $user_id = get_current_user_id();
        $wp_token = $user_id ? wp_get_session_token() : '';
        $session_for = $user_id . '|' . hash( 'sha256', $wp_token );

        if ( $session_for !== $this->_session_for ) {
            $this->_session_for = $session_for;
            $this->_session = null;

            $tokens = $this->_vault->load( $wp_token, $user_id );
            if ( $tokens ) {
                $this->_session = $tokens + array(
                    'access_claims' => (array) BCC_Login_Token_Utility::get_token_claims( $tokens['access_token'] ),
                    'id_claims'     => (array) BCC_Login_Token_Utility::get_token_claims( $tokens['id_token'] ),
                );
            }
        }

        return $this->_session;
    }

    /** Loads the session again the next time it's needed, e.g. after it was stored or ended. */
    private function reset_session() {
        $this->_session = null;
        $this->_session_for = null;
    }

    /**
     * The access token of the current visitor, or '' if their WordPress login has no valid session.
     *
     * @return string
     */
    public function get_current_access_token() {
        $session = $this->get_session();
        return $session ? $session['access_token'] : '';
    }

    /**
     * The address of the token endpoint for the current visitor's access token, or '' if they have none.
     *
     * The browser may keep the endpoint's answer for a while (see get_access_token_max_age()), so the address
     * differs per token: after a new login, also by someone else, the browser asks again.
     *
     * @return string
     */
    public function get_access_token_url() {
        $token = $this->get_current_access_token();
        return '' === $token ? '' : site_url( '?bcc-login=access-token&v=' . $this->get_access_token_key( $token ) );
    }

    /**
     * How many seconds the browser may keep the current visitor's access token: an hour at most, and never longer
     * than the token is valid or the login lasts (the ID token's exp). 0 if the request isn't for the address of
     * this token, see get_access_token_url(), or if logging out couldn't clear every copy, see
     * is_login_shared_between_hosts().
     *
     * @param string $key The key in the request's address.
     * @return int
     */
    public function get_access_token_max_age( $key ) {
        $session = $this->get_session();
        if ( ! $session || ! is_string( $key ) || ! hash_equals( $this->get_access_token_key( $session['access_token'] ), $key ) ) {
            return 0;
        }
        if ( $this->is_login_shared_between_hosts() ) {
            return 0;
        }
        $expiration = min( (int) ( $session['access_claims']['exp'] ?? 0 ), (int) ( $session['id_claims']['exp'] ?? 0 ) );
        return max( 0, min( HOUR_IN_SECONDS, $expiration - time() ) );
    }

    /**
     * Whether a login on this site also counts on sites of the network with another host. Logging out then ends it
     * on all of them, but can only clear the browser's cache of the host it happens on.
     */
    private function is_login_shared_between_hosts() {
        return is_multisite() && COOKIE_DOMAIN
            && get_sites( array( 'domain__not_in' => array( get_site()->domain ), 'count' => true ) ) > 0;
    }

    /** Tells tokens apart in an address, without giving anything of the token away. */
    private function get_access_token_key( $token ) {
        return substr( wp_hash( 'bcc-login-access-token|' . $token ), 0, 16 );
    }

    /**
     * The ID token of the current visitor, or '' if their WordPress login has no valid session.
     *
     * @return string
     */
    public function get_current_id_token() {
        $session = $this->get_session();
        return $session ? $session['id_token'] : '';
    }

    /**
     * The claims in the current visitor's ID token (e.g. given_name), or an empty array if their WordPress
     * login has no valid session.
     *
     * @return array
     */
    public function get_current_id_token_claims() {
        $session = $this->get_session();
        return $session ? $session['id_claims'] : array();
    }

    /**
     * Earlier versions stored the tokens as transients named after the 'oidc_token_id' cookie, and some themes
     * read them from there, e.g. get_transient( 'oidc_id_token_' . $_COOKIE['oidc_token_id'] ). For a logged-in
     * visitor this keeps that working: those reads get the tokens of their session, and nothing is stored for it.
     * Themes should use get_current_access_token(), get_current_id_token() or get_current_id_token_claims()
     * (via bcc_login()->get_client()) instead, as this will be removed.
     *
     * An 'oidc_token_id' cookie that an earlier version set is ignored, so such reads can't reach tokens that
     * are still in the database.
     *
     * Only for pages the theme renders: scripts that load WordPress themselves, like the old BCC Signon
     * plugin's access-token.php, which keeps what it reads in the PHP session, don't get the tokens.
     */
    function add_legacy_token_compat() {
        unset( $_COOKIE['oidc_token_id'] );

        if ( ! wp_using_themes() || ! is_user_logged_in() ) {
            return;
        }

        $_COOKIE['oidc_token_id'] = self::LEGACY_TOKEN_ID;
        add_filter( 'pre_transient_oidc_access_token_' . self::LEGACY_TOKEN_ID, array( $this, 'get_current_access_token' ) );
        add_filter( 'pre_transient_oidc_id_token_' . self::LEGACY_TOKEN_ID, array( $this, 'get_current_id_token' ) );
    }

    public function get_current_user_person_uid() {
        $session = $this->get_session();
        return $session['access_claims']['https://login.bcc.no/claims/personUid'] ?? false;
    }

    public function get_current_user_level() {
        // Check if user is logged in to Wordpress
        if (!is_user_logged_in()) {
            return BCC_Login_Visibility::VISIBILITY_PUBLIC;
        }

        return $this->get_user_level_based_on_claims();
    }

    public function get_user_level_based_on_claims() {
        // Without a valid session there are no claims
        $session = $this->get_session();
        if ( ! $session ) {
            return BCC_Login_Visibility::VISIBILITY_PUBLIC;
        }

        $claims = $session['id_claims'];

        // Check if users member organization matches site member organization
        if (isset($claims[$this->_settings->member_organization_claim_type]))
        {
            $user_member_org = trim($claims[$this->_settings->member_organization_claim_type]);
            $site_member_orgs = array_map('trim', explode(",",$this->_settings->member_organization_name));
            if ($user_member_org !== '' && ($user_member_org == $this->_settings->member_organization_name || in_array($user_member_org, $site_member_orgs))) {
                return BCC_Login_Visibility::VISIBILITY_MEMBER;
            }
        }

        // Check if user has membership (subscriber)
        if (
            isset($claims[$this->_settings->has_membership_claim_type]) &&
            $claims[$this->_settings->has_membership_claim_type] == true 
        ) {
            return BCC_Login_Visibility::VISIBILITY_SUBSCRIBER;
        } else {
            return BCC_Login_Visibility::VISIBILITY_PUBLIC;
        }
    }
}


class Auth_State {
    public $state;
    public $return_url = '';
}
