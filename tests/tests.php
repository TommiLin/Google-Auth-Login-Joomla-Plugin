<?php
// Isolated regression harness: production plugin code, SQLite DB, mocked Joomla/Google boundaries.
namespace Joomla\Event {
    interface SubscriberInterface {}
    interface EventInterface { public function getArguments(); }
    class Priority { const HIGH = 200; }
    class Event implements EventInterface {
        public function __construct(public array $args=[]) {}
        public function getArguments(){return $this->args;}
        public function getArgument($key,$default=null){return $this->args[$key]??$default;}
        public function setArgument($key,$value){$this->args[$key]=$value;}
    }
}
namespace Joomla\Registry {
    class Registry {
        public function __construct(public array $data=[]){}
        public function get($key,$default=null){return $this->data[$key]??$default;}
        public function set($key,$value){$this->data[$key]=$value;}
    }
}
namespace Joomla\Database {
    interface DatabaseInterface {}
    trait DatabaseAwareTrait {
        private $database;
        public function setDatabase($db){$this->database=$db;}
        protected function getDatabase(){return $this->database;}
    }
}
namespace Joomla\CMS\Plugin {
    class CMSPlugin {
        public $params; private $application;
        public function __construct($dispatcher=null,$config=[]){$this->params=new \Joomla\Registry\Registry($config['params']??[]);}
        public function setApplication($app){$this->application=$app;}
        protected function getApplication(){return $this->application;}
        public function loadLanguage(){return true;}
    }
    class PluginHelper {
        public static bool $enabled=true;
        public static function isEnabled($group,$name){return self::$enabled;}
    }
}
namespace Joomla\CMS {
    class Factory {
        public static $app,$db;
        public static function getApplication(){return self::$app;}
        public static function getDate(){return new class {public function toSql(){return gmdate('Y-m-d H:i:s');}};}
        public static function getContainer(){return new class {
            public function get($name){return $name===\Joomla\Database\DatabaseInterface::class ? Factory::$db : new \UserFactory;}
        };}
    }
}
namespace Joomla\CMS\Component {
    class ComponentHelper {
        public static $params;
        public static function getParams($name){return self::$params;}
        public static function isEnabled($name){return false;}
    }
}
namespace Joomla\CMS\Language {
    class Text {
        public static $strings=[];
        public static function _($key){return self::$strings[$key]??$key;}
        public static function sprintf($key,...$args){return sprintf(self::_($key),...$args);}
    }
}
namespace Joomla\CMS\Form\Field {
    class TextareaField {
        protected $value='', $element=[], $name='jform[params][welcome]', $id='welcome';
        public function setupTest($value,$language,$kind){$this->value=$value;$this->element=['welcomelang'=>$language,'messagekind'=>$kind];$this->name='jform[params][welcome_'.$kind.'_'.$language.']';$this->id='welcome_'.$kind.'_'.$language;}
        protected function getInput(){return '<textarea name="'.$this->name.'">'.htmlspecialchars($this->value,ENT_QUOTES,'UTF-8').'</textarea>';}
        public function renderField($options=[]){return '<div class="control-group"><label>Message</label>'.$this->getInput().'</div>';}
    }
}
namespace Joomla\CMS\User {
    interface UserFactoryInterface {}
    class User {
        public int $id=0,$block=0,$guest=1,$requireReset=0;
        public string $username='',$email='',$name='';
        public array $params=[];
        public bool $allowed=true;
        public static array $offlineUsers=[];
        public function set($key,$value){$this->$key=$value;}
        public function setParam($key,$value){$this->params[$key]=$value;}
        public function getParam($key,$default=null){return $this->params[$key]??$default;}
        public function authorise($action){return $this->allowed && ($action!=='core.login.offline' || isset(self::$offlineUsers[$this->id]));}
        public function save(){
            $db=\Joomla\CMS\Factory::$db;
            if (!$this->id) {
                $stmt=$db->pdo->prepare('INSERT INTO users(username,email,name,params,block) VALUES (?,?,?,?,?)');
                $stmt->execute([$this->username,$this->email,$this->name,json_encode($this->params),$this->block]);
                $this->id=(int)$db->pdo->lastInsertId();
            }
            return true;
        }
        public function getError(){return '';}
    }
    class UserHelper {public static function hashPassword($s){return password_hash($s,PASSWORD_DEFAULT);}}
}
namespace Joomla\CMS\Authentication {
    class Authentication {const STATUS_SUCCESS=1; const STATUS_FAILURE=4;}
    #[\AllowDynamicProperties] class AuthenticationResponse {public int $status=4;}
}
namespace Joomla\CMS\Event\User {
    class AuthenticationEvent {
        public function __construct(public array $credentials,public object $response){}
        public function getCredentials(){return $this->credentials;}
        public function getAuthenticationResponse(){return $this->response;}
    }
}
namespace Joomla\CMS\Session {
    class Session {
        public static bool $valid=true;
        public static function checkToken($where){return self::$valid;}
        public static function getFormToken(){return 'csrf';}
    }
}
namespace Joomla\CMS\Router {class Route {public static function _($url,$x=false){return 'https://example.test/'.$url;}}}
namespace Joomla\CMS\Uri {
    class Uri {
        public static string $current='https://example.test/articles/one';
        public array $parts,$query=[];
        public function __construct($url){$this->parts=parse_url($url);parse_str($this->parts['query']??'',$this->query);}
        public static function root($path=false){return $path?'':'https://example.test/';}
        public static function getInstance(){return new self(self::$current);}
        public static function isInternal($url){return str_starts_with($url,'https://example.test/');}
        public function delVar($key){unset($this->query[$key]);}
        public function setVar($key,$value){$this->query[$key]=$value;}
        public function getVar($key){return $this->query[$key]??null;}
        public function toString($parts=null){
            $p=$this->parts;$url=($p['scheme']??'https').'://'.($p['host']??'example.test').(isset($p['port'])?':'.$p['port']:'').($p['path']??'/');
            return $url.($this->query?'?'.http_build_query($this->query):'').(isset($p['fragment'])?'#'.$p['fragment']:'');
        }
    }
}
namespace Joomla\CMS\Http {
    class HttpFactory {
        public static array $profile=['sub'=>'10001','email'=>'new@example.test','email_verified'=>true,'name'=>'New User'];
        public static array $post=[];
        public static function getHttp(){return new class {
            public function post($url,$body,$headers){parse_str($body,HttpFactory::$post);return (object)['code'=>200,'body'=>'{"access_token":"test-token"}'];}
            public function get($url,$headers=[]){return (object)['code'=>200,'body'=>json_encode(HttpFactory::$profile)];}
        };}
    }
}
namespace Joomla\CMS\Log {
    class Log {const ALL=255,ERROR=1,WARNING=2,INFO=4;public static array $messages=[];
        public static function addLogger(...$args){}
        public static function add($msg,...$args){self::$messages[]=$msg;}
    }
}
namespace Joomla\CMS\Installer {class InstallerAdapter {}}
namespace {
    define('_JEXEC',1);define('JVERSION','4.4.14');define('JPATH_ROOT',__DIR__.'/image-fixture');
    error_reporting(E_ALL & ~E_DEPRECATED);
    set_error_handler(function($level,$message,$file,$line){if(error_reporting() & $level)throw new \ErrorException($message,0,$level,$file,$line);});
    class Query {
        public string $kind='select',$table='';public array $select=['*'],$conditions=[],$sets=[],$fields=[],$values=[],$orders=[];
        public function select($x){$this->select=is_array($x)?$x:[$x];return $this;}
        public function from($x){$this->table=$x;return $this;}
        public function where($x){$this->conditions[]=$x;return $this;}
        public function insert($x){$this->kind='insert';$this->table=$x;return $this;}
        public function update($x){$this->kind='update';$this->table=$x;return $this;}
        public function delete($x){$this->kind='delete';$this->table=$x;return $this;}
        public function columns($x){$this->fields=$x;return $this;}
        public function values($x){$this->values[]=$x;return $this;}
        public function set($x){$this->sets[]=$x;return $this;}
        public function order($x){$this->orders[]=$x;return $this;}
        public function __toString(){
            $sql=match($this->kind){
                'insert'=>'INSERT INTO '.$this->table.' ('.implode(',',$this->fields).') VALUES ('.implode('),(',$this->values).')',
                'update'=>'UPDATE '.$this->table.' SET '.implode(',',$this->sets),
                'delete'=>'DELETE FROM '.$this->table,
                default=>'SELECT '.implode(',',$this->select).' FROM '.$this->table};
            return $sql.($this->conditions?' WHERE '.implode(' AND ',$this->conditions):'').($this->orders?' ORDER BY '.implode(',',$this->orders):'');
        }
    }
    class DB implements \Joomla\Database\DatabaseInterface {
        public \PDO $pdo;public string $sql='';public $stmt;public bool $cbAvailable=false;
        public function __construct(){
            $this->pdo=new \PDO('sqlite::memory:');$this->pdo->setAttribute(\PDO::ATTR_ERRMODE,\PDO::ERRMODE_EXCEPTION);
            $this->pdo->exec('CREATE TABLE googleauth_identities(user_id INTEGER PRIMARY KEY,google_sub TEXT NOT NULL UNIQUE,consent_record TEXT NOT NULL,welcome_count INTEGER NOT NULL DEFAULT 0,legacy_user INTEGER NOT NULL DEFAULT 0)');
            $this->pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY AUTOINCREMENT,username TEXT UNIQUE,email TEXT UNIQUE,name TEXT,params TEXT,block INTEGER DEFAULT 0)');
            $this->pdo->exec('CREATE TABLE extensions(type TEXT,folder TEXT,element TEXT,enabled INTEGER)');
            $this->pdo->exec('CREATE TABLE comprofiler(id INTEGER PRIMARY KEY,user_id INTEGER,avatar TEXT,confirmed INTEGER,approved INTEGER,firstname TEXT,lastname TEXT,avatarapproved INTEGER DEFAULT 0)');
        }
        public function getQuery($x){return new Query;}
        public function quoteName($x){return is_array($x)?array_map(fn($s)=>$this->quoteName($s),$x):'"'.str_replace('#__','',$x).'"';}
        public function quote($x){return $this->pdo->quote($x);}
        public function setQuery($q,$offset=0,$limit=0){$this->sql=str_replace('#__','',(string)$q).($limit?' LIMIT '.$limit.' OFFSET '.$offset:'');return $this;}
        public function execute(){
            if (str_starts_with(trim($this->sql),'CREATE TABLE IF NOT EXISTS "googleauth_identities"')) return true;
            $this->stmt=$this->pdo->query($this->sql);return true;
        }
        public function loadAssoc(){$this->execute();return $this->stmt->fetch(\PDO::FETCH_ASSOC)?:null;}
        public function loadAssocList(){$this->execute();return $this->stmt->fetchAll(\PDO::FETCH_ASSOC);}
        public function loadResult(){$this->execute();return $this->stmt->fetchColumn();}
        public function loadColumn(){$this->execute();return $this->stmt->fetchAll(\PDO::FETCH_COLUMN);}
        public function loadObject(){$a=$this->loadAssoc();return $a?(object)$a:null;}
        public function getAffectedRows(){return $this->stmt->rowCount();}
        public function transactionStart(){$this->pdo->beginTransaction();}
        public function transactionCommit(){$this->pdo->commit();}
        public function transactionRollback(){if($this->pdo->inTransaction())$this->pdo->rollBack();}
        public function getTableList(){return $this->cbAvailable?['comprofiler']:[];}
        public function getPrefix(){return '';}
        public function getServerType(){return 'postgresql';}
        public function splitSql($text){return explode(';',$text);}
    }
    class UserFactory {
        public function loadUserById($id){
            $stmt=\Joomla\CMS\Factory::$db->pdo->prepare('SELECT * FROM users WHERE id=?');$stmt->execute([$id]);$row=$stmt->fetch(\PDO::FETCH_ASSOC);
            $user=new \Joomla\CMS\User\User;
            if($row){foreach($row as $k=>$v){$user->$k=$k==='params'?json_decode($v,true):$v;}}
            return $user;
        }
    }
    class Store {
        public array $data=[];public int $forks=0;
        public function get($k,$d=null){return $this->data[$k]??$d;}
        public function set($k,$v){$this->data[$k]=$v;}
        public function clear($k){unset($this->data[$k]);}
        public function fork(){$this->forks++;}
    }
    class Input {
        public $post,$server;public string $method='GET';
        public function __construct(public array $data=[],$child=false){if(!$child){$this->post=new self([],true);$this->server=new self([],true);}}
        public function getString($k,$d=null){return array_key_exists($k,$this->data)?(string)$this->data[$k]:$d;}
        public function getCmd($k,$d=''){return $this->getString($k,$d);}
        public function getInt($k,$d=0){return (int)($this->data[$k]??$d);}
        public function getMethod(){return $this->method;}
    }
    class App {
        public Store $session; public Input $input;public $user; public array $headers=[],$messages=[],$config=[];
        public string $body='<html><head></head><body><main><h1>Site page</h1><form id="login-form"></form></main></body></html>',$redirect='',$client='site';
        public bool $modern=false,$veto=false;
        public string $languageTag='uk-UA';
        public function __construct(){$this->session=new Store;$this->input=new Input;$this->user=new \Joomla\CMS\User\User;}
        public function getSession(){return $this->session;}
        public function getIdentity(){return $this->user;}
        public function loadIdentity($user){$this->user=$user;}
        public function isClient($name){return $this->client===$name;}
        public function getDocument(){return new class {public function getType(){return 'html';}};}
        public function getLanguage(){return new class($this->languageTag) {public function __construct(private string $tag){}public function getTag(){return $this->tag;}public function isRtl(){return false;}};}
        public function getBody(){return $this->body;}
        public function setBody($s){$this->body=$s;}
        public function set($k,$v){$this->config[$k]=$v;}
        public function get($k,$d=null){return $this->config[$k]??$d;}
        public function allowCache($x){}
        public function setHeader($k,$v,$x){$this->headers[$k]=$v;}
        public function sendHeaders(){}
        public function redirect($url){$this->redirect=$url;}
        public function enqueueMessage($s,$type){$this->messages[]=[$s,$type];}
        public function close(){}
        public function login($credentials,$options){
            $bridge=new \Joomla\Plugin\Authentication\Googleauthbridge\Extension\Googleauthbridge;$bridge->setApplication($this);
            $response=new \Joomla\CMS\Authentication\AuthenticationResponse;
            if($this->modern)$bridge->authenticate(new \Joomla\CMS\Event\User\AuthenticationEvent($credentials,$response));
            else $bridge->onUserAuthenticate($credentials,$options,$response);
            if($response->status!==1)return false;
            $id=\Joomla\CMS\Factory::$db->pdo->query('SELECT id FROM users WHERE username='.\Joomla\CMS\Factory::$db->quote($response->username))->fetchColumn();
            $this->user=(new UserFactory)->loadUserById($id);$this->user->guest=0;
            $this->session->set('user',$this->user);$this->session->fork();$this->session->set('com_users.mfa_checked',0);
            return !$this->veto;
        }
    }
    require __DIR__.'/release/system/src/Service/IdentityConflictException.php';
    require __DIR__.'/release/system/src/Service/IdentityRepository.php';
    require __DIR__.'/release/system/src/Service/WelcomeMessages.php';
    require __DIR__.'/release/system/src/Service/PluginMessages.php';
    require __DIR__.'/release/system/src/Field/WelcometextField.php';
    require __DIR__.'/release/system/src/Extension/WorkflowTrait.php';
    require __DIR__.'/release/system/src/Extension/CommunityBuilderTrait.php';
    require __DIR__.'/release/system/src/Extension/Googleauth.php';
    require __DIR__.'/release/bridge/src/Extension/Googleauthbridge.php';
    require __DIR__.'/release/system/script.php';
    require __DIR__.'/release/package/script.php';
    function callPrivate($object,$method,...$args){return (new \ReflectionMethod($object,$method))->invoke($object,...$args);}
    function catalogue($tag,$key){
        static $catalogues=[];
        if(!isset($catalogues[$tag]))$catalogues[$tag]=parse_ini_file(__DIR__.'/release/system/language/'.$tag.'/plg_system_googleauth.ini',false,INI_SCANNER_RAW);
        return $catalogues[$tag][$key];
    }
    $checks=0;
    function check($condition,$label){global $checks;if(!$condition)throw new \RuntimeException('FAIL: '.$label);$checks++;echo "PASS $label\n";}
    function fixture($params=[]){
        $db=new DB;$app=new App;\Joomla\CMS\Factory::$app=$app;\Joomla\CMS\Factory::$db=$db;
        \Joomla\CMS\User\User::$offlineUsers=[];
        \Joomla\CMS\Component\ComponentHelper::$params=new \Joomla\Registry\Registry(['allowUserRegistration'=>1,'new_usertype'=>2]);
        $plugin=new \Joomla\Plugin\System\Googleauth\Extension\Googleauth(null,['params'=>array_merge(['client_id'=>'test-client','client_secret'=>'test-secret'],$params)]);
        $plugin->setApplication($app);$plugin->setDatabase($db);
        return [$plugin,$app,$db];
    }
    \Joomla\CMS\Language\Text::$strings=parse_ini_file(__DIR__.'/release/system/language/ru-RU/plg_system_googleauth.ini',false,INI_SCANNER_RAW);
    [$plugin,$app,$db]=fixture();
    $plugin->onAfterRender();
    check(!$app->session->get('googleauth.oauth_state'),'page rendering does not start expiry');
    check(str_contains($app->body,'task=start')&&!str_contains($app->body,'accounts.google.com'),'cached button starts a fresh local attempt');
    foreach(['https://evil.test/','//evil.test/','https://example.test@evil.test/','javascript:alert(1)','/../administrator/','/%2e%2e/','/a%0d%0aX:bad','/a%5cb'] as $url){
        check(callPrivate($plugin,'safeReturnUrl',$url)==='https://example.test/','unsafe return rejected: '.$url);
    }
    check(callPrivate($plugin,'safeReturnUrl','/articles/one?x=1')==='https://example.test/articles/one?x=1','internal return preserved');
    $app->input=new Input(['return'=>base64_encode('https://example.test/articles/one')]);
    callPrivate($plugin,'startOauth',false);parse_str(parse_url($app->redirect,PHP_URL_QUERY),$auth);
    $attempt=$app->session->get('googleauth.oauth_state')[$auth['state']];
    check(strlen($auth['state'])===64 && $auth['code_challenge_method']==='S256','fresh random state and PKCE');
    check($auth['code_challenge']===rtrim(strtr(base64_encode(hash('sha256',$attempt['verifier'],true)),'+/','-_'),'='),'PKCE verifier matches challenge');
    callPrivate($plugin,'storeOauthState','tab2',['return_url'=>'https://example.test/two','verifier'=>'v']);
    check(callPrivate($plugin,'consumeOauthState',$auth['state'])['return_url']==='https://example.test/articles/one','first tab keeps its return URL');
    check(callPrivate($plugin,'consumeOauthState',$auth['state'])===null,'state replay rejected');
    check(callPrivate($plugin,'consumeOauthState','tab2')['return_url']==='https://example.test/two','second tab independent');
    $app->session->set('googleauth.oauth_state',['old'=>['created_at'=>time()-601,'verifier'=>'v']]);
    check(callPrivate($plugin,'consumeOauthState','old')===null,'default ten-minute state expiry');
    $plugin->params->set('oauth_state_ttl',20);
    $app->session->set('googleauth.oauth_state',['old'=>['created_at'=>time()-601,'verifier'=>'v']]);
    check(callPrivate($plugin,'consumeOauthState','old')!==null,'configured state lifetime honoured');
    for($i=0;$i<20;$i++)callPrivate($plugin,'storeOauthState','s'.$i,['verifier'=>'v']);
    check(count($app->session->get('googleauth.oauth_state'))===10,'state collection bounded');
    $plugin->params->set('consent_ttl',0);check(callPrivate($plugin,'ttl','consent_ttl',15)===60,'TTL has lower bound');
    $plugin->params->set('consent_ttl',999);check(callPrivate($plugin,'ttl','consent_ttl',15)===7200,'TTL has upper bound');

    // New-user OAuth -> consent -> standard login -> MFA completion -> first welcome.
    [$plugin,$app,$db]=fixture();
    callPrivate($plugin,'storeOauthState','callback',['return_url'=>'https://example.test/article','verifier'=>'proof']);
    $app->input=new Input(['code'=>'test-code','state'=>'callback']);
    callPrivate($plugin,'handleGoogleCallback');
    check($app->input->getString('error')===null && !array_filter($app->messages, static fn($message) => str_contains($message[0], catalogue('ru-RU','PLG_SYSTEM_GOOGLEAUTH_ERR_GOOGLE'))),
        'successful callback with absent error is not rejected (Joomla null default)');
    check(\Joomla\CMS\Http\HttpFactory::$post['code_verifier']==='proof','token exchange sends matching verifier');
    check((int)$db->pdo->query('SELECT count(*) FROM users')->fetchColumn()===0,'no account created before consent');
    check(str_contains($app->redirect,'googleauth_consent=1'),'consent returns to site page');
    $app->input=new Input(['googleauth_consent'=>1]);$plugin->onAfterRender();
    check(str_contains($app->body,'Site page')&&str_contains($app->body,'id="googleauth-overlay"'),'modal preserves real site background');
    check(str_contains($app->headers['Cache-Control'],'no-store'),'consent is not cacheable');
    $pending=$app->session->get('googleauth.pending_consent');
    $app->input=new Input;$app->input->method='POST';$app->input->post->data=['consent_token'=>$pending['token'],'accept_terms'=>1];
    callPrivate($plugin,'handleConsent');
    check((int)$db->pdo->query('SELECT count(*) FROM users')->fetchColumn()===1,'account created after consent');
    check($app->user->id===1 && $app->session->forks===1,'Joomla login boundary sets identity and rotates session');
    check(!$app->session->get('googleauth.login_ticket'),'authentication ticket consumed');
    check($app->session->get('com_users.mfa_checked')===0,'MFA remains pending after login');
    $app->input=new Input;$plugin->onAfterDispatch();
    check((int)$db->pdo->query('SELECT welcome_count FROM googleauth_identities')->fetchColumn()===0,'welcome not counted before MFA');
    $app->session->set('com_users.mfa_checked',1);$plugin->onAfterDispatch();
    check(str_contains(end($app->messages)[0],catalogue('ru-RU','PLG_SYSTEM_GOOGLEAUTH_MSG_CONSENT_ONLY'))&&str_contains(end($app->messages)[0],catalogue('ru-RU','PLG_SYSTEM_GOOGLEAUTH_MSG_SUCCESS')),'consent and detailed welcome after MFA');
    check(!$app->session->get('googleauth.completion'),'welcome completion is one use');
    $repo=new \Joomla\Plugin\System\Googleauth\Service\IdentityRepository($db);
    check($repo->claimWelcome(1,3,false,false)&&$repo->claimWelcome(1,3,false,false)&&!$repo->claimWelcome(1,3,false,false),'only first three detailed welcomes');
    check(!$repo->claimWelcome(1,0,false,false)&&$repo->claimWelcome(1,0,true,false),'zero and always welcome settings');
    $db->pdo->exec('UPDATE googleauth_identities SET legacy_user=1');
    check(!$repo->claimWelcome(1,3,true,true),'legacy short setting honoured');
    try{$repo->link(2,'10001',null);check(false,'duplicate sub');}catch(\RuntimeException $e){check(true,'Google identity cannot attach to another user');}
    try{$repo->link(1,'different',null);check(false,'duplicate user');}catch(\RuntimeException $e){check(true,'user cannot silently replace Google identity');}
    $other=new \Joomla\CMS\User\User;$other->username='existing';$other->email='existing@example.test';$other->save();
    $resolved=callPrivate($plugin,'resolveGoogleAccount','existing@example.test','new-sub');
    check($resolved['type']==='link_required'&&(int)$resolved['user']->id===(int)$other->id,'matching email requires sign-in and explicit linking by default');

    // Consent failures do not register or authenticate anyone.
    [$plugin,$app,$db]=fixture();
    callPrivate($plugin,'beginConsent',['user_id'=>0,'new_user'=>['email'=>'new@example.test','name'=>'New','googleId'=>'555','avatarUrl'=>'']],'https://example.test/article');
    $pending=$app->session->get('googleauth.pending_consent');
    $plugin->params->set('privacy_version','changed');
    $app->input=new Input;$app->input->method='POST';$app->input->post->data=['consent_token'=>$pending['token'],'accept_terms'=>1];
    callPrivate($plugin,'handleConsent');
    $renewed=$app->session->get('googleauth.pending_consent');
    check($renewed['token']!==$pending['token']&&$renewed['privacy_version']==='changed','document update requires renewed acceptance');
    check((int)$db->pdo->query('SELECT count(*) FROM users')->fetchColumn()===0,'changed documents never silently accepted');
    $renewed['created_at']=time()-901;$app->session->set('googleauth.pending_consent',$renewed);
    callPrivate($plugin,'handleConsent');
    check(!$app->session->get('googleauth.pending_consent')&&$app->user->id===0,'expired consent rejected');
    callPrivate($plugin,'beginConsent',['user_id'=>0,'new_user'=>['email'=>'new@example.test','name'=>'New','googleId'=>'555','avatarUrl'=>'']],'https://example.test/article');
    $app->input->post->data=['consent_token'=>'forged','accept_terms'=>1];callPrivate($plugin,'handleConsent');
    check(!$app->session->get('googleauth.pending_consent'),'forged consent token rejected');
    callPrivate($plugin,'beginConsent',['user_id'=>0,'new_user'=>['email'=>'new@example.test','name'=>'New','googleId'=>'555','avatarUrl'=>'']],'https://example.test/article');
    $pending=$app->session->get('googleauth.pending_consent');$app->input->post->data=['consent_token'=>$pending['token'],'cancel'=>1];callPrivate($plugin,'handleConsent');
    check($app->redirect==='https://example.test/article'&&$app->user->id===0,'cancel returns without registration');

    // Both Joomla 4's direct API and Joomla 5/6's event API consume one-use tickets.
    foreach([false,true] as $modern){
        [$plugin,$app,$db]=fixture();$user=new \Joomla\CMS\User\User;$user->username='member';$user->email='m@example.test';$user->save();$app->modern=$modern;
        check(callPrivate($plugin,'loginUser',$user),'bridge login API '.($modern?'5/6':'4'));
        $app->user=new \Joomla\CMS\User\User;$app->veto=true;
        check(!callPrivate($plugin,'loginUser',$user)&&$app->user->id===0&&!$app->session->get('user'),'veto clears partial login '.($modern?'5/6':'4'));
    }
    [$plugin,$app,$db]=fixture();
    $bridge=new \Joomla\Plugin\Authentication\Googleauthbridge\Extension\Googleauthbridge;$bridge->setApplication($app);
    $response=new \Joomla\CMS\Authentication\AuthenticationResponse;$response->status=32;
    $bridge->onUserAuthenticate(['username'=>'user','password'=>'pass'],[],$response);
    check($response->status===32,'ordinary password authentication untouched');
    $app->session->set('googleauth.login_ticket',['hash'=>hash('sha256','secret'),'user_id'=>1,'username'=>'user','created_at'=>time()-31]);
    $bridge->onUserAuthenticate(['username'=>'user','googleauth_ticket'=>'secret'],[],$response);
    check($response->status===4&&!$app->session->get('googleauth.login_ticket'),'expired bridge ticket rejected and consumed');

    // CB profiles are created automatically; existing data always stays authoritative.
    [$plugin,$app,$db]=fixture();$db->cbAvailable=true;$user=new \Joomla\CMS\User\User;$user->username='cb';$user->name='Joomla Name';$user->email='cb@example.test';$user->save();
    $db->pdo->exec("INSERT INTO comprofiler(id,user_id,avatar,confirmed,approved,firstname,lastname) VALUES(1,1,'custom.jpg',0,0,'Custom','Name')");
    callPrivate($plugin,'syncCommunityBuilderUser',1,'');$row=$db->pdo->query('SELECT * FROM comprofiler')->fetch(\PDO::FETCH_ASSOC);
    check($row['approved']===0&&$row['confirmed']===0&&$row['firstname']==='Custom'&&$row['avatar']==='custom.jpg','existing CB profile preserved');
    $plugin->params->set('cb_sync_names',1);callPrivate($plugin,'syncCommunityBuilderUser',1,'');$row=$db->pdo->query('SELECT * FROM comprofiler')->fetch(\PDO::FETCH_ASSOC);
    check($row['firstname']==='Custom'&&$row['approved']===0&&$row['confirmed']===0,'obsolete CB name-sync parameter cannot change existing profile');
    $db->pdo->exec('DELETE FROM comprofiler');callPrivate($plugin,'syncCommunityBuilderUser',1,'');
    $row=$db->pdo->query('SELECT * FROM comprofiler')->fetch(\PDO::FETCH_ASSOC);
    check($row['approved']===1&&$row['confirmed']===1,'new CB profiles automatically approved and confirmed');

    // Installer migration is idempotent and refuses conflicting legacy bindings.
    [$plugin,$app,$db]=fixture();$user=new \Joomla\CMS\User\User;$user->username='legacy';$user->email='legacy@example.test';$user->setParam('googleauth_sub','legacy-sub');$user->setParam('google_privacy_accepted','{"accepted_terms":true}');$user->save();
    $installer=new \PlgSystemGoogleauthInstallerScript;$adapter=new \Joomla\CMS\Installer\InstallerAdapter;
    $installer->postflight('update',$adapter);
    $db->pdo->exec('UPDATE googleauth_identities SET welcome_count=2');$installer->postflight('update',$adapter);
    $row=$db->pdo->query('SELECT * FROM googleauth_identities')->fetch(\PDO::FETCH_ASSOC);
    check($row['google_sub']==='legacy-sub'&&$row['welcome_count']===2&&$row['legacy_user']===1,'migration preserves old mapping and counters on reinstall');
    $other=new \Joomla\CMS\User\User;$other->username='conflict';$other->email='conflict@example.test';$other->setParam('googleauth_sub','legacy-sub');$other->save();
    try{$installer->postflight('update',$adapter);check(false,'migration conflict');}catch(\RuntimeException $e){check(str_contains($e->getMessage(),'migration failed'),'migration refuses ambiguous legacy identity');}

    // Joomla 4 generic cache events and Joomla 5/6 typed-result events.
    [$plugin,$app,$db]=fixture();$app->input->data=['googleauth_consent'=>1];$event=new \Joomla\Event\Event;
    $plugin->onPageCacheSetCaching($event);check($event->getArgument('result')===[false],'Joomla 4 page cache exclusion');
    $event=new class extends \Joomla\Event\Event {public function addResult($v){$this->args['result'][]=$v;}};
    $plugin->onPageCacheSetCaching($event);check($event->getArgument('result')===[false],'Joomla 5/6 page cache exclusion');
    // Additional failure and linking cases.
    [$plugin,$app,$db]=fixture();
    callPrivate($plugin,'storeOauthState','cancelled',['verifier'=>'v']);
    $app->input=new Input(['state'=>'cancelled','error'=>'access_denied']);callPrivate($plugin,'handleGoogleCallback');
    check(str_contains(end($app->messages)[0],catalogue('ru-RU','PLG_SYSTEM_GOOGLEAUTH_ERR_CANCELLED'))&&$app->user->id===0,'Google cancellation has its own message');
    $app->input=new Input(['state'=>'unknown','code'=>'x']);callPrivate($plugin,'handleGoogleCallback');
    check(str_contains(end($app->messages)[0],catalogue('ru-RU','PLG_SYSTEM_GOOGLEAUTH_ERR_STATE_MISSING')),'missing session has a distinct diagnostic');
    $app->session->set('googleauth.oauth_state',['expired'=>['created_at'=>time()-601,'verifier'=>'v']]);
    $app->input=new Input(['state'=>'expired','code'=>'x']);callPrivate($plugin,'handleGoogleCallback');
    check(str_contains(end($app->messages)[0],catalogue('ru-RU','PLG_SYSTEM_GOOGLEAUTH_ERR_STATE_EXPIRED')),'expired state has a distinct diagnostic');
    check(str_contains(end(\Joomla\CMS\Log\Log::$messages),'expired'),'expiry diagnosis written to log');
    callPrivate($plugin,'beginConsent',['user_id'=>0,'new_user'=>['email'=>'n@example.test','name'=>'N','googleId'=>'55','avatarUrl'=>'']]);
    $pending=$app->session->get('googleauth.pending_consent');$pending['created_at']=time()-901;$app->session->set('googleauth.pending_consent',$pending);
    $plugin->params->set('consent_ttl',20);$app->input=new Input;$app->input->method='POST';$app->input->post->data=['consent_token'=>$pending['token'],'accept_terms'=>0];
    callPrivate($plugin,'handleConsent');
    check((bool)$app->session->get('googleauth.pending_consent'),'configured consent lifetime honoured');
    check((int)$db->pdo->query('SELECT count(*) FROM users')->fetchColumn()===0,'unchecked consent never creates user');
    $pending=$app->session->get('googleauth.pending_consent');$plugin->params->set('consent_display','page');ob_start();callPrivate($plugin,'renderConsentPage',$pending['token']);$html=ob_get_clean();
    check(str_contains($html,'lang="uk-UA"')&&str_contains($html,'<!doctype html>'),'standalone fallback uses current Joomla language');
    \Joomla\CMS\Component\ComponentHelper::$params->set('allowUserRegistration',0);
    try{callPrivate($plugin,'createGoogleUser',['email'=>'disabled@example.test','name'=>'No','googleId'=>'no','avatarUrl'=>'']);check(false,'registration disabled');}
    catch(\RuntimeException $e){check((int)$db->pdo->query('SELECT count(*) FROM users')->fetchColumn()===0,'site registration setting rechecked after consent');}
    [$plugin,$app,$db]=fixture();$user=new \Joomla\CMS\User\User;$user->username='link';$user->email='link@example.test';$user->save();$user->guest=0;$app->user=$user;
    $app->input=new Input;$app->input->method='POST';\Joomla\CMS\Session\Session::$valid=false;
    callPrivate($plugin,'startOauth',true);check(!$app->session->get('googleauth.oauth_state'),'linking rejects missing CSRF proof');
    \Joomla\CMS\Session\Session::$valid=true;callPrivate($plugin,'startOauth',true);
    check(!$app->session->get('googleauth.oauth_state'),'linking rejects incomplete MFA');
    $app->session->set('com_users.mfa_checked',1);callPrivate($plugin,'startOauth',true);
    $states=$app->session->get('googleauth.oauth_state');check((int)end($states)['link_user_id']===1,'linking state bound to current user');
    $plugin->params->set('require_consent',0);callPrivate($plugin,'finishAccountLink',1,'explicit-sub','','https://example.test/profile');
    check((new \Joomla\Plugin\System\Googleauth\Service\IdentityRepository($db))->userIdForSub('explicit-sub')===1,'explicit account linking persists identity');
    check((int)$db->pdo->query('SELECT count(*) FROM users')->fetchColumn()===1,'linking does not create another Joomla user');
    $event=new \Joomla\Event\Event([['id'=>1],true,'']);$plugin->onUserAfterDelete($event);
    check((int)$db->pdo->query('SELECT count(*) FROM googleauth_identities')->fetchColumn()===0,'Joomla 4 user deletion removes identity');
    $repo=new \Joomla\Plugin\System\Googleauth\Service\IdentityRepository($db);$repo->link(1,'again',null);
    $event=new class extends \Joomla\Event\Event {public function getDeletingResult(){return true;}public function getUser(){return ['id'=>1];}};
    $plugin->onUserAfterDelete($event);check(!$repo->byUser(1),'Joomla 5/6 user deletion removes identity');
    [$plugin,$app,$db]=fixture();$app->client='administrator';$before=$app->body;$plugin->onAfterRender();
    check($app->body===$before,'administrator output untouched');
    \Joomla\CMS\Plugin\PluginHelper::$enabled=false;$user=new \Joomla\CMS\User\User;$user->username='disabled';$user->email='disabled@example.test';$user->save();
    check(!callPrivate($plugin,'loginUser',$user)&&$app->user->id===0,'disabled bridge cannot silently authenticate');
    \Joomla\CMS\Plugin\PluginHelper::$enabled=true;
    [$plugin,$app,$db]=fixture();
    $packageInstaller=new \pkg_googleauthInstallerScript;
    check($packageInstaller->preflight('update',$adapter)&&$installer->preflight('update',$adapter),'Joomla installer class names and preflight hooks');
    $db->pdo->exec("INSERT INTO extensions VALUES('plugin','authentication','googleauthbridge',0),('plugin','system','googleauth',0)");
    $packageInstaller->postflight('update',$adapter);
    $bridgeEnabled=(int)$db->pdo->query("SELECT enabled FROM extensions WHERE folder='authentication'")->fetchColumn();
    $systemEnabled=(int)$db->pdo->query("SELECT enabled FROM extensions WHERE folder='system'")->fetchColumn();
    check($bridgeEnabled===1&&$systemEnabled===0,'package enables bridge and preserves system plugin state');
    // Offline mode must not turn accepted credentials into a successful site login.
    foreach([false,true] as $modern){
        [$plugin,$app,$db]=fixture();$app->modern=$modern;
        $user=new \Joomla\CMS\User\User;$user->username='offline';$user->email='offline@example.test';$user->save();
        $repo=new \Joomla\Plugin\System\Googleauth\Service\IdentityRepository($db);$repo->link(1,'offline-sub',null);
        $app->config['offline']=true;
        check(!callPrivate($plugin,'loginUser',$user)&&$app->user->id===0&&!$app->session->get('googleauth.login_ticket'),'offline visitor denied before login '.($modern?'5/6':'4'));
        $bridge=new \Joomla\Plugin\Authentication\Googleauthbridge\Extension\Googleauthbridge;$bridge->setApplication($app);
        $app->session->set('googleauth.login_ticket',['hash'=>hash('sha256','test-ticket'),'user_id'=>1,'username'=>'offline','created_at'=>time()]);
        $response=new \Joomla\CMS\Authentication\AuthenticationResponse;
        if($modern)$bridge->authenticate(new \Joomla\CMS\Event\User\AuthenticationEvent(['username'=>'offline','googleauth_ticket'=>'test-ticket'],$response));
        else $bridge->onUserAuthenticate(['username'=>'offline','googleauth_ticket'=>'test-ticket'],[],$response);
        check($response->status===4&&!$app->session->get('googleauth.login_ticket'),'bridge independently enforces offline ACL '.($modern?'5/6':'4'));
        $user->guest=0;$app->user=$user;$app->session->set('com_users.mfa_checked',1);
        $app->session->set('googleauth.completion',['user_id'=>1,'created_at'=>time(),'consent'=>false]);$plugin->onAfterDispatch();
        check(!$app->messages&&!$app->session->get('googleauth.completion')&&(int)$repo->byUser(1)['welcome_count']===0,'offline page has no false welcome or counter increment '.($modern?'5/6':'4'));
        $app->user=new \Joomla\CMS\User\User;
        \Joomla\CMS\User\User::$offlineUsers[1]=true;
        check(callPrivate($plugin,'loginUser',$user),'offline-privileged account can sign in '.($modern?'5/6':'4'));
    }
    [$plugin,$app,$db]=fixture();$app->config['offline']=true;
    try{callPrivate($plugin,'createGoogleUser',['email'=>'new-offline@example.test','name'=>'New','googleId'=>'off','avatarUrl'=>'']);check(false,'offline registration');}
    catch(\RuntimeException $e){check((int)$db->pdo->query('SELECT count(*) FROM users')->fetchColumn()===0,'offline mode cannot create a new Google account');}
    $app->session->set('googleauth.completion',['user_id'=>0,'created_at'=>time(),'consent'=>false]);$plugin->onAfterDispatch();
    check(!$app->messages,'ordinary login page does not receive Google success');
    [$plugin,$app,$db]=fixture(['require_consent'=>0]);$app->config['offline']=true;
    $user=new \Joomla\CMS\User\User;$user->username='linked-offline';$user->email='new@example.test';$user->save();
    $repo=new \Joomla\Plugin\System\Googleauth\Service\IdentityRepository($db);$repo->link(1,'10001',null);
    callPrivate($plugin,'storeOauthState','offline-callback',['return_url'=>'https://example.test/','verifier'=>'v']);
    $app->input=new Input(['state'=>'offline-callback','code'=>'test']);callPrivate($plugin,'handleGoogleCallback');
    check($app->user->id===0&&!$app->session->get('googleauth.completion')&&end($app->messages)[1]==='warning','offline OAuth callback rejects ordinary existing user before success');
    [$plugin,$app,$db]=fixture();
    callPrivate($plugin,'beginConsent',['user_id'=>0,'new_user'=>['email'=>'off@example.test','name'=>'Off','googleId'=>'off','avatarUrl'=>'']]);
    $pending=$app->session->get('googleauth.pending_consent');$app->config['offline']=true;
    $app->input=new Input;$app->input->method='POST';$app->input->post->data=['consent_token'=>$pending['token'],'accept_terms'=>1];
    callPrivate($plugin,'handleConsent');
    check((int)$db->pdo->query('SELECT count(*) FROM users')->fetchColumn()===0&&!$app->session->get('googleauth.pending_consent'),'switching site offline while consent is open prevents registration');
    // All plugin-owned controls use plugin translations, regardless of core Joomla labels.
    foreach(['ru-RU','uk-UA','en-GB'] as $tag){
        $cancel=catalogue($tag,'PLG_SYSTEM_GOOGLEAUTH_CANCEL');
        [$plugin,$app,$db]=fixture(); // Each rendered page is a new Joomla request.
        $app->languageTag=$tag;
        \Joomla\CMS\Language\Text::$strings=parse_ini_file(__DIR__.'/release/system/language/'.$tag.'/plg_system_googleauth.ini',false,INI_SCANNER_RAW);
        \Joomla\CMS\Language\Text::$strings['JCANCEL']='Wrong core language';
        $html=callPrivate($plugin,'consentMarkup',['token'=>'translation-test'],false);
        check(str_contains($html,'>'.$cancel.'</button>')&&!str_contains($html,'Wrong core language'),'consent cancellation uses correct plugin language '.$tag);
    }
    $reference=parse_ini_file(__DIR__.'/release/system/language/en-GB/plg_system_googleauth.ini',false,INI_SCANNER_RAW);
    $referenceKeys=array_keys($reference);sort($referenceKeys);
    foreach(['ru-RU','uk-UA','en-GB'] as $tag){
        $base=__DIR__.'/release/system/language/'.$tag.'/plg_system_googleauth';
        $messages=parse_ini_file($base.'.ini',false,INI_SCANNER_RAW);$keys=array_keys($messages);sort($keys);
        check($keys===$referenceKeys,'language key parity '.$tag);
        $metadata=parse_ini_file($base.'.sys.ini',false,INI_SCANNER_RAW);
        check($metadata['PLG_SYSTEM_GOOGLEAUTH']==='Authentication - Google Auth by TommiLin'
            &&$metadata['PLG_SYSTEM_GOOGLEAUTH_XML_DESCRIPTION']===$messages['PLG_SYSTEM_GOOGLEAUTH_XML_DESCRIPTION'],'plugin name and metadata translations agree '.$tag);
        $formatValid=true;
        foreach($reference as $key=>$value){
            preg_match_all('/%(?:\d+\$)?[sd]/',$value,$a);preg_match_all('/%(?:\d+\$)?[sd]/',$messages[$key],$b);
            if($a[0]!==$b[0]){$formatValid=false;break;}
        }
        check($formatValid,'translation placeholders preserved '.$tag);
    }
    $manifest=simplexml_load_file(__DIR__.'/release/system/googleauth.xml');
    check(count($manifest->xpath("//fieldset[@name='communitybuilder']"))===0,'obsolete CB settings section removed from manifest');
    // A raw OAuth callback may boot in the default site language before multilingual routing.
    foreach(['ru-RU','uk-UA','en-GB'] as $tag){
        [$plugin,$app,$db]=fixture();$app->languageTag='uk-UA';
        \Joomla\CMS\Language\Text::$strings=parse_ini_file(__DIR__.'/release/system/language/uk-UA/plg_system_googleauth.ini',false,INI_SCANNER_RAW);
        $app->input=new Input(['googleauth_language'=>$tag]);callPrivate($plugin,'startOauth',false);
        parse_str(parse_url($app->redirect,PHP_URL_QUERY),$request);
        $attempt=$app->session->get('googleauth.oauth_state')[$request['state']];
        check($attempt['language_tag']===$tag,'start stores source page language '.$tag);
        $app->input=new Input(['state'=>$request['state'],'error'=>'access_denied','googleauth_language'=>'en-GB']);
        callPrivate($plugin,'handleGoogleCallback');
        $expected=\Joomla\Plugin\System\Googleauth\Service\PluginMessages::get('PLG_SYSTEM_GOOGLEAUTH_ERR_CANCELLED',$tag);
        check(end($app->messages)[0]===$expected,'callback restores trusted session language '.$tag);
    }
    [$plugin,$app,$db]=fixture();$app->languageTag='ru-RU';
    \Joomla\CMS\Language\Text::$strings=parse_ini_file(__DIR__.'/release/system/language/ru-RU/plg_system_googleauth.ini',false,INI_SCANNER_RAW);
    callPrivate($plugin,'beginConsent',['user_id'=>0,'new_user'=>['email'=>'lang@example.test','name'=>'L','googleId'=>'lang','avatarUrl'=>'']]);
    $pending=$app->session->get('googleauth.pending_consent');check($pending['language_tag']==='ru-RU','consent stores source language');
    $app->languageTag='uk-UA';\Joomla\CMS\Language\Text::$strings=parse_ini_file(__DIR__.'/release/system/language/uk-UA/plg_system_googleauth.ini',false,INI_SCANNER_RAW);
    $app->input=new Input;$app->input->method='POST';$app->input->post->data=['consent_token'=>$pending['token']];
    callPrivate($plugin,'handleConsent');$pending=$app->session->get('googleauth.pending_consent');
    check($pending['error_key']==='PLG_SYSTEM_GOOGLEAUTH_ERR_CONSENT_REQUIRED'&&!isset($pending['error']),'consent stores translatable error key');
    $html=callPrivate($plugin,'consentMarkup',$pending,true);
    check(str_contains($html,'lang="ru-RU"')&&str_contains($html,catalogue('ru-RU','PLG_SYSTEM_GOOGLEAUTH_ERR_CONSENT_REQUIRED')),'standalone consent uses original language after raw POST');
    // The same session may then show the modal on a different language page.
    $app->input=new Input(['googleauth_consent'=>1]);$app->body='<html><body>Site</body></html>';$plugin->onAfterRender();
    check(str_contains($app->body,catalogue('uk-UA','PLG_SYSTEM_GOOGLEAUTH_ERR_CONSENT_REQUIRED'))&&!str_contains($app->body,catalogue('ru-RU','PLG_SYSTEM_GOOGLEAUTH_ERR_CONSENT_REQUIRED')),'modal translates stored error into current routed page language');
    check($app->session->get('googleauth.pending_consent')['language_tag']==='uk-UA','consent records switched page language for next POST');
    check(\Joomla\Plugin\System\Googleauth\Service\PluginMessages::canonicalTag('../../ru-RU')==='en-GB','unrecognised language cannot select arbitrary catalogue path');
    // Editable, language-specific welcome texts and visible effective field values.
    [$plugin,$app,$db]=fixture();
    foreach(['ru-RU'=>'ru','uk-UA'=>'uk','en-GB'=>'en'] as $tag=>$code){
        $app->languageTag=$tag;
        \Joomla\CMS\Component\ComponentHelper::$params->set('site',$tag);
        \Joomla\CMS\Language\Text::$strings=parse_ini_file(__DIR__.'/release/system/language/'.$tag.'/plg_system_googleauth.ini',false,INI_SCANNER_RAW);
        $default=\Joomla\CMS\Language\Text::_('PLG_SYSTEM_GOOGLEAUTH_MSG_SUCCESS');
        check(callPrivate($plugin,'welcomeMessage',true)===htmlspecialchars($default,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),'default greeting uses site language '.$tag);
        $field=new \Joomla\Plugin\System\Googleauth\Field\WelcometextField;
        $field->setupTest('', $code,'detailed');$html=callPrivate($field,'getInput');
        check(str_contains($html,'>'.htmlspecialchars($default,ENT_QUOTES,'UTF-8').'</textarea>')&&str_contains($html,\Joomla\CMS\Language\Text::_('PLG_SYSTEM_GOOGLEAUTH_WELCOME_CURRENT_LANGUAGE')),'settings show editable current translation '.$tag);
        $plugin->params->set('welcome_detailed_'.$code,'Custom '.$code);
        $plugin->params->set('welcome_short_'.$code,'Short '.$code);
        check(callPrivate($plugin,'welcomeMessage',true)==='Custom '.$code&&callPrivate($plugin,'welcomeMessage',false)==='Short '.$code,'custom detailed and short messages '.$tag);
        $field->setupTest('Saved '.$code,$code,'detailed');
        check(str_contains(callPrivate($field,'getInput'),'>Saved '.$code.'</textarea>'),'settings show saved text '.$tag);
        $plugin->params->set('welcome_detailed_'.$code,'   ');
        check(callPrivate($plugin,'welcomeMessage',true)===htmlspecialchars($default,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),'empty text restores localized default '.$tag);
    }
    $app->languageTag='ru-RU';$plugin->params->set('welcome_detailed_ru','<script>alert(1)</script> & welcome');
    check(callPrivate($plugin,'welcomeMessage',true)==='&lt;script&gt;alert(1)&lt;/script&gt; &amp; welcome','custom greeting cannot inject HTML');
    $app->languageTag='en-GB';
    check(!str_contains(callPrivate($plugin,'welcomeMessage',true),'alert'),'one language edit does not override another');
    // Only the configured frontend language is editable, even in another admin language.
    foreach(['ru-RU'=>'en-GB','uk-UA'=>'ru-RU','en-GB'=>'uk-UA'] as $siteTag=>$adminTag){
        \Joomla\CMS\Component\ComponentHelper::$params->set('site',$siteTag);$app->languageTag=$adminTag;
        \Joomla\CMS\Language\Text::$strings=parse_ini_file(__DIR__.'/release/system/language/'.$adminTag.'/plg_system_googleauth.ini',false,INI_SCANNER_RAW);
        $html='';$code=\Joomla\Plugin\System\Googleauth\Service\WelcomeMessages::languageCode($siteTag);
        foreach(['detailed','short'] as $kind){foreach(['ru','uk','en'] as $language){
            $field=new \Joomla\Plugin\System\Googleauth\Field\WelcometextField;$field->setupTest('', $language,$kind);$html.=$field->renderField();
        }}
        check(substr_count($html,'<textarea ')===2&&substr_count($html,'type="hidden"')===4,'only two welcome editors for frontend '.$siteTag);
        check(substr_count($html,'<label>')===2,'other languages have no visible labels '.$siteTag);
        $strings=parse_ini_file(__DIR__.'/release/system/language/'.$siteTag.'/plg_system_googleauth.ini',false,INI_SCANNER_RAW);
        check(str_contains($html,'>'.htmlspecialchars($strings['PLG_SYSTEM_GOOGLEAUTH_MSG_SUCCESS'],ENT_QUOTES,'UTF-8').'</textarea>'),'frontend default ignores admin language '.$siteTag);
    }
    \Joomla\CMS\Component\ComponentHelper::$params->set('site','uk-UA');$app->languageTag='en-GB';
    \Joomla\CMS\Language\Text::$strings=parse_ini_file(__DIR__.'/release/system/language/en-GB/plg_system_googleauth.ini',false,INI_SCANNER_RAW);
    $field=new \Joomla\Plugin\System\Googleauth\Field\WelcometextField;
    $field->setupTest('Saved Russian "quote" & <tag>', 'ru','detailed');$hidden=$field->renderField();
    $dom=new \DOMDocument;$dom->loadHTML('<html><body>'.$hidden.'</body></html>');
    check($dom->getElementsByTagName('input')->item(0)->getAttribute('value')==='Saved Russian "quote" & <tag>','hidden language preserves exact saved text for form submission');
    check(!str_contains($hidden,'<textarea')&&!str_contains($hidden,'<label'),'inactive language has no editor or label');
    $field->setupTest('', 'en','detailed');$hidden=$field->renderField();
    check(str_contains($hidden,'value=""'),'inactive empty language does not save a fabricated default');
    \Joomla\CMS\Component\ComponentHelper::$params->set('site','ru-RU');
    $field->setupTest('Saved Russian', 'ru','detailed');
    check(str_contains($field->renderField(),'>Saved Russian</textarea>'),'switching frontend back restores its saved message');
    \Joomla\CMS\Component\ComponentHelper::$params->set('site','en-GB');
    $field->setupTest(null, 'en','short');$html=$field->renderField();
    check(str_contains($html,'>You have successfully signed in.</textarea>'),'new frontend language displays its own default');
    // Reset fixture translations for the unrelated preview fixture below.
    \Joomla\CMS\Language\Text::$strings=parse_ini_file(__DIR__.'/release/system/language/ru-RU/plg_system_googleauth.ini',false,INI_SCANNER_RAW);
    $pending=['token'=>'preview-only','error'=>'','renewal_reason'=>null];
    $markup=callPrivate($plugin,'consentMarkup',$pending,false);
    $background='<header><strong>Test site page</strong><nav>Home · Articles · Profile</nav></header><main><h1>Welcome</h1><p>The site content remains behind the consent dialog.</p><div class="cards"><article><h2>Community news</h2><p>Discussions, events and new articles.</p></article><article><h2>Your profile</h2><p>Manage your details and preferences.</p></article></div><button id="background-action">Background button</button><a href="#background">Background link</a></main>';
    $style='<style>body{margin:0;background:#e7eef4;color:#1e293b;font:18px/1.6 Arial}header{padding:24px 7%;background:#153047;color:white;display:flex;justify-content:space-between}main{max-width:1000px;margin:60px auto;padding:20px}h1{font-size:42px}.cards{display:flex;gap:24px}article{padding:40px;background:white;border-radius:16px;flex:1}button{padding:12px}main>a{margin-left:30px}</style>';
    @mkdir(__DIR__.'/preview',0777,true);
    file_put_contents(__DIR__.'/preview/index.html','<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'.$style.'</head><body>'.$background.$markup.'</body></html>');
    echo "\n$checks checks passed. Boundaries are mocked; live Joomla/Google validation is still required.\n";
}
