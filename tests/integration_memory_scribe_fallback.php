<?php
/** Проверка одного задания через worker, RouterAI и синтетический транспорт. */
require_once __DIR__ . '/helpers/addressed_reply_fixture.php';
require_once __DIR__ . '/helpers/addressed_reply_transport.php';

use Infra\ConfigManager;
use LLM\BotWorker;
use LLM\JobQueue;
use Tests\AddressedTransport;

$db = it_require_db();
$cfg = ConfigManager::getInstance();
check(LLM\LlmDebugLog::usageModel(new LLM\YandexGPTProvider('', 'test-folder')) === 'gpt://test-folder/yandexgpt-lite/latest'
    && LLM\LlmDebugLog::usageModel(new LLM\GigaChatProvider('')) === 'GigaChat', 'модель фиксируется также для YandexGPT и GigaChat');
$fact = 'ДОСЬЕ @ScribeTester: синтетический факт PRIVATE_FACT';
$timeout = ['seconds' => 120, 'error' => true];
$unreachable = ['transport_error' => 'Could not resolve host: PRIVATE_HOST'];
$runtime = new RuntimeException('PRIVATE_EXCEPTION');
$cases = [
    'primary' => [[['text' => $fact]], true],
    'none' => [[['text' => 'none']], true],
    'timeout' => [[$timeout, ['text' => $fact]], true],
    'transport' => [[$unreachable, ['text' => $fact]], true],
    'empty' => [[['text' => ' '], ['text' => $fact]], true],
    'malformed' => [[['text' => 'PRIVATE_GARBAGE'], ['text' => $fact]], true],
    'truncated' => [[['body' => ['choices' => [['finish_reason' => 'length', 'message' => ['content' => $fact]]]]], ['text' => $fact]], true],
    'disabled_fast' => [[['text' => ' ']], false],
    'same_model' => [[['text' => ' ']], false],
    'both' => [[$timeout, $unreachable], false],
    'runtime' => [[['during' => static fn() => throw $runtime], ['text' => 'PRIVATE_GARBAGE']], false],
];
foreach ($cases as $case => [$steps, $success]) {
    $state = addressedSetup();
    $log = tempnam(sys_get_temp_dir(), 'scribe');
    $oldLog = ini_set('error_log', $log);
    try {
        $ownerId = (int)$state['owner'];
        $db->query("UPDATE users SET nickname='ScribeTester' WHERE id=$ownerId");
        if ($case === 'disabled_fast') $cfg->setOption('ai_fast_model', '');
        if ($case === 'same_model') $cfg->setOption('ai_fast_model', 'synthetic/main');
        $cfg->setOption('ai_memory_enabled', '1');
        $cfg->setOption('ai_memory_auto', '1');
        $cfg->setOption('bot_memory_last_id', (string)$state['chat_messages']);
        $message = addressedMessage($state['owner'], 'PRIVATE_TRANSCRIPT');
        $jobId = (new JobQueue())->enqueue('memory_scribe', $case === 'runtime' ? ['batch' => 17] : [], 0);
        $worker = new BotWorker();
        $process = new ReflectionMethod(BotWorker::class, 'memoryScribeProcess');
        AddressedTransport::reset($steps);
        AddressedTransport::run(fn() => $process->invoke($worker));
        AddressedTransport::run(fn() => $process->invoke($worker));
        $models = count($steps) === 1 ? ['synthetic/main'] : ['synthetic/main', 'synthetic/fast'];
        $calls = AddressedTransport::$calls;
        check(array_column($calls, 'model') === $models, "$case: порядок и число вызовов");
        if (count($steps) === 2) {
            check(count($calls) === 2 && $calls[0]['messages'] === $calls[1]['messages']
                && $calls[1]['timeout'] > 0 && $calls[1]['timeout'] <= 15
                && AddressedTransport::$now <= 1075, "$case: один транскрипт и резерв времени");
        }
        $job = $db->query("SELECT status, attempts, payload FROM llm_jobs WHERE id=$jobId")->fetch_assoc();
        check($job['status'] === ($success ? 'done' : 'failed'), "$case: конечный статус исходного задания");
        $written = (int)$db->query("SELECT COUNT(*) FROM bot_memory WHERE user_id=$ownerId AND text='синтетический факт PRIVATE_FACT'")->fetch_row()[0];
        check($written === (int)($success && $case !== 'none'), "$case: число записанных фактов");
        check((int)$cfg->getOption('bot_memory_last_id') === ($success ? $message : $state['chat_messages']), "$case: маркер батча");
        $debug = $db->query('SELECT kind,model,status,request,response FROM llm_debug_log WHERE id>' . $state['llm_debug_log'] . ' ORDER BY id')->fetch_all(MYSQLI_ASSOC);
        check(array_column($debug, 'model') === $models && array_unique(array_column($debug, 'kind')) === ['memory_scribe']
            && array_column($debug, 'status') === array_merge(count($steps) === 2 ? ['error'] : [], [$success ? 'ok' : 'error']), "$case: журнал моделей и результатов");
        $usage = $db->query('SELECT model,task FROM llm_usage WHERE id>' . $state['llm_usage'] . ' ORDER BY id')->fetch_all(MYSQLI_ASSOC);
        // Исключение теста возникает до возврата транспорта и измерения HTTP.
        $measured = $case === 'runtime' ? ['synthetic/fast'] : $models;
        check(array_column($usage, 'model') === $measured && array_unique(array_column($usage, 'task')) === ['memory'], "$case: штатный учёт HTTP");
        $daemon = file_get_contents($log);
        $logged = json_encode($debug) . $daemon . $job['payload'];
        check(!str_contains($logged, 'PRIVATE_') && !str_contains($logged, 'synthetic-473'), "$case: журналы и payload без текстов");
        if (!$success) {
            $failure = json_decode($job['payload'], true)['scribe_failure'] ?? [];
            $expected = match ($case) {
                'both' => ['timeout', 'connection_failed'],
                'runtime' => ['request_failed', 'invalid_response'],
                default => ['empty_response', 'unconfigured'],
            };
            check([$failure['primary'] ?? '', $failure['fast'] ?? ''] === $expected
                && (int)$job['attempts'] === 1, "$case: обе причины сохранены один раз");
        }
        if ($case === 'runtime') {
            check((json_decode($job['payload'], true)['batch'] ?? null) === 17, 'остальные поля задания сохранены');
            check(str_contains($daemon, 'RuntimeException') && str_contains($daemon, basename($runtime->getFile()) . ':' . $runtime->getLine()), 'журнал указывает исходную строку исключения');
        }
    } finally {
        ini_set('error_log', $oldLog);
        unlink($log);
        $db->query("DELETE FROM bot_memory WHERE user_id=$ownerId AND text='синтетический факт PRIVATE_FACT'");
        addressedCleanup($state);
    }
}
it_done();
