<?php

/**
 * Stores the access and ID tokens of each login sealed, so the database, the object cache and their backups never
 * hold a token anyone can read.
 *
 * The tokens are encrypted with a key derived from the random session token in the visitor's WordPress login cookie
 * (wordpress_logged_in_*) and the site's AUTH salt. WordPress only stores a hash of that session token, so the tokens
 * can only be decrypted during a request from that browser, and never again once its cookie is gone.
 *
 * Each login.bcc.no session (sid) has a marker that holds nothing secret. A back-channel logout deletes it, which
 * ends every WordPress session of that sid at once, without the browser. Each session belongs to the generation of
 * the marker it was stored with, so a marker that is created again (by a later login) doesn't bring them back.
 *
 * Who each session is for is sealed the same way (see save_person()), which lets a later login of the same person
 * in that browser keep the session.
 *
 * Data the plugin caches per person (e.g. their group memberships) is sealed with a key derived from their person
 * UID instead, so all their sessions share it (see load_person_cache()). A person-update event marks it as
 * outdated, by a keyed hash of the person's UID.
 *
 * Everything is stored as site transients: like the WordPress login, a session is shared by all sites of a network.
 * The tokens are stored per OIDC client though, so a site of the network that logs in with another client (or scope)
 * gets tokens of its own, and never those of another client.
 */
class BCC_Login_Session_Vault {
    const TOKENS_PREFIX = 'bcc_login_tokens_';
    const SID_PREFIX = 'bcc_login_sid_';
    const STATE_PREFIX = 'bcc_login_sid_by_state_';
    const PERSON_CACHE_PREFIX = 'bcc_login_person_cache_';
    const SESSION_PERSON_PREFIX = 'bcc_login_session_person_';
    const PERSON_UPDATED_PREFIX = 'bcc_login_person_updated_';
    const FORMAT = 'v1.';

    /** The OIDC client (and scope) this site logs in with. */
    private $_client;

    /**
     * @param string $client The OIDC client this site logs in with, and its scope.
     */
    function __construct( $client ) {
        $this->_client = (string) $client;
    }

    /**
     * Records who a WordPress session is for (the "person tag"), sealed like its tokens: a hash of the person's
     * subject (the ID token's sub), keyed with the session's token. Not in WordPress's own list of the user's
     * sessions, so storing it doesn't rewrite that list, and it can only be linked to a person with that browser's
     * login cookie. Lasts as long as the session.
     *
     * @param string $wp_token   The session's token.
     * @param int    $user_id
     * @param string $sub
     * @param int    $expiration When the session expires.
     * @return bool Whether it was stored. Without it, a later login just doesn't keep the session.
     */
    function save_person( $wp_token, $user_id, $sub, $expiration ) {
        $tag = $this->person_tag( $sub, $wp_token );
        $ttl = (int) $expiration - time();
        if ( '' === $tag || $ttl <= 0 ) {
            return false;
        }

        $storage_name = $this->session_person_name( $wp_token );
        $sealed = $this->seal( $wp_token, $storage_name, $user_id, array( 'p' => $tag ) );

        return null !== $sealed && set_site_transient( self::SESSION_PERSON_PREFIX . $storage_name, $sealed, $ttl );
    }

    /**
     * Whether a WordPress session is for this person (see save_person()).
     *
     * @param string $wp_token
     * @param int    $user_id
     * @param string $sub
     * @return bool
     */
    function is_person( $wp_token, $user_id, $sub ) {
        $tag = $this->person_tag( $sub, $wp_token );
        if ( '' === $tag ) {
            return false;
        }

        $storage_name = $this->session_person_name( $wp_token );
        $data = $this->open( $wp_token, $storage_name, $user_id, get_site_transient( self::SESSION_PERSON_PREFIX . $storage_name ) );

        return is_array( $data ) && isset( $data['p'] ) && is_string( $data['p'] ) && hash_equals( $tag, $data['p'] );
    }

    /**
     * Data cached for a person, e.g. their group memberships: for all their sessions, and on a network for every
     * site that asks for the same $name. Encrypted with a key derived from their person UID (and the salt), and
     * stored under a keyed hash of it, so neither whose it is nor what it holds can be read without that person's
     * real UID. Null if there's none, it's older than $max_age, or the person was updated (see person_updated())
     * since it was stored.
     *
     * @param string $person_uid
     * @param string $name       What's cached, e.g. 'groups|<the site's groups>'.
     * @param int    $max_age    In seconds.
     * @return mixed|null
     */
    function load_person_cache( $person_uid, $name, $max_age ) {
        $person_uid = strtolower( trim( (string) $person_uid ) );
        if ( '' === $person_uid ) {
            return null;
        }

        $storage_name = $this->person_cache_name( $person_uid, $name );
        $data = $this->open( $person_uid, $storage_name, 0, get_site_transient( self::PERSON_CACHE_PREFIX . $storage_name ) );

        if ( ! is_array( $data ) || ! array_key_exists( 'v', $data ) || ! isset( $data['t'] ) || (int) $data['t'] < time() - (int) $max_age ) {
            return null;
        }

        $updated = get_site_transient( self::PERSON_UPDATED_PREFIX . $this->person_name( $person_uid ) );
        if ( false !== $updated && (int) $updated >= (int) $data['t'] ) {
            return null;
        }

        return $data['v'];
    }

    /**
     * Caches data for a person (see load_person_cache()).
     *
     * @param string $person_uid
     * @param string $name
     * @param mixed  $value   Anything wp_json_encode() keeps as it is (arrays rather than objects).
     * @param int    $max_age In seconds.
     * @return bool Whether it was stored.
     */
    function save_person_cache( $person_uid, $name, $value, $max_age ) {
        $person_uid = strtolower( trim( (string) $person_uid ) );
        if ( '' === $person_uid || (int) $max_age <= 0 ) {
            return false;
        }

        $storage_name = $this->person_cache_name( $person_uid, $name );
        $sealed = $this->seal( $person_uid, $storage_name, 0, array( 'v' => $value, 't' => time() ) );

        return null !== $sealed && set_site_transient( self::PERSON_CACHE_PREFIX . $storage_name, $sealed, (int) $max_age );
    }

    /**
     * Marks what's cached for a person as outdated, e.g. after a person-update event.
     *
     * @param string $person_uid
     * @param int    $max_age    The longest anything is cached for, in seconds: the mark is kept that long.
     */
    function person_updated( $person_uid, $max_age ) {
        if ( '' !== trim( (string) $person_uid ) ) {
            set_site_transient( self::PERSON_UPDATED_PREFIX . $this->person_name( $person_uid ), time(), (int) $max_age );
        }
    }

    /**
     * Seals the tokens of a new login.
     *
     * @param string $wp_token     The token of the new WordPress session, which the login cookie will carry.
     * @param int    $user_id
     * @param string $sid          The login.bcc.no session ID, or '' if the ID token has none.
     * @param string $state        The state of the login, for the old back-channel logout.
     * @param string $access_token
     * @param string $id_token
     * @param int    $expiration   When the tokens expire (the ID token's exp).
     * @return bool Whether the tokens were stored.
     */
    function save( $wp_token, $user_id, $sid, $state, $access_token, $id_token, $expiration ) {
        $ttl = (int) $expiration - time();
        if ( '' === (string) $wp_token || '' === (string) $access_token || '' === (string) $id_token || $ttl <= 0 ) {
            return false;
        }

        $name = $this->tokens_name( $wp_token );
        $marker = '' !== (string) $sid ? $this->name( 'sid', $sid ) : bin2hex( random_bytes( 16 ) );

        // Several logins can share a sid (e.g. the sites of a network), so they share the marker's generation,
        // and the marker lasts until the last of them expires. Written before the tokens, right after it's read,
        // so a back-channel logout in between is as unlikely as can be. Read back rather than checking what
        // set_site_transient() returns, as it also returns false when the value doesn't change.
        $current = get_site_transient( self::SID_PREFIX . $marker );
        $current = is_array( $current ) && isset( $current['g'], $current['exp'] ) ? $current : null;
        $generation = $current ? (string) $current['g'] : bin2hex( random_bytes( 16 ) );
        $marker_expiration = max( $current ? (int) $current['exp'] : 0, (int) $expiration );
        set_site_transient(
            self::SID_PREFIX . $marker,
            array( 'g' => $generation, 'exp' => $marker_expiration ),
            $marker_expiration - time()
        );

        // Without the marker load() never accepts the tokens, so the next page would start the login again.
        // A login of the same sid at the same moment may have written another generation: the tokens take it.
        $stored = get_site_transient( self::SID_PREFIX . $marker );
        if ( ! is_array( $stored ) || ! isset( $stored['g'] ) ) {
            return false;
        }
        $generation = (string) $stored['g'];

        // Before the tokens, so the login fails (and stores nothing) if the old back-channel logout couldn't
        // find it. Read back for the same reason as the marker.
        if ( '' !== (string) $state ) {
            $state_name = self::STATE_PREFIX . $this->name( 'state', $state );
            set_site_transient( $state_name, $marker, $ttl );
            if ( get_site_transient( $state_name ) !== $marker ) {
                return false;
            }
        }

        $sealed = $this->seal( $wp_token, $name, $user_id, array(
            'at'  => (string) $access_token,
            'it'  => (string) $id_token,
            'exp' => (int) $expiration,
            'm'   => $marker,
            'g'   => $generation,
        ) );

        if ( null === $sealed || ! set_site_transient( self::TOKENS_PREFIX . $name, $sealed, $ttl ) ) {
            return false;
        }

        return true;
    }

    /**
     * The tokens of a WordPress session. Null if it has none (for this site's client), they can't be decrypted
     * (e.g. the cookie belongs to another user), they expired, or login.bcc.no ended the session.
     *
     * @param string $wp_token The session token from the login cookie.
     * @param int    $user_id  The user the login cookie belongs to.
     * @return array{access_token: string, id_token: string}|null
     */
    function load( $wp_token, $user_id ) {
        if ( '' === (string) $wp_token ) {
            return null;
        }

        $name = $this->tokens_name( $wp_token );
        $data = $this->open( $wp_token, $name, $user_id, get_site_transient( self::TOKENS_PREFIX . $name ) );

        if (
            ! is_array( $data )
            || ! isset( $data['at'], $data['it'], $data['exp'], $data['m'], $data['g'] )
            || ! is_string( $data['at'] ) || ! is_string( $data['it'] ) || ! is_string( $data['m'] ) || ! is_string( $data['g'] )
            || (int) $data['exp'] <= time()
        ) {
            return null;
        }

        // Ended by a back-channel logout, unless the marker of the same generation still exists.
        $marker = get_site_transient( self::SID_PREFIX . $data['m'] );
        if ( ! is_array( $marker ) || ! isset( $marker['g'] ) || ! hash_equals( (string) $marker['g'], $data['g'] ) ) {
            return null;
        }

        return array(
            'access_token' => $data['at'],
            'id_token'     => $data['it'],
        );
    }

    /**
     * Deletes the tokens of a WordPress session.
     *
     * @param string $wp_token
     */
    function delete( $wp_token ) {
        if ( '' !== (string) $wp_token ) {
            delete_site_transient( self::TOKENS_PREFIX . $this->tokens_name( $wp_token ) );
        }
    }

    /**
     * Ends every WordPress session of a login.bcc.no session.
     *
     * @param string $sid
     * @return bool Whether it has no sessions left: false if its marker couldn't be deleted.
     */
    function end_sid( $sid ) {
        return $this->delete_marker( $this->name( 'sid', $sid ) );
    }

    /**
     * Ends the sessions of the login with this state (the old back-channel logout).
     *
     * @param string $state
     * @return bool Whether it has no sessions left: false if its marker couldn't be deleted.
     */
    function end_state( $state ) {
        $name = self::STATE_PREFIX . $this->name( 'state', $state );
        $marker = get_site_transient( $name );

        // Kept if the marker is, so the logout can be retried.
        if ( is_string( $marker ) && '' !== $marker && ! $this->delete_marker( $marker ) ) {
            return false;
        }
        delete_site_transient( $name );

        return true;
    }

    /**
     * Deletes a marker, which ends the sessions stored with it.
     *
     * @param string $marker
     * @return bool Whether it's gone. Checked by reading it back, as delete_site_transient() also returns false
     *              when there was nothing to delete (e.g. the sessions had expired).
     */
    private function delete_marker( $marker ) {
        delete_site_transient( self::SID_PREFIX . $marker );
        return false === get_site_transient( self::SID_PREFIX . $marker );
    }

    /**
     * The name the tokens of a WordPress session are stored under, for this site's client.
     */
    private function tokens_name( $wp_token ) {
        return $this->name( 'tokens', $this->_client . '|' . $wp_token );
    }

    /**
     * The name data cached for a person is stored under (see load_person_cache()). Not per client: the data is the
     * person's.
     */
    private function person_cache_name( $person_uid, $name ) {
        return $this->name( 'person-cache', $name . '|' . $person_uid );
    }

    /**
     * The name a session's person tag is stored under (see save_person()). Not per client: the session is shared.
     */
    private function session_person_name( $wp_token ) {
        return $this->name( 'session-person', $wp_token );
    }

    /**
     * The person tag: a hash of the person's subject, keyed with the session's token (and the salt), or '' if
     * there's no subject or token.
     */
    private function person_tag( $sub, $wp_token ) {
        if ( '' === (string) $sub || '' === (string) $wp_token ) {
            return '';
        }

        return substr( hash_hmac( 'sha256', (string) $sub, $this->key( $wp_token, 'person' ) ), 0, 32 );
    }

    /**
     * The name a person's update mark is stored under (see person_updated()).
     */
    private function person_name( $person_uid ) {
        return $this->name( 'person-updated', strtolower( trim( (string) $person_uid ) ) );
    }

    /**
     * The name to store something under, keyed with the site's salt so it can't be worked out from the value.
     */
    private function name( $purpose, $value ) {
        return substr( hash_hmac( 'sha256', $purpose . '|' . $value, wp_salt( 'auth' ) ), 0, 32 );
    }

    /**
     * The key for what's sealed, per $name. Needs both the secret and the salt. The secret is the session token
     * (only the browser has it) for what's sealed with a session, its tokens and person tag, and the person UID for
     * what's cached per person.
     */
    private function key( $secret, $name ) {
        return hash_hkdf( 'sha256', $secret, 32, 'bcc-login tokens ' . $name, wp_salt( 'auth' ) );
    }

    /**
     * Ties the sealed data to where it's stored and to the user (0 for what's cached per person), so it can't be
     * used for another.
     */
    private function additional_data( $name, $user_id ) {
        return 'bcc-login tokens ' . $name . ' ' . (int) $user_id;
    }

    /**
     * Encrypts the data with XChaCha20-Poly1305, from PHP's sodium extension or WordPress's sodium_compat.
     *
     * @param string $secret See key().
     * @return string|null
     */
    private function seal( $secret, $name, $user_id, $data ) {
        $json = wp_json_encode( $data );
        if ( false === $json ) {
            return null;
        }

        try {
            $nonce = random_bytes( 24 );
            $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                $json,
                $this->additional_data( $name, $user_id ),
                $nonce,
                $this->key( $secret, $name )
            );
        } catch ( Throwable $e ) {
            error_log( 'BCC Login: Could not seal data: ' . $e->getMessage() );
            return null;
        }

        return self::FORMAT . base64_encode( $nonce . $ciphertext );
    }

    /**
     * Decrypts sealed data, or returns null if that fails.
     *
     * @param string $secret See key().
     * @return array|null
     */
    private function open( $secret, $name, $user_id, $sealed ) {
        if ( ! is_string( $sealed ) || 0 !== strpos( $sealed, self::FORMAT ) ) {
            return null;
        }

        // At least the 24-byte nonce and the 16-byte tag.
        $raw = base64_decode( substr( $sealed, strlen( self::FORMAT ) ), true );
        if ( false === $raw || strlen( $raw ) < 40 ) {
            return null;
        }

        try {
            $json = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                substr( $raw, 24 ),
                $this->additional_data( $name, $user_id ),
                substr( $raw, 0, 24 ),
                $this->key( $secret, $name )
            );
        } catch ( Throwable $e ) {
            return null;
        }

        $data = is_string( $json ) ? json_decode( $json, true ) : null;
        return is_array( $data ) ? $data : null;
    }
}
