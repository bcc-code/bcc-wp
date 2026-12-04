# Getting user information

BCC Login doesn't create a WordPress user per person by default. To personalize a site, read the logged-in visitor's details from BCC Login instead.

## In PHP (themes and plugins)

```php
if ( function_exists( 'bcc_login' ) ) {
    $client = bcc_login()->get_client();

    $claims = $client->get_current_id_token_claims(); // e.g. $claims['given_name']
}
```

| You need | Call | Shortcode |
|---|---|---|
| Name, email and other claims | `get_current_id_token_claims()` | |
| ID token / access token | `get_current_id_token()` / `get_current_access_token()` | |
| Something to store per person | `get_current_user_anonymized_person_uid()` | `[bcc_anonymized_person_uid]` |
| The real person UID | `get_current_user_person_uid()` | `[bcc_person_uid]` |

- **Logged out, or no valid session:** they return `''`, an empty array, or `false` for the real person UID.
- **Where they work:** in any request from the visitor's browser, including `admin-ajax.php` and the REST API (with its nonce). They don't work in WP-Cron or WP-CLI.

## From JavaScript

Fetch these from the same site, as the BCC widgets do:

| URL | Returns |
|---|---|
| `/?bcc-login=id-token` | The ID token |
| `/?bcc-login=access-token` | The access token |
| `/?bcc-login=user-profile` | The ID token's claims, as JSON |

When the visitor isn't logged in, they return an empty response (`{}` for `user-profile`).

## Storing something per person

To remember something per person, such as bookmarks, articles read or a cache key, store the **anonymized person UID**, never the real person UID or email:

```php
$person = bcc_login()->get_client()->get_current_user_anonymized_person_uid();

if ( $person !== '' ) {
    $bookmarked_by = get_post_meta( $post_id, 'bookmarked_by', true ) ?: array();

    if ( ! in_array( $person, $bookmarked_by, true ) ) {
        $bookmarked_by[] = $person;
        update_post_meta( $post_id, 'bookmarked_by', $bookmarked_by );
    }
}
```

- **What it is:** 32 hex characters, the same for a person on every visit and every site of the installation.
- **It can't be traced back** to the person without the installation's key.
- **Converting what you stored before:** real person UIDs stored earlier can be converted with `bcc_login()->get_client()->anonymize_person_uid( $person_uid )`.

> **Never delete the key.** It's the option `bcc_login_anonymization_key` (a network option on a multisite). If it changes, nothing stored under anonymized UIDs matches its person anymore. It's kept when BCC Login is uninstalled, and must stay with the database when it's moved, copied or restored.

## How BCC Login stores personal data

- **Tokens:** encrypted with a key from the visitor's login cookie. They can't be read without that browser.
- **Group memberships:** cached for a day per person, encrypted with a key derived from the person's UID.
- **Accounts:** the accounts "Create missing users" makes hold no name or email. See [Accounts BCC Login creates](configuration.md#accounts-bcc-login-creates).

The old way of reading tokens, `get_transient( 'oidc_id_token_' . $_COOKIE['oidc_token_id'] )`, still works on theme pages for now. It's deprecated: use the functions above.
