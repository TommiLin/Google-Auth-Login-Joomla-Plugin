# Google Auth by TommiLin

Google OAuth 2.0 / OpenID Connect sign-in and registration for Joomla **4.4, 5.x and 6.x**.

**Version 1.10.3** · PHP 8.1+ (or the newer version required by your Joomla installation) · GPL v2 or later · Author: Tomilin Serhii.

[Download the latest release](https://github.com/TommiLin/Google-Auth-Login-Joomla-Plugin/releases/latest) · [Installation guide](docs/INSTALL.txt)

![Login form with the Google button](images/login-form-standard.png)

## At a glance

Google Auth adds Google sign-in to Joomla and supported Community Builder, JReviews and template login forms. It can register new Joomla users, synchronize Community Builder profiles, request your site's privacy and terms consent, and redirect users after sign-in.

![Button styles: color schemes, types and shapes](images/button-styles.png)

The package contains two cooperating plugins. The system plugin handles the button, OAuth flow, consent and profile integration. The authentication bridge passes the verified identity to Joomla's normal login pipeline, where Joomla applies authorization and MFA. Both plugins must remain enabled.

## Install or upgrade

Install **Google-Auth-Login-Joomla-Package-1.10.3.zip** through **System → Install → Extensions**. Keep the existing plugin installed; back up the site and database first and test the upgrade on a staging site.

The package contains two plugins:

| Display name | Technical group / element | Purpose |
|---|---|---|
| Authentication - Google Auth by TommiLin | `system / googleauth` | Buttons, Google OAuth, consent, profile integration and messages. |
| Authentication - Google Auth Bridge | `authentication / googleauthbridge` | One-use server-side ticket for Joomla's standard login pipeline. |

The installer enables the bridge and preserves the existing system plugin's enabled state. Enable the system plugin manually on a new installation. Existing OAuth settings, identity links, consent records and welcome counters are preserved or migrated.

**Migration from 1.10.2:** install the complete package manually. The old single-plugin `updates.xml` feed is retained for legacy versions and does not advertise an automatic cross-type upgrade. Once the package is installed, future package updates use [package-updates.xml](package-updates.xml).

Clear Joomla, template and CDN caches after installation. Do not install only the system child ZIP: the authentication bridge is required.

### Google setup

Create a **Web application** OAuth client in [Google Cloud Console](https://console.cloud.google.com/). Configure the consent screen and use the scopes `openid email profile`. Set this exact authorized redirect URI, replacing the domain:

```text
https://your-site.com/index.php?option=com_ajax&plugin=googleauth&group=system&format=raw
```

Enter the Client ID and Client Secret in the main plugin's settings. The callback address has not changed from 1.10.2.

![Google Cloud OAuth client setup](images/google-cloud-oauth-client.png)

## Configure the plugin

### Button appearance

Choose Light, Dark or Neutral; a standard button with text or an icon; rectangular or pill corners; and icon alignment and height. **Match submit style** reuses the login form's button classes.

![Button appearance settings](images/admin-button-appearance.png)

### After sign-in

Choose the current page, profile, home page or a custom same-site URL separately for sign-in and registration. Community Builder's profile is used when CB is active; otherwise the Joomla profile is used.

![After sign-in settings](images/admin-after-signin.png)

### Site consent

Set privacy and user agreement links and version labels. Choose a blurred modal or a standalone page and adjust blur from 0 to 24 px. Changing a document version asks users to consent again. Google's permission prompt is configured separately.

![Consent document settings](images/admin-consent-documents.png)
![Google permission screen](images/google-consent-screen.png)
![Consent screen for a new user](images/consent-screen-new-user.png)
![Consent renewal after document changes](images/consent-screen-renewal.png)

### Welcome messages and timeouts

The detailed welcome is shown for the first three completed Google sign-ins by default. You can change the limit or show it on every sign-in; later sign-ins receive a short confirmation. Editable welcome text is shown for the configured frontend language, with other translations preserved.

OAuth state and pending consent each have a configurable lifetime from 1 to 120 minutes. The timer starts when the user clicks the Google button. Joomla's session timeout and Google's authorization-code lifetime apply independently.

### Administrator notifications

Optionally notify selected administrators when Google creates an account. Each recipient gets a separate Joomla message; mail problems do not block registration.

![Administrator notification settings](images/admin-notifications.png)

## Account linking

A verified Google email that matches an existing Joomla account is not enough to sign in automatically. The user must authenticate to that account, then choose **Link Google account** on their Joomla or Community Builder profile. This prevents email matching alone from attaching a Google identity.

If the link control is missing on a profile page, linking cannot currently be completed there. Check that both plugins are enabled and that any required MFA is complete. The sign-in error should not promise a control that is unavailable.

## Community Builder

When Community Builder is installed, a missing CB profile is created approved and confirmed. Existing profile data and approval states are kept. The Google avatar is imported only if the existing avatar is empty.

## Features and behavior

- Buttons for standard Joomla login forms, Community Builder, JReviews and supported template login forms; configurable theme, shape, icon and alignment.
- A fresh single-use OAuth `state` and PKCE verifier are created **when the button is clicked**, so an idle page does not expire a future login attempt. Up to ten concurrent attempts have separate return URLs.
- Configurable OAuth and consent lifetimes: **1–120 minutes**, default **10 / 15**. These do not extend the Joomla session or Google's authorization code lifetime.
- The site's consent can appear over the real page with a **0–24 px background blur**, or on a separate page. Google permission prompts are configured independently.
- Clicking the blurred background cancels consent and returns to the originating page. Clicks inside the dialog do not dismiss it. Cancel, the close button and Escape use the same token-checked server cancellation.
- In 1.10.3, actual background elements use `filter: blur()` instead of live `backdrop-filter` sampling. The modal stays sharp; the card's dotted focus outline is suppressed while keyboard focus remains visible on controls.
- Policy/terms version changes require renewed consent. A document change while a form is open requires another confirmation.
- Detailed welcome for the first **three** completed Google sign-ins by default, a configurable limit, or every sign-in; later sign-ins receive a short confirmation. MFA must finish before a welcome is counted.
- Only **two message editors** are visible, for Joomla's configured **site/frontend language**, independently of the administrator language. Other language values are preserved. Switching the site language displays that language's saved text or its default translation.
- Returning users authenticate by their saved Google `sub`. Matching email alone does not link an existing Joomla account. Sign in normally, complete MFA and use **Link Google account** in your own profile.
- Joomla registration settings and the configured new-user group are respected. `core.login.offline` is enforced while the site is offline; ordinary users do not receive a false successful-login welcome.
- Missing Community Builder profiles are created confirmed and approved. Existing names and moderation statuses are preserved. A Google photo fills only an empty/NULL avatar; an existing avatar is not replaced.
- Optional administrator notifications and separate login/registration redirects. Return/custom URLs must stay within the site.
- English, Russian and Ukrainian translations, including the restored source language after a raw Google callback.

## Storage, sessions and integration

The installer migrates legacy Google identity and consent params into `#__googleauth_identities`, with unique user and Google-subject constraints. Reinstallation is idempotent and preserves counters. Ambiguous legacy links stop the migration and disable the system plugin instead of selecting an owner automatically.

Google verification is followed by a one-use server ticket consumed by the bridge; Joomla then runs its normal authentication/authorization and user login events. The bridge does not set MFA-completed state. A failed login clears a partially established identity.

Consent and pending login completion are excluded from Joomla's standard page cache and responses use `no-store`. Exclude the callback and `googleauth_consent=1` pages from third-party/CDN caching as well.

Avatar downloads require PHP cURL. Every URL/redirect must use HTTPS and an allowed Google avatar hostname. Downloads stop at 3 MB, and images are checked before decoding (maximum 4096 px per side and 8 million pixels). GD is optional for conversion/thumbnails. A CB or avatar problem is logged without blocking login. CB profile creation still uses direct table writes; sites with additional CB registration handlers/required fields should validate that integration on staging.

Logs: `googleauth.log.php` in Joomla's configured log folder. Client secrets, access tokens, one-use tickets and raw profile payloads are not included in diagnostic messages.

Removing the extension preserves the identity/consent table. A reliable rollback restores both files and database from the same backup; installing an old ZIP does not reverse the new storage format.

## Build and verification

The repository root is the main system plugin. `bridge/` contains the authentication plugin; `package/` contains the package manifest and installer. `tests/` contains isolated PHP regression checks. Build from a fresh checkout:

```sh
python tools/build_release.py --test
```

Requirements for verification: Python 3, PHP with `pdo_sqlite` and `curl`, and Node.js. If those PHP extensions are not configured in php.ini, provide `--php-extension-dir /path/to/php/extensions`; use `--php /path/to/php` for a specific executable. Build-only invocation: `python tools/build_release.py`. Artifacts are written under `.build/dist/`.

**Validation for 1.10.3:** 160 isolated PHP checks and 6 JavaScript consent interaction checks, PHP/JavaScript syntax checks, XML/INI and archive validation. A browser fixture verified background blur, a sharp modal, keyboard focus and zero-blur mode. The Chrome tab-hover artifact was not reproduced on the user's hardware in this environment.

Joomla/Google/cURL boundaries are mocked in the regression harness. A live Joomla 4.4/5/6 installation, actual Google OAuth/MFA, production MySQL/PostgreSQL migration, template and CB compatibility still need staging validation. The release does not claim a completed end-to-end certification on all three Joomla versions.

## Troubleshooting

| Symptom | Check |
|---|---|
| Google button is missing | Enable the system plugin, configure its Client ID, clear Joomla/template/CDN caches, and check that the page contains a supported login form. |
| Google reports `redirect_uri_mismatch` | The authorized redirect URI in Google Cloud must exactly match the URL above, including HTTPS and query string. |
| “Google did not complete sign-in” | Reload and try again. Check the server log for callback or OAuth errors; state and consent attempts expire according to their settings. |
| Existing email is rejected | Sign in with the account's normal method and use the Google linking control in its profile. If the control is absent, linking is unavailable on that page. |
| Consent appears again | Check whether a privacy or terms version changed. A version change intentionally requires renewed consent. |
| Avatar is not imported | Google photos fill only an empty CB avatar. Existing photos are preserved; cURL is required for downloads. |
| Administrator message is missing | Check notification settings, recipient IDs and Joomla's mail configuration. |

![Basic plugin settings](images/admin-basic-settings.png)

## License

GNU General Public License v2 or later. See [LICENSE.txt](LICENSE.txt). Copyright (C) 2026 Tomilin Serhii.

## Installable test component

Install **com_googleauthtests-1.1.0.zip** separately through Joomla. Open **Components > Google Auth Tests** as a Super User and click **Run all**. This optional component provides 12 read-only diagnostic groups for the installed 1.10.3 package. See [instructions](test-component/README.txt). Live Google, MFA, offline ACL and Community Builder writes require separate staging tests.
