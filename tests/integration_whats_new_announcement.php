<?php
use Domain\ChatManager;
use Domain\WhatsNewManager;
use Infra\ConfigManager;
use Infra\Database;
use LLM\JobQueue;
use LLM\LLMManager;
use LLM\LLMProviderInterface;
use LLM\WhatsNewAnnouncement;

require __DIR__.'/integration_helpers.php';
if (!is_file('/.dockerenv') || (it_config()['db']['host'] ?? '') !== 'db') it_skip('isolated Docker database required');
it_require_db()->close();

if (($argv[1] ?? '') === 'enqueue') {
    $llm = new LLMManager();
    echo "starting\n";
    fflush(STDOUT);
    echo WhatsNewAnnouncement::enqueue((int)$argv[2], 2, (int)$argv[3], $llm);
    exit;
}

if (($argv[1] ?? '') === 'interrupt') {
    $db = Database::getInstance()->getConnection();
    $row = $db->execute_query('SELECT * FROM llm_jobs WHERE id=?', [(int)$argv[2]])->fetch_assoc();
    $row['data'] = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
    $llm = new class extends LLMManager {
        public function liveArticleText(string $title, string $body, string $task): ?string {
            return str_repeat('Открой «Тест». ', 350);
        }
    };
    // Завершить только данный процесс после фиксации первой части, до возврата в цикл отправки.
    $chat = new class extends ChatManager {
        public function publishInteractionMessage(int $id): void { exit(75); }
    };
    (new ReflectionProperty(LLMManager::class, 'chatManager'))->setValue($llm, $chat);
    WhatsNewAnnouncement::processJob($llm, new JobQueue(), $row, true);
    exit(1);
}

$db = Database::getInstance()->getConnection();
$config = ConfigManager::getInstance();
$catalogue = new WhatsNewManager();
$queue = new JobQueue();
$users = new Domain\UserManager();
$marker = 'it516a_'.bin2hex(random_bytes(6));
$bot = $users->createUser($marker, 'Local516Fixture', 'user');
$actor = $users->createUser($marker.'_admin', 'Local516Fixture', 'admin');
$ids = $options = [];
try {
    foreach (['ai_bot_user_id'=>$bot, 'ai_enabled'=>1, 'ai_openai_key'=>'synthetic', 'ai_live_confirm'=>1] as $key=>$value) {
        $options[$key] = $config->getOption($key);
        $config->setOption($key, $value);
    }
    $llm = new LLMManager();
    $provider = new class implements LLMProviderInterface {
        public function withTimeout(int $seconds): self { return $this; }
        public function withMaxTokens(int $tokens): self { return $this; }
        public function askChat(array $messagesContext, string $systemPrompt): ?string {
            return str_repeat("Используй панель «Тест». ", 210);
        }
    };
    foreach (['providers', 'fastProviders'] as $chain) {
        (new ReflectionProperty(LLMManager::class, $chain))->setValue($llm, [$provider]);
    }
    $new = function ($audience='viewer', $publish=true, $released='2020-01-01') use ($catalogue, &$ids) {
        $id = $catalogue->save(['title'=>'Тест', 'list_line'=>'Строка', 'body'=>'Открой «Тест».', 'audience'=>$audience, 'released_at'=>$released]);
        $ids[] = $id;
        if ($publish) $catalogue->setPublished($id, 1, true);
        return $id;
    };
    $enqueue = fn($id, $revision=2) => WhatsNewAnnouncement::enqueue($id, $revision, $actor, $llm);
    $state = fn($id) => $catalogue->adminEntry($id);
    $jobs = fn($id) => $db->execute_query("SELECT * FROM llm_jobs WHERE type='dynamic_command'
        AND payload->>'$.whats_new_op'='announce' AND payload->>'$.entry_id'=? ORDER BY id", [(string)$id])->fetch_all(MYSQLI_ASSOC);
    $claim = function ($id) use ($db, $jobs) {
        $rows = $jobs($id);
        $row = end($rows);
        $db->execute_query("UPDATE llm_jobs SET status='processing',claimed_at=UTC_TIMESTAMP() WHERE id=? AND status='pending'", [$row['id']]);
        if ($db->affected_rows !== 1) throw new RuntimeException('Expected pending announcement');
        $row['data'] = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
        return $row;
    };
    $messages = fn() => (int)$db->execute_query('SELECT COUNT(*) FROM chat_messages WHERE user_id=?', [$bot])->fetch_row()[0];
    $run = fn($job, $enabled=true) => WhatsNewAnnouncement::processJob($llm, $queue, $job, $enabled);
    $id = $new();
    $denied = function ($id, $revision, $text) use ($enqueue, $jobs, $state) {
        try { $enqueue($id, $revision); $reason = ''; } catch (DomainException $e) { $reason = $e->getMessage(); }
        check(str_contains($reason, $text) && !$jobs($id) && $state($id)['announced_at'] === null, 'отказ до постановки: '.$text);
    };
    $denied($id, 1, 'изменилась');
    $denied($new('admin', false), 1, 'только выпущенную');
    $denied($new('viewer', false), 1, 'только выпущенную');
    $denied($new('viewer', true, '2999-01-01'), 2, 'только выпущенную');
    $config->setOption('ai_enabled', 0);
    $denied($id, 2, 'Бот выключен');
    $config->setOption('ai_enabled', 1);

    // Отказ записи в llm_jobs после обновления состояния: карточка откатывается вместе с INSERT.
    $db->query('CREATE TEMPORARY TABLE llm_jobs (id INT) ENGINE=InnoDB');
    try { $enqueue($id); $failed = false; } catch (mysqli_sql_exception $error) { $failed = true; }
    $db->query('DROP TEMPORARY TABLE llm_jobs');
    check($failed && $state($id)['announcement_state'] === 'none' && $state($id)['announced_at'] === null && !$jobs($id),
        'сбой INSERT задания откатывает время и состояние');

    $db->begin_transaction();
    $enqueue($id);
    $child = proc_open([PHP_BINARY, __FILE__, 'enqueue', (string)$id, (string)$actor], [1=>['pipe','w'],2=>['pipe','w']], $pipes);
    try {
        check(trim(fgets($pipes[1])) === 'starting', 'второй процесс открыл независимое соединение');
        $canRead = [$pipes[1]]; $write = $except = null;
        check(stream_select($canRead, $write, $except, 0, 150000) === 0, 'конкурентный запрос ждёт блокировку строки');
    } finally { $db->commit(); }
    $childState = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
    check(proc_close($child) === 0 && $stderr === '' && $childState === 'queued' && count($jobs($id)) === 1,
        'два одновременных нажатия создают единственное задание');
    check($enqueue($id) === 'queued' && $state($id)['announced_at'] !== null && count($jobs($id)) === 1,
        'повтор запроса после потери HTTP-ответа возвращает поставленную задачу');

    $job = $claim($id);
    $run($job, false);
    check($state($id)['announcement_state'] === 'failed' && str_contains($state($id)['announcement_error'], 'Бот выключен')
        && $jobs($id)[0]['status'] === 'failed' && $messages() === 0, 'выключение во время ожидания даёт объяснение и разрешает повтор');
    check($enqueue($id) === 'queued' && $state($id)['announcement_error'] === null && count($jobs($id)) === 2, 'повтор очищает ошибку');
    $retry = $claim($id);
    $run($retry);
    check($messages() >= 2 && $state($id)['announcement_state'] === 'sent' && $jobs($id)[1]['status'] === 'done',
        'части живого анонса сохранены, последняя часть закрывает карточку и задание');
    check($enqueue($id) === 'sent' && count($jobs($id)) === 2, 'отправленный анонс нельзя поставить ещё раз');
    $before = $messages();
    $run($job, false);
    check($messages() === $before && $state($id)['announcement_state'] === 'sent', 'повтор старой попытки сохраняет результат новой');

    // Реальная транзакция отправки первой части, изменение публикации другим запросом до следующей.
    $id = $new(); $enqueue($id); $job = $claim($id);
    $chat = new class extends ChatManager {
        public Closure $afterFirst;
        public function publishInteractionMessage(int $id): void {
            ($this->afterFirst)();
        }
    };
    $chat->afterFirst = fn() => $catalogue->setPublished($id, 2, false);
    (new ReflectionProperty(LLMManager::class, 'chatManager'))->setValue($llm, $chat);
    $before = $messages(); $run($job);
    check($messages() === $before + 1 && $state($id)['announcement_state'] === 'failed'
        && str_contains($state($id)['announcement_error'], 'снята') && $jobs($id)[0]['status'] === 'failed',
        'снятие после первой части останавливает остальные части и закрывает задание');
    (new ReflectionProperty(LLMManager::class, 'chatManager'))->setValue($llm, new ChatManager());

    $id = $new(); $enqueue($id); $job = $claim($id);
    $catalogue->save(['audience'=>'viewer', 'title'=>'Новая версия', 'list_line'=>'Правка', 'body'=>'Правка.', 'released_at'=>'2020-01-01'], $id, 2);
    $before = $messages(); $run($job);
    check($messages() === $before && $state($id)['announcement_state'] === 'failed', 'правка после постановки останавливает старую версию');

    $id = $new(); $enqueue($id); $job = $claim($id);
    $worker = proc_open([PHP_BINARY, __FILE__, 'interrupt', (string)$job['id']], [], $pipes);
    check(proc_close($worker) === 75 && $messages() === $before + 1 && $state($id)['announcement_state'] === 'queued'
        && $jobs($id)[0]['status'] === 'processing', 'процесс завершён после записи первой части, до завершения задания');
    $before = $messages();
    $db->execute_query("UPDATE llm_jobs SET claimed_at=NOW()-INTERVAL 2 HOUR WHERE id=?", [$job['id']]);
    $queue->recoverStaleCommandReplies();
    $run($claim($id));
    check($messages() === $before && $state($id)['announcement_state'] === 'failed' && str_contains($state($id)['announcement_error'], 'прервал'),
        'восстановление после гибели воркера освобождает карточку для ручного повтора');
    $enqueue($id); $run($claim($id));
    check($messages() > $before + 1 && $state($id)['announcement_state'] === 'sent', 'ручной повтор после прерывания доставляет полный анонс');

    $id = $new(); $enqueue($id);
    $queue->eraseUserData($actor, []);
    check($state($id)['announcement_state'] === 'failed' && !$jobs($id), 'удаление заданий участника снимает состояние ожидания');
} finally {
    $db->execute_query("DELETE FROM llm_jobs WHERE payload->>'$.whats_new_op'='announce' AND payload->>'$.user_id'=?", [(string)$actor]);
    foreach ($ids as $id) $db->execute_query('DELETE FROM whats_new_entries WHERE id=?', [$id]);
    $db->execute_query('DELETE FROM chat_messages WHERE user_id=?', [$bot]);
    $db->execute_query('DELETE FROM users WHERE id IN (?,?)', [$bot,$actor]);
    foreach ($options as $key=>$value) {
        if ($value === null) $db->execute_query('DELETE FROM site_options WHERE key_name=?', [$key]);
        else $config->setOption($key, $value);
    }
    $config->flushCache();
}
it_done();
