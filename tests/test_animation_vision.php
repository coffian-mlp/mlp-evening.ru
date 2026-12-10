<?php
namespace Infra {
    class ConfigManager {
        public static function getInstance(): self { return new self(); }
        public function getOption($key, $default = null) { return $default; }
    }
}
namespace LLM {
    /** The real downloader has a separate offline transport suite. */
    class RemoteAnimation {
        public static ?string $body = null;
        public static int $requests = 0;
        public static string $lastUrl = '';
        public static function accepts(string $url): bool {
            return $url === 'https://tenor.com/view/test-123' || str_starts_with($url, 'https://media.tenor.com/') && preg_match('~\.(gif|webp)$~', (string)parse_url($url, PHP_URL_PATH));
        }
        public static function fetch(string $url): ?string {
            self::$requests++;
            self::$lastUrl = $url;
            return self::$body;
        }
    }
}
namespace {
use LLM\RemoteAnimation;
use LLM\VisionDescriber;
use LLM\VisionFormatter;
use Core\FileCache;
require_once __DIR__.'/../autoload.php';
require_once __DIR__.'/helpers/gif_fixture.php';
require_once __DIR__.'/helpers/webp_fixture.php';
$fail = $pass = 0;
function verify(bool $condition, string $label): void {
    global $pass, $fail;
    $condition ? $pass++ : $fail++;
    echo ($condition ? '[OK] ' : '[FAIL] ').$label."\n";
}

$root = sys_get_temp_dir().'/vision-animation-'.bin2hex(random_bytes(6));
$cache = new FileCache('', $root);
$url = 'https://media.tenor.com/synthetic.gif';
$message = static fn(string $content) => [['role' => 'user', 'content' => $content]];
$expand = static fn(string $content) => VisionFormatter::expand($message($content), 'https://site.invalid', dirname(__DIR__))[0]['content'];
$modelCalls = 0;
$model = static function ($image, $prompt, $frames) use (&$modelCalls) {
    $modelCalls++;
    return str_starts_with($image, 'data:image/jpeg;base64,') && $frames === 2 ? 'Два кадра' : 'Ссылка';
};
try {
    RemoteAnimation::$body = gif_fixture([['color'=>1], ['color'=>2]]);
    foreach (["Смотри $url", "Смотри ![анимация]($url)", "Смотри https://tenor.com/view/test-123"] as $content) {
        $parts = $expand($content);
        verify(is_array($parts) && count($parts) === 3 && $parts[0]['text'] === 'Смотри'
            && str_contains($parts[1]['text'], '2 кадр') && str_starts_with($parts[2]['image_url']['url'], 'data:image/jpeg;base64,'),
            'Ссылка в чате даёт JPEG и указание порядка кадров');
    }
    $page = 'https://tenor.com/view/test-123';
    verify(VisionDescriber::maybeDescribe($message($page), $model, $cache)[0]['content'] === '[Картинка: Два кадра]', 'Текстовая модель получает описание по ссылке на страницу');
    $modelCalls = 0;
    $stickerNote = "[Стикер :demo: смотри $url]";
    $before = RemoteAnimation::$requests;
    $parts = $expand("$stickerNote $url");
    verify(is_array($parts) && count($parts) === 3 && $parts[0]['text'] === $stickerNote
        && RemoteAnimation::$requests === $before + 1, 'Ссылка в описании стикера остаётся текстом, соседнее вложение обрабатывается');
    $query = $url.'?a=sm&b=2';
    $stored = htmlspecialchars($query);
    foreach ([$stored, "![пример]($stored)"] as $content) {
        $expand($content);
        verify(RemoteAnimation::$lastUrl === $query, 'Параметры CDN из сохранённого сообщения восстановлены до HTTP');
    }
    $mixed = $expand("![x](/tests/absent.png) ![]($url)");
    verify(count($mixed) === 2 && str_starts_with($mixed[0]['text'], 'Это раскадровка'), 'Закрытое вложение не попадает в текст рядом с разрешённым');
    $cache->set(md5($url), ['d' => 'Первый кадр']);
    $before = RemoteAnimation::$requests;
    $text = VisionDescriber::maybeDescribe($message("Смотри $url"), $model, $cache);
    verify($text[0]['content'] === 'Смотри [Картинка: Два кадра]', 'Текстовая модель получает описание движения по обычной ссылке');
    $frames = 0;
    $hit = VisionDescriber::describe($url, $model, $cache, $preview, $frames);
    verify($hit === 'Два кадра' && $frames === 2 && $modelCalls === 1 && RemoteAnimation::$requests === $before + 1,
        'Кеш хранит число кадров и исключает повторный HTTP и вызов модели');

    $webp = 'https://media.tenor.com/synthetic.webp';
    RemoteAnimation::$body = webp_fixture();
    $webpDescription = VisionDescriber::describe($webp, $model, $cache);
    $parts = $expand("![]($webp)");
    verify($webpDescription === 'Два кадра' && count($parts) === 2 && !str_contains($parts[0]['text'], 'GIF'),
        'Внешний WebP передаётся раскадровкой в обоих режимах');
    $local = '/upload/chat/vision-animation-'.bin2hex(random_bytes(6)).'.webp';
    $file = dirname(__DIR__).$local;
    file_put_contents($file, RemoteAnimation::$body);
    $cache->set(md5($local), ['d' => 'Первый кадр']);
    verify(VisionDescriber::describe($local, $model, $cache) === 'Два кадра'
        && count($expand("![]($local)")) === 2, 'Локальный WebP заменяет прежнее описание первого кадра');
    file_put_contents($file, webp_still());
    verify(VisionDescriber::describe($local, $model, $cache) === 'Первый кадр'
        && count($expand("![]($local)")) === 1, 'Статический WebP сохраняет кеш и обычное превью');

    $before = RemoteAnimation::$requests;
    $parts = $expand("![стикер :demo:]($url)");
    verify($parts[0]['image_url']['url'] === $url && RemoteAnimation::$requests === $before, 'Прямой fallback стикера сохраняет старый URL');
    foreach ([webp_still(), webp_still(rgba: 0x400000ff), gif_fixture([['color' => 1]])] as $still) {
        RemoteAnimation::$body = $still;
        $parts = $expand("![]($url)");
        verify(is_array($parts) && count($parts) === 1 && str_starts_with($parts[0]['image_url']['url'], 'data:image/jpeg;base64,'),
            'Статический файл сохраняет одиночное превью');
    }
    RemoteAnimation::$body = null;
    $parts = $expand("![]($url)");
    verify($parts === "![]($url)", 'При отказе Markdown-ссылка остаётся текстом');
    $before = RemoteAnimation::$requests;
    $many = implode(' ', array_fill(0, 5, $page));
    verify($expand($many) === $many && RemoteAnimation::$requests === $before + 3, 'Отказы учитываются в бюджете трёх вложений');
    $mixed = $expand("![]($url) ![](https://example.org/x.jpg)");
    verify($mixed[0]['text'] === "![]($url)", 'Отклонённая ссылка сохраняется рядом с принятой картинкой');
    verify(VisionDescriber::describe($url . '?failed', $model, $cache) === null, 'Отклонённая страница не передаётся модели');
    $outside = 'https://example.invalid/x.gif';
    verify($expand("Смотри $outside") === "Смотри $outside", 'Посторонняя обычная ссылка остаётся текстом');
} finally {
    if (isset($file) && is_file($file)) unlink($file);
    foreach (glob($root.'/*.json') ?: [] as $file) unlink($file);
    if (is_dir($root)) rmdir($root);
}
echo "PASS=$pass FAIL=$fail SKIP=0\n";
if (!$fail) echo "ALL PASS\n";
exit($fail ? 1 : 0);
}
