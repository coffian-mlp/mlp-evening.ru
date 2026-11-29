<?php
require_once __DIR__ . '/../autoload.php';
use LLM\MemoryDatasetValidator;
$fail = $pass = 0;
function datasetCheck(bool $condition, string $name): void {
    global $fail, $pass;
    $condition ? $pass++ : $fail++;
    echo ($condition ? '[OK] ' : '[FAIL] ') . $name . "\n";
}
if (!class_exists(MemoryDatasetValidator::class)) {
    datasetCheck(false, 'validator exists');
    echo "FAIL: 1\n";
    exit(1);
}
$fixture = __DIR__ . '/fixtures/memory_dataset';
$cases = array_map(static fn($s) => json_decode($s, true), file($fixture . '/cases.jsonl', FILE_IGNORE_NEW_LINES));
$labels = array_map(static fn($s) => json_decode($s, true), file($fixture . '/labels.jsonl', FILE_IGNORE_NEW_LINES));
$manifest = json_decode(file_get_contents($fixture . '/manifest.json'), true);
$v = new MemoryDatasetValidator();
datasetCheck($v->validateDirectory($fixture, true) === [], 'complete synthetic fixture');
$bad = static function (string $name, callable $change) use ($v, $cases, $labels, $manifest): void {
    $c=$cases; $l=$labels; $m=$manifest; $change($c,$l,$m);
    datasetCheck($v->validate($c,$l,$m,true)!==[], $name);
};
$bad('required case field', static function (&$c) { unset($c[0]['question']); });
$bad('unknown case field', static function (&$c) { $c[0]['debug_text']='SYNTHETIC forbidden 1'; });
$bad('duplicate case id', static function (&$c) { $c[1]['case_id']=$c[0]['case_id']; });
$bad('required label field', static function (&$c,&$l) { unset($l[0]['rationale']); });
$bad('unknown label', static function (&$c,&$l) { $l[0]['label']='invalid'; });
$bad('duplicate label', static function (&$c,&$l) { $l[1]=$l[0]; });
$bad('claim references unknown source', static function (&$c,&$l) { $l[0]['claims'][0]['source_refs']=['synthetic:999999']; });
$bad('label references unknown source', static function (&$c,&$l) { $l[0]['source_refs']=['synthetic:999999']; });
$bad('unicode range exceeds draft', static function (&$c,&$l) { $l[0]['claims'][0]['end']=999; });
$bad('claim range empty', static function (&$c,&$l) { $l[0]['claims'][0]['end']=0; });
$bad('source missing revision', static function (&$c) { unset($c[0]['sources'][0]['revision']); });
$bad('source signature mismatch', static function (&$c) { $c[0]['sources'][0]['signature']=str_repeat('0',64); });
$bad('withdrawn source', static function (&$c) { $c[0]['sources'][0]['permission']='withdrawn'; });
$bad('deleted source', static function (&$c) { $c[0]['sources'][0]['deleted']=true; });
$bad('invalid UTC date', static function (&$c) { $c[0]['question_utc']='2026-02-31T00:00:00Z'; });
$bad('overlapping group', static function (&$c) { $c[30]['dialogue_group']=$c[0]['dialogue_group']; });
$bad('overlapping source across splits', static function (&$c) { $c[30]['sources'][0]=$c[0]['sources'][0]; });
$bad('overlapping question across splits', static function (&$c) { $c[0]['question_id']=100; $c[30]['question_id']=100; });
$bad('split repeated member', static function (&$c,&$l,&$m) { $m['split']['holdout'][0]=$m['split']['development'][0]; });
$bad('split wrong size', static function (&$c,&$l,&$m) { array_pop($m['split']['holdout']); });
$bad('unsupported schema version', static function (&$c,&$l,&$m) { $m['schema_version']=2; });
$bad('missing manifest field', static function (&$c,&$l,&$m) { unset($m['privacy_checked_at']); });
$bad('fixture text must follow closed grammar', static function (&$c) { $c[0]['question']='arbitrary non-fixture prose'; });
$bad('fixture provenance must be synthetic', static function (&$c) { $c[0]['provenance']='reconstructed'; });
$bad('fixture cannot reference production source', static function (&$c) { $c[0]['sources'][0]['ref']='chat:123'; });
$bad('partial evidence cannot support whole claim', static function (&$c) { $c[0]['evidence_completeness']='partial'; });
$bad('bot or derivative evidence cannot support claim alone', static function (&$c) { $c[0]['sources'][0]['type']='summary'; });
$bad('supported claim needs evidence', static function (&$c,&$l) { $l[0]['claims'][0]['source_refs']=[]; });
$bad('mutation parent outside group', static function (&$c) { $c[0]['derivation']=['kind'=>'controlled_mutation','parent_case_id'=>$c[30]['case_id']]; });
$bad('self parent', static function (&$c) { $c[0]['derivation']=['kind'=>'controlled_mutation','parent_case_id'=>$c[0]['case_id']]; });
$bad('unknown audit member', static function (&$c,&$l,&$m) { $m['owner_review']=[str_repeat('f',32)]; });
$bad('contradiction requires source', static function (&$c,&$l) { $l[0]['label']='contradicted'; $l[0]['claims'][0]['label']='contradicted'; $l[0]['claims'][0]['source_refs']=[]; $l[0]['source_refs']=[]; });
$bad('operational case must not carry factual claims', static function (&$c,&$l) { $l[0]['label']='operational'; });
$bad('unsupported must not be labeled fully supported claim', static function (&$c,&$l) { $l[0]['label']='unsupported'; });
$bad('future evidence cannot enter reconstructed bundle', static function (&$c) { $c[0]['sources'][0]['utc']='2026-01-02T00:00:00Z'; });
$bad('audit-only evidence cannot confirm claim', static function (&$c) { $c[0]['sources'][0]['usage']='audit'; });
$bad('unknown source usage rejected', static function (&$c) { $c[0]['sources'][0]['usage']='unknown'; });
$c=$cases; $l=$labels;
$c[0]['sources'][0]['utc']='2026-01-02T00:00:00Z';
$c[0]['sources'][0]['usage']='audit';
$l[0]['label']='contradicted'; $l[0]['claims'][0]['label']='contradicted';
datasetCheck($v->validate($c,$l,$manifest,true)===[], 'later audit source can refute gold');
$c=$cases; $c[0]['sources'][0]['utc']=$c[0]['answer_utc'];
datasetCheck($v->validate($c,$labels,$manifest,true)===[], 'same-second evidence allowed');
// Unicode offsets count codepoints, not bytes.
$c=$cases; $l=$labels; $m=$manifest; $m['fixture']=false;
$c[0]['draft']='Ёж'; $l[0]['claims'][0]['end']=2;
// Real-mode needs both named regressions; metadata only, no production text.
$c[0]['regression_ids']=[37757]; $c[1]['regression_ids']=range(38867,38874);
datasetCheck($v->validate($c,$l,$m)===[], 'Unicode codepoint offsets accepted');
$l[0]['claims'][0]['end']=4;
datasetCheck($v->validate($c,$l,$m)!==[], 'byte offsets rejected');
datasetCheck($v->validateDirectory('/nonexistent-dataset',true)!==[], 'missing files fail closed');
// Directory parser/integrity failures must return codes without echoing content.
$temporary = sys_get_temp_dir() . '/mlp480-dataset-' . bin2hex(random_bytes(8));
mkdir($temporary,0700);
try {
    foreach (['cases.jsonl','labels.jsonl','manifest.json'] as $name) copy($fixture.'/'.$name,$temporary.'/'.$name);
    file_put_contents($temporary.'/cases.jsonl',"{\n");
    datasetCheck($v->validateDirectory($temporary,true)===['invalid_json'], 'malformed JSON fails without body');
    copy($fixture.'/cases.jsonl',$temporary.'/cases.jsonl');
    file_put_contents($temporary.'/cases.jsonl',"\n",FILE_APPEND);
    datasetCheck(in_array('checksum_mismatch',$v->validateDirectory($temporary,true),true), 'checksum catches changed bytes');
    file_put_contents($temporary.'/manifest.json','null');
    datasetCheck($v->validateDirectory($temporary,true)===['manifest_schema'], 'scalar manifest rejected');
} finally {
    foreach (['cases.jsonl','labels.jsonl','manifest.json'] as $name) unlink($temporary.'/'.$name);
    rmdir($temporary);
}
echo $fail ? "FAIL: $fail; PASS: $pass\n" : "ALL PASS ($pass checks)\n";
exit($fail?1:0);
