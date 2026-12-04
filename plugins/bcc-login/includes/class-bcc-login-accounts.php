<?php

/**
 * The accounts BCC Login creates for people ("Create missing users"), and the one-time conversion of the
 * subscriber accounts it created before 1.4.
 *
 * An account the plugin manages carries the user meta 'bcc_login_account' = 'anonymous': nothing identifies the
 * person. Its username (and URL slug) is their anonymized person UID, and it has no email or name: WordPress shows
 * the username as the name. It keeps that username if the person later gets another role. Accounts without the meta
 * aren't changed.
 *
 * Before 1.4 the plugin created accounts with the person ID as username and the person's email and names. The
 * conversion picks out those of them that are still at subscriber level, by their shape: a username of only digits
 * (a person ID), a nickname other than the username, and no role above subscriber on any site of the network. The
 * plugin set the nickname to the person's given name, where WordPress's own user screens, WP-CLI and hosting
 * dashboards leave it the username. Accounts with a role above subscriber (editors, authors, administrators...),
 * network administrators, the plugin's shared accounts and accounts created another way are left as they are, with
 * their email and names.
 *
 * The conversion runs once per installation (WP-Cron) and removes the email and names right away. The username stays
 * the person ID until the person's next login, as the anonymized person UID can only be worked out then: their real
 * UID isn't stored. The renaming logs the person out of their other browsers once, as the WordPress login cookie
 * holds the username.
 */
class BCC_Login_Accounts {
    const META = 'bcc_login_account';
    const ANONYMOUS = 'anonymous';

    const CONVERSION_HOOK = 'bcc_login_convert_accounts';
    const CONVERTED_OPTION = 'bcc_login_accounts_converted';
    const PROGRESS_OPTION = 'bcc_login_accounts_converted_up_to';

    /** The roles that aren't above subscriber. */
    const BASIC_ROLES = array( 'subscriber', 'bcc-login-member' );

    function __construct() {
        add_action( self::CONVERSION_HOOK, array( __CLASS__, 'convert_accounts' ) );

        // WordPress doesn't run activation hooks on plugin updates, so the conversion is scheduled by the first
        // request that loads this code.
        add_action( 'init', array( $this, 'schedule' ) );
    }

    function schedule() {
        if ( ! get_site_option( self::CONVERTED_OPTION ) && ! wp_next_scheduled( self::CONVERSION_HOOK ) ) {
            wp_schedule_single_event( time(), self::CONVERSION_HOOK );
        }
    }

    static function unschedule() {
        wp_clear_scheduled_hook( self::CONVERSION_HOOK );
    }

    /**
     * Marks an account the plugin just created (see BCC_Login_Client::create_new_user()).
     *
     * @param int $user_id
     */
    static function mark_created( $user_id ) {
        update_user_meta( $user_id, self::META, self::ANONYMOUS );
    }

    /**
     * Brings a person's account up to date when they log in: converts it if the plugin created it before 1.4 and it's
     * still at subscriber level, and gives a converted account its anonymized username.
     *
     * @param WP_User $user                  The account the login found or created.
     * @param string  $person_id             From the ID token.
     * @param string  $anonymized_person_uid See BCC_Login_Client::anonymize_person_uid(), '' if there's none.
     * @return WP_User The account, renamed or not.
     */
    static function on_login( $user, $person_id, $anonymized_person_uid ) {
        $person_id = (string) $person_id;
        $anonymized_person_uid = (string) $anonymized_person_uid;

        if ( self::ANONYMOUS !== (string) get_user_meta( $user->ID, self::META, true ) ) {
            // Created by the plugin before 1.4, and not converted yet: only if it's this person's (their person ID
            // is its username).
            if ( '' === $person_id || $user->user_login !== $person_id || ! self::is_legacy_account( $user ) ) {
                return $user;
            }
            if ( ! self::convert( $user ) ) {
                return $user;
            }
            $user = get_user_by( 'id', $user->ID ) ?: $user;
        }

        // A converted account still has the person ID as username (see the class description), unless the person
        // got a role above subscriber since: then it's left as it is.
        if (
            '' !== $anonymized_person_uid
            && $user->user_login === $person_id
            && ! self::has_role_above_subscriber( $user->ID )
        ) {
            $user = self::rename( $user, $anonymized_person_uid );
        }

        return $user;
    }

    /**
     * The one-time conversion of the subscriber accounts the plugin created before 1.4 (WP-Cron, once per
     * installation: a network shares its users). Goes through the accounts in order and remembers how far it got,
     * for up to 20 seconds per run, and schedules the next run until it's done.
     */
    static function convert_accounts() {
        global $wpdb;

        if ( get_site_option( self::CONVERTED_OPTION ) ) {
            return;
        }

        $started = time();
        $up_to = (int) get_site_option( self::PROGRESS_OPTION, 0 );

        do {
            $ids = $wpdb->get_col( $wpdb->prepare(
                "SELECT ID FROM {$wpdb->users} WHERE ID > %d AND user_login REGEXP '^[0-9]+$' ORDER BY ID LIMIT 100",
                $up_to
            ) );

            if ( $wpdb->last_error ) {
                wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::CONVERSION_HOOK );
                return;
            }

            foreach ( $ids as $id ) {
                $user = get_user_by( 'id', (int) $id );

                if (
                    $user
                    && self::ANONYMOUS !== (string) get_user_meta( $user->ID, self::META, true )
                    && self::is_legacy_account( $user )
                    && ! self::convert( $user )
                ) {
                    // Tried again in an hour, from this account.
                    update_site_option( self::PROGRESS_OPTION, $up_to );
                    wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::CONVERSION_HOOK );
                    return;
                }

                $up_to = (int) $id;
            }

            update_site_option( self::PROGRESS_OPTION, $up_to );

            if ( count( $ids ) < 100 ) {
                update_site_option( self::CONVERTED_OPTION, time() );
                delete_site_option( self::PROGRESS_OPTION );
                return;
            }
        } while ( time() - $started < 20 );

        wp_schedule_single_event( time(), self::CONVERSION_HOOK );
    }

    /**
     * Whether the plugin created the account before 1.4 and it's still at subscriber level (see the class
     * description).
     *
     * @param WP_User $user
     * @return bool
     */
    static function is_legacy_account( $user ) {
        $login = (string) $user->user_login;

        if ( 1 !== preg_match( '/^[0-9]+$/', $login ) ) {
            return false;
        }

        foreach ( BCC_Login_Users::get_logins() as $info ) {
            if ( $info['login'] === $login ) {
                return false;
            }
        }

        $nickname = (string) get_user_meta( $user->ID, 'nickname', true );
        if ( '' === $nickname || $nickname === $login ) {
            return false;
        }

        return ! self::has_role_above_subscriber( $user->ID );
    }

    /**
     * Whether the user has a role above subscriber on any site of the network, or is a network administrator.
     *
     * @param int $user_id
     * @return bool
     */
    static function has_role_above_subscriber( $user_id ) {
        return is_super_admin( $user_id ) || count( array_diff( self::roles_everywhere( $user_id ), self::BASIC_ROLES ) ) > 0;
    }

    /**
     * Converts a subscriber account the plugin created before 1.4: removes its email and first and last name, and
     * shows its username as its name.
     *
     * Written to the database directly rather than with wp_update_user(), which would email the old address that
     * it changed.
     *
     * @param WP_User $user
     * @return bool Whether it was converted.
     */
    private static function convert( $user ) {
        global $wpdb;

        $fields = array(
            'user_email'   => '',
            'display_name' => $user->user_login,
        );

        if ( false === $wpdb->update( $wpdb->users, $fields, array( 'ID' => $user->ID ) ) ) {
            return false;
        }

        update_user_meta( $user->ID, 'first_name', '' );
        update_user_meta( $user->ID, 'last_name', '' );
        update_user_meta( $user->ID, 'nickname', $user->user_login );

        // Last, so an account that's only partly converted is converted again.
        update_user_meta( $user->ID, self::META, self::ANONYMOUS );
        clean_user_cache( $user );

        return true;
    }

    /**
     * Gives an account another username, and the URL slug that goes with it. A display name and nickname that are
     * still the old username follow it.
     *
     * Written to the database directly: WordPress doesn't change usernames.
     *
     * @param WP_User $user
     * @param string  $username
     * @return WP_User The renamed account, or the same if it couldn't be renamed.
     */
    private static function rename( $user, $username ) {
        global $wpdb;

        $other = username_exists( $username );
        if ( $other && (int) $other !== (int) $user->ID ) {
            error_log( 'BCC Login: Could not rename an account, another one has the username it should have.' );
            return $user;
        }

        $fields = array(
            'user_login'    => $username,
            'user_nicename' => self::unique_nicename( $username, $user->ID ),
        );
        if ( $user->display_name === $user->user_login ) {
            $fields['display_name'] = $username;
        }

        if ( false === $wpdb->update( $wpdb->users, $fields, array( 'ID' => $user->ID ) ) ) {
            return $user;
        }

        if ( (string) get_user_meta( $user->ID, 'nickname', true ) === $user->user_login ) {
            update_user_meta( $user->ID, 'nickname', $username );
        }

        // Clears the caches under the old username, email and slug, as well as the user's.
        clean_user_cache( $user );

        return get_user_by( 'id', $user->ID ) ?: $user;
    }

    /**
     * A URL slug for the username that no other account has, as WordPress makes them (e.g. 'abc-2').
     */
    private static function unique_nicename( $username, $user_id ) {
        global $wpdb;

        $base = sanitize_title( mb_substr( $username, 0, 50 ) );
        $nicename = $base;

        for ( $suffix = 2; $wpdb->get_var( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->users} WHERE user_nicename = %s AND ID != %d LIMIT 1",
            $nicename,
            $user_id
        ) ); $suffix++ ) {
            $nicename = mb_substr( $base, 0, 49 - strlen( (string) $suffix ) ) . '-' . $suffix;
        }

        return $nicename;
    }

    /**
     * The user's roles on every site of the network (on a single site, its roles there), from the capabilities
     * user meta of each site.
     *
     * @param int $user_id
     * @return string[]
     */
    private static function roles_everywhere( $user_id ) {
        global $wpdb;

        $pattern = '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(?:\d+_)?capabilities$/';
        $roles = array();

        foreach ( (array) get_user_meta( $user_id ) as $key => $values ) {
            if ( 1 !== preg_match( $pattern, (string) $key ) ) {
                continue;
            }

            foreach ( (array) $values as $value ) {
                $capabilities = maybe_unserialize( $value );
                if ( is_array( $capabilities ) ) {
                    foreach ( $capabilities as $role => $granted ) {
                        if ( $granted ) {
                            $roles[] = (string) $role;
                        }
                    }
                }
            }
        }

        return array_values( array_unique( $roles ) );
    }
}
