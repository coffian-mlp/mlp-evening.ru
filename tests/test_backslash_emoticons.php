<?php
/** MLP-477: literal backslashes through pure context, guards and presentation stages. */
require_once __DIR__ . '/../autoload.php';
$failed = 0; $passed = 0;
function emoticonCheck(bool $ok, string $name): void {
    global $failed, $passed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '[OK] ' : '[FAIL] ') . $name . "\n";
}
$smiles = [':\\', ':-\\', '¯\\_(ツ)_/¯', '\\o/'];
$chat = (new ReflectionClass(Domain\ChatManager::class))->newInstanceWithoutConstructor();
$parse = new ReflectionMethod($chat, 'parseMarkdown');
$llm = (new ReflectionClass(LLM\LLMManager::class))->newInstanceWithoutConstructor();
$cleaned = new ReflectionMethod($llm, 'cjkCleaned');
foreach (array_merge($smiles, ['\\*', '\\`']) as $i => $text) {
    $stored = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    emoticonCheck(LLM\ResponseSanitizer::clean($text) === $text, "clean bytes $i");
    emoticonCheck(LLM\ReactionParser::extract($text)['text'] === $text, "reaction bytes $i");
    emoticonCheck(LLM\CjkGuard::normalize($text) === $text, "normalize bytes $i");
    emoticonCheck(LLM\CjkGuard::foreign($text) === [], "no foreign language in emoticon $i");
    emoticonCheck(LLM\CjkGuard::strip($text) === $text, "last resort preserves emoticon $i");
    emoticonCheck(LLM\ResponseSanitizer::foreignLatinInReply($text, []) === [], "Latin unchanged $i");
    emoticonCheck(!LLM\ResponseSanitizer::hasImage($text), "image guard $i");
    emoticonCheck(Domain\BotMemoryManager::normalizeText($stored) === $text, "scribe/dossier bytes $i");
    emoticonCheck(LLM\MemoryEpisodeBuilder::text(['message'=>$stored], 'chat') === $text, "episode bytes $i");
    $line = ['source'=>'chat:1','author'=>'Synthetic','role'=>'user','user_id'=>1,'text'=>$text];
    $recall = LLM\MemoryRecallBlock::apply([], [['id'=>1,'date'=>'2026-11-29','lines'=>[$line]]], 4000);
    $json = explode("\n", $recall[0]['content'], 2)[1];
    emoticonCheck(json_decode($json, true)['sources'][0]['text'] === $text, "recall JSON bytes $i");
    emoticonCheck($parse->invoke($chat, $stored) === $stored, "server rendering bytes $i");
    emoticonCheck(json_decode(json_encode(['message'=>$stored]), true)['message'] === $stored, "live JSON bytes $i");
    if ($i < 4) {
        emoticonCheck(LLM\ResponseSanitizer::isMeaningful($text), "standalone emoticon accepted $i");
        emoticonCheck($cleaned->invoke($llm, $text, []) === $text, "final reply bytes $i");
        emoticonCheck($cleaned->invoke($llm, 'Привет ' . $text, []) === 'Привет ' . $text, "prose reply bytes $i");
    }
}
foreach ([':', ':-', '[', '%) ...', '\\', '\\*', '\\`', 'ツ'] as $text)
    emoticonCheck(!LLM\ResponseSanitizer::isMeaningful($text), 'arbitrary punctuation/single foreign letters still rejected');
foreach (['ツ', '法庭', '¯\\_(ツ法庭)_/¯', '¯\\_(ツ)_/¯法庭', '法庭¯\\_(ツ)_/¯', '¯\\_(ツ)_/¯ ツ'] as $text)
    emoticonCheck(LLM\CjkGuard::foreign($text) !== [], 'CJK surrounding or inside altered emoticon still rejected');
foreach (['<script>alert(1)</script> :\\', '<img src=x onerror="alert(1)"> \\o/', '&lt;svg onload=alert(1)&gt; \\`'] as $text) {
    $stored = htmlspecialchars(LLM\ResponseSanitizer::clean($text), ENT_QUOTES, 'UTF-8');
    $html = $parse->invoke($chat, $stored);
    emoticonCheck(!preg_match('/<(?:script|img|svg)\b/i', $html), 'XSS remains escaped');
    emoticonCheck(substr_count($html, '\\') === substr_count($text, '\\'), 'XSS escaping retains backslashes');
}
emoticonCheck(LLM\ResponseSanitizer::foreignLatinInReply('¯\\_(ツ)_/¯ reports', []) === ['reports'], 'emoticon does not exempt Latin prose');
emoticonCheck(LLM\ResponseSanitizer::hasImage('¯\\_(ツ)_/¯ ![](https://example.test/a.png)'), 'emoticon does not exempt image');
echo "PASS=$passed FAIL=$failed\n";
echo $failed ? "FAIL\n" : "ALL PASS\n";
exit($failed ? 1 : 0);
