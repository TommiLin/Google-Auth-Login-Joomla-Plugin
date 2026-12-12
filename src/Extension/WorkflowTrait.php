<?php
namespace Joomla\Plugin\System\Googleauth\Extension;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Plugin\System\Googleauth\Service\IdentityRepository;

trait WorkflowTrait
{
    private ?string $messageLanguage = null;

    private function pluginText(string $key): string
    {
        if ($this->messageLanguage === null || $this->messageLanguage === $this->getApplication()->getLanguage()->getTag()) {
            return Text::_($key);
        }
        return \Joomla\Plugin\System\Googleauth\Service\PluginMessages::get($key, $this->messageLanguage);
    }

    private function canAccessSite(\Joomla\CMS\User\User $user): bool
    {
        return $user->id > 0 && (int) $user->block !== 1 && $user->authorise('core.login.site')
            && (!(bool) $this->getApplication()->get('offline', false) || $user->authorise('core.login.offline'));
    }

    private function clearFailedLogin(): void
    {
        $app = $this->getApplication();
        $session = $app->getSession();
        $session->clear('user');
        $session->clear('googleauth.completion');
        $session->set('com_users.mfa_checked', 0);
        $app->loadIdentity(new \Joomla\CMS\User\User());
        $session->fork();
    }

    public function onUserAfterDelete(\Joomla\Event\EventInterface $event): void
    {
        $arguments = $event->getArguments();
        $success = method_exists($event, 'getDeletingResult') ? $event->getDeletingResult() : ($arguments[1] ?? false);
        if (!$success) {
            return;
        }
        $user = method_exists($event, 'getUser') ? $event->getUser() : ($arguments[0] ?? []);
        $db = $this->getDatabase();
        $db->setQuery($db->getQuery(true)->delete($db->quoteName('#__googleauth_identities'))
            ->where($db->quoteName('user_id') . ' = ' . (int) $user['id']))->execute();
    }

    private function identities(): IdentityRepository
    {
        return new IdentityRepository($this->getDatabase());
    }

    private function ttl(string $key, int $default): int
    {
        return max(1, min(120, (int) $this->params->get($key, $default))) * 60;
    }

    private function disableCaching(): void
    {
        $app = $this->getApplication();
        $app->allowCache(false);
        $app->set('caching', 0);
        $app->setHeader('Cache-Control', 'no-store, private, max-age=0', true);
        $app->setHeader('Pragma', 'no-cache', true);
        $app->setHeader('Referrer-Policy', 'same-origin', true);
    }

    public function onPageCacheSetCaching($event): void
    {
        $app = $this->getApplication();
        if ($app->isClient('site') && ($app->getSession()->get(self::PENDING_CONSENT_KEY)
            || $app->getSession()->get('googleauth.completion')
            || $app->input->getInt('googleauth_consent') === 1
            || ($app->input->getCmd('plugin') === 'googleauth' && $app->input->getCmd('option') === 'com_ajax'))) {
            if (method_exists($event, 'addResult')) {
                $event->addResult(false);
            } else {
                $event->setArgument('result', array_merge($event->getArgument('result', []), [false]));
            }
        }
    }

    private function safeReturnUrl(string $url): string
    {
        $root = Uri::root();
        $url = trim($url);
        if ($url === '' || preg_match('/[\\\\\x00-\x20]/', rawurldecode($url)) || str_starts_with($url, '//')) {
            return $root;
        }
        $base = parse_url($root);
        if (!preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
            $url = str_starts_with($url, '/')
                ? $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '') . $url
                : rtrim($root, '/') . '/' . $url;
        }
        $parts = parse_url($url);
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])
            || strtolower($parts['host'] ?? '') !== strtolower($base['host'] ?? '')
            || ($parts['scheme'] ?? '') !== ($base['scheme'] ?? '')
            || ($parts['port'] ?? null) !== ($base['port'] ?? null)) {
            return $root;
        }
        $path = rawurldecode($parts['path'] ?? '/');
        $basePath = rtrim($base['path'] ?? '', '/') . '/';
        if (!str_starts_with($path, $basePath) || preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $path)
            || str_starts_with($path, $basePath . 'administrator/')) {
            return $root;
        }
        $uri = new Uri($url);
        $uri->delVar('googleauth_consent');
        if ($uri->getVar('option') === 'com_ajax' && $uri->getVar('plugin') === 'googleauth') {
            return $root;
        }
        return $uri->toString();
    }

    private function assetUrl(string $file): string
    {
        return htmlspecialchars(rtrim(Uri::root(true), '/') . '/media/plg_system_googleauth/' . $file . '?v=1.10.3-backdrop-click', ENT_QUOTES, 'UTF-8');
    }

    private function startOauth(bool $link): void
    {
        $app = $this->getApplication();
        $this->loadLanguage();
        $source = $link ? $app->input->post : $app->input;
        $this->messageLanguage = \Joomla\Plugin\System\Googleauth\Service\PluginMessages::canonicalTag(
            $source->getString('googleauth_language', $app->getLanguage()->getTag())
        );
        $identity = $app->getIdentity();
        if ($link && (strtoupper($app->input->getMethod()) !== 'POST' || !Session::checkToken('post')
            || !$identity || !$this->canAccessSite($identity) || !$this->isMfaComplete())) {
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_SESSION'), 'warning');
            return;
        }
        if (!$link && $identity && $identity->id > 0) {
            $app->redirect($this->getProfileUrl());
            return;
        }
        $clientId = trim((string) $this->params->get('client_id'));
        $secret = trim((string) $this->params->get('client_secret'));
        if ($clientId === '' || $secret === '') {
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_CONFIG'), 'error');
            return;
        }
        $encoded = $link ? $app->input->post->getString('return', '') : $app->input->getString('return', '');
        $return = $this->safeReturnUrl((string) base64_decode($encoded, true));
        $state = bin2hex(random_bytes(32));
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $this->storeOauthState($state, [
            'return_url' => $return, 'link_user_id' => $link ? (int) $identity->id : 0,
            'verifier' => $verifier,
        ]);
        $prompt = ['select_account'];
        if ((bool) $this->params->get('force_google_consent', 1)) {
            $prompt[] = 'consent';
        }
        $app->redirect('https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => $clientId, 'redirect_uri' => $this->getCallbackUrl(),
            'response_type' => 'code', 'scope' => 'openid email profile', 'state' => $state,
            'prompt' => implode(' ', $prompt), 'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ], '', '&', PHP_QUERY_RFC3986));
    }

    private function isMfaComplete(): bool
    {
        $session = $this->getApplication()->getSession();
        return (int) $session->get('com_users.mfa_checked', 0) === 1
            && (int) $session->get('com_users.mandatory_mfa_setup', 0) === 0;
    }

    private function finishAccountLink(int $userId, string $sub, string $avatar, string $return): void
    {
        try {
            $user = $this->loadUser($userId);
            if (!$this->canAccessSite($user)) {
                throw new \RuntimeException('Account unavailable');
            }
            $this->identities()->assertAvailable($userId, $sub);
            if ((bool) $this->params->get('require_consent', 1) && !$this->hasAcceptedTerms($user)) {
                $this->beginConsent([
                    'user_id' => $userId, 'google_id' => $sub, 'avatar_url' => $avatar,
                    'renewal_reason' => $this->getRenewalReason($user), 'link_only' => true,
                ], $return);
                return;
            }
            $this->identities()->link($userId, $sub, null);
            $this->getApplication()->enqueueMessage($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_MSG_LINKED'), 'message');
            $this->getApplication()->redirect($return);
        } catch (\Throwable $e) {
            $this->log('warning', 'account_link', 'Could not link Google identity to user #' . $userId);
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_FAILED'), 'warning');
        }
    }

    private function consentDisplayUrl(string $return): string
    {
        if ((string) $this->params->get('consent_display', 'modal') === 'page') {
            return $this->getCallbackUrl() . '&task=consent';
        }
        $url = new Uri($this->safeReturnUrl($return));
        $url->setVar('googleauth_consent', 1);
        return $url->toString();
    }

    private function consentMarkup(array $pending, bool $standalone = false): string
    {
        $this->loadLanguage();
        if (!empty($pending['error_key'])) {
            $pending['error'] = $this->pluginText((string) $pending['error_key']);
        }
        $e = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $reason = $pending['renewal_reason'] ?? null;
        $prefix = match ($reason) {
            'terms' => 'RENEWAL_TERMS_', 'privacy' => 'RENEWAL_PRIVACY_',
            'both' => 'RENEWAL_BOTH_', default => '',
        };
        $title = $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_' . $prefix . 'TITLE');
        $description = $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_' . $prefix . 'DESCRIPTION');
        $link = function (string $param, string $key) use ($e): string {
            $url = $this->getConfiguredUrl($param);
            $label = $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_' . $key));
            return $url === '' ? $label : '<a href="' . $e($url) . '" target="_blank" rel="noopener noreferrer">' . $label . '</a>';
        };
        $privacy = $link('privacy_link', 'PRIVACY_LABEL');
        $terms = $link('terms_link', 'TERMS_LABEL');
        $checkbox = match ($reason) {
            'privacy' => sprintf($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_TERMS_CHECKBOX_PRIVACY_ONLY'), $privacy),
            'terms' => sprintf($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_TERMS_CHECKBOX_TERMS_ONLY'), $terms),
            default => sprintf($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_TERMS_CHECKBOX'), $privacy, $terms),
        };
        $action = $this->getCallbackUrl() . '&task=consent';
        $language = $this->messageLanguage ?? $this->getApplication()->getLanguage()->getTag();
        $direction = $this->messageLanguage !== null ? 'ltr' : ($this->getApplication()->getLanguage()->isRtl() ? 'rtl' : 'ltr');
        $blur = max(0, min(24, (int) $this->params->get('consent_blur', 8)));
        ob_start();
        include dirname(__DIR__, 2) . '/tmpl/consent.php';
        return (string) ob_get_clean();
    }

    private function injectPendingConsent(): bool
    {
        $app = $this->getApplication();
        if ($app->input->getInt('googleauth_consent') !== 1) {
            return false;
        }
        $this->loadLanguage();
        $this->disableCaching();
        $pending = (array) $app->getSession()->get(self::PENDING_CONSENT_KEY, []);
        if (empty($pending['token']) || time() - (int) ($pending['created_at'] ?? 0) > $this->ttl('consent_ttl', 15)
            || (!empty($pending['link_only']) && ((int) $app->getIdentity()->id !== (int) $pending['user_id'] || !$this->isMfaComplete()))
            || (empty($pending['link_only']) && $app->getIdentity()->id > 0)) {
            $app->getSession()->clear(self::PENDING_CONSENT_KEY);
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_CONSENT_EXPIRED'), 'warning');
            return true;
        }
        if (($pending['terms_version'] ?? '') !== $this->currentTermsVersion()
            || ($pending['privacy_version'] ?? '') !== $this->currentPrivacyVersion()) {
            $pending['terms_version'] = $this->currentTermsVersion();
            $pending['privacy_version'] = $this->currentPrivacyVersion();
            $pending['token'] = bin2hex(random_bytes(32));
            $pending['renewal_reason'] = 'both';
            $pending['error_key'] = 'PLG_SYSTEM_GOOGLEAUTH_ERR_DOCS_CHANGED';
            $app->getSession()->set(self::PENDING_CONSENT_KEY, $pending);
        }
        // A visitor may switch page language while the modal is open.
        $pending['language_tag'] = \Joomla\Plugin\System\Googleauth\Service\PluginMessages::canonicalTag($app->getLanguage()->getTag());
        $app->getSession()->set(self::PENDING_CONSENT_KEY, $pending);
        $body = $app->getBody();
        $markup = $this->consentMarkup($pending);
        $body = preg_replace_callback('#</body\s*>#i', static fn () => $markup . '</body>', $body, 1, $count);
        $app->setBody($count ? $body : $body . $markup);
        return true;
    }

    public function onAfterDispatch(): void
    {
        $app = $this->getApplication();
        $this->messageLanguage = null; // Normal page requests use their routed Joomla language.
        if (!$app->isClient('site') || $app->getDocument()->getType() !== 'html'
            || strtoupper($app->input->getMethod()) !== 'GET') {
            return;
        }
        $this->completeDeferredLogin();
    }

    private function completeDeferredLogin(): void
    {
        $app = $this->getApplication();
        $session = $app->getSession();
        $pending = $session->get('googleauth.completion');
        if (!is_array($pending)) {
            return;
        }
        $user = $app->getIdentity();
        if ((int) $user->id !== (int) $pending['user_id'] || time() - (int) $pending['created_at'] > 86400) {
            $session->clear('googleauth.completion');
            return;
        }
        if (!$this->canAccessSite($user) || (int) $user->guest !== 0) {
            $session->clear('googleauth.completion');
            return;
        }
        if (!$this->isMfaComplete() || !empty($user->requireReset)
            || ($app->input->getCmd('option') === 'com_users'
                && in_array($app->input->getCmd('view'), ['captive', 'methods', 'method'], true))) {
            return;
        }
        $this->loadLanguage();
        try {
            $limit = max(0, min(100, (int) $this->params->get('welcome_limit', 3)));
            $detailed = $this->identities()->claimWelcome((int) $user->id, $limit,
                $this->params->get('welcome_mode', 'limited') === 'always',
                $this->params->get('welcome_existing', 'detailed') === 'short');
            $message = $this->welcomeMessage($detailed);
            if (!empty($pending['consent'])) {
                $message = $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_MSG_CONSENT_ONLY') . ' ' . $message;
            }
            $app->enqueueMessage($message, 'message');
        } catch (\Throwable $e) {
            $this->log('warning', 'welcome', 'Could not update welcome counter');
            $app->enqueueMessage($this->welcomeMessage(false), 'message');
        }
        $session->clear('googleauth.completion');
    }

    private function welcomeMessage(bool $detailed): string
    {
        $language = \Joomla\Plugin\System\Googleauth\Service\WelcomeMessages::languageCode(
            $this->getApplication()->getLanguage()->getTag()
        );
        $name = 'welcome_' . ($detailed ? 'detailed_' : 'short_') . $language;
        $text = \Joomla\Plugin\System\Googleauth\Service\WelcomeMessages::resolve(
            $this->params->get($name, ''), $detailed, $language
        );
        // Joomla message layouts may render HTML; user-configured messages are plain text.
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function injectLinkPanel(): void
    {
        $app = $this->getApplication();
        $option = $app->input->getCmd('option');
        if (!$this->isMfaComplete() || !$this->canAccessSite($app->getIdentity()) || !in_array($option, ['com_users', 'com_comprofiler'], true)
            || ($option === 'com_users' && $app->input->getCmd('view') !== 'profile')
            || ($option === 'com_comprofiler' && !in_array($app->input->getCmd('task'), ['', 'userDetails', 'userdetails'], true))
            || ($app->input->getInt('user') > 0 && $app->input->getInt('user') !== (int) $app->getIdentity()->id)) {
            return;
        }
        $this->disableCaching();
        $this->loadLanguage();
        $e = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        try {
            $linked = $this->identities()->byUser((int) $app->getIdentity()->id);
        } catch (\Throwable $e) {
            $this->log('error', 'link_panel', 'Identity storage is unavailable');
            return;
        }
        $markup = '<section class="googleauth-link-panel" aria-label="Google"><p>';
        if ($linked) {
            $markup .= $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_MSG_ALREADY_LINKED')) . '</p>';
        } else {
            $markup .= $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_LINK_DESCRIPTION')) . '</p><form method="post" action="'
                . $e($this->getCallbackUrl() . '&task=link') . '"><input type="hidden" name="return" value="'
                . $e(base64_encode($this->safeReturnUrl(Uri::getInstance()->toString()))) . '">'
                . '<input type="hidden" name="' . $e(Session::getFormToken()) . '" value="1">'
                . '<input type="hidden" name="googleauth_language" value="' . $e($app->getLanguage()->getTag()) . '">'
                . '<button type="submit" class="btn btn-primary">' . $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_LINK_BUTTON')) . '</button></form>';
        }
        $markup .= '</section>';
        $app->setBody(preg_replace_callback('#</body\s*>#i', static fn () => $markup . '</body>', $app->getBody(), 1));
    }
}
