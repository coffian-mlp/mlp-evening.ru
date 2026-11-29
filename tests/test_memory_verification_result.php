<?php
require_once __DIR__.'/../autoload.php';
$fail=0;$count=0;
function vrcheck(bool $ok,string $why):void{global $count,$fail;$count++;if(!$ok){$fail++;echo "FAIL $why\n";}}
if(!class_exists(LLM\MemoryVerificationResult::class)){echo "FAIL missing verifier result\n";exit(1);}
$draft='Вчера 😀 участник выбрал синий маяк.';
$sources=[['ref'=>'s1','independent'=>true]];
$valid=['verdict'=>'supported','coverage'=>'complete','claims'=>[['start'=>0,'end'=>mb_strlen($draft),'type'=>'past_event','label'=>'supported','refs'=>['s1'],'reason'=>'ok']]];
$parse=static fn($v,$s=null,$complete='complete',$finish='stop')=>LLM\MemoryVerificationResult::parse(json_encode($v,JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION),$finish,$draft,$s??$sources,$complete);
vrcheck($parse($valid)!==null,'valid unicode offsets');
$duplicate=str_replace('"verdict":"supported"','"verdict":"uncertain","verdict":"supported"',json_encode($valid));
vrcheck(LLM\MemoryVerificationResult::parse($duplicate,'stop',$draft,$sources,'complete')===null,'duplicate JSON keys invalid');
$omitted=$valid;$omitted['claims'][0]['end']=1;vrcheck($parse($omitted)===null,'cannot support uncovered draft');
foreach(['extra','offset','ref','label','count','empty','partial','none','reason','duplicate','float','overlap']as$bad){
 $v=$valid;
 switch($bad){
 case 'extra':$v['explanation']='PRIVATE_SENTINEL';break;
 case 'offset':$v['claims'][0]['end']=strlen($draft);break;
 case 'ref':$v['claims'][0]['refs']=['s99'];break;
 case 'label':$v['claims'][0]['label']='secret';break;
 case 'count':$v['claims']=array_fill(0,4,$v['claims'][0]);break;
 case 'empty':$v['claims']=[];break;
 case 'partial':$v['coverage']='partial';break;
 case 'none':$v['coverage']='none';break;
 case 'reason':$v['claims'][0]['reason']='missing_evidence';break;
 case 'duplicate':$v['claims'][0]['refs']=['s1','s1'];break;
 case 'float':$v['claims'][0]['start']=0.0;break;
 case 'overlap':$v['claims'][]=$v['claims'][0];break;
 }
 vrcheck($parse($v)===null,$bad);
}
vrcheck($parse($valid,null,'partial')===null,'incomplete bundle cannot support whole draft');
vrcheck($parse($valid,[['ref'=>'s1','independent'=>false]])===null,'derived source cannot support whole draft');
vrcheck($parse($valid,null,'complete','length')===null,'truncated invalid');
vrcheck(LLM\MemoryVerificationResult::parse('{','stop',$draft,$sources,'complete')===null,'invalid json');
$v=['verdict'=>'unsupported','coverage'=>'complete','claims'=>[['start'=>0,'end'=>mb_strlen($draft),'type'=>'past_event','label'=>'unsupported','refs'=>[],'reason'=>'missing_evidence']]];
vrcheck($parse($v,[],'none')!==null,'missing bundle is unsupported not false');
$v=['verdict'=>'uncertain','coverage'=>'partial','claims'=>[]];vrcheck($parse($v,[],'none')!==null,'abstention');
$v['free_text']='PRIVATE';vrcheck($parse($v)===null,'no arbitrary metadata');
echo "checks=$count fail=$fail\n".($fail?'FAIL':'ALL PASS')."\n";exit($fail?1:0);
