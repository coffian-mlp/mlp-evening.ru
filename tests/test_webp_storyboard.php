<?php
require_once __DIR__ . '/../autoload.php';
require_once __DIR__ . '/helpers/webp_fixture.php';

use LLM\GifStoryboard;
use LLM\WebpStoryboard;

$pass = $fail = 0;
function webp_check(bool $ok, string $label): void {
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . "\n";
}

function webp_color($sheet, int $x, int $y, int $expected): bool {
    if (!$sheet) return false;
    $actual = imagecolorat($sheet, $x, $y);
    foreach ([0, 8, 16] as $shift) {
        if (abs((($actual >> $shift) & 255) - (($expected >> $shift) & 255)) > 24) return false;
    }
    return true;
}

$render = static fn(string $bytes) => class_exists(WebpStoryboard::class) ? WebpStoryboard::render($bytes) : null;
$red = webp_still();
$halfBlue = webp_still(24, 24, 0x400000ff);
$green = webp_still(8, 8, 0x00ff00, IMG_WEBP_LOSSLESS);
$frames = [
    ['image' => $red],
    ['image' => $halfBlue, 'x' => 24, 'y' => 24, 'flags' => 1],
    ['image' => $green, 'x' => 16, 'y' => 16],
    ['image' => $halfBlue, 'flags' => 2],
];
$bytes = webp_fixture($frames, background: 0xff00ffff);
$result = $render($bytes);
$sheet = $result ? imagecreatefromstring($result['jpeg']) : null;
webp_check($sheet && $result['frames'] === 4 && imagesx($sheet) === 96 && imagesy($sheet) === 96, 'four frames in chronological 2×2 sheet');
webp_check(webp_color($sheet, 30, 30, 0xff0000), 'lossy VP8 full frame');
webp_check(webp_color($sheet, 48+36, 36, 0x800080), 'ALPH + VP8 blends on preceding red at frame offset');
webp_check(webp_color($sheet, 48+18, 36, 0xff0000), 'partial frame keeps earlier pixels');
webp_check(webp_color($sheet, 36, 48+36, 0x00ffff), 'disposal clears previous rectangle to ANIM background');
webp_check(webp_color($sheet, 20, 48+20, 0x00ff00), 'VP8L subframe is rendered');
webp_check(webp_color($sheet, 48+18, 48+18, 0x8080ff), 'replace preserves source alpha then composites JPEG onto white');
$ten = array_fill(0, 10, ['image' => $red]);
$ten[0]['delay'] = 10000;
$ten[9]['image'] = webp_still(rgba: 0x00ff00);
$result = $render(webp_fixture($ten));
$sheet = $result ? imagecreatefromstring($result['jpeg']) : null;
webp_check($sheet && $result['frames'] === 9 && imagesx($sheet) === 144, 'ten frames sampled to 3×3');
webp_check(webp_color($sheet, 48+30, 96+30, 0xff0000) && webp_color($sheet, 96+30, 96+30, 0x00ff00), 'long hold and final frame are represented');
webp_check($render($red) === null && $render(webp_fixture([['image' => $red]])) === null, 'static and single frame retain fallback');
webp_check($render(substr($bytes, 0, -1)) === null, 'truncated RIFF rejected');
webp_check($render(webp_fixture($frames, 6000, 6000)) === null, 'oversized canvas rejected');
webp_check($render(webp_fixture([['image' => $red], ['image' => $red, 'x' => 2]])) === null, 'frame outside canvas rejected');
webp_check($render(webp_fixture([['image' => $red], ['image' => $red, 'w' => 24]])) === null, 'VP8 dimensions must match rectangle');
webp_check($render(webp_fixture([['image' => $red], ['image' => $green, 'h' => 4]])) === null, 'VP8L dimensions must match rectangle');
webp_check($render(webp_fixture(array_fill(0, 1001, ['image' => $red]))) === null, 'frame count limit');
webp_check($render(str_repeat('x', GifStoryboard::MAX_BYTES + 1)) === null, 'input size limit');
webp_check(WebpStoryboard::isAnimatedHeader(substr($bytes, 0, 21))
    && !WebpStoryboard::isAnimatedHeader(substr($bytes, 0, 20))
    && !WebpStoryboard::isAnimatedHeader(substr($halfBlue, 0, 21)), 'classify animation at the bounded local-file read boundary');
$expired = LLM\RequestDeadline::within(microtime(true) - 1, fn() => $render($bytes));
webp_check($expired === null, 'expired request deadline skips decoding');

$large = webp_still(1024, 1024);
$overPixels = webp_fixture(array_fill(0, 287, ['image' => $large]), 1024, 1024);
$parse = new ReflectionMethod(WebpStoryboard::class, 'parse');
$reason = '';
try { $parse->invoke(null, $overPixels, hrtime(true) + 2000000000); }
catch (RuntimeException $e) { $reason = $e->getMessage(); }
webp_check(str_contains($reason, 'pixel budget'), 'cumulative pixel budget checked before frame decoding');
$reason = '';
try { $parse->invoke(null, $bytes, hrtime(true) - 1); }
catch (RuntimeException $e) { $reason = $e->getMessage(); }
webp_check(str_contains($reason, 'time budget'), 'expired monotonic parsing budget observed');

$oldLimit = ini_set('memory_limit', '64M');
try {
    webp_check($render(webp_fixture($frames, 4000, 4000)) === null, '64 MiB worker skips canvas exceeding available memory');
} finally {
    ini_set('memory_limit', $oldLimit);
}
echo "PASS=$pass FAIL=$fail SKIP=0\n";
if (!$fail) echo "ALL PASS\n";
exit($fail ? 1 : 0);
