<?php
require_once __DIR__.'/integration_helpers.php';
if((it_config()['db']['host']??'')!=='db')it_skip('Polling diagnostics require isolated Docker');
it_require_db();$db=Infra\Database::getInstance()->getConnection();$cfg=Infra\ConfigManager::getInstance();
$failed=0;$check=function(bool $ok,string $label)use(&$failed){echo ($ok?'PASS ':'FAIL ').$label."\n";if(!$ok)++$failed;};
$keys=['announcements_verified_token_hash','announcements_verified_bot_id'];$saved=[];
foreach($keys as $key)$saved[$key]=$cfg->getOption($key,null);
$bot=988000488;$oldCursor=$db->query('SELECT update_offset FROM telegram_announcement_bot_cursors WHERE bot_id='.$bot)->fetch_assoc();
$token='988000488:'.str_repeat('a',35);$response=['status'=>0,'errno'=>28,'body'=>'','timings'=>['connect_time'=>0,'total_time'=>10]];
$calls=[];$now=0;$events=[];
$client=new Social\TelegramBotClient($token,function($method,$params)use(&$calls,&$response){$calls[]=[$method,$params];return $response;});
$monitor=new LLM\TelegramPollMonitor(fn()=>$GLOBALS['now'],function($event,$data)use(&$events){$events[]=[$event,$data];});
$store=new Domain\AnnouncementStore();$updateId=1950000000+random_int(1000,1000000);
try{
 $store->activatePollingBot($bot,$client->credentialFingerprint());
 $before=$store->pollingOffset($bot);$poller=new LLM\LyraBotPoller($store,$client,null,null,20,$monitor);
 for($i=0;$i<2;$i++){
  $now=$i?300:10;
  try{$poller->tick();$check(false,'network exception reaches worker');}catch(Social\TelegramBotException $e){$check($monitor->isTransient($e),'network exception reaches worker with getUpdates identity');}
 }
 $check(count($calls)===2&&$calls[0][1]['offset']===$before&&$calls[1][1]['offset']===$before,'failure neither retries within tick nor advances offset');
 $check(count($events)===1&&$events[0][0]==='poll_outage','poller accounts failed getUpdates exactly once');
 $check($db->query("SELECT IS_FREE_LOCK('lyra_telegram_poll') ok")->fetch_assoc()['ok']==1,'polling lock released after network failure');
 $response=['status'=>200,'body'=>json_encode(['ok'=>true,'result'=>[['update_id'=>$updateId,'message'=>['chat'=>['type'=>'group']]]]]),'timings'=>['connect_time'=>.2,'appconnect_time'=>.3,'starttransfer_time'=>.4,'total_time'=>.5]];
 $now=310;$poller->tick();$check(count($events)===2&&$events[1][0]==='poll_recovered','successful getUpdates records recovery before routing');
 $check($store->pollingOffset($bot)===$updateId+1,'valid update still advances durable cursor');
 $now=320;$poller->tick();$check((int)$db->query('SELECT COUNT(*) n FROM telegram_announcement_bot_updates WHERE bot_id='.$bot.' AND update_id='.$updateId)->fetch_assoc()['n']===1,'update replay remains deduplicated');
 $response=['status'=>429,'body'=>'{"ok":false,"error_code":429}'];
 try{$poller->tick();$check(false,'HTTP rejection propagates');}catch(Social\TelegramBotException $e){$check(!$monitor->isTransient($e)&&$e->diagnostics['http_status']===429,'HTTP rejection keeps original visible failure path');}
 $now=3600;$monitor->check();$summaries=array_values(array_filter($events,fn($e)=>$e[0]==='poll_summary'));$summary=$summaries[0][1];
 $check($summary['successful_polls']===2&&$summary['failures']['connection']===2&&$summary['failures']['other']===1,'real poller wiring counts only completed getUpdates outcomes');
}finally{
 $db->query('DELETE FROM telegram_announcement_bot_updates WHERE bot_id='.$bot.' AND update_id='.$updateId);
 if($oldCursor)$db->query('UPDATE telegram_announcement_bot_cursors SET update_offset='.(int)$oldCursor['update_offset'].' WHERE bot_id='.$bot);else $db->query('DELETE FROM telegram_announcement_bot_cursors WHERE bot_id='.$bot);
 foreach($saved as $key=>$value){if($value!==null)$cfg->setOption($key,(string)$value);else{$s=$db->prepare('DELETE FROM site_options WHERE key_name=?');$s->bind_param('s',$key);$s->execute();}}$cfg->flushCache();
}
echo $failed?"FAILURES: $failed\n":"ALL PASS\n";exit($failed?1:0);
