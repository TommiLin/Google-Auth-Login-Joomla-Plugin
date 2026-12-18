# Google Auth by TommiLin

Google OAuth 2.0 / OpenID Connect sign-in and registration for Joomla **4.4, 5.x and 6.x**.

**Version 1.11.0** · PHP 8.1+ (or the newer version required by your Joomla installation) · GPL v2 or later · Author: Tomilin Serhii.

[Download the latest release](https://github.com/TommiLin/Google-Auth-Login-Joomla-Plugin/releases/latest) · [Installation guide](docs/INSTALL.txt)

![Login form with the Google button](images/login-form-standard.png)

## At a glance

Google Auth adds Google sign-in to Joomla and supported Community Builder, JReviews and template login forms. It can register new Joomla users, synchronize Community Builder profiles, request your site's privacy and terms consent, and redirect users after sign-in.

![Button styles: color schemes, types and shapes](images/button-styles.png)

The package contains two cooperating plugins. The system plugin handles the button, OAuth flow, consent and profile integration. The authentication bridge passes the verified identity to Joomla's normal login pipeline, where Joomla applies authorization and MFA. Both plugins must remain enabled.

## Install or upgrade

Install **Google-Auth-Login-Joomla-Package-1.11.0.zip** through **System → Install → Extensions**. Keep the existing plugin installed; back up the site and database first and test the upgrade on a staging site.

The package contains two plugins:

| Display name | Technical group / element | Purpose |
|---|---|---|
| Authentication - Google Auth by TommiLin | `system / googleauth` | Buttons, Google OAuth, consent, profile integration and messages. |
| Authentication - Google Auth Bridge | `authentication / googleauthbridge` | One-use server-side ticket for Joomla's standard login pipeline. |

The installer enables the bridge and preserves the existing system plugin's enabled state. Enable the system plugin manually on a new installation. Existing OAuth settings, identity links, consent records and welcome counters are preserved or migrated.

**Upgrading from 1.10.2 or 1.10.3:** Joomla's extension updater offers the 1.11.0 package through the legacy [updates.xml](updates.xml) feed and installs the complete package (system plugin and authentication bridge) in one update. Future package releases use [package-updates.xml](package-updates.xml). Installing the complete package manually is also supported. Back up files and the database and test the update on staging first.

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

By default (**Deny to everyone**), matching email alone does not authorize access to an existing Joomla account. When Google sign-in returns a verified email that belongs to exactly one local account without a Google link, the plugin returns to the originating page and shows a blurred warning dialog explaining that the account exists and offering a sign-in button. The background is blurred and made inert. After the user signs in normally (with MFA if required), they return to their profile and the pending link is continued automatically through a CSRF-protected form. The pending request expires with the OAuth attempt lifetime and is cleared as soon as linking starts or the account is linked.

The **Existing accounts and Google linking** settings section contains **Auto-link Google to existing accounts by email** (`auto_link_mode`) with three values:

- **Deny to everyone (default):** auto-link by matching email is forbidden for all accounts. The user signs in normally and links Google from the profile.
- **Deny to administrators:** auto-link is forbidden for Joomla administrator accounts (accounts with `core.login.admin` permission), but allowed for other existing accounts whose verified email matches exactly.
- **Allow to everyone:** auto-link is allowed for every existing account whose verified Google email matches exactly. Enable it only when local account emails are trustworthy, because it removes the password step for matching accounts.

Auto-link applies only when Google reports the email as verified, exactly one Joomla user has that email, that user has no Google identity row yet, normal access checks pass, the authentication bridge is enabled and the selected policy allows the account. If the user still needs to accept the current site consent, the identity is linked only after consent is accepted. Accounts already linked to a different Google account and emails shared by several local accounts are rejected with separate conflict messages and are never auto-linked.

## Profile account panel

A Google account panel is embedded in the user's own Joomla profile view and edit page and in the Community Builder profile and profile editor. Other pages and other users' profiles are never modified. Linked users can open **Change or unlink Google** and confirm their identity with their current account password or with the linked Google account (OAuth re-authentication). Unlinking through Google requires an explicit acknowledgement checkbox and removes only the Google link, never the Joomla account. Replacing the linked Google account updates the identity only after the new Google account is confirmed, preserving the consent record and welcome counter.

## Community Builder

When Community Builder is installed, a missing CB profile is created approved and confirmed. Existing profile data and approval states are kept. The Google avatar is imported only if the existing avatar is empty.

## Features and behavior

- Buttons for standard Joomla login forms, Community Builder, JReviews and supported template login forms; configurable theme, shape, icon and alignment.
- A fresh single-use OAuth `state` and PKCE verifier are created **when the button is clicked**, so an idle page does not expire a future login attempt. Up to ten concurrent attempts have separate return URLs.
- Configurable OAuth and consent lifetimes: **1–120 minutes**, default **10 / 15**. These do not extend the Joomla session or Google's authorization code lifetime.
- The site's consent can appear over the real page with a **0–24 px background blur**, or on a separate page. Google permission prompts are configured independently.
- Clicking the blurred background cancels consent and returns to the originating page. Clicks inside the dialog do not dismiss it. Cancel, the close button and Escape use the same token-checked server cancellation.
- Actual background elements use `filter: blur()` instead of live `backdrop-filter` sampling. The modal stays sharp; the card's dotted focus outline is suppressed while keyboard focus remains visible on controls.
- Policy/terms version changes require renewed consent. A document change while a form is open requires another confirmation.
- Detailed welcome for the first **three** completed Google sign-ins by default, a configurable limit, or every sign-in; later sign-ins receive a short confirmation. MFA must finish before a welcome is counted.
- Only **two message editors** are visible, for Joomla's configured **site/frontend language**, independently of the administrator language. Other language values are preserved. Switching the site language displays that language's saved text or its default translation.
- Returning users authenticate by their saved Google `sub`. By default, matching email alone does not link an existing Joomla account: the user sees a blurred sign-in-to-link warning, signs in normally, optionally completes MFA, and the pending link continues on their profile. `auto_link_mode` can optionally allow verified-email auto-linking for everyone, for non-administrators only, or deny it to everyone (default).
- Embedded Google account panel on the user's own Joomla and Community Builder profile pages: change or unlink Google after confirmation with the current password or with the linked Google account; replacing a link happens only after the new Google authorization succeeds.
- Separate conflict messages for accounts already linked to another Google account, Google accounts linked to another user, and shared emails.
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

Requirements for verification: Python 3, PHP with `pdo_sqlite` and `curl`, and Node.js. If those PHP extensions are not configured in php.ini, provide `--php-extension-dir /path/to/php/extensions`; use `--php /path/to/php` and `--node /path/to/node` for specific executables. For a stable release, pass `--write-feeds` to regenerate `updates.xml` and `package-updates.xml` with the package version and SHA-256. Build-only invocation: `python tools/build_release.py`. Artifacts are written under `.build/dist/`.

**Validation for 1.11.0:** 311 isolated PHP checks and 14 JavaScript interaction checks (6 consent interaction checks and 8 linking/account-panel checks), PHP/JavaScript syntax checks, XML/INI validation, archive validation, generated update feed validation and installable component diagnostic tests. The release also includes the installable test component `com_googleauthtests-1.2.0.zip` with 13 read-only diagnostic groups.

Joomla/Google/cURL boundaries are mocked in the regression harness. A live Joomla 4.4/5/6 installation, actual Google OAuth/MFA, production MySQL/PostgreSQL migration, template and CB compatibility still need staging validation. The release does not claim a completed end-to-end certification on all three Joomla versions.

## Troubleshooting

| Symptom | Check |
|---|---|
| Google button is missing | Enable the system plugin, configure its Client ID, clear Joomla/template/CDN caches, and check that the page contains a supported login form. |
| Google reports `redirect_uri_mismatch` | The authorized redirect URI in Google Cloud must exactly match the URL above, including HTTPS and query string. |
| “Google did not complete sign-in” | Reload and try again. Check the server log for callback or OAuth errors; state and consent attempts expire according to their settings. |
| Existing email prompts for sign-in | Default `auto_link_mode` policy is Deny to everyone. Sign in with the account's normal method; linking continues on the profile. The policy can be changed in the plugin's linking settings. |
| Consent appears again | Check whether a privacy or terms version changed. A version change intentionally requires renewed consent. |
| Avatar is not imported | Google photos fill only an empty CB avatar. Existing photos are preserved; cURL is required for downloads. |
| Administrator message is missing | Check notification settings, recipient IDs and Joomla's mail configuration. |

![Basic plugin settings](images/admin-basic-settings.png)

## License

GNU General Public License v2 or later. See [LICENSE.txt](LICENSE.txt). Copyright (C) 2026 Tomilin Serhii.

## Installable test component

Install **com_googleauthtests-1.2.0.zip** separately through Joomla. Open **Components > Google Auth Tests** as a Super User and click **Run all**. This optional component provides 13 read-only diagnostic groups for the installed 1.11.0 package, including account linking, warning overlay and profile panel asset checks. See [instructions](test-component/README.txt). Live Google, MFA, offline ACL and Community Builder writes require separate staging tests.
