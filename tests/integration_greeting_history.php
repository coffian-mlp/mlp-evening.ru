<?php
/** Greeting history is personal, bounded and separate from the active conversation. */
require_once __DIR__ . '/integration_helpers.php';

use Domain\ChatManager;
use Domain\Privacy;
use Infra\ConfigManager;
use LLM\GreetingContext;

it_require_db()->close();
$db = Infra\Database::getInstance()->getConnection();
$config = ConfigManager::getInstance();
$db->begin_transaction();
try {
    $participants = [];
    foreach (['Target', 'Bot', 'Other'] as $name) {
        $login = 'it_user_512_' . $name;
        $stmt = $db->prepare("INSERT INTO users(login,nickname,password_hash) VALUES(?,?,'disabled')");
        $stmt->execute([$login, $name . '512']);
        $participants[] = $db->insert_id;
    }
    [$user, $bot, $other] = $participants;
    $insert = function (int $author, string $text, int $hours = 48, int $deleted = 0) use ($db): int {
        $stmt = $db->prepare("INSERT INTO chat_messages(user_id,username,message,created_at,is_deleted)
            VALUES(?,'fixture',?,UTC_TIMESTAMP() - INTERVAL ? HOUR,?)");
        $stmt->execute([$author, htmlspecialchars($text, ENT_QUOTES), $hours, $deleted]);
        return (int)$db->insert_id;
    };
    $recent = fn($id, $context = []) => GreetingContext::recentBlock(new ChatManager(), $id, $bot, 'Target512', $context);
    $config->setOption('ai_memory_enabled', '1');
    for ($i = 1; $i <= 10; $i++) $insert($user, "OWN_$i " . str_repeat('я', 220));
    for ($i = 1; $i <= 7; $i++) $insert($bot, "*жест* @Target512 BOT_$i");
    $insert($user, '![рисунок](/upload/private.png) :fixture512:', 1);
    $db->query("INSERT INTO chat_stickers(code,image_url) VALUES('fixture512','/upload/private.png')");
    $insert($other, 'WRONG_AUTHOR');
    $insert($bot, '@Other512 и @Target512 WRONG_FIRST');
    $insert($bot, '@Несуществующий и @Target512 UNKNOWN_FIRST');
    $insert($bot, '@Target512 DELETED_BOT', 1, 1);
    $insert($user, 'DELETED_HUMAN', 1, 1);
    $insert($bot, '@it_user_512_Target LOGIN_MATCH');
    $inChat = [
        ['chat_message_id' => $insert($user, 'IN_DIALOGUE_HUMAN')],
        ['chat_message_id' => $insert($bot, '@Target512 IN_DIALOGUE_BOT')],
    ];
    $insert($bot, '@Target512 EXPIRED_BOT', 337);
    $insert($user, 'EXPIRED_HUMAN', 337);
    check($recent(0) === null && $recent($user) === null, 'guest and account without consent have no history');
    $stmt = $db->prepare("INSERT INTO account_privacy(user_id,state,policy_version) VALUES(?,'active',?)");
    $stmt->execute([$user, Privacy::version()]);
    $block = $recent($user, $inChat);
    check(is_string($block) && str_starts_with($block, GreetingContext::RECENT_MARKER), 'consented account gets a background block');
    $wire = (string)$block;
    foreach (['EXPIRED','OWN_3 ','BOT_3','WRONG_AUTHOR','WRONG_FIRST','UNKNOWN_FIRST','DELETED_','IN_DIALOGUE','/upload/','fixture512',str_repeat('я', 161)] as $excluded) {
        check(!str_contains($wire, $excluded), "excluded $excluded");
    }
    check(substr_count($wire,'OWN_') === 7 && substr_count($wire,'BOT_') === 4, 'eight own lines and five bot addresses including media and login');
    check(strpos($wire, 'BOT_4') < strpos($wire, 'BOT_7') && strpos($wire, 'OWN_4') < strpos($wire, 'OWN_10'), 'oldest to newest within each group');
    check(str_contains($wire,'LOGIN_MATCH') && str_contains($wire,'2 дн. назад') && str_contains($wire,'1 ч. назад'), 'login and relative UTC dates');
    check(str_contains($wire,'[картинка]') && str_contains($wire,'[стикер]'), 'media reduced to labels');
    check(LLM\LlmDebugLog::redactRecall($wire) !== $wire && GreetingContext::withoutBlockEcho($wire) === '', 'debug and output guards recognize the block');
    $three = 'Привет! Заходи. Рада тебя видеть!';
    $four = 'Привет! Заходи. Как дела, @Тест? Устраивайся поудобнее :)';
    check(GreetingContext::withoutBlockEcho($three) === $three, 'preserve three sentences and the closing line');
    check(GreetingContext::withoutBlockEcho($four) === $four, 'preserve four sentences and a late address verbatim');
    foreach ([GreetingContext::RECENT_MARKER, '"Твои последние обращения к @Тест"', '"Последние реплики участника"'] as $echo) {
        check(GreetingContext::withoutBlockEcho($four . "\n" . $echo . ' служебные данные') === $four, 'remove echoed block suffix and preserve the greeting');
    }
    check(GreetingContext::withoutBlockEcho('') === '', 'empty reply stays empty');
    check(GreetingContext::withoutBlockEcho('...') === '', 'meaningless reply is suppressed');
    check(GreetingContext::withoutBlockEcho('... ' . GreetingContext::RECENT_MARKER) === '', 'meaningless prefix is suppressed after removing echo');
    check(GreetingContext::withoutBlockEcho('SILENCE') === 'SILENCE', 'silence survives the greeting guard');
    $db->query("UPDATE account_privacy SET policy_version='old' WHERE user_id=$user");
    check($recent($user) === null, 'obsolete consent has no history');
    $stmt = $db->prepare('UPDATE account_privacy SET policy_version=? WHERE user_id=?');
    $stmt->execute([Privacy::version(), $user]);
    $config->setOption('ai_memory_enabled', '0');
    check($recent($user) === null, 'master memory switch disables history');
    $config->setOption('ai_memory_enabled', '1');
    $db->query("UPDATE account_privacy SET state='withdrawn' WHERE user_id=$user");
    check($recent($user) === null, 'withdrawn account has no history');
} finally {
    $db->rollback();
    $config->flushCache();
}
it_done();
