<?php
require __DIR__.'/integration_helpers.php';$probe=it_require_db();$probe->close();require __DIR__.'/helpers/memory_verifier_fixture.php';
$db=Infra\Database::getInstance()->getConnection();$month=gmdate('Y-m-01');$base=(int)$db->query('SELECT COALESCE(MAX(id),0) FROM llm_usage')->fetch_row()[0];
$originalProfile=Infra\ConfigManager::getInstance()->getOption('ai_memory_verifier_profile','');
$initial=array_column($db->query('SELECT turn_id FROM llm_memory_verifier_results')->fetch_all(MYSQLI_ASSOC),'turn_id');
$bounded=new LLM\MemoryVerifierDatabase();$ledger=new LLM\MemoryVerifierLedger($bounded);$batch=new LLM\MemoryVerifierFinalPilot($bounded);
$old=verifierProfile();$a=verifierProfile(['model'=>'google/gemini-3.5-flash-lite','endpoint'=>'google-ai-studio','response_model'=>'gemini-3.5-flash-lite','response_provider'=>'Google AI Studio','input_rate'=>33,'output_rate'=>268,'output_cap'=>1024,'prompt_revision'=>'memory-check-v3','response_format'=>'json_schema','structured_confirmed'=>true]);
$b=verifierProfile(array_replace($a->value,['model'=>'openai/gpt-4.1-mini','endpoint'=>'openai','response_model'=>'openai/gpt-4.1-mini','response_provider'=>'OpenAI','input_rate'=>43,'output_rate'=>172]));$seal=str_repeat('c',64);
try{
 $seed=bin2hex(random_bytes(16));check($ledger->reserve($seed,'pilot',$old)==='reserved','legacy wallet seed');$ledger->start($seed);$ledger->settle($seed,['status'=>'timeout','input_tokens'=>null,'output_tokens'=>null,'total_tokens'=>null,'duration_ms'=>1]);
 $otherMonth='2042-12-01';
 $bounded->run('INSERT INTO llm_memory_verifier_months(month,limit_microrub,profile_hash,settled_microrub,reserved_microrub) VALUES(?,500000000,?,24000000,708199)',[$otherMonth,$old->hash]);
 $held=bin2hex(random_bytes(16));$bounded->run("INSERT INTO llm_memory_verifier_attempts(attempt_id,month,purpose,model,endpoint,price_revision,profile_hash,input_rate,output_rate,output_cap,reservation_microrub,state) VALUES(?,?,'dev_v3','control','control','test',?,33,268,1024,708199,'reserved')",[$held,$otherMonth,$a->hash]);
 check($ledger->reserve(bin2hex(random_bytes(16)),'probe_v3',$b,$otherMonth)==='budget_exhausted','explicit other UTC month includes its own pending charge');
 $bounded->run('UPDATE llm_memory_verifier_months SET settled_microrub=24900000 WHERE month=?',[$otherMonth]);check($ledger->start($held,$a)===null,'start checks the receipt month after UTC rollover');$ledger->cancel($held);
 $bounded->run('UPDATE llm_memory_verifier_months SET settled_microrub=0 WHERE month=?',[$otherMonth]);$unknownProbe=bin2hex(random_bytes(16));check($ledger->reserve($unknownProbe,'probe_v3',$b,$otherMonth)==='reserved'&&$ledger->start($unknownProbe,$b)>0,'single future-month probe admission');$ledger->settle($unknownProbe,['status'=>'timeout','input_tokens'=>null,'output_tokens'=>null,'total_tokens'=>null,'duration_ms'=>1]);check($ledger->reserve(bin2hex(random_bytes(16)),'probe_v3',$b,$otherMonth)==='pilot_limit','unknown paid probe is never retried');
 $bounded->run('DELETE FROM llm_memory_verifier_attempts WHERE month=?',[$otherMonth]);$bounded->run('DELETE FROM llm_memory_verifier_months WHERE month=?',[$otherMonth]);
 check(!$batch->approve([$a,$b],$seal),'no approval before observed identity proof');
 Infra\ConfigManager::getInstance()->setOption('ai_memory_verifier_profile',json_encode($b->value));
 $calls=0;$provider=new LLM\MemoryVerifierProvider($b,'',static function()use(&$calls){$calls++;$body=verifierBody('uncertain',['prompt_tokens'=>100,'completion_tokens'=>500,'total_tokens'=>600]);$body['model']='gpt-4.1-mini';$body['provider']='OpenAI';return ['body'=>$body,'code'=>200,'error'=>false,'reason'=>'ok'];});
 $out=LLM\MemoryVerifierProbe::run($provider,$bounded);check($out['reason']==='ok'&&$out['identity_status']==='matched'&&$out['financial_state']==='settled','public synthetic probe accepts only authorized vendor-prefix variation and larger output');
 check((int)$db->query("SELECT output_cap FROM llm_memory_verifier_attempts WHERE purpose='probe_v3'")->fetch_row()[0]===1024,'immutable receipt cap frozen');
 check($batch->recordProbe($b,$out)&&!$batch->recordProbe($b,$out),'durable identity proof once');
 $again=LLM\MemoryVerifierProbe::run($provider,$bounded);check($again['reason']==='pilot_limit'&&$calls===1,'one paid probe even across repeated invocation');
 check(!$batch->approve([$a,$b],$seal),'catalog expectation cannot override observed wire identity');
 $b=verifierProfile(array_replace($b->value,['response_model'=>'gpt-4.1-mini']));
 check($batch->approve([$a,$b],$seal)&&!$batch->approve([$a,$b],$seal),'approved exact observed pair and immutable batch');
 $wallet=$db->query("SELECT * FROM llm_memory_verifier_months WHERE month='$month'")->fetch_assoc();check($wallet['profile_hash']===$old->hash&&(int)$wallet['reserved_microrub']===500000,'legacy wallet anchor and unknown reserve preserved');
 check(!LLM\MemoryVerifierIdentity::inspect($b,['model'=>'openai/gpt-4.1-mini','provider'=>'OpenAI'])['matched'],'development forbids the unselected probe alias');
 check(!$batch->begin($a,'development',str_repeat('d',64))&&$batch->begin($a,'development',$seal)&&$batch->begin($b,'development',$seal),'new stages bound to immutable dataset');
 $before=(int)$db->query('SELECT COUNT(*) FROM llm_usage')->fetch_row()[0];
 $db->query("UPDATE llm_memory_verifier_months SET settled_microrub=24900000 WHERE month='$month'");
 check($ledger->reserve(bin2hex(random_bytes(16)),'dev_v3',$a)==='budget_exhausted'&&(int)$db->query('SELECT COUNT(*) FROM llm_usage')->fetch_row()[0]===$before,'25 RUB bound includes candidate before receipt or HTTP');
 $db->query("UPDATE llm_memory_verifier_months SET settled_microrub=24000000 WHERE month='$month'");
 $pending=bin2hex(random_bytes(16));check($ledger->reserve($pending,'dev_v3',$a)==='reserved','first near-limit reservation');
 check($ledger->reserve(bin2hex(random_bytes(16)),'dev_v3',$b)==='budget_exhausted','pending maximum charge counts in concurrent admission');$ledger->cancel($pending);
 $db->query("UPDATE llm_memory_verifier_months SET settled_microrub=90300 WHERE month='$month'");
 foreach([$a,$b]as$p){for($i=0;$i<17;$i++){
  $id=bin2hex(random_bytes(16));check($ledger->reserve($id,'dev_v3',$p)==='reserved','v3 shared-wallet admission');check($ledger->start($id,$p)>0,'preHTTP durable receipt');
  $settled=$ledger->settle($id,['status'=>'ok','input_tokens'=>100,'output_tokens'=>500,'total_tokens'=>600,'duration_ms'=>1]);check($settled['state']==='settled','output above256 settles within frozen1024 cap');
  $meta=json_encode(['schema_revision'=>LLM\MemoryVerificationResult::VERSION,'prompt_revision'=>LLM\MemoryVerificationInput::PROMPT_V3,'total_ms'=>1,'identity_status'=>'matched','verdict'=>'uncertain']);$turn=bin2hex(random_bytes(16));$q=$db->prepare("INSERT INTO llm_memory_verifier_results(turn_id,attempt_id,reason,metadata) VALUES(?,?,'ok',?)");$q->bind_param('sss',$turn,$id,$meta);$q->execute();
 }check($ledger->reserve(bin2hex(random_bytes(16)),'dev_v3',$p)==='pilot_limit','new17-slot quota cannot reset old or current stages');}
 check($batch->choose($b)&&!$batch->choose($a),'winner once after both full profiles');
 $legacyHold=bin2hex(random_bytes(16));$bounded->run("INSERT INTO llm_memory_verifier_attempts(attempt_id,month,purpose,model,endpoint,price_revision,profile_hash,input_rate,output_rate,reservation_microrub,state,cost_microrub) VALUES(?,?,'v2_hold','control','control','test',?,0,0,0,'settled',0)",[$legacyHold,$month,str_repeat('0',64)]);$bounded->run("INSERT INTO llm_memory_verifier_results(turn_id,attempt_id,reason,metadata) VALUES(?,?,'pilot_stage',?)",[$legacyHold,$legacyHold,json_encode(['dataset_seal'=>$seal])]);
 check(!$batch->begin($b,'holdout',$seal),'legacy v2 holdout consumption blocks v3 before decode');$bounded->run('DELETE FROM llm_memory_verifier_results WHERE turn_id=?',[$legacyHold]);$bounded->run('DELETE FROM llm_memory_verifier_attempts WHERE attempt_id=?',[$legacyHold]);
 check((new ReflectionMethod($batch,'id'))->invoke(null,'holdout',$seal)===(new ReflectionMethod(LLM\MemoryVerifierPilotBatch::class,'id'))->invoke(null,'holdout',$seal),'v2 and v3 share the exact global holdout control ID');
 check($batch->begin($b,'holdout',$seal)&&!$batch->begin($b,'holdout',$seal),'durable global holdout once');
 $over=bin2hex(random_bytes(16));check($ledger->reserve($over,'hold_v3',$b)==='reserved'&&$ledger->start($over,$b)>0,'winner holdout admission');
 check($ledger->settle($over,['status'=>'ok','input_tokens'=>100,'output_tokens'=>1025,'total_tokens'=>1125,'duration_ms'=>1])['state']==='cap_exceeded','frozen cap breach still hard blocks');
 check($ledger->reserve(bin2hex(random_bytes(16)),'hold_v3',$b)==='budget_unavailable','hard circuit preserved');
 $db->query("UPDATE llm_memory_verifier_attempts SET updated_at='2000-01-01' WHERE purpose IN ('v3_gate','v3_stage','v3_final','v3_hold','v3_probe','probe_v3')");$db->query("UPDATE llm_memory_verifier_results SET created_at='2000-01-01' WHERE reason IN ('pilot_approval','pilot_stage','pilot_winner','pilot_identity')");(new Domain\MemoryVerificationStore())->purge();
 check((int)$db->query("SELECT COUNT(*) FROM llm_memory_verifier_attempts WHERE purpose='v3_hold'")->fetch_row()[0]===1&&(int)$db->query("SELECT COUNT(*) FROM llm_memory_verifier_attempts WHERE purpose='probe_v3'")->fetch_row()[0]===1,'holdout and paid probe counters retained');
 check((int)$db->query("SELECT COUNT(*) FROM llm_memory_verifier_results WHERE reason='pilot_identity'")->fetch_row()[0]===1,'exact observed proof retained');
}finally{
 foreach($db->query('SELECT turn_id FROM llm_memory_verifier_results')->fetch_all(MYSQLI_ASSOC)as$r)if(!in_array($r['turn_id'],$initial,true)){$bounded->run('DELETE FROM llm_memory_verifier_results WHERE turn_id=?',[$r['turn_id']]);$bounded->run('DELETE FROM llm_memory_verification_events WHERE turn_id=?',[$r['turn_id']]);}
 $db->query("DELETE FROM llm_memory_verifier_attempts WHERE month='$month'");$db->query("DELETE FROM llm_memory_verifier_months WHERE month='$month'");$db->query('DELETE FROM llm_usage WHERE id>'.$base);Infra\ConfigManager::getInstance()->setOption('ai_memory_verifier_profile',$originalProfile);$bounded->close();
}
it_done();
