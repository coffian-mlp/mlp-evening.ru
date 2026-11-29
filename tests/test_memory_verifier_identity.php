<?php
require_once __DIR__.'/../autoload.php';require_once __DIR__.'/helpers/memory_verifier_fixture.php';
if(!class_exists(LLM\MemoryVerifierIdentity::class)){echo "FAIL missing identity contract\n";exit(1);}
$fail=0;$n=0;function identityCheck(bool $ok,string $why):void{global $fail,$n;$n++;if(!$ok){$fail++;echo "FAIL $why\n";}}
$p=verifierProfile(['response_model'=>'Synthetic Verifier','response_provider'=>'Synthetic Provider']);
$body=['model'=>'Synthetic Verifier','provider'=>'Synthetic Provider'];
$r=LLM\MemoryVerifierIdentity::inspect($p,$body);identityCheck($r['matched']&&$r['actual_model']==='Synthetic Verifier'&&$r['actual_provider']==='Synthetic Provider','exact metadata display identity');
foreach([['model'=>'other/model','provider'=>'Synthetic Provider'],['model'=>'Synthetic Verifier','provider'=>'other'],[],['model'=>'Synthetic Verifier'],['provider'=>'Synthetic Provider']]as$bad){identityCheck(!LLM\MemoryVerifierIdentity::inspect($p,$bad)['matched'],'mismatch or absent identity stops');}
identityCheck(!LLM\MemoryVerifierIdentity::inspect($p,['model'=>'synthetic/verifier','provider'=>'synthetic-endpoint'])['matched'],'request IDs are not guessed response aliases');
identityCheck(!LLM\MemoryVerifierIdentity::inspect($p,['model'=>"PRIVATE\nSENTINEL",'provider'=>['private']])['matched'],'malformed identity denied');
identityCheck(!str_contains(json_encode(LLM\MemoryVerifierIdentity::inspect($p,['model'=>"PRIVATE\nSENTINEL",'provider'=>['private']])),'PRIVATE'),'invalid fields never enter metadata');
echo "checks=$n fail=$fail\n".($fail?'FAIL':'ALL PASS')."\n";exit($fail?1:0);
