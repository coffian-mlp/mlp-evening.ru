<?php
/** CLI only; default dry run. Never prints texts, identities, case IDs or provider errors. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/autoload.php';
$options=getopt('',['dataset:','part:','execute','final','synthetic']);
try{
    $result=(new LLM\MemoryVerifierReplay())->run($options['dataset']??dirname(__DIR__).'/docs/research/MLP-478/dataset-private',
        $options['part']??'development',isset($options['execute']),isset($options['final']),isset($options['synthetic']));
    echo json_encode($result,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
}catch(Throwable $e){fwrite(STDERR,"replay_unavailable\n");exit(1);}
