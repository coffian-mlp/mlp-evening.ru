<?php

namespace LLM;

use Domain\WhatsNewManager;

final class WhatsNewText
{
    public static function article(array $entry, bool $announcement = false, ?LLMManager $llm = null): string
    {
        $task = $announcement
            ? 'Объяви зрителям, что появилось на сайте и как этим пользоваться.'
            : 'Ответь зрителю и объясни, как пользоваться функцией.';
        $task .= ' Перескажи справку голосом Лиры. В данных ниже заголовок и утверждённый текст. '
            . 'Сохрани все шаги, их порядок, точные названия кнопок, команд и клавиш. '
            . 'Сколько нужно для полной инструкции, столько и напиши. Исключи выдуманные действия.';

        $title = $entry['title'];
        $body = $entry['body'];
        $reply = ($llm ?? new LLMManager())->liveArticleText($title, $body, $task);
        if ($reply !== null && ($announcement || !self::hasPlaceholder($reply)) && self::containsTerms($reply, WhatsNewManager::requiredTerms($body))) {
            return $reply;
        }

        $intro = $announcement ? "В чате новинка! {$title}." : "Держи справку «{$title}».";
        return $intro."\n\n".$body;
    }

    public static function hasPlaceholder(string $text): bool
    {
        $name = '(?:ник(?:нейм)?|имя|логин|пользователь|зритель|user(?:[ _-]?name)?|nick(?:[ _-]?name)?|name|login|viewer)';
        $field = '@?\s*'.$name.'(?:[ _-]+(?:зрителя|пользователя|участника))?';
        return (bool)preg_match('~\{[^{}]*\}|@\s*\$|%[\p{L}_][\p{L}\p{N}_ -]*%|\[\s*'.$field.'\s*\]|<\s*'.$field.'\s*>|\$'.$name.'\b~iu', $text);
    }

    private static function normalize(string $text): string
    {
        $text = str_replace('ё', 'е', mb_strtolower($text, 'UTF-8'));
        // Пиктограммы и знаки оформления подписи можно опустить, а вводимые символы / и + значимы.
        $text = preg_replace('/[#*0-9]\x{FE0F}?\x{20E3}|[\p{So}\p{Sk}\p{Cf}\x{FE0E}\x{FE0F}]/u', ' ', $text);
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    private static function containsTerms(string $reply, array $terms): bool
    {
        $text = self::normalize($reply);
        foreach ($terms as $literal) {
            $term = self::normalize($literal);
            // Если вся подпись состоит из пиктограмм, требуется сама пиктограмма.
            if ($term === '') {
                if (!str_contains($reply, $literal)) return false;
                continue;
            }
            $token = '(?<![\p{L}\p{M}\p{N}_/])'.preg_quote($term, '~').'(?![\p{L}\p{M}\p{N}_/])';
            if (!preg_match('~'.$token.'~u', $text)) return false;
        }
        return true;
    }

    /** Границы абзацев и строк имеют приоритет. Внутри длинной строки сохраняются целые слова. */
    public static function parts(string $text): array
    {
        $parts = [];
        $text = trim($text);
        $length = strlen($text);
        for ($offset = 0; $offset < $length; ) {
            // Читаем окно от байтового смещения, сохраняя границы символов UTF-8.
            if (!preg_match('/\G(.{1,2000})(.?)/us', $text, $window, 0, $offset)) {
                throw new \UnexpectedValueException('Текст справки не удалось разделить на сообщения UTF-8.');
            }
            $chunk = $window[1];
            $bytes = strlen($chunk);
            $skip = preg_match('/^\s$/u', $window[2]) ? strlen($window[2]) : 0;
            if ($offset + $bytes < $length) {
                if (preg_match('/\R(?=[^\r\n]*$)/u', $chunk, $line, PREG_OFFSET_CAPTURE)) {
                    $bytes = $line[0][1];
                    $skip = strlen($line[0][0]);
                } elseif (!$skip && preg_match('/\s+(?=\S*$)/u', $chunk, $space, PREG_OFFSET_CAPTURE)) {
                    $bytes = $space[0][1];
                    $skip = strlen($space[0][0]);
                } elseif (!$skip) {
                    // Слово длиннее сообщения. Учитываем следующий символ, чтобы сохранить графему на границе.
                    preg_match('/\X\z/u', $chunk.$window[2], $last, PREG_OFFSET_CAPTURE);
                    [$grapheme, $start] = $last[0];
                    // PCRE2 10.42 объединяет соседние пиктограммы даже без ZWJ.
                    $pictogram = '\p{Extended_Pictographic}[\p{M}\x{1F3FB}-\x{1F3FF}\x{E0020}-\x{E007F}]*';
                    if (preg_match('/'.$pictogram.'(?:\x{200D}'.$pictogram.')*\x{200D}?\z/u', $grapheme, $emoji, PREG_OFFSET_CAPTURE)) {
                        $start += $emoji[0][1];
                    }
                    if ($start > 0) $bytes = $start;
                }
            }
            $part = rtrim(substr($chunk, 0, $bytes));
            if ($part !== '') {
                if (strlen(htmlspecialchars($part, ENT_QUOTES, 'UTF-8')) > 65535) {
                    throw new \LengthException('Часть справки превышает размер сообщения в БД.');
                }
                $parts[] = $part;
            }
            $offset += $bytes + $skip;
            $offset += strspn($text, " \t\n\r\0\x0B", $offset);
        }
        return $parts;
    }
}
