<?php
/** Offline development split only; no application config, model, database, case text or IDs in output. */
require_once dirname(__DIR__,2).'/autoload.php';
if(PHP_SAPI!=='cli')exit(1);
try {
    $dir=$argv[1]??'';
    $manifest=json_decode(file_get_contents($dir.'/manifest.json'),true,64,JSON_THROW_ON_ERROR);
    $allowed=array_fill_keys($manifest['split']['development'],true);
    $load=static function(string$file)use($allowed):array{
        $out=[];$f=fopen($file,'r');
        while(($line=fgets($f))!==false){
            // Read only routing ID for excluded records; never decode holdout fields.
            if(!preg_match('/"case_id"\s*:\s*"([a-f0-9]{32})"/',$line,$m)||!isset($allowed[$m[1]]))continue;
            $row=json_decode($line,true,64,JSON_THROW_ON_ERROR);$out[$row['case_id']]=$row;
        }
        fclose($f);return $out;
    };
    $cases=$load($dir.'/cases.jsonl');$labels=$load($dir.'/labels.jsonl');$metrics=[];$matrix=[];
    if(count($cases)!==30 || count($labels)!==30)throw new RuntimeException();
    foreach($cases as$id=>$case){
        $origin=$case['provenance'];
        if(!in_array($origin,['observed','reconstructed','synthetic_mutation'],true)
            || !in_array($case['expected_rule'],LLM\MemoryVerificationPolicy::REASONS,true)
            || !in_array($labels[$id]['label']??'', ['supported','unsupported','contradicted','uncertain','out_of_scope','operational'],true)) throw new RuntimeException();
        $scope=['task'=>$case['task'],'path'=>$case['path']==='synthetic_memory'?'worker':$case['path'],'creative'=>$case['creative'],
            'has_evidence'=>(bool)array_filter($case['sources'],static fn($s)=>$s['usage']==='evidence')];
        $reason=LLM\MemoryVerificationPolicy::decide($case['question'],$case['draft'],$scope);
        $actual=str_starts_with($reason,'candidate_');$factual=in_array($labels[$id]['label'],['supported','unsupported','contradicted'],true);
        $negative=$labels[$id]['label']==='out_of_scope';
        $metrics[$origin]??=['n'=>0,'factual'=>0,'selected_factual'=>0,'false_negative'=>0,'negative'=>0,'false_positive'=>0];
        $metrics[$origin]['n']++;$metrics[$origin]['factual']+=(int)$factual;$metrics[$origin]['selected_factual']+=(int)($factual&&$actual);
        $metrics[$origin]['false_negative']+=(int)($factual&&!$actual);$metrics[$origin]['negative']+=(int)$negative;$metrics[$origin]['false_positive']+=(int)($negative&&$actual);
        $key=$case['expected_rule'].' -> '.$reason;$matrix[$key]=($matrix[$key]??0)+1;
    }
    echo json_encode(['development_count'=>count($cases),'synthetic_path_mapping'=>'synthetic_memory -> worker (offline only)','metrics'=>$metrics,'rule_matrix'=>$matrix],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
} catch(Throwable $e){fwrite(STDERR,"dev_evaluation_error\n");exit(1);}
