<?php

/**
 * @package     Google Auth Tests
 * @license     GNU General Public License version 2 or later
 */

namespace TommiLin\Component\GoogleAuthTests\Administrator\Testing;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

/** Read-only access to the installed plugin and Joomla database. */
final class Harness
{
    public const PLUGIN_CLASS = 'Joomla\\Plugin\\System\\Googleauth\\Extension\\Googleauth';
    public static function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }

    /** Site root URL with a trailing slash, never ending in /administrator/. */
    public static function siteRoot(): string
    {
        return preg_replace('#/administrator/?$#i', '/', Uri::root()) ?: Uri::root();
    }

    public static function pluginDir(): string
    {
        return JPATH_PLUGINS . '/system/googleauth';
    }

    public static function readXml(): ?\SimpleXMLElement
    {
        $file = self::pluginDir() . '/googleauth.xml';

        if (!is_file($file)) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_file($file);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $xml ?: null;
    }

    public static function extensionRow(): ?object
    {
        $db = self::db();
        $query = $db->getQuery(true)->select('*')->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('googleauth'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'));

        return $db->setQuery($query)->loadObject() ?: null;
    }

    public static function plugin(): ?object
    {
        $row = self::extensionRow();
        return $row && (int) $row->enabled
            ? Factory::getApplication()->bootPlugin('googleauth', 'system') : null;
    }

    public static function requirePlugin(): object
    {
        return self::plugin() ?? throw new SkipException('Enable the main Google Auth system plugin first.');
    }

    public static function restore(): void {}
    public static function hasTemporaryData(): bool { return false; }
    public static function cleanup(): array
    {
        return ['status' => 'pass', 'messages' => [['level' => 'info', 'text' => 'These diagnostics do not create temporary data.']]];
    }
}
