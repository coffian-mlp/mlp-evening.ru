<?php
require_once __DIR__.'/integration_helpers.php';$probe=it_require_db();$probe->close();ob_start();
require_once __DIR__.'/helpers/addressed_reply_transport.php';require_once __DIR__.'/helpers/addressed_reply_fixture.php';require_once __DIR__.'/helpers/memory_verifier_fixture.php';
$db=Infra\Database::getInstance()->getConnection();$cfg=Infra\ConfigManager::getInstance();$state=addressedSetup();
$base=(int)$db->query('SELECT COALESCE(MAX(id),0) FROM llm_memory_verification_events')->fetch_row()[0];$latencies=['off'=>[],'shadow'=>[]];$exact='Вчера ты выбрал синий маяк.';
try{
 verifierSettings();
 for($i=0;$i<10;$i++)foreach(['off','shadow']as$mode){
    $exact='Вчера ты выбрал синий маяк. Синтетический цикл '.($i*2+($mode==='shadow'?1:0)).'.';
    $cfg->setOption('ai_memory_verifier_mode',$mode);$arrival=0;
    $enqueue=static function()use($state,&$arrival){
        $arrival=Tests\AddressedTransport::$now;$second=addressedMessage($state['owner'],'Помнишь вчера второй маяк?');$payload=addressedPayload($state,$second);$payload['message']='Помнишь вчера второй маяк?';(new LLM\JobQueue())->enqueue('mention',$payload,0);
    };
    $source=addressedMessage($state['owner'],'Помнишь, что было вчера?');$payload=addressedPayload($state,$source);$payload['message']='Помнишь, что было вчера?';(new LLM\JobQueue())->enqueue('mention',$payload,0);
    $steps=[['seconds'=>40,'error'=>true],['seconds'=>2,'text'=>$exact]];
    if($mode==='shadow')$steps[]=['seconds'=>0.1,'body'=>verifierBody(),'during'=>$enqueue];
    Tests\AddressedTransport::reset($steps);addressedTick();
    $first=$db->query('SELECT message FROM chat_messages WHERE user_id='.$state['bot'].' AND id>'.$source.' ORDER BY id')->fetch_all(MYSQLI_ASSOC);
    check(count($first)===1&&$first[0]['message']===$exact,'burst preserves first prepared answer');
    if($mode==='off'){Tests\AddressedTransport::$now+=0.05;$enqueue();}
    check($arrival>0,'second reactive arrival is recorded');
    Tests\AddressedTransport::$steps[]=['seconds'=>2,'text'=>$exact.' Второй синтетический ответ.'];
    if($mode==='shadow')Tests\AddressedTransport::$steps[]=['seconds'=>0.1,'body'=>verifierBody()];
    addressedTick();$latencies[$mode][]=Tests\AddressedTransport::$now-$arrival;
    check(count(Tests\AddressedTransport::$calls)===($mode==='shadow'?5:3),'existing singleton worker handles both replies');
    check(!(new LLM\JobQueue())->hasReactiveDue(),'no second reactive job lost');
 }
 foreach($latencies as&$values)sort($values);unset($values);
 $off=$latencies['off'][9];$shadow=$latencies['shadow'][9];$ratio=$shadow/$off-1;
 check($ratio<=0.1,'paired synthetic burst p95 next-job degradation <=10 percent');
 echo json_encode(['pairs'=>10,'baseline_next_job_p95_s'=>round($off,3),'shadow_next_job_p95_s'=>round($shadow,3),'degradation_pct'=>round($ratio*100,2),'synthetic_transport'=>true])."\n";
}finally{
 $db->query('DELETE FROM llm_memory_verifier_results WHERE turn_id IN (SELECT turn_id FROM llm_memory_verification_events WHERE id>'.$base.')');$db->query('DELETE FROM llm_memory_verification_events WHERE id>'.$base);
 $month=gmdate('Y-m-01');$db->query("DELETE FROM llm_memory_verifier_attempts WHERE month='$month'");$db->query("DELETE FROM llm_memory_verifier_months WHERE month='$month'");addressedCleanup($state);
}
it_done();
