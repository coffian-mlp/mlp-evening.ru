<?php
use Domain\UserMention;
use Infra\ConfigManager;
use Infra\Database;
use LLM\LLMManager;
use LLM\LyraArtist;
use Tests\AddressedTransport;

require_once __DIR__.'/helpers/addressed_reply_fixture.php';
require_once __DIR__.'/helpers/addressed_reply_transport.php';

$fixture = addressedSetup();
$url = '/upload/lyra/it_caption_'.bin2hex(random_bytes(8)).'.png';
$file = dirname(__DIR__).$url;
try {
    if (!is_dir(dirname($file))) mkdir(dirname($file), 0777, true);
    file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/aRkAAAAASUVORK5CYII='));
    $cfg = ConfigManager::getInstance();
    $cfg->setOption('ai_live_confirm', '1');
    $cfg->setOption('ai_image_llm_caption', '1');
    $db = Database::getInstance()->getConnection();
    $run = static function (array $data, array $state, array $steps) use ($db): array {
        $before = (int)$db->query('SELECT COALESCE(MAX(id),0) FROM llm_debug_log')->fetch_row()[0];
        $artist = new LyraArtist(new LLMManager());
        AddressedTransport::reset($steps);
        $text = AddressedTransport::run(fn() => $artist->deliveryText($data, $state));
        $logs = $db->query("SELECT model,status,duration_ms,request,response FROM llm_debug_log WHERE id>$before AND kind='chat' ORDER BY id")->fetch_all(MYSQLI_ASSOC);
        check(array_column($logs, 'model') === array_column(AddressedTransport::$calls, 'model')
            && !array_filter($logs, static fn($row) => json_decode($row['request'], true) !== ['task'=>'drawing_caption'] || $row['response'] !== null), 'each model attempt has a safe debug record');
        check(AddressedTransport::$now <= 1030, 'delivery stays within 30 seconds');
        return [$text, $logs];
    };
    $ready = ['image_url' => $url, 'subject' => 'Река'];
    $auto = ['auto' => true];
    $direct = ['user_id' => $fixture['owner'], 'message' => 'Нарисуй реку'];
    $address = '@'.UserMention::currentAddressName($fixture['owner']);
    $image = "\n![рисунок](".$url.")";
    $main = 'synthetic/main';
    $fast = 'synthetic/fast';
    [$text, $logs] = $run($auto, $ready, [['text'=>'[12:00] Художница: Получилась река.']]);
    check($text === 'Получилась река.'.$image && array_column($logs, 'model') === [$main], 'primary caption with chat prefix stripped, no fast request');

    $slow = ['seconds'=>40];
    [$text, $logs] = $run($direct, $ready, [$slow, ['seconds'=>8, 'text'=>'[12:00] Автор: '.$address.', река готова.']]);
    check($text === $address.', река готова.'.$image && array_column($logs, 'model') === [$main, $fast], 'addressed picture uses the fast caption after primary timeout');
    check(array_column($logs,'status') === ['error','ok'] && array_map('intval',array_column($logs,'duration_ms')) === [20000,8000], 'debug statuses and durations match both attempts');

    [$text, $logs] = $run($auto, $ready, [$slow, $slow]);
    check($text === 'Собрала замысел в выразительную композицию. 🎨'.$image && array_column($logs,'status') === ['error','error'], 'two timeouts select the auto template');
    [$text] = $run($auto, $ready, [['text'=>'@Гость, привет!'], ['text'=>'[12:10] Автор: Нарисовала реку.']]);
    check($text === 'Нарисовала реку.'.$image, 'auto address violation triggers the fast stage');
    [$text] = $run($auto, $ready, [['text'=>'悔晴'], ['text'=>'@Гость, готово!']]);
    check($text === 'Собрала замысел в выразительную композицию. 🎨'.$image, 'language guard on primary and auto address guard on fast');
    [$text] = $run($auto, $ready, [['text'=>'SILENCE'], ['text'=>'После паузы.']]);
    check($text === 'После паузы.'.$image, 'primary silence triggers the fast stage');
    [$text] = $run($auto, $ready, [$slow, ['text'=>'[SILENCE]']]);
    check($text === 'Собрала замысел в выразительную композицию. 🎨'.$image, 'fast silence selects the template');
    [$text, $logs] = $run($auto, $ready, [['seconds'=>6,'error'=>true], $slow, ['seconds'=>8,'text'=>'Резерв успел.']]);
    check($text === 'Резерв успел.'.$image && array_column($logs,'model') === [$main,$main,$fast]
        && array_column($logs,'status') === ['error','error','ok'], 'early primary retry preserves the fast budget');
    [$text, $logs] = $run($auto, $ready, [['body'=>['choices'=>[]]], ['text'=>'Подпись готова.']]);
    check($text === 'Подпись готова.'.$image && array_column($logs,'status') === ['error','ok'],
        'empty completion is logged as an error before fast success');
    [$text, $logs] = $run($auto, $ready, [['seconds'=>15,'body'=>['choices'=>[['finish_reason'=>'length','message'=>['content'=>'Обрыв']]]]], $slow]);
    check($text === 'Собрала замысел в выразительную композицию. 🎨'.$image && array_column($logs,'status') === ['truncated','error'],
        'truncation and fast timeout produce safe debug rows and the template');
    $failure = ['failure_instruction'=>'Объясни причину.', 'failure_fallback'=>'Заготовка.'];
    [$text] = $run($direct, $failure, [['text'=>'Без обращения.'], ['text'=>$address.', попробуй позже. 悔晴']]);
    check($text === $address.', попробуй позже.', 'fast explanation passes the address and language guards');

    foreach ([$main, ''] as $setting) {
        $cfg->setOption('ai_fast_model', $setting);
        [$text, $logs] = $run($auto, $ready, [$slow, ['seconds'=>2,'text'=>'После повтора.']]);
        check($text === 'После повтора.'.$image && array_column($logs,'model') === [$main, $main]
            && array_column($logs,'status') === ['error','ok'], 'single model retains its original retry after 20 seconds');
    }
} finally {
    if (is_file($file)) unlink($file);
    addressedCleanup($fixture);
}
it_done();
