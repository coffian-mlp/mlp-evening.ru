<?php
require_once __DIR__.'/../autoload.php';require_once __DIR__.'/helpers/memory_verifier_fixture.php';
$n=0;$fail=0;function finalCheck(bool $ok,string $why):void{global $n,$fail;$n++;if(!$ok){$fail++;echo "FAIL $why\n";}}
$legacy=verifierProfile();$larger=verifierProfile(['output_cap'=>1024,'prompt_revision'=>'memory-check-v3']);
finalCheck(($larger->outputCap??0)===1024,'explicit larger output cap');
finalCheck($legacy->hash!==$larger->hash&&$legacy->approvalHash!==$larger->approvalHash,'cap and prompt cannot reuse prior receipts or approval');
foreach([0,255,257,1025,'1024']as$cap)finalCheck(LLM\MemoryVerifierProfile::fromJson(verifierProfileJson(['output_cap'=>$cap]))===null,'only approved bounded caps accepted');
finalCheck(LLM\MemoryVerifierProfile::fromJson(verifierProfileJson(['prompt_revision'=>'unknown']))===null,'unknown prompt denied');
$bundle=new LLM\MemoryEvidenceBundle([],'complete','','');
$input=LLM\MemoryVerificationInput::build('synthetic question','synthetic draft',$bundle,[],'memory-check-v3');
$payload=LLM\MemoryVerifierProvider::payload($larger,$input);
finalCheck($payload['max_tokens']===1024,'larger wire cap exact');
finalCheck(str_contains($input->messages[0]['content'],'claims is nonempty')&&str_contains($input->messages[0]['content'],'independent=true'),'v3 explicit coverage and evidence rules');
$wire=json_encode(['verdict'=>'supported','coverage'=>'complete','claims'=>[['quote'=>'test','type'=>'past_event','label'=>'supported','refs'=>['S1'],'reason'=>'ok']]]);
finalCheck(LLM\MemoryVerificationResult::validate($wire,'stop','test',[['ref'=>'S1','independent'=>false]],'complete')['invalid_code']==='unsupported_support','derived-only support still rejected');
finalCheck(LLM\MemoryVerificationResult::validate($wire,'stop','test extra',[['ref'=>'S1','independent'=>true]],'complete')['invalid_code']==='unsupported_coverage','partial draft support still rejected');
finalCheck(LLM\MemoryVerificationResult::validate($wire,'length','test',[['ref'=>'S1','independent'=>true]],'complete')['invalid_code']==='finish_length','truncation still invalid');
finalCheck(class_exists(LLM\MemoryVerifierFinalPilot::class)&&class_exists(LLM\MemoryVerifierProbe::class),'final pilot and fixed synthetic identity probe available');
$probeProfile=verifierProfile(['model'=>'openai/gpt-4.1-mini','endpoint'=>'openai','response_model'=>'openai/gpt-4.1-mini','response_provider'=>'OpenAI']);
foreach(['openai/gpt-4.1-mini','gpt-4.1-mini']as$model)finalCheck(LLM\MemoryVerifierProbe::identity($probeProfile,['model'=>$model,'provider'=>'OpenAI'])['matched'],'authorized probe forms only');
foreach([['model'=>'gpt-4.1-mini-2025-04-14','provider'=>'OpenAI'],['model'=>'gpt-4.1-mini','provider'=>'other'],[]]as$body)finalCheck(!LLM\MemoryVerifierProbe::identity($probeProfile,$body)['matched'],'unexpected probe identity stops');
finalCheck(!LLM\MemoryVerifierProbe::isInput($input),'private or other input cannot use probe alias discovery');
echo "checks=$n fail=$fail\n".($fail?'FAIL':'ALL PASS')."\n";exit($fail?1:0);
