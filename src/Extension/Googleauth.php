<?php
/**
 * @package     Joomla.Plugin
 * @subpackage  System.googleauth
 *
 * @copyright   Copyright (C) 2026 TommiLin. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Plugin\System\Googleauth\Extension;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Mail\MailerFactoryInterface;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\CMS\User\UserHelper;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Plugin\System\Googleauth\Service\IdentityConflictException;
use Joomla\Plugin\System\Googleauth\Service\IdentityRepository;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Event\SubscriberInterface;

class Googleauth extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;
    use WorkflowTrait;
    use CommunityBuilderTrait;

    private const STATE_KEY = 'googleauth.oauth_state';
    private const PENDING_CONSENT_KEY = 'googleauth.pending_consent';
    private const PENDING_LINK_KEY = 'googleauth.pending_link';
    private const GOOGLE_SUB_PARAM = 'googleauth_sub';
    private const PRIVACY_PARAM = 'google_privacy_accepted';
    private const MAX_STATES = 10;
    private const MAX_AVATAR_BYTES = 3 * 1024 * 1024; // 3 MB
    // Fallback only — the real values live in the plugin's terms_version /
    // privacy_version params so an admin can force re-consent by bumping
    // them, with no code deploy.
    private const DEFAULT_DOC_VERSION = '2026-07-23';

    /** @var bool|null cached result of the Community Builder table check */
    private ?bool $cbAvailable = null;
    private static bool $loggerRegistered = false;
    private string $stateFailure = 'missing';

    public static function getSubscribedEvents(): array
    {
        return [
            'onAfterInitialise' => 'onAfterInitialise',
            'onAfterRender' => 'onAfterRender',
            'onAfterDispatch' => 'onAfterDispatch',
            'onUserAfterDelete' => 'onUserAfterDelete',
            'onPageCacheSetCaching' => 'onPageCacheSetCaching',
        ];
    }

    public function onAfterInitialise(): void
    {
        $app = $this->getApplication();
        $input = $app->input;
        if (!$app->isClient('site')) {
            return;
        }
        if ($this->cancelPendingLink()) {
            return;
        }
        if ($app->getSession()->get(self::PENDING_CONSENT_KEY)
            || $app->getSession()->get(self::PENDING_LINK_KEY)
            || $app->getSession()->get('googleauth.completion')) {
            $this->disableCaching();
        }

        if (
            $input->getCmd('option') === 'com_ajax'
            && $input->getCmd('plugin') === 'googleauth'
            && $input->getCmd('group') === 'system'
        ) {
            $this->handleGoogleCallback();
        }
    }

    public function onAfterRender(): void
    {
        $app = $this->getApplication();
        $this->messageLanguage = null;

        if (!$app->isClient('site') || $app->getDocument()->getType() !== 'html') {
            return;
        }
        if ($this->injectPendingConsent()) {
            return;
        }
        if ($this->injectLinkRequiredNotice()) {
            return;
        }
        $user = $app->getIdentity();
        if ($user && $user->id > 0) {
            $this->injectLinkPanel();
            return;
        }

        $clientId = trim((string) $this->params->get('client_id'));
        if ($clientId === '') {
            return;
        }

        // Add buttons only to complete HTML responses, not JReviews fragments.
        $input = $app->input;
        $isAjaxRequest = $input->getCmd('format') === 'ajax'
            || $input->getCmd('option') === 'com_ajax'
            || strtolower($input->server->getString('HTTP_X_REQUESTED_WITH', '')) === 'xmlhttprequest';

        if ($isAjaxRequest) {
            return;
        }

        $body = $app->getBody();

        // Rendering the button never creates an OAuth state or starts its expiry timer.
        $loginSurfacePattern = '#(?:<form\b[^>]*(?:cbLoginForm|mod-login|login-form|com_comprofiler|jrForm)[^>]*>|<div\b[^>]*(?:jrLoginBox|jrLoginForm|jr-login-form)[^>]*>)#is';

        // Any form that posts the standard Joomla login task (hidden task=user.login) is a login form too:
        // this covers the component's own login page and templates without the class names above.
        $loginTaskPattern = '#<input\b[^>]*name=["\']task["\'][^>]*value=["\']user\.login["\'][^>]*>|<input\b[^>]*value=["\']user\.login["\'][^>]*name=["\']task["\'][^>]*>#is';

        if (!preg_match($loginSurfacePattern, $body) && !preg_match($loginTaskPattern, $body)) {
            return;
        }

        $returnUrl = $this->safeReturnUrl(Uri::getInstance()->toString(['scheme', 'host', 'port', 'path', 'query']));
        $googleUrl = $this->getCallbackUrl() . '&task=start&return=' . rawurlencode(base64_encode($returnUrl))
            . '&googleauth_language=' . rawurlencode($app->getLanguage()->getTag());

        $this->loadLanguage();
        $buttonText = $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_LOGIN_BUTTON');

        // Color schemes from Google's Sign in with Google branding guidelines
        // (Supported button modes: Light, Dark, Neutral). The "G" logo keeps its brand colors.
        $buttonThemes = [
            'light'   => ['bg' => '#FFFFFF', 'border' => '1px solid #747775', 'color' => '#1F1F1F'],
            // The look the button had before the guideline schemes: light-gray border and the
            // original hover (the base .google-login-btn:hover rule, no scheme override).
            'classic' => ['bg' => '#FFFFFF', 'border' => '1px solid #dadce0', 'color' => '#3c4043'],
            'dark'    => ['bg' => '#131314', 'border' => '1px solid #8E918F', 'color' => '#E3E3E3'],
            'neutral' => ['bg' => '#F2F2F2', 'border' => '0', 'color' => '#1F1F1F'],
        ];
        $buttonTheme = (string) $this->params->get('button_theme', 'light');
        if (!isset($buttonThemes[$buttonTheme])) {
            $buttonTheme = 'light';
        }
        $themeColors = $buttonThemes[$buttonTheme];

        // Button type / shape (Google's "Supported button modes": standard or icon-only,
        // pill/round or rectangular/square) and the optional "copy the login form's
        // submit button style" mode.
        $isIconOnly = (string) $this->params->get('button_type', 'standard') === 'icon';
        $isPill = (string) $this->params->get('button_shape', 'rectangular') === 'pill';
        $matchSubmit = (bool) $this->params->get('match_submit_style', 0);

        $iconAlignMap = ['left' => 'flex-start', 'center' => 'center', 'right' => 'flex-end'];
        $iconAlign = (string) $this->params->get('icon_align', 'left');
        if (!isset($iconAlignMap[$iconAlign])) {
            $iconAlign = 'left';
        }

        $containerStyle = 'flex-basis:100%;width:100%;margin-top:12px;clear:both;'
            . ($isIconOnly ? 'display:flex;justify-content:' . $iconAlignMap[$iconAlign] . ';' : '');
        $matchIconHeight = (bool) $this->params->get('icon_match_height', 1);
        $containerAttrs = ($matchSubmit ? ' data-match-submit="1"' : '')
            . ($isIconOnly && $matchIconHeight ? ' data-match-height="1"' : '');

        $layoutStyle = 'display:flex;align-items:center;justify-content:center;gap:12px;box-sizing:border-box;text-decoration:none;';

        if ($matchSubmit) {
            // Look and hover come from the CSS classes copied from the submit button by the
            // injected script, so no colors/border/radius/hover rules are applied here.
            $linkClass = 'google-login-btn-match';
            // Icon-only: a 40x40 square without the template's side padding (the script makes it
            // as tall as the submit button when "match icon height" is on).
            $linkStyle = $layoutStyle . ($isIconOnly ? 'width:40px;height:40px;padding:0;' : 'width:100%;');
        } else {
            $linkClass = 'google-login-btn google-login-btn--' . $buttonTheme
                . ' google-login-btn--' . ($isPill ? 'pill' : 'rectangular');
            $linkStyle = $layoutStyle
                . ($isIconOnly ? 'width:40px;height:40px;padding:0;' : 'width:100%;min-height:40px;padding:10px 16px;')
                . 'background:' . $themeColors['bg'] . ';border:' . $themeColors['border'] . ';'
                . 'border-radius:' . ($isPill ? '999px' : '4px') . ';'
                . 'color:' . $themeColors['color'] . ';font:inherit;font-weight:500;line-height:1.4;';
        }

        $buttonLabel = htmlspecialchars($buttonText, ENT_QUOTES, 'UTF-8');

        $buttonHtml = '<div class="google-auth-container"' . $containerAttrs . ' style="' . $containerStyle . '">'
          . '<a href="' . htmlspecialchars($googleUrl, ENT_QUOTES, 'UTF-8') . '" class="' . $linkClass . '" '
             . ($isIconOnly ? 'aria-label="' . $buttonLabel . '" title="' . $buttonLabel . '" ' : '')
             . 'style="' . $linkStyle . '">'
             . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48" width="18" height="18" aria-hidden="true">'
             . '<path fill="#EA4335" d="M24 9.5c3.54 0 6.72 1.22 9.22 3.61l6.9-6.9C35.9 2.3 30.4 0 24 0 14.64 0 6.56 5.38 2.56 13.22l8.04 6.24C12.53 13.52 17.8 9.5 24 9.5z"/>'
             . '<path fill="#4285F4" d="M46.98 24.55c0-1.57-.14-3.08-.4-4.55H24v9.09h12.94c-.56 2.98-2.24 5.5-4.77 7.18l7.73 6C44.4 38.1 46.98 31.84 46.98 24.55z"/>'
             . '<path fill="#FBBC05" d="M10.6 28.54A14.5 14.5 0 0 1 9.5 24c0-1.58.39-3.08 1.1-4.54l-8.04-6.24A23.95 13.22 0 0 0 0 24c0 3.87.93 7.52 2.56 10.78l8.04-6.24z"/>'
             . '<path fill="#34A853" d="M24 48c6.48 0 11.92-2.14 15.9-5.82l-7.73-6c-2.15 1.45-4.9 2.32-8.17 2.32-6.2 0-11.47-4.02-13.4-9.46l-8.04 6.24C6.56 42.62 14.64 48 24 48z"/>'
             . '</svg>'
             . ($isIconOnly ? '' : '<span>' . $buttonLabel . '</span>')
             . '</a></div>';

        $hoverCss = '<link rel="stylesheet" href="' . $this->assetUrl('css/buttons.css') . '">';
        $injectionScript = '<script defer src="' . $this->assetUrl('js/buttons.js')
            . '" data-googleauth-button="' . htmlspecialchars($buttonHtml, ENT_QUOTES, 'UTF-8') . '"></script>';

        $body = stripos($body, '</head>') !== false
            ? str_replace('</head>', $hoverCss . '</head>', $body)
            : $hoverCss . $body;

        $body = stripos($body, '</body>') !== false
            ? str_replace('</body>', $injectionScript . '</body>', $body)
            : $body . $injectionScript;

        $app->setBody($body);
    }

    private function handleGoogleCallback(): void
    {
        $this->disableCaching();
        $task = $this->getApplication()->input->getCmd('task');
        if ($task === 'account') {
            $this->handleAccountAction();
            return;
        }
        if ($task === 'start' || $task === 'link') {
            $this->startOauth($task === 'link');
            return;
        }
        if ($task === 'consent') {
            $this->handleConsent();
            return;
        }
        $this->loadLanguage();
        $app = $this->getApplication();
        $input = $app->input;
        $session = $app->getSession();
        $code = $input->getString('code', '');
        $state = $input->getString('state', '');

        $attempt = $state !== '' ? $this->consumeOauthState($state) : null;
        if ($attempt === null) {
            $this->log('warning', 'oauth_callback', 'OAuth state ' . $this->stateFailure);
            $key = $this->stateFailure === 'expired' ? 'ERR_STATE_EXPIRED' : 'ERR_STATE_MISSING';
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_' . $key), 'warning');
            return;
        }
        $returnUrl = $this->safeReturnUrl((string) ($attempt['return_url'] ?? ''));
        $attemptReturn = $this->attemptReturn($attempt);
        $oauthError = $input->getString('error', '');
        if ($oauthError !== '') {
            $safeError = preg_match('/^[a-z_]{1,64}$/D', $oauthError) ? $oauthError : 'unknown';
            $this->log('warning', 'oauth_callback', 'Google authorization error: ' . $safeError);
            $key = $oauthError === 'access_denied' ? 'ERR_CANCELLED' : 'ERR_GOOGLE';
            $this->redirectTo($attemptReturn, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_' . $key), 'warning');
            return;
        }
        if ($code === '') {
            $this->redirectTo($attemptReturn, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_STATE'), 'warning');
            return;
        }
        $identity = $app->getIdentity();
        $linkUserId = (int) ($attempt['link_user_id'] ?? 0);
        if (($linkUserId > 0 && (!$identity || (int) $identity->id !== $linkUserId || !$this->isMfaComplete()))
            || ($linkUserId === 0 && $identity && $identity->id > 0)) {
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_ACCOUNT_MISMATCH'), 'warning');
            return;
        }

        $clientId = trim((string) $this->params->get('client_id'));
        $clientSecret = trim((string) $this->params->get('client_secret'));

        if ($clientId === '' || $clientSecret === '') {
            $this->log('error', 'oauth_callback', 'Missing client_id or client_secret configuration');
            $this->redirectTo($attemptReturn, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_CONFIG'), 'error');
            return;
        }

        try {
            $http = HttpFactory::getHttp();
            $tokenRequest = http_build_query([
                'code' => $code,
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'redirect_uri' => $this->getCallbackUrl(),
                'grant_type' => 'authorization_code',
                'code_verifier' => (string) $attempt['verifier'],
            ], '', '&', PHP_QUERY_RFC3986);
            $tokenResponse = $http->post('https://oauth2.googleapis.com/token', $tokenRequest, [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Accept' => 'application/json',
            ]);
            $tokenData = json_decode($tokenResponse->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->log('error', 'token_exchange', 'Transport/JSON error: ' . get_class($e));
            $this->redirectTo($attemptReturn, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_CONNECT'), 'error');
            return;
        }

        if (!$this->isSuccessfulResponse($tokenResponse) || empty($tokenData['access_token'])) {
            $this->log(
                'warning',
                'token_exchange',
                'Rejected, HTTP ' . (method_exists($tokenResponse, 'getStatusCode') ? $tokenResponse->getStatusCode() : ($tokenResponse->code ?? 0))
                . ': ' . (string) ($tokenData['error'] ?? 'unknown')
            );
            $this->redirectTo($attemptReturn, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_TOKEN_REJECTED'), 'error');
            return;
        }

        try {
            $profileResponse = $http->get(
                'https://openidconnect.googleapis.com/v1/userinfo',
                ['Authorization' => 'Bearer ' . $tokenData['access_token'], 'Accept' => 'application/json']
            );
            $profile = json_decode($profileResponse->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->log('error', 'userinfo_fetch', 'Transport/JSON error: ' . get_class($e));
            $this->redirectTo($attemptReturn, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_PROFILE_FETCH'), 'error');
            return;
        }

        if (!$this->isSuccessfulResponse($profileResponse)) {
            $this->log(
                'warning',
                'userinfo_fetch',
                'Rejected, HTTP ' . (method_exists($profileResponse, 'getStatusCode') ? $profileResponse->getStatusCode() : ($profileResponse->code ?? 0))
            );
            $this->redirectTo($attemptReturn, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_PROFILE_REJECTED'), 'error');
            return;
        }

        $email = strtolower(trim((string) ($profile['email'] ?? '')));
        $googleId = trim((string) ($profile['sub'] ?? ''));
        $emailVerified = ($profile['email_verified'] ?? false) === true;
        $avatarUrl = trim((string) ($profile['picture'] ?? ($profile['image'] ?? '')));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !$emailVerified || $googleId === '') {
            $this->log('warning', 'userinfo_fetch', 'Email unverified or missing sub claim');
            $this->redirectTo($attemptReturn, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_EMAIL_UNVERIFIED'), 'error');
            return;
        }

        $linkAction = (string) ($attempt['link_action'] ?? 'login');
        if (!in_array($linkAction, ['link', 'replace', 'unlink', 'replace_reauth'], true)) {
            $linkAction = 'link';
        }
        if ($linkUserId > 0) {
            if ($linkAction === 'unlink' || $linkAction === 'replace_reauth') {
                $this->finishAccountConfirmation($linkUserId, $linkAction, $googleId, $returnUrl);
            } else {
                $this->finishAccountLink($linkUserId, $googleId, $avatarUrl, $returnUrl, $linkAction === 'replace');
            }
            return;
        }

        try {
            $result = $this->resolveGoogleAccount($email, $googleId);
        } catch (\Throwable $e) {
            $this->log('error', 'resolve_account', get_class($e));
            $this->redirectTo($attemptReturn, $this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_PREPARE_USER'), 'error');
            return;
        }

        if ($result['type'] === 'link_required') {
            $owner = $result['user'];
            if (!$this->canAccessSite($owner)) {
                $key = (bool) $app->get('offline', false) ? 'ERR_OFFLINE' : 'ERR_LOGIN_DENIED';
                $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_' . $key), 'warning');
                return;
            }
            if ($this->canAutoLinkAccount($owner)) {
                if (PluginHelper::isEnabled('authentication', 'googleauthbridge')) {
                    $this->log('info', 'resolve_account', 'Email matches user #' . $owner->id . ' with no Google link; auto-link allowed (' . $this->autoLinkMode() . ')');
                    $this->autoLinkExistingAccount($owner, $googleId, $avatarUrl, $returnUrl);
                    return;
                }
                $this->log('warning', 'resolve_account', 'Auto-link skipped for user #' . $owner->id . ': authentication bridge is disabled');
            }
            $reason = $this->autoLinkMode() === 'no_admins'
                ? 'auto-link is forbidden for administrator accounts'
                : 'auto-link denied for everyone';
            $this->log('info', 'resolve_account', 'Email matches user #' . $owner->id . ' with no Google link; local sign-in required (' . $reason . ')');
            $this->beginPendingLink($owner, $email, $googleId, $returnUrl);
            return;
        }

        if ($result['type'] === 'other_google') {
            $this->log('warning', 'resolve_account', 'Email matches user #' . $result['user']->id . ', which is linked to a different Google account');
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_EMAIL_LINKED_OTHER'), 'error');
            return;
        }

        if ($result['type'] === 'ambiguous_email') {
            $this->log('error', 'resolve_account', 'Multiple user accounts share the verified Google email');
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_EMAIL_AMBIGUOUS'), 'error');
            return;
        }

        if (($result['type'] === 'new' && (bool) $app->get('offline', false))
            || ($result['type'] === 'existing' && !$this->canAccessSite($result['user']))) {
            $key = (bool) $app->get('offline', false) ? 'ERR_OFFLINE' : 'ERR_LOGIN_DENIED';
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_' . $key), 'warning');
            return;
        }

        if ($result['type'] === 'existing' && !$result['requiresConsent']) {
            if (!$this->loginUser($result['user'])) {
                $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_LOGIN_DENIED'), 'error');
                return;
            }

            // Consent was already given in a previous session — this is an ordinary
            // repeat login, so refreshing the CB profile/avatar here is fine and matches
            // the original plugin's behaviour. (The "no CB before consent" rule is about
            // the very first Accept, not routine subsequent logins.)
            try {
                $this->syncCommunityBuilderUser((int) $result['user']->id, $avatarUrl);
            } catch (\Throwable $e) {
                $this->log('error', 'cb_sync', 'CB profile sync failed for user #' . $result['user']->id . ': ' . get_class($e));
            }

            $this->log('info', 'login', 'User #' . $result['user']->id . ' logged in');
            $this->redirectAfterLogin('', $returnUrl, false);
            return;
        }

        if ($result['type'] === 'existing') {
            $this->beginConsent([
                'user_id' => (int) $result['user']->id,
                'google_id' => $googleId,
                'avatar_url' => $avatarUrl,
                'renewal_reason' => $result['renewalReason'],
            ], $returnUrl);
            return;
        }

        // New user: nothing has been created yet. Only their raw profile data travels via session.
        $newUserData = [
            'email' => $email,
            'name' => (string) ($profile['name'] ?? ''),
            'googleId' => $googleId,
            'avatarUrl' => $avatarUrl,
        ];

        if (!$result['requiresConsent']) {
            try {
                $user = $this->createGoogleUser($newUserData);
            } catch (\Throwable $e) {
                $this->log('error', 'create_user', get_class($e));
                $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_PREPARE_USER'), 'error');
                return;
            }

            if (!$this->loginUser($user)) {
                $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_LOGIN_DENIED'), 'error');
                return;
            }

            $this->log('info', 'login', 'User #' . $user->id . ' logged in (consent not required)');
            $this->redirectAfterLogin('', $returnUrl, true);
            return;
        }

        $this->beginConsent(['user_id' => 0, 'new_user' => $newUserData], $returnUrl);
    }

    /**
     * Look up the Google account without ever creating or modifying a Joomla/CB user.
     *
     * @return array{type:'existing', user: User, requiresConsent: bool, renewalReason: ?string}
     *       | array{type:'new', requiresConsent: bool}
     *       | array{type:'link_required', user: User}
     *       | array{type:'other_google', user: User}
     *       | array{type:'ambiguous_email'}
     */
    private function resolveGoogleAccount(string $email, string $googleId): array
    {
        $user = $this->findUserByGoogleId($googleId);
        if ($user !== null) {
            return $this->describeExistingAccount($user);
        }

        // A matching email never grants access by itself: the callback either applies the
        // explicit auto-link policy or shows the sign-in-to-link warning. Classify the local
        // account so it can choose the correct next step instead of one generic error.
        $emailUsers = $this->findUsersByEmail($email);
        if (count($emailUsers) === 1) {
            $owner = $emailUsers[0];
            $linked = $this->identities()->byUser((int) $owner->id);
            return $linked === null
                ? ['type' => 'link_required', 'user' => $owner]
                : ['type' => 'other_google', 'user' => $owner];
        }
        if (count($emailUsers) > 1) {
            return ['type' => 'ambiguous_email'];
        }

        if (!(bool) ComponentHelper::getParams('com_users')->get('allowUserRegistration', 0)) {
            throw new \RuntimeException('Site registration is disabled');
        }
        return ['type' => 'new', 'requiresConsent' => (bool) $this->params->get('require_consent', 1)];
    }

    /** @return array{type:'existing', user: User, requiresConsent: bool, renewalReason: ?string} */
    private function describeExistingAccount(User $user): array
    {
        $requiresConsent = (bool) $this->params->get('require_consent', 1) && !$this->hasAcceptedTerms($user);

        return [
            'type' => 'existing',
            'user' => $user,
            'requiresConsent' => $requiresConsent,
            // Only meaningful when requiresConsent is true: 'terms', 'privacy',
            // 'both', or null (first-time consent, nothing to compare against).
            // Drives which message the consent screen shows.
            'renewalReason' => $requiresConsent ? $this->getRenewalReason($user) : null,
        ];
    }

    /**
     * @return string|null 'terms' | 'privacy' | 'both' if this is a
     *   re-consent triggered by a version bump, or null for a first-time
     *   consent (nothing accepted yet, so nothing to compare).
     */
    private function getRenewalReason(User $user): ?string
    {
        if (!$this->hasEverAcceptedAnyVersion($user)) {
            return null;
        }

        $record = $this->getConsentRecord($user) ?? [];
        $termsChanged = (string) ($record['terms_version'] ?? '') !== $this->currentTermsVersion();
        $privacyChanged = (string) ($record['privacy_version'] ?? '') !== $this->currentPrivacyVersion();

        return match (true) {
            $termsChanged && $privacyChanged => 'both',
            $termsChanged => 'terms',
            $privacyChanged => 'privacy',
            default => null,
        };
    }

    /** Creates a Joomla user and identity atomically; optional notifications and CB sync follow commit. */
    private function createGoogleUser(array $data, ?string $consent = null): User
    {
        if ((bool) $this->getApplication()->get('offline', false)) {
            throw new \RuntimeException('Site is offline; new Google registration is unavailable');
        }
        if (!(bool) ComponentHelper::getParams('com_users')->get('allowUserRegistration', 0)) {
            throw new \RuntimeException('Site registration is disabled');
        }
        $user = new User();
        $user->set('name', $data['name'] !== '' ? $data['name'] : 'Google User');
        $user->set('username', $this->makeUniqueUsername($data['email']));
        $user->set('email', $data['email']);
        $user->set('password', UserHelper::hashPassword(bin2hex(random_bytes(32))));
        $user->set('groups', [$this->getDefaultRegisteredGroupId()]);
        $user->set('block', 0);
        $user->set('activation', '');
        $user->set('registerDate', Factory::getDate()->toSql());
        // Kept for backwards compatibility; the indexed identity table is authoritative.
        $user->setParam(self::GOOGLE_SUB_PARAM, $data['googleId']);
        if ($consent !== null) {
            $user->setParam(self::PRIVACY_PARAM, $consent);
        }

        $db = $this->getDatabase();
        $db->transactionStart();
        try {
            if (!$user->save()) {
                throw new \RuntimeException($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_CREATE_FAILED'));
            }
            $this->identities()->link((int) $user->id, $data['googleId'], $consent);
            $db->transactionCommit();
        } catch (\Throwable $e) {
            $db->transactionRollback();
            throw $e;
        }

        $this->log('info', 'create_user', 'Created Joomla user #' . $user->id . ' from Google sign-up');

        $user = $this->loadUser((int) $user->id);

        // Optional admin notification (plugin params: notify_admins / admin_notify_ids).
        // Never allowed to break sign-up.
        try {
            $this->notifyAdminsAboutNewUser((int) $user->id);
        } catch (\Throwable $e) {
            $this->log('error', 'notify_admins', 'Admin notification failed for user #' . $user->id . ': ' . get_class($e));
        }

        try {
            $this->syncCommunityBuilderUser((int) $user->id, $data['avatarUrl']);
        } catch (\Throwable $e) {
            // CB integration is optional: the account is still created and usable.
            $this->log('error', 'cb_sync', 'CB profile sync failed for user #' . $user->id . ': ' . get_class($e));
        }

        return $user;
    }

    /**
     * Emails the configured administrators that a new user registered via Google.
     * Does nothing unless "notify_admins" is enabled and at least one valid admin
     * ID (admin_notify_ids, comma/space separated Joomla user IDs) resolves to an
     * active user with an e-mail address.
     */
    private function notifyAdminsAboutNewUser(int $newUserId): void
    {
        if (!(bool) $this->params->get('notify_admins', 0)) {
            return;
        }

        $rawIds = (string) $this->params->get('admin_notify_ids', '');
        $ids = array_unique(array_filter(
            array_map('intval', preg_split('/[\s,;]+/', $rawIds, -1, PREG_SPLIT_NO_EMPTY) ?: []),
            static fn (int $id): bool => $id > 0 && $id !== $newUserId
        ));

        if ($ids === []) {
            $this->log('warning', 'notify_admins', 'Notification enabled but no valid admin IDs are configured');
            return;
        }

        $this->loadLanguage();
        $siteName = (string) $this->getApplication()->get('sitename', '');
        $subject = Text::sprintf('PLG_SYSTEM_GOOGLEAUTH_NOTIFY_ADMIN_SUBJECT', $siteName);
        $body = Text::sprintf('PLG_SYSTEM_GOOGLEAUTH_NOTIFY_ADMIN_BODY', $siteName, $newUserId);

        foreach ($ids as $adminId) {
            $admin = $this->loadUser($adminId);

            if ((int) $admin->id !== $adminId || (int) $admin->block === 1 || !filter_var($admin->email, FILTER_VALIDATE_EMAIL)) {
                $this->log('warning', 'notify_admins', 'Skipped admin ID ' . $adminId . ' (not found, blocked or no valid e-mail)');
                continue;
            }

            try {
                try {
                    $mailer = Factory::getContainer()->get(MailerFactoryInterface::class)->createMailer();
                } catch (\Throwable $e) {
                    $mailer = Factory::getMailer();
                }

                $mailer->addRecipient($admin->email, $admin->name);
                $mailer->setSubject($subject);
                $mailer->setBody($body);
                $mailer->isHtml(false);

                if ($mailer->Send() === true) {
                    $this->log('info', 'notify_admins', 'Notified admin #' . $adminId . ' about new user #' . $newUserId);
                } else {
                    $this->log('error', 'notify_admins', 'Mail to admin #' . $adminId . ' was not sent');
                }
            } catch (\Throwable $e) {
                $this->log('error', 'notify_admins', 'Mail to admin #' . $adminId . ' failed: ' . get_class($e));
            }
        }
    }

    private function getDefaultRegisteredGroupId(): int
    {
        return (int) ComponentHelper::getParams('com_users')->get('new_usertype', 2);
    }

    /**
     * @param array{user_id:int, google_id?:string, avatar_url?:string, new_user?:array, renewal_reason?:?string, auto_link?:bool} $subject
     */
    private function beginConsent(array $subject, string $returnUrl = ''): void
    {
        $token = bin2hex(random_bytes(32));
        $pending = [
            'user_id' => $subject['user_id'],
            'google_id' => $subject['google_id'] ?? '',
            'avatar_url' => $subject['avatar_url'] ?? '',
            'new_user' => $subject['new_user'] ?? null,
            'renewal_reason' => $subject['renewal_reason'] ?? null,
            'token' => $token,
            'created_at' => time(),
            'return_url' => $this->safeReturnUrl($returnUrl),
            'link_only' => !empty($subject['link_only']),
            'replace_identity' => !empty($subject['replace_identity']),
            'previous_sub' => (string) ($subject['previous_sub'] ?? ''),
            'auto_link' => !empty($subject['auto_link']),
            'terms_version' => $this->currentTermsVersion(),
            'privacy_version' => $this->currentPrivacyVersion(),
            'language_tag' => $this->messageLanguage ?? \Joomla\Plugin\System\Googleauth\Service\PluginMessages::canonicalTag($this->getApplication()->getLanguage()->getTag()),
        ];
        $this->getApplication()->getSession()->set(self::PENDING_CONSENT_KEY, $pending);
        $this->getApplication()->redirect($this->consentDisplayUrl($pending['return_url']));
    }

    private function handleConsent(): void
    {
        $this->loadLanguage();
        $app = $this->getApplication();
        $session = $app->getSession();
        $pending = $session->get(self::PENDING_CONSENT_KEY, []);
        if (is_array($pending) && !empty($pending['language_tag'])) {
            $this->messageLanguage = \Joomla\Plugin\System\Googleauth\Service\PluginMessages::canonicalTag((string) $pending['language_tag']);
        }

        if (strtoupper($app->input->getMethod()) === 'POST' && $app->input->post->getInt('cancel') === 1
            && hash_equals((string) ($pending['token'] ?? ''), $app->input->post->getString('consent_token', ''))
            && !empty($pending['token'])) {
            $returnUrl = (string) ($pending['return_url'] ?? Uri::root());
            $session->clear(self::PENDING_CONSENT_KEY);
            $this->getApplication()->redirect($this->safeReturnUrl($returnUrl));
            return;
        }

        $userId = (int) ($pending['user_id'] ?? -1);
        $token = (string) ($pending['token'] ?? '');
        $createdAt = (int) ($pending['created_at'] ?? 0);
        $newUserData = $pending['new_user'] ?? null;
        $returnUrl = (string) ($pending['return_url'] ?? Uri::root());

        $isExistingUser = $userId > 0 && (string) ($pending['google_id'] ?? '') !== '';
        $isNewUser = $userId === 0 && is_array($newUserData);
        $renewalReason = $pending['renewal_reason'] ?? null;
        if (!empty($pending['link_only']) && ((int) $app->getIdentity()->id !== $userId || !$this->isMfaComplete())) {
            $session->clear(self::PENDING_CONSENT_KEY);
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_ACCOUNT_MISMATCH'), 'warning');
            return;
        }
        if (empty($pending['link_only']) && $app->getIdentity()->id > 0) {
            $session->clear(self::PENDING_CONSENT_KEY);
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_ACCOUNT_MISMATCH'), 'warning');
            return;
        }

        if ($token === '' || (!$isExistingUser && !$isNewUser)) {
            $session->clear(self::PENDING_CONSENT_KEY);
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_SESSION_EXPIRED'), 'warning');
            return;
        }
        if ((bool) $app->get('offline', false)
            && ($isNewUser || !$this->canAccessSite($this->loadUser($userId)))) {
            $session->clear(self::PENDING_CONSENT_KEY);
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_OFFLINE'), 'warning');
            return;
        }

        if ($createdAt <= 0 || (time() - $createdAt) > $this->ttl('consent_ttl', 15)) {
            $session->clear(self::PENDING_CONSENT_KEY);
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_CONSENT_EXPIRED'), 'warning');
            return;
        }

        if (strtoupper($app->input->getMethod()) !== 'POST') {
            $this->renderConsentPage($token, '', $returnUrl, $renewalReason);
            return;
        }

        $submittedToken = $app->input->post->getString('consent_token', '');
        $accepted = $app->input->post->getInt('accept_terms') === 1;

        if (!hash_equals($token, $submittedToken)) {
            // Someone is replaying/forging the form — treat as expired rather than re-rendering.
            $session->clear(self::PENDING_CONSENT_KEY);
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_CONSENT_EXPIRED'), 'warning');
            return;
        }

        if (!$accepted) {
            $this->renderConsentPage($token, 'PLG_SYSTEM_GOOGLEAUTH_ERR_CONSENT_REQUIRED', $returnUrl, $renewalReason);
            return;
        }

        if ((string) ($pending['terms_version'] ?? '') !== $this->currentTermsVersion()
            || (string) ($pending['privacy_version'] ?? '') !== $this->currentPrivacyVersion()) {
            $pending['terms_version'] = $this->currentTermsVersion();
            $pending['privacy_version'] = $this->currentPrivacyVersion();
            $pending['token'] = bin2hex(random_bytes(32));
            $session->set(self::PENDING_CONSENT_KEY, $pending);
            $this->renderConsentPage($pending['token'], 'PLG_SYSTEM_GOOGLEAUTH_ERR_DOCS_CHANGED', $returnUrl, 'both');
            return;
        }
        $consentParam = json_encode([
            'accepted_terms' => true,
            'accepted_at' => gmdate('c'),
            'terms_version' => $pending['terms_version'],
            'privacy_version' => $pending['privacy_version'],
        ], JSON_THROW_ON_ERROR);

        try {
            if ($isNewUser) {
                /** @var array{email:string,name:string,googleId:string,avatarUrl:string} $newUserData */
                $user = $this->createGoogleUser($newUserData, $consentParam);
            } else {
                $googleId = (string) $pending['google_id'];
                $user = $this->loadUser($userId);
                if ((int) $user->id !== $userId || !$this->canAccessSite($user)) {
                    throw new \RuntimeException('Account is unavailable');
                }
                if (!empty($pending['replace_identity'])) {
                    $this->identities()->replace(
                        $userId,
                        $googleId,
                        $consentParam,
                        (string) ($pending['previous_sub'] ?? '')
                    );
                } else {
                    $this->saveGoogleAuthData($userId, $googleId, $consentParam);
                    if (!empty($pending['auto_link'])) {
                        $this->log('info', 'auto_link', 'Linked Google identity to user #' . $userId . ' after matching-email consent (' . $this->autoLinkMode() . ')');
                    }
                }

                try {
                    $this->syncCommunityBuilderUser((int) $user->id, (string) ($pending['avatar_url'] ?? ''));
                } catch (\Throwable $e) {
                    // CB integration is optional — do not block login on it.
                    $this->log('error', 'cb_sync', 'CB profile sync failed for user #' . $user->id . ': ' . get_class($e));
                }
            }
        } catch (IdentityConflictException $e) {
            $session->clear(self::PENDING_CONSENT_KEY);
            $key = match ($e->getReason()) {
                IdentityConflictException::GOOGLE_IN_USE => 'PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_GOOGLE_IN_USE',
                IdentityConflictException::ACCOUNT_ALREADY_LINKED => !empty($pending['auto_link'])
                    ? 'PLG_SYSTEM_GOOGLEAUTH_ERR_EMAIL_LINKED_OTHER'
                    : 'PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_ACCOUNT_OTHER',
                default => 'PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_FAILED',
            };
            $this->log('warning', 'consent', 'Identity conflict after consent: ' . $e->getReason());
            $this->redirectTo($returnUrl, $this->pluginText($key), 'warning');
            return;
        } catch (\Throwable $e) {
            $this->log('error', 'consent', get_class($e));
            $session->clear(self::PENDING_CONSENT_KEY);
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_SAVE_CONSENT_FAIL'), 'error');
            return;
        }

        $session->clear(self::PENDING_CONSENT_KEY);
        if (!empty($pending['link_only'])) {
            $messageKey = !empty($pending['replace_identity'])
                ? 'PLG_SYSTEM_GOOGLEAUTH_MSG_RELINKED'
                : 'PLG_SYSTEM_GOOGLEAUTH_MSG_LINKED';
            $app->enqueueMessage($this->pluginText($messageKey), 'message');
            $app->redirect($this->safeReturnUrl($returnUrl));
            return;
        }

        if (!$this->loginUser($user)) {
            $this->redirectHome($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_ERR_LOGIN_DENIED'), 'error');
            return;
        }

        if ($isExistingUser && !empty($pending['auto_link'])) {
            $session->clear(self::PENDING_LINK_KEY);
            $app->enqueueMessage($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_MSG_AUTO_LINKED'), 'message');
        }

        $this->log('info', 'login', 'User #' . $user->id . ' logged in after consent');
        $this->redirectAfterLogin('consent', $returnUrl, $isNewUser);
    }

    /** Persists consent in the dedicated identity table without modifying Joomla user params. */
    private function saveGoogleAuthData(int $userId, string $googleId, string $consentParam): void
    {
        $this->identities()->link($userId, $googleId, $consentParam);
    }

    private function renderConsentPage(string $token, string $error = '', string $returnUrl = '', ?string $renewalReason = null): void
    {
        $this->disableCaching();
        $pending = (array) $this->getApplication()->getSession()->get(self::PENDING_CONSENT_KEY, []);
        $pending['error_key'] = $error;
        unset($pending['error']);
        $pending['renewal_reason'] = $renewalReason;
        $this->getApplication()->getSession()->set(self::PENDING_CONSENT_KEY, $pending);
        // Explicit fallback and non-JavaScript POST errors still work as standalone HTML.
        if ((string) $this->params->get('consent_display', 'modal') === 'page') {
            $this->getApplication()->setHeader('Content-Type', 'text/html; charset=utf-8', true);
            $this->getApplication()->sendHeaders();
            echo $this->consentMarkup($pending, true);
            $this->getApplication()->close();
            return;
        }
        $this->getApplication()->redirect($this->consentDisplayUrl($returnUrl));
    }

    /** Uses the standard Joomla login pipeline via the one-use authentication bridge. */
    private function loginUser(User $user): bool
    {
        $app = $this->getApplication();
        if (!$this->canAccessSite($user)
            || !PluginHelper::isEnabled('authentication', 'googleauthbridge')) {
            return false;
        }
        $ticket = bin2hex(random_bytes(32));
        $session = $app->getSession();
        $session->set('googleauth.login_ticket', [
            'hash' => hash('sha256', $ticket), 'user_id' => (int) $user->id,
            'username' => $user->username, 'created_at' => time(),
        ]);
        try {
            // The bridge authenticates only this server-created, one-use ticket.
            // Joomla runs authorisation, user login events, session rotation and MFA setup.
            $result = $app->login([
                'username' => $user->username, 'password' => '', 'googleauth_ticket' => $ticket,
            ], ['remember' => false, 'autoregister' => false, 'silent' => false]);
            $success = $result === true && (int) $app->getIdentity()->id === (int) $user->id
                && $this->canAccessSite($app->getIdentity());
            if (!$success) {
                $this->clearFailedLogin();
            }
            return $success;
        } catch (\Throwable $e) {
            $this->clearFailedLogin();
            $this->log('error', 'login', 'Joomla login pipeline failed');
            return false;
        } finally {
            $session->clear('googleauth.login_ticket');
        }
    }

    private function currentTermsVersion(): string
    {
        $v = trim((string) $this->params->get('terms_version', ''));
        return $v !== '' ? $v : self::DEFAULT_DOC_VERSION;
    }

    private function currentPrivacyVersion(): string
    {
        $v = trim((string) $this->params->get('privacy_version', ''));
        return $v !== '' ? $v : self::DEFAULT_DOC_VERSION;
    }

    /** @return array{accepted_terms?:bool,accepted_at?:string,terms_version?:string,privacy_version?:string}|null */
    private function getConsentRecord(User $user): ?array
    {
        $row = $this->identities()->byUser((int) $user->id);
        $value = $row['consent_record'] ?? '';
        $decoded = $value !== '' ? json_decode($value, true) : null;
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * True only if the user accepted the CURRENT terms_version and
     * privacy_version. An old acceptance on a now-superseded version does
     * not count — this is what actually triggers re-consent.
     */
    private function hasAcceptedTerms(User $user): bool
    {
        $record = $this->getConsentRecord($user);

        if ($record === null || empty($record['accepted_terms'])) {
            return false;
        }

        return (string) ($record['terms_version'] ?? '') === $this->currentTermsVersion()
            && (string) ($record['privacy_version'] ?? '') === $this->currentPrivacyVersion();
    }

    /**
     * True if the user has EVER accepted any version. Used only to tell
     * "first-time consent" apart from "re-consent because the policy
     * changed" for the wording shown on the consent screen — it plays no
     * part in the actual access-control decision (hasAcceptedTerms() above
     * is what gates that).
     */
    private function hasEverAcceptedAnyVersion(User $user): bool
    {
        $record = $this->getConsentRecord($user);

        return $record !== null && !empty($record['accepted_terms']);
    }

    private function findUserByGoogleId(string $googleId): ?User
    {
        $id = $this->identities()->userIdForSub($googleId);
        if ($id <= 0) {
            return null;
        }
        $user = $this->loadUser($id);
        if ((int) $user->id !== $id) {
            throw new \RuntimeException('Linked account no longer exists');
        }
        return $user;
    }

    /** @return User[] */
    private function findUsersByEmail(string $email): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__users'))
            ->where($db->quoteName('email') . ' = ' . $db->quote($email))
            ->order($db->quoteName('id'));
        $ids = $db->setQuery($query)->loadColumn() ?: [];
        $users = [];
        foreach ($ids as $id) {
            $user = $this->loadUser((int) $id);
            if ((int) $user->id === (int) $id) {
                $users[] = $user;
            }
        }
        return $users;
    }

    private function makeUniqueUsername(string $email): string
    {
        $base = strstr($email, '@', true) ?: 'googleuser';
        $base = preg_replace('/[^a-zA-Z0-9._-]/', '', $base) ?: 'googleuser';
        $base = substr($base, 0, 80);
        $username = $base;
        $counter = 1;

        while ($this->usernameExists($username)) {
            $suffix = '-' . $counter++;
            $username = substr($base, 0, 80 - strlen($suffix)) . $suffix;
        }

        return $username;
    }

    private function isSuccessfulResponse(object $response): bool
    {
        $statusCode = method_exists($response, 'getStatusCode')
            ? $response->getStatusCode()
            : ($response->code ?? 0);

        return $statusCode >= 200 && $statusCode < 300;
    }

    private function getConfiguredUrl(string $parameter): string
    {
        $url = trim((string) $this->params->get($parameter, ''));
        return filter_var($url, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $url) ? $url : '';
    }

    private function usernameExists(string $username): bool
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__users'))
            ->where($db->quoteName('username') . ' = ' . $db->quote($username));
        return (bool) $db->setQuery($query)->loadResult();
    }

    private function loadUser(int $userId): User
    {
        return Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($userId);
    }

    private function getCallbackUrl(): string
    {
        $root = rtrim(Uri::root(), '/');
        if (str_starts_with($root, 'http://')) {
            $root = 'https://' . substr($root, 7);
        }

        return $root . '/index.php?option=com_ajax&plugin=googleauth&group=system&format=raw';
    }

    private function redirectHome(string $message, string $type): void
    {
        $this->getApplication()->enqueueMessage($message, $type);
        $this->getApplication()->redirect(Uri::root());
    }

    /**
     * Success redirect after a Google login/registration, driven by the plugin's
     * "After sign-in" / "After first registration" settings.
     */
    private function redirectAfterLogin(string $message, string $returnUrl, bool $isNewUser): void
    {
        $app = $this->getApplication();
        $target = $this->resolveRedirectUrl($returnUrl, $isNewUser);
        $app->getSession()->set('googleauth.completion', [
            'user_id' => (int) $app->getIdentity()->id, 'consent' => $message === 'consent',
            'created_at' => time(),
        ]);
        $app->getSession()->set('com_users.return_url', $target);
        // A normal HTML request lets Joomla enforce captive / mandatory MFA first.
        $app->redirect($target);
    }

    private function resolveRedirectUrl(string $returnUrl, bool $isNewUser): string
    {
        $mode = (string) $this->params->get('redirect_login', 'current');
        $customUrl = (string) $this->params->get('redirect_login_url', '');

        if ($isNewUser) {
            $registerMode = (string) $this->params->get('redirect_register', 'same');

            if ($registerMode !== 'same') {
                $mode = $registerMode;
                $customUrl = (string) $this->params->get('redirect_register_url', '');
            }
        }

        switch ($mode) {
            case 'home':
                return Uri::root();

            case 'profile':
                return $this->getProfileUrl();

            case 'custom':
                return $this->normalizeCustomUrl($customUrl);

            case 'current':
            default:
                // Stay on the page the sign-in started from, but never bounce back to a
                // login screen or to a foreign host.
                if ($returnUrl === ''
                    || !Uri::isInternal($returnUrl)
                    || preg_match('/[?&]view=login(?:&|$)/', $returnUrl) === 1) {
                    return Uri::root();
                }

                return $this->safeReturnUrl($returnUrl);
        }
    }

    /** Community Builder profile if CB is installed and enabled, otherwise the Joomla user profile. */
    private function getProfileUrl(): string
    {
        if ($this->isCommunityBuilderAvailable() && ComponentHelper::isEnabled('com_comprofiler')) {
            return Route::_('index.php?option=com_comprofiler&view=userprofile', false);
        }

        return Route::_('index.php?option=com_users&view=profile', false);
    }

    private function normalizeCustomUrl(string $url): string
    {
        $url = trim($url);

        if ($url === '') {
            return Uri::root();
        }

        if (preg_match('#^https?://#i', $url) === 1) {
            return $this->safeReturnUrl($url);
        }

        if (str_starts_with($url, 'index.php?')) {
            return Route::_($url, false);
        }

        return $this->safeReturnUrl($url);
    }

    /**
     * Stores a new OAuth state alongside its timestamp, keeping several concurrently
     * valid states so that logging in from two tabs/windows does not clobber each other.
     */
    private function storeOauthState(string $state, array $attempt): void
    {
        $session = $this->getApplication()->getSession();
        $states = (array) $session->get(self::STATE_KEY, []);
        $now = time();
        $states = array_filter($states, fn ($item) => is_array($item)
            && $now - (int) ($item['created_at'] ?? 0) <= $this->ttl('oauth_state_ttl', 10));
        $states = array_slice($states, -(self::MAX_STATES - 1), null, true);
        $attempt['created_at'] = $now;
        $attempt['language_tag'] = $attempt['language_tag'] ?? $this->messageLanguage
            ?? \Joomla\Plugin\System\Googleauth\Service\PluginMessages::canonicalTag($this->getApplication()->getLanguage()->getTag());
        $states[$state] = $attempt;
        $session->set(self::STATE_KEY, $states);
    }

    /**
     * Validates and consumes a single OAuth state, removing it so it cannot be replayed.
     */
    private function consumeOauthState(string $state): ?array
    {
        $session = $this->getApplication()->getSession();
        $states = (array) $session->get(self::STATE_KEY, []);
        $attempt = $states[$state] ?? null;
        if (is_array($attempt) && !empty($attempt['language_tag'])) {
            $this->messageLanguage = \Joomla\Plugin\System\Googleauth\Service\PluginMessages::canonicalTag((string) $attempt['language_tag']);
        }
        unset($states[$state]);
        $session->set(self::STATE_KEY, $states);
        if (!is_array($attempt) || empty($attempt['verifier'])) {
            $this->stateFailure = 'missing';
            return null;
        }
        if (time() - (int) ($attempt['created_at'] ?? 0) > $this->ttl('oauth_state_ttl', 10)) {
            $this->stateFailure = 'expired';
            return null;
        }
        return $attempt;
    }

    private function log(string $level, string $stage, string $message): void
    {
        try {
            if (!self::$loggerRegistered) {
                \Joomla\CMS\Log\Log::addLogger(
                    ['text_file' => 'googleauth.log.php'],
                    \Joomla\CMS\Log\Log::ALL,
                    ['googleauth']
                );
                self::$loggerRegistered = true;
            }

            \Joomla\CMS\Log\Log::add(
                sprintf('[%s] %s', $stage, $message),
                match ($level) {
                    'error' => \Joomla\CMS\Log\Log::ERROR,
                    'warning' => \Joomla\CMS\Log\Log::WARNING,
                    default => \Joomla\CMS\Log\Log::INFO,
                },
                'googleauth'
            );
        } catch (\Throwable $e) {
            // Logging must never break the auth flow.
        }
    }
}
