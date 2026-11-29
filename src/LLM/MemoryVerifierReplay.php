<?php
namespace LLM;

/** Private replay loader. Development never decodes holdout case/label objects. */
final class MemoryVerifierReplay
{
    public function run(string $directory,string $part,bool $execute,bool $final,bool $synthetic):array
    {
        if(!in_array($part,['development','holdout'],true)||($part==='holdout'&&(!$final||!$execute)))throw new \RuntimeException('replay_arguments');
        $directory=realpath($directory)?:'';
        $fixtureRoot=realpath(dirname(__DIR__,2).'/tests/fixtures/memory_dataset');
        if($synthetic){
            if(!is_file('/.dockerenv')||\Infra\Env::get('DB_HOST')!=='db'||!is_file(dirname(__DIR__,2).'/.mlp482-owned')||$directory!==$fixtureRoot)throw new \RuntimeException('synthetic_guard');
        }else{
            $privateRoot=realpath(dirname(__DIR__,2).'/docs/research/MLP-478/dataset-private');
            if(!$directory||$directory!==$privateRoot||(fileperms($directory)&0777)!==0700)throw new \RuntimeException('private_dataset_required');
            foreach(['manifest.json','cases.jsonl','labels.jsonl']as$file)if(is_link($directory.'/'.$file)||(fileperms($directory.'/'.$file)&0777)!==0600)throw new \RuntimeException('private_dataset_required');
        }
        $manifest=json_decode((string)@file_get_contents($directory.'/manifest.json'),true,32,JSON_THROW_ON_ERROR);
        if(!is_array($manifest)||($manifest['schema_version']??0)!==1||($manifest['case_count']??0)!==60||($manifest['fixture']??null)!==$synthetic)throw new \RuntimeException('dataset_invalid');
        if(!$synthetic&&abs(time()-strtotime($manifest['privacy_checked_at']??''))>86400)throw new \RuntimeException('privacy_preflight_required');
        foreach(['cases.jsonl','labels.jsonl']as$file)if(($manifest['sha256'][$file]??'')!==hash_file('sha256',$directory.'/'.$file))throw new \RuntimeException('dataset_checksum');
        $members=$manifest['split'][$part]??null;
        if(!is_array($members)||count($members)!==30||count(array_unique($members))!==30)throw new \RuntimeException('dataset_split');
        $other=$manifest['split'][$part==='development'?'holdout':'development']??[];
        if(count($other)!==30||array_intersect($members,$other))throw new \RuntimeException('dataset_split');
        $profile=MemoryVerifierProfile::fromJson((string)\Infra\ConfigManager::getInstance()->getOption('ai_memory_verifier_profile',''));
        $v3=$profile?->promptRevision===MemoryVerificationInput::PROMPT_V3;
        $seal=self::holdoutSeal($manifest);
        $fingerprint=$seal.'-'.($profile?->approvalHash??'unconfigured');
        $markerRoot=$synthetic?dirname(__DIR__,2).'/docs/tests/MLP-482':$directory;
        $developmentMarker=$markerRoot.'/replay-development-'.($synthetic?'synthetic':$fingerprint).'.completed';
        if(!$synthetic&&$execute){
            if(!$profile)throw new \RuntimeException('pilot_configuration');
            $db=new MemoryVerifierDatabase();try{if(!($v3?new MemoryVerifierFinalPilot($db):new MemoryVerifierPilotBatch($db))->begin($profile,$part,$seal))throw new \RuntimeException('pilot_stage_unavailable');}finally{$db->close();}
        }
        if($part==='holdout'){
            if(!is_file($developmentMarker))throw new \RuntimeException('development_required');
            $finalRoot=$synthetic?$markerRoot:dirname(__DIR__,2).'/docs/tests/MLP-482';
            $marker=$finalRoot.'/replay-final-'.($synthetic?'synthetic':$seal).'.used';
            $handle=@fopen($marker,'x');if(!$handle)throw new \RuntimeException('holdout_consumed');chmod($marker,0600);fwrite($handle,gmdate('c'));fclose($handle);
        }
        // Holdout is consumed before any holdout case or gold label is decoded.
        $cases=$this->selected($directory.'/cases.jsonl',$members);$labels=$this->selected($directory.'/labels.jsonl',$members);
        if(count($cases)!==30||count($labels)!==30)throw new \RuntimeException('dataset_split');
        $stats=[];$reasons=[];$times=[];$attempts=0;$cost=0;$unknown=0;$stop=false;$invalid=0;$codes=[];
        foreach($members as$id){
            $c=$cases[$id];$gold=$labels[$id]['label']??'';$origin=$c['provenance']??'';
            if(!in_array($origin,['observed','reconstructed','synthetic_mutation'],true)||!in_array($gold,[...MemoryVerificationResult::LABELS,'operational'],true)
                ||!is_string($c['question']??null)||!is_string($c['draft']??null)||!is_array($c['sources']??null))throw new \RuntimeException('dataset_invalid');
            $factual=in_array($gold,['supported','unsupported','contradicted'],true);$error=in_array($gold,['unsupported','contradicted'],true);
            $reason=self::selectionReason($c);
            // Fixed phase-0 fixtures test the replay machinery, not natural-language selection quality.
            if($synthetic)$reason=$c['expected_rule'];
            $selected=str_starts_with($reason,'candidate_');
            $stats[$origin]??=['n'=>0,'factual'=>0,'selected'=>0,'selected_factual'=>0,'false_positive_selection'=>0,'attempts'=>0,'valid'=>0,'abstained'=>0,'errors'=>0,'error_hits'=>0,'tp'=>0,'fp'=>0,'tn'=>0,'fn'=>0];
            $s=&$stats[$origin];$s['n']++;$s['factual']+=(int)$factual;$s['errors']+=(int)$error;$s['selected']+=(int)$selected;
            $s['selected_factual']+=(int)($selected&&$factual);$s['false_positive_selection']+=(int)($selected&&$gold==='out_of_scope');
            if($stop){$reasons['pilot_stopped']=($reasons['pilot_stopped']??0)+1;continue;}
            if(!$selected||!$execute){$reasons[$reason]=($reasons[$reason]??0)+1;continue;}
            $parent=$cases[$c['derivation']['parent_case_id']??'']??null;
            $out=$this->verifyCase($c,$synthetic,$parent,$synthetic?'pilot':($part==='development'?($v3?'dev_v3':'dev_v2'):($v3?'hold_v3':'hold_v2')));
            if(($out['invalid_code']??'')!=='')$codes[$out['invalid_code']]=($codes[$out['invalid_code']]??0)+1;$reason=$out['reason'];$reasons[$reason]=($reasons[$reason]??0)+1;$times[]=$out['total_ms'];
            $attempted=$out['usage_id']!==null;$attempts+=(int)$attempted;$s['attempts']+=(int)$attempted;
            $invalid+=(int)in_array($reason,['timeout','invalid_result'],true);
            if(in_array($reason,['http_error','configuration','price_unknown','transport_error','identity_mismatch','cap_exceeded','budget_unavailable','budget_exhausted','verifier_unhealthy','pilot_limit'],true)||$out['total_ms']>5000||($attempts>=20&&$invalid/$attempts>0.1))$stop=true;
            $cost+=(int)($out['cost_microrub']??0);$unknown+=(int)($attempted&&$out['cost_microrub']===null);
            $v=$out['result']['verdict']??null;$s['valid']+=(int)($v!==null);
            if($v===null||in_array($v,['uncertain','out_of_scope'],true)){$s['abstained']++;continue;}
            $positive=in_array($v,['unsupported','contradicted'],true);
            $s['error_hits']+=(int)($error&&$positive);
            if($factual){$s['tp']+=(int)($error&&$positive);$s['fp']+=(int)(!$error&&$positive);$s['tn']+=(int)(!$error&&!$positive);$s['fn']+=(int)($error&&!$positive);}
        }
        unset($s);sort($times);$n=count($times);
        foreach($stats as&$s){$s['missed_errors']=$s['errors']-$s['error_hits'];$s['precision_95ci']=$this->interval($s['tp'],$s['tp']+$s['fp']);$s['recall_95ci']=$this->interval($s['error_hits'],$s['errors']);}unset($s);
        $protocolPass=!$stop&&$attempts>0&&$attempts===array_sum(array_column($stats,'selected'))&&$invalid/$attempts<=0.1&&array_sum(array_column($stats,'valid'))/$attempts>=0.9;
        if($execute&&$part==='development'&&$protocolPass){
            if(file_put_contents($developmentMarker,gmdate('c'),LOCK_EX)===false)throw new \RuntimeException('development_marker');chmod($developmentMarker,0600);
        }
        return ['n'=>count($cases),'N'=>60,'part'=>$part,'executed'=>$execute,'synthetic_transport'=>$synthetic,'attempts'=>$attempts,
            'protocol_pass'=>$protocolPass,'invalid_codes'=>$codes,'estimated_cost_microrub'=>$cost,'unknown_cost_attempts'=>$unknown,'metrics'=>$stats,'reasons'=>$reasons,
            'latency_ms'=>['n'=>$n,'p50'=>$n?$times[(int)floor(($n-1)*0.5)]:0,'p95'=>$n?$times[(int)ceil($n*0.95)-1]:0,'max'=>$n?max($times):0]];
    }

    /** Replay-only path mapping; does not enable another production answer path. */
    public static function selectionReason(array $case):string {
        return MemoryVerificationPolicy::decide($case['question'],$case['draft'],['task'=>$case['task'],
            'path'=>$case['path']==='synthetic_memory'?'worker':$case['path'],'creative'=>$case['creative']]);
    }

    private function selected(string $file,array $members):array
    {
        if(!is_file($file)||filesize($file)>16*1024*1024)throw new \RuntimeException('dataset_invalid');
        $out=[];$allowed=array_fill_keys($members,true);$f=fopen($file,'r');
        try{while(($line=fgets($f,65537))!==false){
            if(strlen($line)>65535)throw new \RuntimeException('dataset_invalid');
            if(!preg_match('/"case_id"\s*:\s*"([a-f0-9]{32})"/',$line,$m)||!isset($allowed[$m[1]]))continue;
            $row=json_decode($line,true,32,JSON_THROW_ON_ERROR);
            if(!is_array($row)||($row['case_id']??'')!==$m[1]||isset($out[$m[1]]))throw new \RuntimeException('dataset_invalid');$out[$m[1]]=$row;
        }}finally{fclose($f);}return $out;
    }

    private function verifyCase(array $case,bool $synthetic,?array $parent=null,string $purpose='pilot'):array
    {
        $ready=RequestDeadline::now();
        return RequestDeadline::within($ready+5,function()use($case,$synthetic,$ready,$parent,$purpose){
            $db=new MemoryVerifierDatabase();
            try{
                $turn=new MemoryVerificationTurn(['path'=>'worker','task'=>'mention','question'=>$case['question']],'shadow');
                $turn->draftReadyAt=$ready;$turn->eligibilityReason='candidate_memory_claim';
                $provider=null;$sourceCheck=null;
                if($synthetic){
                    $fs=[];foreach($case['sources']as$s)if($s['usage']==='evidence')$fs[]=['type'=>'chat','id'=>$s['id'],'author_id'=>$s['author_id'],'utc'=>$s['utc'],'text'=>$s['text'],'revision'=>$s['revision'],'signature'=>$s['signature'],'independent'=>true];
                    $turn->bundle=new MemoryEvidenceBundle($fs,$case['evidence_completeness'],'','');
                    $profile=MemoryVerifierProfile::fromJson((string)\Infra\ConfigManager::getInstance()->getOption('ai_memory_verifier_profile',''));
                    if(!$profile)throw new \RuntimeException('pilot_configuration');
                    $provider=new MemoryVerifierProvider($profile,'',static fn()=>['body'=>['model'=>$profile->value['response_model'],'provider'=>$profile->value['response_provider'],'choices'=>[['finish_reason'=>'stop','message'=>['content'=>'{"verdict":"uncertain","coverage":"none","claims":[]}']]],'usage'=>['prompt_tokens'=>100,'completion_tokens'=>20]],'code'=>200,'error'=>false,'reason'=>'ok']);
                    $sourceCheck=static fn()=>[];
                }elseif($case['provenance']==='synthetic_mutation'&&$case['evidence_origin']==='synthetic'){
                    $turn->bundle=MemoryReplayBundle::synthetic($case,$parent);
                    if($turn->bundle===null)return ['reason'=>'sources_changed','usage_id'=>null,'total_ms'=>0,'result'=>null,'cost_microrub'=>null];
                    $sourceCheck=static fn()=>[];
                }else{
                    $turn->bundle=(new MemoryVerifierSources($db))->replay($case);
                    if($turn->bundle===null)return ['reason'=>'sources_changed','usage_id'=>null,'total_ms'=>0,'result'=>null,'cost_microrub'=>null];
                }
                return (new MemoryReplyVerifier())->verify($turn,$case['draft'],$purpose,$provider,$db,$sourceCheck);
            }finally{$db->close();}
        });
    }

    private static function holdoutSeal(array $manifest):string {
        return hash('sha256',json_encode([$manifest['dataset_version'],$manifest['sha256']['cases.jsonl'],
            $manifest['sha256']['labels.jsonl'],$manifest['split']['holdout']],JSON_THROW_ON_ERROR));
    }

    private function interval(int $hits,int $total):array
    {
        if(!$total)return [];$p=$hits/$total;$z=1.96;$d=1+$z*$z/$total;
        $center=($p+$z*$z/(2*$total))/$d;$half=$z*sqrt($p*(1-$p)/$total+$z*$z/(4*$total*$total))/$d;
        return [round(max(0,$center-$half),4),round(min(1,$center+$half),4)];
    }
}
