<?php
namespace Joomla\Plugin\System\Googleauth\Extension;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserHelper;
use Joomla\Plugin\System\Googleauth\Service\IdentityConflictException;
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
            || $app->getSession()->get(self::PENDING_LINK_KEY)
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
        return htmlspecialchars(rtrim(Uri::root(true), '/') . '/media/plg_system_googleauth/' . $file . '?v=1.11.0', ENT_QUOTES, 'UTF-8');
    }

    /** Sends the user back to a validated local page (profile) or the home page. */
    private function redirectTo(string $url, string $message, string $type): void
    {
        $app = $this->getApplication();
        $app->enqueueMessage($message, $type);
        $app->redirect($this->safeReturnUrl($url));
    }

    /** Error destination for a consumed OAuth attempt: profile for link actions, home for login. */
    private function attemptReturn(array $attempt): string
    {
        if (!empty($attempt['link_user_id']) && !empty($attempt['return_url'])) {
            return $this->safeReturnUrl((string) $attempt['return_url']);
        }
        return Uri::root();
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
        $encoded = $link ? $app->input->post->getString('return', '') : $app->input->getString('return', '');
        $return = $this->safeReturnUrl((string) base64_decode($encoded, true));
        if ($link) {
            // The pending "sign in to link" prompt has done its job once the user starts linking.
            $app->getSession()->clear(self::PENDING_LINK_KEY);
            $this->beginOauthRedirect(true, (int) $identity->id, $return, 'link');
            return;
        }
        $this->beginOauthRedirect(false, 0, $return, 'login');
    }

    /** Stores a one-use OAuth state and redirects to Google. */
    private function beginOauthRedirect(bool $link, int $linkUserId, string $return, string $linkAction): void
    {
        $app = $this->getApplication();
        $clientId = trim((string) $this->params->get('client_id'));
        $secret = trim((string) $this->params->get('client_secret'));
        $destination = $link ? $this->safeReturnUrl($return) : Uri::root();
        if ($clientId === '' || $secret === '') {
            $this->redirectTo($destination, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_CONFIG'), 'error');
            return;
        }
        $return = $this->safeReturnUrl($return);
        $state = bin2hex(random_bytes(32));
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $this->storeOauthState($state, [
            'return_url' => $return,
            'link_user_id' => $link ? $linkUserId : 0,
            'link_action' => $link ? $linkAction : 'login',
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

    private function accountReturnUrl(): string
    {
        $encoded = $this->getApplication()->input->post->getString('return', '');
        $decoded = base64_decode($encoded, true);
        $url = $this->safeReturnUrl($decoded === false ? '' : $decoded);
        return $url === Uri::root() ? $this->safeReturnUrl($this->getProfileUrl()) : $url;
    }

    private function confirmCurrentPassword(User $user, string $password): bool
    {
        if ($password === '' || (string) $user->password === '') {
            return false;
        }
        try {
            return UserHelper::verifyPassword($password, (string) $user->password, (int) $user->id);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Handles explicit change/unlink actions posted from the profile account panel. */
    private function handleAccountAction(): void
    {
        $app = $this->getApplication();
        $this->loadLanguage();
        $identity = $app->getIdentity();
        if (strtoupper($app->input->getMethod()) !== 'POST' || !Session::checkToken('post')
            || !$identity || !$this->canAccessSite($identity) || !$this->isMfaComplete()) {
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_SESSION'), 'warning');
            return;
        }

        $return = $this->accountReturnUrl();
        $action = $app->input->post->getCmd('action', '');
        $userId = (int) $identity->id;
        try {
            $linked = $this->identities()->byUser($userId);
        } catch (\Throwable $e) {
            $this->log('error', 'account_action', 'Identity storage is unavailable');
            $this->redirectTo($return, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_FAILED'), 'error');
            return;
        }
        if (!$linked) {
            $this->redirectTo($return, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_MSG_NOT_LINKED'), 'message');
            return;
        }

        if ($action === 'unlink_google') {
            if ($app->input->post->getInt('confirm_ack', 0) !== 1) {
                $this->redirectTo($return, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_ACCOUNT_ACK'), 'warning');
                return;
            }
            $this->log('info', 'account_unlink', 'User #' . $userId . ' started Google re-authentication to unlink');
            $this->beginOauthRedirect(true, $userId, $return, 'unlink');
            return;
        }

        if ($action === 'change_google') {
            $this->log('info', 'account_relink', 'User #' . $userId . ' started Google re-authentication to change the link');
            $this->beginOauthRedirect(true, $userId, $return, 'replace_reauth');
            return;
        }

        if (!in_array($action, ['unlink_password', 'change_password'], true)) {
            $this->redirectTo($return, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_FAILED'), 'warning');
            return;
        }

        // Reload the account so the stored password hash is always available, even if the
        // session identity was rebuilt without it (for example after an MFA round trip).
        try {
            $passwordUser = $this->loadUser($userId);
        } catch (\Throwable $e) {
            $passwordUser = $identity;
        }
        if (!$this->confirmCurrentPassword($passwordUser, $app->input->post->getString('password', ''))) {
            $this->log('warning', 'account_confirm', 'Password confirmation failed for user #' . $userId);
            $this->redirectTo($return, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_ACCOUNT_PASSWORD'), 'warning');
            return;
        }

        if ($action === 'unlink_password') {
            try {
                $this->identities()->deleteByUser($userId, (string) $linked['google_sub']);
            } catch (IdentityConflictException $e) {
                $this->redirectTo($return, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_MSG_NOT_LINKED'), 'message');
                return;
            } catch (\Throwable $e) {
                $this->log('error', 'account_unlink', 'Could not unlink Google identity for user #' . $userId);
                $this->redirectTo($return, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_FAILED'), 'error');
                return;
            }
            $app->getSession()->clear(self::PENDING_LINK_KEY);
            $this->log('info', 'account_unlink', 'User #' . $userId . ' unlinked Google identity after password confirmation');
            $this->redirectTo($return, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_MSG_UNLINKED'), 'message');
            return;
        }

        // change_password: the password confirmation authorizes replacing the identity after Google succeeds.
        $app->getSession()->clear(self::PENDING_LINK_KEY);
        $this->log('info', 'account_relink', 'User #' . $userId . ' confirmed password to change the linked Google account');
        $this->beginOauthRedirect(true, $userId, $return, 'replace');
    }

    private function finishAccountLink(int $userId, string $sub, string $avatar, string $return, bool $replace = false): void
    {
        $destination = $this->safeReturnUrl($return);
        try {
            $user = $this->loadUser($userId);
            if (!$this->canAccessSite($user)) {
                throw new \RuntimeException('Account unavailable');
            }
            $current = $this->identities()->byUser($userId);
            if ($replace) {
                if (!$current) {
                    $replace = false;
                } elseif (hash_equals((string) $current['google_sub'], $sub)) {
                    $this->getApplication()->getSession()->clear(self::PENDING_LINK_KEY);
                    $this->redirectTo($destination, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_MSG_SAME_GOOGLE_LINKED'), 'message');
                    return;
                }
            }
            if ($replace) {
                $owner = $this->identities()->userIdForSub($sub);
                if ($owner > 0 && $owner !== $userId) {
                    throw new IdentityConflictException(IdentityConflictException::GOOGLE_IN_USE);
                }
            } else {
                $this->identities()->assertAvailable($userId, $sub);
            }
            if ((bool) $this->params->get('require_consent', 1) && !$this->hasAcceptedTerms($user)) {
                $this->beginConsent([
                    'user_id' => $userId, 'google_id' => $sub, 'avatar_url' => $avatar,
                    'renewal_reason' => $this->getRenewalReason($user), 'link_only' => true,
                    'replace_identity' => $replace,
                    'previous_sub' => $replace && $current ? (string) $current['google_sub'] : '',
                ], $return);
                return;
            }
            if ($replace) {
                $this->identities()->replace($userId, $sub, null, (string) $current['google_sub']);
                $this->log('info', 'account_link', 'Replaced Google identity for user #' . $userId);
                $messageKey = 'PLG_SYSTEM_GOOGLEAUTH_MSG_RELINKED';
            } else {
                $this->identities()->link($userId, $sub, null);
                $this->log('info', 'account_link', 'Linked Google identity to user #' . $userId);
                $messageKey = 'PLG_SYSTEM_GOOGLEAUTH_MSG_LINKED';
            }
            $this->getApplication()->getSession()->clear(self::PENDING_LINK_KEY);
            $this->redirectTo($destination, $this->pluginText($messageKey), 'message');
        } catch (IdentityConflictException $e) {
            $key = match ($e->getReason()) {
                IdentityConflictException::GOOGLE_IN_USE => 'PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_GOOGLE_IN_USE',
                IdentityConflictException::ACCOUNT_ALREADY_LINKED => 'PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_ACCOUNT_OTHER',
                default => 'PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_FAILED',
            };
            $this->log('warning', 'account_link', 'Google identity conflict for user #' . $userId . ': ' . $e->getReason());
            $this->redirectTo($destination, $this->pluginText($key), 'warning');
        } catch (\Throwable $e) {
            $this->log('warning', 'account_link', 'Could not link Google identity to user #' . $userId);
            $this->redirectTo($destination, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_FAILED'), 'warning');
        }
    }

    /** Completes unlink or "confirm with the linked Google before changing" re-authentication. */
    private function finishAccountConfirmation(int $userId, string $mode, string $sub, string $return): void
    {
        $destination = $this->safeReturnUrl($return);
        try {
            $user = $this->loadUser($userId);
            if (!$this->canAccessSite($user)) {
                throw new \RuntimeException('Account unavailable');
            }
            $current = $this->identities()->byUser($userId);
            if (!$current) {
                $this->redirectTo($destination, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_MSG_NOT_LINKED'), 'message');
                return;
            }
            if (!hash_equals((string) $current['google_sub'], $sub)) {
                $key = $mode === 'unlink'
                    ? 'PLG_SYSTEM_GOOGLEAUTH_ERR_UNLINK_GOOGLE_MISMATCH'
                    : 'PLG_SYSTEM_GOOGLEAUTH_ERR_CHANGE_GOOGLE_MISMATCH';
                $this->log('warning', 'account_' . $mode, 'Google re-authentication did not match the linked identity for user #' . $userId);
                $this->redirectTo($destination, $this->pluginText($key), 'warning');
                return;
            }
            if ($mode === 'unlink') {
                $this->identities()->deleteByUser($userId, $sub);
                $this->getApplication()->getSession()->clear(self::PENDING_LINK_KEY);
                $this->log('info', 'account_unlink', 'User #' . $userId . ' unlinked Google identity after Google re-authentication');
                $this->redirectTo($destination, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_MSG_UNLINKED'), 'message');
                return;
            }
            $this->log('info', 'account_relink', 'User #' . $userId . ' confirmed the linked Google account; starting replacement');
            $this->beginOauthRedirect(true, $userId, $destination, 'replace');
        } catch (\Throwable $e) {
            $this->log('error', 'account_confirm', 'Account confirmation failed for user #' . $userId . ': ' . get_class($e));
            $this->redirectTo($destination, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_ACCOUNT_CONFIRM_FAILED'), 'error');
        }
    }

    /**
     * Configured policy for linking Google to an existing unlinked account by matching email:
     * off = deny to everyone, no_admins = deny to Joomla administrators only, all = allow to everyone.
     */
    private function autoLinkMode(): string
    {
        $mode = (string) $this->params->get('auto_link_mode', 'off');
        return in_array($mode, ['no_admins', 'all'], true) ? $mode : 'off';
    }

    private function canAutoLinkAccount(User $user): bool
    {
        if ((int) $user->id <= 0) {
            return false;
        }

        return match ($this->autoLinkMode()) {
            'all' => true,
            'no_admins' => !$user->authorise('core.login.admin'),
            default => false,
        };
    }

    /**
     * Links and signs in an existing account when the verified Google email matches it exactly.
     * Linking waits for site consent acceptance when consent is required.
     */
    private function autoLinkExistingAccount(User $owner, string $sub, string $avatarUrl, string $returnUrl): void
    {
        $app = $this->getApplication();
        $userId = (int) $owner->id;
        if ($userId <= 0 || $sub === '') {
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_FAILED'), 'error');
            return;
        }
        if ((bool) $this->params->get('require_consent', 1) && !$this->hasAcceptedTerms($owner)) {
            $this->log('info', 'auto_link', 'Email matches user #' . $userId . '; linking after consent (' . $this->autoLinkMode() . ')');
            $this->beginConsent([
                'user_id' => $userId,
                'google_id' => $sub,
                'avatar_url' => $avatarUrl,
                'renewal_reason' => $this->getRenewalReason($owner),
                'auto_link' => true,
            ], $returnUrl);
            return;
        }

        try {
            $this->identities()->link($userId, $sub, null);
        } catch (IdentityConflictException $e) {
            $key = match ($e->getReason()) {
                IdentityConflictException::GOOGLE_IN_USE => 'PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_GOOGLE_IN_USE',
                IdentityConflictException::ACCOUNT_ALREADY_LINKED => 'PLG_SYSTEM_GOOGLEAUTH_ERR_EMAIL_LINKED_OTHER',
                default => 'PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_FAILED',
            };
            $this->log('warning', 'auto_link', 'Google identity conflict for user #' . $userId . ': ' . $e->getReason());
            $this->redirectHome($this->pluginText($key), 'warning');
            return;
        } catch (\Throwable $e) {
            $this->log('error', 'auto_link', 'Could not auto-link Google identity for user #' . $userId . ': ' . get_class($e));
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_FAILED'), 'error');
            return;
        }

        $app->getSession()->clear(self::PENDING_LINK_KEY);
        $this->log('info', 'auto_link', 'Linked Google identity to user #' . $userId . ' by matching email (' . $this->autoLinkMode() . ')');
        if (!$this->loginUser($owner)) {
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_LOGIN_DENIED'), 'error');
            return;
        }
        try {
            $this->syncCommunityBuilderUser($userId, $avatarUrl);
        } catch (\Throwable $e) {
            $this->log('error', 'cb_sync', 'CB profile sync failed for user #' . $userId . ': ' . get_class($e));
        }
        $app->enqueueMessage($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_MSG_AUTO_LINKED'), 'message');
        $this->redirectAfterLogin('', $returnUrl, false);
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

    /**
     * Stores the pending link and shows the "email belongs to an existing account" warning
     * as a blurred overlay (same style as the consent dialog) over the originating page.
     */
    private function beginPendingLink(User $user, string $email, string $sub, string $returnUrl): void
    {
        $app = $this->getApplication();
        $profileUrl = $this->safeReturnUrl($this->getProfileUrl());
        $sourceUrl = $this->safeReturnUrl($returnUrl);
        $app->getSession()->set(self::PENDING_LINK_KEY, [
            'user_id' => (int) $user->id,
            'google_sub' => $sub,
            'email' => $email,
            'return_url' => $profileUrl,
            'source_url' => $sourceUrl,
            'created_at' => time(),
            'language_tag' => $this->messageLanguage
                ?? \Joomla\Plugin\System\Googleauth\Service\PluginMessages::canonicalTag($app->getLanguage()->getTag()),
        ]);
        $target = new Uri($sourceUrl);
        $target->setVar('googleauth_link_required', 1);
        $app->redirect($target->toString());
    }

    private function linkRequiredMarkup(string $email, string $loginUrl, string $cancelUrl): string
    {
        $e = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $title = $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_LINK_REQUIRED_TITLE');
        $message = sprintf($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_LINK_REQUIRED_MESSAGE'), $email);
        $hint = $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_LINK_REQUIRED_HINT');
        $blur = max(0, min(24, (int) $this->params->get('consent_blur', 8)));
        ob_start();
        include dirname(__DIR__, 2) . '/tmpl/link_required.php';
        return (string) ob_get_clean();
    }

    /** Clears the pending link when the warning is dismissed and returns to the clean source page. */
    private function cancelPendingLink(): bool
    {
        $app = $this->getApplication();
        if ($app->input->getInt('googleauth_link_cancel') !== 1) {
            return false;
        }
        $session = $app->getSession();
        $pending = $session->get(self::PENDING_LINK_KEY);
        if (!is_array($pending)) {
            return false;
        }
        $session->clear(self::PENDING_LINK_KEY);
        $target = $this->safeReturnUrl((string) ($pending['source_url'] ?? ''));
        if ($target !== Uri::root()) {
            $app->redirect($target);
        }
        return true;
    }

    /** Injects the pending-link warning over the real page so the background can be blurred like consent. */
    private function injectLinkRequiredNotice(): bool
    {
        $app = $this->getApplication();
        if ($app->input->getInt('googleauth_link_required') !== 1) {
            return false;
        }
        $identity = $app->getIdentity();
        if ($identity && (int) $identity->id > 0) {
            return false;
        }
        $session = $app->getSession();
        $pending = $session->get(self::PENDING_LINK_KEY);
        if (!is_array($pending)
            || (int) ($pending['user_id'] ?? 0) <= 0
            || (string) ($pending['email'] ?? '') === ''
            || time() - (int) ($pending['created_at'] ?? 0) > $this->ttl('oauth_state_ttl', 10)) {
            if (is_array($pending)) {
                $session->clear(self::PENDING_LINK_KEY);
            }
            return false;
        }
        $this->disableCaching();
        $this->loadLanguage();
        $profileUrl = $this->safeReturnUrl((string) ($pending['return_url'] ?? ''));
        if ($profileUrl === Uri::root()) {
            $profileUrl = $this->safeReturnUrl($this->getProfileUrl());
        }
        $cancel = new Uri($this->safeReturnUrl((string) ($pending['source_url'] ?? '')));
        $cancel->setVar('googleauth_link_cancel', 1);
        $cancelUrl = $cancel->toString();
        $loginUrl = Route::_('index.php?option=com_users&view=login&return=' . base64_encode($profileUrl), false);
        $markup = $this->linkRequiredMarkup((string) $pending['email'], $loginUrl, $cancelUrl);
        $body = $app->getBody();
        $body = preg_replace_callback('#</body\s*>#i', static fn () => $markup . '</body>', $body, 1, $count);
        $app->setBody($count ? $body : $body . $markup);
        return true;
    }

    private function isOwnProfilePage(): bool
    {
        $app = $this->getApplication();
        $input = $app->input;
        $identity = $app->getIdentity();
        $userId = (int) $identity->id;
        // Reject foreign profiles even when they are addressed by username or a numeric ID.
        // A missing parameter means "my profile"; any present parameter must identify this user.
        foreach (['user', 'user_id', 'uid'] as $param) {
            $raw = trim((string) $input->getString($param, ''));
            if ($raw === '') {
                continue;
            }
            if (ctype_digit($raw)) {
                if ((int) $raw !== $userId) {
                    return false;
                }
            } elseif (strcasecmp($raw, (string) $identity->username) !== 0) {
                return false;
            }
        }
        $option = $input->getCmd('option');
        if ($option === 'com_users') {
            $view = strtolower($input->getCmd('view'));
            $task = strtolower($input->getCmd('task'));
            // Joomla links the profile editor as task=profile.edit (optionally with view=profile&layout=edit).
            return $view === 'profile' || in_array($task, ['profile', 'profile.edit'], true);
        }
        if ($option === 'com_comprofiler') {
            $view = strtolower($input->getCmd('view'));
            $task = strtolower($input->getCmd('task'));
            return in_array($view, ['', 'userprofile', 'userdetails'], true)
                && in_array($task, ['', 'userprofile', 'userdetails'], true);
        }
        return false;
    }

    /** Inserts markup before the matching closing tag of the first container matching the opening pattern. */
    private function insertIntoContainer(string $html, string $openPattern, string $markup): ?string
    {
        if (!preg_match($openPattern, $html, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $depth = 1;
        $offset = (int) $match[0][1] + strlen((string) $match[0][0]);
        while ($depth > 0 && preg_match('#<(/?)div\b[^>]*>#i', $html, $tag, PREG_OFFSET_CAPTURE, $offset)) {
            $tagText = (string) $tag[0][0];
            $tagPos = (int) $tag[0][1];
            if ($tag[1][0] === '/') {
                $depth--;
                if ($depth === 0) {
                    return substr($html, 0, $tagPos) . $markup . substr($html, $tagPos);
                }
            } elseif (!str_ends_with(rtrim($tagText), '/>')) {
                $depth++;
            }
            $offset = $tagPos + strlen($tagText);
        }
        return null;
    }

    private function placeAccountPanel(string $body, string $markup): string
    {
        $app = $this->getApplication();
        $option = $app->input->getCmd('option');
        $inserted = null;
        if ($option === 'com_users') {
            $task = strtolower($app->input->getCmd('task'));
            $edit = strtolower($app->input->getCmd('layout')) === 'edit' || $task === 'profile.edit';
            $pattern = $edit
                ? "#<div\\b[^>]*\\bclass\\s*=\\s*([\"'])(?=[^\"']*\\bcom-users-profile__edit(?![\\w-]))[^\"']*\\1[^>]*>#i"
                : "#<div\\b[^>]*\\bclass\\s*=\\s*([\"'])(?=[^\"']*\\bcom-users-profile(?![\\w-]))[^\"']*\\1[^>]*>#i";
            $inserted = $this->insertIntoContainer($body, $pattern, $markup);
        } elseif ($option === 'com_comprofiler') {
            $edit = in_array(strtolower($app->input->getCmd('view')), ['userdetails'], true)
                || in_array(strtolower($app->input->getCmd('task')), ['userdetails'], true);
            $pattern = $edit
                ? "#<div\\b[^>]*\\bclass\\s*=\\s*([\"'])(?=[^\"']*\\bcbEditProfile(?![\\w-]))[^\"']*\\1[^>]*>#i"
                : "#<div\\b[^>]*\\bclass\\s*=\\s*([\"'])(?=[^\"']*\\bcbProfile(?![\\w-]))[^\"']*\\1[^>]*>#i";
            $inserted = $this->insertIntoContainer($body, $pattern, $markup);
        }
        if ($inserted !== null) {
            return $inserted;
        }
        $fallback = preg_replace_callback('#</body\s*>#i', static fn () => $markup . '</body>', $body, 1, $count);
        return $count ? $fallback : $body . $markup;
    }

    private function injectLinkPanel(): void
    {
        $app = $this->getApplication();
        if (!$this->isMfaComplete() || !$this->canAccessSite($app->getIdentity()) || !$this->isOwnProfilePage()) {
            return;
        }
        $this->disableCaching();
        $this->loadLanguage();
        $e = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $userId = (int) $app->getIdentity()->id;
        try {
            $linked = $this->identities()->byUser($userId);
        } catch (\Throwable $e) {
            $this->log('error', 'link_panel', 'Identity storage is unavailable');
            return;
        }

        $session = $app->getSession();
        $pending = $session->get(self::PENDING_LINK_KEY);
        if (is_array($pending)) {
            $valid = (int) ($pending['user_id'] ?? 0) === $userId
                && time() - (int) ($pending['created_at'] ?? 0) <= $this->ttl('oauth_state_ttl', 10)
                && (string) ($pending['email'] ?? '') !== '';
            if (!$valid || $linked) {
                $session->clear(self::PENDING_LINK_KEY);
                $pending = null;
            }
        }

        $return = $this->safeReturnUrl(Uri::getInstance()->toString());
        $encodedReturn = base64_encode($return);
        $token = Session::getFormToken();
        $languageTag = $app->getLanguage()->getTag();
        $linkUrl = $this->getCallbackUrl() . '&task=link';
        $accountUrl = $this->getCallbackUrl() . '&task=account';
        $logo = '<svg class="googleauth-account-panel__logo" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48" aria-hidden="true">'
            . '<path fill="#EA4335" d="M24 9.5c3.54 0 6.72 1.22 9.22 3.61l6.9-6.9C35.9 2.3 30.4 0 24 0 14.64 0 6.56 5.38 2.56 13.22l8.04 6.24C12.53 13.52 17.8 9.5 24 9.5z"/>'
            . '<path fill="#4285F4" d="M46.98 24.55c0-1.57-.14-3.08-.4-4.55H24v9.09h12.94c-.56 2.98-2.24 5.5-4.77 7.18l7.73 6C44.4 38.1 46.98 31.84 46.98 24.55z"/>'
            . '<path fill="#FBBC05" d="M10.6 28.54A14.5 14.5 0 0 1 9.5 24c0-1.58.39-3.08 1.1-4.54l-8.04-6.24A23.95 13.22 0 0 0 0 24c0 3.87.93 7.52 2.56 10.78l8.04-6.24z"/>'
            . '<path fill="#34A853" d="M24 48c6.48 0 11.92-2.14 15.9-5.82l-7.73-6c-2.15 1.45-4.9 2.32-8.17 2.32-6.2 0-11.47-4.02-13.4-9.46l-8.04 6.24C6.56 42.62 14.64 48 24 48z"/></svg>';

        $markup = '<section class="googleauth-account-panel" aria-labelledby="googleauth-account-title">'
            . '<div class="googleauth-account-panel__header">' . $logo
            . '<h2 id="googleauth-account-title" class="googleauth-account-panel__title">'
            . $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_PANEL_TITLE')) . '</h2></div>';

        if ($linked) {
            $manageHidden = '<input type="hidden" name="return" value="' . $e($encodedReturn) . '">'
                . '<input type="hidden" name="' . $e($token) . '" value="1">';
            $markup .= '<p class="googleauth-account-panel__status"><span class="googleauth-account-panel__dot" aria-hidden="true"></span>'
                . $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_MSG_ALREADY_LINKED')) . '</p>'
                . '<p class="googleauth-account-panel__desc">' . $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_LINKED_DESCRIPTION')) . '</p>'
                . '<details class="googleauth-account-panel__manage"><summary>'
                . $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_MANAGE_BUTTON')) . '</summary>'
                . '<div class="googleauth-account-panel__manage-body">'
                . '<p class="googleauth-account-panel__hint">' . $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_MANAGE_HINT')) . '</p>'
                . '<form method="post" action="' . $e($accountUrl) . '" class="googleauth-account-form">' . $manageHidden
                . '<div class="googleauth-account-field"><label for="googleauth-account-password">'
                . $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_PASSWORD_LABEL')) . '</label>'
                . '<input type="password" id="googleauth-account-password" name="password" autocomplete="current-password" required></div>'
                . '<div class="googleauth-account-panel__actions">'
                . '<button type="submit" name="action" value="change_password" class="googleauth-btn googleauth-btn--primary">'
                . $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_CHANGE_BUTTON')) . '</button>'
                . '<button type="submit" name="action" value="unlink_password" class="googleauth-btn googleauth-btn--danger-outline">'
                . $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_UNLINK_BUTTON')) . '</button></div></form>'
                . '<hr class="googleauth-account-divider">'
                . '<p class="googleauth-account-panel__hint">' . $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_OR_CONFIRM_GOOGLE')) . '</p>'
                . '<div class="googleauth-account-reauth">'
                . '<form method="post" action="' . $e($accountUrl) . '" class="googleauth-account-form">' . $manageHidden
                . '<button type="submit" name="action" value="change_google" class="googleauth-btn googleauth-btn--secondary">'
                . $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_CONFIRM_GOOGLE_CHANGE_BUTTON')) . '</button></form>'
                . '<form method="post" action="' . $e($accountUrl) . '" class="googleauth-account-form googleauth-account-form--unlink">' . $manageHidden
                . '<label class="googleauth-account-check"><input type="checkbox" name="confirm_ack" value="1" required>'
                . '<span>' . $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_UNLINK_ACK_LABEL')) . '</span></label>'
                . '<button type="submit" name="action" value="unlink_google" class="googleauth-btn googleauth-btn--danger-outline">'
                . $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_CONFIRM_GOOGLE_UNLINK_BUTTON')) . '</button></form>'
                . '</div>'
                . '<p class="googleauth-account-panel__hint googleauth-account-panel__warning">'
                . $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_UNLINK_WARNING')) . '</p>'
                . '</div></details>';
        } else {
            $formAttrs = ' method="post" action="' . $e($linkUrl) . '" class="googleauth-account-form"';
            if ($pending) {
                $notice = sprintf($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_PENDING_LINK_NOTICE'), (string) $pending['email']);
                $markup .= '<p class="googleauth-account-panel__notice" role="status">' . $e($notice) . '</p>';
                $formAttrs .= ' data-googleauth-autostart="1"';
            }
            $markup .= '<p class="googleauth-account-panel__desc">'
                . $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_LINK_DESCRIPTION')) . '</p>'
                . '<form' . $formAttrs . '>'
                . '<input type="hidden" name="return" value="' . $e($encodedReturn) . '">'
                . '<input type="hidden" name="' . $e($token) . '" value="1">'
                . '<input type="hidden" name="googleauth_language" value="' . $e($languageTag) . '">'
                . '<button type="submit" class="googleauth-btn googleauth-btn--primary">'
                . $e($this->pluginText($pending ? 'PLG_SYSTEM_GOOGLEAUTH_CONTINUE_LINK_BUTTON' : 'PLG_SYSTEM_GOOGLEAUTH_LINK_BUTTON'))
                . '</button></form>';
        }
        $markup .= '</section>';

        $assets = '<link rel="stylesheet" href="' . $this->assetUrl('css/account.css') . '">'
            . '<script defer src="' . $this->assetUrl('js/account.js') . '"></script>';
        $body = $app->getBody();
        $body = preg_replace_callback('#</head\s*>#i', static fn () => $assets . '</head>', $body, 1, $count);
        if (!$count) {
            $body = $assets . $body;
        }
        $app->setBody($this->placeAccountPanel($body, $markup));
    }
}
