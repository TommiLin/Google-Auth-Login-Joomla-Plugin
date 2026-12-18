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
            throw new \InvalidArgumentException('Invalid identity');
        }
        $owner = $this->userIdForSub($sub);
        if ($owner > 0 && $owner !== $userId) {
            throw new IdentityConflictException(IdentityConflictException::GOOGLE_IN_USE);
        }
        $current = $this->byUser($userId);
        if ($current && !hash_equals((string) $current['google_sub'], $sub)) {
            throw new IdentityConflictException(IdentityConflictException::ACCOUNT_ALREADY_LINKED);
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

    /**
     * Replaces the Google identity of an existing link without touching consent or welcome counters.
     * An optional expected sub prevents a concurrent change from being overwritten.
     */
    public function replace(int $userId, string $newSub, ?string $consent = null, string $expectedSub = ''): void
    {
        if ($userId <= 0 || $newSub === '' || strlen($newSub) > 255) {
            throw new \InvalidArgumentException('Invalid identity');
        }
        $current = $this->byUser($userId);
        if (!$current) {
            throw new IdentityConflictException(IdentityConflictException::NOT_LINKED);
        }
        $oldSub = (string) $current['google_sub'];
        if ($expectedSub !== '' && !hash_equals($oldSub, $expectedSub)) {
            throw new IdentityConflictException(IdentityConflictException::NOT_LINKED);
        }
        if (hash_equals($oldSub, $newSub)) {
            if ($consent !== null) {
                $this->link($userId, $newSub, $consent);
            }
            return;
        }
        $owner = $this->userIdForSub($newSub);
        if ($owner > 0 && $owner !== $userId) {
            throw new IdentityConflictException(IdentityConflictException::GOOGLE_IN_USE);
        }
        $query = $this->db->getQuery(true)->update($this->db->quoteName('#__googleauth_identities'))
            ->set($this->db->quoteName('google_sub') . ' = ' . $this->db->quote($newSub))
            ->where($this->db->quoteName('user_id') . ' = ' . $userId)
            ->where($this->db->quoteName('google_sub') . ' = ' . $this->db->quote($oldSub));
        if ($consent !== null) {
            $query->set($this->db->quoteName('consent_record') . ' = ' . $this->db->quote($consent));
        }
        $this->db->setQuery($query)->execute();
        if ((int) $this->db->getAffectedRows() !== 1) {
            throw new IdentityConflictException(IdentityConflictException::NOT_LINKED);
        }
    }

    /** Removes a user's Google link. An optional expected sub protects against races. */
    public function deleteByUser(int $userId, string $expectedSub = ''): void
    {
        $query = $this->db->getQuery(true)->delete($this->db->quoteName('#__googleauth_identities'))
            ->where($this->db->quoteName('user_id') . ' = ' . $userId);
        if ($expectedSub !== '') {
            $query->where($this->db->quoteName('google_sub') . ' = ' . $this->db->quote($expectedSub));
        }
        $this->db->setQuery($query)->execute();
        if ((int) $this->db->getAffectedRows() < 1) {
            throw new IdentityConflictException(IdentityConflictException::NOT_LINKED);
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
