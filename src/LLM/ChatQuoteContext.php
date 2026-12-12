<?php
namespace LLM;

/** Пометка адресата из уже обработанных ChatManager цитат. */
final class ChatQuoteContext
{
    public const MAX_QUOTES = 2;

    public static function marker(array $quotes): string
    {
        if (!$quotes) return '';
        $parts = [];
        foreach (array_slice($quotes, 0, self::MAX_QUOTES) as $quote) {
            $part = self::field($quote['username']);
            if (empty($quote['is_deleted']) && empty($quote['deleted'])) {
                $plain = preg_replace('~<br\s*/?>~i', ' ', $quote['message']);
                $plain = html_entity_decode(strip_tags($plain), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $excerpt = self::field(ResponseSanitizer::stripMessageIds($plain));
                if (mb_strlen($excerpt) > 72) $excerpt = mb_substr($excerpt, 0, 71) . '…';
                $part .= ' на «' . ($excerpt !== '' ? $excerpt : 'вложение') . '»';
            }
            $parts[] = $part;
        }
        if (count($quotes) > self::MAX_QUOTES) $parts[] = 'ещё ' . (count($quotes) - self::MAX_QUOTES);
        return '[в ответ ' . implode(', ', $parts) . '] ';
    }

    private static function field(string $value): string
    {
        // Разделители пометки не должны закрываться текстом цитаты.
        return trim(preg_replace('/\s+/u', ' ', strtr($value, ['['=>'［', ']'=>'］', '«'=>'“', '»'=>'”'])));
    }
}
