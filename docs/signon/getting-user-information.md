# Getting user information

By default, the BCC Login plugin does not create new users in wordpress when a user logs in using OpenID Connect.

However, it is still possible to access the OIDC `identity token` and `access token` which can be used for personalizing the website, or making user specific calls to backend APIs. These tokens can be accessed by making an AJAX request to the following endpoints:

* *OIDC Identity Token*: https://[your domain]/?bcc-login=id-token
* *OAuth Access Token*: https://[your domain]/?bcc-login=access-token
* *Claims of the identity token, as JSON*: https://[your domain]/?bcc-login=user-profile

These endpoints are used by the BCC Widgets (such as topbar) to create a personalized experience. They only return the tokens to a browser that is logged in to WordPress, and return an empty response otherwise.

To view the contents of these tokens a tool such as  [jwt.io](https://jwt.io) can be used.

## In PHP (themes and plugins)

```php
if ( function_exists( 'bcc_login' ) ) {
    $client = bcc_login()->get_client();

    $claims       = $client->get_current_id_token_claims(); // e.g. $claims['given_name'], or an empty array
    $id_token     = $client->get_current_id_token();        // '' if the visitor has no session
    $access_token = $client->get_current_access_token();    // '' if the visitor has no session
}
```

## Storing something per person

To store something per person, e.g. bookmarks or which articles they read, store their **anonymized person UID** rather than their real person UID:

```php
$client = bcc_login()->get_client();

$anonymized_uid = $client->get_current_user_anonymized_person_uid(); // '' if the visitor has no session
$anonymized_uid = do_shortcode( '[bcc_anonymized_person_uid]' );     // the same, as a shortcode

// To convert real person UIDs that were stored before:
$anonymized_uid = $client->anonymize_person_uid( $person_uid );
```

It's an HMAC of the person UID with a random key that's generated once per installation (a network shares one) and stored in the database (the network option `bcc_login_anonymization_key`). It's the same for a person on every site of the installation, but can't be traced back to them without that key.

The key must never change, or nothing stored under the anonymized UIDs matches its person anymore. Unlike WordPress's salts it's not meant to be rotated. It's kept when BCC Login is uninstalled, and must be kept when the database is moved, copied or restored (which it is, as long as that option is).

## How the tokens are stored

The tokens are only stored encrypted, with a key that comes from the visitor's WordPress login cookie. The database (and its backups) therefore never holds a token that can be read, and the tokens of a session can't be read anymore once its login cookie is gone.

The visitor's group memberships are cached for a day per person, encrypted with a key derived from their person UID and stored under a hash of it. All their sessions share the cache, but the database doesn't say whose it is or what it holds unless one already has that person's real UID.

Earlier versions stored the tokens in plain text, as the transients `oidc_access_token_<id>` and `oidc_id_token_<id>` named after the `oidc_token_id` cookie. Reading them that way, e.g. `get_transient( 'oidc_id_token_' . $_COOKIE['oidc_token_id'] )`, still works on pages the theme renders, for a visitor who is logged in, but is deprecated and will be removed: use the functions above instead.
