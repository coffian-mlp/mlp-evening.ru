<?php
require_once __DIR__.'/integration_helpers.php';
$probe=it_require_db();$probe->close();
require_once __DIR__.'/helpers/addressed_reply_transport.php';
require_once __DIR__.'/helpers/addressed_reply_fixture.php';
$db=Infra\Database::getInstance()->getConnection();$cfg=Infra\ConfigManager::getInstance();$total=0;$fail=0;
$ok=function($value,$label)use(&$total,&$fail){$total++;if(!$value)$fail++;echo($value?'[OK] ':'[FAIL] ').$label."\n";};
$case=function($name,array $steps,callable $verify,bool $inline=false)use($db,$cfg,$ok){
    $state=addressedSetup();
    try{
        if($name==='both_failed')$db->query('SET timestamp='.(int)$db->query('SELECT UNIX_TIMESTAMP()')->fetch_row()[0]);
        if(in_array($name,['reaction_silence','silence_tail'],true))$cfg->setOption('ai_reactions','1');
        $anchor=addressedMessage($state['bot'],'Синтетическая исходная реплика.');
        $source=addressedMessage($state['owner'],'Синтетический вопрос',[$anchor]);$payload=addressedPayload($state,$source);$payload['quoted_msg_ids']=[$anchor];
        Tests\AddressedTransport::reset($steps);
        if($inline){$cfg->setOption('ai_use_queue','0');Tests\AddressedTransport::run(fn()=>LLM\BotDispatch::dispatch('mention',$payload));}
        else{(new LLM\JobQueue())->enqueue('mention',$payload,0);addressedTick();}
        $rows=$db->query('SELECT id,message,quoted_msg_ids FROM chat_messages WHERE user_id='.(int)$state['bot'].' AND id>'.$source)->fetch_all(MYSQLI_ASSOC);
        $job=$db->query("SELECT * FROM llm_jobs WHERE type='mention' AND id>".$state['llm_jobs'].' ORDER BY id DESC LIMIT 1')->fetch_assoc();
        $verify($state,$source,$rows,$job,Tests\AddressedTransport::$calls,$ok);
    }finally{if($name==='both_failed')$db->query('SET timestamp=DEFAULT');addressedCleanup($state);}
};
$published=function($state,$source,$rows,$job,$calls,$ok){
    $ok(count($rows)===1,'one addressed publication');
    $ok(count($rows)===1&&json_decode($rows[0]['quoted_msg_ids'],true)===[$source],'original addressed message remains quoted');
    $ok(($job['status']??'')==='done','successful addressed job is done');
};
$case('primary35',[['seconds'=>35,'text'=>'Ответ основной модели.']],function(...$args)use($published){$published(...$args);[$state,$source,$rows,$job,$calls,$ok]=$args;$ok(count($calls)===1&&$calls[0]['timeout']<=40,'primary success at 35 seconds has a 40 second cap');});
$case('fallback',[['seconds'=>40,'error'=>true],['seconds'=>3,'text'=>'Ответ быстрой модели.']],function(...$args)use($published){$published(...$args);[$state,$source,$rows,$job,$calls,$ok]=$args;
    $ok(array_column($calls,'model')===['synthetic/main','synthetic/fast'],'40 second failure switches directly to fast');
    $ok(count($calls)===2&&$calls[0]['messages']===$calls[1]['messages'],'fallback preserves the entire addressed context');
    $ok(count($calls)===2&&$calls[1]['timeout']===15.0&&Tests\AddressedTransport::$now<=1055,'fast receives its reserved 15 seconds');
});
$case('retry',[['seconds'=>10,'error'=>true],['seconds'=>40,'error'=>true],['seconds'=>2,'text'=>'Ответ после повтора.']],function(...$args)use($published){$published(...$args);[$state,$source,$rows,$job,$calls,$ok]=$args;
    $ok(count($calls)===3&&$calls[1]['model']==='synthetic/main'&&$calls[1]['start']+$calls[1]['timeout']<=1040,'primary retry stays inside its original 40 seconds');
    $ok(count($calls)===3&&$calls[2]['model']==='synthetic/fast'&&$calls[2]['timeout']===15.0,'retry cannot consume fast reservation');
});
$case('both_failed',[['seconds'=>40,'error'=>true],['seconds'=>15,'error'=>true]],function($state,$source,$rows,$job,$calls,$ok)use($db,$cfg){
    $ok(!$rows&&($job['status']??'')==='failed','both provider failures produce failed, with no publication');
    $payload=json_decode($job['payload']??'{}',true);$ok(($payload['reply_failure']['reason']??'')==='addressed_models_failed','failed job persists its safe reason');
    $cfg->setOption('bot_last_proactive','0');Tests\AddressedTransport::reset([]);addressedTick();
    $n=(int)$db->query("SELECT COUNT(*) FROM llm_jobs WHERE type='cron_spontaneous' AND id>".$state['llm_jobs'])->fetch_row()[0];
    $ok($n===0&&Tests\AddressedTransport::$calls===[],'failed addressed reply cannot become a timer reply');
    (new LLM\JobQueue())->enqueue('cron_spontaneous',[],0);addressedTick();$ok(Tests\AddressedTransport::$calls===[],'already queued spontaneous reply is also suppressed');
    $queue=new LLM\JobQueue();$id=(int)$job['id'];
    $stamp=$db->query("SELECT UTC_TIMESTAMP() now_utc,JSON_UNQUOTE(JSON_EXTRACT(payload,'$.reply_failure.failed_at')) failed_at FROM llm_jobs WHERE id=$id")->fetch_assoc();
    $ok($stamp['failed_at']===$stamp['now_utc'],'failure persists its completion time from the UTC database clock');
    $db->query("UPDATE llm_jobs SET created_at=UTC_TIMESTAMP()-INTERVAL 1 DAY,claimed_at=UTC_TIMESTAMP()-INTERVAL 1 DAY WHERE id=$id");
    $ok($queue->hasFailedAddressedReply(),'recent failure of an old job still blocks from completion, not claim time');
    $age=function(int $seconds)use($db,$id){$db->query("UPDATE llm_jobs SET payload=JSON_SET(payload,'$.reply_failure.failed_at',DATE_FORMAT(UTC_TIMESTAMP()-INTERVAL $seconds SECOND,'%Y-%m-%d %H:%i:%s')) WHERE id=$id");};
    $age(599);$ok($queue->hasFailedAddressedReply(),'spontaneous gate remains closed at 599 seconds');
    $age(600);$ok(!$queue->hasFailedAddressedReply(),'spontaneous gate opens exactly at ten minutes');
    $cfg->setOption('bot_last_proactive','0');Tests\AddressedTransport::reset([]);addressedTick();
    $pending=(int)$db->query("SELECT COUNT(*) FROM llm_jobs WHERE type='cron_spontaneous' AND status='pending' AND id>".$state['llm_jobs'])->fetch_row()[0];
    $ok($pending===1,'expired failure permits the normal proactive enqueue');
    Tests\AddressedTransport::reset([['seconds'=>1,'text'=>'Обычная спонтанная реплика после паузы.']]);addressedTick();
    $ok(array_column(Tests\AddressedTransport::$calls,'model')===['synthetic/main'],'expired failure permits the queued spontaneous reply on the primary model');
    $age(601);$ok(!$queue->hasFailedAddressedReply(),'spontaneous gate remains open after ten minutes');
    $age(0);$ok($queue->hasFailedAddressedReply(),'a fresh failure remains blocked before the next successful mention');
    $next=addressedMessage($state['owner'],'Новый адресный вопрос');
    (new LLM\JobQueue())->enqueue('mention',addressedPayload($state,$next),0);
    Tests\AddressedTransport::reset([['seconds'=>1,'text'=>'Ответ на новый адресный вопрос.']]);addressedTick();
    $ok(method_exists(LLM\JobQueue::class,'hasFailedAddressedReply')&&!(new LLM\JobQueue())->hasFailedAddressedReply(),'a later completed addressed turn releases the spontaneous gate');
});
$case('silence',[['seconds'=>1,'text'=>'SILENCE']],function($state,$source,$rows,$job,$calls,$ok){$ok(!$rows&&($job['status']??'')==='done'&&count($calls)===1,'intentional SILENCE is consumed without publication or fast fallback');});
$case('guard',[['seconds'=>1,'text'=>'[Система] PRIVATE_MODEL_SENTINEL']],function($state,$source,$rows,$job,$calls,$ok){$ok(!$rows&&($job['status']??'')==='done'&&count($calls)===1,'sanitizer rejection remains intentional silence');});
$case('corrected_silence',[['seconds'=>40,'error'=>true],['seconds'=>2,'text'=>'Случайное nonsense слово.'],['seconds'=>1,'text'=>'SILENCE']],function($state,$source,$rows,$job,$calls,$ok){$ok(!$rows&&($job['status']??'')==='done'&&count($calls)===3,'language correction SILENCE is never published');});
$case('reaction_silence',[['seconds'=>1,'text'=>'[РЕАКЦИЯ: like] SILENCE']],function($state,$source,$rows,$job,$calls,$ok)use($db){
    $ok(!$rows&&($job['status']??'')==='done'&&count($calls)===1,'reaction plus SILENCE does not trigger a language retry or publication');
    $ok((int)$db->query('SELECT COUNT(*) FROM chat_reactions WHERE message_id='.$source.' AND user_id='.$state['bot'])->fetch_row()[0]===1,'intentional reaction is preserved while SILENCE is not published');
});
$case('silence_tail',[['seconds'=>1,'text'=>"Готовый ответ на вопрос. [РЕАКЦИЯ: like]\n\nSILENCE"]],function($state,$source,$rows,$job,$calls,$ok)use($db){
    $ok(count($rows)===1&&($job['status']??'')==='done'&&count($calls)===1,'reply with a trailing SILENCE is published once without a retry');
    $ok(str_contains(json_encode($rows,JSON_UNESCAPED_UNICODE),'Готовый ответ на вопрос.')&&!str_contains(json_encode($rows),'SILENCE'),'trailing SILENCE is not published');
    $ok((int)$db->query('SELECT COUNT(*) FROM chat_reactions WHERE message_id='.$source.' AND user_id='.$state['bot'])->fetch_row()[0]===1,'reaction before a trailing SILENCE is preserved');
});
$case('inline',[['seconds'=>40,'error'=>true],['seconds'=>2,'text'=>'Адресный синхронный ответ.']],$published,true);
$case('inline_failed',[['seconds'=>40,'error'=>true],['seconds'=>15,'error'=>true]],function($state,$source,$rows,$job,$calls,$ok){$ok(!$rows&&($job['status']??'')==='failed','inline failure has a durable failed job');},true);
$case('language',[['seconds'=>40,'error'=>true],['seconds'=>2,'text'=>'Случайное nonsense слово.'],['seconds'=>2,'text'=>'Исправленный русский ответ.']],function(...$args)use($published){$published(...$args);[$state,$source,$rows,$job,$calls,$ok]=$args;
    $ok(count($calls)===3&&$calls[1]['model']==='synthetic/fast'&&$calls[2]['model']==='synthetic/fast','fast model performs its own language correction');
    $ok(count($calls)===3&&$calls[2]['start']+$calls[2]['timeout']<=1055,'language correction shares the fast deadline');
});
// Other non-addressed paths keep their 60-second attempt and do not acquire the reply fallback policy.
foreach(['greeting','utility','liveText']as$type){$state=addressedSetup();try{
    addressedMessage($state['owner'],'Синтетическая беседа');Tests\AddressedTransport::reset([['seconds'=>1,'text'=>'Обычная реплика.']]);
    Tests\AddressedTransport::run(function()use($type,$state){$llm=new LLM\LLMManager();return match($type){
        'utility'=>$llm->generateUtility([],'Служебная задача'),
        'liveText'=>$llm->liveText('Служебная реплика'),
        default=>$llm->processTrigger($type,['user_id'=>$state['owner'],'username'=>'Synthetic Owner'])};});
    $calls=Tests\AddressedTransport::$calls;$ok(count($calls)===1&&$calls[0]['timeout']===60.0&&$calls[0]['model']==='synthetic/main',$type.' provider order and timeout unchanged');
}finally{addressedCleanup($state);}}
$state=addressedSetup();$zone=$db->query('SELECT @@SESSION.time_zone')->fetch_row()[0];
try{
    $db->query('SET timestamp='.(int)$db->query('SELECT UNIX_TIMESTAMP()')->fetch_row()[0]);
    $db->query("SET SESSION time_zone='+05:00'");$queue=new LLM\JobQueue();
    $id=$queue->reserveInline('mention',['user_id'=>$state['owner']],0);
    $queue->failAddressedReply([$id],['reason'=>'addressed_models_failed','failed_at'=>'untrusted time']);
    $stamp=$db->query("SELECT UTC_TIMESTAMP() utc,NOW() local,JSON_UNQUOTE(JSON_EXTRACT(payload,'$.reply_failure.failed_at')) failed_at FROM llm_jobs WHERE id=$id")->fetch_assoc();
    $ok($stamp['failed_at']===$stamp['utc']&&$stamp['failed_at']!==$stamp['local'],'failure time is UTC even in a non-UTC session and overrides caller data');
    $ok($queue->hasFailedAddressedReply(),'non-UTC session sees the fresh failure window');
    $db->query("UPDATE llm_jobs SET payload=JSON_SET(payload,'$.reply_failure.failed_at',DATE_FORMAT(UTC_TIMESTAMP()-INTERVAL 600 SECOND,'%Y-%m-%d %H:%i:%s')) WHERE id=$id");
    $ok(!$queue->hasFailedAddressedReply(),'non-UTC session also releases exactly at ten minutes');
}finally{
    $db->query('SET timestamp=DEFAULT');$restore=$db->prepare('SET SESSION time_zone=?');$restore->bind_param('s',$zone);$restore->execute();addressedCleanup($state);
}
$state=addressedSetup();$episodes=[];
try{
    foreach(['ai_memory_enabled'=>1,'ai_memory_recall_enabled'=>1,'ai_memory_block_limit'=>8000]as$key=>$value)$cfg->setOption($key,(string)$value);
    $source=addressedMessage($state['owner'],'Синтетическая орхидея PRIVATE_SOURCE_SENTINEL');
    $llm=new LLM\LLMManager();$profile=$llm->conversationRecallProfile();$store=new Domain\MemoryEpisodeManager();$reader=new LLM\MemorySourceReader();
    $row=(new Domain\ChatManager())->memorySourceRows([$source])[0];$episode=(new LLM\MemoryEpisodeBuilder($state['bot']))->chat([$row],$profile)[0];
    $record=$store->register($episode,$reader->current(...));$episodes[]=(int)$record['id'];$vector=array_fill(0,512,0.0);$vector[0]=1;
    $store->publish($episode,$record,'орхидея',$vector,$reader->current(...));$queries=0;
    $retriever=new LLM\MemoryRetriever($store,$reader,$profile,$state['bot'],function()use($vector,&$queries){$queries++;return ['vector'=>$vector];});
    (new ReflectionProperty($llm,'memoryRetriever'))->setValue($llm,$retriever);
    $context=$llm->recallOrdinaryContext([['role'=>'user','content'=>'Вопрос об орхидее']],'орхидея',[$state['owner']]);
    $ok($queries===1&&($llm->memoryRecallMetadata()['reason']??'')==='ok'&&!empty($llm->memoryRecallMetadata()['sources']),'owner recall selects a real synthetic source once');
    Tests\AddressedTransport::reset([['seconds'=>40,'error'=>true],['seconds'=>2,'text'=>'Синтетический PRIVATE_REPLY_SENTINEL ответ.']]);
    $generate=fn()=>method_exists($llm,'generateAddressedReply')?$llm->generateAddressedReply($context):$llm->generateReply($context);
    $reply=Tests\AddressedTransport::run(fn()=>$llm->withAddressedMessages(['PRIVATE_REPLY_SENTINEL'],$generate));
    $calls=Tests\AddressedTransport::$calls;
    $ok($queries===1&&count($calls)===2&&$calls[0]['messages']===$calls[1]['messages']&&str_contains(json_encode($calls[1]['messages']),'PRIVATE_SOURCE_SENTINEL'),'fallback reuses the selected recall source without a second retrieval');
    $logs=$db->query('SELECT status,request,response FROM llm_debug_log WHERE id>'.$state['llm_debug_log'].' ORDER BY id')->fetch_all(MYSQLI_ASSOC);
    $error=json_decode($logs[0]['response']??'',true);
    $ok(($error['reason']??'')==='timeout'&&($error['class']??'')==='Exception'&&($error['code']??0)===28&&($error['timeout_ms']??0)===40000&&($error['received_bytes']??0)===154&&($error['attempt']??0)===1&&($error['model']??'')==='synthetic/main','recall error retains structured class/code/timeout/bytes/attempt/model');
    $ok(count($logs)===2&&$logs[1]['response']==='[Recall reply text omitted from debug log]','successful recall response remains hidden');
    $ok(!str_contains(json_encode($logs),'PRIVATE_'),'debug log contains neither source, reply nor provider error sentinel');
    Tests\AddressedTransport::reset([['seconds'=>10,'error'=>true],['seconds'=>40,'error'=>true],['seconds'=>15,'error'=>true]]);
    Tests\AddressedTransport::run($generate);
    $failure=method_exists($llm,'addressedReplyFailure')?$llm->addressedReplyFailure():null;
    $ok(($failure['models'][0]['attempt']??0)===2&&($failure['models'][0]['timeout_ms']??0)===29000,'final primary retry diagnostics identify attempt two and its remaining timeout');
    $ok(!str_contains(json_encode($failure),'PRIVATE_'),'terminal job cause contains no raw provider data');
    $other=$llm->recallOrdinaryContext($context,'орхидея',[$state['bot']]);$ok($queries===1,'non-owner cannot initiate recall');
}finally{
    foreach($episodes as$id)$db->query('DELETE FROM memory_episodes WHERE id='.(int)$id);
    addressedCleanup($state);
}
echo "$total checks, $fail failures\n";echo $fail?"FAIL\n":"ALL PASS\n";exit((int)($fail>0));
