<?php
require __DIR__.'/../autoload.php';
$n=0;$fail=0;function v2check(bool $v,string $why):void{global$n,$fail;$n++;if(!$v){$fail++;echo "FAIL $why\n";}}
if(!method_exists(LLM\MemoryVerificationResult::class,'validate')){echo "FAIL missing v2 diagnostics\n";exit(1);}
$draft='Вчера 😀 выбрали маяк.';$sources=[['ref'=>'S1','independent'=>true]];
$valid=['verdict'=>'supported','coverage'=>'complete','claims'=>[['quote'=>$draft,'type'=>'past_event','label'=>'supported','refs'=>['S1'],'reason'=>'ok']]];
$run=static fn($v,$d=null,$ss=null,$complete='complete',$finish='stop')=>LLM\MemoryVerificationResult::validate(json_encode($v,JSON_UNESCAPED_UNICODE),$finish,$d??$draft,$ss??$sources,$complete);
$r=$run($valid);v2check($r['result']['claims'][0]['start']===0&&$r['result']['claims'][0]['end']===mb_strlen($draft),'server unicode offsets');
v2check(!isset($r['result']['claims'][0]['quote'])&&!str_contains(json_encode($r),$draft),'normalized result never carries quote');
foreach(['extra_fields','quote_not_found','unknown_ref','too_many_claims','duplicate_ref','unsupported_support','reason_mismatch','unsupported_coverage']as$code){$v=$valid;$ss=$sources;$co='complete';
 switch($code){case'extra_fields':$v['PRIVATE_SENTINEL']='PRIVATE';break;case'quote_not_found':$v['claims'][0]['quote']='other';break;case'unknown_ref':$v['claims'][0]['refs']=['S9'];break;case'too_many_claims':$v['claims']=array_fill(0,4,$v['claims'][0]);break;case'duplicate_ref':$v['claims'][0]['refs']=['S1','S1'];break;case'unsupported_support':$ss[0]['independent']=false;break;case'reason_mismatch':$v['claims'][0]['reason']='missing_evidence';break;case'unsupported_coverage':$co='partial';break;}
 $r=$run($v,null,$ss,$co);v2check($r['result']===null&&$r['invalid_code']===$code,$code);v2check(!str_contains(json_encode($r),'PRIVATE'),'diagnostics contain fixed codes only');
}
v2check($run($valid,$draft.$draft)['invalid_code']==='quote_ambiguous','ambiguous quote refused');
v2check($run($valid,null,null,'complete','length')['invalid_code']==='finish_length','truncation code');
v2check(LLM\MemoryVerificationResult::validate('{','stop',$draft,$sources,'complete')['invalid_code']==='invalid_json','JSON code');
$j=json_encode($valid);$j=str_replace('"verdict":"supported"','"verdict":"uncertain","verdict":"supported"',$j);v2check(LLM\MemoryVerificationResult::validate($j,'stop',$draft,$sources,'complete')['invalid_code']==='duplicate_fields','duplicate keys refused');
$v=$valid;$v['claims'][0]['quote']='маяк.';v2check($run($v)['invalid_code']==='unsupported_coverage','cannot support uncovered draft');
$q='Text "verdict": value.';$v=$valid;$v['claims'][0]['quote']=$q;v2check($run($v,$q)['result']!==null,'quoted JSON-like text is data, not duplicate keys');
$v=$valid;$v['claims'][0]['refs']=['s1'];v2check($run($v)['invalid_code']==='unknown_ref','lowercase alias denied');
v2check(LLM\MemoryVerificationResult::VERSION==='memory-verdict-v2','schema v2');
echo "checks=$n fail=$fail\n".($fail?'FAIL':'ALL PASS')."\n";exit($fail?1:0);
