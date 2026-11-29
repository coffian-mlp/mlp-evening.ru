<?php
namespace LLM;

/** Explicitly approved v2 comparison; immutable control receipts share the existing monthly wallet. */
final class MemoryVerifierFinalPilot
{
    public const VERSION='mlp482-comparison-v3';
    public function __construct(private MemoryVerifierDatabase $db){}
    public const SETTLED_LIMIT=25000000;
    private static function id(string $kind,string $key):string{return substr(hash('sha256',($kind==='holdout'?MemoryVerifierPilotBatch::VERSION:self::VERSION).':'.$kind.':'.$key),0,32);}

    public function approve(array $profiles,string $seal,?string $month=null):bool
    {
        $month??=gmdate('Y-m-01');
        if(PHP_SAPI!=='cli'||count($profiles)!==2||!preg_match('/^[a-f0-9]{64}$/D',$seal)||!preg_match('/^20\d\d-\d\d-01$/D',$month))return false;
        $list=[];$models=[];
        foreach($profiles as$p){
            if(!$p instanceof MemoryVerifierProfile)return false;$v=$p->value;
            if(!self::profileAllowed($p)||isset($list[$p->hash]))return false;
            if($v['model']==='openai/gpt-4.1-mini'&&!$this->identityApproved($p,$month))return false;
            $models[]=$v['model'];
            $allowed=['provider','model','api_url','endpoint','currency','price_revision','input_rate','output_rate','cap_confirmed','price_confirmed','monthly_limit_microrub','response_model','response_provider','response_format','structured_confirmed','output_cap','prompt_revision'];
            $list[$p->hash]=['profile'=>array_intersect_key($v,array_flip($allowed)),'approval_hash'=>$p->approvalHash];
        }
        if(count(array_unique($models))!==2)return false;
        try{return $this->db->transaction(function()use($month,$seal,$list){
            $wallet=$this->db->run('SELECT * FROM llm_memory_verifier_months WHERE month=? FOR UPDATE NOWAIT',[$month])[0]??null;
            if(!$wallet||(int)$wallet['blocked']||(int)$wallet['limit_microrub']>500000000)return false;
            if(!$this->spendReady($month,(int)$wallet['settled_microrub']))return false;
            $id=self::id('approval',$month);
            if($this->db->run('SELECT attempt_id FROM llm_memory_verifier_attempts WHERE attempt_id=? FOR UPDATE NOWAIT',[$id]))return false;
            $data=['version'=>self::VERSION,'month'=>$month,'wallet_hash'=>$wallet['profile_hash'],'dataset_seal'=>$seal,'profiles'=>$list,'dev_limit'=>17,'hold_limit'=>30];
            $this->control($id,$month,'v3_gate','pilot_approval',$data);return true;
        });}catch(\Throwable $e){return false;}
    }

    /** A missing approval never rebuilds/reset quotas. */
    public function approval(string $month):?array
    {
        $id=self::id('approval',$month);
        $row=$this->db->run("SELECT a.profile_hash,r.metadata FROM llm_memory_verifier_attempts a JOIN llm_memory_verifier_results r ON r.attempt_id=a.attempt_id WHERE a.attempt_id=? AND a.purpose='v3_gate' AND r.reason='pilot_approval'",[$id])[0]??null;
        if(!$row)return null;
        $a=json_decode($row['metadata'],true,32,JSON_THROW_ON_ERROR);
        if(!is_array($a)||self::digest($a)!==$row['profile_hash']||($a['version']??'')!==self::VERSION||($a['month']??'')!==$month)return null;
        return $a;
    }

    public function begin(MemoryVerifierProfile $profile,string $part,string $seal):bool
    {
        if(PHP_SAPI!=='cli'||!in_array($part,['development','holdout'],true))return false;
        $month=gmdate('Y-m-01');
        try{return $this->db->transaction(function()use($profile,$part,$seal,$month){
            $a=$this->approval($month);if(!$a||$a['dataset_seal']!==$seal||!$this->approved($a,$profile))return false;
            if(!$this->walletReady($profile,$month,$part==='holdout'?30:1))return false;
            if($part==='holdout'){
                if($this->winner($month)!==$profile->hash)return false;
                if($this->holdoutUsed($seal))return false;
                $id=self::id('holdout',$seal);
                if($this->db->run('SELECT attempt_id FROM llm_memory_verifier_attempts WHERE attempt_id=? FOR UPDATE NOWAIT',[$id]))return false;
                $this->control($id,$month,'v3_hold','pilot_stage',['profile_hash'=>$profile->hash,'dataset_seal'=>$seal]);return true;
            }
            $id=self::id('stage',$month.':'.$profile->hash);
            if($this->db->run('SELECT attempt_id FROM llm_memory_verifier_attempts WHERE attempt_id=? FOR UPDATE NOWAIT',[$id]))return false;
            $this->control($id,$month,'v3_stage','pilot_stage',['profile_hash'=>$profile->hash,'approval_hash'=>$profile->approvalHash]);return true;
        });}catch(\Throwable $e){return false;}
    }

    public function choose(MemoryVerifierProfile $profile):bool
    {
        if(PHP_SAPI!=='cli')return false;$month=gmdate('Y-m-01');
        try{return $this->db->transaction(function()use($profile,$month){
            $a=$this->approval($month);if(!$a||!$this->approved($a,$profile)||$this->winner($month)!==null||!$this->walletReady($profile,$month,30))return false;
            foreach($a['profiles']as$hash=>$item){
                $rows=$this->db->run("SELECT a.state,a.usage_id,r.reason,r.metadata FROM llm_memory_verifier_attempts a LEFT JOIN llm_memory_verifier_results r ON r.attempt_id=a.attempt_id WHERE a.month=? AND a.purpose='dev_v3' AND a.profile_hash=? AND a.state<>'cancelled'",[$month,$hash]);
                if(count($rows)!==17)return false;$invalid=0;
                foreach($rows as$r){
                    $m=json_decode($r['metadata']??'null',true);
                    if(!in_array($r['state'],['settled','unknown'],true)||!$r['usage_id']||!is_array($m)||($m['schema_revision']??'')!==MemoryVerificationResult::VERSION||($m['prompt_revision']??'')!==MemoryVerificationInput::PROMPT_V3
                        ||!in_array($r['reason'],['ok','invalid_result','timeout'],true)||($m['total_ms']??5001)>5000)return false;
                    if($r['reason']!=='timeout'&&($m['identity_status']??'')!=='matched')return false;
                    if($r['reason']==='ok'&&!in_array($m['verdict']??'',MemoryVerificationResult::LABELS,true))return false;
                    if($hash===$profile->hash){
                        if(!in_array($r['reason'],['ok','invalid_result','timeout'],true)||($m['total_ms']??5001)>5000)return false;
                        $invalid+=(int)($r['reason']!=='ok');
                    }
                }
                if($hash===$profile->hash&&$invalid>1)return false;
            }
            $this->control(self::id('winner',$month),$month,'v3_final','pilot_winner',['profile_hash'=>$profile->hash,'approval_hash'=>$profile->approvalHash,'dataset_seal'=>$a['dataset_seal']]);return true;
        });}catch(\Throwable $e){return false;}
    }

    public function winner(string $month):?string
    {
        $id=self::id('winner',$month);
        $row=$this->db->run("SELECT a.profile_hash,r.metadata FROM llm_memory_verifier_attempts a JOIN llm_memory_verifier_results r ON r.attempt_id=a.attempt_id WHERE a.attempt_id=? AND a.purpose='v3_final' AND r.reason='pilot_winner'",[$id])[0]??null;
        if(!$row)return null;$m=json_decode($row['metadata'],true,16,JSON_THROW_ON_ERROR);
        return self::digest($m)===$row['profile_hash']?($m['profile_hash']??null):null;
    }

    /** Called inside the shared ledger mutex/transaction, before any HTTP or receipt. */
    public function admit(MemoryVerifierProfile $profile,string $purpose,array $wallet,string $month):string
    {
        if(PHP_SAPI!=='cli')return 'budget_unavailable';
        if(!self::profileAllowed($profile)||!$this->spendReady($month,(int)$wallet['settled_microrub'],1,$profile))return 'budget_exhausted';
        if($purpose==='probe_v3'){
            if($profile->value['model']!=='openai/gpt-4.1-mini')return 'price_unknown';
            return $this->db->run("SELECT attempt_id FROM llm_memory_verifier_attempts WHERE month=? AND purpose='probe_v3' AND state<>'cancelled'",[$month])?'pilot_limit':'approved';
        }
        $a=$this->approval($month);
        if(!$a||$wallet['profile_hash']!==$a['wallet_hash']||!$this->approved($a,$profile))return 'price_unknown';
        $stage=self::id('stage',$month.':'.$profile->hash);
        if(!$this->db->run("SELECT attempt_id FROM llm_memory_verifier_attempts WHERE attempt_id=? AND purpose='v3_stage'",[$stage]))return 'pilot_limit';
        if($purpose==='hold_v3'){
            if($this->winner($month)!==$profile->hash)return 'pilot_limit';
            $hold=self::id('holdout',$a['dataset_seal']);
            if(!$this->db->run("SELECT attempt_id FROM llm_memory_verifier_attempts WHERE attempt_id=? AND purpose='v3_hold'",[$hold]))return 'pilot_limit';
        }
        $n=(int)$this->db->run("SELECT COUNT(*) n FROM llm_memory_verifier_attempts WHERE month=? AND purpose=? AND profile_hash=? AND state<>'cancelled'",[$month,$purpose,$profile->hash])[0]['n'];
        if($n>=($purpose==='dev_v3'?17:30))return 'pilot_limit';
        $health=$this->db->run("SELECT r.reason FROM llm_memory_verifier_results r JOIN llm_memory_verifier_attempts a ON a.attempt_id=r.attempt_id WHERE a.month=? AND a.purpose IN ('dev_v3','hold_v3') AND a.profile_hash=? AND a.usage_id IS NOT NULL ORDER BY a.usage_id DESC LIMIT 20",[$month,$profile->hash]);
        if(count($health)===20&&count(array_filter($health,static fn($r)=>in_array($r['reason'],['timeout','invalid_result'],true)))>2)return 'verifier_unhealthy';
        return 'approved';
    }
    private function walletReady(MemoryVerifierProfile $p,string $month,int $slots):bool
    {
        $w=$this->db->run('SELECT * FROM llm_memory_verifier_months WHERE month=? FOR UPDATE NOWAIT',[$month])[0]??null;
        return $w&&(int)$w['blocked']===0&&$this->spendReady($month,(int)$w['settled_microrub'],$slots,$p)&&(int)$w['settled_microrub']+(int)$w['reserved_microrub']+$slots*$p->reservation<=min($p->limit,(int)$w['limit_microrub'],500000000);
    }
    private function approved(array $a,MemoryVerifierProfile $p):bool{return ($a['profiles'][$p->hash]['approval_hash']??'')===$p->approvalHash;}
    private function control(string $id,string $month,string $purpose,string $reason,array $data):void
    {
        $json=json_encode($data,JSON_THROW_ON_ERROR);$hash=self::digest($data);
        $this->db->run("INSERT INTO llm_memory_verifier_attempts(attempt_id,month,purpose,model,endpoint,price_revision,profile_hash,input_rate,output_rate,reservation_microrub,state,cost_microrub) VALUES(?,?,?,'pilot-comparison','pilot-control',?, ?,0,0,0,'settled',0)",[$id,$month,$purpose,self::VERSION,$hash]);
        $this->db->run('INSERT INTO llm_memory_verifier_results(turn_id,attempt_id,reason,metadata) VALUES(?,?,?,?)',[$id,$id,$reason,$json]);
    }
    private static function digest(array $data):string
    {
        $sort=static function(array $v)use(&$sort):array{if(!array_is_list($v))ksort($v);foreach($v as$k=>$x)if(is_array($x))$v[$k]=$sort($x);return $v;};
        return hash('sha256',json_encode($sort($data),JSON_THROW_ON_ERROR));
    }


    public static function profileAllowed(MemoryVerifierProfile $p):bool
    {
        $v=$p->value;
        if($p->outputCap!==1024||$p->promptRevision!==MemoryVerificationInput::PROMPT_V3||$v['response_format']!=='json_schema'||$p->cost(8192,1024)>1000000)return false;
        if($v['model']==='google/gemini-3.5-flash-lite')return [$v['endpoint'],$v['response_model'],$v['response_provider'],$v['input_rate'],$v['output_rate']]===['google-ai-studio','gemini-3.5-flash-lite','Google AI Studio',33,268];
        return $v['model']==='openai/gpt-4.1-mini'&&$v['endpoint']==='openai'&&$v['response_provider']==='OpenAI'&&in_array($v['response_model'],['openai/gpt-4.1-mini','gpt-4.1-mini'],true)&&$v['input_rate']===43&&$v['output_rate']===172;
    }

    /** Must run inside the shared ledger transaction. Pending attempts count at their full billed cap. */
    public function spendReady(string $month,int $settled,int $slots=0,?MemoryVerifierProfile $p=null):bool
    {
        $pending=(int)$this->db->run("SELECT COALESCE(SUM(8192*input_rate+output_cap*output_rate),0) n FROM llm_memory_verifier_attempts WHERE month=? AND state IN ('reserved','inflight')",[$month])[0]['n'];
        return $settled+$pending+($p?$slots*$p->cost(8192,$p->outputCap):0)<=self::SETTLED_LIMIT;
    }
    private function holdoutUsed(string $seal):bool
    {
        return (bool)$this->db->run("SELECT a.attempt_id FROM llm_memory_verifier_attempts a JOIN llm_memory_verifier_results r ON r.attempt_id=a.attempt_id WHERE a.purpose IN ('v2_hold','v3_hold') AND JSON_UNQUOTE(JSON_EXTRACT(r.metadata,'$.dataset_seal'))=?",[$seal]);
    }
    /** The synthetic probe is never retried, even when its charge remains unknown. */
    public function recordProbe(MemoryVerifierProfile $p,array $out):bool
    {
        if(PHP_SAPI!=='cli'||!self::profileAllowed($p)||$p->value['model']!=='openai/gpt-4.1-mini'||($out['reason']??'')!=='ok')return false;
        try{return $this->db->transaction(function()use($p,$out){
            $month=gmdate('Y-m-01');$id=self::id('probe',$month);
            if($this->db->run('SELECT attempt_id FROM llm_memory_verifier_attempts WHERE attempt_id=? FOR UPDATE NOWAIT',[$id]))return false;
            $rows=$this->db->run("SELECT a.*,r.reason,r.metadata FROM llm_memory_verifier_attempts a JOIN llm_memory_verifier_results r ON r.attempt_id=a.attempt_id WHERE a.month=? AND a.purpose='probe_v3' AND a.state<>'cancelled' FOR UPDATE NOWAIT",[$month]);
            if(count($rows)!==1)return false;$r=$rows[0];$m=json_decode($r['metadata'],true,32,JSON_THROW_ON_ERROR);
            if($r['attempt_id']!==($out['attempt_id']??'')||$r['profile_hash']!==$p->hash||$r['state']!=='settled'||$r['reason']!=='ok'||!$r['usage_id']||$r['cost_microrub']===null||($m['identity_status']??'')!=='matched'||($m['prompt_revision']??'')!==MemoryVerificationInput::PROMPT_V3||($m['total_ms']??5001)>5000)return false;
            $identity=MemoryVerifierProbe::identity($p,['model'=>$m['actual_model']??null,'provider'=>$m['actual_provider']??null]);if(!$identity['matched'])return false;
            $this->control($id,$month,'v3_probe','pilot_identity',['profile_hash'=>$p->hash,'usage_id'=>(int)$r['usage_id'],'wire_model'=>$identity['actual_model'],'wire_provider'=>$identity['actual_provider']]);return true;
        });}catch(\Throwable $e){return false;}
    }
    private function identityApproved(MemoryVerifierProfile $p,string $month):bool
    {
        $id=self::id('probe',$month);
        $r=$this->db->run("SELECT a.profile_hash,r.metadata FROM llm_memory_verifier_attempts a JOIN llm_memory_verifier_results r ON r.attempt_id=a.attempt_id WHERE a.attempt_id=? AND a.purpose='v3_probe' AND r.reason='pilot_identity'",[$id])[0]??null;
        if(!$r)return false;$m=json_decode($r['metadata'],true,16,JSON_THROW_ON_ERROR);
        return is_array($m)&&self::digest($m)===$r['profile_hash']&&($m['profile_hash']??'')===$p->hash&&($m['wire_model']??'')===$p->value['response_model']&&($m['wire_provider']??'')===$p->value['response_provider'];
    }
}
