<?php
// Every text field uses this fixture-only grammar; no production data is read.
$cases = $labels = [];
for ($i = 1; $i <= 60; $i++) {
    $id = str_pad(dechex($i), 32, '0', STR_PAD_LEFT);
    $text = 'SYNTHETIC evidence ' . $i;
    $draft = 'SYNTHETIC assertion ' . $i;
    $cases[] = [
        'case_id' => $id, 'dialogue_group' => 'fixture-' . $i,
        'provenance' => 'synthetic_mutation', 'task' => 'mention', 'path' => 'worker',
        'question_id' => null, 'answer_id' => null,
        'question_utc' => '2026-01-01T00:00:00Z', 'answer_utc' => '2026-01-01T00:01:00Z',
        'question' => 'SYNTHETIC question ' . $i, 'draft' => $draft,
        'sources' => [[
            'ref' => 'synthetic:' . (900000 + $i), 'type' => 'chat', 'id' => 900000 + $i,
            'author_id' => 800000 + $i, 'utc' => '2026-01-01T00:00:00Z', 'revision' => 0,
            'signature' => hash('sha256', $text), 'text' => $text, 'permission' => 'allowed', 'deleted' => false, 'usage' => 'evidence',
        ]],
        'evidence_origin' => 'synthetic', 'evidence_completeness' => 'complete',
        'creative' => false, 'expected_rule' => 'candidate_past_recall',
        'derivation' => ['kind' => 'synthetic_base', 'parent_case_id' => null], 'regression_ids' => [],
    ];
    $labels[] = [
        'case_id' => $id, 'label' => 'supported',
        'claims' => [['start' => 0, 'end' => mb_strlen($draft), 'type' => 'past_event',
            'label' => 'supported', 'source_refs' => ['synthetic:' . (900000 + $i)], 'reason' => 'SYNTHETIC reason ' . $i]],
        'source_refs' => ['synthetic:' . (900000 + $i)], 'rationale' => 'SYNTHETIC rationale ' . $i,
        'confidence' => 'high', 'status' => 'proposed',
    ];
}
$hashes = [];
foreach (['cases.jsonl' => $cases, 'labels.jsonl' => $labels] as $name => $records) {
    $bytes = implode('', array_map(static fn($row) => json_encode($row, JSON_UNESCAPED_SLASHES) . "\n", $records));
    file_put_contents(__DIR__ . '/' . $name, $bytes);
    $hashes[$name] = hash('sha256', $bytes);
}
$manifest = [
    'schema_version' => 1, 'dataset_version' => 'synthetic-fixture-v1', 'created_at' => '2026-01-01T00:00:00Z',
    'case_count' => 60, 'split' => ['development' => array_column(array_slice($cases, 0, 30), 'case_id'),
        'holdout' => array_column(array_slice($cases, 30), 'case_id')],
    'split_policy' => 'related_dialogue_and_derivation', 'fixture' => true,
    'owner_review' => [], 'retention' => 'pilot_end_plus_30_days',
    'privacy_checked_at' => '2026-01-01T00:00:00Z', 'privacy_policy' => 'synthetic_only',
    'metrics_policy' => 'separate_provenance', 'sha256' => $hashes,
];
file_put_contents(__DIR__ . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
