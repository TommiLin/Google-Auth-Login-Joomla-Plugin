<?php
namespace Joomla\Plugin\Authentication\Googleauthbridge\Extension;

defined('_JEXEC') or die;

use Joomla\CMS\Authentication\Authentication;
use Joomla\CMS\Event\User\AuthenticationEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Event\SubscriberInterface;
use Joomla\Event\Priority;

final class Googleauthbridge extends CMSPlugin implements SubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        if (version_compare(JVERSION, '5.0.0', '<')) {
            return []; // Joomla 4 uses onUserAuthenticate() directly.
        }
        return ['onUserAuthenticate' => ['authenticate', Priority::HIGH]];
    }

    public function authenticate(AuthenticationEvent $event): void
    {
        $this->verifyTicket($event->getCredentials(), $event->getAuthenticationResponse());
    }

    /** Joomla 4 calls this method directly rather than dispatching AuthenticationEvent. */
    public function onUserAuthenticate(array $credentials, array $options, &$response): void
    {
        $this->verifyTicket($credentials, $response);
    }

    private function verifyTicket(array $credentials, object $response): void
    {
        // Ordinary Joomla password / passkey authentication is completely unaffected.
        if (!isset($credentials['googleauth_ticket'])) {
            return;
        }
        $app = $this->getApplication();
        $session = $app->getSession();
        $pending = $session->get('googleauth.login_ticket');
        $session->clear('googleauth.login_ticket');
        $response->status = Authentication::STATUS_FAILURE;
        if (!$app->isClient('site') || !PluginHelper::isEnabled('system', 'googleauth')
            || !is_array($pending) || !is_string($credentials['googleauth_ticket'])
            || time() - (int) ($pending['created_at'] ?? 0) > 30
            || (string) ($pending['username'] ?? '') !== (string) ($credentials['username'] ?? '')
            || !hash_equals((string) ($pending['hash'] ?? ''), hash('sha256', $credentials['googleauth_ticket']))) {
            return;
        }
        $user = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById((int) $pending['user_id']);
        if ($user->id <= 0 || (int) $user->block === 1 || !$user->authorise('core.login.site')
            || ((bool) $app->get('offline', false) && !$user->authorise('core.login.offline'))
            || $user->username !== $pending['username']) {
            return;
        }
        $response->type = 'GoogleAuth';
        $response->username = $user->username;
        $response->email = $user->email;
        $response->fullname = $user->name;
        $response->error_message = '';
        $response->status = Authentication::STATUS_SUCCESS;
    }
}
