<?php
require_once __DIR__.'/integration_helpers.php';
$probe=it_require_db(); $probe->close();
require_once __DIR__.'/helpers/addressed_reply_transport.php';
require_once __DIR__.'/helpers/addressed_reply_fixture.php';
$db=Infra\Database::getInstance()->getConnection(); $cfg=Infra\ConfigManager::getInstance();
$base=(int)$db->query('SELECT COALESCE(MAX(id),0) FROM llm_memory_verification_events')->fetch_row()[0];
$state=addressedSetup(); $episodes=[];
try {
    $sql=file_get_contents(__DIR__.'/../migrations/2026_11_29_memory_verification_events.sql');
    for($i=0;$i<2;$i++){ $db->multi_query($sql); do { if($r=$db->store_result())$r->free(); } while($db->more_results() && $db->next_result()); }
    check((int)$db->query('SELECT COUNT(*) FROM llm_memory_verification_events')->fetch_row()[0] === 0, 'idempotent migration preserves empty event table');
    $llm=new LLM\LLMManager(); $prop=new ReflectionProperty($llm,'memoryVerificationTurn');
    $scope=['path'=>'worker','task'=>'mention','actor_ids'=>[$state['owner']],'identity_available'=>true,'question'=>'Помнишь, что было вчера?','job_ids'=>[1],'source_message_ids'=>[42]];
    $qcount=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch_row()[1];
    foreach(['off','unknown','act'] as $mode){
        $cfg->setOption('ai_memory_verifier_mode',$mode); $before=$qcount();
        $result=$llm->withMemoryVerification($scope,function()use($llm,$prop){check($prop->getValue($llm)===null,'disabled has no turn');return $llm->observeMemoryReply('EXACT_DRAFT_SENTINEL');});
        check($qcount()===$before+1 && $result==='EXACT_DRAFT_SENTINEL','off/unknown makes no extra SQL and preserves bytes');
    }
    $cfg->setOption('ai_memory_verifier_mode','observe');
    $ids=[];
    $llm->withMemoryVerification($scope,function()use($llm,$prop,&$ids,$scope){
        $outer=$prop->getValue($llm); $ids[]=$outer->id;
        try{$llm->withMemoryVerification($scope,function()use($llm,$prop,&$ids){$ids[]=$prop->getValue($llm)->id;throw new RuntimeException('EXCEPTION_SENTINEL');});}catch(RuntimeException $e){}
        check($prop->getValue($llm)===$outer,'nested exception restores outer scope');
    });
    check($prop->getValue($llm)===null && count(array_unique($ids))===2,'turn IDs isolated and outer released');
    foreach(['off','observe'] as $mode){
        $cfg->setOption('ai_memory_verifier_mode',$mode);
        $source=addressedMessage($state['owner'],'Помнишь, что было вчера? QUESTION_SENTINEL');
        $payload=addressedPayload($state,$source); $payload['message']='Помнишь, что было вчера?';
        $before=(int)$db->query('SELECT COUNT(*) FROM llm_memory_verification_events')->fetch_row()[0];
        Tests\AddressedTransport::reset([['seconds'=>1,'text'=>'Вчера ты рассказывал про синий фонарь. [РЕАКЦИЯ: like]']]);
        $cfg->setOption('ai_reactions','1');
        (new LLM\JobQueue())->enqueue('mention',$payload,0);addressedTick();
        $rows=$db->query('SELECT id,message,quoted_msg_ids FROM chat_messages WHERE user_id='.(int)$state['bot'].' AND id>'.$source)->fetch_all(MYSQLI_ASSOC);
        check(count($rows)===1 && str_contains($rows[0]['message'],'синий фонарь'),'one unchanged publication');
        check(count(Tests\AddressedTransport::$calls)===1,'observe adds no model calls');
        check((int)$db->query('SELECT COUNT(*) FROM chat_reactions WHERE message_id='.$source)->fetch_row()[0]===1,'reaction applied exactly once');
        $events=$db->query('SELECT * FROM llm_memory_verification_events WHERE id>'.$base)->fetch_all(MYSQLI_ASSOC);
        check(count($events)===$before+($mode==='observe'?1:0),'one event per observed worker turn, none in off');
        if($mode==='observe'){
            $event=end($events);check($event['reason']==='candidate_past_recall','worker classifies factual recall');
            $refs=json_decode($event['source_refs'],true);check(in_array($source,array_column($refs,'id'),true),'event identifies used chat source');
            $encoded=json_encode($events);foreach(['QUESTION_SENTINEL','EXACT_DRAFT_SENTINEL','EXCEPTION_SENTINEL','фонарь','Synthetic','Помнишь']as$secret)check(!str_contains($encoded,$secret),'event has no free text');
        }
        if ($mode==='off' && count($rows)===1) $db->query('DELETE FROM chat_messages WHERE id='.(int)$rows[0]['id']);
    }
    // Capture the exact final context after return focus, without model calls.
    $insert = $db->prepare("INSERT INTO chat_messages (user_id, username, message, created_at)
        VALUES (?, 'Synthetic', 'Сообщение из истории чата.', UTC_TIMESTAMP() - INTERVAL 1 DAY)");
    $insert->bind_param('i', $state['owner']);
    $insert->execute();
    $historySource = (int)$insert->insert_id;
    $llm=new LLM\LLMManager();
    $llm->withMemoryVerification($scope,function()use($llm,$prop,$historySource){
        $context=$llm->buildReplyContext(limit: 4, includePinned: false, includeMemory: false);
        $capture=new ReflectionMethod($llm,'captureMemoryEvidence');$capture->invoke($llm,$context);
        $bundle=$prop->getValue($llm)->bundle;
        check($bundle->matches($context),'bundle matches exact generated context');
        check(in_array($historySource,array_column($bundle->fragments,'id'),true),'bundle includes the historical chat message');
        foreach($bundle->fragments as$f) check(mb_substr($context[$f['context_index']]['content'],$f['context_start'],$f['context_end']-$f['context_start'])===$f['rendered'],'fragment rendered offsets match final context');
    });
    $llm->withMemoryVerification($scope,function()use($llm,$prop){check($prop->getValue($llm)->results===[] && $prop->getValue($llm)->bundle===null,'next job inherits no evidence');});
    $botSource=addressedMessage($state['bot'],'Синтетический [№123] фонарь.');
    $llm->withMemoryVerification($scope,function()use($llm,$prop,$botSource){
        $context=$llm->buildReplyContext(4,null,null,false,false);
        (new ReflectionMethod($llm,'captureMemoryEvidence'))->invoke($llm,$context);
        foreach($prop->getValue($llm)->bundle->fragments as$f)if($f['id']===$botSource){
            check($f['text']===LLM\ResponseSanitizer::stripMessageIds('Синтетический [№123] фонарь.') && !str_contains($f['text'],'№123'),'bot evidence contains only emitted source text');
        }
    });
    // Capture the exact raw source version before public formatting changes names, UTC and markup.
    $source=addressedMessage($state['owner'],'Синтетический **источник** памяти.');
    $raw=(new Domain\ChatManager())->memorySourceRows([$source])[0];
    $llm->withMemoryVerification($scope,function()use($llm,$prop,$raw,$source){
        $context=$llm->buildReplyContext(4,null,null,false,false);
        (new ReflectionMethod($llm,'captureMemoryEvidence'))->invoke($llm,$context);
        $fragments=array_values(array_filter($prop->getValue($llm)->bundle->fragments,static fn($f)=>$f['id']===$source));
        check(count($fragments)===1 && $fragments[0]['signature']===LLM\MemoryEpisodeBuilder::signature($raw,'chat')
            && $fragments[0]['utc']===$raw['created_at'],'raw UTC/signature preserved before rendering');
    });
    $queue=new LLM\JobQueue();$queue->enqueue('mention',addressedPayload($state,$source),0);
    $llm->withMemoryVerification($scope,function()use($llm,$prop){
        check(!$prop->getValue($llm)->collectsEvidence(),'backlog skips additional preparation');
        $llm->buildReplyContext(4,null,null,false,false);
        check($prop->getValue($llm)->results===[],'backlog collects no source bundle');
        $llm->observeMemoryReply('Вчера ты выбрал синий фонарь.');
    });
    check($db->query('SELECT reason FROM llm_memory_verification_events ORDER BY id DESC LIMIT 1')->fetch_row()[0]==='reactive_backlog','backlog has fixed metadata reason');
    $db->query('DELETE FROM llm_jobs WHERE id>'.(int)$state['llm_jobs']);
    $llm->withMemoryVerification(array_replace($scope,['path'=>'inline']),function()use($llm,$prop){
        $llm->buildReplyContext(4,null,null,false,false);
        check($prop->getValue($llm)->results===[],'unsupported path never collects evidence');
        $llm->observeMemoryReply('Вчера ты выбрал синий фонарь.');
    });
    check($db->query('SELECT reason FROM llm_memory_verification_events ORDER BY id DESC LIMIT 1')->fetch_row()[0]==='unsupported_path','unsupported path records fixed skip reason');
    $countBefore=(int)$db->query('SELECT COUNT(*) FROM llm_memory_verification_events')->fetch_row()[0];
    for($i=0;$i<2;$i++){ $db->multi_query($sql); do { if($r=$db->store_result())$r->free(); } while($db->more_results() && $db->next_result()); }
    check($countBefore===(int)$db->query('SELECT COUNT(*) FROM llm_memory_verification_events')->fetch_row()[0],'repeated migration preserves existing events');
    // Real retrieval with a local vector function; output and retrieval count stay identical.
    foreach(['ai_memory_enabled'=>1,'ai_memory_recall_enabled'=>1,'ai_memory_block_limit'=>8000]as$key=>$value)$cfg->setOption($key,(string)$value);
    $source=addressedMessage($state['owner'],'Синтетическая орхидея MEMORY_SOURCE_SENTINEL');
    $llm=new LLM\LLMManager();$profile=$llm->conversationRecallProfile();$store=new Domain\MemoryEpisodeManager();$reader=new LLM\MemorySourceReader();
    $row=(new Domain\ChatManager())->memorySourceRows([$source])[0];$episode=(new LLM\MemoryEpisodeBuilder($state['bot']))->chat([$row],$profile)[0];
    $record=$store->register($episode,$reader->current(...));$episodes[]=(int)$record['id'];$vector=array_fill(0,512,0.0);$vector[0]=1;
    $store->publish($episode,$record,'орхидея',$vector,$reader->current(...));$queries=0;
    $retriever=new LLM\MemoryRetriever($store,$reader,$profile,$state['bot'],function()use($vector,&$queries){$queries++;return ['vector'=>$vector];});
    (new ReflectionProperty($llm,'memoryRetriever'))->setValue($llm,$retriever);
    $baseContext=[['role'=>'user','content'=>'Вопрос об орхидее']];
    $cfg->setOption('ai_memory_verifier_mode','off');
    $off=$llm->withMemoryVerification($scope,fn()=>$llm->recallOrdinaryContext($baseContext,'орхидея',[$state['owner']]));
    $cfg->setOption('ai_memory_verifier_mode','observe');
    $llm->withMemoryVerification($scope,function()use($llm,$baseContext,$off,$source,$state,$prop,&$queries){
        $on=$llm->recallOrdinaryContext($baseContext,'орхидея',[$state['owner']]);
        check($on===$off && $queries===2,'off/observe recall output identical with one retrieval each');
        (new ReflectionMethod($llm,'captureMemoryEvidence'))->invoke($llm,$on);
        $bundle=$prop->getValue($llm)->bundle;
        check($bundle->matches($on) && in_array($source,array_column($bundle->sourceMetadata(),'id'),true),'real recalled source captured after budget');
        foreach($bundle->fragments as$f)check(is_int($f['start_offset']) && $f['end_offset']>=$f['start_offset'],'recall has typed source offsets');
        $llm->recallOrdinaryContext($baseContext,'орхидея',[$state['bot']]);
        check($queries===2,'observation does not extend owner recall gate');
    });
    Tests\AddressedTransport::reset([['seconds'=>40,'error'=>true],['seconds'=>2,'text'=>'Вчера ты выбрал синий фонарь.']]);
    Tests\AddressedTransport::run(fn()=>$llm->withMemoryVerification($scope,function()use($llm,$scope,$prop){
        $llm->generateAddressedReply([['role'=>'user','content'=>$scope['question']]]);
        $turn=$prop->getValue($llm);
        check(count($turn->generationStages)===2 && $turn->generationStages[0]['deadline_at']===1040.0
            && $turn->generationStages[1]['deadline_at']===1055.0,'turn records actual 40+15 generation stages');
        $llm->observeMemoryReply('Вчера ты выбрал синий фонарь.');
        check($turn->verificationDeadline<=$turn->generationDeadline && $turn->draftReadyAt===1042.0,'observation shares generation clock and outer deadline');
    }));
    // Missing schema / store failure cannot suppress a prepared response.
    $db->query('RENAME TABLE llm_memory_verification_events TO llm_memory_verification_events_it481');
    try {check($llm->withMemoryVerification($scope,fn()=>$llm->observeMemoryReply('EXACT_DRAFT_SENTINEL'))==='EXACT_DRAFT_SENTINEL','observer SQL failure preserves draft');}
    finally {$db->query('RENAME TABLE llm_memory_verification_events_it481 TO llm_memory_verification_events');}
} finally {
    foreach($episodes as$id)$db->query('DELETE FROM memory_episodes WHERE id='.(int)$id);
    $db->query('DELETE FROM llm_memory_verification_events WHERE id>'.$base);
    $db->query('DELETE FROM chat_reactions WHERE message_id>'.(int)$state['chat_messages']);
    addressedCleanup($state);
}
it_done();
