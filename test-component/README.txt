Google Auth Tests 1.1.0 for Google Auth 1.10.3

Install com_googleauthtests-1.1.0.zip using System > Install > Extensions.
Open Components > Google Auth Tests as a Super User and choose Run all.
Use Copy report or Download JSON to export the results.
Supports Joomla 4.4, 5 and 6 with PHP 8.1 or later (subject to Joomla requirements).
Install the Google Auth 1.10.3 package and enable both plugins first.

This component provides 12 read-only diagnostic groups for the installed package:
requirements, main plugin, authentication bridge, Joomla boot, identity schema,
manifest defaults, saved configuration, language catalogues, welcome services,
timeout bounds, consent assets and site context. It does not create users, send
email, contact Google, alter the database or change saved plugin parameters.
The timeout check uses a cloned plugin instance with a separate parameter registry.

Version 1.1.0 replaces the old 1.0.2 suites that depended on the previous internal
OAuth state format and direct login implementation. Consent asset checks inspect
installed source; they do not simulate pointer interaction on the actual template.
Live Google login, MFA, offline ACL and Community Builder writes must be verified
separately on staging. The source-and-tests release ZIP also contains the separate
160-check isolated PHP harness and 6 JavaScript consent interaction checks.
The component is optional and can be uninstalled without removing either plugin.
