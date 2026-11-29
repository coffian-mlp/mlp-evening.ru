<?php
require_once __DIR__.'/../autoload.php';
$fail=0;$n=0;$check=static function($v,$m)use(&$fail,&$n){$n++;echo($v?'[OK] ':'[FAIL] ').$m."\n";if(!$v)$fail++;};
$cases=[
    [[['status'=>0,'body'=>'']], 'unknown'],
    [[['status'=>500,'body'=>'error']], 'unknown'],
    [[['status'=>200,'body'=>'{broken']], 'unknown'],
    [[['status'=>200,'body'=>'{"ready":"false"}']], 'unknown'],
    [[['status'=>200,'body'=>'{}']], 'unknown'],
    [[['status'=>404,'body'=>'missing']], 'down'],
    [[['status'=>200,'body'=>'{"ready":false}']], 'down'],
    [[['status'=>200,'body'=>'{"ready":true}'],['status'=>0,'body'=>'']], 'unknown'],
    [[['status'=>200,'body'=>'{"ready":true}'],['status'=>503,'body'=>'']], 'degraded'],
    [[['status'=>200,'body'=>'{"ready":true}'],['status'=>200,'body'=>'invalid']], 'unknown'],
];
foreach($cases as $i=>[$responses,$expected]){
    $probe=new Infra\StreamHealthProbe(static function($url)use(&$responses){return array_shift($responses)??throw new RuntimeException('unexpected request');});
    $check($probe->sample('evening',true)['state']===$expected,'strict sample case '.$i.' yields '.$expected);
}
$responses=[['status'=>200,'body'=>'{"ready":true,"readyTime":"2026-11-29T09:00:00Z"}'],['status'=>200,'body'=>"#EXTM3U\n#EXTINF:2,\na.mp4\n"]];
$probe=new Infra\StreamHealthProbe(static function($url)use(&$responses){return array_shift($responses);});
$r=$probe->sample('evening',true);$check($r['state']==='live'&&$r['started_at']===strtotime('2026-11-29T09:00:00Z'),'readyTime is preserved for display of actual input start');
$responses=[['status'=>200,'body'=>'{"ready":true}'],['status'=>200,'body'=>"#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=1\nvideo_stream.m3u8\n"],['status'=>200,'body'=>"invalid\n#EXTINF:2,\na.mp4\n"]];
$probe=new Infra\StreamHealthProbe(static function($url)use(&$responses){return array_shift($responses);});
$check($probe->sample('evening',true)['state']==='unknown','malformed secondary playlist cannot confirm live');
echo $fail?"FAIL: $fail/$n\n":"ALL PASS ($n checks)\n";exit($fail?1:0);
