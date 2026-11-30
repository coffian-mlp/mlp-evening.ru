<?php
require_once __DIR__.'/../autoload.php';

use LLM\TelegramPollMonitor;
use Social\TelegramBotClient;
use Social\TelegramBotException;

$failed=0;
function pollCheck(bool $ok,string $label): void {global $failed;echo ($ok?'PASS ':'FAIL ').$label."\n";if(!$ok)++$failed;}
if(!class_exists(TelegramPollMonitor::class)){pollCheck(false,'poll monitor available');exit(1);}
$now=0;$events=[];
$getSummary=function()use(&$events){$rows=array_values(array_filter($events,fn($row)=>$row[0]==='poll_summary'));return end($rows)[1];};
$make=function()use(&$now,&$events){return new TelegramPollMonitor(fn()=>$GLOBALS['now'],function($event,$data)use(&$events){$events[]=[$event,$data];});};
$token='123456789:'.str_repeat('a',35);
$response=['status'=>0,'errno'=>28,'request_started'=>false,'body'=>'','timings'=>['namelookup_time'=>.001,'connect_time'=>0,'appconnect_time'=>0,'starttransfer_time'=>0,'total_time'=>10]];
$client=new TelegramBotClient($token,function()use(&$response){return $response;});
$failure=function(string $method='getUpdates')use($client){try{$client->request($method);throw new RuntimeException('Expected failure');}catch(TelegramBotException $e){return $e;}};
$monitor=$make();$error=$failure();
pollCheck($monitor->isTransient($error),'getUpdates HTTP0 network timeout is transient');
foreach([7,28,35,52,56] as $errno){$response['errno']=$errno;pollCheck($monitor->isTransient($failure()),'network errno classified '.$errno);}
$response['errno']=28;
pollCheck(!$monitor->isTransient($failure('sendMessage')),'sendMessage timeout remains visible');
pollCheck(!$monitor->isTransient($failure('getMe')),'getMe network failure remains visible');
pollCheck(!$monitor->isTransient(new TelegramBotException('synthetic',true,['method'=>'sendPhoto','reason'=>'network','http_status'=>0,'curl_errno'=>28])),'sendPhoto timeout remains visible');
pollCheck(!$monitor->isTransient($failure('answerCallbackQuery')),'callback timeout remains visible');
$response['status']=200;pollCheck(!$monitor->isTransient($failure()),'HTTP response with network errno remains visible');
$response=['status'=>429,'body'=>'{"ok":false,"error_code":429}'];pollCheck(!$monitor->isTransient($failure()),'Telegram HTTP rejection remains visible');
$response=['status'=>0,'errno'=>28,'body'=>'','timings'=>['namelookup_time'=>.001,'connect_time'=>0,'appconnect_time'=>0,'starttransfer_time'=>0,'total_time'=>10]];
$now=10;$monitor->failure($failure());$monitor->check();pollCheck($events===[],'single timeout emits neither journal record nor warning');
$now=299;$monitor->failure($failure());$monitor->check();pollCheck($events===[],'no outage warning before five minutes');
$now=300;$monitor->check();$now=320;$monitor->failure($failure());$monitor->check();
pollCheck(count($events)===1&&$events[0][0]==='poll_outage'&&$events[0][1]['duration_seconds']===300&&$events[0][1]['failure_count']===2,'exactly one warning after five minutes');
$response=['status'=>200,'body'=>'{"ok":true,"result":[]}','timings'=>['namelookup_time'=>.001,'connect_time'=>.1,'appconnect_time'=>.2,'starttransfer_time'=>20.2,'total_time'=>20.3]];
$now=330;$client->request('getUpdates');$monitor->success($client->lastMetrics());
pollCheck(count($events)===2&&$events[1][0]==='poll_recovered'&&$events[1][1]['duration_seconds']===330,'one recovery retains full outage duration');
$now=350;$monitor->success($client->lastMetrics());pollCheck(count($events)===2,'healthy requests do not repeat recovery');
$now=3600;$monitor->check();$summary=$events[2]??[];
pollCheck(($summary[0]??'')==='poll_summary'&&$summary[1]['window_start']===0&&$summary[1]['window_end']===3600,'hour summary follows UTC boundary');
pollCheck($summary[1]['successful_polls']===2&&$summary[1]['failures']['connection']===3&&$summary[1]['longest_outage_seconds']===3250,'summary retains counts stages and longest outage');
pollCheck($summary[1]['connect_seconds']===['median'=>.1,'p95'=>.1,'max'=>.1]&&$summary[1]['total_seconds']['max']===20.3,'summary contains successful connection and total percentiles');

$now=3600;$events=[];$monitor=$make();
foreach([
 [0,0,0,'connection'],[.1,0,0,'tls'],[.1,.2,0,'response'],[.1,.2,.3,'body']
] as [$connect,$tls,$first,$stage]){
 $response=['status'=>0,'errno'=>28,'body'=>'','timings'=>['namelookup_time'=>.001,'connect_time'=>$connect,'appconnect_time'=>$tls,'starttransfer_time'=>$first,'total_time'=>25]];
 $error=$failure();$monitor->failure($error);pollCheck($error->diagnostics['stage']===$stage,'timeout stage '.$stage);
}
$response=['status'=>502,'body'=>'bad'];$monitor->failure($failure());
for($i=1;$i<=20;$i++){
 $response=['status'=>200,'body'=>'{"ok":true,"result":[]}','timings'=>['connect_time'=>$i,'total_time'=>$i*2]];
 $client->request('getUpdates');$monitor->success($client->lastMetrics());
}
$now=7200;$monitor->check();$summary=$getSummary();
pollCheck($summary['failures']===['connection'=>1,'tls'=>1,'response'=>1,'body'=>1,'other'=>1],'all summary failure buckets represented');
pollCheck($summary['connect_seconds']===['median'=>10.5,'p95'=>19.0,'max'=>20.0]&&$summary['total_seconds']===['median'=>21.0,'p95'=>38.0,'max'=>40.0],'median p95 and maximum calculated on successful requests');
$now=10800;$monitor->check();$summary=$getSummary();pollCheck($summary['successful_polls']===0&&array_sum($summary['failures'])===0&&$summary['sample_count']===0,'hour rollover resets counters and samples');
$now=10801;$events=[];$monitor=$make();
for($i=0;$i<10000;$i++)$monitor->success(['connect_time'=>.1,'total_time'=>1]);
$now=14400;$monitor->check();$summary=$getSummary();
pollCheck($summary['successful_polls']===10000&&$summary['sample_count']===4096,'sample memory bounded while full success count retained');
$now=14401;$events=[];$monitor=$make();$now=14701;$monitor->check();pollCheck($events[0][0]==='poll_outage','startup without successful polling also warns');
$now=14702;$monitor=$make();$events=[];$monitor->check();pollCheck($events===[],'daemon restart resets outage state');
$now=15002;$monitor=new TelegramPollMonitor(fn()=>$GLOBALS['now'],static function(){throw new RuntimeException('synthetic sink failure');});
$now=15302;$monitor->check();$monitor->success([]);pollCheck(true,'diagnostic sink failure cannot break successful polling');
$response=['status'=>0,'errno'=>3,'body'=>''];pollCheck(!$monitor->isTransient($failure()),'non-network curl failure remains visible');
$throwing=new TelegramBotClient($token,static function()use($token){throw new RuntimeException('https://api.telegram.org/bot'.$token);});
try{$throwing->request('getUpdates');}catch(TelegramBotException $e){pollCheck(!$monitor->isTransient($e)&&$e->diagnostics['stage']==='other','transport exceptions remain visible without fabricated timing stage');}
$response=['status'=>0,'errno'=>28,'body'=>'','timings'=>['connect_time'=>INF,'appconnect_time'=>NAN,'total_time'=>'secret']];$failure();
pollCheck($client->lastMetrics()['connect_time']===0.0&&$client->lastMetrics()['total_time']===0.0,'nonfinite and nonnumeric timing values sanitized');

$dir=sys_get_temp_dir().'/mlp488_'.bin2hex(random_bytes(8));mkdir($dir);$log=new Infra\AnnouncementLog($dir.'/log');
try{
 $response=['status'=>0,'errno'=>28,'body'=>'https://api.telegram.org/bot'.$token,'url'=>'https://api.telegram.org/bot'.$token,'error'=>$token,'timings'=>['connect_time'=>.1,'appconnect_time'=>0,'total_time'=>10,'url'=>$token,'primary_ip'=>'192.0.2.1']];
 $log->record('delivery_failed',[],$failure('sendMessage'));
 $row=json_decode(trim(file_get_contents($dir.'/log')),true);
 pollCheck($row['request_stage']==='tls'&&$row['method']==='sendMessage'&&(float)$row['total_time']===10.0,'existing delivery log gets safe request stage and timings');
 $log->record('poll_summary',[],null,$summary+['url'=>$token,'primary_ip'=>'192.0.2.1']);
 $bytes=file_get_contents($dir.'/log').json_encode($events).json_encode($client->lastMetrics());
 pollCheck(!str_contains($bytes,$token)&&!str_contains($bytes,'https://')&&!str_contains($bytes,'192.0.2.1'),'all diagnostic projections exclude token URL IP and raw curl text');
}finally{foreach(glob($dir.'/*') as $p)unlink($p);rmdir($dir);}
foreach(['network'=>[0,0,[]],'http'=>[0,0,['poll_failed']],'send'=>[0,0,['poll_failed']],'logic'=>[0,0,['poll_failed']],'database'=>[1,0,[]],'busy'=>[0,0,[]],'success'=>[0,1,[]]] as $mode=>[$exit,$heartbeats,$expectedEvents]){
    $pipes=[];$process=proc_open([PHP_BINARY,__DIR__.'/helpers/telegram_poll_worker_probe.php'],[1=>['pipe','w'],2=>['pipe','w']],$pipes,null,['MLP488_PROBE'=>$mode]);
    $output=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($process);$out=json_decode(trim($output),true);
    pollCheck($code===$exit&&($out['heartbeats']??-1)===$heartbeats&&($out['events']??null)===$expectedEvents,'daemon one-tick logging exit and heartbeat: '.$mode);
    pollCheck(($stderr==='')===in_array($mode,['network','busy','success'],true),'daemon stderr visibility: '.$mode);
}
echo $failed?"FAILURES: $failed\n":"ALL PASS\n";exit($failed?1:0);
