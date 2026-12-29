<?php
require __DIR__.'/helpers/addressed_reply_fixture.php';

use Domain\ChatManager;
use Domain\SnowballMarker;

if (!is_file('/.dockerenv') || (it_config()['db']['host'] ?? '') !== 'db') it_skip('isolated Docker required');
$state = addressedSetup();
try {
    $chat = new ChatManager();
    $owner = $state['owner'];
    $bot = $state['bot'];
    $fake = "[[snowball:$bot]]";
    $human = $chat->addMessage($owner, 'Owner', "Текст\n".$fake, [], true);
    $row = $chat->getMessageById($human);
    check(!isset($row['snowball']) && str_contains($row['raw_message'], $fake) && str_contains($row['message'], $fake), 'participant marker is plain text');
    $literal = $chat->addMessage($owner, 'Owner', "Текст&#10;".$fake, [], true);
    $row = $chat->getMessageById($literal);
    check(!isset($row['snowball']) && $row['raw_message'] === htmlspecialchars("Текст&#10;".$fake), 'typed storage delimiter stays literal');
    $plain = $chat->addMessage($bot, 'Bot', "Текст\n".$fake, [], true);
    $row = $chat->getMessageById($plain);
    check(!isset($row['snowball']) && $row['raw_message'] === 'Текст', 'ordinary bot response cannot create a snowball');
    check(SnowballMarker::strip("A [[ SNOWBALL : 0 ]] B\n".$fake) === 'A   B', 'strip variants and multiple forged markers');
    $text = "В цель @Synthetic Owner <script>";
    $id = $chat->addInteractionMessageGuarded($bot, 'Bot', "$text\n$fake", [], fn()=>true, fn()=>true, true, $owner);
    $quote = addressedMessage($owner, 'Цитата', [$id]);
    $quoted = $chat->getMessageById($quote)['quotes'][0];
    check(!isset($quoted['snowball']) && !str_contains($quoted['message'], 'snowball'), 'quote is text only');
    $rows = [
        'single' => [$chat->getMessageById($id)],
        'history' => $chat->getMessages(4),
        'SSE' => $chat->getMessagesAfter($plain, gmdate('Y-m-d H:i:s')),
        'context' => $chat->getMessagesContext($id),
        'search' => $chat->searchMessages('В цель'),
        'drawing' => $chat->getMessagesForDrawing(4, null, true),
    ];
    foreach ($rows as $name => $batch) {
        $row = array_column($batch, null, 'id')[$id] ?? [];
        check(($row['snowball'] ?? null) === ['target'=>$owner] && $row['raw_message'] === htmlspecialchars($text)
            && !str_contains($row['message'], 'snowball') && !str_contains($row['message'], '<script>'), "$name exposes only trusted target and escaped text");
    }
    $found = array_column($chat->searchMessages('snowball:'), 'id');
    check(in_array($human, $found) && !in_array($id, $found), 'search excludes private marker before pagination');
    $sources = [
        'scribe' => $chat->getLiveMessagesSince($plain),
        'recap' => $chat->getUserMessagesSince($bot, 1),
        'announcement' => $chat->getAnnouncementEvidence(gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+60)),
        'index' => $chat->memorySourceRows([$id]),
        'conversation' => $chat->conversationMemoryRows(time()-60),
        'greeting' => iterator_to_array($chat->recentAddressCandidates($bot, 1)),
    ];
    foreach ($sources as $name => $batch) {
        $row = array_column($batch, null, 'id')[$id] ?? [];
        check(($row['message'] ?? $row['text'] ?? null) === htmlspecialchars($text), "$name receives clean text");
    }
    check(!in_array($id, $chat->memoryRecallIds('snowball')), 'lexical recall excludes private marker');
    $db = Infra\Database::getInstance()->getConnection();
    check($rows['drawing'][2]['_memory_signature'] === LLM\MemoryEpisodeBuilder::signature($sources['index'][0], 'chat'), 'context and index signatures match');
    $version = ChatManager::interactionSourceVersion($rows['single'][0]);
    $locked = Infra\Transaction::run($db, fn() => $chat->lockInteractionMessages([['id'=>$id, 'user_id'=>$bot, 'version'=>$version]]));
    check($locked[$id]['interaction_source_version'] === $version && $rows['drawing'][3]['quotes'][0]['interaction_source_version'] === $version,
        'drawing snapshot, quote and locked row share one version');
    $config = Infra\ConfigManager::getInstance();
    $config->setOption('ai_bot_user_id', (string)$owner);
    $previous = $chat->getMessageById($id);
    check(!isset($previous['snowball']) && $previous['raw_message'] === htmlspecialchars($text)
        && $chat->memorySourceRows([$id])[0]['message'] === htmlspecialchars($text), 'retired bot metadata remains hidden');
    check(!isset($chat->getMessageById($human)['snowball']), 'new bot identity cannot activate old participant text');
    $config->setOption('ai_bot_user_id', (string)$bot);
    $db->begin_transaction();
    try {
        $db->query('UPDATE chat_messages SET is_pinned=0 WHERE is_pinned=1');
        $db->execute_query('UPDATE chat_messages SET is_pinned=1 WHERE id=?', [$id]);
        check($chat->getPinnedMessage()['raw_message'] === htmlspecialchars($text), 'pin receives clean text');
        $db->execute_query("INSERT INTO account_privacy(user_id,state,policy_version) VALUES (?,'withdrawn','test') ON DUPLICATE KEY UPDATE state='withdrawn'", [$owner]);
        $hidden = $chat->getMessageById($id);
        check(!isset($hidden['snowball']) && !str_contains($hidden['raw_message'], 'snowball'), 'withdrawn target no longer receives an effect');
    } finally {
        $db->rollback();
    }
    $db->execute_query('UPDATE chat_messages SET is_deleted=1 WHERE id=?', [$id]);
    check(!isset($chat->getMessageById($id)['snowball']), 'deleted bot message has no effect');
} finally {
    addressedCleanup($state);
}
it_done();
