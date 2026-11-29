<?php
/** Pure presentation fixture; never loads environment credentials or queries a database. */
require dirname(__DIR__, 2) . '/autoload.php';
$chat = (new ReflectionClass(Domain\ChatManager::class))->newInstanceWithoutConstructor();
$parse = new ReflectionMethod($chat, 'parseMarkdown');
$rows = [];
foreach (json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR) as $i => $text) {
    $raw = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    $rows[] = ['id'=>$i + 1, 'user_id'=>21, 'username'=>'Synthetic477', 'role'=>'user',
        'created_at'=>'2026-11-29T12:00:00Z', 'message'=>$parse->invoke($chat, $raw), 'raw_message'=>$raw,
        'quotes'=>[], 'reactions'=>[], 'type'=>'message'];
}
echo json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
