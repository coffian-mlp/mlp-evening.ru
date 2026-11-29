<?php
namespace LLM;

use Infra\ConfigManager;

/** Reply-only guidance after memory selection, truncation and return focus. */
final class MemoryReplyPrompt
{
    public const RULE = '[Достоверность воспоминаний] Только для фактических утверждений о прошлом: '
        . 'утверждай связь, событие, слова или поступок участника, только если это прямо есть в переданных фрагментах памяти. '
        . 'Если фрагменты лишь похожи, противоречат друг другу или не подтверждают вывод — скажи с оговоркой '
        . '(«кажется…», «если я правильно помню…», «не уверена, но…») или честно признай, что не помнишь. '
        . 'Не придумывай связи, титулы и даты. Шутки и сценки допустимы: не выдавай вымысел за реальное воспоминание.';

    public static function apply(array $context): array
    {
        $config = ConfigManager::getInstance();
        if (!(int)$config->getOption('ai_memory_enabled', 1)) return $context;
        $markers = [LyraMemory::BLOCK_MARKER];
        if ((int)$config->getOption('ai_memory_recall_enabled', 0)) {
            $markers[] = MemoryRecallBlock::MARKER;
            $markers[] = MemoryRecallBlock::FOCUS;
        }
        if ((int)$config->getOption('ai_evening_summary_enabled', 0)) $markers[] = ConversationMemoryPolicy::SUMMARY_MARKER;
        if ((int)$config->getOption('ai_return_memory_enabled', 0)) $markers[] = ConversationMemoryPolicy::RETURN_MARKER;
        $insert = null;
        foreach ($context as $index => $message) {
            // Real chat rows cannot turn marker-like source text into a memory instruction.
            if (($message['role'] ?? '') !== 'user' || isset($message['chat_message_id'])) continue;
            $content = $message['content'] ?? null;
            if (!is_string($content)) continue;
            // Action replies also carry explicitly mentioned subjects' notes inside a JSON envelope.
            if (str_starts_with($content, '[Упомянутые участники — ')) {
                $end = strpos($content, '] ');
                $subjects = $end === false ? null : json_decode(substr($content, $end + 2), true);
                $content = is_array($subjects) && is_string($subjects['memory'] ?? null) ? $subjects['memory'] : '';
            }
            foreach ($markers as $marker) {
                if (!str_starts_with($content, $marker)) continue;
                $newline = strpos($content, "\n");
                $body = $newline === false ? '' : trim(substr($content, $newline + 1));
                if ($body === '' || $body === '[]') continue;
                if ($marker === ConversationMemoryPolicy::RETURN_MARKER) {
                    $data = json_decode($body, true);
                    if (!is_array($data) || !is_string($data['anchor'] ?? null) || trim($data['anchor']) === '') continue;
                }
                $insert = $index;
                break;
            }
        }
        // Keep the last source/focus adjacent to the existing final reply instruction.
        // Capture recomputes typed evidence indices against this final context.
        if ($insert !== null) array_splice($context, $insert, 0, [['role' => 'system', 'content' => self::RULE]]);
        return $context;
    }
}
