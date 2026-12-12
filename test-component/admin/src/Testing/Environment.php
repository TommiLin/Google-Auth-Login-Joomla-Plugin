<?php

/**
 * @package     Google Auth Tests
 * @license     GNU General Public License version 2 or later
 */

namespace TommiLin\Component\GoogleAuthTests\Administrator\Testing;

\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Version;
use Joomla\Registry\Registry as JRegistry;

/** Collects environment information for the report (never secrets). */
final class Environment
{
    /** @return array<int, array{title:string,rows:array<int, array{0:string,1:string,2:?string}>}> */
    public static function collect(): array
    {
        return [
            ['title' => 'Server and PHP', 'rows' => self::phpRows()],
            ['title' => 'Joomla', 'rows' => self::joomlaRows()],
            ['title' => 'Google Auth Login plugin', 'rows' => self::pluginRows()],
            ['title' => 'Community Builder', 'rows' => self::cbRows()],
            ['title' => 'This tool', 'rows' => [
                self::row('Test tool version', TestRegistry::TOOL_VERSION),
                self::row('Number of tests', (string) count(TestRegistry::definitions())),
                self::row('Server time', date('Y-m-d H:i:s T')),
            ]],
        ];
    }

    /** Non-secret plugin settings for the in-browser tests. */
    public static function browserParams(): array
    {
        $row = Harness::extensionRow();
        $params = $row ? new JRegistry((string) $row->params) : new JRegistry();

        return [
            'enabled'          => (bool) ($row->enabled ?? false),
            'offline'          => (bool) Factory::getApplication()->get('offline'),
            'configured'       => trim((string) $params->get('client_id', '')) !== '',
            'button_theme'     => (string) $params->get('button_theme', 'light'),
            'button_type'      => (string) $params->get('button_type', 'standard'),
            'button_shape'     => (string) $params->get('button_shape', 'rectangular'),
            'icon_align'       => (string) $params->get('icon_align', 'left'),
            'icon_match_height' => (bool) $params->get('icon_match_height', 1),
            'match_submit'     => (bool) $params->get('match_submit_style', 0),
            'force_consent'    => (bool) $params->get('force_google_consent', 1),
        ];
    }

    private static function row(string $label, string $value, ?string $level = null): array
    {
        return [$label, $value, $level];
    }

    private static function yn(bool $value): string
    {
        return $value ? 'yes' : 'no';
    }

    private static function guard(callable $fn, string $default = 'N/A'): string
    {
        try {
            $value = $fn();

            return $value === null || $value === '' ? $default : (string) $value;
        } catch (\Throwable) {
            return $default;
        }
    }

    private static function phpRows(): array
    {
        $rows = [
            self::row('PHP', PHP_VERSION, version_compare(PHP_VERSION, '8.1.0', '>=') ? 'ok' : 'warn'),
            self::row('SAPI', PHP_SAPI),
            self::row('OS', php_uname('s') . ' ' . php_uname('r')),
            self::row('Web server', (string) ($_SERVER['SERVER_SOFTWARE'] ?? 'N/A')),
            self::row('memory_limit', (string) ini_get('memory_limit')),
            self::row('max_execution_time', (string) ini_get('max_execution_time') . ' c'),
            self::row('PHP time zone', date_default_timezone_get()),
            self::row('OPcache', self::yn(function_exists('opcache_get_status') && (bool) ini_get('opcache.enable'))),
            self::row('allow_url_fopen', self::yn((bool) ini_get('allow_url_fopen'))),
        ];

        foreach (['curl', 'gd', 'mbstring', 'openssl', 'intl', 'zip', 'json', 'dom', 'simplexml'] as $ext) {
            $loaded = extension_loaded($ext);
            $rows[] = self::row('ext-' . $ext, self::yn($loaded), $loaded || !in_array($ext, ['gd', 'curl'], true) ? ($loaded ? 'ok' : 'warn') : 'warn');
        }

        return $rows;
    }

    private static function joomlaRows(): array
    {
        $app = Factory::getApplication();
        $db = Harness::db();
        $version = new Version();
        $cfg = static fn (string $key): string => (string) $app->get($key);

        $rows = [
            self::row('Joomla version', $version->getShortVersion(), Version::MAJOR_VERSION >= 4 ? 'ok' : 'warn'),
            self::row('Build', self::guard(fn () => $version->getLongVersion())),
            self::row('Application', self::guard(fn () => $app->getName())),
            self::row('DBMS', self::guard(fn () => $db->getServerType() . ' ' . $db->getVersion())),
            self::row('Database driver', get_class($db)),
            self::row('Database collation', self::guard(fn () => $db->getCollation())),
            self::row('Table prefix', $db->getPrefix()),
            self::row('Site URL', Harness::siteRoot(), str_starts_with(Harness::siteRoot(), 'https://') ? 'ok' : 'warn'),
            self::row('Site / administrator language', self::guard(fn () => ComponentHelper::getParams('com_languages')->get('site') . ' / ' . ComponentHelper::getParams('com_languages')->get('administrator'))),
            self::row('Site template', self::guard(fn () => (string) $db->setQuery(
                $db->getQuery(true)->select($db->quoteName('template'))->from($db->quoteName('#__template_styles'))
                    ->where($db->quoteName('client_id') . ' = 0')->where($db->quoteName('home') . ' <> ' . $db->quote('0'))
            )->loadResult())),
            self::row('Debug mode', self::yn((bool) $app->get('debug'))),
            self::row('Caching', $cfg('caching') === '' ? '0' : $cfg('caching')),
            self::row('SEF / rewrite', self::yn((bool) $app->get('sef')) . ' / ' . self::yn((bool) $app->get('sef_rewrite'))),
            self::row('Force SSL', $cfg('force_ssl') === '' ? '0' : $cfg('force_ssl')),
            self::row('Session handler', $cfg('session_handler')),
            self::row('Mail (mailer / from)', $cfg('mailer') . ' / ' . $cfg('mailfrom')),
            self::row('Log folder', $cfg('log_path')),
            self::row('Log folder is writable', self::yn(is_writable((string) $app->get('log_path'))), is_writable((string) $app->get('log_path')) ? 'ok' : 'warn'),
            self::row('Site offline', self::yn((bool) $app->get('offline')), $app->get('offline') ? 'warn' : null),
        ];

        return $rows;
    }

    private static function pluginRows(): array
    {
        $row = Harness::extensionRow();

        if ($row === null) {
            return [self::row('Plugin', 'not found in #__extensions', 'warn')];
        }

        $xml = Harness::readXml();
        $manifest = json_decode((string) $row->manifest_cache, true) ?: [];
        $params = new JRegistry((string) $row->params);
        $clientId = trim((string) $params->get('client_id', ''));
        $secret = trim((string) $params->get('client_secret', ''));
        $xmlVersion = $xml ? (string) $xml->version : 'N/A';
        $dbVersion = (string) ($manifest['version'] ?? 'N/A');
        $logFile = rtrim((string) Factory::getApplication()->get('log_path'), '/\\') . '/googleauth.log.php';

        return [
            self::row('Extension ID', (string) $row->extension_id),
            self::row('Enabled', self::yn((bool) $row->enabled), $row->enabled ? 'ok' : 'warn'),
            self::row('Version (googleauth.xml)', $xmlVersion),
            self::row('Version (database)', $dbVersion, $xmlVersion === $dbVersion ? 'ok' : 'warn'),
            self::row('Plugin class loads', self::yn(class_exists(Harness::PLUGIN_CLASS)), class_exists(Harness::PLUGIN_CLASS) ? 'ok' : 'warn'),
            self::row('Client ID', $clientId === '' ? 'not set' : substr($clientId, 0, 6) . '…' . (str_ends_with($clientId, '.apps.googleusercontent.com') ? '.apps.googleusercontent.com' : ''), $clientId === '' ? 'warn' : 'ok'),
            self::row('Client Secret', $secret === '' ? 'not set' : 'set', $secret === '' ? 'warn' : 'ok'),
            self::row('Button theme / type / shape', $params->get('button_theme', 'light') . ' / ' . $params->get('button_type', 'standard') . ' / ' . $params->get('button_shape', 'rectangular')),
            self::row('Site consent dialog', self::yn((bool) $params->get('require_consent', 1))),
            self::row('Google consent screen', self::yn((bool) $params->get('force_google_consent', 1))),
            self::row('After login / registration', $params->get('redirect_login', 'current') . ' / ' . $params->get('redirect_register', 'same')),
            self::row('Administrator notifications', self::yn((bool) $params->get('notify_admins', 0))),
            self::row('Plugin log', is_file($logFile) ? basename($logFile) . ', ' . number_format((int) filesize($logFile)) . ' bytes' : 'not created yet'),
        ];
    }

    private static function cbRows(): array
    {
        $db = Harness::db();

        try {
            $query = $db->getQuery(true)->select('*')->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_comprofiler'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $row = $db->setQuery($query)->loadObject();
            $tables = $db->getTableList();
        } catch (\Throwable) {
            return [self::row('Community Builder', 'could not check', 'warn')];
        }

        if ($row === null) {
            return [self::row('Community Builder', 'not installed (CB tests will be skipped)')];
        }

        $manifest = json_decode((string) $row->manifest_cache, true) ?: [];

        return [
            self::row('Version', (string) ($manifest['version'] ?? 'N/A')),
            self::row('Enabled', self::yn((bool) $row->enabled), $row->enabled ? 'ok' : 'warn'),
            self::row('Table #__comprofiler', self::yn(in_array($db->getPrefix() . 'comprofiler', $tables, true))),
        ];
    }
}
