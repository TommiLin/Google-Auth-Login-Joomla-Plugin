<?php
namespace Joomla\Plugin\System\Googleauth\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Component\ComponentHelper;

final class WelcomeMessages
{
    public static function frontendLanguageCode(): string
    {
        return self::languageCode((string) ComponentHelper::getParams('com_languages')->get('site', 'en-GB'));
    }

    public static function languageCode(string $tag): string
    {
        return match (strtolower(substr($tag, 0, 2))) {
            'ru' => 'ru', 'uk' => 'uk', default => 'en',
        };
    }

    public static function defaultText(bool $detailed, string $language): string
    {
        $key = $detailed ? 'PLG_SYSTEM_GOOGLEAUTH_MSG_SUCCESS' : 'PLG_SYSTEM_GOOGLEAUTH_MSG_SUCCESS_SHORT';
        $tag = ['ru' => 'ru-RU', 'uk' => 'uk-UA', 'en' => 'en-GB'][$language] ?? 'en-GB';
        if (Factory::getApplication()->getLanguage()->getTag() === $tag) {
            $translated = Text::_($key);
            if ($translated !== $key) {
                return $translated;
            }
        }
        $strings = parse_ini_file(dirname(__DIR__, 2) . '/language/' . $tag . '/plg_system_googleauth.ini', false, INI_SCANNER_RAW);
        return (string) ($strings[$key] ?? ($detailed
            ? 'You have successfully signed in. You can change your nickname, avatar, and other details in your profile.'
            : 'You have successfully signed in.'));
    }

    public static function resolve($value, bool $detailed, string $language): string
    {
        return is_string($value) && trim($value) !== '' ? $value : self::defaultText($detailed, $language);
    }
}
