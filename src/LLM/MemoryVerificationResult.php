<?php
namespace LLM;

/** Wire v2 quotes are ephemeral; normalized results contain only server-computed codepoint ranges. */
final class MemoryVerificationResult
{
    public const VERSION='memory-verdict-v2';
    public const LABELS=['supported','unsupported','contradicted','uncertain','out_of_scope'];
    public const REASONS=['ok','missing_evidence','source_conflict','misattribution','time_conflict'];
    public const INVALID=['finish_length','finish_reason','response_too_large','invalid_json','duplicate_fields','root_type','missing_fields','extra_fields',
        'invalid_verdict','invalid_coverage','claims_type','too_many_claims','claim_fields','invalid_quote','quote_not_found','quote_ambiguous','claim_overlap',
        'invalid_type','invalid_label','invalid_reason','refs_type','too_many_refs','duplicate_ref','unknown_ref','unsupported_support','reason_mismatch',
        'unsupported_coverage','missing_verdict_claim','coverage_conflict','tools','response_envelope'];

    public static function parse(string $json,string $finish,string $draft,array $sources,string $completeness):?array
    {return self::validate($json,$finish,$draft,$sources,$completeness)['result'];}

    public static function validate(string $json,string $finish,string $draft,array $sources,string $completeness):array
    {
        $no=static fn(string $code)=>['result'=>null,'invalid_code'=>$code];
        if($finish==='length')return $no('finish_length');
        if($finish!=='stop')return $no('finish_reason');
        if(strlen($json)>16384)return $no('response_too_large');
        try{$v=json_decode($json,false,16,JSON_THROW_ON_ERROR);}catch(\Throwable $e){return $no('invalid_json');}
        if(!self::uniqueKeys($json))return $no('duplicate_fields');
        if(!is_object($v))return $no('root_type');
        $keys=array_keys(get_object_vars($v));
        if(array_diff($keys,['verdict','coverage','claims']))return $no('extra_fields');
        if(array_diff(['verdict','coverage','claims'],$keys))return $no('missing_fields');
        if(!in_array($v->verdict,self::LABELS,true))return $no('invalid_verdict');
        if(!in_array($v->coverage,['complete','partial','none'],true))return $no('invalid_coverage');
        if(!is_array($v->claims))return $no('claims_type');
        if(count($v->claims)>3)return $no('too_many_claims');
        $refs=[];foreach($sources as$s)$refs[$s['ref']]=(bool)$s['independent'];
        $end=0;$allSupported=true;$claims=[];
        foreach($v->claims as$c){
            if(!is_object($c)||!self::fields(get_object_vars($c),['quote','type','label','refs','reason']))return $no('claim_fields');
            if(!is_string($c->quote)||trim($c->quote)==='')return $no('invalid_quote');
            $start=mb_strpos($draft,$c->quote);if($start===false)return $no('quote_not_found');
            if(mb_strpos($draft,$c->quote,$start+1)!==false)return $no('quote_ambiguous');
            if($start<$end)return $no('claim_overlap');
            if(!in_array($c->type,['past_event','personal_fact'],true))return $no('invalid_type');
            if(!in_array($c->label,self::LABELS,true))return $no('invalid_label');
            if(!in_array($c->reason,self::REASONS,true))return $no('invalid_reason');
            if(!is_array($c->refs))return $no('refs_type');
            if(count($c->refs)>6)return $no('too_many_refs');
            $seen=[];$independent=false;
            foreach($c->refs as$r){
                if(!is_string($r)||!preg_match('/^S[1-6]$/D',$r)||!array_key_exists($r,$refs))return $no('unknown_ref');
                if(isset($seen[$r]))return $no('duplicate_ref');$seen[$r]=true;$independent=$independent||$refs[$r];
            }
            if($c->label==='supported'&&!$independent)return $no('unsupported_support');
            if(($c->label==='supported'&&$c->reason!=='ok')||($c->label==='unsupported'&&$c->reason!=='missing_evidence')
                ||($c->label==='contradicted'&&(!$c->refs||!in_array($c->reason,['source_conflict','misattribution','time_conflict'],true))))return $no('reason_mismatch');
            if($v->verdict==='supported'&&trim(mb_substr($draft,$end,$start-$end))!=='')return $no('unsupported_coverage');
            $end=$start+mb_strlen($c->quote);$allSupported=$allSupported&&$c->label==='supported';
            $claims[]=['start'=>$start,'end'=>$end,'type'=>$c->type,'label'=>$c->label,'refs'=>$c->refs,'reason'=>$c->reason];
        }
        if($v->verdict==='supported'&&($v->coverage!=='complete'||!$claims||!$allSupported||$completeness!=='complete'||trim(mb_substr($draft,$end))!==''))return $no('unsupported_coverage');
        if(in_array($v->verdict,['unsupported','contradicted'],true)&&!in_array($v->verdict,array_column($claims,'label'),true))return $no('missing_verdict_claim');
        if($v->coverage==='none'&&$claims)return $no('coverage_conflict');
        return ['result'=>['verdict'=>$v->verdict,'coverage'=>$v->coverage,'claims'=>$claims],'invalid_code'=>''];
    }

    public static function schema():array
    {
        $string=static fn(array $enum)=>['type'=>'string','enum'=>$enum];
        return ['type'=>'object','additionalProperties'=>false,'required'=>['verdict','coverage','claims'],'properties'=>[
            'verdict'=>$string(self::LABELS),'coverage'=>$string(['complete','partial','none']),
            'claims'=>['type'=>'array','maxItems'=>3,'items'=>['type'=>'object','additionalProperties'=>false,
                'required'=>['quote','type','label','refs','reason'],'properties'=>['quote'=>['type'=>'string','minLength'=>1],
                    'type'=>$string(['past_event','personal_fact']),'label'=>$string(self::LABELS),
                    'refs'=>['type'=>'array','maxItems'=>6,'items'=>$string(['S1','S2','S3','S4','S5','S6'])],'reason'=>$string(self::REASONS)]]]]];
    }

    /** JSON already passed the grammar decoder. Scan quoted tokens separately from structural punctuation. */
    private static function uniqueKeys(string $json):bool
    {
        $stack=[];$len=strlen($json);
        for($i=0;$i<$len;$i++){
            $ch=$json[$i];
            if($ch==='{'||$ch==='['){$stack[]=['object'=>$ch==='{','keys'=>[]];continue;}
            if($ch==='}'||$ch===']'){array_pop($stack);continue;}
            if($ch!=='"')continue;
            $start=$i++;
            while($i<$len){if($json[$i]==='\\'){$i+=2;continue;}if($json[$i]==='"')break;$i++;}
            $after=$i+1;while($after<$len&&ctype_space($json[$after]))$after++;
            if(($json[$after]??'')!==':')continue;
            $key=json_decode(substr($json,$start,$i-$start+1),true,2,JSON_THROW_ON_ERROR);$top=count($stack)-1;
            if($top<0||!$stack[$top]['object']||isset($stack[$top]['keys'][$key]))return false;
            $stack[$top]['keys'][$key]=true;
        }
        return true;
    }
    private static function fields(array $row,array $fields):bool{return count($row)===count($fields)&&!array_diff($fields,array_keys($row));}
}
