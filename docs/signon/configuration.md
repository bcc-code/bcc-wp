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

It is strongly discouraged to enable the *OIDC_CREATE_USERS* setting. This function will create users in Wordpress every time a new user logs in. Enabling this function can both result in poorer performance (due to less effective caching) and also result in GDPR infringement (storing personal data without a legitimate reason).

Since BCC Login 1.3 the accounts it creates hold nothing that identifies the person: the username is their [anonymized person UID](getting-user-information.md#storing-something-per-person), and they have no email or name (WordPress shows the username as their name). Accounts created by earlier versions (with the person ID as username, and the person's email and name) are still found and used, and are not changed.

## Default Content Access

This setting controls the default visability of new pages and posts.

1. **Public** - visible to all users, without logging in
2. **Logged In** - only visible to logged in users
3. **Members** - only visible to members of the specified *Member Organization* (see below)
4. **Not Logged In** - only visible to users who are not logged in

## Feed Key

If the feed key has been filled out (with a random GUID), the RSS feed will be available at this URL. Please share this URL with BCC IT
by contacting [support](it@bcc.no?subject=Support%Developer%BCC).

## Enable TopBar

This enables BCC’s new top bar widget, that you already see on this website.

If you enable this, you can delete the old top bar script tag (See the documentation of the old top bar)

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
