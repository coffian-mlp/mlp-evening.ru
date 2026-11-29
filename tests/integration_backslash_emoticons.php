<?php
/** MLP-477: real storage/context/generation pipeline in the synthetic Docker database. */
require_once __DIR__ . '/integration_helpers.php';
$db = it_require_db();
$users = new Domain\UserManager();
$chat = new Domain\ChatManager();
$ids = [];
class EmoticonCaptureProvider implements LLM\LLMProviderInterface {
    public array $calls = [];
    public string $reply = '';
    public function withTimeout(int $seconds): self { return $this; }
    public function askChat(array $messagesContext, string $systemPrompt): ?string {
        $this->calls[] = $messagesContext;
        return $this->reply;
    }
}
try {
    $human = $users->createUser('it_emoticon_h_' . getmypid(), 'synthetic-password', 'user', 'SyntheticHuman477');
    $bot = $users->createUser('it_emoticon_b_' . getmypid(), 'synthetic-password', 'user', 'SyntheticBot477');
    $ids = [$human, $bot];
    check(is_int($human) && is_int($bot), 'Synthetic accounts created');
    // No configured provider is constructed; the capture-only provider cannot access a network.
    $llm = (new ReflectionClass(LLM\LLMManager::class))->newInstanceWithoutConstructor();
    $provider = new EmoticonCaptureProvider();
    foreach (['botUserId'=>$bot, 'chatManager'=>$chat, 'systemPrompt'=>'', 'vlessLink'=>null,
        'providers'=>[$provider], 'fastProviders'=>[$provider]] as $key=>$value)
        (new ReflectionProperty($llm, $key))->setValue($llm, $value);
    foreach ([':\\', ':-\\', '¯\\_(ツ)_/¯', '\\o/', '\\*', '\\`'] as $i=>$text) {
        $msgId = $chat->addMessage($human, 'SyntheticHuman477', $text);
        $message = $chat->getMessageById($msgId);
        check($message['raw_message'] === $text, "Stored human bytes $i");
        check($message['message'] === $text, "Rendered human bytes $i");
        $context = $llm->buildReplyContext(24, null, null, false, false);
        $found = array_values(array_filter($context, static fn($entry) => ($entry['chat_message_id'] ?? 0) === $msgId));
        check(count($found) === 1 && str_ends_with($found[0]['content'], ': ' . $text), "Actual transcript bytes $i");
        foreach ([false, true] as $fast) {
            $provider->calls = [];
            $provider->reply = $i < 4 ? $text : 'Вот ' . $text;
            $reply = $llm->generateReply($context, '', $fast);
            check($reply === $provider->reply && count($provider->calls) === 1, "Ordinary/fast guard pipeline bytes $i");
            $wire = json_decode(json_encode(end($provider->calls), JSON_THROW_ON_ERROR), true);
            check(array_filter($wire, static fn($entry) => str_ends_with($entry['content'], ': ' . $text)) !== [], "Provider request JSON bytes $i");
        }
        // The second reply differs from the human's sender, so duplicate suppression is irrelevant.
        $replyId = $chat->addMessage($bot, 'SyntheticBot477', $reply, [$msgId]);
        $saved = $chat->getMessageById($replyId);
        check($saved['raw_message'] === $reply && $saved['message'] === $reply, "Reply storage/presentation bytes $i");
        check($saved['quotes'][0]['message'] === $text, "Quoted presentation bytes $i");
        $live = json_decode(json_encode(['type'=>'message'] + $saved, JSON_THROW_ON_ERROR), true);
        check($live['message'] === $reply, "Centrifugo/SSE payload JSON bytes $i");
        check($chat->editMessage($msgId, $human, 'Правка ' . $text) !== false
            && $chat->getMessageById($msgId)['message'] === 'Правка ' . $text, "Edit bytes $i");
    }
    foreach (['<script>alert(1)</script> :\\', '<img src=x onerror="alert(1)"> \\o/'] as $text) {
        $msgId = $chat->addMessage($human, 'SyntheticHuman477', $text);
        $message = $chat->getMessageById($msgId);
        check($message['raw_message'] === htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), 'Stored XSS is escaped');
        check(!preg_match('/<(?:script|img)\b/i', $message['message']), 'Rendered XSS remains text');
        check(substr_count($message['message'], '\\') === 1, 'XSS protection retains backslash');
    }
} finally {
    foreach ($ids as $id) {
        $stmt = $db->prepare('DELETE FROM chat_messages WHERE user_id=?');
        $stmt->bind_param('i', $id); $stmt->execute();
        $users->deleteUser($id);
    }
}
it_done();
