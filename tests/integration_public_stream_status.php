<?php
require __DIR__.'/integration_helpers.php';
if ((it_config()['db']['host']??'')!=='db') it_skip('isolated database required');
$db=it_require_db();
$config=Infra\ConfigManager::getInstance();
$before=[];
foreach (['stream_source','stream_url','self_hosted_hls_url'] as $key) $before[$key]=$config->getOptionDetails($key);
$root=dirname(__DIR__);
$cache=$root.'/cache/public-stream-status.php';
$cacheBefore=is_file($cache)?file_get_contents($cache):null;
$lockBefore=is_file($cache.'.lock');
$sessionDir=sys_get_temp_dir().'/mlp479-session-'.bin2hex(random_bytes(6));
mkdir($sessionDir,0700);
$sessionId='mlp479'.bin2hex(random_bytes(12));
$sessionFile=$sessionDir.'/sess_'.$sessionId;
$server=null;$pipes=[];$userId=0;
$save=static function(string $source,string $url='/live/evening/index.m3u8'): void {
    Domain\SelfHostedStream::save(['stream_source'=>$source,'self_hosted_hls_url'=>$url,'stream_url'=>'https://player.twitch.tv/?channel=synthetic479']);
};
try {
    $save('self_hosted');
    $n=0;$paths=[];
    $observer=new Domain\PublicStreamStatus(null,static function($path) use (&$n,&$paths) {
        $paths[]=$path;
        return ['state'=>'live','progress'=>'frame-'.(++$n),'started_at'=>time()-100];
    });
    $now=time();
    $observer->observe($now-10);
    $observer->observe($now);
    $dto=$observer->read($now);
    check($dto['state']==='live'&&$dto['source']==='self_hosted','real settings and shared cache produce live after advancing samples');
    $expected=['source','state','observed_at','expires_at','revision','live_since','ended_at'];
    check(array_keys($dto)===$expected,'DTO allowlist excludes private observation fields');
    check($paths===['evening','evening'],'observer uses configured own-stream path');

    $db->query("UPDATE site_options SET value='external' WHERE key_name='stream_source'");
    $observer->observe($now+1);
    check(count($paths)===2&&$observer->read($now+1)['state']==='unknown','default settings callback sees direct source change without stale singleton cache');
    $save('self_hosted','/live/another/index.m3u8');
    check($observer->read($now+2)['state']==='unknown','path switch invalidates old shared observation');
    $observer->observe($now+2);
    check(end($paths)==='another'&&$observer->read($now+2)['state']==='unknown','path switch starts a fresh baseline without prior live state');
    $save('self_hosted');
    $observer->observe($now-10);
    $observer->observe($now);
    check($observer->read($now)['state']==='live','current source can establish a fresh live baseline');
    check($observer->read($now+35)['state']==='unknown','cache expires at the exact TTL boundary');
    $save('external');
    $save('self_hosted');
    check(Domain\PublicStreamStatus::current()['state']==='unknown','source round trip through save invalidates live without worker tick');
    $observer->observe($now-10);
    $observer->observe($now);
    check($observer->read($now)['state']==='live','two fresh advancing samples restore live after explicit source invalidation');

    $login='it_user_public_stream_'.bin2hex(random_bytes(5));
    $hash=password_hash('synthetic479',PASSWORD_DEFAULT);
    $q=$db->prepare("INSERT INTO users(login,nickname,password_hash,role) VALUES(?,?,?,'user')");
    $q->bind_param('sss',$login,$login,$hash);$q->execute();$userId=(int)$db->insert_id;
    file_put_contents($sessionFile,'user_id|i:'.$userId.';username|s:'.strlen($login).':"'.$login.'";role|s:4:"user";');
    $sessionOriginal=file_get_contents($sessionFile);
    $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
    if (!$socket) throw new RuntimeException('HTTP port allocation failed');
    $address=stream_socket_get_name($socket,false);fclose($socket);
    $server=proc_open([PHP_BINARY,'-d','session.save_path='.$sessionDir,'-S',$address,'-t',$root],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,$root);
    if (!is_resource($server)) throw new RuntimeException('Local PHP HTTP server did not start');
    fclose($pipes[0]);stream_set_blocking($pipes[1],false);stream_set_blocking($pipes[2],false);
    $ready=false;$deadline=microtime(true)+5;
    do {
        $probe=@stream_socket_client('tcp://'.$address,$errno,$error,0.1);
        if ($probe) {fclose($probe);$ready=true;break;}
        usleep(10000);
    } while (microtime(true)<$deadline);
    if (!$ready) throw new RuntimeException('Local PHP HTTP server unavailable');
    $http=static function(string $query,?string $cookie=null,?array $post=null) use ($address): array {
        $curl=curl_init('http://'.$address.'/api.php'.$query);
        curl_setopt_array($curl,[CURLOPT_PROXY=>'',CURLOPT_NOPROXY=>'*',CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_TIMEOUT=>5]);
        if ($cookie!==null) curl_setopt($curl,CURLOPT_COOKIE,'PHPSESSID='.$cookie);
        if ($post!==null) curl_setopt($curl,CURLOPT_POSTFIELDS,http_build_query($post));
        $raw=curl_exec($curl);$headerSize=curl_getinfo($curl,CURLINFO_HEADER_SIZE);$status=curl_getinfo($curl,CURLINFO_HTTP_CODE);curl_close($curl);
        if (!is_string($raw)) throw new RuntimeException('HTTP request failed');
        return ['status'=>$status,'headers'=>substr($raw,0,$headerSize),'body'=>substr($raw,$headerSize),'json'=>json_decode(substr($raw,$headerSize),true)];
    };
    foreach ([null,$sessionId] as $cookie) {
        $r=$http('?action=stream_status',$cookie);
        check($r['status']===200&&($r['json']['success']??false)&&($r['json']['data']['state']??'')==='live','real GET endpoint returns live for '.($cookie===null?'guest':'authenticated synthetic session'));
        check(array_keys($r['json']['data']??[])===$expected&&!preg_match('/identity|progress|broadcaster|password|127\.0\.0\.1/',$r['body']),'HTTP endpoint exposes only public DTO');
        check(stripos($r['headers'],'Cache-Control: no-store')!==false&&stripos($r['headers'],'Set-Cookie:')===false,'read endpoint disables caching and does not create or alter session cookies');
    }
    check(file_get_contents($sessionFile)===$sessionOriginal,'public GET leaves authenticated session unchanged');
    $r=$http('?action=get_public_events');
    check(($r['json']['success']??true)===false&&str_contains($r['json']['message']??'','Only POST'),'unrelated GET route keeps existing POST-only rule');
    $r=$http('',null,['action'=>'self_hosted_stream_status']);
    check(($r['json']['success']??true)===false&&!isset($r['json']['data']['live']),'guest cannot access administrative stream status');
    $r=$http('?action=stream_status&url=http://outside.invalid/');
    check(($r['json']['success']??false)&&array_keys($r['json']['data']??[])===$expected,'public GET ignores caller-supplied target and returns prepared snapshot only');
    $curl=curl_init('http://'.$address.'/cache/public-stream-status.php');
    curl_setopt_array($curl,[CURLOPT_PROXY=>'',CURLOPT_NOPROXY=>'*',CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>5]);
    $body=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_HTTP_CODE);curl_close($curl);
    check($status===404&&$body==='','shared cache PHP guard denies direct HTTP access without data');
    $save('external');
    $r=$http('?action=stream_status');
    check(($r['json']['data']['state']??'')==='unknown'&&($r['json']['data']['source']??'')==='external','HTTP endpoint detects source switch without carrying live status');
} catch (Throwable $e) {
    check(false,'unexpected '.get_class($e).': '.$e->getMessage());
} finally {
    if (is_resource($server)) {proc_terminate($server);foreach ($pipes as $p) if (is_resource($p)) fclose($p);proc_close($server);}
    foreach (glob($sessionDir.'/*')?:[] as $file) unlink($file);
    rmdir($sessionDir);
    if ($userId) $db->query('DELETE FROM users WHERE id='.$userId);
    foreach ($before as $key=>$row) {
        $q=$db->prepare('DELETE FROM site_options WHERE key_name=?');$q->bind_param('s',$key);$q->execute();
        if ($row) {$q=$db->prepare('INSERT INTO site_options(key_name,value,updated_at) VALUES(?,?,?)');$q->bind_param('sss',$key,$row['value'],$row['updated_at']);$q->execute();}
    }
    $config->flushCache();
    if ($cacheBefore!==null) file_put_contents($cache,$cacheBefore);elseif (is_file($cache)) unlink($cache);
    if (!$lockBefore&&is_file($cache.'.lock')) unlink($cache.'.lock');
}
it_done();
