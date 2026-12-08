<?php
namespace Joomla\Plugin\System\Googleauth\Extension {
    final class FakeTransfer {
        public static array $queue=[];
        public static int $calls=0;
        public array $options=[],$response=[];
        public function __construct(public string $url) {self::$calls++;}
    }
    function curl_init($url){return new FakeTransfer($url);}
    function curl_setopt_array($handle,$options){$handle->options=$options;return true;}
    function curl_exec($handle){
        $handle->response=array_shift(FakeTransfer::$queue)??['status'=>500,'body'=>''];
        $response=$handle->response;
        if(isset($response['location']))($handle->options[CURLOPT_HEADERFUNCTION])($handle,'Location: '.$response['location']);
        foreach(str_split($response['body']??'',65536) as $chunk){
            if(($handle->options[CURLOPT_WRITEFUNCTION])($handle,$chunk)!==strlen($chunk))return false;
        }
        return true;
    }
    function curl_getinfo($handle,$key){return $handle->response['status'];}
    function curl_close($handle){}
}
namespace {
    require __DIR__.'/tests.php';
    if(!function_exists('curl_init'))throw new \RuntimeException('Enable the PHP curl extension for avatar tests.');
    use Joomla\Plugin\System\Googleauth\Extension\FakeTransfer;
    [$plugin,$app,$db]=fixture();
    foreach(['http://lh3.googleusercontent.com/a','https://googleusercontent.com.evil.test/a','https://127.0.0.1/a','https://user:pass@lh3.googleusercontent.com/a'] as $url){
        $before=FakeTransfer::$calls;
        check(callPrivate($plugin,'fetchAvatarBytes',$url)===''&&FakeTransfer::$calls===$before,'avatar destination rejected before network: '.$url);
    }
    FakeTransfer::$queue=[['status'=>200,'body'=>str_repeat('A',3*1024*1024+1)]];
    check(callPrivate($plugin,'fetchAvatarBytes','https://lh3.googleusercontent.com/a')==='','oversized avatar aborted while receiving bytes');
    FakeTransfer::$queue=[['status'=>302,'location'=>'https://evil.test/a','body'=>'']];
    $before=FakeTransfer::$calls;
    check(callPrivate($plugin,'fetchAvatarBytes','https://lh3.googleusercontent.com/a')===''&&FakeTransfer::$calls===$before+1,'redirect destination validated before following');
    FakeTransfer::$queue=[['status'=>302,'location'=>'/safe','body'=>''],['status'=>200,'body'=>'small-image']];
    check(callPrivate($plugin,'fetchAvatarBytes','https://lh3.googleusercontent.com/a')==='small-image','safe same-host redirect supported');
    FakeTransfer::$queue=[['status'=>200,'body'=>'<html>not an image</html>']];
    check(callPrivate($plugin,'downloadCommunityBuilderAvatar',1,'https://lh3.googleusercontent.com/a')==='','non-image payload never saved');
    $chunk=function($type,$data){return pack('N',strlen($data)).$type.$data.pack('N',crc32($type.$data));};
    $png="\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',10000,10000,8,2,0,0,0)).$chunk('IEND','');
    FakeTransfer::$queue=[['status'=>200,'body'=>$png]];
    check(callPrivate($plugin,'downloadCommunityBuilderAvatar',1,'https://lh3.googleusercontent.com/a')==='','excessive image dimensions rejected before decoding');
    // Exercise actual file import and existing-profile updates using a tiny valid PNG.
    $validPng=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6XmcAAAAASUVORK5CYII=');
    [$plugin,$app,$db]=fixture(['cb_create_profile'=>0,'cb_auto_approve_new'=>0,'cb_sync_names'=>1]);$db->cbAvailable=true;
    $user=new \Joomla\CMS\User\User;$user->username='photo';$user->name='Joomla Name';$user->email='photo@example.test';$user->save();
    $db->pdo->exec("INSERT INTO comprofiler(id,user_id,avatar,confirmed,approved,firstname,lastname) VALUES(1,1,'',0,0,'Original','Profile')");
    FakeTransfer::$queue=[['status'=>200,'body'=>$validPng]];
    callPrivate($plugin,'syncCommunityBuilderUser',1,'https://lh3.googleusercontent.com/photo');
    $row=$db->pdo->query('SELECT * FROM comprofiler')->fetch(\PDO::FETCH_ASSOC);
    check($row['avatar']!==''&&$row['avatarapproved']===1&&is_file(JPATH_ROOT.'/images/comprofiler/'.$row['avatar']),'empty existing CB avatar is imported');
    check($row['firstname']==='Original'&&$row['lastname']==='Profile'&&$row['approved']===0&&$row['confirmed']===0,'photo import preserves all other existing CB data');
    $avatar=$row['avatar'];$before=FakeTransfer::$calls;callPrivate($plugin,'syncCommunityBuilderUser',1,'https://lh3.googleusercontent.com/photo');
    check(FakeTransfer::$calls===$before&&$db->pdo->query('SELECT avatar FROM comprofiler')->fetchColumn()===$avatar,'existing avatar is never replaced or downloaded again');
    $db->pdo->exec('UPDATE comprofiler SET avatar=NULL');FakeTransfer::$queue=[['status'=>200,'body'=>$validPng]];
    callPrivate($plugin,'syncCommunityBuilderUser',1,'https://lh3.googleusercontent.com/photo');
    check((bool)$db->pdo->query('SELECT avatar FROM comprofiler')->fetchColumn(),'null avatar is treated as absent');
    $db->pdo->exec('DELETE FROM comprofiler');FakeTransfer::$queue=[['status'=>200,'body'=>$validPng]];
    callPrivate($plugin,'syncCommunityBuilderUser',1,'https://lh3.googleusercontent.com/photo');$row=$db->pdo->query('SELECT * FROM comprofiler')->fetch(\PDO::FETCH_ASSOC);
    check($row['approved']===1&&$row['confirmed']===1&&$row['avatar']!=='','new CB profile is active with a photo despite obsolete disabled settings');
    $db->pdo->exec("UPDATE comprofiler SET avatar='' ");FakeTransfer::$queue=[['status'=>500,'body'=>'']];
    callPrivate($plugin,'syncCommunityBuilderUser',1,'https://lh3.googleusercontent.com/photo');
    check($db->pdo->query('SELECT avatar FROM comprofiler')->fetchColumn()==='','failed avatar download leaves existing profile unchanged');
    echo "\n$checks total checks passed, including bounded avatar transfers.\n";
}
