<?php
namespace Infra {
    final class ConfigManager {
        public static function getInstance(): self { return new self(); }
        public function getOption($key, $default = null) {
            return match ($key) {
                'ai_image_daily_limit' => 2,
                'ai_image_style_prompt' => 'TEST_STYLE {technique}. Subject:',
                'ai_image_techniques' => 'TEST_TECHNIQUE',
                default => $default,
            };
        }
    }
}

namespace LLM {
    final class ImageGenerator {
        public static int $count = 0;
        public static array $calls = [];
        public static ?string $result = null;
        public static function todayCount(): int { return self::$count; }
        public static function bumpToday(): void { self::$count++; }
        public static function generate(string $prompt): ?string {
            self::$calls[] = $prompt;
            return self::$result;
        }
    }
}

namespace {
require_once __DIR__.'/../autoload.php';

use LLM\AnnouncementContent;
use LLM\ImageGenerator;
use LLM\LLMManager;

function check535(bool $ok, string $label): void {
    if (!$ok) { echo "FAIL $label\n"; exit(1); }
    echo "OK $label\n";
}

final class ManualWriter535 extends LLMManager {
    public array $calls = [];
    public array $drafts = [];
    public int $selected = 0;
    public function __construct() {}
    public function forAnnouncements(): LLMManager { $this->selected++; return $this; }
    public function liveTextBounded(string $instruction, ?string $mustContain, int $deadlineSec, int $timeoutSec = 10,
        ?string $trustedTask = null, ?array $actionContext = null): ?string {
        $this->calls[] = [$instruction,$trustedTask,$deadlineSec];
        return array_shift($this->drafts);
    }
}

$writer = new ManualWriter535();
$content = new AnnouncementContent($writer);
$facts = [
    'manual'=>true, 'text_mode'=>'generate', 'text_prompt'=>'TEXT_TASK', 'image_mode'=>'generate',
    'image_prompt'=>'IMAGE_TASK', 'chat'=>[['text'=>'CHAT_MARKER']], 'occurrence'=>['title'=>'EVENT_MARKER'],
    'snapshot'=>['stories'=>[['titles'=>['EPISODE_MARKER']]]],
];
$writer->drafts = ['С праздником!'];
check535($content->generateText($facts,'manual',0,'EDITOR_FEEDBACK','PREVIOUS_DRAFT')==='С праздником!',
    'free text with no number, date, URL or first person requirement');
[$prompt,$task] = $writer->calls[0];
check535($writer->selected===1 && str_contains($task,'Лиры') && str_contains($prompt,'1024'),
    'announcement model, persona and photo caption limit');
check535(str_contains($prompt,'TEXT_TASK') && str_contains($prompt,'EDITOR_FEEDBACK') && str_contains($prompt,'PREVIOUS_DRAFT'),
    'owner assignment, corrections and draft reach the writer');
check535(!preg_match('/CHAT_MARKER|EVENT_MARKER|EPISODE_MARKER|IMAGE_TASK|mlp-evening\.ru/', $prompt.$task),
    'writer excludes schedule, playlist, chat and image description');

$writer->drafts = [null];
check535($content->generateText($facts,'manual',0,'','OLD_TEXT')===null && $content->lastError()==='text_unavailable',
    'outage has no canned public fallback');
check535(!str_contains(end($writer->calls)[0],'OLD_TEXT'),'new assignment does not carry a previous draft without feedback');
$writer->drafts = [" \n", str_repeat('😀',513), ''];
check535($content->generateText($facts,'manual',0)===null && $content->lastError()==='text_invalid' && !$writer->drafts,
    'empty and oversized captions are rejected after two repairs');
$body = str_repeat('😀',512);
$writer->drafts = [$body.'x',$body];
$before = count($writer->calls);
check535($content->generateText($facts,'manual',0)===$body && $content->lastError()===null,
    'repaired photo caption accepted at 1024 UTF-16 units');
check535($writer->calls[$before][2]===end($writer->calls)[2], 'repairs share one absolute deadline');
$textOnly = array_replace($facts,['image_mode'=>'none']);
$body = str_repeat('😀',2048);
$writer->drafts = [$body.'x',$body];
check535($content->generateText($textOnly,'manual',0)===$body && str_contains(end($writer->calls)[0],'4096'),
    'text-only generation uses the 4096-unit limit');
$before = count($writer->calls);
try {
    $content->generateText(array_replace($facts,['text_mode'=>'manual']),'manual',0);
    check535(false,'unrequested rewrite');
} catch (InvalidArgumentException $e) {
    check535(count($writer->calls)===$before,'manual text is never rewritten without a generation request');
}

check535($content->generateImage($facts,'manual','POST_CAPTION','ART_FEEDBACK')===null
    && $content->lastError()==='image_unavailable' && ImageGenerator::todayCount()===0,
    'image failure does not consume quota');
$prompt = ImageGenerator::$calls[0];
check535(str_starts_with($prompt,'TEST_STYLE TEST_TECHNIQUE. Subject:') && str_contains($prompt,'IMAGE_TASK')
    && str_contains($prompt,'ART_FEEDBACK'), 'configured style, technique, image description and feedback');
check535(!preg_match('/POST_CAPTION|TEXT_TASK|CHAT_MARKER|EVENT_MARKER|EPISODE_MARKER/', $prompt),
    'explicit image description excludes other sources');
ImageGenerator::$result = '/upload/lyra/fixture.jpg';
$facts['image_prompt'] = '  ';
check535($content->generateImage($facts,'manual','POST_CAPTION')===ImageGenerator::$result && $content->lastError()===null
    && str_contains(ImageGenerator::$calls[1],'POST_CAPTION') && ImageGenerator::todayCount()===1,
    'empty description falls back to caption and success consumes one image');
ImageGenerator::bumpToday();
check535($content->generateImage($facts,'manual','POST_CAPTION')===null && $content->lastError()==='image_daily_limit'
    && count(ImageGenerator::$calls)===2, 'shared daily limit blocks transport');
foreach (['none','upload'] as $mode) {
    try {
        $content->generateImage(array_replace($facts,['image_mode'=>$mode]),'manual','TEXT');
        check535(false,'unrequested drawing');
    } catch (InvalidArgumentException $e) {
        check535(count(ImageGenerator::$calls)===2,'no generation in '.$mode.' mode');
    }
}
echo "ALL PASS\n";
}
