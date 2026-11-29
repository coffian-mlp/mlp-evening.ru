<?php
require_once __DIR__.'/../autoload.php';
if(!class_exists(LLM\MemoryReplayBundle::class)){echo "FAIL missing frozen replay contract\n";exit(1);}
$fail=0;$n=0;function frozenCheck(bool $ok,string $why):void{global $fail,$n;$n++;if(!$ok){$fail++;echo "FAIL $why\n";}}
$case=json_decode(file(__DIR__.'/fixtures/memory_dataset/cases.jsonl')[0],true);
$case['sources'][0]['ref']='memory:900001';$case['sources'][0]['type']='memory';
$b=LLM\MemoryReplayBundle::synthetic($case);frozenCheck($b!==null&&count($b->fragments)===1&&!$b->fragments[0]['independent'],'frozen memory refs require no live database');
$case['sources'][0]['type']='chat';$case['sources'][0]['ref']='chat:900001';frozenCheck(LLM\MemoryReplayBundle::synthetic($case)!==null,'synthetic chat namespace comes from frozen manifest');
$bad=$case;$bad['sources'][0]['text'].='MUTATION';frozenCheck(LLM\MemoryReplayBundle::synthetic($bad)===null,'frozen signature must match');
$control=$case;$control['case_id']=str_repeat('a',32);$control['derivation']=['kind'=>'controlled_mutation','parent_case_id'=>$case['case_id']];
frozenCheck(LLM\MemoryReplayBundle::synthetic($control)===null,'missing frozen parent denied');
frozenCheck(LLM\MemoryReplayBundle::synthetic($control,$case)!==null,'closed frozen synthetic lineage passes without live source lookups');
$bad=$case;$bad['question_id']=1;frozenCheck(LLM\MemoryReplayBundle::synthetic($bad)===null,'historical dependency cannot masquerade as synthetic');
$bad=$case;$bad['provenance']='reconstructed';frozenCheck(LLM\MemoryReplayBundle::synthetic($bad)===null,'reconstructed never bypasses live verification');
$bad=$case;$bad['sources'][0]['permission']='withdrawn';frozenCheck(LLM\MemoryReplayBundle::synthetic($bad)===null,'withdrawn frozen input denied');
frozenCheck(LLM\MemoryReplayBundle::signature(" A &amp; B\n")===hash('sha256'," A &amp; B\n"),'collection signature hashes exact snapshot text, not index normalization');
echo "checks=$n fail=$fail\n".($fail?'FAIL':'ALL PASS')."\n";exit($fail?1:0);
