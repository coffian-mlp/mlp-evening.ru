<?php

namespace LLM;

use Core\FileCache;
use Infra\ConfigManager;

/**
 * Вспомогательная vision-модель (MLP-268): когда ОСНОВНАЯ модель бота не
 * понимает картинки (ai_main_is_vision=0), изображения из последних сообщений
 * описываются отдельной быстрой vision-моделью, и в контекст основной LLM
 * вместо markdown-картинки подставляется текст «[Картинка: …]».
 *
 * Промпт помощника намеренно простой, без характера Лиры; ответ жёстко
 * обрезается. Описания кешируются (cache/vision/<md5(url)>.json, TTL 7 дней);
 * сбойные/пустые НЕ кешируются — попробуем в следующий раз.
 * Ошибка помощника не роняет ответ бота: картинка остаётся ссылкой, как раньше.
 */
class VisionDescriber {

    const MAX_IMAGES = VisionFormatter::MAX_IMAGES;   // тот же бюджет, что у мультимодального пути
    const RECENT_MSGS = VisionFormatter::RECENT_MSGS; // и то же окно свежести
    const CACHE_TTL = 604800; // 7 дней
    /** MLP-357: картинку, которую провайдер отверг (4xx, код 1210), час не пробуем снова. */
    const FAIL_TTL = 3600;
    const MAX_LEN = 1000;     // единый предел длины описания картинки, символов
    const MAX_LEN_STORYBOARD = self::MAX_LEN;

    const PROMPT = 'Опиши изображение подробно и по делу: что изображено, какой текст виден (процитируй), обстановка. 2–4 предложения на русском. Без вступлений, оценок и вопросов.';

    private const DEFAULT_CHECK_MODEL = 'google/gemini-3.8-flash';
    // В исследовании p95 одного просмотра составил 9,05 с, максимум успешного — 13,98 с.
    private const ANATOMY_CALL_SECONDS = 15;
    public const ANATOMY_PAIR_SECONDS = 2 * self::ANATOMY_CALL_SECONDS;
    private const ANATOMY_PROMPT = <<<'PROMPT'
Ты проверяешь анатомию персонажей на рисунке. Ответишь одной строкой JSON, без Markdown и пояснений.
Сначала осмотри снизу вверх каждую фигуру в отдельности. Сосчитай ноги на поверхности и ноги в воздухе у одного персонажа, включая механические. Проверь сумму. У пони MLP всего четыре ноги; если на виду больше четырёх, это грубая ошибка. Скрытую дальнюю ногу нельзя объявлять недостающей. Затем осмотри концы ног, особенно у второстепенных пони, которые машут, держат вещи или указывают. Отдельные пальцы кисти, подушечки или пальцы лапы вместо цельного копыта — грубая ошибка. Жест цельным копытом, рисунок руки на плакате и швы на доспехе допустимы. Механическая кисть допустима, но конечность с ней всё равно входит в общий счёт. У единорога один рог, у пегаса два крыла. Явно лишняя голова, хвост, крыло или рог, сросшиеся тела, явно недостающая часть тела или разрушенное лицо также считаются грубой ошибкой.
Формат ответа при доказанном дефекте: {"gross":true,"issues":["описание видимого дефекта и его места"]}. При нормальной анатомии или неясном силуэте: {"gross":false,"issues":[]}.
PROMPT;
    private const UNCHECKED = ['gross' => false, 'issues' => [], 'checked' => false];

    /**
     * Заменяет markdown-картинки последних RECENT_MSGS сообщений текстовыми
     * описаниями (от новых к старым, бюджет MAX_IMAGES). Сообщения с
     * не-строковым content (мультимодальные) не трогаются — это же исключает
     * рекурсию при вызове самого помощника через общие провайдеры.
     */
    public static function maybeDescribe(array $messages, ?callable $model = null, ?FileCache $cache = null, int $budget = self::MAX_IMAGES, bool $checkAnatomy = false): array {
        $n = count($messages);
        $from = max(0, $n - self::RECENT_MSGS);
        for ($i = $n - 1; $i >= $from && $budget > 0; $i--) {
            $content = $messages[$i]['content'] ?? '';
            if (!is_string($content) || $content === '') {
                continue;
            }
            $checkMessage = $checkAnatomy && ($messages[$i]['role'] ?? '') !== 'system';
            $messages[$i]['content'] = VisionFormatter::mapImages($content,
                function ($alt, $url, $original) use (&$budget, $model, $cache, $checkMessage) {
                    if ($budget <= 0) {
                        return $original;
                    }
                    $sticker = mb_stripos($alt, 'стикер') === 0;
                    // Даже неудачная внешняя загрузка расходует одну попытку из бюджета сообщения.
                    $remote = !$sticker && VisionFormatter::remoteAnimationLink($url);
                    if ($remote) $budget--;
                    $imagePart = null;
                    $frames = 0;
                    $desc = self::describe($url, $model, $cache, $imagePart, $frames, !$sticker);
                    if ($desc === null) {
                        return $original; // не смогли — оставляем markdown как раньше
                    }
                    if (!$remote) $budget--;
                    // MLP-292: alt «стикер …» приходит из expandStickers — метим отдельно,
                    // чтобы Лира отличала стикер от присланной картинки.
                    $label = $sticker ? 'Стикер' : 'Картинка';
                    if ($checkMessage && $label === 'Картинка') {
                        $note = self::chatAnatomyNote($url, $imagePart, $frames, $cache);
                        if ($note !== null) $desc .= "\n" . $note;
                    }
                    return '[' . $label . ': ' . $desc . ']';
                }
            );
        }
        return $messages;
    }

    /** Помощник не должен расходовать остаток времени, отведённый на сам ответ в чате. */
    public static function chatAnatomyNote(string $url, ?string $imagePart, int $frames, ?FileCache $cache = null): ?string {
        if ($frames > 1) return null;
        $deadline = min(RequestDeadline::now() + self::ANATOMY_PAIR_SECONDS, (RequestDeadline::at() ?? INF) - 8);
        $result = RequestDeadline::within($deadline,
            fn() => self::checkAnatomy($url, null, $cache, $imagePart, $frames));
        return $result['gross'] ? 'Ошибки: ' . implode('; ', $result['issues']) : null;
    }

    /** Описание картинки: кеш → vision-модель. null = не смогли (НЕ кешируется). */
    public static function describe(string $url, ?callable $model = null, ?FileCache $cache = null,
        ?string &$imagePart = null, int &$frames = 0, bool $newAnimations = true): ?string {
        $imagePart = null;
        $frames = 0;
        $remote = $newAnimations && VisionFormatter::remoteAnimationLink($url);
        if (!$remote && !VisionFormatter::isImageUrl($url)) {
            return null; // не картинка — без обращений к кешу/конфигу (pure-гейт)
        }
        if (str_starts_with($url, '/') && VisionFormatter::localImagePath($url, dirname(__DIR__, 2)) === null) {
            return null; // A cached description must not bypass the local file access boundary.
        }

        $cache = $cache ?? new FileCache('vision');
        $boardKey = md5($url . '|animation-storyboard-v1');
        if ($remote) {
            // Запись раскадровки хранит число кадров, чтобы на попадании пропустить загрузку и анатомию.
            $hit = $cache->get($boardKey, self::CACHE_TTL);
            if (isset($hit['d']) && $hit['d'] !== '' && ($hit['frames'] ?? 0) > 1) {
                $frames = $hit['frames'];
                return $hit['d'];
            }
        }
        $localType = VisionFormatter::localAnimationType($url);
        if ($remote || $localType === IMAGETYPE_GIF || ($newAnimations && $localType === IMAGETYPE_WEBP)) {
            if (RequestDeadline::expired()) return null;
            $imagePart = VisionFormatter::resolveForModel($url, $frames, $newAnimations);
            if ($remote && $imagePart === null) return null;
        }
        $key = md5($url);
        if ($frames > 1) {
            $key = $localType === IMAGETYPE_GIF ? md5($url . '|gif-storyboard-v1') : $boardKey;
        }

        $hit = $cache->get($key, self::CACHE_TTL);
        if ($hit !== null && isset($hit['d']) && $hit['d'] !== '') {
            return $hit['d'];
        }
        // MLP-357: недавно провайдер отверг эту картинку — не повторяем на каждой сборке контекста.
        if ($cache->get($key . '_fail', self::FAIL_TTL) !== null) {
            return null;
        }

        if (RequestDeadline::expired()) return null;

        // Non-GIF previews are lazy; injected models keep the original URL for these images.
        if ($imagePart === null && $model === null) {
            $imagePart = VisionFormatter::resolveForModel($url, $frames, $newAnimations);
        }
        $input = $imagePart ?? ($model !== null ? $url : null);
        if ($input === null) {
            return null; // не смогли подготовить превью
        }

        try {
            if (RequestDeadline::expired()) return null;
            $desc = $model !== null ? $model($input, null, $frames) : self::callModel($input, null, $frames, sourceUrl: $url);
        } catch (\Throwable $e) {
            error_log('VisionDescriber: ' . get_class($e) . ': ' . $e->getMessage());
            if (self::isPermanentFailure($e->getMessage())) {
                $cache->set($key . '_fail', ['fail' => time(), 'url' => $url, 'why' => mb_substr($e->getMessage(), 0, 200)]);
            }
            return null;
        }

        $desc = trim((string)$desc);
        if ($desc === '') {
            return null; // пустое не кешируем — попробуем в следующий раз
        }
        $maxLen = $frames > 1 ? self::MAX_LEN_STORYBOARD : self::MAX_LEN;
        if (mb_strlen($desc) > $maxLen) {
            $desc = mb_substr($desc, 0, $maxLen - 1) . '…';
        }

        $entry = ['d' => $desc, 'url' => $url];
        if ($remote && $frames > 1) $entry['frames'] = $frames;
        $cache->set($key, $entry);
        return $desc;
    }

    /**
     * checked=true означает, что получен валидный первый просмотр для выбора рисунка.
     * gross=true требует двух положительных ответов. Сбой подтверждения допускает повтор.
     * Готовое превью из того же запроса позволяет повторно использовать ресайз.
     */
    public static function checkAnatomy(string $url, ?callable $model = null, ?FileCache $cache = null,
        ?string $imagePart = null, int $frames = 0): array {
        if ($frames > 1 || !VisionFormatter::isImageUrl($url)) return self::UNCHECKED;
        if (str_starts_with($url, '/') && VisionFormatter::localImagePath($url, dirname(__DIR__, 2)) === null) {
            return self::UNCHECKED;
        }

        try {
            if ($imagePart === null && VisionFormatter::isLocalGif($url)) {
                if (RequestDeadline::expired()) return self::UNCHECKED;
                $imagePart = VisionFormatter::resolveForModel($url, $frames, false);
                if ($frames > 1 || $imagePart === null) return self::UNCHECKED;
            }
            // Отдельный ключ в кеше описаний сохраняет их прежний формат и независимый TTL.
            $cache ??= new FileCache('vision');
            $config = ConfigManager::getInstance();
            $providerKey = (string)$config->getOption('ai_vision_provider', 'routerai');
            $modelName = trim((string)$config->getOption('ai_vision_check_model', '')) ?: self::DEFAULT_CHECK_MODEL;
            $key = md5($url) . '_anatomy_b3_confirmed_' . md5($providerKey . '|' . $modelName);
            $cached = $cache->get($key, self::CACHE_TTL);
            if ($cached !== null && ($cached['checked'] ?? false) === true) return $cached;

            if (RequestDeadline::expired()) return self::UNCHECKED;
            $imagePart ??= $model !== null ? $url : VisionFormatter::resolveForModel($url, $frames, false);
            if ($imagePart === null || $frames > 1 || RequestDeadline::expired()) return self::UNCHECKED;
            $ask = $model !== null
                ? static fn() => $model($imagePart, self::ANATOMY_PROMPT)
                : static fn() => self::callModel($imagePart, self::ANATOMY_PROMPT, anatomyModel: $modelName, providerKey: $providerKey);
            $result = self::anatomyPass($ask);
            if ($result['gross']) {
                // Независимый запрос: тот же снимок и промпт, без подсказки из первого ответа.
                $result = self::anatomyPass($ask);
                if (!$result['gross']) {
                    $reason = $result['checked'] ? 'disagreement' : 'unavailable';
                    error_log('VisionDescriber anatomy unconfirmed: ' . $reason);
                    if (!$result['checked']) {
                        // Первое наблюдение пригодно для выбора. Незавершённую пару не кешируем.
                        return ['gross' => false, 'issues' => [], 'checked' => true];
                    }
                }
            }
            if ($result['checked']) $cache->set($key, $result);
            return $result;
        } catch (\Throwable $e) {
            error_log('VisionDescriber anatomy: ' . get_class($e));
            return self::UNCHECKED;
        }
    }

    private static function anatomyPass(callable $ask): array {
        if (RequestDeadline::expired()) return self::UNCHECKED;
        try {
            $reply = RequestDeadline::within(RequestDeadline::now() + self::ANATOMY_CALL_SECONDS, $ask);
            return self::parseAnatomy($reply);
        } catch (\Throwable $e) {
            error_log('VisionDescriber anatomy: ' . get_class($e));
            return self::UNCHECKED;
        }
    }

    private static function parseAnatomy(?string $reply): array {
        // Сохраняем различие между JSON-массивом [] и объектом {}, включая пустые.
        $data = json_decode($reply ?? '');
        if (!$data instanceof \stdClass || count(get_object_vars($data)) !== 2
            || !is_bool($data->gross ?? null) || !is_array($data->issues ?? null)
            || $data->gross !== ($data->issues !== [])) return self::UNCHECKED;
        $issues = [];
        foreach ($data->issues as $issue) {
            if (!is_string($issue)) return self::UNCHECKED;
            $issue = trim(preg_replace('/[\p{Z}\p{C}\s]+/u', ' ', $issue));
            if ($issue === '') return self::UNCHECKED;
            if (count($issues) < 4) $issues[] = mb_substr($issue, 0, 200);
        }
        return ['gross' => $data->gross, 'issues' => $issues, 'checked' => true];
    }

    /** Живой вызов vision-модели через существующие OpenAI-совместимые провайдеры. */
    /**
     * Разовый vision-вызов с собственным промптом и без кеша (MLP-337: /яос с картинкой).
     * null — провайдер не настроен, картинка не разрешилась или сбой.
     */
    public static function describeWith(string $url, string $prompt): ?string {
        $frames = 0;
        $imagePart = VisionFormatter::resolveForModel($url, $frames);
        if ($imagePart === null) return null;
        try {
            $out = self::callModel($imagePart, $prompt, $frames, sourceUrl: $url);
        } catch (\Throwable $e) {
            error_log('VisionDescriber::describeWith: ' . $e->getMessage());
            return null;
        }
        $out = trim((string)$out);
        return $out !== '' ? $out : null;
    }

    /** Один HTTP-вызов; внешний дедлайн этапа распространяется и на подготовку изображения. */
    public static function recognizeSticker(string $url): ?string {
        $frames = 0;
        $part = VisionFormatter::resolveForModel($url, $frames, false);
        if ($part === null || RequestDeadline::expired()) return null;
        return self::callModel($part, null, $frames, true);
    }

    private static function callModel(string $imagePart, ?string $promptOverride = null, int $storyboardFrames = 0, bool $sticker = false,
        ?string $anatomyModel = null, ?string $providerKey = null, string $sourceUrl = ''): ?string {
        $c = ConfigManager::getInstance();
        $providerKey ??= (string)$c->getOption('ai_vision_provider', 'routerai');
        $modelName = $anatomyModel ?? (string)$c->getOption('ai_vision_model', 'google/gemma-3-27b-it');
        $anatomy = $anatomyModel !== null;
        // MLP-275: промпт помощника настраивается из дашборда (пустой = дефолт). MLP-337: явный промпт вызова — приоритетнее.
        $prompt = $promptOverride ?? (trim((string)$c->getOption('ai_vision_prompt', '')) ?: self::PROMPT);
        if ($storyboardFrames > 1) $prompt .= "\n" . VisionFormatter::animationHint($storyboardFrames, $sourceUrl);

        // socks5-прокси поддерживаем; vless — нет (помощник по умолчанию на RouterAI, ему прокси не нужен).
        $proxy = (string)$c->getOption('ai_proxy_url', '');
        $proxy = (strpos($proxy, 'socks5') === 0) ? str_replace('socks5://', 'socks5h://', $proxy) : null;

        // В исследовании B3 проверен с потолком 1536 токенов, включая reasoning.
        $maxTokens = $anatomy ? min(1536, TokenBudget::fromConfig()) : null;
        $provider = null;
        if ($providerKey === 'routerai' && ($k = $c->getOption('ai_routerai_key', ''))) {
            $router = new RouterAIProvider($k, $modelName, null, $maxTokens);
            $provider = $anatomyModel === self::DEFAULT_CHECK_MODEL
                ? $router->withReasoningEffort('low') : $router->withConfiguredReasoning();
        } elseif ($providerKey === 'openrouter' && ($k = $c->getOption('ai_openrouter_key', ''))) {
            $provider = new OpenRouterProvider($k, $modelName, $proxy, $maxTokens);
        } elseif ($providerKey === 'openai' && ($k = $c->getOption('ai_openai_key', ''))) {
            $provider = new OpenAIProvider($k, $modelName, $c->getOption('ai_openai_base_url', 'https://api.openai.com/v1/chat/completions'), $proxy, $maxTokens);
        }
        if ($provider === null) {
            error_log("VisionDescriber: провайдер '{$providerKey}' не настроен (нет ключа)");
            return null;
        }

        // Массив-content провайдеры передают в API как есть (VisionFormatter его не трогает).
        $messages = [[
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => 'Что на картинке?'],
                ['type' => 'image_url', 'image_url' => ['url' => $imagePart]],
            ],
        ]];

        $t0 = microtime(true);
        $singleCall = $sticker || $anatomy;
        $logRequest = $singleCall ? ['task' => $anatomy ? 'anatomy_check' : 'sticker_description'] : ['system' => $prompt, 'messages' => $messages];
        try {
            $out = $singleCall
                ? UsageMeter::within('vision', fn() => $provider->askChat($messages, $prompt))
                : UsageMeter::ask('vision',$provider,$messages,$prompt);
        } catch (\Throwable $e) {
            $cut = $e instanceof TruncatedResponseException; // MLP-348: обрыв по потолку токенов
            LlmDebugLog::log('vision', $providerKey, $modelName, $logRequest,
                $singleCall ? null : ($cut ? $e->partial : $e->getMessage()), $cut ? 'truncated' : 'error',
                (int)round((microtime(true) - $t0) * 1000), $singleCall ? $e : null);
            throw $e; // describe() выше сам решает, что делать со сбоем
        }
        LlmDebugLog::log('vision', $providerKey, $modelName, $logRequest,
            $singleCall ? null : (string)$out, 'ok', (int)round((microtime(true) - $t0) * 1000));
        return $out;
    }

    /**
     * Pure (MLP-357): провайдер отверг саму картинку — постоянная ошибка, её можно кешировать:
     * код провайдера 1210 («ошибка формата картинки») или клиентская 4xx, кроме 408 и 429.
     * Таймауты, 5xx и 429 — временные: такую картинку надо пробовать снова.
     */
    public static function isPermanentFailure(string $message): bool {
        if (preg_match('/\b1210\b/', $message)) {
            return true;
        }
        if (preg_match('/HTTP Error (4\d\d)\b/', $message, $m) || preg_match('/\bcode\W{0,4}(4\d\d)\b/', $message, $m)) {
            return !in_array((int)$m[1], [408, 429], true);
        }
        return false;
    }
}
