<?php
namespace Joomla\Plugin\System\Googleauth\Extension;
define('_JEXEC', 1);
require __DIR__ . '/release/system/src/Extension/WorkflowTrait.php';

final class FakeInput {
    public array $get = [];
    public function getCmd($n, $d = '') { return $this->get[$n] ?? $d; }
    public function getString($n, $d = '') { return $this->get[$n] ?? $d; }
    public function getInt($n, $d = 0) { return isset($this->get[$n]) ? (int) $this->get[$n] : $d; }
}
final class FakeApp {
    public FakeInput $input;
    public object $identity;
    public function __construct() { $this->input = new FakeInput(); $this->identity = (object) ['id' => 7, 'username' => 'alice']; }
    public function getIdentity() { return $this->identity; }
}
final class Dummy {
    use WorkflowTrait;
    public FakeApp $app;
    public function __construct() { $this->app = new FakeApp(); }
    private function getApplication() { return $this->app; }
    public function place(string $body, string $markup): string { return $this->placeAccountPanel($body, $markup); }
    public function own(): bool { return $this->isOwnProfilePage(); }
}
$fails = 0;
function check($cond, $msg) { global $fails; if (!$cond) { $fails++; echo "FAIL: $msg\n"; } else { echo "ok - $msg\n"; } }

$d = new Dummy();
$m = '<SECTION_PANEL>';

// Joomla profile view
$d->app->input->get = ['option' => 'com_users', 'view' => 'profile'];
$body = '<html><head></head><body><div class="com-users-profile profile"><div class="page-header"><h1>Hi</h1></div><fieldset id="users-profile-core"></fieldset></div></body></html>';
$out = $d->place($body, $m);
check(strpos($out, $m . '</div></body>') !== false, 'Joomla profile: inserted before container closing div');
check($d->own() === true, 'Joomla profile view accepted as own profile');

// Joomla profile edit via task=profile.edit
$d->app->input->get = ['option' => 'com_users', 'task' => 'profile.edit', 'user_id' => '7'];
$body = '<html><head></head><body><div class="com-users-profile__edit profile-edit"><form id="member-profile"><div class="com-users-profile__edit-submit"><div class="controls"></div></div></form><div class="footer"></div></div></body></html>';
$out = $d->place($body, $m);
check(strpos($out, $m . '</div></body>') !== false && strpos($out, $m) > strpos($out, '</form>'), 'Joomla profile edit: inserted inside container after form');
check($d->own() === true, 'Joomla task=profile.edit accepted as own profile');
$d->app->input->get = ['option' => 'com_users', 'task' => 'profile.edit', 'user_id' => '8'];
check($d->own() === false, 'Joomla profile edit for another user_id rejected');
$d->app->input->get = ['option' => 'com_users', 'view' => 'profile', 'user_id' => 'alice'];
check($d->own() === true, 'Joomla profile with own username accepted');
$d->app->input->get = ['option' => 'com_users', 'task' => 'profile.edit', 'layout' => 'edit'];
check($d->own() === true, 'Joomla profile with view=profile&layout=edit accepted');

// Joomla profile view must not match __edit container
$d->app->input->get = ['option' => 'com_users', 'view' => 'profile'];
$body = '<html><head></head><body><div class="com-users-profile profile"><div class="x"></div></div></body></html>';
$out = $d->place($body, $m);
check(strpos($out, $m . '</div></body>') !== false, 'Joomla profile view regex does not match edit class');

// CB profile
$d->app->input->get = ['option' => 'com_comprofiler', 'view' => 'userprofile'];
$body = '<html><body><div class="cb_template cb_template_default cbProfile cbProfileList"><div class="cbContent"><table></table></div></div></body></html>';
$out = $d->place($body, $m);
check(strpos($out, $m . '</div></body>') !== false, 'CB profile: inserted before container closing div');
check($d->own() === true, 'CB view=userprofile accepted');
$d->app->input->get = ['option' => 'com_comprofiler', 'task' => 'userProfile', 'user' => '7'];
check($d->own() === true, 'CB task=userProfile with own numeric user accepted');
$d->app->input->get = ['option' => 'com_comprofiler', 'task' => 'userProfile', 'user' => 'bob'];
check($d->own() === false, 'CB task=userProfile with foreign username rejected');
$d->app->input->get = ['option' => 'com_comprofiler', 'task' => 'userProfile', 'uid' => '8'];
check($d->own() === false, 'CB task=userProfile with foreign uid rejected');
$d->app->input->get = ['option' => 'com_comprofiler', 'task' => 'usersList'];
check($d->own() === false, 'CB users list rejected');

// CB edit
$d->app->input->get = ['option' => 'com_comprofiler', 'task' => 'userDetails'];
$body = '<html><body><div class="cb_template cb_template_default cbEditProfile cbEditProfileTab"><form id="cbcheckedadminForm"><div class="row"></div></form><div class="cbProfileEditButtons"></div></div></body></html>';
$out = $d->place($body, $m);
check(strpos($out, $m . '</div></body>') !== false, 'CB edit: inserted inside container after form');
check($d->own() === true, 'CB task=userDetails accepted');

// Fallback when container missing
$d->app->input->get = ['option' => 'com_users', 'view' => 'profile'];
$body = '<html><body><div class="custom-profile">x</div></body></html>';
$out = $d->place($body, $m);
check(strpos($out, $m . '</body>') !== false, 'Fallback before </body> when container missing');

// Other option not own profile
$d->app->input->get = ['option' => 'com_content'];
check($d->own() === false, 'Non-profile component rejected');

exit($fails ? 1 : 0);
