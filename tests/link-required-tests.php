<?php
namespace Joomla\CMS\Session { final class Session { public static function getFormToken() { return 'tok'; } } }
namespace Joomla\CMS\Router { final class Route { public static function _($url, $xhtml = true) { return 'https://example.test/' . $url; } } }
namespace Joomla\CMS\Uri {
    final class Uri {
        private string $base; private array $query = [];
        public function __construct($url = '') {
            $p = parse_url((string) $url);
            $this->base = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? 'example.test') . ($p['path'] ?? '/');
            if (!empty($p['query'])) { parse_str($p['query'], $this->query); }
        }
        public static function root($pathonly = false) { return $pathonly ? '' : 'https://example.test/'; }
        public static function getInstance() { return new self('https://example.test/index.php?option=com_users&view=login'); }
        public function setVar($k, $v) { $this->query[$k] = $v; return $this; }
        public function delVar($k) { unset($this->query[$k]); return $this; }
        public function getVar($k) { return $this->query[$k] ?? null; }
        public function toString() { return $this->base . ($this->query ? '?' . http_build_query($this->query) : ''); }
    }
}
namespace Joomla\CMS\Language { final class Text { public static function _($k) { if ($k === 'PLG_SYSTEM_GOOGLEAUTH_LINK_REQUIRED_MESSAGE') return 'У вас уже есть аккаунт с почтой %s. Войдите.'; return $k; } } }
namespace Joomla\CMS\Component { final class ComponentHelper { public static function getParams($c) { return new class { public function get($k, $d = null) { return $d; } }; } } }
namespace Joomla\CMS\User { class User { public $id = 0; public $username = ''; public function __construct($id = 0) { $this->id = $id; } } }
namespace {
    define('_JEXEC', 1);
    require __DIR__ . '/release/system/src/Service/IdentityConflictException.php';
    require __DIR__ . '/release/system/src/Service/PluginMessages.php';
    require __DIR__ . '/release/system/src/Extension/WorkflowTrait.php';
}
namespace Joomla\Plugin\System\Googleauth\Extension {
    final class FakeInput {
        public array $get = [];
        public function getInt($n, $d = 0) { return isset($this->get[$n]) ? (int) $this->get[$n] : $d; }
        public function getString($n, $d = '') { return $this->get[$n] ?? $d; }
        public function getCmd($n, $d = '') { return $this->get[$n] ?? $d; }
    }
    final class FakeSession { public array $d = []; public function get($k, $def = null) { return $this->d[$k] ?? $def; } public function set($k, $v) { $this->d[$k] = $v; } public function clear($k) { unset($this->d[$k]); } }
    final class FakeLang { public function getTag() { return 'ru-RU'; } public function isRtl() { return false; } }
    final class FakeApp {
        public FakeInput $input; public FakeSession $session; public FakeLang $lang; public string $body = ''; public array $redirects = []; public array $cacheCalls = []; public array $headers = [];
        public object $identity;
        public function __construct() { $this->input = new FakeInput(); $this->session = new FakeSession(); $this->lang = new FakeLang(); $this->identity = new \Joomla\CMS\User\User(0); }
        public function getSession() { return $this->session; }
        public function getLanguage() { return $this->lang; }
        public function getIdentity() { return $this->identity; }
        public function getBody() { return $this->body; }
        public function setBody($b) { $this->body = $b; }
        public function redirect($u) { $this->redirects[] = $u; }
        public function allowCache($a = null) { $this->cacheCalls[] = ['allowCache', $a]; }
        public function set($k, $v) { $this->cacheCalls[] = ['set', $k, $v]; }
        public function setHeader($k, $v, $r = false) { $this->headers[$k] = $v; }
    }
    final class Dummy {
        private const PENDING_LINK_KEY = 'googleauth.pending_link';
        private const PENDING_CONSENT_KEY = 'googleauth.pending_consent';
        use WorkflowTrait;
        public FakeApp $app; public object $params; public int $blur = 8;
        public function __construct() { $this->app = new FakeApp(); $this->params = $this; }
        public function get($k, $d = null) { if ($k === 'consent_blur') return $this->blur; return $d; }
        private function getApplication() { return $this->app; }
        private function loadLanguage() {}
        private function getProfileUrl() { return 'https://example.test/index.php?option=com_users&view=profile'; }
        private function log($l, $s, $m) {}
        public function start($user, $email, $sub, $returnUrl) { $this->beginPendingLink($user, $email, $sub, $returnUrl); }
        public function inject() { return $this->injectLinkRequiredNotice(); }
        public function cancel() { return $this->cancelPendingLink(); }
    }
    $fails = 0;
    function check($c, $m) { global $fails; if (!$c) { $fails++; echo "FAIL: $m\n"; } else { echo "ok - $m\n"; } }

    $d = new Dummy();
    $profile = 'https://example.test/index.php?option=com_users&view=profile';
    $source = 'https://example.test/index.php?option=com_users&view=login';
    $d->start(new \Joomla\CMS\User\User(7), 'user@example.test', 'sub-1', $source);
    $pending = $d->app->session->get('googleauth.pending_link');
    check(is_array($pending) && $pending['user_id'] === 7 && $pending['email'] === 'user@example.test', 'pending stored for existing account');
    check(($pending['return_url'] ?? '') === $profile && ($pending['source_url'] ?? '') === $source, 'pending stores profile return_url and source_url');
    $redirect = end($d->app->redirects);
    parse_str((string) parse_url((string) $redirect, PHP_URL_QUERY), $q);
    check(($q['googleauth_link_required'] ?? null) === '1' && str_starts_with((string) $redirect, 'https://example.test/index.php'), 'redirects back to source page with warning marker');
    check(($q['option'] ?? '') === 'com_users' && ($q['view'] ?? '') === 'login', 'source query parameters preserved');

    $d->app->input->get = ['googleauth_link_required' => '1'];
    $d->app->body = '<html><head><title>Login</title></head><body><header>Site header</header><main><form id="login-form"><input name="username"></form></main><footer>Footer</footer></body></html>';
    $d->app->identity = new \Joomla\CMS\User\User(0);
    $injected = $d->inject();
    $out = $d->app->body;
    check($injected === true, 'notice injected for guest with marker');
    check(strpos($out, 'id="googleauth-link-overlay"') !== false && strpos($out, 'class="googleauth-overlay googleauth-blur-8"') !== false, 'overlay uses consent overlay and blur class');
    check(strpos($out, 'role="alertdialog" aria-modal="true"') !== false, 'overlay is a modal alert dialog');
    check(strpos($out, 'rel="stylesheet" href="/media/plg_system_googleauth/css/consent.css?v=1.11.0"') !== false, 'consent.css linked with new cache-busting version');
    check(strpos($out, 'src="/media/plg_system_googleauth/js/link_required.js?v=1.11.0"') !== false, 'link_required.js linked');
    check(strpos($out, 'class="googleauth-modal googleauth-link-modal" tabindex="-1"') !== false, 'uses same consent modal card');
    check(strpos($out, 'googleauth-link-title') !== false && strpos($out, 'PLG_SYSTEM_GOOGLEAUTH_LINK_REQUIRED_TITLE') !== false, 'title rendered from language key');
    check(strpos($out, 'PLG_SYSTEM_GOOGLEAUTH_LINK_REQUIRED_HINT') !== false, 'hint rendered');
    check(strpos($out, 'class="googleauth-submit" href="https://example.test/index.php?option=com_users&amp;view=login&amp;return=') !== false, 'login button is consent-style primary action');
    $encodedProfile = base64_encode($profile);
    check(strpos($out, $encodedProfile) !== false, 'login link returns to profile after sign-in');
    $cancelExpected = htmlspecialchars($source . '&googleauth_link_cancel=1', ENT_QUOTES, 'UTF-8');
    check(strpos($out, 'class="googleauth-cancel" href="' . $cancelExpected . '"') !== false, 'cancel link clears pending through source page');
    check(strpos($out, 'class="googleauth-close" href="' . $cancelExpected . '"') !== false, 'close link clears pending through source page');
    check(strpos($out, '<script defer src="/media/plg_system_googleauth/js/link_required.js') < strpos($out, '</body>') && strpos($out, 'id="googleauth-link-overlay"') < strpos($out, '</body>'), 'overlay and script injected before closing body');
    check(strpos($out, '<header>Site header</header>') !== false && strpos($out, '<main>') !== false, 'underlying page markup preserved for blur');
    check(strpos($out, 'googleauth-standalone') === false, 'no standalone page markup remains');
    check(!empty($d->app->headers['Cache-Control']), 'caching disabled with no-store header');
    check($d->app->session->get('googleauth.pending_link') !== null, 'pending remains after rendering warning');

    // Cancel clears pending and returns to the clean source page.
    $c1 = new Dummy();
    $c1->app->session->set('googleauth.pending_link', $pending);
    $c1->app->input->get = ['googleauth_link_cancel' => '1'];
    $c1->app->body = '<html><body>source page</body></html>';
    check($c1->cancel() === true, 'cancel request is handled');
    check($c1->app->session->get('googleauth.pending_link') === null, 'cancel clears pending link');
    check(end($c1->app->redirects) === $source, 'cancel redirects to clean source page without plugin params');
    check($c1->inject() === false && strpos($c1->app->body, 'googleauth-link-overlay') === false, 'cancel renders no warning overlay');

    $c2 = new Dummy();
    $c2->app->input->get = ['googleauth_link_cancel' => '1'];
    check($c2->cancel() === false && empty($c2->app->redirects), 'cancel without pending does nothing');

    // No marker
    $d2 = new Dummy();
    $d2->app->session->set('googleauth.pending_link', $pending);
    $d2->app->body = '<html><body>page</body></html>';
    check($d2->inject() === false && $d2->app->body === '<html><body>page</body></html>', 'no injection without marker');

    // Logged-in user
    $d3 = new Dummy();
    $d3->app->input->get = ['googleauth_link_required' => '1'];
    $d3->app->session->set('googleauth.pending_link', $pending);
    $d3->app->identity = new \Joomla\CMS\User\User(7);
    check($d3->inject() === false, 'no warning overlay for logged-in user');

    // Expired pending
    $d4 = new Dummy();
    $d4->app->input->get = ['googleauth_link_required' => '1'];
    $expired = $pending; $expired['created_at'] = time() - 3600;
    $d4->app->session->set('googleauth.pending_link', $expired);
    check($d4->inject() === false && $d4->app->session->get('googleauth.pending_link') === null, 'expired pending warning not shown and cleared');

    // Missing pending
    $d5 = new Dummy();
    $d5->app->input->get = ['googleauth_link_required' => '1'];
    check($d5->inject() === false, 'marker without pending does nothing');

    // Blur param clamping
    $d6 = new Dummy(); $d6->blur = 12; $d6->app->input->get = ['googleauth_link_required' => '1']; $d6->app->session->set('googleauth.pending_link', $pending); $d6->app->body = '<html><body>x</body></html>';
    $d6->inject();
    check(strpos($d6->app->body, 'googleauth-blur-12') !== false, 'uses configured consent_blur value');
    $d7 = new Dummy(); $d7->blur = 99; $d7->app->input->get = ['googleauth_link_required' => '1']; $d7->app->session->set('googleauth.pending_link', $pending); $d7->app->body = '<html><body>x</body></html>';
    $d7->inject();
    check(strpos($d7->app->body, 'googleauth-blur-24') !== false, 'blur value clamped to 24');

    // Escaping
    $d8 = new Dummy(); $d8->app->input->get = ['googleauth_link_required' => '1'];
    $xss = $pending; $xss['email'] = '<b>evil</b>@example.test';
    $d8->app->session->set('googleauth.pending_link', $xss); $d8->app->body = '<html><body>x</body></html>';
    $d8->inject();
    check(strpos($d8->app->body, '<b>evil</b>') === false && strpos($d8->app->body, '&lt;b&gt;evil&lt;/b&gt;@example.test') !== false, 'email is HTML-escaped in warning');

    // Fallback when no </body>
    $d9 = new Dummy(); $d9->app->input->get = ['googleauth_link_required' => '1']; $d9->app->session->set('googleauth.pending_link', $pending); $d9->app->body = '<div>fragment</div>';
    $d9->inject();
    check(strpos($d9->app->body, '<div>fragment</div><link rel="stylesheet"') === 0 || strpos($d9->app->body, 'googleauth-link-overlay') !== false, 'appends overlay when </body> is absent');

    exit($fails ? 1 : 0);
}
