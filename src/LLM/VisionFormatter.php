<?php

namespace LLM;

use Infra\ConfigManager;

/**
 * Преобразует картинки из сообщений чата в мультимодальный формат OpenAI-совместимого API
 * (content-массив с частями type=text / type=image_url), чтобы vision-модели «видели» вложения.
 *
 * Картинки в чате хранятся как markdown: ![alt](/upload/chat/xxx.png).
 * Локальные файлы УМЕНЬШАЮТСЯ (GD) до превью и встраиваются как base64 data-URI:
 *  - модель НЕ фетчит удалённые URL (RouterAI/gemini принимает только инлайн-данные);
 *  - превью весит ~100–200 КБ независимо от размера оригинала (оригиналы бывают в десятки МБ);
 *  - vision-модели всё равно даунскейлят вход, потому потери качества для распознавания нет.
 * Применять только в OpenAI-совместимых провайдерах; Yandex/GigaChat используют текст как есть.
 */
class VisionFormatter {

    const MAX_IMAGES     = 3;        // не больше N картинок на запрос
    const RECENT_MSGS    = 3;        // картинки берём только из последних N сообщений (свежие/триггер)
    const MAX_DIM        = 1024;     // макс. сторона превью, px
    const JPEG_QUALITY   = 80;
    const MAX_PIXELS     = 30000000; // защита памяти: не декодируем картинки крупнее ~30 Мпикс

    private const STICKER_PATTERN = '/:([^\s:]{1,64}):/u';
    private static bool $cachedDescriptionsOnly = false;
    private static bool $plainText = false;

    /** Черновики справок могут описывать синтаксис сообщений и стикеров дословно. */
    public static function withPlainText(callable $request): mixed {
        $previous = self::$plainText;
        self::$plainText = true;
        try { return $request(); }
        finally { self::$plainText = $previous; }
    }

    /** Запасное извлечение использует весь свой бюджет на запрос конспекта. */
    public static function withCachedDescriptions(callable $request): mixed {
        $previous = self::$cachedDescriptionsOnly;
        self::$cachedDescriptionsOnly = true;
        try { return $request(); }
        finally { self::$cachedDescriptionsOnly = $previous; }
    }

    /** Развернуть картинки в messages, если включено ai_send_images. Иначе — вернуть как есть. */
    public static function maybeExpand(array $messages, ?bool $vision = null): array {
        foreach ($messages as &$message) unset($message['chat_message_id']);
        unset($message);
        if (self::$plainText) return $messages;
        $c = ConfigManager::getInstance();
        if (RequestDeadline::expired() || !$c->getOption('ai_send_images', 1)) {
            return $messages;
        }
        $vision ??= (bool)$c->getOption('ai_main_is_vision', 1);
        $directFallback = $vision && !self::$cachedDescriptionsOnly && UsageMeter::task() !== 'memory';
        $imageBudget = self::MAX_IMAGES;
        try {
            $messages = self::describeStickers($messages, $directFallback, $imageBudget);
        } catch (\Throwable $e) {
            error_log('VisionFormatter stickers: ' . get_class($e));
        }
        if (self::$cachedDescriptionsOnly) return $messages;
        // Проверка предназначена для ответа Лиры. Конспекту достаточно обычного описания.
        $checkAnatomy = UsageMeter::task() !== 'memory';
        // MLP-268: основная модель не понимает картинки → вместо мультимодального
        // разворота подставляем текстовые описания от вспомогательной vision-модели.
        if (!$vision) {
            return VisionDescriber::maybeDescribe($messages, budget: $imageBudget, checkAnatomy: $checkAnatomy);
        }
        $base = (string)$c->getOption('ai_public_base_url', 'https://mlp-evening.ru');
        $webroot = realpath(__DIR__ . '/../..'); // корень сайта (где лежит /upload)
        return self::expand($messages, $base, $webroot ?: null, $imageBudget, $checkAnatomy);
    }

    private static function describeStickers(array $messages, bool $directFallback, int &$imageBudget): array {
        $first = max(0, count($messages) - self::RECENT_MSGS);
        $codes = [];
        for ($i = count($messages) - 1; $i >= $first; $i--) {
            $text = $messages[$i]['content'] ?? null;
            if (!is_string($text) || ($messages[$i]['role'] ?? '') === 'system') continue;
            preg_match_all(self::STICKER_PATTERN, $text, $matches);
            foreach ($matches[1] as $code) $codes[$code] = $code;
        }
        if (!$codes) return $messages;
        $images = (new \Domain\StickerManager())->imagesForCodes(array_values($codes));
        $descriptions = [];
        $remaining = self::MAX_IMAGES;
        return self::expandStickers($messages, $images, self::RECENT_MSGS,
            static function (string $code, string $url) use (&$descriptions, &$remaining, $directFallback, &$imageBudget) {
                $token = ':' . $code . ':';
                if ($remaining <= 0 || RequestDeadline::expired()) return $token;
                $remaining--;
                if (!array_key_exists($code, $descriptions)) {
                    $descriptions[$code] = StickerDescriptions::get($code, $url, self::$cachedDescriptionsOnly);
                }
                $text = $descriptions[$code];
                if ($text === null && $directFallback) {
                    // Мультимодальный чат может увидеть сам стикер, даже если распознавание недоступно.
                    return "![стикер $token]($url)";
                }
                $imageBudget--;
                return $text === null ? $token : "[Стикер $token $text]";
            });
    }

    /** Заменяет известные коды в окне контекста. По умолчанию возвращает Markdown-картинку. */
    public static function expandStickers(array $messages, array $map, int $window = self::RECENT_MSGS, ?callable $render = null): array {
        $n = count($messages);
        $first = max(0, $n - $window);
        for ($i = $n - 1; $i >= $first; $i--) {
            $text = $messages[$i]['content'] ?? null;
            if (!is_string($text) || !str_contains($text, ':') || ($render && ($messages[$i]['role'] ?? '') === 'system')) continue;
            $messages[$i]['content'] = preg_replace_callback(self::STICKER_PATTERN, static function ($match) use ($map, $render) {
                $code = $match[1];
                if (!isset($map[$code])) return $match[0];
                return $render ? $render($code, $map[$code]) : '![стикер :' . $code . ':](' . $map[$code] . ')';
            }, $text);
        }
        return $messages;
    }

    /**
     * Подготовить ОДНУ картинку для отправки модели (MLP-268, зовёт VisionDescriber):
     * data-URI превью для локальных файлов или абсолютный URL, null — не картинка.
     */
    public static function resolveForModel(string $url, ?int &$storyboardFrames = null, bool $newAnimations = true): ?string {
        $c = ConfigManager::getInstance();
        $base = (string)$c->getOption('ai_public_base_url', 'https://mlp-evening.ru');
        $webroot = realpath(__DIR__ . '/../..');
        return self::resolveImage($url, rtrim($base, '/'), $webroot ?: null, $storyboardFrames, $newAnimations);
    }

    /**
     * Разворачивает картинки ТОЛЬКО из последних RECENT_MSGS сообщений и от новых к старым —
     * т.е. присылаем модели картинку из сообщения, на которое бот отвечает (свежую/триггер),
     * а не весь скроллбэк (иначе старые картинки жгут бюджет в каждом ответе и вытесняют нужную).
     *
     * $webroot задан → локальные /upload картинки ужимаются в base64-превью;
     * иначе — отдаются абсолютным URL (используется в тестах чистой логики).
     */
    public static function expand(array $messages, string $baseUrl, ?string $webroot = null, int $budget = self::MAX_IMAGES, bool $checkAnatomy = false): array {
        $base = rtrim($baseUrl, '/');
        $n = count($messages);
        $from = max(0, $n - self::RECENT_MSGS);
        for ($i = $n - 1; $i >= $from && $budget > 0; $i--) {
            $messages[$i] = self::expandOne($messages[$i], $base, $webroot, $budget, $checkAnatomy);
        }
        return $messages;
    }

    private static function expandOne(array $msg, string $base, ?string $webroot, int &$budget, bool $checkAnatomy): array {
        $content = $msg['content'] ?? '';
        if (!is_string($content) || $content === '' || $budget <= 0) {
            return $msg;
        }
        $parts = [];
        $text = trim(self::mapImages($content, static function ($alt, $url, $original) use (
            $msg, $base, $webroot, &$budget, $checkAnatomy, &$parts
        ) {
            // При наличии превью прежний формат удаляет из текста все Markdown-вложения.
            $sticker = mb_stripos($alt, 'стикер') === 0;
            $remote = !$sticker && self::remoteAnimationLink($url);
            $unexpanded = !$remote && str_starts_with($original, '![') ? '' : $original;
            if ($budget <= 0) return $unexpanded;
            $frames = 0;
            if ($remote) $budget--;
            $img = self::resolveImage($url, $base, $webroot, $frames, !$sticker);
            if ($img === null) return $unexpanded;
            if ($frames > 1) $parts[] = ['type' => 'text', 'text' => self::animationHint($frames, $url)];
            if ($checkAnatomy && ($msg['role'] ?? '') !== 'system' && !$sticker) {
                $note = VisionDescriber::chatAnatomyNote($url, $img, $frames);
                if ($note !== null) $parts[] = ['type' => 'text', 'text' => $note];
            }
            $parts[] = ['type' => 'image_url', 'image_url' => ['url' => $img]];
            if (!$remote) $budget--;
            return '';
        }));
        if (!$parts) return $msg;

        $out = [];
        if ($text !== '') {
            $out[] = ['type' => 'text', 'text' => $text];
        }
        $msg['content'] = array_merge($out, $parts);
        return $msg;
    }

    /** Markdown-вложения и прямые ссылки на анимации, которые чат показывает как картинки. */
    public static function mapImages(string $content, callable $replace): string {
        // В описаниях стикеров скобки экранированы StickerDescriptions, весь блок остаётся текстом.
        $pattern = '~\[Стикер :[^\s:]{1,64}: [^\]]*\](*SKIP)(*F)|!\[([^\]]*)\]\(([^)\s]+)\)|(?<!\S)(https://[^\s<>"()\[\]]+)~iu';
        return preg_replace_callback($pattern, static function ($match) use ($replace) {
            if (!isset($match[3])) {
                $url = $match[2];
                if (RemoteAnimation::accepts($url)) $url = str_replace('&amp;', '&', $url);
                return $replace($match[1], $url, $match[0]);
            }
            $raw = $match[3];
            if (!RemoteAnimation::accepts($raw)) $raw = rtrim($raw, '.,!;');
            if (!RemoteAnimation::accepts($raw)) return $match[0];
            // ChatManager экранирует сообщения при записи в БД. Подпись CDN зависит от точного query.
            return $replace('', str_replace('&amp;', '&', $raw), $raw) . substr($match[3], strlen($raw));
        }, $content) ?? $content;
    }

    /** data-URI уменьшенного превью (локальный файл) или абсолютный URL (внешний), либо null. */
    private static function resolveImage(string $url, string $base, ?string $webroot, ?int &$storyboardFrames, bool $newAnimations): ?string {
        $storyboardFrames = 0;
        if ($newAnimations && self::remoteAnimationLink($url)) {
            if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) return null;
            $bytes = RemoteAnimation::fetch($url);
            if ($bytes === null) return null;
            $singleGif = false;
            $gif = str_starts_with($bytes, 'GIF');
            $board = $gif ? GifStoryboard::render($bytes, $singleGif) : WebpStoryboard::render($bytes);
            if ($board !== null) {
                $storyboardFrames = $board['frames'];
                return 'data:image/jpeg;base64,' . base64_encode($board['jpeg']);
            }
            // Only a verified still image may take the single-frame preview path.
            if ($gif && !$singleGif) return null;
            $size = @getimagesizefromstring($bytes);
            if (!$size) return null;
            [$w, $h] = $size;
            if ($w < 1 || $h < 1 || $w * $h > self::MAX_PIXELS
                || $w * $h * 24 + $h * 64 > StoryboardSheet::inputBudget(PHP_INT_MAX)
                || (!$gif && !WebpStoryboard::isStill($bytes, $w, $h))) return null;
            return self::stillThumbnail($bytes, $w, $h);
        }
        if (self::imageMime($url) === null) {
            return null; // не картинка
        }
        // Локальный путь на сайте: /upload/... -> ресайз в превью + base64
        if ($url !== '' && $url[0] === '/' && $webroot !== null) {
            // MLP-357: файла нет — описывать нечего. Раньше уходил запасной абсолютный URL, модель
            // получала 404 и падала с кодом 1210 (26.09: выдуманная Лирой ссылка на «рисунок»);
            // в режиме «основная модель видит картинки» такой URL ронял весь ответ.
            $path = self::localImagePath($url, $webroot);
            if ($path === null) {
                return null;
            }
            $dataUri = self::thumbnailDataUri($path, $storyboardFrames, $newAnimations);
            if ($dataUri !== null) {
                return $dataUri;
            }
            return $base . $url; // не смогли обработать локально — запасной абсолютный URL
        }
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        if ($url !== '' && $url[0] === '/') {
            return $base . $url;
        }
        return null;
    }

    /** Читает локальный файл, ужимает через GD до MAX_DIM и возвращает data:image/jpeg;base64,... */
    private static function thumbnailDataUri(string $path, ?int &$storyboardFrames, bool $newAnimations): ?string {
        $storyboardFrames = 0;
        if (!is_file($path) || !function_exists('imagecreatefromstring')) {
            return null;
        }
        $info = @getimagesize($path);
        if (!$info) {
            return null;
        }
        [$w, $h] = $info;
        if ($w < 1 || $h < 1 || ($w * $h) > self::MAX_PIXELS) {
            return null; // битая или слишком большая по памяти — пропускаем
        }
        $isGif = ($info[2] ?? null) === IMAGETYPE_GIF;
        $animatedWebp = $newAnimations && $info[2] === IMAGETYPE_WEBP && self::hasWebpAnimationHeader($path);
        $readLimit = $isGif ? GifStoryboard::MAX_BYTES + 1 : null;
        if ($animatedWebp) {
            $readLimit = @filesize($path);
            if (!$readLimit || $readLimit > StoryboardSheet::inputBudget(StoryboardSheet::MAX_BYTES)) return null;
        }
        $bytes = @file_get_contents($path, false, null, 0, $readLimit);
        if ($bytes === false) {
            return null;
        }
        $storyboard = $isGif ? GifStoryboard::render($bytes) : null;
        if ($animatedWebp) {
            $storyboard = WebpStoryboard::render($bytes);
            if ($storyboard === null) return null;
        }
        if ($storyboard !== null) {
            $storyboardFrames = $storyboard['frames'];
            return 'data:image/jpeg;base64,' . base64_encode($storyboard['jpeg']);
        }
        return self::stillThumbnail($bytes, $w, $h);
    }

    private static function stillThumbnail(string $bytes, int $w, int $h): ?string {
        $src = @imagecreatefromstring($bytes);
        if (!$src) {
            return null;
        }

        $scale = min(1.0, self::MAX_DIM / max($w, $h));
        $nw = max(1, (int)round($w * $scale));
        $nh = max(1, (int)round($h * $scale));

        $dst = imagecreatetruecolor($nw, $nh);
        // белый фон (на случай прозрачности PNG — JPEG альфу не хранит)
        imagefilledrectangle($dst, 0, 0, $nw, $nh, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        ob_start();
        imagejpeg($dst, null, self::JPEG_QUALITY);
        $jpeg = ob_get_clean();
        // imagedestroy не нужен: с PHP 8.0 ресурсы GD — объекты, освобождаются сборщиком

        if ($jpeg === false || $jpeg === '') {
            return null;
        }
        return 'data:image/jpeg;base64,' . base64_encode($jpeg);
    }

    /** Includes ineligible absolute GIF/WebP links so a rejection keeps them in the text. */
    public static function remoteAnimationLink(string $url): bool {
        return preg_match('~^https?://~i', $url) && (RemoteAnimation::accepts($url)
            || preg_match('~\.(gif|webp)\z~i', (string)parse_url($url, PHP_URL_PATH)));
    }

    /** Pure: похоже ли на URL картинки (по расширению). Используется и VisionDescriber (MLP-268). */
    public static function isImageUrl(string $url): bool {
        return self::imageMime($url) !== null;
    }

    private static function imageMime(string $url): ?string {
        return preg_match('#\.(png|jpe?g|gif|webp|bmp)([?\#]|$)#i', $url) ? 'image' : null;
    }

    public static function animationHint(int $frames, string $url = ''): string {
        $format = $url === '' || (str_starts_with($url, '/') && preg_match('~\.gif(?:[?#]|$)~i', $url)) ? ' (GIF)' : '';
        return 'Это раскадровка анимации' . $format . ': ' . $frames . ' кадров по порядку слева направо, сверху вниз, номера в углах. Опиши, что происходит в движении целиком, а не каждый кадр по отдельности.';
    }

    public static function isLocalGif(string $url): bool {
        return self::localAnimationType($url) === IMAGETYPE_GIF;
    }

    public static function localAnimationType(string $url): ?int {
        $path = self::localImagePath($url, dirname(__DIR__, 2));
        if ($path === null) return null;
        $type = @getimagesize($path)[2] ?? null;
        if ($type === IMAGETYPE_GIF || ($type === IMAGETYPE_WEBP && self::hasWebpAnimationHeader($path))) return $type;
        return null;
    }

    private static function hasWebpAnimationHeader(string $path): bool {
        return WebpStoryboard::isAnimatedHeader((string)@file_get_contents($path, false, null, 0, 21));
    }

    /** Resolve only public site files; validate both the URL and the canonical symlink target. */
    public static function localImagePath(string $url, string $webroot): ?string {
        $path = rawurldecode(preg_split('/[?#]/', $url, 2)[0]);
        if ($path === '' || $path[0] !== '/' || str_contains($path, "\0") || str_contains($path, '\\')) return null;
        // Reject ambiguous nested escapes rather than letting another URL decoder reinterpret them.
        if (preg_match('/%[0-9a-f]{2}/i', $path)) return null;
        $blocked = ['tests', 'migrations', 'database', 'scripts', 'docs', 'dev_knowledge',
            'logs', 'cache', 'tools', 'deploy', 'node_modules'];
        $isPublic = static function (string $relative) use ($blocked): bool {
            $relative = ltrim($relative, '/');
            return !preg_match('#(^|/)\.#', $relative)
                && !in_array(explode('/', $relative, 2)[0], $blocked, true);
        };
        if (!$isPublic($path)) return null;
        $root = realpath($webroot);
        if ($root === false) return null;
        $prefix = rtrim($root, '/') . '/';
        $resolved = realpath($prefix . ltrim($path, '/'));
        if ($resolved === false || !str_starts_with($resolved, $prefix)
            || !$isPublic(substr($resolved, strlen($prefix))) || !is_file($resolved)) return null;
        return $resolved;
    }
}
