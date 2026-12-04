# Advanced configuration

## OpenId Connect Configuration

*OpenID Connect* (OIDC) is the protocol used for handling authentication. These settings are configured using environment variables or constants in *wp-config.php*:

| Setting                    | Description                                         |
| -------------------------- |---------------------------------------------------- |
| OIDC_CLIENT_ID             | (Required) OIDC ClientID obtained from IT support   |
| OIDC_CLIENT_SECRET         | (Required) OIDC Client Secret obtained from IT support |
| OIDC_CREATE_USERS          | (Optional) Default: `false` - used to create corropsonding users automatically in WP when users log in (**Strongly discouraged**)       |
| OIDC_AUTHORITY             | (Optional) Default: `https://login.bcc.no`       |
| OIDC_ENDPOINT_TOKEN_URL    | (Optional) Default: `https://login.bcc.no/oauth/token`  |
| OIDC_ENDPOINT_USERINFO_URL | (Optional) Default: `https://login.bcc.no/userinfo`  |
| OIDC_ENDPOINT_LOGOUT_URL | (Optional)  |
| OIDC_REDIRECT_URL | (Optional) Default: `oidc-authorize` - can be overridden if site is not running on domain root e.g. `my-site/oidc-authorize` |
| OIDC_SCOPE                 | (Optional) Default: `email openid profile church`  |
| OIDC_DEFAULT_VISIBILITY            | (Optional) Alternative to configuring via UI - see below  |
| BCC_WP_FEED_KEY            | (Optional) Alternative to configuring via UI - see below  |
| BCC_WP_MEMBER_ORGANIZATION_NAME            | (Optional) Alternative to configuring via UI - see below  |
| BCC_TOPBAR                 | (Optional) Alternative to configuring via UI: `0` (none), `1` or `v1` (BCC topbar), `2` or `v2` (BCC topbar v2) - see below. Any other value is left out, and the settings page says so. |
| BCC_TOPBAR_V2_MENU, BCC_TOPBAR_V2_DRAWER_MENU, BCC_TOPBAR_V2_HIDE_SIGN_IN, BCC_TOPBAR_V2_HIDE_SITE_SEARCH | (Optional) Alternative to configuring via UI - see below |

It is strongly discouraged to enable the *OIDC_CREATE_USERS* setting. This function will create users in Wordpress every time a new user logs in. Enabling this function can both result in poorer performance (due to less effective caching) and also result in GDPR infringement (storing personal data without a legitimate reason).

### Accounts BCC Login creates

With *OIDC_CREATE_USERS* on, each person gets an account at their first login (since 1.4):

| Account | Username | Email and name |
|---|---|---|
| Subscriber | Anonymized person UID | None. WordPress shows the username as the name. |
| Role above subscriber (on any site, or network admin) | Person ID, so it can be linked to the person | No email or first/last name. The display name is kept, e.g. for bylines. |

- **When the username changes:** at the person's next login after their role changes. An account that has had the person ID keeps it.
- **Where the name comes from:** use `get_current_id_token_claims()` while the person visits.
- **Accounts created before 1.4** are converted once after the update: email and names are removed, and the username changes at the person's next login.
  - **Only BCC Login's own accounts:** username is a person ID (only digits), and the nickname differs from the username.
  - **Never touched:** administrators' accounts, the shared member and subscriber accounts, and accounts created any other way (e.g. by hand or by the hosting provider).
- **Managed accounts are marked** with the user meta `bcc_login_account`.

## Default Content Access

This setting controls the default visability of new pages and posts.

1. **Public** - visible to all users, without logging in
2. **Logged In** - only visible to logged in users
3. **Members** - only visible to members of the specified *Member Organization* (see below)
4. **Not Logged In** - only visible to users who are not logged in

## Feed Key

If the feed key has been filled out (with a random GUID), the RSS feed will be available at this URL. Please share this URL with BCC IT
by contacting [support](it@bcc.no?subject=Support%Developer%BCC).

## Topbar

Which bar the plugin adds to the top of every page. The value in brackets is the one `BCC_TOPBAR` takes:

- **None** (`0`)
- **BCC topbar** (`1`, the default) - the bar with the tools, the BCC search and the profile. It shows to signed-in users only.
- **BCC topbar v2** (`2`) - the new bar, with the site's own menu and the page's languages (WPML or Polylang) around the tools, the BCC search and the profile. It shows to every visitor: signed-in members also get the BCC search, their tools and their profile, and other visitors a search of this site and a sign-in button.

With **BCC topbar v2** chosen, four more settings appear:

- **Menu** - the menu in the bar, picked from the site's menus. Until you pick one, the site's main menu is chosen: a theme location called `primary`, `main`, `header` or `menu-1` (and a few like them), or else a menu called or slugged `main-menu`, `main`, `hovedmeny` or `primary`, or else the first theme location with a menu, or else the site's only menu. **No menu in the bar** leaves the bar without one, for a site with a drawer only.
- **Drawer** (optional) - menus behind a menu button at every width, separated by commas and shown in that order, by slug or name. The help under the field lists the site's menus and the theme's locations. The menu above then holds a few shortcuts for the bar; on a phone the drawer takes its place. For example: menu *Under meny*, drawer `venstre-meny,hoyre-meny`.
- **Sign-in** - hides the sign-in button, for a site with a sign-in link of its own.
- **Search** - hides the search for visitors who aren't signed in, which otherwise goes to the site's own search page.

`BCC_TOPBAR_V2_MENU` takes the menu as a slug, a name, an id or a theme location, or several separated by commas. Empty, it is the site's main menu, as above. A setting given in wp-config.php or the environment wins over the settings page, which shows the stored value with a note, so saving the page doesn't copy it into the settings. The topbar's constants also count when they are `false` or `0`.

The bar shows the site's logo, from Appearance → Customize → Site Identity (in a block theme, the Site Logo block), and it goes to the site's front page in the page's language. The bar is dark green, so the site's logo should be a light (white) version. A logo in one dark colour can also be drawn white in the bar only, with the theme's CSS: `bcc-topbar-v2 { --bcc-topbar-v2-logo-filter: brightness(0) invert(1); }`. Without a logo, the bar shows the BCC logo, which goes to bcc.no. A theme can give the bar another logo than its own with the filter `bcc_topbar_v2_logo`, which gets `url`, `href` and `alt` (an empty `url` keeps the BCC logo), or, with the `[bcc-topbar-v2]` shortcode, with `logo="…"` (an address, a path on the site or a media library id; `logo=""` for the BCC logo) and `logo-href="…"` for another link than the front page. The Customizer's preview doesn't show the bar, so check the logo on the site itself.

The new bar is 64 pixels high (56 on a phone), where the BCC topbar is 48. A theme can use the CSS variable `--bcc-topbar-height`, which follows the bar on the page, and the body class `bcc-widget-topbar-v2`, which the plugin adds when this setting adds the bar. A theme that adds the bar itself with the `[bcc-topbar-v2]` shortcode in its header gets no class there (the `<body>` tag comes first); it knows it has the bar. With **BCC topbar v2** chosen, the shortcode adds nothing.

## Notification Email Branding

Under *Notifications*, this sets the branding of the emails the site sends through BCC Notifications: the colours, and the logo, organisation name, address and contact email in the footer. Enter the config name of your organisation's branding, for example `bcc-forbundet`, and ask the Notifications team which one to use. A config of an organisation your site may not send for makes sending fail. If the field is empty, BCC Notifications picks the branding.

## Member Organization
 
If you want to identify the users which log in to your website by church, e.g. for displaying specific
content or give access to some pages just to members from your local church, find the church name in the list below and
type it in the text field on the BCC Login Settings page. If the church you’re coming from is not in the list you can
contact [support](mailto:it@bcc.no?subject=Support%Developer%BCC).

* Argentina 
  * Paso Flores
  * Villa Regina 
* Australia 
  * Melbourne
  * Sydney 
* Austria 
  * Graz 
  * Mittewald 
  * Raumberg 
  * Wien 
* Brasil 
  * Novo Sarandi 
  * Para 
* Cameroon 
  * Bafoussam
  * Douala
  * Yaoundé 
* Canada 
  * Ottawa 
  * Toronto 
  * Vancouver
  * Winnipeg 
* Chile 
  * Curico 
  * Valdivia 
* China
  * Shanghai 
  * Shenzhen 
  * Singapore 
* Congo
  * Congo 
* Denmark
  * Holstebro
  * København 
* England
  * Didcot
  * Huntworth 
* Finland
  * Kyrkslätt 
  * Lahti 
* France 
  * Nancy 
  * Paris 
  * Steinseltz 
* Germany 
  * Dürrmenz
  * Exter 
  * Fulda 
  * Hamburg
  * Hessenhöfe 
  * Lilienhof 
  * Linnenbach 
  * Maubach 
  * Waldhausen
  * Waltrop 
* Hong Kong 
  * Hong Kong 
* Hungary 
  * Vácduka 
* India 
  * Alwaye 
  * Bangalore 
  * Coimbatore
  * Goa 
  * Langtore
  * Mumbai 
  * Pune 
  * Trivandrum 
* Italy 
  * Catania 
  * Sardinia 
* Kenya 
  * Kisii 
  * Kisumu 
  * Nyakweri
  * Rodi
  * Kopany 
* Mexico 
  * Leon 
* Netherlands 
  * Flevoland
  * Groningen
  * Rotterdam 
  * Schermer 
  * Terwolde
  * Twente 
  * Utrecht
  * Zeeland-Belgie 
* New Zealand
  * New Zealand 
* Norway 
  * A-lag Brunstad
  * Bergen
  * Brunstad 
  * Drammen 
  * Eiker
  * Grenland
  * Hallingdal
  * Hamar
  * Harstad 
  * Horten
  * Hønefoss
  * Molde 
  * Måløy 
  * Oslo/Follo
  * Sandefjord
  * Stavanger
  * Stord
  * Sørlandet
  * Tønsberg 
  * Valdres
  * Østfold 
* Peru
  * Ilo 
* Poland
  * Malinka
  * Wroclaw 
* Romania
  * Adjud 
  * Brasov
  * Bucharest
  * Caragiale 
  * Crasna 
  * Giurgiu 
* Russia
  * Central Russia 
  * St. Petersburg 
* South Africa
  * Pretoria 
  * Vanderbijlpark 
* Spain
  * Mallorca 
* Sri Lanka
  * Colombo 
* Switzerland
  * Schweiz 
* Turkey
  * Istanbul
* Ukraine
  * Beljaevka
  * Ozornoe 
  * Ternopol
  * Zakarpattia
* United Arab Emirates
  * Dubai 
* USA 
  * Connecticut 
  * Delaware 
  * Detroit
  * Missoula
  * Missouri
  * Salem
  * Seattle
  * Syracuse 
  * Urbana 
* (no country) 
  * A-lag MOBILT
