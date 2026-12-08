<?php
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\Database\DatabaseInterface;

final class PlgSystemGoogleauthInstallerScript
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
        if ($type === 'uninstall') {
            return;
        }
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        // The installer schema supports both MySQL/MariaDB and PostgreSQL.
        $driver = $db->getServerType();
        $file = __DIR__ . '/sql/' . ($driver === 'postgresql' ? 'postgresql' : 'mysql') . '/install.sql';
        foreach ($db->splitSql(file_get_contents($file)) as $statement) {
            if (trim($statement) !== '') {
                $db->setQuery($statement)->execute();
            }
        }
        $db->transactionStart();
        try {
            for ($offset = 0; ; $offset += 500) {
                $query = $db->getQuery(true)->select($db->quoteName(['id', 'params']))
                    ->from($db->quoteName('#__users'))->order($db->quoteName('id'));
                $rows = $db->setQuery($query, $offset, 500)->loadAssocList();
                foreach ($rows as $row) {
                    $params = json_decode((string) $row['params'], true);
                    if (!is_array($params) || empty($params['googleauth_sub'])) {
                        continue;
                    }
                    $sub = (string) $params['googleauth_sub'];
                    if (strlen($sub) > 255) {
                        throw new \RuntimeException('Invalid legacy Google identity for user #' . (int) $row['id']);
                    }
                    $query = $db->getQuery(true)->select('*')->from($db->quoteName('#__googleauth_identities'))
                        ->where('(' . $db->quoteName('user_id') . ' = ' . (int) $row['id']
                            . ' OR ' . $db->quoteName('google_sub') . ' = ' . $db->quote($sub) . ')');
                    $existing = $db->setQuery($query)->loadAssocList();
                    if ($existing) {
                        if (count($existing) !== 1 || (int) $existing[0]['user_id'] !== (int) $row['id']
                            || !hash_equals((string) $existing[0]['google_sub'], $sub)) {
                            throw new \RuntimeException('Conflicting legacy Google identity for user #' . (int) $row['id']);
                        }
                        continue; // Idempotent upgrades preserve consent and welcome counters.
                    }
                    $consent = $params['google_privacy_accepted'] ?? '';
                    $consent = is_string($consent) ? $consent : json_encode($consent, JSON_THROW_ON_ERROR);
                    $query = $db->getQuery(true)->insert($db->quoteName('#__googleauth_identities'))
                        ->columns($db->quoteName(['user_id', 'google_sub', 'consent_record', 'legacy_user']))
                        ->values((int) $row['id'] . ', ' . $db->quote($sub) . ', ' . $db->quote($consent) . ', 1');
                    $db->setQuery($query)->execute();
                }
                if (count($rows) < 500) {
                    break;
                }
            }
            $db->transactionCommit();
        } catch (\Throwable $e) {
            $db->transactionRollback();
            // Fail closed: do not leave a partial migration accepting new links.
            $db->setQuery($db->getQuery(true)->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('enabled') . ' = 0')
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('googleauth')))->execute();
            throw new \RuntimeException('Google Auth migration failed; system plugin disabled. ' . $e->getMessage(), 0, $e);
        }
    }
}
