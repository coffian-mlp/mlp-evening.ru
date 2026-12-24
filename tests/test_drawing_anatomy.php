<?php
namespace Infra {
    final class ConfigManager {
        public static function getInstance(): self { return new self(); }
        public function getOption($key, $default = null) { return $default; }
    }
}
namespace LLM {
    final class DrawingSchedule {
        public static function run(bool $auto, callable $draw): bool { return $draw(); }
        public static function manualPublished(): void {}
    }
    final class ImageGenerator {
        public const TIMEOUT = 110;
        public static function todayCount(): int { return 0; }
        public static function bumpToday(): void { $GLOBALS['charged']++; }
    }
    final class VisionDescriber {
        public const ANATOMY_PAIR_SECONDS = 60;
        public static function checkAnatomy(string $url): array {
            $GLOBALS['checks'][] = $url;
            return array_shift($GLOBALS['answers']);
        }
        public static function describe(string $url): ?string { return $GLOBALS['description']; }
    }
    final class LLMManager {
        public string $instruction = '';
        public string $publication = '';
        public function withAddressedMessages($messages, callable $call): mixed { return $call(); }
        public function contextLimit(): int { return 5; }
        public function buildReplyContext(...$args): array { return []; }
        public function generateReply(array $context): string {
            $this->instruction = end($context)['content'];
            return 'Готово.';
        }
        public function botSay(string $message): bool { $this->publication = $message; return true; }
    }
}
namespace {
    require dirname(__DIR__) . '/autoload.php';
    $fail = 0;
    $check = static function(bool $ok, string $label) use (&$fail): void {
        echo ($ok ? '[OK] ' : '[FAIL] ') . $label . "\n";
        if (!$ok) $fail++;
    };
    $issue = ['gross'=>true, 'issues'=>['пятая нога'], 'checked'=>true];
    $other = ['gross'=>true, 'issues'=>['лишняя голова'], 'checked'=>true];
    $clean = ['gross'=>false, 'issues'=>[], 'checked'=>true];
    $invalid = ['gross'=>false, 'issues'=>[], 'checked'=>false];

    foreach ([
        ['clean', [$clean], 360, 0, true, 1, 1, 1, false],
        ['unknown', [$invalid], 360, 0, true, 1, 1, 1, false],
        ['corrected', [$issue,$clean], 360, 0, true, 2, 2, 2, false],
        ['still gross', [$issue,$other], 360, 0, true, 2, 2, 1, true],
        ['second unknown', [$issue,$invalid], 360, 0, true, 2, 2, 1, true],
        ['generation exception', [$issue], 360, 0, 'throw', 2, 1, 1, true],
        ['generation failed', [$issue], 360, 0, false, 2, 1, 1, true],
        ['short job deadline', [$issue], 100, 0, true, 1, 1, 1, true],
        ['no room for confirmation', [$issue,$clean], 169, 0, true, 1, 1, 1, true],
        ['exact redraw budget', [$issue,$clean], 1000, 190, true, 2, 2, 2, false],
        ['slow first image', [$issue], 1000, 191, true, 1, 1, 1, true],
    ] as [$name, $answers, $budget, $firstSeconds, $canGenerate, $expectedCalls, $expectedChecks, $selected, $captionIssue]) {
        $llm = new LLM\LLMManager();
        $GLOBALS['answers'] = $answers;
        $GLOBALS['checks'] = [];
        $GLOBALS['charged'] = 0;
        $GLOBALS['description'] = $name === 'still gross' ? null : 'Описание.';
        $calls = [];
        $now = 1000.0;
        $generator = static function(string $prompt) use (&$calls, &$now, $firstSeconds, $canGenerate): ?string {
            $calls[] = $prompt;
            if (count($calls) === 1) $now += $firstSeconds;
            if (count($calls) === 2 && $canGenerate === 'throw') throw new \RuntimeException('synthetic');
            if (count($calls) === 2 && !$canGenerate) return null;
            return '/upload/lyra/test_' . count($calls) . '.jpg';
        };
        $clock = static function() use (&$now): float { return $now; };
        LLM\RequestDeadline::within($now + $budget, fn() => (new LLM\LyraArtist($llm))->handleDraw(
            ['command_prefix'=>'/нарисуй'], ['message'=>'/нарисуй робот', 'username'=>'Автор'], $generator), $clock);
        $check(count($calls) === $expectedCalls && count($GLOBALS['checks']) === $expectedChecks, $name . ' — число генераций и проверок');
        $check(str_contains($llm->publication, '/test_' . $selected . '.jpg') && $GLOBALS['charged'] === 1, $name . ' — опубликованный рисунок и дневной лимит');
        $check(str_contains($llm->instruction, 'пятая нога') === $captionIssue && !str_contains($llm->instruction, 'лишняя голова'), $name . ' — замечания к опубликованному рисунку');
        if ($expectedCalls === 2) $check(isset($calls[1]) && str_starts_with($calls[1], $calls[0]) && strlen($calls[1]) > strlen($calls[0]), $name . ' — исходное задание усилено');
    }
    echo $fail ? "FAIL: $fail\n" : "ALL PASS\n";
    exit($fail ? 1 : 0);
}
