<?php
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\Database\DatabaseInterface;

final class Pkg_googleauthInstallerScript
{
    public function preflight(string $type, InstallerAdapter $parent): bool
    {
        if ($type !== 'uninstall' && (version_compare(JVERSION, '4.4.0', '<') || PHP_VERSION_ID < 80100)) {
            Factory::getApplication()->enqueueMessage('Google Auth 1.10.3 requires Joomla 4.4, 5 or 6 and PHP 8.1 or newer.', 'error');
            return false;
        }
        return true;
    }

    public function postflight(string $type, InstallerAdapter $parent): void
    {
        if ($type === 'uninstall') return;
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        // Enable only the dedicated bridge; preserve the existing system plugin's enabled state.
        $query = $db->getQuery(true)->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('enabled') . ' = 1')
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('authentication'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('googleauthbridge'));
        $db->setQuery($query)->execute();
    }
}
