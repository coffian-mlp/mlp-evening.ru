<?php
require_once __DIR__ . '/../autoload.php';
$fail = 0; $count = 0;
foreach (json_decode(file_get_contents(__DIR__ . '/fixtures/memory_dataset/selection.json'), true) as $row) {
    $actual = LLM\MemoryVerificationPolicy::decide($row['question'], $row['draft'], $row['scope'] ?? []);
    $count++;
    if ($actual !== $row['expected']) { $fail++; echo 'FAIL selection fixture ' . $count . "\n"; }
}
$times = [];
for ($i = 0; $i < 1000; $i++) {
    $t = hrtime(true);
    LLM\MemoryVerificationPolicy::decide('Помнишь, что было вчера?', 'Вчера ты рассказывал про синий фонарь.');
    $times[] = (hrtime(true) - $t) / 1e6;
}
sort($times); $p95 = $times[949];
if ($p95 > 100) $fail++;
echo json_encode(['cases' => $count, 'fail' => $fail, 'p95_ms' => round($p95, 4)]) . "\n";
echo $fail ? "FAIL\n" : "ALL PASS\n";
exit($fail ? 1 : 0);
