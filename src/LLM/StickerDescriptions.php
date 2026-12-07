<?php

namespace LLM;

use Core\FileCache;

/** Кеш распознанных стикеров. Меняется только при обращении к конкретному коду. */
final class StickerDescriptions {
    private const PER_BUCKET = 64;
    // Восстановление после гибели воркера. HTTP распознавания ограничен 60 секундами.
    private const CLAIM_SECONDS = 120;

    public static function get(string $code, string $url, bool $cacheOnly): ?string {
        $key = hash('sha256', $code);
        $bucket = substr($key, 0, 2);
        $cache = new FileCache('sticker_descriptions');
        $entries = $cache->get($bucket, PHP_INT_MAX) ?? [];
        if ($cacheOnly && !isset($entries[$key]['description'])) return null;

        $version = self::imageVersion($url);
        if ($version === null) return null;
        $current = static fn($entry) => ($entry['version'] ?? null) === $version
            && (isset($entry['description']) || ($entry['retry_at'] ?? 0) > time() || ($entry['claimed_until'] ?? 0) > time());
        $entry = $entries[$key] ?? null;
        if ($current($entry)) return $entry['description'] ?? null;
        if ($cacheOnly || RequestDeadline::expired()) return null;

        // Резервируем распознавание до HTTP. Блокировка файла нужна только на время записи JSON.
        $claim = bin2hex(random_bytes(12));
        $entries = $cache->updateAtomic($bucket, static function ($entries) use ($key, $version, $claim, $current) {
            if ($current($entries[$key] ?? null)) return $entries;
            unset($entries[$key]);
            if (count($entries) >= self::PER_BUCKET) {
                foreach ($entries as $oldKey => $oldEntry) {
                    if (($oldEntry['claimed_until'] ?? 0) <= time()) {
                        unset($entries[$oldKey]);
                        break;
                    }
                }
                if (count($entries) >= self::PER_BUCKET) return $entries;
            }
            $entries[$key] = ['version' => $version, 'claim' => $claim, 'claimed_until' => time() + self::CLAIM_SECONDS];
            return $entries;
        });
        $entry = $entries[$key] ?? null;
        if (($entry['claim'] ?? null) !== $claim) return $current($entry) ? ($entry['description'] ?? null) : null;

        $result = RequestDeadline::expired() ? null : self::recognize($url);
        if ($result !== null && self::imageVersion($url) !== $version) $result = null;
        $entries = $cache->updateAtomic($bucket, static function ($entries) use ($key, $claim, $result, $version) {
            // Другой воркер мог получить право распознавать новую версию под этим кодом.
            if (($entries[$key]['claim'] ?? null) === $claim) {
                if ($result === null) unset($entries[$key]);
                else $entries[$key] = ['version' => $version] + $result;
            }
            return $entries;
        });
        $entry = $entries[$key] ?? null;
        return $current($entry) ? ($entry['description'] ?? null) : null;
    }

    private static function imageVersion(string $url): ?string {
        if (!VisionFormatter::isImageUrl($url)) return null;
        $path = VisionFormatter::localImagePath($url, dirname(__DIR__, 2));
        if ($path === null || !VisionFormatter::isImageUrl($path)) return null;
        $hash = @hash_file('sha256', $path);
        return $hash === false ? null : hash('sha256', $path . "\0" . $hash);
    }

    private static function recognize(string $url): ?array {
        try {
            $description = trim((string)VisionDescriber::recognizeSticker($url));
        } catch (\Exception $e) {
            error_log(sprintf('Sticker recognition: %s at %s:%d', get_class($e), basename($e->getFile()), $e->getLine()));
            return VisionDescriber::isPermanentFailure($e->getMessage())
                ? ['retry_at' => time() + VisionDescriber::FAIL_TTL] : null;
        }
        if ($description === '') return null;
        // Ответ остаётся текстом и не запускает повторную обработку Markdown-картинок.
        $description = strtr(preg_replace('/\s+/u', ' ', $description), ['[' => '(', ']' => ')']);
        return ['description' => mb_substr($description, 0, VisionDescriber::MAX_LEN)];
    }
}
