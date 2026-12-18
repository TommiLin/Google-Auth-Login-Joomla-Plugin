Google Auth Tests 1.2.0 for Google Auth 1.11.0

Install com_googleauthtests-1.2.0.zip using System > Install > Extensions.
Open Components > Google Auth Tests as a Super User and choose Run all.
Use Copy report or Download JSON to export the results.
Supports Joomla 4.4, 5 and 6 with PHP 8.1 or later (subject to Joomla requirements).
Install the Google Auth 1.11.0 package and enable both plugins first.

This component provides 13 read-only diagnostic groups for the installed package:
requirements, main plugin, authentication bridge, Joomla boot, identity schema,
manifest defaults, saved configuration, language catalogues, welcome services,
timeout bounds, consent assets, account linking assets and site context. It does
not create users, send email, contact Google, alter the database or change saved
plugin parameters. The timeout check uses a cloned plugin instance with a separate
parameter registry.

Version 1.2.0 updates the 1.1.0 diagnostics for the 1.11.0 package, including
auto-link policy defaults, the sign-in-to-link warning overlay template and script,
and the profile account panel assets. Version 1.1.0 replaced the old 1.0.2 suites
that depended on the previous internal OAuth state format and direct login
implementation. Static asset checks inspect installed source; they do not simulate
pointer interaction or live Google re-authentication on the actual template.
Live Google login, MFA, offline ACL and Community Builder writes must be verified
separately on staging. The source-and-tests release ZIP also contains the separate
isolated PHP and JavaScript test suites.
The component is optional and can be uninstalled without removing either plugin.
