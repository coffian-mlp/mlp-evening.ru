<?php
use Infra\Database;
use LLM\LLMManager;
use LLM\MskClock;
use LLM\ResponseSanitizer;
use Tests\AddressedTransport;

require_once __DIR__ . '/helpers/addressed_reply_fixture.php';
require_once __DIR__ . '/helpers/addressed_reply_transport.php';

$state = addressedSetup();
try {
    $db = Database::getInstance()->getConnection();
    $llm = new LLMManager();
    $owner = $state['owner'];
    $bot = $state['bot'];
    $quoted = addressedMessage($owner, "**Вопрос:**\n  чей экран?");
    $db->query("UPDATE chat_messages SET created_at='2026-01-01 12:00:00' WHERE id=$quoted");
    $line = static function (int $id) use ($llm): string {
        $context = $llm->buildReplyContext(1, null, $id + 1, false, false);
        return array_column($context, 'content', 'chat_message_id')[$id];
    };
    $time = MskClock::format(strtotime('2026-01-01 12:00:00 UTC'), 'H:i');
    check($line($quoted) === "[$time] Synthetic Owner: **Вопрос:**\n  чей экран?", 'unchanged unquoted line');
    $answer = addressedMessage($bot, 'Тестовый ответ', [$quoted]);
    check(str_contains($line($answer), '[в ответ Synthetic Owner на «Вопрос: чей экран?»] Тестовый ответ'), 'other participant and plain excerpt');
    $chat = new \Domain\ChatManager();
    $drawingQuote = $chat->getMessagesForDrawing(1, $answer + 1, false)[0]['quotes'][0];
    $source = $chat->getMessageById($quoted);
    check($drawingQuote['interaction_source_version'] === $chat::interactionSourceVersion($source)
        && (int)$drawingQuote['conversation_revision'] === (int)$source['conversation_revision'], 'drawing binds the quoted source before HTML rendering');
    check(!isset($chat->getMessageById($answer)['quotes'][0]['interaction_source_version']), 'internal quote version stays outside chat API');
    $reply = addressedMessage($owner, 'Уточнение', [$answer, $quoted]);
    check(str_contains($line($reply), '[в ответ Synthetic Bot на «Тестовый ответ», Synthetic Owner на «Вопрос: чей экран?»]'), 'two quotes including bot');
    $long = addressedMessage($owner, str_repeat('я', 100));
    $three = addressedMessage($owner, 'Три', [$long, $answer, $quoted]);
    check(str_contains($line($three), str_repeat('я', 71) . '…», Synthetic Bot на «Тестовый ответ», ещё 1]'), 'bounded Unicode excerpt and count');
    check(ResponseSanitizer::clean($line($three)) === 'Три', 'copied annotated speaker prefix');
    check(ResponseSanitizer::clean('[в ответ Имя на «текст»] Готово') === 'Готово', 'copied standalone marker');

    $special = addressedMessage($owner, 'Проверка ] и «кавычек»: &amp; пример');
    $specialReply = addressedMessage($bot, 'Готово', [$special]);
    check(str_contains($line($specialReply), 'Проверка ］ и “кавычек”: & пример')
        && ResponseSanitizer::clean($line($specialReply)) === 'Готово', 'quote delimiters and decoded entities preserve the marker boundary');

    $longName = str_repeat('И', 48) . ':я';
    check(ResponseSanitizer::clean("[17:42] $longName: [в ответ Ник на «слова»] Ответ") === 'Ответ', 'annotated prefix supports the full nickname length and punctuation');

    // A guest replies to another participant. Capture the actual spontaneous request.
    addressedMessage(0, 'Ты в телевизоре', [$quoted]);
    AddressedTransport::reset([['text' => 'Тест завершён.']]);
    AddressedTransport::run(fn() => $llm->processTrigger('cron_spontaneous'));
    $payload = json_encode(AddressedTransport::$calls[0]['messages'], JSON_UNESCAPED_UNICODE);
    check(str_contains($payload, '[в ответ Synthetic Owner на «Вопрос: чей экран?»] Ты в телевизоре'), 'synthetic spontaneous provider input');
    check(str_contains($payload, 'реплика адресована X'), 'group chat prompt explains recipient');

    $db->query("UPDATE chat_messages SET is_deleted=1 WHERE id=$quoted");
    check(str_contains($line($answer), '[в ответ Synthetic Owner] Тестовый ответ'), 'deleted quote shows only its author');
    $db->query("INSERT INTO account_privacy(user_id,state,policy_version) VALUES ($owner,'withdrawn','test') ON DUPLICATE KEY UPDATE state='withdrawn'");
    check(str_contains($line($answer), '[в ответ Неактивный участник] Тестовый ответ'), 'withdrawal masks author');
    $masked = addressedMessage($bot, 'Проверка видимости', [$long]);
    check(str_contains($line($masked), '[в ответ Неактивный участник] Проверка видимости'), 'withdrawn live quote hides its text');
} finally {
    addressedCleanup($state);
}
it_done();
