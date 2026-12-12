<?php
use Infra\ConfigManager;
use Infra\Database;
use LLM\JobQueue;
use LLM\LLMManager;
use Tests\AddressedTransport;

require_once __DIR__ . '/helpers/addressed_reply_fixture.php';
require_once __DIR__ . '/helpers/addressed_reply_transport.php';

$state = addressedSetup();
try {
    $llm = new LLMManager();
    $queue = new JobQueue();
    $db = Database::getInstance()->getConnection();
    $botId = (int)$state['bot'];
    $posts = static fn() => $db->query("SELECT message FROM chat_messages WHERE user_id=$botId ORDER BY id")->fetch_all(MYSQLI_ASSOC);
    $trigger = static fn() => $llm->processTrigger('cron_spontaneous');

    addressedMessage($state['owner'], 'Сегодня обсуждаем музыку.');
    foreach (['mention', 'dynamic_command'] as $type) {
        $id = $queue->enqueue($type, [], 0);
        if ($type === 'mention') {
            $db->query("UPDATE llm_jobs SET created_at=NOW()-INTERVAL 1 HOUR WHERE id=$id");
        }
        AddressedTransport::reset([]);
        AddressedTransport::run($trigger);
        check(AddressedTransport::$calls === [] && $posts() === [], "$type in the queue suppresses spontaneous generation");
        $db->query("UPDATE llm_jobs SET status='done' WHERE id=$id");
    }

    AddressedTransport::reset([['seconds' => 1, 'text' => 'Мне тоже понравилась музыка.']]);
    AddressedTransport::run($trigger);
    check(array_column(AddressedTransport::$calls, 'model') === ['synthetic/main'], 'one spontaneous request goes to the primary model');
    check($posts() === [['message' => 'Мне тоже понравилась музыка.']], 'a timely spontaneous answer appears in chat');

    addressedMessage($state['owner'], 'Продолжаем обсуждать музыку.');
    $before = $posts();
    AddressedTransport::reset([['seconds' => 30, 'text' => 'Запоздалый ответ.']]);
    AddressedTransport::run($trigger);
    check(array_column(AddressedTransport::$calls, 'model') === ['synthetic/main'], 'spontaneous timeout makes no fast-stage request');
    check((AddressedTransport::$calls[0]['timeout'] ?? 0) === 25.0 && AddressedTransport::$now === 1025.0, 'transport stops at the 25-second deadline');
    check($posts() === $before, 'spontaneous timeout adds no chat message');

    $arrivingJob = 0;
    AddressedTransport::reset([[
        'seconds' => 18,
        'text' => 'Ответ после появления команды.',
        'during' => function () use ($queue, &$arrivingJob) {
            $arrivingJob = $queue->enqueue('dynamic_command', [], 0);
        },
    ]]);
    AddressedTransport::run($trigger);
    check($arrivingJob > 0 && AddressedTransport::$now === 1009.0, 'an arriving command interrupts the running request on its next progress callback');
    check(array_column(AddressedTransport::$calls, 'model') === ['synthetic/main'] && $posts() === $before, 'interruption causes neither publication nor a provider retry');
    $db->query("UPDATE llm_jobs SET status='done' WHERE id=$arrivingJob");

    $context = [['role' => 'user', 'content' => 'Синтетические данные']];
    $utilities = [
        'search query' => fn() => $llm->generateSearchQueryUtility($context, 'Найди запрос.', time()+8),
        'announcement' => fn() => $llm->forAnnouncements()->generateReply($context),
        'memory associations' => fn() => $llm->generateMemoryAssociations('Тема', 'Выбери ассоциации.', microtime(true)+2.5),
        'conversation summary' => fn() => $llm->generateConversationSummary('Беседа', microtime(true)+20),
    ];
    foreach ($utilities as $name => $call) {
        AddressedTransport::reset([['seconds' => 1, 'text' => 'Служебный результат.']]);
        $result = AddressedTransport::run($call);
        check($result === 'Служебный результат.' && array_column(AddressedTransport::$calls, 'model') === ['synthetic/fast'], "$name uses the fast model");
    }

    ConfigManager::getInstance()->setOption('ai_fast_model', 'synthetic/main');
    $sameModel = new LLMManager();
    AddressedTransport::reset([['seconds' => 41]]);
    $result = AddressedTransport::run(fn() => $sameModel->generateAddressedReply($context));
    check($result === null && array_column(AddressedTransport::$calls, 'model') === ['synthetic/main'], 'identical addressed models produce only one stage on timeout');
} finally {
    addressedCleanup($state);
}

it_done();
