<?php
namespace LLM;

use Domain\LlmUsage;

/** One shared UTC-month wallet for pilot and shadow. Unknown/inflight reservations never expire. */
final class MemoryVerifierLedger
{
    public function __construct(private MemoryVerifierDatabase $db){}

    public function reserve(string $attempt,string $purpose,MemoryVerifierProfile $profile,?string $month=null):string
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$attempt)||!in_array($purpose,['pilot','shadow','dev_v2','hold_v2','dev_v3','hold_v3','probe_v3'],true))return 'budget_unavailable';
        $month??=gmdate('Y-m-01');
        if(!preg_match('/^20\d\d-(?:0[1-9]|1[0-2])-01$/D',$month))return 'budget_unavailable';
        try{return $this->db->transaction(function()use($attempt,$purpose,$profile,$month){
            if($this->db->run('SELECT attempt_id FROM llm_memory_verifier_attempts WHERE attempt_id=? FOR UPDATE NOWAIT',[$attempt]))return 'duplicate_attempt';
            $rows=$this->db->run('SELECT * FROM llm_memory_verifier_months WHERE month=? FOR UPDATE NOWAIT',[$month]);
            if(!$rows){$this->db->run('INSERT INTO llm_memory_verifier_months(month,limit_microrub,profile_hash) VALUES(?,?,?)',[$month,$profile->limit,$profile->hash]);
                $row=['limit_microrub'=>$profile->limit,'settled_microrub'=>0,'reserved_microrub'=>0,'blocked'=>0,'profile_hash'=>$profile->hash];
            }else{$row=$rows[0];}
            if(in_array($purpose,['dev_v3','hold_v3','probe_v3'],true)){
                $approval=(new MemoryVerifierFinalPilot($this->db))->admit($profile,$purpose,$row,$month);if($approval!=='approved')return $approval;
            }elseif(in_array($purpose,['dev_v2','hold_v2'],true)){
                $approval=(new MemoryVerifierPilotBatch($this->db))->admit($profile,$purpose,$row,$month);if($approval!=='approved')return $approval;
            }elseif($row['profile_hash']!==$profile->hash)return 'price_unknown';
            if((int)$row['blocked'])return 'budget_unavailable';
            $health=$this->db->run("SELECT r.reason FROM llm_memory_verifier_results r JOIN llm_memory_verifier_attempts a ON a.attempt_id=r.attempt_id WHERE a.month=? AND a.usage_id IS NOT NULL ORDER BY r.created_at DESC LIMIT 20",[$month]);
            if(!in_array($purpose,['dev_v2','hold_v2','dev_v3','hold_v3','probe_v3'],true)&&count($health)===20&&count(array_filter($health,static fn($r)=>in_array($r['reason'],['timeout','invalid_result'],true)))>2)return 'verifier_unhealthy';
            $limit=min((int)$row['limit_microrub'],$profile->limit);
            if((int)$row['settled_microrub']+(int)$row['reserved_microrub']+$profile->reservation>$limit)return 'budget_exhausted';
            if ($purpose === 'pilot' && (int)$this->db->run("SELECT COUNT(*) n FROM llm_memory_verifier_attempts WHERE purpose='pilot' AND month=? AND state<>'cancelled'",[$month])[0]['n'] >= 60) return 'pilot_limit';
            $p=$profile->value;
            $this->db->run('INSERT INTO llm_memory_verifier_attempts(attempt_id,month,purpose,model,endpoint,price_revision,profile_hash,input_rate,output_rate,output_cap,reservation_microrub,state) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',
                [$attempt,$month,$purpose,$p['model'],$p['endpoint'],$p['price_revision'],$profile->hash,$p['input_rate'],$p['output_rate'],$profile->outputCap,$profile->reservation,'reserved']);
            $this->db->run('UPDATE llm_memory_verifier_months SET limit_microrub=?,reserved_microrub=reserved_microrub+? WHERE month=?',[$limit,$profile->reservation,$month]);
            return 'reserved';
        });}catch(\Throwable $e){return 'budget_unavailable';}
    }

    /** Receipt must exist durably BEFORE HTTP. Failure => no HTTP and no budget release. */
    public function start(string $attempt,?MemoryVerifierProfile $profile=null):?int
    {
        try{return $this->db->transaction(function()use($attempt,$profile){
            $row=$this->db->run('SELECT * FROM llm_memory_verifier_attempts WHERE attempt_id=? FOR UPDATE NOWAIT',[$attempt])[0]??null;
            if(!$row||$row['state']!=='reserved')return null;
            $month=$this->db->run('SELECT * FROM llm_memory_verifier_months WHERE month=? FOR UPDATE NOWAIT',[$row['month']])[0]??null;
            $limit=min((int)($month['limit_microrub']??0),$profile?->limit??500000000);
            if(!$month||(int)$month['blocked']||($profile!==null&&$row['profile_hash']!==$profile->hash)
                ||(int)$month['settled_microrub']+(int)$month['reserved_microrub']>$limit)return null;
            if(in_array($row['purpose'],['dev_v3','hold_v3','probe_v3'],true)&&!(new MemoryVerifierFinalPilot($this->db))->spendReady($row['month'],(int)$month['settled_microrub']))return null;
            $this->db->run('UPDATE llm_memory_verifier_months SET limit_microrub=? WHERE month=?',[$limit,$row['month']]);
            $id=LlmUsage::openMemoryVerification($this->db,$row['model']);
            if($id<1)throw new \RuntimeException('budget_unavailable');
            $this->db->run("UPDATE llm_memory_verifier_attempts SET state='inflight',usage_id=?,updated_at=UTC_TIMESTAMP(6) WHERE attempt_id=?",[$id,$attempt]);return $id;
        });}catch(\Throwable $e){return null;}
    }

    /** Only a reserved attempt, proven not started by the state machine, can be returned. */
    public function cancel(string $attempt):bool
    {
        try{return $this->db->transaction(function()use($attempt){
            $row=$this->db->run('SELECT * FROM llm_memory_verifier_attempts WHERE attempt_id=? FOR UPDATE NOWAIT',[$attempt])[0]??null;
            if(!$row||$row['state']!=='reserved')return false;
            $this->db->run("UPDATE llm_memory_verifier_attempts SET state='cancelled',updated_at=UTC_TIMESTAMP(6) WHERE attempt_id=?",[$attempt]);
            $this->db->run('UPDATE llm_memory_verifier_months SET reserved_microrub=reserved_microrub-? WHERE month=?',[(int)$row['reservation_microrub'],$row['month']]);return true;
        });}catch(\Throwable $e){return false;}
    }

    public function settle(string $attempt,array $measurement,bool $profileMismatch=false,bool $forceBlock=false):array
    {
        try{return $this->db->transaction(function()use($attempt,$measurement,$profileMismatch,$forceBlock){
            $row=$this->db->run('SELECT * FROM llm_memory_verifier_attempts WHERE attempt_id=? FOR UPDATE NOWAIT',[$attempt])[0]??null;
            if(!$row)return ['state'=>'unknown','cost_microrub'=>null];
            if($row['state']!=='inflight')return ['state'=>$row['state'],'cost_microrub'=>$row['cost_microrub']===null?null:(int)$row['cost_microrub']];
            $input=$measurement['input_tokens']??null;$output=$measurement['output_tokens']??null;
            // Error responses/timeouts cannot prove billing completeness, even with partial usage.
            $known=!$profileMismatch&&in_array($measurement['status']??'',['ok','truncated'],true)&&is_int($input)&&is_int($output)&&$input>=0&&$output>=0
                &&$input<=999999999999&&$output<=999999999999;
            $cost=$known?$input*(int)$row['input_rate']+$output*(int)$row['output_rate']:null;
            LlmUsage::finishMemoryVerification($this->db,(int)$row['usage_id'],$measurement,$cost);
            $state=$known?'settled':'unknown';
            $this->db->run('UPDATE llm_memory_verifier_attempts SET state=?,input_tokens=?,output_tokens=?,cost_microrub=?,updated_at=UTC_TIMESTAMP(6) WHERE attempt_id=?',[$state,$input,$output,$cost,$attempt]);
            $block=(int)($forceBlock||$profileMismatch||(is_int($input)&&$input>MemoryVerifierProfile::INPUT_CAP)||(is_int($output)&&$output>(int)$row['output_cap'])||($known&&$cost>(int)$row['reservation_microrub']));
            if($known){
                $this->db->run('UPDATE llm_memory_verifier_months SET reserved_microrub=reserved_microrub-?,settled_microrub=settled_microrub+?,blocked=GREATEST(blocked,?) WHERE month=?',[(int)$row['reservation_microrub'],$cost,$block,$row['month']]);
            } elseif ($block) {
                $this->db->run('UPDATE llm_memory_verifier_months SET blocked=1 WHERE month=?',[$row['month']]);
            }
            if($block)$state='cap_exceeded';
            return ['state'=>$state,'cost_microrub'=>$cost];
        });}catch(\Throwable $e){return ['state'=>'unknown','cost_microrub'=>null];}
    }
    /**
     * Explicit CLI restart of the single pre-v2 identity pilot, authorized separately by the operator.
     * Unknown charge and its entire reservation remain held. Never used by automatic admission.
     */
    public function resumeLegacyIdentityPilot(string $attempt,MemoryVerifierProfile $profile):bool
    {
        if(PHP_SAPI!=='cli'||!preg_match('/^[a-f0-9]{32}$/D',$attempt))return false;
        try{return $this->db->transaction(function()use($attempt,$profile){
            $row=$this->db->run('SELECT * FROM llm_memory_verifier_attempts WHERE attempt_id=? FOR UPDATE NOWAIT',[$attempt])[0]??null;
            if(!$row||$row['purpose']!=='pilot'||$row['state']!=='unknown'||$row['profile_hash']!==$profile->hash||!$row['usage_id'])return false;
            $results=$this->db->run('SELECT turn_id,reason,metadata FROM llm_memory_verifier_results WHERE attempt_id=? FOR UPDATE NOWAIT',[$attempt]);
            if(count($results)!==1)return false;$result=$results[0];$meta=json_decode($result['metadata'],true,32,JSON_THROW_ON_ERROR);
            if($result['reason']!=='cap_exceeded'||isset($meta['identity_revision'])||isset($meta['legacy_pilot_resume'])
                ||($meta['model']??'')!==$profile->value['model']||($meta['endpoint']??'')!==$profile->value['endpoint'])return false;
            $month=$this->db->run('SELECT * FROM llm_memory_verifier_months WHERE month=? FOR UPDATE NOWAIT',[$row['month']])[0]??null;
            if(!$month||(int)$month['blocked']!==1||$month['profile_hash']!==$profile->hash
                ||(int)$month['reserved_microrub']!==(int)$row['reservation_microrub']
                ||(int)$month['settled_microrub']+(int)$month['reserved_microrub']>min($profile->limit,(int)$month['limit_microrub'])
                ||(int)$this->db->run('SELECT COUNT(*) n FROM llm_memory_verifier_attempts WHERE month=?',[$row['month']])[0]['n']!==1)return false;
            $usage=$this->db->run("SELECT * FROM llm_usage WHERE id=? AND task='memory_reply_verify' FOR UPDATE NOWAIT",[(int)$row['usage_id']])[0]??null;
            if(!$usage||$usage['status']!=='ok'||$row['input_tokens']===null||$row['output_tokens']===null
                ||$usage['input_tokens']===null||$usage['output_tokens']===null||$usage['total_tokens']===null)return false;
            $input=(int)$row['input_tokens'];$output=(int)$row['output_tokens'];
            if($input<0||$output<0||$input>MemoryVerifierProfile::INPUT_CAP||$output>MemoryVerifierProfile::OUTPUT_CAP
                ||(int)$usage['input_tokens']!==$input||(int)$usage['output_tokens']!==$output||(int)$usage['total_tokens']!==$input+$output)return false;
            $meta['legacy_pilot_resume']=['code'=>'explicit_identity_v2_retry','identity_hash'=>$profile->identityHash,
                'reservation_retained_microrub'=>(int)$row['reservation_microrub'],'charge_remains_unknown'=>true];
            $this->db->run('UPDATE llm_memory_verifier_results SET metadata=? WHERE turn_id=?',[json_encode($meta,JSON_THROW_ON_ERROR),$result['turn_id']]);
            $this->db->run('UPDATE llm_memory_verifier_months SET blocked=0 WHERE month=?',[$row['month']]);
            return true;
        });}catch(\Throwable $e){return false;}
    }

    /** Explicit one-shot repair of the two interrupted pilot attempts; all unknown money remains held. */
    public function resumeClarifiedIdentityPilot(string $attempt,MemoryVerifierProfile $profile,array $proof):bool
    {
        $p=$profile->value;
        if(PHP_SAPI!=='cli'||!preg_match('/^[a-f0-9]{32}$/D',$attempt)
            ||[$p['model'],$p['endpoint'],$p['response_model'],$p['response_provider']]!==
              ['google/gemini-3.5-flash-lite','google-ai-studio','gemini-3.5-flash-lite','Google AI Studio'])return false;
        try{return $this->db->transaction(function()use($attempt,$profile,$proof){
            $setting=$this->db->run("SELECT value FROM site_options WHERE key_name='ai_memory_verifier_profile' FOR UPDATE NOWAIT")[0]['value']??'';
            $fresh=MemoryVerifierProfile::fromJson($setting);
            if(!$fresh||$fresh->hash!==$profile->hash||$fresh->identityHash!==$profile->identityHash||$fresh->limit!==$profile->limit)return false;
            $target=$this->db->run('SELECT month FROM llm_memory_verifier_attempts WHERE attempt_id=? FOR UPDATE NOWAIT',[$attempt])[0]??null;
            if(!$target)return false;
            $rows=$this->db->run('SELECT * FROM llm_memory_verifier_attempts WHERE month=? ORDER BY usage_id FOR UPDATE NOWAIT',[$target['month']]);
            if(count($rows)!==2||$rows[1]['attempt_id']!==$attempt||(int)$rows[0]['usage_id']>=(int)$rows[1]['usage_id'])return false;
            $held=0;$latest=null;
            foreach($rows as$index=>$row){
                if($row['purpose']!=='pilot'||$row['state']!=='unknown'||$row['profile_hash']!==$profile->hash
                    ||$row['cost_microrub']!==null||(int)$row['reservation_microrub']!==MemoryVerifierProfile::RESERVATION)return false;
                $results=$this->db->run('SELECT turn_id,reason,metadata FROM llm_memory_verifier_results WHERE attempt_id=? FOR UPDATE NOWAIT',[$row['attempt_id']]);
                if(count($results)!==1)return false;$result=$results[0];$meta=json_decode($result['metadata'],true,32,JSON_THROW_ON_ERROR);
                if(($meta['model']??'')!==$profile->value['model']||($meta['endpoint']??'')!==$profile->value['endpoint'])return false;
                if($index===0){
                    if($result['reason']!=='cap_exceeded'||isset($meta['identity_revision'])
                        ||($meta['legacy_pilot_resume']['code']??'')!=='explicit_identity_v2_retry')return false;
                }else{
                    if($result['reason']!=='identity_mismatch'||($meta['identity_revision']??'')!==MemoryVerifierIdentity::VERSION
                        ||($meta['identity_status']??'')!=='mismatch'||isset($meta['identity_pilot_resume'])
                        ||($meta['expected_response_model']??'')!=='Google: Gemini 3.5 Flash Lite'
                        ||($meta['expected_response_provider']??'')!=='Google AI Studio'
                        ||!is_int($meta['total_ms']??null)||$meta['total_ms']<0||$meta['total_ms']>5000
                        ||!MemoryVerifierIdentity::inspect($profile,['model'=>$meta['actual_model']??null,'provider'=>$meta['actual_provider']??null])['matched'])return false;
                    $latest=[$result,$meta];
                }
                $usage=$this->db->run("SELECT * FROM llm_usage WHERE id=? AND task='memory_reply_verify' FOR UPDATE NOWAIT",[(int)$row['usage_id']])[0]??null;
                if(!$usage||$usage['status']!=='ok'||$usage['duration_ms']===null||(int)$usage['duration_ms']<0||(int)$usage['duration_ms']>5000
                    ||$row['input_tokens']===null||$row['output_tokens']===null||$usage['input_tokens']===null||$usage['output_tokens']===null||$usage['total_tokens']===null)return false;
                $in=(int)$row['input_tokens'];$out=(int)$row['output_tokens'];
                if($in<0||$out<0||$in>MemoryVerifierProfile::INPUT_CAP||$out>MemoryVerifierProfile::OUTPUT_CAP
                    ||(int)$usage['input_tokens']!==$in||(int)$usage['output_tokens']!==$out||(int)$usage['total_tokens']!==$in+$out)return false;
                if($index===1&&(($proof['http']??0)!==200||($proof['curl_errno']??-1)!==0||($proof['finish_reason']??'')!=='stop'
                    ||($proof['input_tokens']??null)!==$in||($proof['output_tokens']??null)!==$out||($proof['total_tokens']??null)!==$in+$out
                    ||!array_key_exists('reasoning_tokens',$proof)||!in_array($proof['reasoning_tokens'],[null,0],true)
                    ||($proof['reasoning_content_present']??null)!==false||($proof['tools_present']??null)!==false))return false;
                $held+=(int)$row['reservation_microrub'];
            }
            $month=$this->db->run('SELECT * FROM llm_memory_verifier_months WHERE month=? FOR UPDATE NOWAIT',[$target['month']])[0]??null;
            if(!$month||(int)$month['blocked']!==1||$month['profile_hash']!==$profile->hash||(int)$month['settled_microrub']!==0
                ||(int)$month['reserved_microrub']!==$held||$held>min($profile->limit,(int)$month['limit_microrub']))return false;
            [$result,$meta]=$latest;
            $meta['identity_pilot_resume']=['reason'=>'identity mismatch: эталон уточнён оркестратором','identity_hash'=>$profile->identityHash,
                'reservation_retained_microrub'=>$held,'charge_remains_unknown'=>true];
            $this->db->run('UPDATE llm_memory_verifier_results SET metadata=? WHERE turn_id=?',[json_encode($meta,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$result['turn_id']]);
            $this->db->run('UPDATE llm_memory_verifier_months SET blocked=0 WHERE month=?',[$target['month']]);
            return true;
        });}catch(\Throwable $e){return false;}
    }

}
