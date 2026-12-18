<?php
namespace Joomla\CMS\Session { final class Session { public static function getFormToken() { return 'tok123'; } public static function checkToken($m='post') { return true; } } }
namespace Joomla\CMS\Uri { final class Uri { public $s; public function __construct($s=''){ $this->s=$s; } public static function root($pathonly=false){ return $pathonly ? '/sub' : 'https://example.test/sub/'; } public static function getInstance(){ return new self('https://example.test/sub/index.php?option=com_users&view=profile'); } public function delVar($k){} public function getVar($k){ return null; } public function setVar($k,$v){} public function toString(){ return $this->s; } } }
namespace Joomla\CMS\Language { final class Text { public static function _($k){ if ($k === 'PLG_SYSTEM_GOOGLEAUTH_PENDING_LINK_NOTICE') return 'Pending link for %s'; return $k; } } }
namespace {
define('_JEXEC', 1);
require __DIR__ . '/release/system/src/Extension/WorkflowTrait.php';
}
namespace Joomla\Plugin\System\Googleauth\Extension {
final class FakeInput { public array $get = []; public function getCmd($n,$d=''){return $this->get[$n]??$d;} public function getString($n,$d=''){return $this->get[$n]??$d;} public function getInt($n,$d=0){return isset($this->get[$n])?(int)$this->get[$n]:$d;} }
final class FakeSession { public array $d=[]; public function get($k,$def=null){return $this->d[$k]??$def;} public function set($k,$v){$this->d[$k]=$v;} public function clear($k){unset($this->d[$k]);} }
final class FakeLang { public function getTag(){return 'ru-RU';} }
final class FakeApp {
  public FakeInput $input; public FakeSession $session; public FakeLang $lang; public string $body='';
  public array $headers=[];
  public function __construct(){ $this->input=new FakeInput(); $this->session=new FakeSession(); $this->lang=new FakeLang(); }
  public function getInput(){return $this->input;} public function getSession(){return $this->session;}
  public function getLanguage(){return $this->lang;} public function getBody(){return $this->body;} public function setBody($b){$this->body=$b;}
  public function setHeader($k,$v,$r=false){$this->headers[$k]=$v;} public function allowCache($a=null){} public function set($k,$v){}
  public function get($k,$d=null){return $d;} public function getIdentity(){return (object)['id'=>7,'username'=>'alice'];}
}
final class FakeRepo { public $row; public function __construct($row){$this->row=$row;} public function byUser($id){return $this->row;} public function userIdForSub($s){return 0;} }
final class Dummy {
  private const PENDING_LINK_KEY = 'googleauth.pending_link';
  private const PENDING_CONSENT_KEY = 'googleauth.pending_consent';
  use WorkflowTrait;
  public FakeApp $app; public FakeRepo $repo;
  public function __construct(){ $this->app=new FakeApp(); }
  private function getApplication(){ return $this->app; }
  private function loadLanguage(){}
  private function identities(){ return $this->repo; }
  private function canAccessSite($u){ return true; }
  private function isMfaComplete(){ return true; }
  private function getCallbackUrl(){ return 'https://example.test/sub/index.php?option=com_ajax&plugin=googleauth&group=system&format=raw'; }
  private function getProfileUrl(){ return 'https://example.test/sub/index.php?option=com_users&view=profile'; }
  private function ttl($k,$d){ return 600; }
  private function log($l,$s,$m){}
  public function panel(){ $this->injectLinkPanel(); }
}
$fails=0; function check($c,$m){ global $fails; if(!$c){$fails++; echo "FAIL: $m\n";} else echo "ok - $m\n"; }

$d = new Dummy();
$d->app->input->get = ['option'=>'com_users','view'=>'profile'];
$d->app->body = '<html><head><title>x</title></head><body><div class="com-users-profile profile"><p>profile</p></div></body></html>';
$d->repo = new FakeRepo(null);
$d->panel();
$out = $d->app->body;
check(strpos($out, 'rel="stylesheet" href="/sub/media/plg_system_googleauth/css/account.css?v=1.11.0"') !== false, 'unlinked: account.css linked');
check(strpos($out, 'src="/sub/media/plg_system_googleauth/js/account.js?v=1.11.0"') !== false, 'unlinked: account.js linked');
check(strpos($out, 'task=link') !== false && strpos($out, 'name="tok123" value="1"') !== false, 'unlinked: link form with CSRF');
check(strpos($out, 'data-googleauth-autostart') === false, 'unlinked without pending: no autostart');
check(strpos($out, '<section class="googleauth-account-panel"') !== false, 'unlinked: panel rendered');
check(strpos($out, '<section class="googleauth-account-panel"') < strpos($out, '</div></body>'), 'unlinked: panel inside profile container');

// pending link
$d->app->body = '<html><head></head><body><div class="com-users-profile profile"><p>profile</p></div></body></html>';
$d->app->session->set('googleauth.pending_link', ['user_id'=>7,'email'=>'user@example.test','created_at'=>time(),'google_sub'=>'s1']);
$d->panel();
$out = $d->app->body;
check(strpos($out, 'data-googleauth-autostart="1"') !== false, 'pending: autostart enabled');
check(strpos($out, 'Pending link for') !== false && strpos($out, 'googleauth-account-panel__notice') !== false, 'pending: notice shown');
check(strpos($out, 'PLG_SYSTEM_GOOGLEAUTH_CONTINUE_LINK_BUTTON') !== false, 'pending: continue button label');
check(strpos($out, 'user@example.test') !== false && strpos($out, '%s') === false, 'pending: notice has email substituted');
check($d->app->session->get('googleauth.pending_link') !== null, 'pending: stays until link starts or expires');

// linked panel
$d->app->body = '<html><head></head><body><div class="com-users-profile profile"><p>profile</p></div></body></html>';
$d->app->session->set('googleauth.pending_link', ['user_id'=>7,'email'=>'user@example.test','created_at'=>time(),'google_sub'=>'s1']);
$d->repo = new FakeRepo(['user_id'=>7,'google_sub'=>'s1','consent_record'=>'','welcome_count'=>0,'legacy_user'=>0]);
$d->panel();
$out = $d->app->body;
check(strpos($out, 'data-googleauth-autostart') === false, 'linked: autostart removed');
check($d->app->session->get('googleauth.pending_link') === null, 'linked: pending cleared');
foreach (['change_password','unlink_password','change_google','unlink_google','task=account','confirm_ack','autocomplete="current-password"','name="tok123" value="1"'] as $needle) {
    check(strpos($out, $needle) !== false, "linked: contains $needle");
}
check(substr_count($out, 'name="tok123" value="1"') === 3, 'linked: CSRF token in every action form');
check(substr_count($out, 'task=account') === 3, 'linked: all forms post to task=account');
exit($fails ? 1 : 0);
}



