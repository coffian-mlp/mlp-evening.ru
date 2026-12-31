<?php
namespace LLM;

use Domain\BotMemoryManager;
use Domain\UserManager;

/** Resolve explicit command subjects independently of the author and command recipient. */
final class CommandMentionContext
{
    public const MAX_USERS = 5;
    /** Рисунок показывает всех названных участников, поэтому предел выше, чем у ответов и памяти. */
    public const MAX_DRAWING_USERS = 12;

    public static function names(string $text): array
    {
        preg_match_all('/(?<![\p{L}\p{N}_@])@([\p{L}\p{N}_-]+)(?![\p{L}\p{N}_-])/u', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $matches);
        return array_values(array_unique(array_map('mb_strtolower', $matches[1])));
    }

    public static function resolve(string $text, callable $lookup, ?array $directory = null, int $limit = self::MAX_USERS): array
    {
        $users = [];
        $subjects = $directory === null ? array_map($lookup, array_slice(self::names($text), 0, $limit))
            : array_column(\Domain\UserMention::matches(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $directory), 'user');
        foreach ($subjects as $user) {
            if (!$user || (int)($user['id'] ?? 0) <= 0) continue;
            $id = (int)$user['id'];
            if (!isset($users[$id]) && count($users) >= $limit) break;
            $users[$id] = ['id' => $id,
                'login' => mb_substr(BotMemoryManager::normalizeText((string)$user['login']), 0, 80),
                'nickname' => mb_substr(BotMemoryManager::normalizeText((string)($user['nickname'] ?? $user['login'])), 0, 100)];
        }
        return array_values($users);
    }

    public static function build(LLMManager $llm, string $text, int $limit = self::MAX_USERS): array
    {
        if (!str_contains($text, '@')) return ['users' => [], 'memory' => null];
        $users = self::resolve($text, (new UserManager())->findByLoginOrNickname(...), \Domain\UserMention::directory(), $limit);
        $memory = null;
        if ($users) {
            try { $memory = (new LyraMemory($llm))->buildPromptBlock(array_column($users, 'id'), false); }
            catch (\Throwable $e) { error_log('Command subject memory unavailable: ' . get_class($e)); }
        }
        return ['users' => $users, 'memory' => $memory];
    }
}
