# Upgrading BCC Login

BCC Login 1.3 and 1.4 stop storing personal data in plain text. Most sites need no changes.

## What to do

**Site owners**
- **Expect everyone to log in once more after updating to 1.3.** It's usually silent through login.bcc.no.
- **Keep WP-Cron running.** It runs a one-time cleanup after the update, and on a multisite, the main site's cron removes expired data.
- **Never delete the `bcc_login_anonymization_key` option** (1.4). Everything stored per person depends on it.

**Theme and plugin developers:** search your code:

```bash
grep -rnE "oidc_token_id|oidc_id_token|oidc_access_token|oidc_state_|coreapi_user_groups_|get_groups_for_user|bcc_person_uid|bcc-login=(id-token|access-token|user-profile)" .
```

| If you find | Do this |
|---|---|
| `oidc_token_id`, `oidc_*_token`, `oidc_state_` | Use the [PHP functions](getting-user-information.md#in-php-themes-and-plugins) instead |
| `bcc_person_uid` used to store something | Store the [anonymized person UID](getting-user-information.md#storing-something-per-person) instead, and convert what's stored |
| `coreapi_user_groups_`, `get_groups_for_user` | Use the role shortcodes, or call it once per request: it no longer caches |
| `bcc-login=id-token` and the other endpoints | Treat an empty response as "not logged in" |

## Changes in 1.4

- **New: anonymized person UID** for storing anything per person. See [Storing something per person](getting-user-information.md#storing-something-per-person).
- **Accounts from "Create missing users" no longer hold names or email.** Older ones that are still subscribers are converted once; accounts with a higher role keep their email and names. See [Accounts BCC Login creates](configuration.md#accounts-bcc-login-creates).
  - **A converted account's username changes at the person's next login,** which logs them out of their other browsers once.
  - **Code affected:** anything that emails these subscribers, shows their names, or finds them by their old username.
- **Group memberships** are cached per person, encrypted. The `coreapi_user_groups_*` transients are gone, and `BCC_Coreapi_Client::get_groups_for_user()` no longer caches.

## Changes in 1.3

- **Tokens are stored encrypted,** and only exist during the visitor's own requests. They can't be read from WP-Cron, WP-CLI or background jobs.
- **The `oidc_token_id` cookie and the `oidc_*` transients are gone.**
  - **Old reads still work for now,** on theme pages for logged-in visitors, after `init` at priority 1. They don't work in `admin-ajax.php`, wp-admin or cron.
  - **The cookie is the same for everyone** (`current`), so don't use it as a per-visitor key.
- **The token endpoints return an empty response** instead of redirecting when the visitor has no valid session.
- **Plugins that replace the WordPress session after login break the login,** e.g. two-factor plugins (a login loop) and User Switching (switches back to yourself).
- **The back-channel logout (`?bcc-login=logout`) can answer 400** when it can't end the sessions. On a multisite network, it ends the person's sessions on every site.
- **A login that can't store its tokens ends with "The login could not be completed."** Check the server clock if it happens. Before, it looped.
