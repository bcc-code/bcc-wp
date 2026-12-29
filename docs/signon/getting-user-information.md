# Getting user information

By default, the BCC Login plugin does not create new users in wordpress when a user logs in using OpenID Connect.

However, it is still possible to access the OIDC `identity token` and `access token` which can be used for personalizing the website, or making user specific calls to backend APIs. These tokens can be accessed by making an AJAX request to the following endpoints:

* *OIDC Identity Token*: https://[your domain]/?bcc-login=id-token
* *OAuth Access Token*: https://[your domain]/?bcc-login=access-token
* *Claims of the identity token, as JSON*: https://[your domain]/?bcc-login=user-profile

These endpoints are used by the BCC Widgets (such as topbar) to create a personalized experience. They only return the tokens to a browser that is logged in to WordPress, and return an empty response otherwise.

The widgets request the access token at an address with a key for that token (`&v=…`), and only there may the member's browser keep the answer, for up to an hour. Logging out on the site clears the browser's cache of the site, and with it the token. After a logout that starts at login.bcc.no, that happens when the browser next opens a page of the site (not wp-admin) or starts a login. When WordPress ends the session of another browser ("Log out everywhere else", or a new password), that browser's cache is only cleared when it starts a login. Until then the token can stay in it, for up to an hour. On a network whose sites share a login between different hosts, the answer is never kept, as logging out on one host can't clear the cache of another. Without the key the answer is never kept. For a visitor without a session the widgets don't request a token at all.

The page itself therefore says whether the visitor is signed in. A cache of pages, or of parts of them (such as a theme that stores its header or the output of a shortcode), must skip visitors who are logged in to WordPress. Otherwise a member can get a visitor's copy, and the widgets on it treat them as signed out.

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

## How the tokens are stored

The tokens are only stored encrypted, with a key that comes from the visitor's WordPress login cookie. The database (and its backups) therefore never holds a token that can be read, and the tokens of a session can't be read anymore once its login cookie is gone.

Earlier versions stored the tokens in plain text, as the transients `oidc_access_token_<id>` and `oidc_id_token_<id>` named after the `oidc_token_id` cookie. Reading them that way, e.g. `get_transient( 'oidc_id_token_' . $_COOKIE['oidc_token_id'] )`, still works on pages the theme renders, for a visitor who is logged in, but is deprecated and will be removed: use the functions above instead.
