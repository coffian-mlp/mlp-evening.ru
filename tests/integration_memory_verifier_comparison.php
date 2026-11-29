<?php
require __DIR__.'/integration_helpers.php';$probe=it_require_db();$probe->close();require __DIR__.'/helpers/memory_verifier_fixture.php';
if(!class_exists(LLM\MemoryVerifierPilotBatch::class)){echo "FAIL missing comparison ledger\n";exit(1);}
$db=Infra\Database::getInstance()->getConnection();$month=gmdate('Y-m-01');$base=(int)$db->query('SELECT COALESCE(MAX(id),0) FROM llm_usage')->fetch_row()[0];
$a=verifierProfile(['model'=>'google/gemini-3.5-flash-lite','endpoint'=>'google-ai-studio','response_model'=>'gemini-3.5-flash-lite','response_provider'=>'Google AI Studio','response_format'=>'json_schema','structured_confirmed'=>true]);
$b=verifierProfile(array_replace($a->value,['model'=>'google/gemini-3.5-flash','response_model'=>'gemini-3.5-flash','input_rate'=>161,'output_rate'=>963]));
$bounded=new LLM\MemoryVerifierDatabase();$ledger=new LLM\MemoryVerifierLedger($bounded);$batch=new LLM\MemoryVerifierPilotBatch($bounded);$ids=[];
try{
 $seed=bin2hex(random_bytes(16));$ledger->reserve($seed,'pilot',$a);$ledger->start($seed);$ledger->settle($seed,['status'=>'timeout','input_tokens'=>null,'output_tokens'=>null,'total_tokens'=>null,'duration_ms'=>1]);
 $seal=str_repeat('a',64);check($batch->approve([$a,$b],$seal),'explicit two-profile approval');check(!$batch->approve([$a,$b],$seal),'approval never resets existing batch');
 check($b->reservation===2035072&&$a->reservation===500000,'per-profile worst case plus30percent retained');
 check($batch->begin($a,'development',$seal)&&!$batch->begin($a,'development',$seal),'development stage once');
 check($ledger->reserve(bin2hex(random_bytes(16)),'dev_v2',verifierProfile(array_replace($a->value,['monthly_limit_microrub'=>10000000])))==='price_unknown','changed approved limit denied');
 check(!$batch->begin($b,'development',str_repeat('b',64)),'dataset seal fixed');check($batch->begin($b,'development',$seal),'second exact profile stage');
 check(!$batch->choose($b),'no winner before17+17 receipts');
 foreach([$a,$b]as$p){for($i=0;$i<17;$i++){
  $id=bin2hex(random_bytes(16));check($ledger->reserve($id,'dev_v2',$p)==='reserved','shared wallet approved admission');$usage=$ledger->start($id,$p);check($usage>0,'preHTTP receipt');
  $ledger->settle($id,['status'=>'ok','input_tokens'=>100,'output_tokens'=>20,'total_tokens'=>120,'duration_ms'=>1]);
  $meta=json_encode(['schema_revision'=>LLM\MemoryVerificationResult::VERSION,'total_ms'=>1,'identity_status'=>'matched','verdict'=>'uncertain']);$turn=bin2hex(random_bytes(16));$q=$db->prepare("INSERT INTO llm_memory_verifier_results(turn_id,attempt_id,reason,metadata) VALUES(?,?,'ok',?)");$q->bind_param('sss',$turn,$id,$meta);$q->execute();$ids[]=$turn;
 }check($ledger->reserve(bin2hex(random_bytes(16)),'dev_v2',$p)==='pilot_limit','17 development quota');}
 $m=$db->query("SELECT * FROM llm_memory_verifier_months WHERE month='$month'")->fetch_assoc();check((int)$m['reserved_microrub']===500000,'legacy unknown reserve never released');
 $db->query("UPDATE llm_memory_verifier_months SET blocked=1 WHERE month='$month'");
 check(!$batch->choose($b)&&!$batch->begin($b,'holdout',$seal),'hard block closes holdout before decoding');
 $db->query("UPDATE llm_memory_verifier_months SET blocked=0 WHERE month='$month'");
 $db->query("UPDATE llm_memory_verifier_results SET reason='identity_mismatch' WHERE attempt_id IN (SELECT attempt_id FROM llm_memory_verifier_attempts WHERE month='$month' AND purpose='dev_v2' AND profile_hash='".$a->hash."')");
 check(!$batch->choose($b),'loser hard failure cannot expose holdout even if wallet flag tampered');
 $db->query("UPDATE llm_memory_verifier_results SET reason='ok' WHERE attempt_id IN (SELECT attempt_id FROM llm_memory_verifier_attempts WHERE month='$month' AND purpose='dev_v2' AND profile_hash='".$a->hash."')");
 check($batch->choose($b)&&!$batch->choose($a),'one immutable holdout winner');
 check($ledger->reserve(bin2hex(random_bytes(16)),'hold_v2',$a)==='pilot_limit','other model cannot consume holdout');
 check($batch->begin($b,'holdout',$seal)&&!$batch->begin($b,'holdout',$seal),'holdout stage consumed once across profiles');
 $hold=bin2hex(random_bytes(16));check($ledger->reserve($hold,'hold_v2',$b)==='reserved','winner reserves at its higher bound');$ledger->cancel($hold);
 $db->query("UPDATE llm_memory_verifier_months SET blocked=1 WHERE month='$month'");check($ledger->reserve(bin2hex(random_bytes(16)),'hold_v2',$b)==='budget_unavailable','hard circuit not bypassed by approval');
 $db->query("UPDATE llm_memory_verifier_attempts SET updated_at='2000-01-01' WHERE purpose IN ('v2_gate','v2_stage','v2_final','v2_hold')");
 $db->query("UPDATE llm_memory_verifier_results SET created_at='2000-01-01' WHERE reason IN ('pilot_approval','pilot_stage','pilot_winner')");
 (new Domain\MemoryVerificationStore())->purge();
 check((int)$db->query("SELECT COUNT(*) FROM llm_memory_verifier_attempts WHERE purpose='v2_hold'")->fetch_row()[0]===1,'aged holdout once receipt retained');
 $db->query("DELETE FROM llm_memory_verifier_results WHERE reason='pilot_approval'");
 check(!$batch->approve([$a,$b],$seal)&&$batch->approval($month)===null,'lost approval fails closed without resetting quotas');

}finally{
 $db->query("DELETE FROM llm_memory_verifier_results WHERE attempt_id IN (SELECT attempt_id FROM llm_memory_verifier_attempts WHERE month='$month')");
 $db->query("DELETE FROM llm_memory_verifier_attempts WHERE month='$month'");$db->query("DELETE FROM llm_memory_verifier_months WHERE month='$month'");$db->query('DELETE FROM llm_usage WHERE id>'.$base);
}
it_done();
