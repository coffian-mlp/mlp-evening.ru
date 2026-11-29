<?php
/** MLP-474: клиентские скрипты должны разбираться без поддержки RegExp lookbehind. */
$fail = 0;
function check($condition, $label) {
    global $fail;
    echo ($condition ? '[OK] ' : '[FAIL] ') . $label . "\n";
    if (!$condition) $fail++;
}

$root = dirname(__DIR__);
foreach (['src', 'assets'] as $directory) {
    $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS),
        static fn($entry) => !$entry->isDir() || !in_array($entry->getFilename(), ['tests', 'vendor', 'node_modules'], true)
    ));
    $count = 0;
    foreach ($files as $file) {
        if (!$file->isFile() || strtolower($file->getExtension()) !== 'js') continue;
        $count++;
        $source = file_get_contents($file->getPathname());
        $relative = substr($file->getPathname(), strlen($root) + 1);
        check($source !== false && !str_contains($source, '(?<=') && !str_contains($source, '(?<!'),
            $relative . ': нет lookbehind');
    }
    check($count > 0, $directory . ': проверены клиентские JS-файлы');
}

echo $fail ? "FAIL: $fail\n" : "ALL PASS\n";
exit($fail ? 1 : 0);
