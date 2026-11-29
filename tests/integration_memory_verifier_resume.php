<?php
require_once __DIR__.'/integration_helpers.php';$probe=it_require_db();$probe->close();
require_once __DIR__.'/helpers/memory_verifier_fixture.php';
if(!method_exists(LLM\MemoryVerifierLedger::class,'resumeClarifiedIdentityPilot')){echo "FAIL missing explicit identity clarification recovery\n";exit(1);}
$db=Infra\Database::getInstance()->getConnection();$cfg=Infra\ConfigManager::getInstance();$month='2092-01-01';$turns=[];
$oldOption=$cfg->getOption('ai_memory_verifier_profile','');$usage=(int)$db->query('SELECT COALESCE(MAX(id),0) FROM llm_usage')->fetch_row()[0];
$ledger=new LLM\MemoryVerifierLedger(new LLM\MemoryVerifierDatabase());
$p=verifierProfile(['model'=>'google/gemini-3.5-flash-lite','endpoint'=>'google-ai-studio','response_model'=>'Google: Gemini 3.5 Flash Lite','response_provider'=>'Google AI Studio']);
$new=verifierProfile(array_replace($p->value,['response_model'=>'gemini-3.5-flash-lite']));
$add=static function(string $attempt,string $reason,array $meta)use($db,&$turns){$turn=bin2hex(random_bytes(16));$turns[]=$turn;$json=json_encode($meta,JSON_THROW_ON_ERROR);$q=$db->prepare('INSERT INTO llm_memory_verifier_results(turn_id,attempt_id,reason,metadata) VALUES(?,?,?,?)');$q->bind_param('ssss',$turn,$attempt,$reason,$json);$q->execute();};
try{
 $m=LLM\UsageMeter::measurement('routerai','synthetic/verifier',verifierBody(),200,false,10,'memory_reply_verify');
 $first=bin2hex(random_bytes(16));$ledger->reserve($first,'pilot',$p,$month);$ledger->start($first);$ledger->settle($first,$m,true);
 $add($first,'cap_exceeded',['model'=>$p->value['model'],'endpoint'=>$p->value['endpoint']]);
 check($ledger->resumeLegacyIdentityPilot($first,$p),'fixture legacy restart retains earlier unknown hold');
 $target=bin2hex(random_bytes(16));$ledger->reserve($target,'pilot',$p,$month);$ledger->start($target);$ledger->settle($target,$m,true);
 $add($target,'identity_mismatch',['identity_revision'=>LLM\MemoryVerifierIdentity::VERSION,'identity_status'=>'mismatch','model'=>$p->value['model'],'endpoint'=>$p->value['endpoint'],
  'actual_model'=>'gemini-3.5-flash-lite','actual_provider'=>'Google AI Studio','expected_response_model'=>'Google: Gemini 3.5 Flash Lite','expected_response_provider'=>'Google AI Studio','total_ms'=>100]);
 $proof=['http'=>200,'curl_errno'=>0,'finish_reason'=>'stop','input_tokens'=>100,'output_tokens'=>20,'total_tokens'=>120,'reasoning_tokens'=>null,'reasoning_content_present'=>false,'tools_present'=>false];
 $cfg->setOption('ai_memory_verifier_profile',json_encode($p->value));
 check(!$ledger->resumeClarifiedIdentityPilot($target,$new,$proof),'stale uninstalled expectation cannot rearm');
 $cfg->setOption('ai_memory_verifier_profile',json_encode($new->value));
 foreach(['http'=>500,'curl_errno'=>28,'finish_reason'=>'length','input_tokens'=>101,'reasoning_tokens'=>1,'reasoning_content_present'=>true,'tools_present'=>true]as$key=>$value){$bad=$proof;$bad[$key]=$value;check(!$ledger->resumeClarifiedIdentityPilot($target,$new,$bad),'incomplete transport/cap evidence cannot rearm');}
 $bad=$proof;unset($bad['reasoning_tokens']);check(!$ledger->resumeClarifiedIdentityPilot($target,$new,$bad),'missing explicit reasoning evidence denied');
 check(!$ledger->resumeClarifiedIdentityPilot($first,$new,$proof),'legacy failure is not clarified wire evidence');
 $badProfile=verifierProfile(array_replace($new->value,['response_model'=>'google/gemini-3.5-flash-lite']));
 check(!$ledger->resumeClarifiedIdentityPilot($target,$badProfile,$proof),'other model alias cannot rearm');
 $db->query("UPDATE llm_memory_verifier_results SET metadata=JSON_SET(metadata,'$.total_ms',5001) WHERE attempt_id='$target'");
 check(!$ledger->resumeClarifiedIdentityPilot($target,$new,$proof),'past deadline cannot rearm');
 $db->query("UPDATE llm_memory_verifier_results SET metadata=JSON_SET(metadata,'$.total_ms',100) WHERE attempt_id='$target'");
 $db->query("UPDATE llm_memory_verifier_results SET metadata=JSON_SET(metadata,'$.actual_provider','other') WHERE attempt_id='$target'");
 check(!$ledger->resumeClarifiedIdentityPilot($target,$new,$proof),'unconfirmed actual provider cannot rearm');
 $db->query("UPDATE llm_memory_verifier_results SET metadata=JSON_SET(metadata,'$.actual_provider','Google AI Studio') WHERE attempt_id='$target'");
 $lock=it_db();$lock->query("SELECT GET_LOCK(CONCAT('mv:',SHA1(DATABASE())),0)");$start=microtime(true);
 check(!$ledger->resumeClarifiedIdentityPilot($target,$new,$proof)&&microtime(true)-$start<0.5,'busy recovery is fail closed and bounded');$lock->close();
 $extra=bin2hex(random_bytes(16));
 $q=$db->prepare("INSERT INTO llm_memory_verifier_attempts(attempt_id,month,purpose,model,endpoint,price_revision,profile_hash,input_rate,output_rate,reservation_microrub,state) SELECT ?,month,purpose,model,endpoint,price_revision,profile_hash,input_rate,output_rate,reservation_microrub,'reserved' FROM llm_memory_verifier_attempts WHERE attempt_id=?");
 $q->bind_param('ss',$extra,$target);$q->execute();
 check(!$ledger->resumeClarifiedIdentityPilot($target,$new,$proof),'third or inflight attempt forbids snapshot recovery');
 $db->query("DELETE FROM llm_memory_verifier_attempts WHERE attempt_id='$extra'");
 $db->query("UPDATE llm_memory_verifier_months SET reserved_microrub=reserved_microrub+1 WHERE month='$month'");
 check(!$ledger->resumeClarifiedIdentityPilot($target,$new,$proof),'financial snapshot inconsistency denied');
 $db->query("UPDATE llm_memory_verifier_months SET reserved_microrub=reserved_microrub-1 WHERE month='$month'");
 $reduced=verifierProfile(array_replace($new->value,['monthly_limit_microrub'=>0]));$cfg->setOption('ai_memory_verifier_profile',json_encode($reduced->value));
 check(!$ledger->resumeClarifiedIdentityPilot($target,$reduced,$proof),'lowered limit cannot be reopened');
 $cfg->setOption('ai_memory_verifier_profile',json_encode($new->value));
 $before=$db->query("SELECT settled_microrub,reserved_microrub FROM llm_memory_verifier_months WHERE month='$month'")->fetch_assoc();
 check($ledger->resumeClarifiedIdentityPilot($target,$new,$proof),'explicit exact clarified identity restart');
 check(!$ledger->resumeClarifiedIdentityPilot($target,$new,$proof),'one-shot audit prevents repeated reset');
 check($before===$db->query("SELECT settled_microrub,reserved_microrub FROM llm_memory_verifier_months WHERE month='$month'")->fetch_assoc(),'all unknown reservations and settled balance unchanged');
 check((int)$db->query("SELECT COUNT(*) FROM llm_memory_verifier_attempts WHERE month='$month' AND state='unknown' AND cost_microrub IS NULL")->fetch_row()[0]===2,'both receipts remain financially unknown');
 $meta=json_decode($db->query("SELECT metadata FROM llm_memory_verifier_results WHERE attempt_id='$target'")->fetch_row()[0],true);
 check($meta['identity_pilot_resume']['reason']==='identity mismatch: эталон уточнён оркестратором','operator clarification reason recorded');
 check($ledger->reserve(bin2hex(random_bytes(16)),'pilot',$new,$month)==='reserved','next pilot still reserves fresh money normally');
}finally{
 foreach($turns as$turn)$db->query("DELETE FROM llm_memory_verifier_results WHERE turn_id='$turn'");
 $db->query("DELETE FROM llm_memory_verifier_attempts WHERE month='$month'");$db->query("DELETE FROM llm_memory_verifier_months WHERE month='$month'");$db->query('DELETE FROM llm_usage WHERE id>'.$usage);
 $cfg->setOption('ai_memory_verifier_profile',$oldOption);$cfg->flushCache();
}
it_done();
