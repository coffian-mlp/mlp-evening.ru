<?php
require_once __DIR__.'/integration_helpers.php';$probe=it_require_db();$probe->close();
require_once __DIR__.'/helpers/memory_verifier_fixture.php';
$db=Infra\Database::getInstance()->getConnection();$cfg=Infra\ConfigManager::getInstance();
$options=$db->query('SELECT key_name,value FROM site_options')->fetch_all(MYSQLI_ASSOC);
$usage=(int)$db->query('SELECT COALESCE(MAX(id),0) FROM llm_usage')->fetch_row()[0];
$events=(int)$db->query('SELECT COALESCE(MAX(id),0) FROM llm_memory_verification_events')->fetch_row()[0];
$marker=dirname(__DIR__).'/docs/tests/MLP-482/replay-final-synthetic.used';$month=gmdate('Y-m-01');
if(!is_dir(dirname($marker)))mkdir(dirname($marker),0700,true);
if(is_file($marker))unlink($marker);
$devMarker=dirname($marker).'/replay-development-synthetic.completed';if(is_file($devMarker))unlink($devMarker);
try{
    verifierSettings();$replay=new LLM\MemoryVerifierReplay();$dir=__DIR__.'/fixtures/memory_dataset';
    $manifest=json_decode(file_get_contents($dir.'/manifest.json'),true);$seal=new ReflectionMethod(LLM\MemoryVerifierReplay::class,'holdoutSeal');$originalSeal=$seal->invoke(null,$manifest);
    $manifest['privacy_checked_at']='2090-01-01T00:00:00Z';
    check($originalSeal===$seal->invoke(null,$manifest),'holdout seal independent of refreshable privacy preflight and model profile');
    $dry=$replay->run($dir,'development',false,false,true);check($dry['n']===30&&$dry['attempts']===0,'dev dry run never executes holdout or HTTP');
    $rejected=false;try{$replay->run($dir,'holdout',false,true,true);}catch(Throwable $e){$rejected=true;}check($rejected,'holdout dry-run prohibited before labels decode');
    $rejected=false;try{$replay->run($dir,'holdout',true,true,true);}catch(Throwable $e){$rejected=true;}check($rejected,'development completion required before holdout');
    $result=$replay->run($dir,'development',true,false,true);
    check($result['attempts']===30&&$result['metrics']['synthetic_mutation']['valid']===30,'dev synthetic fixtures use same ledger and validator');
    $hold=$replay->run($dir,'holdout',true,true,true);check($hold['attempts']===30,'single final holdout run');
    $failed=false;try{$replay->run($dir,'holdout',true,true,true);}catch(Throwable $e){$failed=true;}check($failed,'holdout cannot be repeated');
    $again=$replay->run($dir,'development',true,false,true);check($again['attempts']===0&&isset($again['reasons']['pilot_limit']),'pilot capped at 60 actual attempts');
    $out=json_encode($result);foreach(['SYNTHETIC question','SYNTHETIC assertion','SYNTHETIC evidence','00000000000000000000000000000001']as$s)check(!str_contains($out,$s),'aggregates only no texts or case IDs');
    $command=[PHP_BINARY,dirname(__DIR__).'/scripts/memory_verifier_replay.php','--dataset='.$dir,'--part=development','--synthetic'];
    $pipes=[];$p=proc_open($command,[1=>['pipe','w'],2=>['pipe','w']],$pipes);$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);foreach($pipes as$pipe)fclose($pipe);$code=proc_close($p);
    check($code===0&&$stderr===''&&json_decode($stdout,true)['n']===30,'CLI wrapper prints numeric JSON only');
    $start=microtime(true);$timedOut=false;
    try{LLM\RequestDeadline::within($start+2,function(){$db=new LLM\MemoryVerifierDatabase();$result=$db->run('SELECT SLEEP(?) AS interrupted',[3]);if((int)($result[0]['interrupted']??0)===1)throw new RuntimeException('interrupted');});}catch(Throwable $e){$timedOut=true;}
    check($timedOut&&microtime(true)-$start<2,'bounded SQL fault wall-clock under external deadline');
}finally{
    $db->query('DELETE FROM llm_memory_verifier_results WHERE turn_id IN (SELECT turn_id FROM llm_memory_verification_events WHERE id>'.$events.')');$db->query('DELETE FROM llm_memory_verification_events WHERE id>'.$events);
    $db->query("DELETE FROM llm_memory_verifier_attempts WHERE month='$month'");$db->query("DELETE FROM llm_memory_verifier_months WHERE month='$month'");$db->query('DELETE FROM llm_usage WHERE id>'.$usage);
    $old=array_column($options,'value','key_name');foreach($db->query("SELECT key_name FROM site_options WHERE key_name LIKE 'ai_memory_verifier_%'")->fetch_all(MYSQLI_ASSOC)as$r){if(isset($old[$r['key_name']]))$cfg->setOption($r['key_name'],$old[$r['key_name']]);else{$q=$db->prepare('DELETE FROM site_options WHERE key_name=?');$q->bind_param('s',$r['key_name']);$q->execute();}}$cfg->flushCache();
    if(is_file($marker))unlink($marker);if(is_file($devMarker))unlink($devMarker);
}
it_done();
