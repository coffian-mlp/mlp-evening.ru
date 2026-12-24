<?php
/** Сквозная проверка конспекта и чата с синтетическим HTTP-транспортом. */
require_once __DIR__ . '/helpers/addressed_reply_fixture.php';
require_once __DIR__ . '/helpers/addressed_reply_transport.php';

use Infra\ConfigManager;
use LLM\BotWorker;
use LLM\JobQueue;
use LLM\VisionFormatter;
use Tests\AddressedTransport;

$db = it_require_db();
$state = addressedSetup();
$cfg = ConfigManager::getInstance();
$code = 'it491_' . bin2hex(random_bytes(6));
$other = $code . '_unused';
$url = '/upload/' . $code . '.png';
$file = dirname(__DIR__) . $url;
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$models = static fn() => array_column(AddressedTransport::$calls, 'model');
$chat = static function (string $text, array $steps) {
    AddressedTransport::reset($steps);
    $context = [['role' => 'user', 'content' => $text]];
    return AddressedTransport::run(fn() => VisionFormatter::maybeExpand($context, true))[0]['content'];
};
$scribe = static function (array $steps) use ($state, $code) {
    addressedMessage($state['owner'], "Стикер :$code:");
    $job = (new JobQueue())->enqueue('memory_scribe', [], 0);
    $process = new ReflectionMethod(BotWorker::class, 'memoryScribeProcess');
    AddressedTransport::reset($steps);
    AddressedTransport::run(fn() => $process->invoke(new BotWorker()));
    return $job;
};
try {
    foreach (['ai_memory_enabled' => '1', 'ai_memory_auto' => '1', 'ai_send_images' => '1',
              'ai_vision_provider' => 'routerai', 'ai_vision_model' => 'synthetic/vision', 'ai_main_is_vision' => '1',
              'bot_memory_last_id' => (string)$state['chat_messages']] as $key => $value) $cfg->setOption($key, $value);
    file_put_contents($file, $png);
    $insert = $db->prepare('INSERT INTO chat_stickers(code,image_url) VALUES(?, ?)');
    foreach ([$code, $other] as $name) {
        $insert->bind_param('ss', $name, $url);
        $insert->execute();
    }
    $job = $scribe([['text' => 'Описание один', 'seconds' => 12], ['error' => true, 'seconds' => 90], ['text' => 'NONE', 'seconds' => 15]]);
    $calls = AddressedTransport::$calls;
    check($models() === ['synthetic/vision', 'synthetic/main', 'synthetic/fast'], 'первое использование в конспекте вызывает одно распознавание');
    foreach ([1, 2] as $i) {
        check(str_contains(json_encode($calls[$i]['messages'] ?? [], JSON_UNESCAPED_UNICODE), 'Описание один'), "этап $i получает описание");
    }
    check(($calls[1]['timeout'] ?? 100) <= 48 && AddressedTransport::$now <= 1075
        && $db->query("SELECT status FROM llm_jobs WHERE id=$job")->fetch_row()[0] === 'done', 'распознавание входит в 75 секунд');
    $text = $chat(":$code:", []);
    check(is_string($text) && str_contains($text, 'Описание один') && !$models(), 'ответ чата использует кеш конспекта');
    foreach ([true, false] as $vision) {
        AddressedTransport::reset([['text' => 'Ответ чата']]);
        $provider = (new LLM\RouterAIProvider('synthetic', 'synthetic/chat'))->withVision($vision);
        AddressedTransport::run(fn() => $provider->askChat([['role' => 'user', 'content' => ":$code:"]], ''));
        check($models() === ['synthetic/chat']
            && str_contains(AddressedTransport::$calls[0]['messages'][1]['content'], 'Описание один'), 'провайдер чата получает описание независимо от поддержки изображений');
    }
    $key = hash('sha256', $code);
    $bucket = substr($key, 0, 2);
    $cache = new Core\FileCache('sticker_descriptions');
    $bucketFile = dirname(__DIR__) . "/cache/sticker_descriptions/$bucket.json";
    touch($bucketFile, time() - 365 * 86400);
    clearstatcache(true, $bucketFile);
    check(str_contains($chat(":$code:", []), 'Описание один') && !$models(), 'годовалое описание остаётся доступным');
    $text = $chat(str_repeat(":$code: ", 20), []);
    check(substr_count($text, 'Описание один') === VisionFormatter::MAX_IMAGES && !$models(), 'длина подстановок ограничена окном и бюджетом изображений');
    $mixed = $chat(":$code: ![фото]($url)", []);
    check(is_array($mixed) && str_contains($mixed[0]['text'], 'Описание один') && end($mixed)['type'] === 'image_url'
        && !$models(), 'описание стикера и фото передаются вместе без дополнительных запросов');
    foreach ([true, false] as $vision) {
        $suffix = $vision ? 'direct' : 'drawing';
        $drawing = [['role' => 'user', 'content' => "Посмотри ![рисунок]($url?$suffix)"]];
        $steps = $vision ? [] : [['text' => 'Пони на лужайке.']];
        $steps[] = ['text' => 'Ответ чата'];
        $steps[] = ['text' => 'Лишний вызов'];
        AddressedTransport::reset($steps);
        $provider = (new LLM\RouterAIProvider('synthetic', 'synthetic/chat'))->withVision($vision);
        AddressedTransport::run(fn() => $provider->askChat($drawing, ''));
        $calls = AddressedTransport::$calls;
        $content = end($calls)['messages'][1]['content'] ?? null;
        if ($vision) {
            check($models() === ['synthetic/chat'] && is_array($content) && !empty(end($content)['image_url']['url']),
                'мультимодальная модель получает рисунок без проверки анатомии');
        } else {
            check($models() === ['synthetic/vision', 'synthetic/chat'] && $content === 'Посмотри [Картинка: Пони на лужайке.]',
                'текстовая модель получает описание рисунка без проверки анатомии');
        }
    }
    $concurrent = null;
    $whileRecognizing = static function () use ($other, &$concurrent) {
        $messages = [['role' => 'user', 'content' => ":$other:"]];
        $concurrent = VisionFormatter::maybeExpand($messages, false)[0]['content'];
    };
    $otherText = $chat(":$other:", [['text' => 'Описание два', 'during' => $whileRecognizing], ['text' => 'Лишний вызов']]);
    check(is_string($otherText) && str_contains($otherText, 'Описание два') && $models() === ['synthetic/vision'],
        'даже с тем же файлом второй код обрабатывается только при его использовании');
    check($concurrent === ":$other:", 'конкурентный читатель не ждёт блокировку и не дублирует запрос');
    unlink($file);
    $missing = VisionFormatter::withCachedDescriptions(fn() => $chat(":$other:", []));
    check($missing === ":$other:" && !$models(), 'удалённый файл не раскрывает старое описание из кеша');
    file_put_contents($file, $png . 'revision');
    $text = $chat(":$code: :$code:", [['text' => 'Другая картинка']]);
    check(is_string($text) && substr_count($text, 'Другая картинка') === 2 && $models() === ['synthetic/vision'],
        'замена файла обновляет описание, повторный код не вызывает модель');
    file_put_contents($file, $png . 'broken');
    $scribe([['raw' => '{"error":{"code":1210}}'], ['text' => 'неразборчиво'], ['text' => 'NONE']]);
    $calls = AddressedTransport::$calls;
    check($models() === ['synthetic/vision', 'synthetic/main', 'synthetic/fast']
        && str_contains(json_encode($calls[2]['messages'] ?? []), ":$code:"), 'холодный резерв использует исходный код');
    $text = $chat(":$code:", []);
    check(is_array($text) && end($text)['type'] === 'image_url' && !$models(),
        'постоянный отказ кешируется, мультимодальный чат получает исходное изображение');
    $row = $cache->get($bucket, PHP_INT_MAX)[$key];
    check(abs($row['retry_at'] - time() - LLM\VisionDescriber::FAIL_TTL) <= 2, 'отрицательная запись действует один час');
    $cache->updateAtomic($bucket, static function ($entries) use ($key) {
        $entries[$key]['retry_at'] = time() - 1;
        return $entries;
    });
    $text = $chat(":$code:", [['text' => 'Снова доступен']]);
    check(str_contains($text, 'Снова доступен') && $models() === ['synthetic/vision'], 'после срока неудачи выполняется новое распознавание');

    // Имитируем замену картинки во время основной попытки. К моменту повтора кеш холодный.
    $scribe([['text' => 'неразборчиво', 'during' => fn() => file_put_contents($file, $png . 'new')], ['text' => 'NONE']]);
    $calls = AddressedTransport::$calls;
    check($models() === ['synthetic/main', 'synthetic/fast']
        && str_contains(json_encode($calls[1]['messages'], JSON_UNESCAPED_UNICODE), ":$code:")
        && !str_contains(json_encode($calls[1]['messages'], JSON_UNESCAPED_UNICODE), 'Снова доступен'),
        'на промахе быстрая модель получает код без нового vision-вызова');
    $log = $db->query('SELECT request,response FROM llm_debug_log WHERE id>' . $state['llm_debug_log'])->fetch_all(MYSQLI_ASSOC);
    check(!str_contains(json_encode($log, JSON_UNESCAPED_UNICODE), 'Описание один'), 'журнал распознавания не сохраняет описание конспекта');
} finally {
    $stmt = $db->prepare('DELETE FROM chat_stickers WHERE code IN (?,?)');
    $stmt->bind_param('ss', $code, $other);
    $stmt->execute();
    @unlink($file);
    // Убираем только свои записи; в одном файле кеша могут быть записи других сценариев.
    $cache = new Core\FileCache('sticker_descriptions');
    foreach ([$code, $other] as $name) {
        $key = hash('sha256', $name);
        $bucket = substr($key, 0, 2);
        if (isset($cache->get($bucket, PHP_INT_MAX)[$key])) {
            $cache->updateAtomic($bucket, static function ($entries) use ($key) {
                unset($entries[$key]);
                return $entries;
            });
        }
    }
    $visionCache = new Core\FileCache('vision');
    foreach ([$url, $url . '?drawing', $url . '?direct'] as $imageUrl) {
        $visionCache->delete(md5($imageUrl));
    }
    addressedCleanup($state);
}
it_done();
