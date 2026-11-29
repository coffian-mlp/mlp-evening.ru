<?php
require_once __DIR__.'/integration_helpers.php';$probe=it_require_db();$probe->close();ob_start();
require_once __DIR__.'/helpers/addressed_reply_transport.php';require_once __DIR__.'/helpers/addressed_reply_fixture.php';require_once __DIR__.'/helpers/memory_verifier_fixture.php';
$db=Infra\Database::getInstance()->getConnection();$cfg=Infra\ConfigManager::getInstance();$state=addressedSetup();
$eventBase=(int)$db->query('SELECT COALESCE(MAX(id),0) FROM llm_memory_verification_events')->fetch_row()[0];$turns=[];$months=[];
$run=static function(array $steps,array $change=[])use($cfg,$db,$state,&$turns,&$months){
    $cfg->setOption('ai_memory_verifier_mode','shadow');verifierSettings();
    $source=addressedMessage($state['owner'],'FixtureAlias вчера выбрал синий маяк.');
    $row=(new Domain\ChatManager())->memorySourceRows([$source])[0];
    Tests\AddressedTransport::reset($steps);
    return Tests\AddressedTransport::run(function()use($source,$row,$state,$change,&$turns,&$months){
        $turn=new LLM\MemoryVerificationTurn(['question'=>'Помнишь, что было вчера? QUESTION_SENTINEL','actor_ids'=>[$state['owner']],'path'=>'worker','task'=>'mention','source_message_ids'=>[$source]],'shadow');
        $turn->draftReadyAt=LLM\RequestDeadline::now();$turn->generationDeadline=1040;$turn->eligibilityReason='candidate_past_recall';$turns[]=$turn->id;
        $turn->bundle=new LLM\MemoryEvidenceBundle([['type'=>'chat','id'=>$source,'author_id'=>$state['owner'],'utc'=>$row['created_at'],'revision'=>0,'signature'=>LLM\MemoryEpisodeBuilder::signature($row,'chat'),'text'=>$row['message'],'independent'=>true]],'complete','','');
        if(isset($change['before']))$change['before']($turn,$source);
        $result=(new LLM\MemoryReplyVerifier())->verify($turn,'Вчера ты выбрал синий маяк. DRAFT_SENTINEL [РЕАКЦИЯ: like]');
        if($result['month'])$months[$result['month']]=true;
        return $result;
    });
};
try{
    $source=addressedMessage($state['owner']," A &amp; B\n  snapshot ");$row=(new Domain\ChatManager())->memorySourceRows([$source])[0];
    $case=['question_id'=>null,'answer_id'=>null,'evidence_completeness'=>'complete','sources'=>[['usage'=>'evidence','type'=>'chat','id'=>$source,'author_id'=>$state['owner'],
        'revision'=>(int)$row['conversation_revision'],'utc'=>gmdate('c',strtotime($row['created_at'].' UTC')),'text'=>$row['message'],'signature'=>hash('sha256',$row['message'])]]];
    $readerDb=new LLM\MemoryVerifierDatabase();$reader=new LLM\MemoryVerifierSources($readerDb);
    check($reader->replay($case)!==null,'reconstructed collection hashes exact raw HTML and whitespace snapshot');
    $db->query("UPDATE chat_messages SET message='changed snapshot' WHERE id=$source");
    check($reader->replay($case)===null,'reconstructed live edit fails snapshot verification');$readerDb->close();
    $r=$run([['seconds'=>0.1,'body'=>verifierBody()]]);
    check($r['reason']==='ok'&&$r['financial_state']==='settled'&&$r['cost_microrub']===8540,'valid verdict with receipt settlement');
    check(count(Tests\AddressedTransport::$calls)===1,'single isolated HTTP');
    $meta=json_decode($db->query("SELECT metadata FROM llm_memory_verifier_results WHERE attempt_id='".$r['attempt_id']."'")->fetch_row()[0],true);
    check($meta['actual_model']==='synthetic/verifier'&&$meta['actual_provider']==='synthetic-endpoint'&&$meta['identity_status']==='matched','exact response identity retained in linked attempt audit');
    check($meta['input_completeness']==='complete'&&$meta['verifier_sources'][0]['ref']==='S1'&&$meta['verifier_sources'][0]['id']>0,'audit maps exact verifier refs and completeness without text');
    check($db->query("SELECT COUNT(*) FROM llm_usage WHERE task='memory_reply_verify' AND id>".$state['llm_usage'])->fetch_row()[0]==1,'exactly one usage row per HTTP');
    $invalid=verifierBody();$invalid['choices'][0]['message']['content']='{';$r=$run([['seconds'=>0.1,'body'=>$invalid]]);
    check($r['reason']==='invalid_result'&&$r['invalid_code']==='invalid_json','fixed JSON diagnostic without response content');
    $audit=json_decode($db->query("SELECT metadata FROM llm_memory_verifier_results WHERE attempt_id='".$r['attempt_id']."'")->fetch_row()[0],true);
    check($audit['invalid_code']==='invalid_json','invalid code persisted through whitelist');
    $r=$run([['seconds'=>10]]);check($r['reason']==='timeout'&&$r['financial_state']==='unknown'&&$r['total_ms']<=5000,'timeout within 5s preserves unknown cost');
    $r=$run([['seconds'=>0.1,'raw'=>'RAW_RESPONSE_SENTINEL']]);check($r['reason']==='invalid_result'&&$r['financial_state']==='unknown','malformed response and unknown usage');
    $r=$run([['seconds'=>0.1,'body'=>verifierBody()]],['before'=>static function($t){$t->generationDeadline=1000.5;}]);
    check($r['reason']==='deadline'&&!Tests\AddressedTransport::$calls,'outer deadline forbids optional HTTP');
    $r=$run([],['before'=>static function($t,$source)use($db){$db->query("UPDATE chat_messages SET message='edited' WHERE id=$source");}]);
    check($r['reason']==='sources_changed'&&!Tests\AddressedTransport::$calls,'source revision revalidated before HTTP');
    $r=$run([],['before'=>static function($t)use($state){Domain\Privacy::setAccountConsent($state['owner'],false,false);}]);
    check($r['reason']==='sources_changed'&&!Tests\AddressedTransport::$calls,'withdrawal stops export');
    Domain\Privacy::setAccountConsent($state['owner'],true,false);
    $r=$run([],['before'=>static function($t)use($state){(new LLM\JobQueue())->enqueue('mention',addressedPayload($state,1),0);}]);
    check($r['reason']==='reactive_backlog'&&!Tests\AddressedTransport::$calls,'reactive backlog no network');
    $db->query('DELETE FROM llm_jobs WHERE id>'.$state['llm_jobs']);
    $r=$run([],['before'=>static function($t)use($cfg){$cfg->setOption('ai_memory_verifier_profile','{}');}]);
    check($r['reason']==='price_unknown'&&!Tests\AddressedTransport::$calls,'missing price no network');
    $r=$run([['seconds'=>0.1,'body'=>verifierBody(),'during'=>static function()use($cfg){$cfg->setOption('ai_memory_verifier_mode','off');}]]);
    check($r['reason']==='mode_off'&&$r['financial_state']==='settled'&&$r['result']===null,'off during flight keeps numeric settlement only');
    $r=$run([],['before'=>static function($t)use($cfg){$cfg->setOption('ai_memory_verifier_mode','off');}]);
    check($r['reason']==='mode_off'&&!Tests\AddressedTransport::$calls,'fresh off no network');
    $r=$run([],['before'=>static function($t){$t->scope; $t->bundle=new LLM\MemoryEvidenceBundle([],'none','','');$t->draftReadyAt=994;}]);
    check($r['reason']==='deadline'&&!Tests\AddressedTransport::$calls,'already spent 5s no network');
    $r=$run([],['before'=>static function($t)use($cfg){$cfg->setOption('ai_memory_verifier_profile',verifierProfileJson(['monthly_limit_microrub'=>0]));}]);
    check($r['reason']==='budget_exhausted'&&!Tests\AddressedTransport::$calls,'exhausted skip');
    verifierSettings();$cfg->setOption('ai_memory_verifier_mode','shadow');
    $case=json_decode(file(__DIR__.'/fixtures/memory_dataset/cases.jsonl')[0],true);
    $case['question']='Помнишь, что было вчера?';$case['draft']='Вчера ты выбрал синий маяк.';$case['path']='synthetic_memory';
    check(str_starts_with(LLM\MemoryVerifierReplay::selectionReason($case),'candidate_'),'private synthetic path is selected offline');
    Tests\AddressedTransport::reset([['seconds'=>0.1,'body'=>verifierBody()]]);
    $method=new ReflectionMethod(LLM\MemoryVerifierReplay::class,'verifyCase');
    $r=Tests\AddressedTransport::run(fn()=>$method->invoke(new LLM\MemoryVerifierReplay(),$case,false));
    check($r['reason']==='ok'&&count(Tests\AddressedTransport::$calls)===1,'private synthetic evidence requires no production source record');
    $realQuestion=addressedMessage($state['owner'],'Синтетическая зависимость для проверки Privacy.');
    $case['question_id']=$realQuestion;Domain\Privacy::setAccountConsent($state['owner'],false,false);
    Tests\AddressedTransport::reset([]);
    $r=Tests\AddressedTransport::run(fn()=>$method->invoke(new LLM\MemoryVerifierReplay(),$case,false));
    check($r['reason']==='sources_changed'&&!Tests\AddressedTransport::$calls,'synthetic provenance cannot bypass withdrawn historical dependency');
    Domain\Privacy::setAccountConsent($state['owner'],true,false);
    // Direct hook must preserve exact bytes, null and action tokens for every mode.
    foreach(['off','observe','shadow','act']as$mode){
        $cfg->setOption('ai_memory_verifier_mode',$mode);verifierSettings();
        $llm=new LLM\LLMManager();$draft="Вчера ты выбрал маяк. [РЕАКЦИЯ: like]\n";
        Tests\AddressedTransport::reset([['seconds'=>0.1,'body'=>verifierBody()]]);
        $actual=Tests\AddressedTransport::run(fn()=>$llm->withMemoryVerification(['path'=>'worker','task'=>'mention','actor_ids'=>[$state['owner']],'question'=>'Помнишь вчера?'],fn()=>$llm->observeMemoryReply($draft)));
        check($actual===$draft,"$mode preserves draft bytes and action token");
        check(count(Tests\AddressedTransport::$calls)===($mode==='shadow'?1:0),"$mode HTTP admission parity");
        $llm->withMemoryVerification(['path'=>'worker','task'=>'mention'],function()use($llm){check($llm->observeMemoryReply(null)===null,'null remains null');});
    }
    $over=verifierBody('uncertain',['prompt_tokens'=>20000,'completion_tokens'=>20000,'total_tokens'=>40000]);
    $r=$run([['seconds'=>0.1,'body'=>$over]]);
    check($r['reason']==='cap_exceeded'&&$r['cost_microrub']===5980000,'known over-cap cost remains settled before wallet is blocked');
    $month=gmdate('Y-m-01');$db->query("DELETE FROM llm_memory_verifier_attempts WHERE month='$month'");$db->query("DELETE FROM llm_memory_verifier_months WHERE month='$month'");
    $wrong=verifierBody();$wrong['model']='wrong/model';$r=$run([['seconds'=>0.1,'body'=>$wrong]]);
    check($r['reason']==='identity_mismatch'&&$r['cost_microrub']===null,'unexpected billed model blocks wallet without guessed cost');
    $r=$run([]);check($r['reason']==='budget_unavailable'&&!Tests\AddressedTransport::$calls,'mismatch prevents next HTTP');
    $db->query("DELETE FROM llm_memory_verifier_attempts WHERE month='$month'");$db->query("DELETE FROM llm_memory_verifier_months WHERE month='$month'");
    $r=$run([['seconds'=>0.1,'body'=>['usage'=>['prompt_tokens'=>100,'completion_tokens'=>20,'total_tokens'=>120]]]]);
    check($r['reason']==='identity_mismatch'&&$r['cost_microrub']===null&&$r['actual_model']==='','usage without choices or identity is unknown and blocks');
    $r=$run([]);check($r['reason']==='budget_unavailable'&&!Tests\AddressedTransport::$calls,'missing identity prevents another HTTP');

    $db->query("DELETE FROM llm_memory_verifier_attempts WHERE month='$month'");$db->query("DELETE FROM llm_memory_verifier_months WHERE month='$month'");
    $mixed=verifierBody();$mixed['error']=[];$mixed['model']='wrong/model';$mixed['provider']='wrong';
    $r=$run([['seconds'=>0.1,'body'=>$mixed]]);
    check($r['reason']==='identity_mismatch'&&$r['result']===null,'error plus choices cannot bypass strict identity');
    $r=$run([]);check($r['reason']==='budget_unavailable'&&!Tests\AddressedTransport::$calls,'mixed envelope mismatch prevents next HTTP');
    $events=$db->query('SELECT * FROM llm_memory_verifier_results')->fetch_all(MYSQLI_ASSOC);
    $encoded=json_encode($events,JSON_UNESCAPED_UNICODE);
    foreach(['QUESTION_SENTINEL','DRAFT_SENTINEL','RAW_RESPONSE_SENTINEL','PRIVATE_PROVIDER_SENTINEL','FixtureAlias','синий','Помнишь','РЕАКЦИЯ']as$s)check(!str_contains($encoded,$s),'audit contains no input/output/exception text');
    check($db->query("SELECT COUNT(*) FROM llm_memory_verifier_results WHERE reason='timeout'")->fetch_row()[0]>0,'fixed skip codes recorded');
}finally{
    foreach($turns as$id)$db->query("DELETE FROM llm_memory_verifier_results WHERE turn_id='$id'");
    $db->query('DELETE FROM llm_memory_verifier_results WHERE turn_id IN (SELECT turn_id FROM llm_memory_verification_events WHERE id>'.$eventBase.')');
    $db->query('DELETE FROM llm_memory_verification_events WHERE id>'.$eventBase);
    $db->query('DELETE FROM llm_memory_verifier_attempts WHERE usage_id>'.$state['llm_usage']);
    foreach(array_keys($months)as$month){$db->query("DELETE FROM llm_memory_verifier_attempts WHERE month='$month'");$db->query("DELETE FROM llm_memory_verifier_months WHERE month='$month'");}
    $db->query('DELETE FROM chat_reactions WHERE message_id>'.$state['chat_messages']);addressedCleanup($state);
}
it_done();
