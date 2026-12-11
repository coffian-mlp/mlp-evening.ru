<?php

use Infra\ConfigManager;
use LLM\LLMManager;
use LLM\WhatsNewText;
use Tests\AddressedTransport;

require_once __DIR__.'/integration_helpers.php';
$probe = it_require_db();
$probe->close();
require_once __DIR__.'/helpers/addressed_reply_transport.php';
require_once __DIR__.'/helpers/addressed_reply_fixture.php';

$state = addressedSetup();
try {
    $cfg = ConfigManager::getInstance();
    foreach (['ai_live_confirm' => 1, 'ai_memory_enabled' => 1, 'ai_max_tokens' => 17000] as $key => $value) {
        $cfg->setOption($key, (string)$value);
    }
    addressedMessage($state['owner'], 'Сторонняя реплика из ленты 516.');
    $llm = new LLMManager();
    $entry = [
        'title' => 'Настройки редактора',
        'body' => "Откройте «🎨 Внешность», выберите «⌃ Скрыть».\n\nДля «всё» нажмите «T», «Е», «C», «/» и «F2».\nПример разметки ![картинка](/upload/chat/test.png).",
    ];
    $live = 'Открой внешность, выбери скрыть. Для «все» жми t, е, c, / и f2!';
    $request = static function (array $steps, bool $announcement = false) use ($entry, $llm): string {
        AddressedTransport::reset($steps);
        AddressedTransport::$now = microtime(true);
        return LLM\RequestDeadline::within(AddressedTransport::$now + 40,
            fn() => WhatsNewText::article($entry, $announcement, $llm), static fn() => AddressedTransport::$now);
    };
    $isFallback = static fn(string $answer): bool => str_ends_with($answer, "\n\n".$entry['body'])
        && mb_strlen($answer) > mb_strlen($entry['body']) + 2;

    check($request([['text' => $live]]) === $live, 'живой ответ принимает регистр, ё/е и названия без пиктограмм');
    $calls = AddressedTransport::$calls;
    check(count($calls) === 1 && $calls[0]['payload']['max_tokens'] === 17000, 'один вызов с настроенным бюджетом');
    $messages = $calls[0]['messages'];
    $data = json_decode($messages[1]['content'] ?? '', true);
    check(array_column($messages, 'role') === ['system','user'] && $data === $entry,
        'модель получает только системную инструкцию и заголовок с полным текстом в роли данных');
    check(!str_contains($messages[0]['content'], $entry['body']) && !str_contains(json_encode($messages, JSON_UNESCAPED_UNICODE), 'Сторонняя реплика'),
        'исходная справка отделена от инструкции, история отсутствует');
    check($request([['text' => $live]], true) === $live
        && str_contains(AddressedTransport::$calls[0]['messages'][0]['content'], 'что появилось'), 'живой анонс объясняет изменение');

    foreach (['@${ник}', '{имя зрителя}', '[ник]', '<ник>', '@$', '%username%', '[@nickname]'] as $placeholder) {
        check($isFallback($request([['text' => $placeholder.', '.$live]])), 'дословная справка при заготовке '.$placeholder);
    }
    foreach (['внешность' => 'оформление', ' t,' => ' test,', ' е,' => ' едино,', ' c,' => ' ctrl,', ' / ' => ' /чат ', 'f2!' => 'f20!'] as $term => $replacement) {
        check($isFallback($request([['text' => str_replace($term, $replacement, $live)]])),
            'потерянное название или короткая клавиша внутри слова: '.$term);
    }
    foreach ([
        'молчание' => [['text' => '[РЕАКЦИЯ: like] SILENCE']],
        'обрыв' => [['body' => ['choices' => [['finish_reason' => 'length', 'message' => ['content' => $live]]]]]],
        'таймаут' => [['error' => true, 'seconds' => 60]],
        'пустой текст' => [['text' => '']],
    ] as $reason => $steps) {
        check($isFallback($request($steps)), 'вступление и дословный полный текст при сбое: '.$reason);
    }

    $providerSlot = new ReflectionProperty($llm, 'providers');
    $fastSlot = new ReflectionProperty($llm, 'fastProviders');
    $fastSlot->setValue($llm, []);
    $providerSlot->setValue($llm, [new LLM\YandexGPTProvider('synthetic', 'synthetic/deepseek')]);
    check($isFallback($request([['body' => ['choices' => [['finish_reason' => 'length', 'message' => ['content' => $live]]]]]]))
        && AddressedTransport::$calls[0]['payload']['max_tokens'] === 17000, 'Yandex OpenAI использует бюджет и отбрасывает ответ с finish_reason=length');
    $providerSlot->setValue($llm, [new LLM\YandexGPTProvider('synthetic', 'synthetic')]);
    $alternative = ['message' => ['text' => $live], 'status' => 'ALTERNATIVE_STATUS_TRUNCATED'];
    check($isFallback($request([['body' => ['result' => ['alternatives' => [$alternative]]]]]))
        && AddressedTransport::$calls[0]['payload']['completionOptions']['maxTokens'] === '17000',
        'Yandex Foundation использует бюджет и отбрасывает незавершённую альтернативу');
    $alternative['status'] = 'ALTERNATIVE_STATUS_FINAL';
    check($request([['body' => ['result' => ['alternatives' => [$alternative]]]]]) === $live, 'Yandex Foundation принимает завершённый текст');
    $giga = new LLM\GigaChatProvider('synthetic');
    (new ReflectionProperty($giga, 'authCache'))->setValue($giga, (object)['accessToken' => 'synthetic', 'expiresAt' => time() + 100]);
    $providerSlot->setValue($llm, [$giga]);
    check($request([['text' => $live]]) === $live && AddressedTransport::$calls[0]['payload']['max_tokens'] === 17000,
        'у вызова GigaChat установлен бюджет из настроек');
    check($isFallback($request([['body' => ['choices' => [['finish_reason' => 'length', 'message' => ['content' => $live]]]]]])),
        'GigaChat отбрасывает ответ с finish_reason=length, даже когда все термины уже есть');
    $cfg->setOption('ai_live_confirm', '0');
    check($isFallback($request([])) && !AddressedTransport::$calls, 'выключенный live не вызывает модель');
    check((int)$cfg->getOption('ai_max_tokens') === 17000, 'настройка бюджета сохранена');

    $first = str_repeat('Я', 1300);
    $second = str_repeat('Ю', 1150);
    check(WhatsNewText::parts($first."\n\n".$second) === [$first, $second], 'разделение по абзацу');
    check(WhatsNewText::parts($first."\n2. ".$second) === [$first, '2. '.$second], 'разделение по строке шага');
    $words = array_fill(0, 750, 'Ёжик🙂<&"');
    $parts = WhatsNewText::parts(implode(' ', $words));
    check(count($parts) > 1 && implode(' ', $parts) === implode(' ', $words), 'длинный абзац разбит на границах слов без потерь');
    $long = str_repeat('🙂"<&', 8000);
    $parts = WhatsNewText::parts($long);
    check(strlen(htmlspecialchars($long, ENT_QUOTES, 'UTF-8')) > 65535 && implode('', $parts) === $long,
        'для одного длинного токена сохранены все символы в исходном порядке');
    check(!array_filter($parts, static fn($p) => mb_strlen($p) > 2000 || !mb_check_encoding($p)
        || strlen(htmlspecialchars($p, ENT_QUOTES, 'UTF-8')) > 65535), 'каждая часть помещается в TEXT после экранирования');
    foreach (["е\u{301}", "✈\u{FE0F}", '👩‍💻', '🇷🇺', '👍🏻'] as $cluster) {
        $prefix = str_repeat('🙂', 1999);
        check(WhatsNewText::parts($prefix.$cluster.'Х') === [$prefix, $cluster.'Х'],
            'граница длинного токена сохраняет графему '.$cluster);
    }
    $nbsp = "\u{00A0}";
    check(WhatsNewText::parts($first.$nbsp.$second) === [$first, $second], 'неразрывный пробел на границе');
} finally {
    addressedCleanup($state);
}
it_done();
