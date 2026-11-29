<?php
namespace Domain;

use Infra\Database;
use LLM\MemoryVerificationPolicy;
use LLM\MemoryVerificationTurn;

/** Metadata-only append. No generic payload or exception text can enter this store. */
final class MemoryVerificationStore
{
    public function record(MemoryVerificationTurn $turn, string $reason, float $rulesMs): void
    {
        $bundle = $turn->bundle;
        if (!$bundle || !in_array($reason, MemoryVerificationPolicy::REASONS, true)) return;
        $path = in_array($turn->scope['path'] ?? '', ['worker','worker_mention','inline'], true) ? $turn->scope['path'] : 'unsupported';
        $ids = static function (array $values): string {
            return json_encode(array_slice(array_values(array_unique(array_filter(array_map('intval', $values), static fn($id) => $id > 0))), 0, 24), JSON_THROW_ON_ERROR);
        };
        $jobs = $ids($turn->scope['job_ids'] ?? []);
        $messages = $ids($turn->scope['source_message_ids'] ?? []);
        $sources = json_encode($bundle->sourceMetadata(), JSON_THROW_ON_ERROR);
        $complete = in_array($bundle->completeness, ['complete','partial','none','legacy_only'], true) ? $bundle->completeness : 'partial';
        $ms = max(0, min(100000, (int)ceil($rulesMs)));
        $version = MemoryVerificationPolicy::VERSION; $mode = $turn->mode === 'shadow' ? 'shadow' : 'observe'; $id = $turn->id;
        $stmt = Database::getInstance()->getConnection()->prepare('INSERT INTO llm_memory_verification_events (turn_id,policy_version,mode,reason,path,job_ids,source_message_ids,source_refs,completeness,rules_ms,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6))');
        $stmt->bind_param('sssssssssi', $id, $version, $mode, $reason, $path, $jobs, $messages, $sources, $complete, $ms);
        try { $stmt->execute(); } finally { $stmt->close(); }
    }

    /** Bounded retention, only this diagnostic table; never touches chat or source records. */
    public function purge(): void
    {
        Database::getInstance()->getConnection()->query("DELETE FROM llm_memory_verifier_attempts WHERE state IN ('settled','cancelled') AND purpose NOT IN ('v2_gate','v2_stage','v2_final','v2_hold','v3_gate','v3_stage','v3_final','v3_hold','v3_probe','probe_v3') AND updated_at < UTC_TIMESTAMP() - INTERVAL 90 DAY ORDER BY updated_at LIMIT 500");
        Database::getInstance()->getConnection()->query("DELETE FROM llm_memory_verifier_results WHERE reason NOT IN ('pilot_approval','pilot_stage','pilot_winner','pilot_identity') AND created_at < UTC_TIMESTAMP() - INTERVAL 30 DAY ORDER BY created_at LIMIT 1000");
        Database::getInstance()->getConnection()->query('DELETE FROM llm_memory_verification_events WHERE created_at < UTC_TIMESTAMP() - INTERVAL 30 DAY ORDER BY id LIMIT 1000');
    }
    /** Strict metadata allowlist: raw model output and input never reach this method's JSON. */
    public function recordVerifier(\LLM\MemoryVerifierDatabase $db,MemoryVerificationTurn $turn,array $out):void {
        $reason=in_array($out['reason']??'',\LLM\MemoryReplyVerifier::REASONS,true)?$out['reason']:'configuration';
        $meta=['prompt_revision'=>in_array($out['prompt_revision']??'',[\LLM\MemoryVerificationInput::PROMPT,\LLM\MemoryVerificationInput::PROMPT_V3],true)?$out['prompt_revision']:\LLM\MemoryVerificationInput::PROMPT,'schema_revision'=>\LLM\MemoryVerificationResult::VERSION,'provider'=>'routerai'];
        foreach(['model','endpoint']as$key){$v=$out[$key]??'';$meta[$key]=is_string($v)&&preg_match('~^[A-Za-z0-9_./:@-]{1,120}$~D',$v)?$v:'';}
        foreach(['usage_id','input_tokens','output_tokens','reservation_microrub','cost_microrub','total_ms','http_ms','prepare_ms','reserve_ms','settle_ms']as$key){
            $v=$out[$key]??null;$meta[$key]=is_int($v)&&$v>=0?$v:null;
        }
        foreach(['actual_model','actual_provider','resolved_endpoint','expected_response_model','expected_response_provider']as$key)$meta[$key]=\LLM\MemoryVerifierIdentity::value($out[$key]??null);
        $meta['identity_revision']=\LLM\MemoryVerifierIdentity::VERSION;
        $meta['identity_status']=in_array($out['identity_status']??'',['not_checked','matched','mismatch'],true)?$out['identity_status']:'not_checked';
        $meta['invalid_code']=in_array($out['invalid_code']??'',\LLM\MemoryVerificationResult::INVALID,true)?$out['invalid_code']:'';
        $meta['financial_state']=in_array($out['financial_state']??'',['none','reserved','inflight','settled','unknown','cancelled','cap_exceeded'],true)?$out['financial_state']:'unknown';
        $meta['month']=is_string($out['month']??null)&&preg_match('/^20[0-9]{2}-[0-9]{2}-01$/D',$out['month'])?$out['month']:'';
        $meta['input_completeness']=in_array($out['input_completeness']??'',['complete','partial','none','legacy_only'],true)?$out['input_completeness']:'none';
        $meta['verifier_sources']=[];
        foreach(array_slice($out['verifier_sources']??[],0,6)as$s){
            if(!is_array($s)||!preg_match('/^S[1-6]$/D',$s['ref']??'')||!in_array($s['type']??'',['chat','memory','summary','return'],true)||(int)($s['id']??0)<1)continue;
            $meta['verifier_sources'][]=['ref'=>$s['ref'],'type'=>$s['type'],'id'=>(int)$s['id'],'revision'=>max(0,(int)($s['revision']??0)),
                'signature'=>is_string($s['signature']??null)&&preg_match('/^[a-f0-9]{64}$/D',$s['signature'])?$s['signature']:''];
        }
        $meta['labels']=[];$meta['coverage']='none';$meta['verdict']=null;
        $result=$out['result']??null;
        if(is_array($result)&&in_array($result['verdict']??'',\LLM\MemoryVerificationResult::LABELS,true)){
            $meta['verdict']=$result['verdict'];$meta['coverage']=in_array($result['coverage']??'',['complete','partial','none'],true)?$result['coverage']:'none';
            foreach(array_slice($result['claims']??[],0,3)as$c){
                if(!is_array($c)||!in_array($c['label']??'',\LLM\MemoryVerificationResult::LABELS,true)||!in_array($c['reason']??'',\LLM\MemoryVerificationResult::REASONS,true))continue;
                $meta['labels'][]=['label'=>$c['label'],'reason'=>$c['reason'],
                    'start'=>max(0,(int)($c['start']??0)),'end'=>max(0,(int)($c['end']??0)),
                    'type'=>($c['type']??'')==='personal_fact'?'personal_fact':'past_event',
                    'refs'=>array_values(array_filter(array_slice($c['refs']??[],0,6),static fn($r)=>is_string($r)&&preg_match('/^S[1-6]$/D',$r)))];
            }
        }
        $id=$turn->id;$attempt=$out['attempt_id']??null;
        if(!is_string($attempt)||!preg_match('/^[a-f0-9]{32}$/D',$attempt))$attempt=null;
        $db->run('INSERT INTO llm_memory_verifier_results(turn_id,attempt_id,reason,metadata) VALUES(?,?,?,?)',[$id,$attempt,$reason,json_encode($meta,JSON_THROW_ON_ERROR)]);
        $bundle=$turn->bundle;$path=$turn->scope['path']??'';
        if(!in_array($path,['worker','worker_mention','inline'],true))$path='unsupported';
        $ids=static fn($v)=>json_encode(array_slice(array_values(array_filter(array_unique(array_map('intval',$v)),static fn($n)=>$n>0)),0,24),JSON_THROW_ON_ERROR);
        $eligibility=in_array($turn->eligibilityReason,MemoryVerificationPolicy::REASONS,true)?$turn->eligibilityReason:'observation_error';
        $db->run('INSERT INTO llm_memory_verification_events(turn_id,policy_version,mode,reason,path,job_ids,source_message_ids,source_refs,completeness,rules_ms) VALUES(?,?,?,?,?,?,?,?,?,?)',
            [$id,MemoryVerificationPolicy::VERSION,$turn->mode==='shadow'?'shadow':'observe',$eligibility,$path,
                $ids($turn->scope['job_ids']??[]),$ids($turn->scope['source_message_ids']??[]),json_encode($bundle?->sourceMetadata()??[],JSON_THROW_ON_ERROR),
                in_array($bundle?->completeness,['complete','partial','none','legacy_only'],true)?$bundle->completeness:'none',max(0,min(100000,$turn->rulesMs))]);
    }

}
