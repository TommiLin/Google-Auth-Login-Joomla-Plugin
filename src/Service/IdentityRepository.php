<?php
namespace Joomla\Plugin\System\Googleauth\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

final class IdentityRepository
{
    public function __construct(private DatabaseInterface $db)
    {
    }

    public function byUser(int $userId): ?array
    {
        $query = $this->db->getQuery(true)->select('*')->from($this->db->quoteName('#__googleauth_identities'))
            ->where($this->db->quoteName('user_id') . ' = ' . $userId);
        $row = $this->db->setQuery($query)->loadAssoc();
        return $row ?: null;
    }

    public function userIdForSub(string $sub): int
    {
        $query = $this->db->getQuery(true)->select($this->db->quoteName('user_id'))
            ->from($this->db->quoteName('#__googleauth_identities'))
            ->where($this->db->quoteName('google_sub') . ' = ' . $this->db->quote($sub));
        return (int) $this->db->setQuery($query)->loadResult();
    }

    public function assertAvailable(int $userId, string $sub): void
    {
        if ($userId <= 0 || $sub === '' || strlen($sub) > 255) {
            throw new \RuntimeException('Invalid identity');
        }
        $owner = $this->userIdForSub($sub);
        $current = $this->byUser($userId);
        if (($owner > 0 && $owner !== $userId)
            || ($current && !hash_equals((string) $current['google_sub'], $sub))) {
            throw new \RuntimeException('Identity already linked');
        }
    }

    public function link(int $userId, string $sub, ?string $consent): void
    {
        $this->assertAvailable($userId, $sub);
        $current = $this->byUser($userId);
        if (!$current) {
            $query = $this->db->getQuery(true)->insert($this->db->quoteName('#__googleauth_identities'))
                ->columns($this->db->quoteName(['user_id', 'google_sub', 'consent_record']))
                ->values($userId . ', ' . $this->db->quote($sub) . ', ' . $this->db->quote($consent ?? ''));
            // Unique constraints arbitrate concurrent links. Never overwrite another mapping.
            $this->db->setQuery($query)->execute();
        } elseif ($consent !== null) {
            $query = $this->db->getQuery(true)->update($this->db->quoteName('#__googleauth_identities'))
                ->set($this->db->quoteName('consent_record') . ' = ' . $this->db->quote($consent))
                ->where($this->db->quoteName('user_id') . ' = ' . $userId)
                ->where($this->db->quoteName('google_sub') . ' = ' . $this->db->quote($sub));
            $this->db->setQuery($query)->execute();
        }
    }

    public function claimWelcome(int $userId, int $limit, bool $always, bool $legacyShort): bool
    {
        $row = $this->byUser($userId);
        if (!$row || ($legacyShort && (int) $row['legacy_user'] === 1)) {
            return false;
        }
        if ($always) {
            $column = $this->db->quoteName('welcome_count');
            $query = $this->db->getQuery(true)->update($this->db->quoteName('#__googleauth_identities'))
                ->set($column . ' = ' . $column . ' + 1')
                ->where($this->db->quoteName('user_id') . ' = ' . $userId)
                ->where($column . ' < 2147483647');
            $this->db->setQuery($query)->execute();
            return true;
        }
        if ($limit === 0) {
            return false;
        }
        $column = $this->db->quoteName('welcome_count');
        $query = $this->db->getQuery(true)->update($this->db->quoteName('#__googleauth_identities'))
            ->set($column . ' = ' . $column . ' + 1')
            ->where($this->db->quoteName('user_id') . ' = ' . $userId)
            ->where($column . ' < ' . $limit);
        $this->db->setQuery($query)->execute();
        return $this->db->getAffectedRows() === 1;
    }
}
