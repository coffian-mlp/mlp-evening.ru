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
$approved=verifierProfile(['model'=>'google/gemini-3.5-flash-lite','endpoint'=>'google-ai-studio','response_model'=>'gemini-3.5-flash-lite','response_provider'=>'Google AI Studio']);
identityCheck(LLM\MemoryVerifierIdentity::inspect($approved,['model'=>'gemini-3.5-flash-lite','provider'=>'Google AI Studio'])['matched'],'orchestrator exact wire pair accepted');
foreach(['Google: Gemini 3.5 Flash Lite','google/gemini-3.5-flash-lite','Gemini-3.5-flash-lite','gemini-3.5-flash-lite ']as$model)
 identityCheck(!LLM\MemoryVerifierIdentity::inspect($approved,['model'=>$model,'provider'=>'Google AI Studio'])['matched'],'all other model aliases denied');
foreach(['google-ai-studio','Google Vertex','google-ai-studio/flex','Google AI Studio ']as$provider)
 identityCheck(!LLM\MemoryVerifierIdentity::inspect($approved,['model'=>'gemini-3.5-flash-lite','provider'=>$provider])['matched'],'all other provider identities denied');
echo "checks=$n fail=$fail\n".($fail?'FAIL':'ALL PASS')."\n";exit($fail?1:0);
