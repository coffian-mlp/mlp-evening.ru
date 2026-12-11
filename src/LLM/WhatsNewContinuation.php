<?php

namespace LLM;

use Domain\ChatManager;
use Domain\UserManager;
use Domain\WhatsNewLists;
use Domain\WhatsNewManager;
use Infra\ConfigManager;

final class WhatsNewContinuation
{
    /** Runs after other command continuations. A null result leaves ordinary mentions untouched. */
    public static function match(int $sourceId, int $actor, array $active): ?array
    {
        $command = null;
        foreach ($active as $candidate) {
            if ($candidate['handler_type'] === 'whats_new') {
                $command = $candidate;
                break;
            }
        }
        if (!$command || $sourceId <= 0 || $actor <= 0) return null;
        $source = (new ChatManager())->getMessageById($sourceId);
        if (!$source || $source['is_deleted'] || (int)$source['user_id'] !== $actor) return null;
        $text = trim(html_entity_decode($source['raw_message'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($text === '' || preg_match('~^[!/]~u', $text)) return null;
        $quotes = json_decode($source['quoted_msg_ids'] ?? '[]', true, 512, JSON_THROW_ON_ERROR);
        $quotes = array_values(array_map('intval', $quotes ?? []));

        $lists = new WhatsNewLists();
        $targets = $lists->quoted($quotes);
        $list = $targets[0]['list'] ?? null;
        $quote = $targets[0]['quote_id'] ?? 0;
        $address = self::withoutAddress($text);
        [$query, $intent] = self::parse($address ?? $text);
        $number = preg_match('/^№?\s*([0-9]+)$/uD', $query, $digits) ? (int)$digits[1] : null;

        $listQuestion = $intent === 'free' && preg_match('/^что\s+там\s+про\s+/iu', $query);
        // Normalizing a question must not turn an ordinary unaddressed remark into a numeric choice.
        if (!$quotes && $address === null && $intent === 'free' && !$listQuestion && !preg_match('/^(?:№\s*)?[0-9]+$/uD', $text)) return null;
        if (!$quotes && ($intent !== 'free' || $listQuestion || $number !== null)) {
            // An explicit address by number has independent access to the public archive.
            if ($address === null || $number === null) $list = $lists->personal($actor, $sourceId);
        }
        if (!$list && $address === null) return null;
        $catalog = new WhatsNewManager();
        if (count($targets) > 1) {
            $matches = [];
        } elseif ($number !== null) {
            $inList = !$list || in_array($number, WhatsNewLists::numbers($list), true);
            if (!$inList && !$quotes && $address === null && preg_match('/^[0-9]+$/D', $text)) return null;
            $entry = $inList ? $catalog->publicById($number) : null;
            $matches = $entry ? [$entry] : [];
        } else {
            $search = $list ? 'help' : $intent;
            $matches = self::findTopics($query, $catalog->publicTopics(), $search);
            // A question about an unknown topic belongs to ordinary conversation unless help was requested.
            if (!$matches && $search !== 'help') return null;
        }

        $result = [
            'command'=>$command, 'whats_new_op'=>'detail', 'entry_ids'=>array_map('intval', array_column($matches, 'id')),
            'user_id'=>$actor, 'message_id'=>$sourceId, 'username'=>$source['username'], 'message'=>$text, 'quoted_msg_ids'=>$quotes,
            'source_version'=>ChatManager::interactionSourceVersion($source), 'source_version_encoding'=>'storage_v2',
        ];
        if (count($targets) > 1) $result['whats_new_multiple_lists'] = true;
        if (count($matches) === 1) $result['entry_revision'] = (int)$matches[0]['revision'];
        if ($list) {
            $result['owner_id'] = (int)$list['owner_id'];
            $result['whats_new_list_id'] = (int)$list['id'];
            $result['whats_new_quote_id'] = $quote;
        }
        return $result;
    }

    public static function validContext(array $payload): bool
    {
        return (new WhatsNewLists())->validContext($payload);
    }

    public static function bindListPart(int $ownerId, int $sourceId, string $sourceVersion, array $ids, int $botId, int $messageId): void
    {
        (new WhatsNewLists())->bind($ownerId, $sourceId, $sourceVersion, $ids, $botId, $messageId);
    }

    /** An explicit vocative (or @mention) selects the whole public catalogue. */
    private static function withoutAddress(string $text): ?string
    {
        $config = ConfigManager::getInstance();
        $aliases = array_filter(array_map('trim', explode(',', (string)$config->getOption('ai_aliases',
            'лира, lyra, хартстрингс, lyra heartstrings, лирочка'))));
        $bot = (new UserManager())->getUserById((int)$config->getOption('ai_bot_user_id', 0));
        $names = array_map(static fn($s) => '@?' . preg_quote($s, '~'), $aliases);
        foreach (array_filter([$bot['login'] ?? '',$bot['nickname'] ?? '']) as $name) $names[] = '@' . preg_quote($name, '~');
        if (!$names) return null;
        usort($names, static fn($a, $b) => strlen($b) <=> strlen($a));
        $name = '(?:' . implode('|', $names) . ')';
        $edge = '[\s,.:;!—-]*';
        $query = preg_replace('~^(?:(?:привет|эй|а|ну)[\s,]+)?' . $name . '(?![\p{L}\p{N}_])' . $edge . '~iu', '', $text, 1, $leading);
        if ($leading) return $query;
        $query = preg_replace('~(?<![\p{L}\p{N}_])' . $name . '[\s?!.]*$~iu', '', $text, 1, $trailing);
        return $trailing ? $query : null;
    }

    private static function parse(string $query): array
    {
        $query = trim($query, " \t\r\n,?!.:");
        $query = preg_replace('/^(?:(?:а|пожалуйста)\s*[, ]+)+/iu', '', $query);
        $ask = '(?:расскажи(?:\s+мне)?\s+(?:про|о|об)|что\s+за)';
        $query = preg_replace('~^' . $ask . '(?:\s+|$)~iu', '', $query, 1, $asked);
        $help = '(?:(?:покажи|дай)(?:\s+мне)?\s+)?справк[ау](?:\s+(?:про|о|об|по))?';
        $query = preg_replace('~^' . $help . '(?:\s+|$)~iu', '', $query, 1, $requestedHelp);
        $intent = $asked ? 'ask' : 'free';
        return [trim($query, " \t\r\n,?!."), $requestedHelp ? 'help' : $intent];
    }

    /** Уверенное совпадение требует всех основ запроса в одном имени темы. */
    private static function findTopics(string $query, array $topics, string $search): array
    {
        $query = preg_replace('/^[\s«»"]+|[\s«»"]+$/u', '', MemoryRecallText::fold($query));
        if ($query === '') return [];
        $roots = match ($search) {
            'free' => [],
            'ask' => MemoryRecallText::roots($query, false, null),
            default => MemoryRecallText::roots($query, true, null),
        };
        $queryWords = $roots ? array_column(MemoryRecallText::tokens($query), 'stem', 'word') : [];
        $exact = [];
        $whole = [];
        $partial = [];
        $best = [];
        $bestScore = 0;
        foreach ($topics as $topic) {
            $overlap = [];
            foreach ([$topic['title'], ...$topic['aliases'], $topic['list_line']] as $name) {
                if ($query === MemoryRecallText::fold($name)) {
                    $exact[$topic['id']] = $topic;
                    break;
                }
                if (!$roots) continue;
                $nameTokens = MemoryRecallText::tokens($name);
                $nameRoots = $search === 'ask'
                    ? MemoryRecallText::roots($name, false, null)
                    : MemoryRecallText::roots($name, true, null);
                // Snowball strips «им» from «режим», but only «е» from «режиме».
                // Bridge a root to its stem only when that surface word occurs in the compared texts.
                $words = $queryWords + array_column($nameTokens, 'stem', 'word');
                $align = static fn($root) => $words[$root] ?? $root;
                $requested = array_unique(array_map($align, $roots));
                $named = array_unique(array_map($align, $nameRoots));
                if ($search === 'help') {
                    // Сравнение учитывает словоформу имени, а ключ балла зависит только от запроса.
                    foreach ($roots as $root) {
                        if (in_array($align($root), $named, true)) $overlap[$queryWords[$root] ?? $root] = true;
                    }
                }
                if (array_diff($requested, $named)) continue;
                if ($search === 'help') {
                    $partial[$topic['id']] = $topic;
                } elseif (!array_diff($named, $requested) && (count($requested) > 1 || count($nameTokens) === 1)) {
                    $whole[$topic['id']] = $topic;
                } elseif (count($requested) >= 2) {
                    $partial[$topic['id']] = $topic;
                }
            }
            $score = count($overlap);
            if ($score > 0 && $score >= $bestScore) {
                if ($score > $bestScore) $best = [];
                $bestScore = $score;
                if (count($best) < 5) $best[] = $topic;
            }
        }
        if ($search === 'help') return array_values($exact ?: $partial ?: $best);
        if ($exact || $whole) return array_values($exact ?: $whole);
        if ($search === 'ask' && count($partial) !== 1) return [];
        return array_values($partial);
    }
}
