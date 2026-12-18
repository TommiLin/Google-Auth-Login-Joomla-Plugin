<?php
namespace Joomla\CMS\Session { final class Session { public static function getFormToken() { return 'tok'; } public static function checkToken($m = 'post') { return true; } } }
namespace Joomla\CMS\Uri { final class Uri { public function __construct($s = '') {} public static function root($p = false) { return $p ? '' : 'https://example.test/'; } public static function getInstance() { return new self(); } public function delVar($k) {} public function getVar($k) { return null; } public function setVar($k, $v) {} public function toString() { return 'https://example.test/index.php?option=com_users&view=profile'; } } }
namespace Joomla\CMS\Router { final class Route { public static function _($u, $x = true) { return 'https://example.test/' . $u; } } }
namespace Joomla\CMS\Language { final class Text { public static function _($k) { return $k; } } }
namespace Joomla\CMS\Component { final class ComponentHelper { public static function getParams($c) { return new class { public function get($k, $d = null) { return $d; } }; } } }
namespace Joomla\CMS\User {
    class User {
        public int $id = 0; public string $username = ''; public int $block = 0; public string $email = ''; public string $name = '';
        public bool $isAdmin = false; public array $authActions = [];
        public function __construct($id = 0, $isAdmin = false) { $this->id = (int) $id; $this->isAdmin = $isAdmin; $this->username = 'user' . $id; }
        public function authorise($a, $asset = null) { $this->authActions[] = $a; return $a === 'core.login.admin' ? $this->isAdmin : false; }
    }
    class UserHelper { public static function verifyPassword($p, $h, $id = 0) { return false; } }
}
namespace {
    define('_JEXEC', 1);
    require __DIR__ . '/release/system/src/Service/IdentityConflictException.php';
    require __DIR__ . '/release/system/src/Extension/WorkflowTrait.php';
}
namespace Joomla\Plugin\System\Googleauth\Extension {
    use Joomla\CMS\User\User;
    use Joomla\Plugin\System\Googleauth\Service\IdentityConflictException;

    final class FakeInput {
        public array $get = [];
        public function getCmd($n, $d = '') { return $this->get[$n] ?? $d; }
        public function getString($n, $d = '') { return $this->get[$n] ?? $d; }
        public function getInt($n, $d = 0) { return isset($this->get[$n]) ? (int) $this->get[$n] : $d; }
        public function getMethod() { return 'GET'; }
    }
    final class FakeSession {
        public array $d = [];
        public function get($k, $def = null) { return $this->d[$k] ?? $def; }
        public function set($k, $v) { $this->d[$k] = $v; }
        public function clear($k) { unset($this->d[$k]); }
    }
    final class FakeLang { public function getTag() { return 'en-GB'; } public function isRtl() { return false; } }
    final class FakeApp {
        public FakeInput $input; public FakeSession $session; public FakeLang $lang;
        public array $messages = []; public array $redirects = []; public object $identity;
        public function __construct() { $this->input = new FakeInput(); $this->session = new FakeSession(); $this->lang = new FakeLang(); $this->identity = new User(0); }
        public function getSession() { return $this->session; }
        public function getLanguage() { return $this->lang; }
        public function getIdentity() { return $this->identity; }
        public function enqueueMessage($m, $t = 'message') { $this->messages[] = [$t, $m]; }
        public function redirect($u) { $this->redirects[] = $u; }
        public function get($k, $d = null) { return $d; }
        public function allowCache($a = null) {}
        public function set($k, $v) {}
        public function setHeader($k, $v, $r = false) {}
    }
    final class FakeRepo {
        public ?array $row = null;
        public array $subs = [];
        public array $log = [];
        public function byUser($id) { return $this->row; }
        public function userIdForSub($sub) { return $this->subs[$sub] ?? 0; }
        public function assertAvailable(int $uid, string $sub): void {
            $owner = $this->userIdForSub($sub);
            if ($owner > 0 && $owner !== $uid) throw new IdentityConflictException(IdentityConflictException::GOOGLE_IN_USE);
            if ($this->row && $this->row['google_sub'] !== $sub) throw new IdentityConflictException(IdentityConflictException::ACCOUNT_ALREADY_LINKED);
        }
        public function link(int $uid, string $sub, ?string $consent = null): void {
            $this->assertAvailable($uid, $sub);
            $this->log[] = ['link', $uid, $sub, $consent];
            $this->row = ['user_id' => $uid, 'google_sub' => $sub, 'consent_record' => $consent ?? ''];
        }
    }
    final class FakeParams {
        public array $values = [];
        public function __construct(array $values = []) { $this->values = $values; }
        public function get($k, $d = null) { return array_key_exists($k, $this->values) ? $this->values[$k] : $d; }
    }
    final class Dummy {
        private const PENDING_LINK_KEY = 'googleauth.pending_link';
        private const PENDING_CONSENT_KEY = 'googleauth.pending_consent';
        use WorkflowTrait;
        public FakeApp $app;
        public FakeRepo $repo;
        public FakeParams $params;
        public bool $accepted = true;
        public bool $loginOk = true;
        public ?string $renewalReason = null;
        public array $consentCalls = [];
        public array $loginCalls = [];
        public array $cbCalls = [];
        public array $afterLoginCalls = [];
        public array $logEntries = [];
        public function __construct(array $params = []) {
            $this->app = new FakeApp();
            $this->repo = new FakeRepo();
            $this->params = new FakeParams(array_merge(['auto_link_mode' => 'off', 'require_consent' => 1], $params));
        }
        private function getApplication() { return $this->app; }
        private function loadLanguage() {}
        private function canAccessSite(User $u) { return $u->id > 0; }
        private function isMfaComplete() { return true; }
        private function identities() { return $this->repo; }
        private function loadUser(int $id) { return new User($id); }
        private function hasAcceptedTerms(User $u) { return $this->accepted; }
        private function getRenewalReason(User $u) { return $this->renewalReason; }
        private function beginConsent(array $subject, string $returnUrl = '') { $this->consentCalls[] = [$subject, $returnUrl]; }
        private function log($level, $section, $message) { $this->logEntries[] = [$level, $section, $message]; }
        private function redirectHome($m, $t = 'message') { $this->app->enqueueMessage($m, $t); $this->app->redirect('HOME'); }
        private function loginUser(User $u) { $this->loginCalls[] = (int) $u->id; return $this->loginOk; }
        private function syncCommunityBuilderUser(int $userId, string $avatarUrl = '') { $this->cbCalls[] = [$userId, $avatarUrl]; }
        private function redirectAfterLogin(string $message, string $returnUrl, bool $isNewUser) { $this->afterLoginCalls[] = [$message, $returnUrl, $isNewUser]; $this->app->redirect('AFTER_LOGIN'); }
        public function mode(): string { return $this->autoLinkMode(); }
        public function can(User $u): bool { return $this->canAutoLinkAccount($u); }
        public function run(User $owner, string $sub, string $avatar = '', string $return = 'https://example.test/return'): void {
            $this->autoLinkExistingAccount($owner, $sub, $avatar, $return);
        }
    }
    $fails = 0;
    function check($c, $m) { global $fails; if (!$c) { $fails++; echo "FAIL: $m\n"; } else { echo "ok - $m\n"; } }
    function resetD(Dummy $d): void {
        $d->app->messages = []; $d->app->redirects = []; $d->repo->log = [];
        $d->consentCalls = []; $d->loginCalls = []; $d->cbCalls = []; $d->afterLoginCalls = []; $d->logEntries = [];
    }
    function lastMsg(Dummy $d) { $m = end($d->app->messages); return $m ? $m[1] : null; }

    // --- autoLinkMode + canAutoLinkAccount
    $d = new Dummy(['auto_link_mode' => 'off']);
    $admin = new User(1, true); $regular = new User(7, false);
    check($d->mode() === 'off', 'default/off mode resolves to off');
    check($d->can($admin) === false && $d->can($regular) === false, 'deny-all mode forbids auto-link for everyone');

    $d = new Dummy(['auto_link_mode' => 'no_admins']);
    check($d->mode() === 'no_admins', 'no_admins mode resolves to no_admins');
    check($d->can($admin) === false, 'deny-admins mode forbids auto-link for a Joomla administrator');
    check($d->can($regular) === true, 'deny-admins mode allows auto-link for a non-administrator');
    check($admin->authActions === ['core.login.admin'], 'administrator check uses core.login.admin permission');
    check($d->can(new User(0, false)) === false, 'deny-admins mode rejects invalid user id 0');

    $d = new Dummy(['auto_link_mode' => 'all']);
    check($d->can($admin) === true && $d->can($regular) === true, 'allow-all mode allows every valid account');
    check($d->can(new User(0, true)) === false, 'allow-all mode rejects invalid user id 0');
    check((new Dummy(['auto_link_mode' => 'admins']))->mode() === 'off', 'legacy admins value safely falls back to deny-all');
    check((new Dummy(['auto_link_mode' => 'ALL']))->mode() === 'off', 'unknown mode value safely falls back to off');
    check((new Dummy(['auto_link_mode' => 'yes']))->can($regular) === false, 'invalid mode never auto-links');
    check((new Dummy([]))->mode() === 'off', 'missing setting defaults to off');

    // --- Auto-link without pending consent
    $d = new Dummy(['auto_link_mode' => 'all', 'require_consent' => 1]);
    $owner = new User(7, false); $owner->email = 'alice@example.test';
    $d->app->session->set('googleauth.pending_link', ['user_id' => 7]);
    $d->repo->subs = [];
    $d->run($owner, 'sub-123', 'https://lh3.googleusercontent.com/a/photo', 'https://example.test/welcome');
    check(count($d->repo->log) === 1 && $d->repo->log[0] === ['link', 7, 'sub-123', null], 'accepted auto-link writes identity row with null consent override');
    check($d->repo->row && $d->repo->row['google_sub'] === 'sub-123', 'identity row stored');
    check($d->loginCalls === [7], 'auto-link signs the owner in through Joomla pipeline');
    check($d->cbCalls === [[7, 'https://lh3.googleusercontent.com/a/photo']], 'auto-link syncs Community Builder profile with Google avatar');
    check($d->afterLoginCalls === [['', 'https://example.test/welcome', false]], 'auto-link redirects as an existing-user login to the return URL');
    check($d->app->session->get('googleauth.pending_link') === null, 'successful auto-link clears any pending link request');
    check(count($d->consentCalls) === 0, 'no consent dialog when user already accepted current terms');
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_MSG_AUTO_LINKED', 'auto-link shows dedicated confirmation message');
    check(count($d->logEntries) === 1 && $d->logEntries[0][0] === 'info' && $d->logEntries[0][1] === 'auto_link', 'auto-link writes info log entry');

    // Consent disabled on site: links immediately even without stored acceptance.
    resetD($d); $d->repo->row = null; $d->repo->subs = []; $d->accepted = false; $d->params = new FakeParams(['auto_link_mode' => 'all', 'require_consent' => 0]);
    $d->run($owner, 'sub-124', '', 'https://example.test/welcome');
    check($d->repo->row && $d->repo->row['google_sub'] === 'sub-124' && count($d->consentCalls) === 0, 'require_consent=0 links immediately without consent dialog');

    // --- Auto-link requiring consent
    resetD($d); $d->repo->row = null; $d->repo->subs = []; $d->accepted = false; $d->renewalReason = 'privacy';
    $d->params = new FakeParams(['auto_link_mode' => 'all', 'require_consent' => 1]);
    $d->app->session->set('googleauth.pending_link', ['user_id' => 7]);
    $d->run($owner, 'sub-125', 'https://lh3.googleusercontent.com/a/photo2', 'https://example.test/after');
    check(count($d->consentCalls) === 1, 'auto-link defers to consent dialog when acceptance is missing');
    $subject = $d->consentCalls[0][0] ?? [];
    check(($subject['user_id'] ?? 0) === 7 && ($subject['google_id'] ?? '') === 'sub-125'
        && ($subject['avatar_url'] ?? '') === 'https://lh3.googleusercontent.com/a/photo2'
        && ($subject['renewal_reason'] ?? null) === 'privacy' && ($subject['auto_link'] ?? false) === true,
        'consent subject carries user, Google sub, avatar, renewal reason and auto_link flag');
    check(($d->consentCalls[0][1] ?? '') === 'https://example.test/after', 'consent returns to the original return URL');
    check($d->repo->row === null && count($d->repo->log) === 0, 'identity is not linked before consent is accepted');
    check(empty($d->loginCalls) && empty($d->afterLoginCalls), 'user is not signed in before consent is accepted');
    check($d->app->session->get('googleauth.pending_link') !== null, 'pending link state untouched while consent dialog is pending');
    check(count($d->logEntries) === 1 && strpos($d->logEntries[0][2], 'linking after consent (all)') !== false, 'deferred auto-link is logged');

    // --- Conflicts
    resetD($d); $d->repo->row = ['user_id' => 7, 'google_sub' => 'old-sub']; $d->repo->subs = []; $d->accepted = true;
    $d->params = new FakeParams(['auto_link_mode' => 'all', 'require_consent' => 1]);
    $d->run($owner, 'new-sub');
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_ERR_EMAIL_LINKED_OTHER', 'account already linked to another Google gives email-linked-other message');
    check($d->repo->row['google_sub'] === 'old-sub', 'existing Google link is preserved on conflict');
    check(empty($d->loginCalls) && empty($d->afterLoginCalls), 'conflicting auto-link does not sign in');
    check(end($d->app->redirects) === 'HOME', 'conflicting auto-link redirects home');

    resetD($d); $d->repo->row = null; $d->repo->subs = ['taken-sub' => 9]; $d->accepted = true;
    $d->run($owner, 'taken-sub');
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_GOOGLE_IN_USE', 'Google owned by another user gives Google-in-use message');
    check($d->repo->row === null && empty($d->loginCalls), 'Google-in-use conflict leaves identity table untouched');
    check($d->logEntries && $d->logEntries[0][0] === 'warning', 'conflict logged as warning');

    // --- Invalid input
    resetD($d); $d->repo->row = null; $d->repo->subs = [];
    $d->run(new User(0), 'sub-1');
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_FAILED' && empty($d->repo->log), 'auto-link rejects invalid account id');

    resetD($d);
    $d->run($owner, '');
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_FAILED' && empty($d->repo->log), 'auto-link rejects empty Google subject');

    // --- Login pipeline failure
    resetD($d); $d->repo->row = null; $d->repo->subs = []; $d->accepted = true; $d->loginOk = false;
    $d->run($owner, 'sub-126');
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_ERR_LOGIN_DENIED', 'failed Joomla login reports login denied');
    check(empty($d->afterLoginCalls) && empty($d->cbCalls), 'failed login does not redirect as signed in or sync CB');

    exit($fails ? 1 : 0);
}
