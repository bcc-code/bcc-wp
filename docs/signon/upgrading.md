# Upgrading BCC Login

What changes for sites, themes and plugins with BCC Login 1.3 and 1.4. Together they stop storing personal data in plain text:

- **1.3, tokens:** the visitor's access and ID tokens are stored encrypted, with a key that only their browser's WordPress login cookie provides.
- **1.4, group memberships:** cached per person, encrypted with a key derived from the person's UID.
- **1.4, accounts:** the accounts BCC Login creates per person hold no names or email, and those it created before are converted.
- **1.4, per-person data on sites:** there's a new **anonymized person UID** for anything a site stores per person (see [Storing something per person](getting-user-information.md#storing-something-per-person)).

Most sites need no changes. Read on if you're a site owner, or if your theme or plugin reads the tokens, the old `oidc_*` transients or cookie, or the cached group memberships.

## What site owners will notice

### 1.3

- **Everyone logs in once more after the update.** Logins from before 1.3 have no encrypted tokens, so the next page sends the visitor through login.bcc.no. Anyone still logged in there goes through without seeing a login page. A form submitted on a page at that moment is lost.
  - **The same happens** when the client ID or scope changes, when WordPress's `AUTH_KEY` or `AUTH_SALT` change, and when going back to 1.2.
- **A login can end with "The login could not be completed. Please try again later."** This means the tokens couldn't be stored: a token was missing, the ID token had already expired (check that the server clock is right), or storing failed. Before 1.3 these cases sent visitors in a loop through login.bcc.no.
- **On a multisite network,** expired encrypted entries are removed by WordPress's daily cron of the main site only, so make sure WP-Cron runs there.

### 1.4

- **Never delete the `bcc_login_anonymization_key` option** (a network option on a multisite). Everything sites store under anonymized person UIDs depends on it, and a new key can't recognize anyone. It's kept when the plugin is uninstalled, and has to stay with the database when it's moved, copied or restored.
  - **Separate installations get separate keys:** a staging site installed separately (rather than copied from production) has its own key, so its anonymized UIDs differ.

## Breaking changes for themes and plugins

### 1.3: The `oidc_token_id` cookie and the `oidc_*` transients are gone

- **What's no longer stored:** the plugin no longer sets the `oidc_token_id` cookie, and no longer stores the transients `oidc_access_token_*`, `oidc_id_token_*`, `oidc_state_*` and `oidc_token_id_*`. Their old rows are deleted.
- **What still works, for now:** reads like `get_transient( 'oidc_id_token_' . $_COOKIE['oidc_token_id'] )` (and the same for `oidc_access_token_`). This is deprecated and will be removed, and it only works:
  - for a logged-in visitor, in requests that go through the theme (pages, and the REST API with a valid nonce);
  - in code that runs after `init` at priority 1.
- **What stops working:**
  - the same reads in `admin-ajax.php`, wp-admin, WP-Cron, WP-CLI, or scripts that load `wp-load.php` themselves (like the old BCC Signon plugin's `access-token.php`);
  - reads that run earlier than `init` at priority 1, including a plugin's own `init` callback at priority 1 that's registered before BCC Login's;
  - reads of `oidc_state_*` or `oidc_token_id_*`;
  - direct database or object-cache reads, and anything that writes these transients.
- **The cookie is no longer unique per visitor:** every logged-in visitor's `$_COOKIE['oidc_token_id']` is now the same value, `current`. Code that used it as a per-visitor key (e.g. for a cache) would mix visitors up.
- **Use instead** `bcc_login()->get_client()->get_current_access_token()`, `get_current_id_token()` or `get_current_id_token_claims()`, see [Getting user information](getting-user-information.md). They work wherever the visitor's login cookie is sent, including `admin-ajax.php`.

### 1.3: Tokens only exist during the visitor's own request

They can't be read from WP-Cron, WP-CLI, background jobs, webhooks or requests authenticated with an Application Password. Code that used a visitor's token later, on their behalf, can no longer do that.

### 1.3: The token endpoints answer empty instead of redirecting

When the visitor's login has no valid session:
- `?bcc-login=id-token` and `?bcc-login=access-token` now answer with an empty body;
- `?bcc-login=user-profile` answers with `{}`.

Before, they redirected to the login. Widgets and scripts should treat an empty answer as "not logged in".

### 1.3: Plugins that replace the WordPress session after login

The tokens belong to the WordPress session they were stored with. A plugin that gives the visitor a new session after logging in loses them, and the next page sends the visitor through the login again. For example:
- **Two-factor plugins** that end the session on `wp_login` and start a new one after the second factor: the visitor would loop between login.bcc.no and the second factor.
- **User Switching:** the next front-end page logs you back in as yourself.

**Network logins reuse the session:** when the same person logs in on another site of a network (with another client), they keep their existing WordPress session. A plugin that ends the current session on `wp_login` therefore ends it for the other sites too.

### 1.3: Back-channel logout

- **It can now answer 400:** `?bcc-login=logout` answers 400 when it couldn't end the sessions, or can't handle the request. That includes a logout token without a `sid`, and a request without a logout token or state. Before, it always answered 200.
- **It ends sessions network-wide:** on a multisite network, it ends the person's sessions on every site and with every client, not only on the site that received it.

### 1.4: Group memberships are no longer cached in plain text

- **The old transients are gone:** the `coreapi_user_groups_<person uid>` transients no longer exist (their rows are deleted). Code that read or deleted them doesn't find them anymore.
- **Where they're cached now:** per person, for a day, encrypted with a key derived from their person UID and stored under a hash of it. All of the person's sessions share it, and on a network so do the sites with the same site groups.
- **How often they're fetched from Core API:** at most once a day per person, as before.
- **Person updates:** a person-update event makes the next request of that person fetch them again.
- **`BCC_Coreapi_Client::get_groups_for_user()` no longer caches:** every call asks Core API. The role shortcodes (`[bcc_my_roles]`, `[bcc_get_all_my_roles]`, `[has_bcc_role_with_full_content_access]`) and the visibility rules use the cache and are unchanged.

### 1.4: Person accounts no longer hold names or email

This is about the accounts BCC Login creates per person ("Create missing users"), not the shared member and subscriber accounts.

- **New accounts:** the username is the person's anonymized person UID, and they have no email, first name, last name or nickname. WordPress shows the username as their name.
- **Accounts with a role above subscriber** (on any site of a network, or a network administrator) get the plain person ID as username instead, at the person's next login, so they can be linked to the person if that's ever needed. They keep their display name and nickname (e.g. for bylines), and keep the person ID if their role is lowered later.
- **Accounts created before 1.4 are converted once,** shortly after the update:
  - **Removed right away:** the email, first name and last name.
  - **Accounts at subscriber level:** they also show their username as their name.
  - **The username:** stays the person ID until the person's next login. It then becomes the anonymized person UID (or stays the person ID for roles above subscriber).
- **Which accounts are converted:** only the ones BCC Login created. Their username is a person ID (only digits) and their nickname differs from it, since BCC Login set it to the given name, while WordPress's own user screens, WP-CLI and hosting dashboards leave it as the username.
- **Which accounts are left as they are:**
  - administrators' accounts (on any site, and network administrators);
  - the shared member and subscriber accounts;
  - accounts created any other way.
- **Managed accounts are marked:** BCC Login marks the accounts it manages with the user meta `bcc_login_account` (`anonymous` or `person-id`), and only ever changes those.
- **Renaming logs out other browsers:** when an account's username changes, the person is logged out of their other browsers once, as the WordPress login cookie holds the username. The author URL (`/author/<username>`) changes with it.
- **Code that may be affected:** code showing these users' names (e.g. as comment authors), sending them email (e.g. comment notifications to post authors), requiring an email, or looking users up by their old username.
- **The person's name is still available** from `get_current_id_token_claims()` while they visit.

## New in 1.4: storing something per person

The real person UID (`[bcc_person_uid]`, `get_current_user_person_uid()`) is unchanged.

**Anything a site stores per person** should use the anonymized person UID instead: `get_current_user_anonymized_person_uid()` or `[bcc_anonymized_person_uid]`. Examples are bookmarks, read receipts and per-person cache keys.

**Real person UIDs a site stored before** can be converted with `anonymize_person_uid()`. See [Storing something per person](getting-user-information.md#storing-something-per-person).

## Checklist for theme and plugin developers

Search your code for:

```bash
grep -rnE "oidc_token_id|oidc_id_token|oidc_access_token|oidc_state_|coreapi_user_groups_|bcc_person_uid|get_groups_for_user|bcc-login=(id-token|access-token|user-profile)" .
```

- **`oidc_*` and `oidc_token_id` reads:** switch to the client API (1.3).
- **`coreapi_user_groups_` and `get_groups_for_user`:** see the group memberships change (1.4).
- **`bcc_person_uid` used to store something per person:** switch to the anonymized person UID (1.4).
- **Token endpoints:** make sure scripts handle an empty answer (1.3).
