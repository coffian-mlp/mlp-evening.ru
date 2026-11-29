<?php
// Offline only: no application bootstrap, database, network or model calls.
require_once __DIR__ . '/../autoload.php';
$path = $argv[1] ?? '';
if ($path === '') {
    fwrite(STDERR, "Usage: php tests/validate_memory_dataset.php DIRECTORY [--fixture]\n");
    exit(2);
}
try {
    $errors = (new LLM\MemoryDatasetValidator())->validateDirectory($path, in_array('--fixture',$argv,true));
} catch (Throwable $e) {
    // Do not print exception messages: they can contain private data or paths.
    $errors = ['validation_failed'];
}
if ($errors) {
    echo 'FAIL: ' . implode(',', $errors) . "\n";
    exit(1);
}
echo "ALL PASS: cases=60 labels=60 development=30 holdout=30\n";
