<?php
use Domain\BotCommandManager;
use Infra\ConfigManager;
use Infra\Database;
use LLM\BotDispatch;
use LLM\JobQueue;
use Tests\AddressedTransport;

require __DIR__.'/helpers/addressed_reply_fixture.php';
require __DIR__.'/helpers/addressed_reply_transport.php';
it_require_db()->close();
Domain\Auth::check();
$_SESSION['user_id'] = 1;
$_SESSION['roles'] = ['admin'];
$_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
$db = Database::getInstance()->getConnection();
$db->begin_transaction();
try {
    $fixture = addressedSetup();
    $db->query("UPDATE bot_commands SET is_active=1 WHERE command_prefix='/чтонового'");
    $command = BotCommandManager::matchCommand((new BotCommandManager())->getActive(), '/чтонового');
    check(($command['handler_type'] ?? '') === 'whats_new', 'активная команда зарегистрирована');
    check(!BotCommandManager::matchCommand([$command], '/чтоновогослово'), 'префикс требует границы слова');
    ConfigManager::getInstance()->setOption('ai_live_confirm', '1');
    $db->query('UPDATE whats_new_entries SET is_published=0');
    $enqueue = function () use ($command, $fixture, $db): int {
        $source = addressedMessage($fixture['owner'], '/чтонового');
        BotDispatch::dispatch('dynamic_command', ['message'=>'/чтонового', 'message_id'=>$source,
            'command'=>$command, 'user_id'=>$fixture['owner'], 'quoted_msg_ids'=>[]]);
        return $source;
    };
    $replies = fn(int $after) => $db->execute_query(
        'SELECT id,message,quoted_msg_ids FROM chat_messages WHERE id>? AND user_id=? ORDER BY id',
        [$after, $fixture['bot']]
    )->fetch_all(MYSQLI_ASSOC);
    AddressedTransport::reset([['text'=>'В этом месяце обновлений пока нет.']]);
    $first = $enqueue();
    addressedTick();
    $empty = $replies($first);
    check(count($empty) === 1 && $empty[0]['message'] === 'В этом месяце обновлений пока нет.', 'пустой список получает живую реплику');

    AddressedTransport::reset([['text'=>'[SILENCE]']]);
    $silent = $enqueue();
    addressedTick();
    check(str_contains($replies($silent)[0]['message'] ?? '', 'пока нет обновлений'), 'молчание модели заменяется подсказкой');

    $ids = [];
    for ($i=0; $i<18; $i++) {
        $db->execute_query("INSERT INTO whats_new_entries
            (audience,title,list_line,body,aliases,released_at,is_published)
            VALUES ('viewer',?,?, 'Инструкция',JSON_ARRAY(),UTC_TIMESTAMP()-INTERVAL 1 DAY,1)",
            ["Экран $i", "Функция $i ".str_repeat('текст ', 32)]);
        $ids[] = $db->insert_id;
    }
    $intro = 'Посмотрим, что появилось за месяц!';
    $invite = 'Присылай номер в течение пяти минут, а позже процитируй список. О какой новинке рассказать?';
    AddressedTransport::reset([['text'=>$intro], ['text'=>$invite]]);
    $source = $enqueue();
    $job = (int)$db->query('SELECT MAX(id) FROM llm_jobs')->fetch_row()[0];
    $db->execute_query("UPDATE llm_jobs SET status='processing',claimed_at=NOW()-INTERVAL 11 MINUTE WHERE id=?", [$job]);
    (new JobQueue())->recoverStaleCommandReplies();
    check($db->execute_query('SELECT status FROM llm_jobs WHERE id=?', [$job])->fetch_row()[0] === 'pending', 'реапер возвращает задачу выдачи в очередь');
    $db->execute_query('UPDATE llm_jobs SET run_after=NOW() WHERE id=?', [$job]);
    addressedTick();
    $parts = $replies($source);
    $text = implode("\n", array_column($parts, 'message'));
    check(count($parts) > 1 && str_contains($text, $intro) && str_contains($text, $invite), 'длинный список содержит обе живые реплики');
    preg_match_all('/№(\d+) —/u', $text, $shown);
    check(array_map('intval', $shown[1]) === array_reverse($ids), 'все постоянные номера выданы в порядке даты и ID');
    $snapshot = $db->execute_query("SELECT * FROM command_interactions WHERE type='whats_new_list' AND source_message_id=?", [$source])->fetch_assoc();
    check($snapshot && (int)$snapshot['bot_message_id'] === (int)$parts[0]['id'], 'снимок связан с первой частью списка');
    check($snapshot && strtotime($snapshot['expires_at'].' UTC') >= time()+295, 'пять минут отсчитываются от доставки');
    check(count(array_filter($parts, fn($row) => json_decode($row['quoted_msg_ids'], true) === [$source])) === count($parts), 'части ссылаются на исходную команду');
    $db->execute_query("UPDATE llm_jobs SET status='pending',run_after=NOW() WHERE id=?", [$job]);
    addressedTick();
    check(count($replies($source)) === count($parts), 'повтор ранее завершённой задачи не дублирует ответ');
    // Lose the notifier after the first committed part, then resume with a fresh worker.
    AddressedTransport::reset([['text'=>$intro], ['text'=>$invite]]);
    $interrupted = $enqueue();
    $interruptedId = (int)$db->query('SELECT MAX(id) FROM llm_jobs')->fetch_row()[0];
    $worker = new LLM\BotWorker();
    $llm = (new ReflectionProperty($worker, 'llm'))->getValue($worker);
    $unavailable = new class extends Domain\ChatManager {
        public function publishInteractionMessage(int $id): void { throw new RuntimeException('Simulated notifier outage'); }
    };
    (new ReflectionProperty($llm, 'chatManager'))->setValue($llm, $unavailable);
    AddressedTransport::run(fn() => $worker->tick());
    $committed = $replies($interrupted);
    $numbers = $db->execute_query("SELECT options_json FROM command_interactions WHERE type='whats_new_list' AND source_message_id=?",
        [$interrupted])->fetch_row();
    preg_match_all('/^№([0-9]+) — /mu', $committed[0]['message'] ?? '', $firstNumbers);
    check(count($committed) === 1 && $numbers && json_decode($numbers[0], true) === array_map('intval', $firstNumbers[1]),
        'при сбое после первой части доступны только доставленные номера');
    $db->execute_query("UPDATE llm_jobs SET run_after=NOW() WHERE id=?", [$interruptedId]);
    AddressedTransport::reset([]);
    addressedTick();
    check(array_column($replies($interrupted), 'message') === array_column($parts, 'message') && !AddressedTransport::$calls,
        'новый воркер доставляет хвост списка из сохранённого ответа без дубликатов и повторной генерации');

    foreach (['Пришли номер в течение пяти минут.', 'Вернёшься позже? Тогда позже процитируй список.'] as $incompleteInvite) {
        AddressedTransport::reset([['text'=>$intro], ['text'=>$incompleteInvite]]);
        $source = $enqueue();
        addressedTick();
        $text = implode("\n", array_column($replies($source), 'message'));
        check(str_contains($text, 'Напиши номер в течение пяти минут. Если вернёшься позже, процитируй список.'),
            'при неполном приглашении под списком остаются оба способа выбора');
    }

    $removed = $enqueue();
    $db->execute_query('UPDATE chat_messages SET is_deleted=1 WHERE id=?', [$removed]);
    addressedTick();
    check(!$replies($removed), 'удалённый источник не получает ответа');

    ob_start();
    $app = Core\Application::getInstance();
    $app->includeComponent('AdminBotCommands');
    $html = ob_get_clean();
    check(str_contains($html, '<option value="whats_new">'), 'администратор может выбрать обработчик');
    check((bool)preg_match('/<span[^>]*>Что нового<\/span>/u', $html), 'администратор видит название обработчика');
} finally {
    $db->rollback();
}
it_done();
