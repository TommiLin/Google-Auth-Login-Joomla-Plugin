<?php
namespace TommiLin\Component\GoogleAuthTests\Administrator\Testing\Suite;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Version;
use Joomla\Registry\Registry;
use TommiLin\Component\GoogleAuthTests\Administrator\Testing\Harness;
use TommiLin\Component\GoogleAuthTests\Administrator\Testing\TestContext;

/** Installation diagnostics for the two-plugin Google Auth 1.11.0 package. */
final class ReleaseSuite
{
    public const GROUP_ID = 'release';
    public const GROUP_TITLE = 'Google Auth 1.11.0';

    public static function tests(): array
    {
        $tests = [
            'requirements' => 'PHP and Joomla compatibility',
            'installation' => 'Main plugin version and enabled state',
            'bridge' => 'Authentication bridge version and enabled state',
            'boot' => 'Both plugins boot through Joomla',
            'schema' => 'Identity storage schema',
            'settings' => 'Linking, consent, timeout and welcome defaults',
            'configured' => 'Saved linking policy, timeouts and Google credentials',
            'languages' => 'English, Russian and Ukrainian catalogues',
            'welcome' => 'Welcome language selection and custom text',
            'timeouts' => 'Timeout conversion and bounds',
            'consent' => 'Consent cancellation form and blur assets',
            'linking' => 'Account linking, warning overlay and profile panel assets',
            'site' => 'Site URL and offline access context',
        ];
        $result = [];
        foreach ($tests as $method => $title) {
            $result[] = ['id' => 'release.' . $method, 'method' => $method, 'title' => $title,
                'desc' => 'Read-only check against the installed Google Auth package.'];
        }
        return $result;
    }

    public function requirements(TestContext $t): void
    {
        $t->ok(version_compare(PHP_VERSION, '8.1', '>='), 'PHP 8.1 or later');
        $t->ok(in_array(Version::MAJOR_VERSION, [4, 5, 6], true), 'Supported Joomla major version');
        if (Version::MAJOR_VERSION === 4) {
            $t->ok(version_compare((new Version())->getShortVersion(), '4.4', '>='), 'Joomla 4.4 or later');
        }
        foreach (['json', 'openssl', 'simplexml'] as $extension) {
            $t->ok(extension_loaded($extension), 'PHP extension: ' . $extension);
        }
        $t->ok(extension_loaded('curl') || (bool) ini_get('allow_url_fopen'), 'Outgoing HTTP transport available');
    }

    public function installation(TestContext $t): void
    {
        $xml = Harness::readXml();
        $row = Harness::extensionRow();
        if (!$xml || !$row) {
            $t->fail('Install the Google Auth package first.');
            return;
        }
        $t->same('1.11.0', (string) $xml->version, 'Installed system plugin version');
        $t->same(1, (int) $row->enabled, 'System plugin enabled');
        $cache = json_decode((string) $row->manifest_cache, true) ?: [];
        $t->same((string) $xml->version, (string) ($cache['version'] ?? ''), 'Database manifest version');
        foreach (['services/provider.php', 'src/Service/IdentityRepository.php', 'src/Service/IdentityConflictException.php', 'src/Field/WelcometextField.php', 'tmpl/link_required.php'] as $file) {
            $t->ok(is_readable(Harness::pluginDir() . '/' . $file), 'Installed file: ' . $file);
        }
    }

    public function bridge(TestContext $t): void
    {
        $db = Harness::db();
        $query = $db->getQuery(true)->select('*')->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('authentication'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('googleauthbridge'));
        $row = $db->setQuery($query)->loadObject();
        $t->ok($row !== null && (int) $row->enabled === 1, 'Authentication bridge installed and enabled');
        if ($row) {
            $cache = json_decode((string) $row->manifest_cache, true) ?: [];
            $t->same('1.11.0', (string) ($cache['version'] ?? ''), 'Bridge version');
        }
        $t->ok(is_readable(JPATH_PLUGINS . '/authentication/googleauthbridge/services/provider.php'), 'Bridge service provider');
    }

    public function boot(TestContext $t): void
    {
        $plugin = Harness::requirePlugin();
        $t->same(Harness::PLUGIN_CLASS, get_class($plugin), 'Main plugin class');
        $bridge = Factory::getApplication()->bootPlugin('googleauthbridge', 'authentication');
        $t->ok(method_exists($bridge, 'onUserAuthenticate'), 'Bridge authentication handler loads');
        foreach (['storeOauthState', 'consumeOauthState', 'handleConsent', 'loginUser', 'ttl',
            'handleAccountAction', 'finishAccountLink', 'finishAccountConfirmation', 'autoLinkExistingAccount',
            'injectLinkPanel', 'injectLinkRequiredNotice', 'cancelPendingLink'] as $method) {
            $t->ok(method_exists($plugin, $method), 'Workflow method: ' . $method);
        }
    }

    public function schema(TestContext $t): void
    {
        $columns = Harness::db()->getTableColumns('#__googleauth_identities', false);
        foreach (['user_id', 'google_sub', 'consent_record', 'welcome_count', 'legacy_user'] as $column) {
            $t->ok(isset($columns[$column]), 'Identity column: ' . $column);
        }
    }

    public function settings(TestContext $t): void
    {
        $xml = Harness::readXml();
        if (!$xml) { $t->skip('Main plugin manifest unavailable.'); }
        $fields = [];
        foreach ($xml->xpath('//field') ?: [] as $field) {
            $fields[(string) $field['name']] = $field;
        }
        foreach (['auto_link_mode' => 'off', 'consent_display' => 'modal', 'consent_blur' => '8', 'oauth_state_ttl' => '10',
            'consent_ttl' => '15', 'welcome_limit' => '3', 'welcome_mode' => 'limited'] as $name => $default) {
            $t->same($default, isset($fields[$name]) ? (string) $fields[$name]['default'] : null, 'Default: ' . $name);
        }
        if (isset($fields['auto_link_mode'])) {
            $modes = [];
            foreach ($fields['auto_link_mode']->option as $option) {
                $modes[] = (string) $option['value'];
            }
            $t->same(['off', 'no_admins', 'all'], $modes, 'Auto-link policy options');
        } else {
            $t->fail('Auto-link policy field auto_link_mode is missing.');
        }
        foreach (['en', 'ru', 'uk'] as $language) {
            foreach (['detailed', 'short'] as $kind) {
                $name = 'welcome_' . $kind . '_' . $language;
                $t->same('welcometext', isset($fields[$name]) ? (string) $fields[$name]['type'] : null, $name);
            }
        }
    }

    public function configured(TestContext $t): void
    {
        $row = Harness::extensionRow();
        if (!$row) { $t->skip('Main plugin not installed.'); }
        $params = new Registry((string) $row->params);
        foreach (['oauth_state_ttl' => 10, 'consent_ttl' => 15] as $name => $default) {
            $value = (int) $params->get($name, $default);
            $t->ok($value >= 1 && $value <= 120, $name . ' is within 1–120 minutes');
        }
        $blur = (int) $params->get('consent_blur', 8);
        $t->ok($blur >= 0 && $blur <= 24, 'Blur is within 0-24 pixels');
        $t->ok(in_array($params->get('welcome_mode', 'limited'), ['limited', 'always'], true), 'Known welcome mode');
        $t->ok(in_array($params->get('auto_link_mode', 'off'), ['off', 'no_admins', 'all'], true), 'Known auto-link policy');
        foreach (['client_id', 'client_secret'] as $name) {
            if (trim((string) $params->get($name, '')) === '') {
                $t->warn($name . ' is not configured.');
            } else {
                $t->info($name . ' is configured (value hidden).');
            }
        }
    }

    public function languages(TestContext $t): void
    {
        $catalogues = [];
        foreach (['en-GB', 'ru-RU', 'uk-UA'] as $tag) {
            $file = Harness::pluginDir() . '/language/' . $tag . '/plg_system_googleauth.ini';
            $catalogue = is_readable($file) ? parse_ini_file($file, false, INI_SCANNER_RAW) : false;
            if (!$catalogue) { $t->fail('Missing or invalid catalogue: ' . $tag); continue; }
            $catalogues[$tag] = $catalogue;
            foreach (['PLG_SYSTEM_GOOGLEAUTH_CANCEL', 'PLG_SYSTEM_GOOGLEAUTH_MSG_SUCCESS', 'PLG_SYSTEM_GOOGLEAUTH_MSG_SUCCESS_SHORT',
                'PLG_SYSTEM_GOOGLEAUTH_AUTO_LINK_MODE_LABEL', 'PLG_SYSTEM_GOOGLEAUTH_LINK_REQUIRED_TITLE',
                'PLG_SYSTEM_GOOGLEAUTH_PANEL_TITLE', 'PLG_SYSTEM_GOOGLEAUTH_UNLINK_BUTTON'] as $key) {
                $t->ok(!empty($catalogue[$key]), $tag . ': ' . $key);
            }
        }
        if (isset($catalogues['ru-RU'], $catalogues['uk-UA'])) {
            $t->ok($catalogues['ru-RU']['PLG_SYSTEM_GOOGLEAUTH_CANCEL'] !== $catalogues['uk-UA']['PLG_SYSTEM_GOOGLEAUTH_CANCEL'], 'Russian and Ukrainian Cancel labels differ');
        }
    }

    public function welcome(TestContext $t): void
    {
        Harness::requirePlugin();
        $class = 'Joomla\\Plugin\\System\\Googleauth\\Service\\WelcomeMessages';
        foreach (['ru-RU' => 'ru', 'uk-UA' => 'uk', 'en-GB' => 'en', 'fr-FR' => 'en'] as $tag => $code) {
            $t->same($code, $class::languageCode($tag), 'Welcome language: ' . $tag);
        }
        $t->same('Custom welcome', $class::resolve('Custom welcome', true, 'en'), 'Custom welcome retained');
        foreach (['en', 'ru', 'uk'] as $language) {
            $t->ok(trim($class::resolve('', true, $language)) !== '', 'Detailed fallback: ' . $language);
            $t->ok(trim($class::resolve('', false, $language)) !== '', 'Short fallback: ' . $language);
        }
    }

    public function timeouts(TestContext $t): void
    {
        // Clone the plugin so neither saved settings nor the live instance are changed.
        $plugin = clone Harness::requirePlugin();
        $property = new \ReflectionProperty($plugin, 'params');
        $property->setAccessible(true);
        $method = new \ReflectionMethod($plugin, 'ttl');
        $method->setAccessible(true);
        foreach ([0 => 60, 1 => 60, 10 => 600, 120 => 7200, 999 => 7200] as $minutes => $seconds) {
            $property->setValue($plugin, new Registry(['oauth_state_ttl' => $minutes]));
            $t->same($seconds, $method->invoke($plugin, 'oauth_state_ttl', 10), 'Timeout conversion: ' . $minutes . ' minutes');
        }
    }

    public function consent(TestContext $t): void
    {
        $template = (string) @file_get_contents(Harness::pluginDir() . '/tmpl/consent.php');
        $script = (string) @file_get_contents(JPATH_ROOT . '/media/plg_system_googleauth/js/consent.js');
        $css = (string) @file_get_contents(JPATH_ROOT . '/media/plg_system_googleauth/css/consent.css');
        $t->ok(str_contains($template, 'name="consent_token"'), 'Form carries server cancellation token');
        $t->ok(str_contains($template, 'name="cancel" value="1" formnovalidate'), 'Cancel bypasses agreement checkbox validation');
        $t->ok(str_contains($script, 'event.target === overlay') && str_contains($script, 'form.requestSubmit(cancel)'), 'Backdrop uses explicit cancellation submitter');
        $t->ok(str_contains($script, "'Escape'"), 'Escape cancellation handler present');
        $t->ok((bool) preg_match('/filter\s*:\s*blur\(/', $css), 'Background blur stylesheet installed');
        $t->info('These are installed-asset checks. Verify pointer interaction and tab-hover rendering on the real frontend.');
    }

    public function linking(TestContext $t): void
    {
        $template = (string) @file_get_contents(Harness::pluginDir() . '/tmpl/link_required.php');
        $script = (string) @file_get_contents(JPATH_ROOT . '/media/plg_system_googleauth/js/link_required.js');
        $accountJs = (string) @file_get_contents(JPATH_ROOT . '/media/plg_system_googleauth/js/account.js');
        $accountCss = (string) @file_get_contents(JPATH_ROOT . '/media/plg_system_googleauth/css/account.css');
        $t->ok(str_contains($template, 'id="googleauth-link-overlay"'), 'Sign-in-to-link warning overlay template installed');
        $t->ok(str_contains($template, 'role="alertdialog"') && str_contains($template, 'aria-modal="true"'), 'Warning overlay is a modal alert dialog');
        $t->ok(str_contains($template, 'class="googleauth-cancel"') && str_contains($template, 'js/link_required.js'), 'Warning cancellation link and script reference present');
        $t->ok(str_contains($script, 'element.inert = true') && str_contains($script, "'Escape'"), 'Warning overlay blurs and traps background interaction');
        $t->ok(str_contains($accountJs, 'data-googleauth-autostart="1"') && str_contains($accountJs, 'requestSubmit'), 'Pending link continuation autostart script installed');
        $t->ok(str_contains($accountCss, '.googleauth-account-panel'), 'Profile account panel stylesheet installed');
        $t->info('Static asset checks only. Verify real Google re-authentication, password confirmation and profile placement on staging.');
    }

    public function site(TestContext $t): void
    {
        $root = Harness::siteRoot();
        if (!str_starts_with($root, 'https://')) { $t->warn('Use HTTPS for production Google sign-in.'); }
        else { $t->info('Site uses HTTPS.'); }
        $t->info('Google redirect URI: ' . $root . 'index.php?option=com_ajax&plugin=googleauth&group=system&format=raw');
        if (Factory::getApplication()->get('offline')) {
            $t->warn('The site is offline. Test that ordinary users are denied and users with offline access can sign in.');
        }
        $t->info('Live Google authentication, MFA, offline ACL and Community Builder writes require a separate staging login test.');
    }
}
