<?php
namespace LLM;

use Domain\LlmUsage;

/** One shared UTC-month wallet for pilot and shadow. Unknown/inflight reservations never expire. */
final class MemoryVerifierLedger
{
    public function __construct(private MemoryVerifierDatabase $db){}

    public function reserve(string $attempt,string $purpose,MemoryVerifierProfile $profile,?string $month=null):string
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$attempt)||!in_array($purpose,['pilot','shadow'],true))return 'budget_unavailable';
        $month??=gmdate('Y-m-01');
        if(!preg_match('/^20\d\d-(?:0[1-9]|1[0-2])-01$/D',$month))return 'budget_unavailable';
        try{return $this->db->transaction(function()use($attempt,$purpose,$profile,$month){
            if($this->db->run('SELECT attempt_id FROM llm_memory_verifier_attempts WHERE attempt_id=? FOR UPDATE NOWAIT',[$attempt]))return 'duplicate_attempt';
            $rows=$this->db->run('SELECT * FROM llm_memory_verifier_months WHERE month=? FOR UPDATE NOWAIT',[$month]);
            if(!$rows){$this->db->run('INSERT INTO llm_memory_verifier_months(month,limit_microrub,profile_hash) VALUES(?,?,?)',[$month,$profile->limit,$profile->hash]);
                $row=['limit_microrub'=>$profile->limit,'settled_microrub'=>0,'reserved_microrub'=>0,'blocked'=>0,'profile_hash'=>$profile->hash];
            }else{$row=$rows[0];}
            if($row['profile_hash']!==$profile->hash)return 'price_unknown';
            if((int)$row['blocked'])return 'budget_unavailable';
            $health=$this->db->run("SELECT r.reason FROM llm_memory_verifier_results r JOIN llm_memory_verifier_attempts a ON a.attempt_id=r.attempt_id WHERE a.month=? AND a.usage_id IS NOT NULL ORDER BY r.created_at DESC LIMIT 20",[$month]);
            if(count($health)===20&&count(array_filter($health,static fn($r)=>in_array($r['reason'],['timeout','invalid_result'],true)))>2)return 'verifier_unhealthy';
            $limit=min((int)$row['limit_microrub'],$profile->limit);
            if((int)$row['settled_microrub']+(int)$row['reserved_microrub']+MemoryVerifierProfile::RESERVATION>$limit)return 'budget_exhausted';
            if ($purpose === 'pilot' && (int)$this->db->run("SELECT COUNT(*) n FROM llm_memory_verifier_attempts WHERE purpose='pilot' AND month=? AND state<>'cancelled'",[$month])[0]['n'] >= 60) return 'pilot_limit';
            $p=$profile->value;
            $this->db->run('INSERT INTO llm_memory_verifier_attempts(attempt_id,month,purpose,model,endpoint,price_revision,profile_hash,input_rate,output_rate,reservation_microrub,state) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
                [$attempt,$month,$purpose,$p['model'],$p['endpoint'],$p['price_revision'],$profile->hash,$p['input_rate'],$p['output_rate'],MemoryVerifierProfile::RESERVATION,'reserved']);
            $this->db->run('UPDATE llm_memory_verifier_months SET limit_microrub=?,reserved_microrub=reserved_microrub+? WHERE month=?',[$limit,MemoryVerifierProfile::RESERVATION,$month]);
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
            $block=(int)($forceBlock||$profileMismatch||(is_int($input)&&$input>MemoryVerifierProfile::INPUT_CAP)||(is_int($output)&&$output>MemoryVerifierProfile::OUTPUT_CAP)||($known&&$cost>(int)$row['reservation_microrub']));
            if($known){
                $this->db->run('UPDATE llm_memory_verifier_months SET reserved_microrub=reserved_microrub-?,settled_microrub=settled_microrub+?,blocked=GREATEST(blocked,?) WHERE month=?',[(int)$row['reservation_microrub'],$cost,$block,$row['month']]);
            } elseif ($block) {
                $this->db->run('UPDATE llm_memory_verifier_months SET blocked=1 WHERE month=?',[$row['month']]);
            }
            if($block)$state='cap_exceeded';
            return ['state'=>$state,'cost_microrub'=>$cost];
        });}catch(\Throwable $e){return ['state'=>'unknown','cost_microrub'=>null];}
    }
}
