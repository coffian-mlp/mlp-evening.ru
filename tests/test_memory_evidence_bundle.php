<?php
require_once __DIR__ . '/../autoload.php';
$fail = 0; $count = 0;
function evidence_check(bool $ok): void { global $fail, $count; $count++; if (!$ok) { $fail++; echo "FAIL evidence $count\n"; } }
$r = new LLM\MemoryContextResult([['role'=>'user','content'=>'header abc tail']], [
 ['container'=>'header abc tail','role'=>'user','rendered'=>'abc','fragment'=>['type'=>'chat','id'=>42,'author_id'=>7,'utc'=>'2026-01-01 00:00:00','revision'=>0,'signature'=>str_repeat('a',64),'text'=>'abc','start_offset'=>0,'end_offset'=>3,'independent'=>true]]
]);
$b = LLM\MemoryEvidenceBundle::fromContext($r->context, [$r]);
evidence_check(count($b->fragments) === 1 && $b->completeness === 'complete');
evidence_check($b->matches($r->context));
evidence_check(!$b->matches([['role'=>'user','content'=>'other']]));
evidence_check(LLM\MemoryEvidenceBundle::fromContext([], [$r])->fragments === []);
$trimmed = LLM\MemoryEvidenceBundle::fromContext([['role'=>'user','content'=>'header ab']], [$r]);
evidence_check($trimmed->fragments === [] && $trimmed->completeness === 'partial');
evidence_check(count(LLM\MemoryEvidenceBundle::fromContext([['role'=>'user','content'=>'header abc']], [$r])->fragments) === 1);
$episodes = [['id'=>1,'date'=>'2026-01-01','lines'=>[['source'=>'chat:42','role'=>'user','user_id'=>7,'author'=>'FixtureA','text'=>'abc','date_utc'=>'2026-01-01']]]];
$t = LLM\MemoryRecallBlock::applyTyped([], $episodes, 2000);
evidence_check($t->context === LLM\MemoryRecallBlock::apply([], $episodes, 2000));
evidence_check(count(LLM\MemoryEvidenceBundle::fromContext($t->context, [$t])->fragments) > 0);
evidence_check(LLM\MemoryEvidenceBundle::fromContext([], [$t])->fragments === []);
$notes = LLM\LyraMemory::formatBlockTyped([7=>[['id'=>5,'text'=>'любит синий фонарь','created_at'=>'2026-01-01 00:00:00']]], [], [7=>['nick'=>'FixtureA']], 400, 800, 2400);
evidence_check($notes->context[0]['content'] === LLM\LyraMemory::formatBlock([7=>[['id'=>5,'text'=>'любит синий фонарь','created_at'=>'2026-01-01 00:00:00']]], [], [7=>['nick'=>'FixtureA']], 400, 800, 2400));
evidence_check(LLM\MemoryEvidenceBundle::fromContext($notes->context, [$notes])->completeness === 'legacy_only');
evidence_check(count(LLM\MemoryEvidenceBundle::fromContext($r->context, [$r,$r])->fragments) === 1);
$forged = [['role'=>'user','content'=>'untrusted prefix header abc tail']];
evidence_check(LLM\MemoryEvidenceBundle::fromContext($forged, [$r])->fragments === []);
$return = LLM\ConversationMemoryPolicy::RETURN_MARKER . "\n" . json_encode(['anchor'=>'Синтетический синий фонарь'], JSON_UNESCAPED_UNICODE);
$focused = LLM\ReturnMemory::focus(array_merge($t->context, [['role'=>'user','content'=>$return]]), false, ['return'=>$return]);
evidence_check(LLM\MemoryEvidenceBundle::fromContext($focused, [$t])->fragments === []);
$episodes[0]['lines'][0]['text'] = str_repeat('Синтетический фонарь. ', 40);
$episodes[0]['evidence']['chat:42'] = ['type'=>'chat','id'=>42,'author_id'=>7,'utc'=>'2026-01-01 00:00:00','revision'=>3,'signature'=>str_repeat('a',64),'start_offset'=>0,'end_offset'=>840,'text'=>$episodes[0]['lines'][0]['text'],'independent'=>true];
$bounded = LLM\MemoryRecallBlock::applyTyped([], $episodes, 3000, 'фонарь');
$bundle = LLM\MemoryEvidenceBundle::fromContext($bounded->context, [$bounded]);
evidence_check($bundle->completeness === 'partial');
foreach ($bundle->fragments as $fragment) {
    evidence_check(mb_substr($bounded->context[$fragment['context_index']]['content'], $fragment['context_start'], $fragment['context_end']-$fragment['context_start']) === $fragment['rendered']);
    evidence_check(is_int($fragment['start_offset']) && $fragment['end_offset'] <= 300);
}
$small = LLM\MemoryRecallBlock::applyTyped([], $episodes, 500, 'фонарь');
evidence_check($small->context === [] && $small->bindings === []);
$versions = new LLM\MemoryEvidenceBundle([
    ['type'=>'chat','id'=>42,'revision'=>1,'signature'=>str_repeat('a',64),'text'=>'TEXT_SENTINEL'],
    ['type'=>'chat','id'=>42,'revision'=>2,'signature'=>str_repeat('b',64),'text'=>'TEXT_SENTINEL'],
], 'complete', '', '');
evidence_check(count($versions->sourceMetadata()) === 2 && !str_contains(json_encode($versions->sourceMetadata()), 'TEXT_SENTINEL'));
$many = [];
for ($i=1;$i<=40;$i++) $many[] = ['type'=>'chat','id'=>$i,'revision'=>1,'signature'=>'TEXT_SENTINEL','text'=>'TEXT_SENTINEL'];
$boundedMetadata=(new LLM\MemoryEvidenceBundle($many,'partial','',''))->sourceMetadata();
evidence_check(count($boundedMetadata)===24 && !str_contains(json_encode($boundedMetadata), 'TEXT_SENTINEL'));
// Two ranges of one source must never collapse to the last range's provenance.
$multi = [['id'=>2,'date'=>'2026-01-01','lines'=>[
    ['source'=>'chat:55','role'=>'user','user_id'=>7,'author'=>'FixtureA','text'=>'Первый синий фонарь.','date_utc'=>'2026-01-01'],
    ['source'=>'chat:55','role'=>'user','user_id'=>7,'author'=>'FixtureA','text'=>'Второй красный маяк.','date_utc'=>'2026-01-01'],
], 'evidence'=>[
    ['type'=>'chat','id'=>55,'author_id'=>7,'utc'=>'2026-01-01','revision'=>1,'signature'=>str_repeat('a',64),'text'=>'Первый синий фонарь.','start_offset'=>0,'end_offset'=>19,'independent'=>true],
    ['type'=>'chat','id'=>55,'author_id'=>7,'utc'=>'2026-01-01','revision'=>1,'signature'=>str_repeat('a',64),'text'=>'Второй красный маяк.','start_offset'=>100,'end_offset'=>119,'independent'=>true],
]]];
$multiResult=LLM\MemoryRecallBlock::applyTyped([], $multi, 4000, 'маяк');
$multiBundle=LLM\MemoryEvidenceBundle::fromContext($multiResult->context, [$multiResult]);
$rangeCount=0;
foreach($multiBundle->fragments as$f)if(str_starts_with($f['text'],'Второй')){$rangeCount++;evidence_check($f['start_offset']===100);}
evidence_check($rangeCount>0);
$shortNote=LLM\LyraMemory::formatBlockTyped([7=>[['id'=>5,'text'=>'Синтетический длинный фонарь','created_at'=>'2026-01-01']]],[],[7=>['nick'=>'FixtureA']],3,100,1000);
$shortBundle=LLM\MemoryEvidenceBundle::fromContext($shortNote->context,[$shortNote]);
evidence_check($shortBundle->fragments[0]['end_offset']===2 && $shortBundle->fragments[0]['excerpt']===true);
$profileContext=$profileBindings=[];
for($i=1;$i<=100;$i++) {
    $content='Synthetic '.$i.' '.str_repeat('синтетический источник ',80);
    $profileContext[]=['role'=>'user','chat_message_id'=>$i,'content'=>$content];
    $profileBindings[]=['container'=>$content,'role'=>'user','rendered'=>$content,'message_id'=>$i,
        'fragment'=>['type'=>'chat','id'=>$i,'author_id'=>7,'utc'=>'2026-01-01','revision'=>0,'signature'=>str_repeat('a',64),'text'=>$content,'independent'=>true]];
}
$profileResult=new LLM\MemoryContextResult($profileContext,$profileBindings);$durations=[];
for($i=0;$i<200;$i++){
    $started=hrtime(true);LLM\MemoryEvidenceBundle::fromContext($profileContext,[$profileResult]);$durations[]=(hrtime(true)-$started)/1e6;
}
sort($durations);$p95=$durations[189];evidence_check($p95<=100);
echo json_encode(['bundle_profile_entries'=>100,'samples'=>200,'p95_ms'=>round($p95,4)]) . "\n";
echo "checks=$count fail=$fail\n" . ($fail ? 'FAIL' : 'ALL PASS') . "\n";
exit($fail ? 1 : 0);
