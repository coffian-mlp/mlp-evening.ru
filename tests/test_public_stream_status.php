<?php
require_once __DIR__.'/../autoload.php';
$fail=0;$n=0;$check=static function($v,$m)use(&$fail,&$n){$n++;echo($v?'[OK] ':'[FAIL] ').$m."\n";if(!$v)$fail++;};
if(!class_exists(Domain\PublicStreamStatusPolicy::class)){echo "FAIL: public stream policy missing\n";exit(1);}
$observe=static fn($r,$s,$t,$identity='self_hosted:/live/evening/index.m3u8')=>Domain\PublicStreamStatusPolicy::observe($r,$s,$t,$identity);
$live=static fn($p)=>['state'=>'live','progress'=>$p];$down=['state'=>'down','reason'=>'no_source'];
$r=$observe([], $live('a'),1000);$check($r['state']==='unknown','baseline alone is not confirmed live');
$r=$observe($r,$live('b'),1010);$check($r['state']==='live'&&$r['live_since']===1010,'next advancing sample confirms live');
$r=$observe($r,$live('b'),1039);$check($r['state']==='live','frozen HLS below thirty seconds keeps confirmed live');
$r=$observe($r,$live('b'),1040);$check($r['state']==='degraded','frozen HLS at thirty seconds is degraded');
$r=$observe($r,$live('c'),1050);$check($r['state']==='live','advancing HLS recovers');
$r=$observe($r,$down,1060);$check($r['state']==='unknown','pending absence never claims active flow');
$r=$observe($r,$down,1079);$check($r['state']==='unknown','absence below twenty seconds remains unknown');
$r=$observe($r,$down,1080);$check($r['state']==='offline','twenty seconds of absence becomes offline');
$r=$observe($r,$live('c'),1090);$check($r['state']==='unknown','offline to live requires a new baseline');
$r=$observe($r,$live('d'),1100);$r=$observe($r,['state'=>'unknown'],1110);$check($r['state']==='unknown','transport failure clears live');
$r=$observe($r,$live('d'),1120);$check($r['state']==='unknown','failure breaks consecutive sequence');
$r=$observe($r,$live('e'),1130);$r=$observe($r,$live('f'),1166);$check($r['state']==='unknown','sampling gap over TTL resets confirmation');
$r=$observe($r,$live('g'),1176,'self_hosted:/live/other/index.m3u8');$check($r['state']==='unknown','path change resets live');
$r=$observe($r,$live('h'),1186);$r=$observe($r,['state'=>'unknown'],1196,'external:/live/evening/index.m3u8');$check($r['state']==='unknown'&&$r['source']==='external','external source never reuses self-hosted state');
// End time is recorded only after confirmed live, independent of incident intent.
$r=$observe([], $down,3000);$r=$observe($r,$down,3020);
$check($r['state']==='offline'&&($r['ended_at']??null)===null,'never-live offline has no end time');
$r=$observe([], $live('a'),4000);$r=$observe($r,$live('b'),4010);
$r=$observe($r,['state'=>'degraded'],4020);$r=$observe($r,$down,4030);$r=$observe($r,$down,4050);
$check(($r['ended_at']??null)===4030,'confirmed absence records beginning after live through degradation');
$r=$observe($r,$down,4060);$check(($r['ended_at']??null)===4030,'offline polling preserves end time');
$r=$observe($r,$down,4100);$check(($r['ended_at']??null)===4030,'observation gap preserves end history without changing confirmation');
$r=$observe($r,$live('x'),4110);$r=$observe($r,$live('y'),4120);
$check($r['state']==='live'&&($r['ended_at']??null)===null,'confirmed new live clears old end');
$r=$observe($r,$down,4130,'self_hosted:/live/other/index.m3u8');$r=$observe($r,$down,4150,'self_hosted:/live/other/index.m3u8');
$check(($r['ended_at']??null)===null,'source path change clears end history');
$r=$observe([], $live('a'),5000);$r=$observe($r,$live('b'),5010);
$r=$observe($r,$down,5050);$r=$observe($r,$down,5070);
$check($r['state']==='offline'&&($r['ended_at']??null)===null,'stale live observation cannot invent an end timestamp after a gap');
$dir=sys_get_temp_dir().'/mlp479-test-'.bin2hex(random_bytes(6));mkdir($dir,0700);$path=$dir.'/state.json';
try{
    $settings=['source'=>'self_hosted','url'=>'/live/evening/index.m3u8'];$calls=0;$seq=0;
    $service=new Domain\PublicStreamStatus($path,static function($path)use(&$calls,&$seq){$calls++;return ['state'=>'live','progress'=>(string)++$seq];},static function()use(&$settings){return $settings;});
    $service->observe(2000);$service->observe(2010);$dto=$service->read(2010);
    $check($dto['state']==='live'&&$dto['expires_at']===2045,'atomic cache roundtrip');
    $check(array_keys($dto)===['source','state','observed_at','expires_at','revision','live_since','ended_at'],'public DTO has only allowlisted keys');
    $service->read(2011);$check($calls===2,'read never samples MediaMTX');
    $originalSnapshot=file_get_contents($path);
    $sample=['state'=>'down','reason'=>'no_source'];
    $endService=new Domain\PublicStreamStatus($path,static function()use(&$sample){return $sample;},static function()use(&$settings){return $settings;});
    $endService->observe(2020);$endService->observe(2040);
    $check($endService->read(2040)['ended_at']===2020,'DTO exposes confirmed end timestamp');
    $raw=file_get_contents($path);$bad=str_replace('"ended_at":2020','"ended_at":9999',$raw);file_put_contents($path,$bad);
    $check($endService->read(2040)['ended_at']===null,'DTO suppresses future end timestamp');
    file_put_contents($path,$originalSnapshot);

    $check($service->read(2045)['state']==='unknown','cache expires at exact boundary');
    $settings['url']='/live/other/index.m3u8';$check($service->read(2011)['state']==='unknown','current path must match cache');
    $settings['source']='external';$check($service->read(2011)['state']==='unknown','source switch invalidates immediately');
    file_put_contents($path,'{"source":"self_hosted","state":"live"}');$check($service->read(2011)['state']==='unknown','malformed cache fails closed');
    $settings['source']='self_hosted';file_put_contents($path,'not-json');$check($service->read(2011)['state']==='unknown','invalid JSON fails closed');
}finally{foreach(glob($dir.'/*') as $file)unlink($file);rmdir($dir);}
echo $fail?"FAIL: $fail/$n\n":"ALL PASS ($n checks)\n";exit($fail?1:0);
