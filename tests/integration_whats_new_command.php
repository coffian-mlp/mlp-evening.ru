<?php
use Domain\BotCommandManager;
use Infra\ConfigManager;
use Infra\Database;
use LLM\BotDispatch;
use LLM\JobQueue;
use LLM\WhatsNewContinuation;
use Tests\AddressedTransport;

require __DIR__.'/helpers/addressed_reply_fixture.php';
require __DIR__.'/helpers/addressed_reply_transport.php';
it_require_db()->close();
Domain\Auth::check();
$_SESSION['user_id'] = 1;
$_SESSION['roles'] = ['admin'];
$_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
$db = Database::getInstance()->getConnection();
// Постоянные номера воспроизводят список зрителя независимо от состояния каталога стенда.
$schema = $db->query('SHOW CREATE TABLE whats_new_entries')->fetch_row()[1];
$db->query(str_replace('CREATE TABLE ', 'CREATE TEMPORARY TABLE ', $schema));
$db->query('ALTER TABLE whats_new_entries AUTO_INCREMENT=20');
$db->begin_transaction();
try {
    $fixture = addressedSetup();
    $db->query("UPDATE bot_commands SET is_active=1 WHERE command_prefix='/чтонового'");
    $command = BotCommandManager::matchCommand((new BotCommandManager())->getActive(), '/чтонового');
    check(($command['handler_type'] ?? '') === 'whats_new', 'активная команда зарегистрирована');
    check(!BotCommandManager::matchCommand([$command], '/чтоновогослово'), 'префикс требует границы слова');
    ConfigManager::getInstance()->setOption('ai_live_confirm', '1');
    $db->query('UPDATE whats_new_entries SET is_published=0');
    $enqueue = function (string $query = '/чтонового') use ($command, $fixture): int {
        $source = addressedMessage($fixture['owner'], $query);
        BotDispatch::dispatch('dynamic_command', ['message'=>$query, 'message_id'=>$source,
            'command'=>$command, 'user_id'=>$fixture['owner'], 'quoted_msg_ids'=>[]]);
        return $source;
    };
    $replies = fn(int $after) => $db->execute_query(
        'SELECT id,message,quoted_msg_ids FROM chat_messages WHERE id>? AND user_id=? ORDER BY id',
        [$after, $fixture['bot']]
    )->fetch_all(MYSQLI_ASSOC);
    $checkContext = static function (array $call, string $query): void {
        $messages = $call['messages'] ?? [];
        $system = $messages[0]['content'] ?? '';
        $input = end($messages)['content'] ?? '';
        $context = json_decode(explode("\n", $input, 2)[0], true);
        check(($context['address_name'] ?? '') === 'Synthetic Owner' && ($context['original_query'] ?? '') === $query
            && str_contains($system, 'без имени') && !str_contains($system, $query),
            'модель получает имя автора и исходный запрос отдельно от служебной инструкции');
    };
    AddressedTransport::reset([['text'=>'В этом месяце обновлений пока нет.']]);
    $listQuery = '/чтонового за этот месяц';
    $first = $enqueue($listQuery);
    addressedTick();
    $checkContext(AddressedTransport::$calls[0] ?? [], $listQuery);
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

    $db->query('UPDATE whats_new_entries SET is_published=0');
    foreach ([
        [3, 'Выделение текста в опросе', 'Оформляй варианты ответа.', []],
        [11, 'Чат и опросы в плеере', 'Голосуй поверх видео.', ['телевизор']],
        [12, 'Быстрый ввод', 'Писать в чат в режиме телевизора можно прямо с клавиатуры.', ['клавиши чата']],
    ] as [$number, $title, $line, $aliases]) {
        $db->execute_query("INSERT INTO whats_new_entries
            (id,audience,title,list_line,body,aliases,released_at,is_published)
            VALUES (?,'viewer',?,?,'Нажми «Enter».',?,UTC_TIMESTAMP(),1)",
            [$number, $title, $line, json_encode($aliases, JSON_UNESCAPED_UNICODE)]);
    }
    AddressedTransport::reset([['text'=>$intro], ['text'=>$invite]]);
    $listSource = $enqueue($listQuery);
    addressedTick();
    $checkContext(AddressedTransport::$calls[0] ?? [], $listQuery);
    $checkContext(AddressedTransport::$calls[1] ?? [], $listQuery);
    $listId = (int)$replies($listSource)[0]['id'];
    foreach ([
        ['Расскажи о телевизоре с клавиатуры', [$listId], [12], 'Нажми Enter.'],
        ['расскажи о клавишах', [], [12], 'Нажми Enter.'],
        ['что там про опросы', [], [3, 11], 'Уточни номер.'],
        ['что там про неизвестные клавиши', [], [12], 'Нажми Enter.'],
        ['расскажи о телевизоре с клавиатуры астронавта', [$listId], [12], 'Нажми Enter.'],
        ['из какого списка', [$listId, (int)$parts[0]['id']], [], 'Процитируй один список, чтобы я поняла, из какого ты выбираешь.'],
        ['космолёт', [$listId], [], 'Такой справки я не нашла. Подскажи другое название или номер из списка.'],
    ] as [$query, $quotes, $expectedIds, $expectedText]) {
        $source = addressedMessage($fixture['owner'], $query, $quotes);
        $data = WhatsNewContinuation::match($source, $fixture['owner'], [$command]);
        check(($data['entry_ids'] ?? null) === $expectedIds, 'выбор справки по запросу «'.$query.'»');
        if (!$data) continue;
        BotDispatch::dispatch('dynamic_command', $data);
        AddressedTransport::reset([['text'=>$expectedIds ? $expectedText : '@${ник}, укажи другое название.']]);
        addressedTick();
        $text = $replies($source)[0]['message'] ?? '';
        check(str_starts_with($text, $expectedText), 'текст ответа зрителю на «'.$query.'»');
        if (count($expectedIds) !== 1) $checkContext(AddressedTransport::$calls[0] ?? [], $query);
        if (count($expectedIds) > 1) {
            check(str_contains($text, '№3 — Выделение') && str_contains($text, '№11 — Чат'), 'уточнение содержит номера и названия');
        }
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
