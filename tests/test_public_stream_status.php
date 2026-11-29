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
$dir=sys_get_temp_dir().'/mlp479-test-'.bin2hex(random_bytes(6));mkdir($dir,0700);$path=$dir.'/state.json';
try{
    $settings=['source'=>'self_hosted','url'=>'/live/evening/index.m3u8'];$calls=0;$seq=0;
    $service=new Domain\PublicStreamStatus($path,static function($path)use(&$calls,&$seq){$calls++;return ['state'=>'live','progress'=>(string)++$seq];},static function()use(&$settings){return $settings;});
    $service->observe(2000);$service->observe(2010);$dto=$service->read(2010);
    $check($dto['state']==='live'&&$dto['expires_at']===2045,'atomic cache roundtrip');
    $check(array_keys($dto)===['source','state','observed_at','expires_at','revision','live_since'],'public DTO has only allowlisted keys');
    $service->read(2011);$check($calls===2,'read never samples MediaMTX');
    $check($service->read(2045)['state']==='unknown','cache expires at exact boundary');
    $settings['url']='/live/other/index.m3u8';$check($service->read(2011)['state']==='unknown','current path must match cache');
    $settings['source']='external';$check($service->read(2011)['state']==='unknown','source switch invalidates immediately');
    file_put_contents($path,'{"source":"self_hosted","state":"live"}');$check($service->read(2011)['state']==='unknown','malformed cache fails closed');
    $settings['source']='self_hosted';file_put_contents($path,'not-json');$check($service->read(2011)['state']==='unknown','invalid JSON fails closed');
}finally{foreach(glob($dir.'/*') as $file)unlink($file);rmdir($dir);}
echo $fail?"FAIL: $fail/$n\n":"ALL PASS ($n checks)\n";exit($fail?1:0);
