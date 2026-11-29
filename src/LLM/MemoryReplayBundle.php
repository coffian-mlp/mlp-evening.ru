<?php
namespace LLM;

/** Dataset v1 signatures hash the exact frozen text, not the semantic-index normalization. */
final class MemoryReplayBundle
{
    public static function signature(string $text):string{return hash('sha256',$text);}

    /** Synthetic IDs are labels in an audited frozen case, never permission to read production sources. */
    public static function synthetic(array $case,?array $parent=null):?MemoryEvidenceBundle
    {
        if(!array_key_exists('question_id',$case)||!array_key_exists('answer_id',$case)||!is_array($case['sources']??null)||!array_is_list($case['sources']))return null;
        if(($case['provenance']??'')!=='synthetic_mutation'||($case['evidence_origin']??'')!=='synthetic'
            ||($case['question_id']??null)!==null||($case['answer_id']??null)!==null
            ||!in_array($case['derivation']['kind']??'',['synthetic_base','controlled_mutation'],true)
            ||!in_array($case['evidence_completeness']??'',['complete','partial','none','legacy_only'],true))return null;
        $kind=$case['derivation']['kind'];
        if($kind==='synthetic_base'&&($case['derivation']['parent_case_id']??null)!==null)return null;
        if($kind==='controlled_mutation'&&($parent===null||($parent['derivation']['kind']??'')!=='synthetic_base'
            ||($case['derivation']['parent_case_id']??'')!==($parent['case_id']??null)
            ||($case['dialogue_group']??'')!==($parent['dialogue_group']??null)||self::synthetic($parent)===null))return null;
        $fragments=[];$seen=[];
        foreach($case['sources']??[]as$s){
            if(!is_array($s)||!is_string($s['text']??null)||!mb_check_encoding($s['text'],'UTF-8')
                ||($s['signature']??'')!==self::signature($s['text'])||($s['permission']??'')!=='allowed'||($s['deleted']??true)!==false
                ||!in_array($s['type']??'',['chat','bot','memory','summary','return'],true)||!is_int($s['id']??null)||$s['id']<1
                ||!preg_match('/^(?:synthetic|chat|memory|summary|return):[1-9][0-9]*$/D',$s['ref']??'')
                ||!str_ends_with($s['ref'],':'.$s['id'])||isset($seen[$s['ref']]))return null;
            $seen[$s['ref']]=true;
            if(($s['usage']??'')!=='evidence')continue;
            if(strtotime($s['utc']??'')===false||strtotime($case['answer_utc']??'')===false||strtotime($s['utc'])>strtotime($case['answer_utc']))return null;
            $fragments[]=['type'=>$s['type']==='bot'?'chat':$s['type'],'id'=>$s['id'],'author_id'=>$s['author_id'],'utc'=>$s['utc'],
                'revision'=>$s['revision'],'signature'=>$s['signature'],'text'=>$s['text'],'independent'=>$s['type']==='chat'];
        }
        return new MemoryEvidenceBundle($fragments,$case['evidence_completeness'],'','');
    }
}
