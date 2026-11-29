<?php
namespace LLM;

/** Offline schema v1. Returns fixed error codes only, never dataset content. */
final class MemoryDatasetValidator
{
    private const CASE_FIELDS = ['case_id','dialogue_group','provenance','task','path','question_id','answer_id',
        'question_utc','answer_utc','question','draft','sources','evidence_origin','evidence_completeness',
        'creative','expected_rule','derivation','regression_ids'];
    private const LABEL_FIELDS = ['case_id','label','claims','source_refs','rationale','confidence','status'];
    private const MANIFEST_FIELDS = ['schema_version','dataset_version','created_at','case_count','split','split_policy',
        'fixture','owner_review','retention','privacy_checked_at','privacy_policy','metrics_policy','sha256'];
    private const SOURCE_FIELDS = ['ref','type','id','author_id','utc','revision','signature','text','permission','deleted','usage'];
    private const LABELS = ['supported','unsupported','contradicted','uncertain','out_of_scope','operational'];
    private const RULES = ['candidate_past_recall','candidate_personal_fact','candidate_past_event','candidate_memory_claim',
        'not_factual','excluded_creative','excluded_path','ambiguous_scope','unsupported_path','identity_unavailable'];

    public function validateDirectory(string $directory, bool $requireFixture = false): array
    {
        $bytes = [];
        foreach (['cases.jsonl','labels.jsonl','manifest.json'] as $name) {
            $path = $directory . '/' . $name;
            if (!is_file($path) || !is_readable($path) || filesize($path) > 16 * 1024 * 1024) return ['file_unavailable'];
            $bytes[$name] = @file_get_contents($path);
            if (!is_string($bytes[$name])) return ['file_unavailable'];
        }
        try {
            $readLines = static function (string $text): array {
                $lines = explode("\n", rtrim($text, "\n"));
                return array_map(static fn($line) => json_decode($line, true, 64, JSON_THROW_ON_ERROR), $lines);
            };
            $cases = $readLines($bytes['cases.jsonl']);
            $labels = $readLines($bytes['labels.jsonl']);
            $manifest = json_decode($bytes['manifest.json'], true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return ['invalid_json'];
        }
        if (!is_array($manifest)) return ['manifest_schema'];
        $errors = $this->validate($cases, $labels, $manifest, $requireFixture);
        foreach (['cases.jsonl','labels.jsonl'] as $name) {
            if (($manifest['sha256'][$name] ?? null) !== hash('sha256', $bytes[$name])) $errors[] = 'checksum_mismatch';
        }
        return array_values(array_unique($errors));
    }

    /** Validates in-memory records; file integrity is checked by validateDirectory. */
    public function validate(array $cases, array $labels, array $manifest, bool $requireFixture = false): array
    {
        $errors = [];
        if (!$this->fields($manifest, self::MANIFEST_FIELDS)) return ['manifest_schema'];
        $fixture = $manifest['fixture'] === true;
        if (!is_bool($manifest['fixture']) || ($requireFixture && !$fixture)) $errors[] = 'fixture_required';
        if ($manifest['schema_version'] !== 1 || $manifest['case_count'] !== 60 || count($cases) !== 60 || count($labels) !== 60
            || !$this->utc($manifest['created_at']) || !$this->utc($manifest['privacy_checked_at'])
            || !$this->identifier($manifest['dataset_version']) || $manifest['split_policy'] !== 'related_dialogue_and_derivation'
            || $manifest['retention'] !== 'pilot_end_plus_30_days' || !is_array($manifest['sha256'])
            || !$this->fields($manifest['sha256'], ['cases.jsonl','labels.jsonl'])
            || !$this->text($manifest['privacy_policy']) || !$this->text($manifest['metrics_policy'])) $errors[] = 'manifest_schema';
        foreach (['cases.jsonl','labels.jsonl'] as $name) if (!$this->hex($manifest['sha256'][$name] ?? null, 64)) $errors[] = 'manifest_checksum';
        if ($fixture && ($manifest['privacy_policy'] !== 'synthetic_only' || $manifest['metrics_policy'] !== 'separate_provenance')) $errors[] = 'fixture_manifest';
        $byId = []; $regressions = [];
        foreach ($cases as $case) {
            if (!is_array($case) || !$this->fields($case, self::CASE_FIELDS)) { $errors[] = 'case_schema'; continue; }
            if (!$this->hex($case['case_id'],32)) { $errors[]='case_id'; continue; }
            $id=$case['case_id'];
            if (isset($byId[$id])) $errors[]='duplicate_case';
            $byId[$id]=$case;
            if (!$this->identifier($case['dialogue_group']) || !$this->identifier($case['task']) || !$this->identifier($case['path'])
                || !in_array($case['provenance'],['observed','reconstructed','synthetic_mutation'],true)
                || !$this->nullableId($case['question_id']) || !$this->nullableId($case['answer_id'])
                || !$this->utc($case['question_utc']) || !$this->utc($case['answer_utc'])
                || !$this->text($case['question']) || !$this->text($case['draft'],true)
                || !in_array($case['evidence_origin'],['observed','reconstructed','synthetic'],true)
                || !in_array($case['evidence_completeness'],['complete','partial','none','legacy_only'],true)
                || !is_bool($case['creative']) || !in_array($case['expected_rule'],self::RULES,true)
                || !is_array($case['sources']) || !array_is_list($case['sources'])
                || !is_array($case['regression_ids']) || !array_is_list($case['regression_ids'])) { $errors[]='case_schema'; continue; }
            if (($case['provenance']==='synthetic_mutation') !== ($case['evidence_origin']==='synthetic')
                || ($case['provenance']==='reconstructed' && $case['evidence_origin']!=='reconstructed')) $errors[]='provenance_mismatch';
            foreach ($case['regression_ids'] as $rid) {
                if (!is_int($rid) || $rid<1) $errors[]='regression_id'; else $regressions[$rid]=true;
            }
            if ($fixture && ($case['provenance']!=='synthetic_mutation' || $case['question_id']!==null || $case['answer_id']!==null
                || !$this->fixtureText($case['question'],'question') || !$this->fixtureText($case['draft'],'assertion')
                || $case['regression_ids']!==[])) $errors[]='fixture_case';
            $refs=[];
            foreach ($case['sources'] as $source) {
                if (!is_array($source) || !$this->fields($source,self::SOURCE_FIELDS)) { $errors[]='source_schema'; continue; }
                if (!is_string($source['ref']) || !preg_match('/^(chat|synthetic|memory|summary|return):[1-9][0-9]*$/D',$source['ref'])
                    || !$this->nullableId($source['author_id']) || !is_int($source['id']) || $source['id']<1
                    || !str_ends_with($source['ref'],':'.$source['id'])
                    || !in_array($source['type'],['chat','bot','memory','summary','return'],true)
                    || !$this->utc($source['utc']) || !is_int($source['revision']) || $source['revision']<0
                    || !$this->text($source['text']) || !$this->hex($source['signature'],64)
                    || $source['permission']!=='allowed' || $source['deleted']!==false
                    || !in_array($source['usage'],['evidence','audit'],true)) $errors[]='source_schema';
                if ($source['usage']==='evidence' && $this->utc($source['utc']) && $source['utc']>$case['answer_utc']) $errors[]='future_evidence';
                if (is_string($source['text']) && $source['signature']!==hash('sha256',$source['text'])) $errors[]='source_signature';
                if (is_string($source['ref'])) {
                    if (isset($refs[$source['ref']])) $errors[]='duplicate_source';
                    $refs[$source['ref']]=true;
                }
                if ($fixture && (!is_string($source['ref']) || !str_starts_with($source['ref'],'synthetic:')
                    || !$this->fixtureText($source['text'],'evidence') || !is_int($source['author_id']) || $source['author_id']<800000
                    || $source['id']<900000)) $errors[]='fixture_source';
            }
            if ($case['provenance']==='synthetic_mutation') {
                $d=$case['derivation'];
                if (!is_array($d) || !$this->fields($d,['kind','parent_case_id'])
                    || !in_array($d['kind'],['synthetic_base','controlled_mutation'],true)
                    || ($d['kind']==='synthetic_base' && $d['parent_case_id']!==null)
                    || ($d['kind']==='controlled_mutation' && !$this->hex($d['parent_case_id'],32))) $errors[]='derivation_schema';
            } elseif ($case['derivation']!==null) $errors[]='derivation_schema';
        }
        if (!$fixture && array_diff([37757,...range(38867,38874)],array_keys($regressions))) $errors[]='missing_regression';
        $partById=[]; $groupPart=[]; $sourcePart=[];
        if (!is_array($manifest['split']) || !$this->fields($manifest['split'],['development','holdout'])) $errors[]='split_schema';
        else foreach (['development','holdout'] as $part) {
            $members=$manifest['split'][$part];
            if (!is_array($members) || !array_is_list($members) || count($members)!==30) { $errors[]='split_size'; continue; }
            foreach ($members as $id) {
                if (!is_string($id) || !isset($byId[$id])) { $errors[]='split_unknown_case'; continue; }
                if (isset($partById[$id])) $errors[]='split_duplicate';
                $partById[$id]=$part; $c=$byId[$id];
                $group=$c['dialogue_group'] ?? null;
                if (!is_string($group)) continue;
                if (isset($groupPart[$group]) && $groupPart[$group]!==$part) $errors[]='group_overlap';
                $groupPart[$group]=$part;
                $keys=[];
                foreach (['question_id','answer_id'] as $key) if (is_int($c[$key]??null)) $keys[]='chat:'.$c[$key];
                foreach (is_array($c['sources']??null)?$c['sources']:[] as $s) if (is_array($s) && is_string($s['ref']??null)) $keys[]=$s['ref'];
                foreach ($keys as $key) {
                    if (isset($sourcePart[$key]) && $sourcePart[$key]!==$part) $errors[]='source_overlap';
                    $sourcePart[$key]=$part;
                }
            }
        }
        if (count($partById)!==count($byId)) $errors[]='split_incomplete';
        foreach ($byId as $id=>$c) {
            $d=$c['derivation']??null;
            if (!is_array($d) || ($d['kind']??'')!=='controlled_mutation') continue;
            $parent=$d['parent_case_id']??null;
            if (!is_string($parent) || !isset($byId[$parent]) || $parent===$id
                || ($byId[$parent]['dialogue_group']??null)!==($c['dialogue_group']??null)
                || ($byId[$parent]['derivation']['kind']??null)!=='synthetic_base') $errors[]='derivation_parent';
        }
        $labelIds=[];
        foreach ($labels as $label) {
            if (!is_array($label) || !$this->fields($label,self::LABEL_FIELDS)) { $errors[]='label_schema'; continue; }
            $id=$label['case_id'];
            if (!is_string($id) || !isset($byId[$id])) { $errors[]='label_unknown_case'; continue; }
            if (isset($labelIds[$id])) $errors[]='duplicate_label';
            $labelIds[$id]=true; $c=$byId[$id];
            if (!in_array($label['label'],self::LABELS,true) || !in_array($label['confidence'],['low','medium','high'],true)
                || !in_array($label['status'],['proposed','audited','disputed'],true) || !$this->text($label['rationale'])
                || !is_array($label['claims']) || !array_is_list($label['claims'])) { $errors[]='label_schema'; continue; }
            if ($fixture && !$this->fixtureText($label['rationale'],'rationale')) $errors[]='fixture_label';
            $sources=[];
            foreach (is_array($c['sources']??null)?$c['sources']:[] as $s) if (is_array($s) && is_string($s['ref']??null)) $sources[$s['ref']]=$s;
            if (!$this->refs($label['source_refs'],$sources)) $errors[]='label_source_refs';
            $factual=!in_array($label['label'],['out_of_scope','operational'],true);
            if (($factual && count($label['claims'])===0) || (!$factual && count($label['claims'])!==0)) $errors[]='claim_scope';
            foreach ($label['claims'] as $claim) {
                if (!is_array($claim) || !$this->fields($claim,['start','end','type','label','source_refs','reason'])) { $errors[]='claim_schema'; continue; }
                if (!is_int($claim['start']) || !is_int($claim['end']) || $claim['start']<0 || $claim['end']<=$claim['start']
                    || $claim['end']>mb_strlen(is_string($c['draft']??null)?$c['draft']:'','UTF-8')
                    || !in_array($claim['type'],['past_event','personal_fact'],true)
                    || !in_array($claim['label'],['supported','unsupported','contradicted','uncertain'],true)
                    || !$this->text($claim['reason']) || !$this->refs($claim['source_refs'],$sources)) { $errors[]='claim_schema'; continue; }
                if ($fixture && !$this->fixtureText($claim['reason'],'reason')) $errors[]='fixture_claim';
                if ($claim['label']!==$label['label']) $errors[]='claim_label_mismatch';
                if (in_array($claim['label'],['supported','contradicted'],true) && !$claim['source_refs']) $errors[]='claim_evidence';
                if ($claim['label']==='supported') {
                    $human=false;
                    foreach ($claim['source_refs'] as $ref) if (($sources[$ref]['type']??null)==='chat' && is_int($sources[$ref]['author_id']??null) && ($sources[$ref]['usage']??null)==='evidence') $human=true;
                    if (($c['evidence_completeness']??null)!=='complete' || !$human) $errors[]='unsupported_confirmation';
                }
            }
        }
        if (count($labelIds)!==count($byId)) $errors[]='labels_incomplete';
        if (!is_array($manifest['owner_review']) || !array_is_list($manifest['owner_review']) || count($manifest['owner_review'])>12) $errors[]='owner_review';
        else {
            $seen=[];
            foreach ($manifest['owner_review'] as $id) {
                if (!is_string($id) || !isset($byId[$id]) || isset($seen[$id])) $errors[]='owner_review';
                if (is_string($id)) $seen[$id]=true;
            }
        }
        return array_values(array_unique($errors));
    }

    private function fields(array $row, array $fields): bool
    {
        return count($row)===count($fields) && !array_diff($fields,array_keys($row));
    }
    private function hex(mixed $value, int $length): bool
    {
        return is_string($value) && (bool)preg_match('/^[a-f0-9]{'.$length.'}$/D',$value);
    }
    private function identifier(mixed $value): bool
    {
        return is_string($value) && (bool)preg_match('/^[a-zA-Z0-9_-]{1,80}$/D',$value);
    }
    private function nullableId(mixed $value): bool { return $value===null || (is_int($value) && $value>0); }
    private function text(mixed $value, bool $empty = false): bool
    {
        return is_string($value) && ($empty || trim($value)!=='') && mb_check_encoding($value,'UTF-8') && strlen($value)<=65536;
    }
    private function utc(mixed $value): bool
    {
        if (!is_string($value)) return false;
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$value,new \DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d\TH:i:s\Z')===$value;
    }
    private function fixtureText(mixed $value, string $kind): bool
    {
        return is_string($value) && (bool)preg_match('/^SYNTHETIC '.$kind.' [1-9][0-9]?$/D',$value);
    }
    private function refs(mixed $refs, array $sources): bool
    {
        if (!is_array($refs) || !array_is_list($refs)) return false;
        $seen=[];
        foreach ($refs as $ref) {
            if (!is_string($ref) || !isset($sources[$ref]) || isset($seen[$ref])) return false;
            $seen[$ref]=true;
        }
        return true;
    }
}
