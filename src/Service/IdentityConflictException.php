<?php
namespace Joomla\Plugin\System\Googleauth\Service;

defined('_JEXEC') or die;

/** Raised when a Google identity operation conflicts with existing links. */
final class IdentityConflictException extends \RuntimeException
{
    public const GOOGLE_IN_USE = 'google_in_use';
    public const ACCOUNT_ALREADY_LINKED = 'account_already_linked';
    public const NOT_LINKED = 'not_linked';

    public function __construct(private string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }

    public function getReason(): string
    {
        return $this->reason;
    }
}
