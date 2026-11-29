<?php
namespace LLM;

/** Schema v1: Unicode codepoint ranges in the pseudonymized, action-free draft. */
final class MemoryVerificationResult
{
    public const VERSION = 'memory-verdict-v1';
    public const LABELS = ['supported','unsupported','contradicted','uncertain','out_of_scope'];
    public const REASONS = ['ok','missing_evidence','source_conflict','misattribution','time_conflict'];

    public static function parse(string $json, string $finish, string $draft, array $sources, string $completeness): ?array
    {
        if ($finish !== 'stop' || strlen($json)>16384) return null;
        try { $v=json_decode($json,true,16,JSON_THROW_ON_ERROR); } catch (\Throwable $e) { return null; }
        if (!is_array($v) || !self::fields($v,['verdict','coverage','claims'])
            || !in_array($v['verdict'],self::LABELS,true) || !in_array($v['coverage'],['complete','partial','none'],true)
            || !is_array($v['claims']) || !array_is_list($v['claims']) || count($v['claims'])>3) return null;
        preg_match_all('/"(verdict|coverage|claims|start|end|type|label|refs|reason)"\\s*:/u',$json,$keys);
        $counts=array_count_values($keys[1]);
        foreach(['verdict','coverage','claims']as$key)if(($counts[$key]??0)!==1)return null;
        foreach(['start','end','type','label','refs','reason']as$key)if(($counts[$key]??0)!==count($v['claims']))return null;
        if(!preg_match('/"claims"\\s*:\\s*\\[/u',$json))return null;
        preg_match_all('/"refs"\\s*:\\s*\\[/u',$json,$arrays);if(count($arrays[0])!==count($v['claims']))return null;
        $refs=[];foreach($sources as$s)$refs[$s['ref']]=(bool)$s['independent'];
        $end=0;$allSupported=true;
        foreach($v['claims']as$c){
            if(!is_array($c)||!self::fields($c,['start','end','type','label','refs','reason'])
                ||!is_int($c['start'])||!is_int($c['end'])||$c['start']<$end||$c['end']<=$c['start']||$c['end']>mb_strlen($draft)
                ||!in_array($c['type'],['past_event','personal_fact'],true)||!in_array($c['label'],self::LABELS,true)
                ||!in_array($c['reason'],self::REASONS,true)||!is_array($c['refs'])||!array_is_list($c['refs'])||count($c['refs'])>6) return null;
            if(count(array_unique($c['refs'],SORT_REGULAR))!==count($c['refs']))return null;
            if($v['verdict']==='supported'&&trim(mb_substr($draft,$end,$c['start']-$end))!=='')return null;
            $independent=false;
            foreach($c['refs']as$r){if(!is_string($r)||!array_key_exists($r,$refs))return null;$independent=$independent||$refs[$r];}
            if($c['label']==='supported'&&(!$independent||$c['reason']!=='ok'))return null;
            if($c['label']==='unsupported'&&$c['reason']!=='missing_evidence')return null;
            if($c['label']==='contradicted'&&(!$c['refs']||!in_array($c['reason'],['source_conflict','misattribution','time_conflict'],true)))return null;
            $allSupported=$allSupported&&$c['label']==='supported';$end=$c['end'];
        }
        if($v['verdict']==='supported'&&($v['coverage']!=='complete'||!$v['claims']||!$allSupported||$completeness!=='complete'||trim(mb_substr($draft,$end))!==''))return null;
        if(in_array($v['verdict'],['unsupported','contradicted'],true)&&!in_array($v['verdict'],array_column($v['claims'],'label'),true))return null;
        if($v['coverage']==='none'&&$v['claims'])return null;
        return $v;
    }

    private static function fields(array $row,array $fields):bool
    {
        return count($row)===count($fields)&&!array_diff($fields,array_keys($row));
    }
}
