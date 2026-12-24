<?php
/** MLP-476: persona assembly and actual generation requests, with a capture-only provider. */
require_once __DIR__ . '/integration_helpers.php';
$db = it_require_db();
$cfg = Infra\ConfigManager::getInstance();
$settings = [
    'ai_system_prompt' => 'Ты Лира, немного эксцентричная единорожка. Сохраняй характер.',
    'ai_chat_rules' => 'Синтетическое правило MLP476: уважай собеседников.',
    'ai_owner_user_id' => '1',
    'ai_enabled' => '1',
    'ai_live_confirm' => '1',
    'ai_memory_enabled' => '0',
    'ai_memory_recall_enabled' => '0',
    'ai_return_memory_enabled' => '0',
    'ai_debug_log' => '0',
    'ai_reactions' => '0',
];
$saved = [];
foreach (array_merge(array_keys($settings), ['ai_additional_instructions']) as $key) {
    $saved[$key] = $cfg->getOptionDetails($key)['value'] ?? null;
}

class PersonaPriorityProvider implements LLM\LLMProviderInterface {
    public array $calls = [];
    public function withTimeout(int $seconds): self { return $this; }
    public function askChat(array $messagesContext, string $systemPrompt): ?string {
        $this->calls[] = ['context' => $messagesContext, 'prompt' => $systemPrompt];
        return 'Я готова смотреть вместе!';
    }
}

try {
    foreach ($settings as $key => $value) $cfg->setOption($key, $value);
    $approved = trim(file_get_contents(__DIR__ . '/fixtures/lyra_priority_instructions.txt'));
    check(str_contains($approved, 'ты не «немного», а по-настоящему чудаковатая'), 'Утверждённый пример противоречит базовому характеру');
    $make = static function (string $extra) use ($cfg): array {
        $cfg->setOption('ai_additional_instructions', $extra);
        $llm = new LLM\LLMManager();
        $fake = new PersonaPriorityProvider();
        foreach (['providers', 'fastProviders'] as $property) {
            (new ReflectionProperty($llm, $property))->setValue($llm, [$fake]);
        }
        (new ReflectionProperty($llm, 'botUserId'))->setValue($llm, 2);
        (new ReflectionProperty($llm, 'vlessLink'))->setValue($llm, null);
        return [$llm, $fake];
    };
    $persona = new ReflectionMethod(LLM\LLMManager::class, 'personaPrompt');
    $knowledge = LLM\ChatKnowledge::forPersona(2);
    $base = $settings['ai_system_prompt'] . "\n\n" . $knowledge;
    check(str_contains($knowledge, '[Правила чата]') && str_contains($knowledge, '[Роли в чате]')
        && str_contains($knowledge, '[Рисунки]'), 'Фикстура содержит правила, роли и знания о рисунках');
    check(!str_contains($knowledge, 'Ошибки:') && str_contains($knowledge, 'Если сама заметишь на картинке явную ошибку') && str_contains($knowledge, 'по-доброму')
        && str_contains($knowledge, 'нарисованным от руки'), 'правило об изображениях отличает шутку про нейроарт от критики ручной работы');

    foreach (['', " \n\t ", "  Короткое дополнительное указание.  ", $approved] as $extra) {
        [$llm, $fake] = $make($extra);
        $prompt = $persona->invoke($llm);
        check(str_starts_with($prompt, $base), 'Характер и весь блок знаний сохранены без изменений');
        if (trim($extra) === '') {
            check($prompt === $base, 'Пустое поле: промпт точно равен характеру и знаниям');
            check(!str_contains($prompt, '[Дополнительные инструкции Лире]')
                && !str_contains($prompt, 'приоритетные инструкции владельца'), 'Пустое поле: нет заголовка и пометки приоритета');
        } else {
            check(str_ends_with($prompt, trim($extra)), 'Дополнительный текст завершает промпт персоны');
            check(strpos($prompt, '[Дополнительные инструкции Лире]') > strpos($prompt, '[Рисунки]'), 'Дополнительный блок следует после всех знаний');
            check(str_contains($prompt, 'приоритетные инструкции владельца')
                && str_contains($prompt, 'При расхождении с любым блоком выше следуй дополнительным инструкциям')
                && str_contains($prompt, 'Остальные указания выше продолжают действовать'), 'Приоритет и сохранение остальных указаний сформулированы явно');
            check(str_contains($prompt, 'Служебные задачи остаются обязательными по содержанию')
                && str_contains($prompt, 'Дополнительные инструкции определяют, как сказать это голосом Лиры'), 'Содержание служебной задачи обязательно, голос определяется дополнением');
        }
        check($persona->invoke($llm) === $prompt, 'Кеш сохраняет собранный промпт без дублирования');
    }

    [$llm, $fake] = $make($approved);
    $prompt = $persona->invoke($llm);
    check(strpos($prompt, 'немного эксцентричная') < strpos($prompt, $approved), 'Утверждённое противоречие стоит после строки базового характера');
    foreach ([false, true] as $fast) {
        $llm->generateReply([['role' => 'user', 'content' => 'Позови смотреть вместе.']], 'Обязательно ответь на текущий вопрос.', $fast);
        $request = end($fake->calls);
        check(str_starts_with($request['prompt'], $prompt), ($fast ? 'Спонтанная' : 'Обычная') . ' генерация получает полную персону с приоритетом');
        check(strpos($request['prompt'], 'Обязательно ответь на текущий вопрос.') > strpos($request['prompt'], $approved), 'Указание текущего режима сохранено после персоны');
    }
    $task = 'Сообщи, что плейлист готов; не меняй факты и адресата.';
    $text = $llm->liveTextBounded('Позови смотреть вместе.', 'вместе', time() + 15, 10, $task);
    $request = end($fake->calls);
    check($text === 'Я готова смотреть вместе!', 'Служебная генерация возвращает ответ с обязательной подстрокой');
    check($request['prompt'] === $prompt . "\n\n[Текущая служебная задача, обязательна]:\n" . $task, 'Служебная задача следует после полной персоны без изменений');
    check(str_contains(end($request['context'])['content'], LLM\LLMManager::LANG_REMINDER), 'Языковое напоминание сохранено');
    check($llm->liveTextBounded('Позови смотреть вместе.', 'отсутствующая подстрока', time() + 15, 10, $task) === null, 'Проверка обязательной подстроки остаётся действующей');
    $llm->generateBoundedUtility([], 'Utility task only', time() + 15, 10);
    check(end($fake->calls)['prompt'] === 'Utility task only', 'Utility не получает персону и дополнительные инструкции');
    check($cfg->getOption('ai_system_prompt') === $settings['ai_system_prompt']
        && $cfg->getOption('ai_chat_rules') === $settings['ai_chat_rules'], 'Исходные характер и правила в настройках не переписаны сборкой');
} finally {
    foreach ($saved as $key => $value) {
        if ($value !== null) $cfg->setOption($key, $value);
        else {
            $stmt = $db->prepare('DELETE FROM site_options WHERE key_name=?');
            $stmt->bind_param('s', $key);
            $stmt->execute();
        }
    }
    $cfg->flushCache();
}
it_done();
