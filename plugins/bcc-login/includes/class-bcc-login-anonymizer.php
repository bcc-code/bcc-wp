<?php

/**
 * Anonymized person UIDs: what sites store instead of the real person UID, e.g. for bookmarks or read receipts,
 * and the usernames of the accounts that "Create missing users" creates.
 *
 * An anonymized person UID is an HMAC-SHA256 of the real one (lowercased), with a random key that's generated
 * once per installation, shortened to 32 hex characters. A network shares one key, like it shares its users.
 *
 * Unlike WordPress's salts, the key must never change: what sites stored under the anonymized UIDs would no longer
 * match their person. So it's kept when the plugin is uninstalled, and must be kept when the database is moved,
 * copied or restored, which it is by default, as it's stored in the database (a network option).
 *
 * Without the key the anonymized UIDs can't be traced back to a person. With it, e.g. from a copy of the database,
 * one can only check whether a given real UID matches, so the real UIDs have to come from elsewhere.
 */
class BCC_Login_Anonymizer {
    const KEY_OPTION = 'bcc_login_anonymization_key';

    /** The key, once read: it never changes. */
    private static $key = null;

    /**
     * The anonymized form of a person UID, or '' if there's none (or the key couldn't be read or stored).
     *
     * @param string $person_uid
     * @return string 32 lowercase hex characters, or ''.
     */
    static function person_uid( $person_uid ) {
        $person_uid = strtolower( trim( (string) $person_uid ) );
        $key = '' !== $person_uid ? self::key() : '';

        return '' !== $key ? substr( hash_hmac( 'sha256', $person_uid, $key ), 0, 32 ) : '';
    }

    /**
     * The installation's key: from the option, or generated the first time it's needed.
     *
     * @return string '' if it couldn't be read or stored.
     */
    private static function key() {
        if ( null === self::$key ) {
            $key = get_site_option( self::KEY_OPTION );
            self::$key = self::is_key( $key ) ? $key : self::create_key();
        }

        return self::$key;
    }

    /**
     * Stores a new key, unless another request already did. The key is never replaced, so this is the only place
     * it's written: under a database lock, and checked in the table itself rather than through the option caches,
     * which may still say it's missing. add_option() would replace a key that another request added at the same
     * moment, and add_site_option() could add a second one.
     *
     * @return string The stored key, or '' if it couldn't be stored.
     */
    private static function create_key() {
        global $wpdb;

        $lock = 'bcc_login_anonymization_key_' . get_current_network_id();
        $locked = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) );

        $key = self::read_stored_key();
        if ( ! self::is_key( $key ) ) {
            $new_key = bin2hex( random_bytes( 32 ) );

            if ( is_multisite() ) {
                $wpdb->insert( $wpdb->sitemeta, array(
                    'site_id'    => get_current_network_id(),
                    'meta_key'   => self::KEY_OPTION,
                    'meta_value' => $new_key,
                ) );
            } else {
                // INSERT IGNORE: should the lock be unavailable, a key that another request added stays.
                $wpdb->query( $wpdb->prepare(
                    "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'on')",
                    self::KEY_OPTION,
                    $new_key
                ) );
            }

            $key = self::read_stored_key();
        }

        if ( $locked ) {
            $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }

        // The option caches may still say it's missing.
        if ( is_multisite() ) {
            $network_id = get_current_network_id();
            wp_cache_delete( "$network_id:" . self::KEY_OPTION, 'site-options' );
            wp_cache_delete( "$network_id:notoptions", 'site-options' );
        } else {
            wp_cache_delete( self::KEY_OPTION, 'options' );
            wp_cache_delete( 'notoptions', 'options' );
            wp_cache_delete( 'alloptions', 'options' );
        }

        if ( ! self::is_key( $key ) ) {
            error_log( 'BCC Login: Could not store the key for anonymized person UIDs.' );
            return '';
        }

        return $key;
    }

    /**
     * The key as stored in the database, bypassing the option caches. Of two rows (a network without the lock),
     * the first one counts, as for get_site_option().
     *
     * @return string|null
     */
    private static function read_stored_key() {
        global $wpdb;

        if ( is_multisite() ) {
            return $wpdb->get_var( $wpdb->prepare(
                "SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d ORDER BY meta_id LIMIT 1",
                self::KEY_OPTION,
                get_current_network_id()
            ) );
        }

        return $wpdb->get_var( $wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            self::KEY_OPTION
        ) );
    }

    private static function is_key( $key ) {
        return is_string( $key ) && 1 === preg_match( '/^[0-9a-f]{64}$/', $key );
    }
}
