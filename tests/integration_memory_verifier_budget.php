<?php
require_once __DIR__.'/integration_helpers.php';
$probe=it_require_db();$probe->close();
require_once __DIR__.'/helpers/memory_verifier_fixture.php';
if(!class_exists(LLM\MemoryVerifierLedger::class)){echo "FAIL missing budget ledger\n";exit(1);}
$db=Infra\Database::getInstance()->getConnection();$month='2091-01-01';$usage=(int)$db->query('SELECT COALESCE(MAX(id),0) FROM llm_usage')->fetch_row()[0];
$clear=static function()use($db,$month){$db->query("DELETE FROM llm_memory_verifier_attempts WHERE month='$month'");$db->query("DELETE FROM llm_memory_verifier_months WHERE month='$month'");};
$open=static fn()=>new LLM\MemoryVerifierLedger(new LLM\MemoryVerifierDatabase());
$id=static fn()=>bin2hex(random_bytes(16));
try{
 $clear();$ledger=$open();$p=verifierProfile(['monthly_limit_microrub'=>1000000]);$a=$id();$b=$id();
 check($ledger->reserve($a,'pilot',$p,$month)==='reserved','first reservation');
 $snapshot=$db->query("SELECT * FROM llm_memory_verifier_attempts WHERE month='$month'")->fetch_all(MYSQLI_ASSOC);
 $sql=file_get_contents(dirname(__DIR__).'/migrations/2026_11_29_memory_verifier_budget.sql');
 for($i=0;$i<2;$i++){$db->multi_query($sql);do{if($result=$db->store_result())$result->free();}while($db->more_results()&&$db->next_result());}
 check($snapshot===$db->query("SELECT * FROM llm_memory_verifier_attempts WHERE month='$month'")->fetch_all(MYSQLI_ASSOC),'additive migration repeated preserves attempts');
 check($ledger->reserve($a,'pilot',$p,$month)==='duplicate_attempt','duplicate reserve fails closed');
 check($ledger->reserve($b,'shadow',$p,$month)==='reserved','shared pilot/shadow wallet');
 check($ledger->reserve($id(),'shadow',$p,$month)==='budget_exhausted','exhausted before HTTP');
 $receipt=$ledger->start($a);check($receipt>0&&$ledger->start($a)===null,'one receipt and one HTTP admission');
 check(!$ledger->cancel($a),'started reserve cannot be returned');
 $m=LLM\UsageMeter::measurement('routerai','synthetic/verifier',verifierBody(),200,false,10,'memory_reply_verify');
 $s=$ledger->settle($a,$m);check($s['state']==='settled'&&$s['cost_microrub']===8540,'integer tariff settlement');
 $ledger->settle($a,$m);$row=$db->query("SELECT * FROM llm_memory_verifier_months WHERE month='$month'")->fetch_assoc();
 check((int)$row['settled_microrub']===8540&&(int)$row['reserved_microrub']===500000,'settlement idempotent');
 check($ledger->cancel($b),'proof of no HTTP releases reserve');check(!$ledger->cancel($b),'cancel idempotent');
 $unknown=$id();$ledger->reserve($unknown,'shadow',$p,$month);$ledger->start($unknown);
 $s=$ledger->settle($unknown,LLM\UsageMeter::measurement('routerai','synthetic/verifier',[],0,true,10,'memory_reply_verify'));
 check($s['state']==='unknown'&&!$ledger->cancel($unknown),'unknown retains reserve forever');
 $ledger->settle($unknown,$m);check($db->query("SELECT state FROM llm_memory_verifier_attempts WHERE attempt_id='$unknown'")->fetch_row()[0]==='unknown','terminal unknown not silently reconciled');
 check($open()->reserve($id(),'pilot',verifierProfile(['price_revision'=>'changed','monthly_limit_microrub'=>1000000]),$month)==='price_unknown','price revision change fails closed');
 $clear();$waiting=$id();$ledger->reserve($waiting,'shadow',$p,$month);$over=$id();$ledger->reserve($over,'shadow',$p,$month);$ledger->start($over);
 $overUsage=LLM\UsageMeter::measurement('routerai','synthetic/verifier',verifierBody('uncertain',['prompt_tokens'=>20000,'completion_tokens'=>20000]),200,false,10,'memory_reply_verify');
 check($ledger->settle($over,$overUsage)['state']==='cap_exceeded','over-reserve saved and circuit opened');
 check($ledger->reserve($id(),'shadow',$p,$month)==='budget_unavailable','overspend blocks future attempts');
 check($ledger->start($waiting,$p)===null,'already reserved attempt forbidden after another attempt blocks month');
 $clear();$limitAttempt=$id();$ledger->reserve($limitAttempt,'shadow',$p,$month);
 check($ledger->start($limitAttempt,verifierProfile(['monthly_limit_microrub'=>0]))===null,'fresh reduced limit forbids HTTP');
 $clear();$huge=$id();$ledger->reserve($huge,'shadow',$p,$month);$ledger->start($huge);
 $hugeUsage=LLM\UsageMeter::measurement('routerai','synthetic/verifier',verifierBody('uncertain',['prompt_tokens'=>999999999999]),200,false,10,'memory_reply_verify');
 check($ledger->settle($huge,$hugeUsage)['state']==='cap_exceeded','partial huge usage opens circuit with unknown cost');
 check($ledger->reserve($id(),'shadow',$p,$month)==='budget_unavailable','huge usage stops new HTTP');
 $db->query("UPDATE llm_usage SET created_at='2000-01-01' WHERE id IN (SELECT usage_id FROM llm_memory_verifier_attempts WHERE month='$month')");
 $db->query("UPDATE llm_memory_verifier_attempts SET created_at='2000-01-01',updated_at='2000-01-01' WHERE month='$month'");
 (new Domain\LlmUsage())->purgeExpired();(new Domain\MemoryVerificationStore())->purge();
 check((int)$db->query("SELECT COUNT(*) FROM llm_usage WHERE id IN (SELECT usage_id FROM llm_memory_verifier_attempts WHERE month='$month')")->fetch_row()[0]===1,'unknown receipt survives TTL');
 // Explicit repeat preserves the unknown legacy reservation; new identity failures remain terminal.
 $clear();$legacy=$id();$ledger->reserve($legacy,'pilot',$p,$month);$ledger->start($legacy);$ledger->settle($legacy,$m,true);
 $turn=$id();$meta=['model'=>$p->value['model'],'endpoint'=>$p->value['endpoint']];
 $insert=$db->prepare("INSERT INTO llm_memory_verifier_results(turn_id,attempt_id,reason,metadata) VALUES(?,?,'cap_exceeded',?)");
 $json=json_encode($meta);$insert->bind_param('sss',$turn,$legacy,$json);$insert->execute();$insert->close();
 try{
   $before=$db->query("SELECT settled_microrub,reserved_microrub FROM llm_memory_verifier_months WHERE month='$month'")->fetch_assoc();
   $db->query("UPDATE llm_memory_verifier_results SET metadata=JSON_SET(metadata,'$.identity_revision','routerai-identity-v2') WHERE turn_id='$turn'");
   check(!$ledger->resumeLegacyIdentityPilot($legacy,$p),'new identity failure cannot be resumed as legacy');
   $db->query("UPDATE llm_memory_verifier_results SET metadata=JSON_REMOVE(metadata,'$.identity_revision') WHERE turn_id='$turn'");
   check($ledger->resumeLegacyIdentityPilot($legacy,$p),'explicit single legacy retry accepted');
   check(!$ledger->resumeLegacyIdentityPilot($legacy,$p),'legacy retry is one shot');
   check($before===$db->query("SELECT settled_microrub,reserved_microrub FROM llm_memory_verifier_months WHERE month='$month'")->fetch_assoc(),'legacy restart does not release any money');
   $row=$db->query("SELECT state,cost_microrub FROM llm_memory_verifier_attempts WHERE attempt_id='$legacy'")->fetch_assoc();
   check($row['state']==='unknown'&&$row['cost_microrub']===null,'legacy charge remains unknown');
   check($ledger->reserve($id(),'pilot',$p,$month)==='reserved','authorized retry still reserves additional budget normally');
 }finally{$db->query("DELETE FROM llm_memory_verifier_results WHERE turn_id='$turn'");}
 $clear();$lock=it_db();$lock->query("SELECT GET_LOCK(CONCAT('mv:',SHA1(DATABASE())),0)");$t=microtime(true);
 check($open()->reserve($id(),'shadow',verifierProfile(),$month)==='budget_unavailable'&&microtime(true)-$t<0.5,'busy ledger nonblocking');
 $lock->close();
 // Real 500 RUB boundary: 499 RUB already settled, at most two 0.50 RUB admissions.
 $hash=$p->hash;$seed=$db->prepare('INSERT INTO llm_memory_verifier_months(month,limit_microrub,settled_microrub,profile_hash) VALUES(?,500000000,499000000,?)');$seed->bind_param('ss',$month,$hash);$seed->execute();$seed->close();
 $workers=[];
 for($i=0;$i<10;$i++){
   $cmd=[PHP_BINARY,__DIR__.'/helpers/memory_verifier_racer.php',$month];
   $pipes=[];$process=proc_open($cmd,[1=>['pipe','w'],2=>['pipe','w']],$pipes);$workers[]=[$process,$pipes];
 }
 $reserved=0;foreach($workers as[$process,$pipes]){$text=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);check($exit===0&&$err==='','race worker exited cleanly');$reserved+=trim($text)==='reserved';}
 $row=$db->query("SELECT * FROM llm_memory_verifier_months WHERE month='$month'")->fetch_assoc();
 check($reserved>=1&&$reserved<=2&&(int)$row['reserved_microrub']===$reserved*500000&&(int)$row['settled_microrub']+(int)$row['reserved_microrub']<=500000000,'parallel processes never cross 500 RUB');
 $clear();$crash=$id();check($open()->reserve($crash,'shadow',$p,$month)==='reserved','crash reserve persisted');
 unset($ledger);$ledger=$open();check($ledger->reserve($crash,'shadow',$p,$month)==='duplicate_attempt','process restart does not reset reserve');
 $db->query("UPDATE llm_memory_verifier_attempts SET created_at='2000-01-01',updated_at='2000-01-01' WHERE attempt_id='$crash'");
 check((int)$db->query("SELECT reserved_microrub FROM llm_memory_verifier_months WHERE month='$month'")->fetch_row()[0]===500000,'age never returns unknown cost');
 // A second UTC month has its own wallet; old held funds remain in their original month.
 check($ledger->reserve($id(),'shadow',$p,'2091-02-01')==='reserved','new UTC month');
 $db->query("RENAME TABLE llm_usage TO llm_usage_it482");
 try{check($ledger->start($crash)===null,'unavailable receipt forbids HTTP');}finally{$db->query('RENAME TABLE llm_usage_it482 TO llm_usage');}
 check(LLM\MemoryVerifierProfile::fromJson(verifierProfileJson(['currency'=>'USD']))===null,'wrong currency rejected');
 check(LLM\MemoryVerifierProfile::fromJson(verifierProfileJson(['cap_confirmed'=>false]))===null,'unconfirmed cap rejected');
 check(LLM\MemoryVerifierProfile::fromJson(verifierProfileJson(['input_rate'=>1000000]))===null,'unaffordable reservation rejected');
}finally{
 $clear();$db->query("DELETE FROM llm_memory_verifier_attempts WHERE month='2091-02-01'");$db->query("DELETE FROM llm_memory_verifier_months WHERE month='2091-02-01'");$db->query('DELETE FROM llm_usage WHERE id>'.$usage);
}
it_done();
