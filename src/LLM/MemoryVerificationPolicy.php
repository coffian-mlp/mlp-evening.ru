<?php
namespace LLM;

/** Conservative, bounded selection. This class neither retrieves evidence nor calls a model. */
final class MemoryVerificationPolicy
{
    public const VERSION = 'memory-selection-v1';
    public const REASONS = ['candidate_past_recall','candidate_personal_fact','candidate_past_event',
        'candidate_memory_claim','not_factual','excluded_creative','excluded_path','ambiguous_scope',
        'unsupported_path','identity_unavailable','reactive_backlog','observation_error'];

    private const PAST_VERBS = '/\b(?:сказ|рассказ|подпис|напис|прочит|перечит|показ|назв|получ|утвержд|предлаг|предлож|призн|присл|реш|утверд|отброс|оста|придум|существов|работ|отмет|поддерж|созд|ответ|поясн|возраж|смея|чит|смотр|обсужд|говор|рассказыв|упомин|вспомин|выбр|выбира|помог|подар|попрос|понрав|обсуд|назыв|объясн|опис|добав|замет|отвеч|встреч|отправ|напомн|вылож|продолж|запомн|счит|относ|увлек|люб|обожа|упомян)[\p{L}]{0,6}(?:л[аио]?|лся|лась|лись)\b/iu';

    public static function decide(string $question, string $draft, array $scope = []): string
    {
        $question = preg_replace('/@[\p{L}\p{N}_-]+/u', '@Participant', mb_substr($question, 0, 8000));
        if (!in_array($scope['task'] ?? 'mention', ['mention','reply'], true)) return 'excluded_path';
        if (!in_array($scope['path'] ?? 'worker', ['worker','worker_mention'], true)) return 'unsupported_path';
        if (!($scope['identity_available'] ?? true)) return 'identity_unavailable';
        if ($scope['creative'] ?? false) return 'excluded_creative';
        if (preg_match('/(?:придумай|сочини|разыграй|напиши).{0,60}(?:сцен|шутк|истори|сказк)|(?:расскажи|скажи).{0,30}(?:шутк|анекдот)|пошути|представь.{0,20}(?:что|будто)|что\s+было\s+бы/iu', $question)) return 'excluded_creative';
        if (preg_match('~(?:^|\s)[/!][\p{L}]+|^\s*(?:нарисуй|рисуй)\b~iu', $question)) return 'excluded_path';
        $draft = preg_replace('/@[\p{L}\p{N}_-]+/u', '@Participant', ReactionParser::extract(mb_substr($draft, 0, 16000))['text']);
        $recall = preg_match('/в\s+памяти|из\s+памяти|помнишь|вспомни|помните|что\s+было|о\s+ч[её]м\s+мы\s+(?:говорили|спорили)|когда\s+мы|тот\s+вечер/iu', $question);
        $assertions = [];
        foreach (preg_split('/(?<=[.!?…])\s+|[\r\n]+/u', $draft) as $sentence) {
            $s = trim($sentence);
            if ($s === '' || str_ends_with($s, '?')) continue;
            if (preg_match('/^(?:я\s+)?(?:точно\s+)?(?:не\s+(?:помню|знаю|могу\s+вспомнить)|затрудняюсь)|^(?:кажется|возможно|может\s+быть|наверное|не\s+уверен)/iu', $s)) {
                $parts = preg_split('/\b(?:но|однако|зато)\b/iu', $s, 2);
                if (count($parts) < 2) continue;
                $s = trim($parts[1]);
            }
            $assertions[] = $s;
        }
        $text = implode(' ', $assertions);
        $questionPast = preg_match('/кто\s+первым|вспомина|раньше|в\s+прошлом|в\s+тот|когда.{0,100}(?:реш|был|были)|\b(?:был|была|было|были)\b/iu', $question) || preg_match(self::PAST_VERBS, $question);
        if ($text === '') return 'not_factual';
        $past = preg_match('/вчера|позавчера|раньше|тогда|прошл[а-яё]*|однажды|в\s+тот|\b\d{1,2}[.\/]\d{1,2}(?:[.\/]\d{2,4})?\b|\b\d{4}-\d{2}-\d{2}\b|(?:говорил[аи]?|рассказывал[аи]?|обсуждали|смотрели|выбрал[аи]?|написал[аи]?|помог[лаи]*|спорили|предпочитал[аи]?|подарил[аи]?|придумал[аи]?|запустил[аи]?|попросил[аи]?|был[аио]?|вспоминал[аи]?|приш[её]л|пришла)\b/iu', $text);
        $past = $past || preg_match(self::PAST_VERBS, $text);
        $personal = preg_match('/(?:\b(?:ты|вы|он|она)\b|@[\p{L}\p{N}_-]+).{0,100}(?:говорил|рассказывал|выбрал|написал|помог|любишь|любит|любил|обожа|нравит|увлека|фанат|поклонник|предпочита|владелец|принадлеж|был|была)|(?:слова|мнение|любим[а-яё]*)\s+@[\p{L}\p{N}_-]+/iu', $text);
        $personal = $personal || preg_match('/(?:^|[.!]\s+)[@]?[\p{Lu}][\p{L}\p{N}_-]{1,32}\s*:\s*[«„“\"]/u', $text);
        $personal = $personal || preg_match('/(?:[\p{Lu}][\p{L}\p{N}_-]{2,}|\bтебе\b|\bу\s+тебя\b).{0,80}(?:любит|любил|обожа|увлека|фанат|поклонник|нравит|предпочита|автор|владелец|придумал|рассказал|сказал|написал|создал|попросил|был)/u', $text);
        $hypothesis = preg_match('/если\s+бы|представь|допустим|в\s+сценке|\*[^*]+\*/iu', $text);
        $joke = preg_match('/шучу|это\s+шутка|понарошку/iu', $text);
        if ($joke) return ($past || $personal) ? 'ambiguous_scope' : 'excluded_creative';
        if ($hypothesis) {
            foreach ($assertions as $assertion) {
                if (preg_match('/если\s+бы|представь|допустим|в\s+сценке|\*[^*]+\*/iu', $assertion)) continue;
                if (preg_match(self::PAST_VERBS, $assertion) || preg_match('/вчера|раньше|тогда/iu', $assertion)) return 'ambiguous_scope';
            }
            return 'excluded_creative';
        }
        if (!$past && !$personal && !$recall && !$questionPast) return 'not_factual';
        if (($recall || $questionPast) && ($questionPast || $past || $personal || preg_match('/^да[,.! ]/iu', $text))) return 'candidate_past_recall';
        if (($scope['has_evidence'] ?? false) && ($past || $personal)) return 'candidate_memory_claim';
        if ($personal) return 'candidate_personal_fact';
        return $past ? 'candidate_past_event' : 'not_factual';
    }
}
