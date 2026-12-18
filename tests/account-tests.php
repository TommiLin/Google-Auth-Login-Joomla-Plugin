<?php
namespace Joomla\CMS\Session { final class Session { public static function getFormToken() { return 'tok'; } public static function checkToken($m = 'post') { return true; } } }
namespace Joomla\CMS\Uri { final class Uri { public function __construct($s = '') {} public static function root($p = false) { return $p ? '' : 'https://example.test/'; } public static function getInstance() { return new self(); } public function delVar($k) {} public function getVar($k) { return null; } public function setVar($k, $v) {} public function toString() { return 'https://example.test/index.php?option=com_users&view=profile'; } } }
namespace Joomla\CMS\Router { final class Route { public static function _($u, $x = true) { return 'https://example.test/' . $u; } } }
namespace Joomla\CMS\Language { final class Text { public static function _($k) { return $k; } } }
namespace Joomla\CMS\Component { final class ComponentHelper { public static function getParams($c) { return new class { public function get($k, $d = null) { return $d; } }; } } }
namespace Joomla\CMS\User {
    class User {
        public int $id = 0; public string $username = ''; public string $password = ''; public int $block = 0; public string $email = ''; public string $name = '';
        public function __construct($id = 0) { $this->id = (int) $id; }
        public function authorise($a) { return true; }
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
    final class FakePost {
        public array $data = [];
        public function __construct(array $data = []) { $this->data = $data; }
        public function getCmd($n, $d = '') { return $this->data[$n] ?? $d; }
        public function getString($n, $d = '') { return $this->data[$n] ?? $d; }
        public function getInt($n, $d = 0) { return isset($this->data[$n]) ? (int) $this->data[$n] : $d; }
    }
    final class FakeInput {
        public FakePost $post; public array $get = []; public string $method = 'POST';
        public function __construct() { $this->post = new FakePost(); }
        public function getCmd($n, $d = '') { return $this->get[$n] ?? $d; }
        public function getString($n, $d = '') { return $this->get[$n] ?? $d; }
        public function getInt($n, $d = 0) { return isset($this->get[$n]) ? (int) $this->get[$n] : $d; }
        public function get($n, $d = null) { return $this->get[$n] ?? $d; }
        public function getMethod() { return $this->method; }
    }
    final class FakeSession { public array $d = []; public function get($k, $def = null) { return $this->d[$k] ?? $def; } public function set($k, $v) { $this->d[$k] = $v; } public function clear($k) { unset($this->d[$k]); } }
    final class FakeLang { public function getTag() { return 'ru-RU'; } public function isRtl() { return false; } }
    final class FakeApp {
        public FakeInput $input; public FakeSession $session; public FakeLang $lang; public array $messages = []; public array $redirects = [];
        public function __construct() { $this->input = new FakeInput(); $this->session = new FakeSession(); $this->lang = new FakeLang(); }
        public function getSession() { return $this->session; } public function getLanguage() { return $this->lang; }
        public function getIdentity() { return $this->identity; } public object $identity;
        public function enqueueMessage($m, $t = 'message') { $this->messages[] = [$t, $m]; }
        public function redirect($u) { $this->redirects[] = $u; }
        public function get($k, $d = null) { return $d; } public function allowCache($a = null) {} public function set($k, $v) {} public function setHeader($k, $v, $r = false) {}
    }
    final class FakeRepo {
        public ?array $row; public array $subs = []; public array $log = [];
        public function __construct(?array $row = null) { $this->row = $row; }
        public function byUser($id) { return $this->row; }
        public function userIdForSub($sub) { return $this->subs[$sub] ?? 0; }
        public function assertAvailable($uid, $sub) {
            $owner = $this->userIdForSub($sub);
            if ($owner > 0 && $owner !== $uid) throw new \Joomla\Plugin\System\Googleauth\Service\IdentityConflictException(\Joomla\Plugin\System\Googleauth\Service\IdentityConflictException::GOOGLE_IN_USE);
            if ($this->row && $this->row['google_sub'] !== $sub) throw new \Joomla\Plugin\System\Googleauth\Service\IdentityConflictException(\Joomla\Plugin\System\Googleauth\Service\IdentityConflictException::ACCOUNT_ALREADY_LINKED);
        }
        public function link($uid, $sub, $consent = null) { $this->log[] = ['link', $uid, $sub]; $this->row = ['user_id' => $uid, 'google_sub' => $sub, 'consent_record' => $consent ?? '']; }
        public function replace($uid, $newSub, $consent = null, $expected = '') {
            if (!$this->row) throw new \Joomla\Plugin\System\Googleauth\Service\IdentityConflictException(\Joomla\Plugin\System\Googleauth\Service\IdentityConflictException::NOT_LINKED);
            if ($expected !== '' && $this->row['google_sub'] !== $expected) throw new \Joomla\Plugin\System\Googleauth\Service\IdentityConflictException(\Joomla\Plugin\System\Googleauth\Service\IdentityConflictException::NOT_LINKED);
            $owner = $this->userIdForSub($newSub);
            if ($owner > 0 && $owner !== $uid) throw new \Joomla\Plugin\System\Googleauth\Service\IdentityConflictException(\Joomla\Plugin\System\Googleauth\Service\IdentityConflictException::GOOGLE_IN_USE);
            $this->log[] = ['replace', $uid, $newSub, $expected, $consent];
            $this->row['google_sub'] = $newSub;
            if ($consent !== null) $this->row['consent_record'] = $consent;
        }
        public function deleteByUser($uid, $expected = '') {
            if (!$this->row || ($expected !== '' && $this->row['google_sub'] !== $expected)) throw new \Joomla\Plugin\System\Googleauth\Service\IdentityConflictException(\Joomla\Plugin\System\Googleauth\Service\IdentityConflictException::NOT_LINKED);
            $this->log[] = ['delete', $uid, $expected]; $this->row = null;
        }
    }
    final class Dummy {
        private const PENDING_LINK_KEY = 'googleauth.pending_link';
        private const PENDING_CONSENT_KEY = 'googleauth.pending_consent';
        use WorkflowTrait;
        public FakeApp $app; public FakeRepo $repo; public ?User $storedUser; public bool $accepted = true; public bool $passwordOk = true;
        public array $consentCalls = []; public array $oauthCalls = []; public array $logEntries = [];
        public object $params;
        public function __construct() {
            $this->app = new FakeApp();
            $this->storedUser = new User(7); $this->storedUser->username = 'alice'; $this->storedUser->password = 'hash';
            $this->app->identity = $this->storedUser;
            $this->repo = new FakeRepo();
            $this->params = new class { public function get($k, $d = null) { if ($k === 'require_consent') return 1; if ($k === 'client_id') return 'cid'; if ($k === 'client_secret') return 'sec'; if ($k === 'force_google_consent') return 0; return $d; } };
        }
        private function getApplication() { return $this->app; }
        private function loadLanguage() {}
        private function canAccessSite(User $u) { return $u->id > 0; }
        private function isMfaComplete() { return true; }
        private function identities() { return $this->repo; }
        private function loadUser(int $id) { return $this->storedUser; }
        private function hasAcceptedTerms(User $u) { return $this->accepted; }
        private function getRenewalReason(User $u) { return null; }
        private function beginConsent(array $subject, string $returnUrl = '') { $this->consentCalls[] = [$subject, $returnUrl]; }
        private function getCallbackUrl() { return 'https://example.test/index.php?option=com_ajax&plugin=googleauth&group=system&format=raw'; }
        private function storeOauthState($state, array $data) { $this->oauthCalls[] = $data; }
        private function log($level, $section, $message) { $this->logEntries[] = [$level, $section, $message]; }
        private function redirectHome($m, $t = 'message') { $this->app->enqueueMessage($m, $t); $this->app->redirect('HOME'); }
        private function confirmCurrentPassword(User $u, string $p) { return $this->passwordOk && $p === 'secret' && $u->password !== ''; }
        public function act() { $this->handleAccountAction(); }
        public function link(int $uid, string $sub, bool $replace = false) { $this->finishAccountLink($uid, $sub, '', 'https://example.test/index.php?option=com_users&view=profile', $replace); }
        public function confirm(int $uid, string $mode, string $sub) { $this->finishAccountConfirmation($uid, $mode, $sub, 'https://example.test/index.php?option=com_users&view=profile'); }
    }
    $fails = 0;
    function check($c, $m) { global $fails; if (!$c) { $fails++; echo "FAIL: $m\n"; } else { echo "ok - $m\n"; } }
    function lastMsg(Dummy $d) { $m = end($d->app->messages); return $m ? $m[1] : null; }
    function resetD(Dummy $d) { $d->app->messages = []; $d->app->redirects = []; $d->repo->log = []; $d->oauthCalls = []; $d->consentCalls = []; $d->logEntries = []; }
    $profile = 'https://example.test/index.php?option=com_users&view=profile';

    // --- handleAccountAction
    $d = new Dummy(); $d->repo->row = ['user_id' => 7, 'google_sub' => 'subA'];
    $d->app->input->post = new FakePost(['return' => base64_encode($profile), 'action' => 'unlink_google']);
    $d->act();
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_ERR_ACCOUNT_ACK', 'unlink_google requires acknowledgement');
    check(end($d->app->redirects) === $profile, 'redirects back to profile on missing ack');

    resetD($d); $d->app->input->post = new FakePost(['return' => base64_encode($profile), 'action' => 'unlink_google', 'confirm_ack' => '1']);
    $d->act();
    check(($d->oauthCalls[0]['link_action'] ?? null) === 'unlink' && ($d->oauthCalls[0]['link_user_id'] ?? 0) === 7, 'unlink_google starts OAuth with unlink action');

    resetD($d); $d->app->input->post = new FakePost(['return' => base64_encode($profile), 'action' => 'change_google']);
    $d->act();
    check(($d->oauthCalls[0]['link_action'] ?? null) === 'replace_reauth', 'change_google starts OAuth with replace_reauth');

    resetD($d); $d->passwordOk = false; $d->app->input->post = new FakePost(['return' => base64_encode($profile), 'action' => 'unlink_password', 'password' => 'bad']);
    $d->act();
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_ERR_ACCOUNT_PASSWORD', 'wrong password rejected');
    check($d->repo->row !== null, 'wrong password does not unlink');

    resetD($d); $d->passwordOk = true; $d->app->input->post = new FakePost(['return' => base64_encode($profile), 'action' => 'unlink_password', 'password' => 'secret']);
    $d->act();
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_MSG_UNLINKED', 'unlink_password unlinks and confirms');
    check($d->repo->row === null && count($d->repo->log) === 1 && $d->repo->log[0][0] === 'delete', 'deleteByUser called with expected sub');
    check(end($d->app->redirects) === $profile, 'unlink redirects to profile return');

    resetD($d); $d->repo->row = ['user_id' => 7, 'google_sub' => 'subA'];
    $d->app->session->set('googleauth.pending_link', ['user_id' => 7]);
    $d->app->input->post = new FakePost(['return' => base64_encode($profile), 'action' => 'change_password', 'password' => 'secret']);
    $d->act();
    check(($d->oauthCalls[0]['link_action'] ?? null) === 'replace', 'change_password starts OAuth with replace');
    check($d->app->session->get('googleauth.pending_link') === null, 'change_password clears pending link');
    check($d->repo->row !== null && $d->repo->row['google_sub'] === 'subA', 'old link kept until Google confirms');

    // non-POST rejected
    resetD($d); $d->app->input->method = 'GET'; $d->app->input->post = new FakePost([]);
    $d->act();
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_SESSION', 'non-POST account action rejected');
    $d->app->input->method = 'POST';

    // --- finishAccountLink
    resetD($d); $d->repo->row = null; $d->accepted = true; $d->link(7, 'subA', false);
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_MSG_LINKED', 'plain link succeeds');
    check($d->repo->row && $d->repo->row['google_sub'] === 'subA', 'plain link stores identity');

    resetD($d); $d->repo->row = ['user_id' => 7, 'google_sub' => 'subA']; $d->link(7, 'subB', false);
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_ACCOUNT_OTHER', 'non-replace link when already linked to other gives ACCOUNT_OTHER');
    check($d->repo->row['google_sub'] === 'subA', 'existing link untouched on conflict');

    resetD($d); $d->repo->row = null; $d->repo->subs = ['subX' => 9]; $d->link(7, 'subX', false);
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_GOOGLE_IN_USE', 'Google owned by another user gives GOOGLE_IN_USE');

    resetD($d); $d->repo->subs = []; $d->repo->row = ['user_id' => 7, 'google_sub' => 'subA', 'consent_record' => '{"keep":1}'];
    $d->link(7, 'subB', true);
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_MSG_RELINKED', 'replace succeeds with RELINKED');
    check($d->repo->row['google_sub'] === 'subB' && $d->repo->row['consent_record'] === '{"keep":1}', 'replace changes sub and preserves consent');
    check($d->repo->log[0][0] === 'replace' && $d->repo->log[0][3] === 'subA', 'replace passes expected previous sub');

    resetD($d); $d->repo->row = ['user_id' => 7, 'google_sub' => 'subB']; $d->link(7, 'subB', true);
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_MSG_SAME_GOOGLE_LINKED', 'replace with same sub shows same-account notice');
    check(count($d->repo->log) === 0, 'same sub does not update DB');

    resetD($d); $d->repo->subs = ['subX' => 9]; $d->link(7, 'subX', true);
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_ERR_LINK_GOOGLE_IN_USE', 'replace with Google owned by another user rejected');
    check($d->repo->row['google_sub'] === 'subB', 'old link preserved on failed replace');

    resetD($d); $d->repo->subs = []; $d->accepted = false; $d->link(7, 'subC', true);
    check(count($d->consentCalls) === 1 && $d->consentCalls[0][0]['replace_identity'] === true && $d->consentCalls[0][0]['previous_sub'] === 'subB', 'replace needing consent passes replace_identity and previous_sub');
    check($d->repo->row['google_sub'] === 'subB', 'link not replaced before consent accepted');

    resetD($d); $d->repo->row = null; $d->accepted = false; $d->link(7, 'subD', false);
    check(count($d->consentCalls) === 1 && empty($d->consentCalls[0][0]['replace_identity']) && $d->consentCalls[0][0]['link_only'] === true, 'plain link needing consent uses link_only without replace');

    // --- finishAccountConfirmation
    resetD($d); $d->accepted = true; $d->repo->row = ['user_id' => 7, 'google_sub' => 'subA']; $d->confirm(7, 'unlink', 'subB');
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_ERR_UNLINK_GOOGLE_MISMATCH', 'unlink reauth mismatch rejected');
    check($d->repo->row !== null, 'mismatch leaves link intact');

    resetD($d); $d->confirm(7, 'unlink', 'subA');
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_MSG_UNLINKED' && $d->repo->row === null, 'unlink reauth success removes link');

    resetD($d); $d->repo->row = ['user_id' => 7, 'google_sub' => 'subA']; $d->confirm(7, 'replace_reauth', 'subB');
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_ERR_CHANGE_GOOGLE_MISMATCH', 'replace reauth mismatch rejected');

    resetD($d); $d->confirm(7, 'replace_reauth', 'subA');
    check(($d->oauthCalls[0]['link_action'] ?? null) === 'replace', 'replace reauth success starts replace OAuth');
    check($d->repo->row['google_sub'] === 'subA', 'replace reauth does not alter link before new Google confirmed');

    resetD($d); $d->repo->row = null; $d->confirm(7, 'unlink', 'subA');
    check(lastMsg($d) === 'PLG_SYSTEM_GOOGLEAUTH_MSG_NOT_LINKED', 'reauth without link reports NOT_LINKED');

    exit($fails ? 1 : 0);
}
