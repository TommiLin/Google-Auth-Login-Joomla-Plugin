<?php
namespace Joomla\Plugin\System\Googleauth\Service;

defined('_JEXEC') or die;

/** Translates this plugin's callback messages without changing Joomla's global language. */
final class PluginMessages
{
    public static function canonicalTag(string $tag): string
    {
        return ['ru' => 'ru-RU', 'uk' => 'uk-UA', 'en' => 'en-GB'][strtolower(substr($tag, 0, 2))] ?? 'en-GB';
    }

    public static function get(string $key, string $tag): string
    {
        static $catalogues = [];
        $tag = self::canonicalTag($tag);
        if (!isset($catalogues[$tag])) {
            $file = dirname(__DIR__, 2) . '/language/' . $tag . '/plg_system_googleauth.ini';
            $catalogues[$tag] = parse_ini_file($file, false, INI_SCANNER_RAW) ?: [];
        }
        return (string) ($catalogues[$tag][$key] ?? $key);
    }
}
