<?php
namespace LLM {
    function net_get_interfaces(): array {
        return ['test' => ['unicast' => [['address' => '8.8.4.4']]]];
    }
    // Exercise the production handle setup. curl_exec is intercepted before any socket is opened.
    function curl_setopt_array($handle, array $options): bool {
        $GLOBALS['remoteCurlOptions'] = $options;
        return \curl_setopt_array($handle, $options);
    }

    function curl_exec($handle): bool {
        $GLOBALS['remoteCurlAttempts']++;
        return false;
    }
}

namespace {
require_once __DIR__ . '/../autoload.php';
require_once __DIR__ . '/helpers/gif_fixture.php';

use LLM\RemoteAnimation;
use LLM\RequestDeadline;

$pass = $fail = 0;
function remote_check(bool $ok, string $name): void {
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '[OK] ' : '[FAIL] ') . $name . "\n";
}

if (!class_exists(RemoteAnimation::class)) {
    remote_check(false, 'RemoteAnimation exists');
    exit(1);
}

$gif = gif_fixture([['color' => 1], ['color' => 2]]);
$url = 'https://media.tenor.com/fixture.gif?name=small';
$public = '8.8.8.8';
$dns = static fn(string $host) => [$public];
$reply = static function (string $mime, string $body, int $status = 200, ?string $next = null) {
    return static function ($url, $ip, $timeout, $write) use ($mime, $body, $status, $next) {
        if ($write($body) !== strlen($body)) return null;
        return ['status' => $status, 'mime' => $mime, 'redirect' => $next];
    };
};

remote_check(RemoteAnimation::fetch($url, $dns, $reply('image/gif; charset=binary', $gif)) === $gif, 'GIF with matching signature accepted');
$webpImage = imagecreatetruecolor(2, 2);
ob_start();
imagewebp($webpImage);
$webp = ob_get_clean();
foreach (['c.tenor.com', 'media.giphy.com', 'media3.giphy.com', 'i.giphy.com'] as $host) {
    remote_check(RemoteAnimation::fetch("https://$host/a.webp", $dns, $reply('image/webp', $webp)) === $webp, $host . ' WebP accepted');
}

$calls = 0;
$countedDns = static function () use (&$calls, $public) { $calls++; return [$public]; };
foreach (['http://media.tenor.com/a.gif', 'https://outside.invalid/a.gif', 'https://media.tenor.com.outside.invalid/a.gif',
    'https://media.tenor.com:8080/a.gif', 'https://name@media.tenor.com/a.gif', 'https://media.tenor.com/a.png',
    'https://media.tenor.com/a.png?.gif', 'https://medialetters.giphy.com/a.gif'] as $bad) {
    remote_check(RemoteAnimation::fetch($bad, $countedDns, $reply('image/gif', $gif)) === null && $calls === 0, 'ineligible URL skipped before DNS: ' . $bad);
}

foreach (['8.8.4.4', '10.0.0.1', '127.0.0.1', '169.254.1.1', '100.64.0.1', '224.0.0.1', '192.88.99.1', '::1'] as $local) {
    $requests = 0;
    $result = RemoteAnimation::fetch($url, static fn() => [$public, $local], static function () use (&$requests) { $requests++; });
    remote_check($result === null && $requests === 0, 'DNS answer rejected before HTTP: ' . $local);
}

foreach ([['text/plain', $gif], ['image/webp', $gif], ['image/gif', 'short'], ['image/gif', $webp], ['image/webp', 'RIFFshort']] as [$type, $body]) {
    remote_check(RemoteAnimation::fetch($url, $dns, $reply($type, $body)) === null, 'invalid media type or signature rejected');
}
remote_check(RemoteAnimation::fetch($url, $dns, $reply('image/gif', $gif, 404)) === null, 'error response rejected');

$redirect = 'https://i.giphy.com/cdn/content';
$seen = [];
$result = RemoteAnimation::fetch($url, $dns, static function ($current, $ip, $timeout, $write) use (&$seen, $public, $url, $redirect, $gif, $reply) {
    $seen[] = [$current, $ip, $timeout];
    return $current === $url ? ['status' => 302, 'mime' => '', 'redirect' => $redirect]
        : $reply('image/gif', $gif)($current, $ip, $timeout, $write);
});
remote_check($result === $gif && array_column($seen, 1) === [$public, $public] && $seen[0][2] <= 5000, 'authorized redirect passes pinned IP and deadline to transport');

$remoteCurlOptions = [];
$remoteCurlAttempts = 0;
$nativeResult = RequestDeadline::within(42.5, fn() => RemoteAnimation::fetch($url, $dns), static fn() => 42.0);
remote_check($nativeResult === null && $remoteCurlAttempts === 1, 'native handle configured, transfer intercepted');
remote_check(($remoteCurlOptions[CURLOPT_RESOLVE] ?? []) === ["media.tenor.com:443:$public"]
    && ($remoteCurlOptions[CURLOPT_IPRESOLVE] ?? null) === CURL_IPRESOLVE_V4, 'native handle pins approved address');
remote_check(($remoteCurlOptions[CURLOPT_PROTOCOLS] ?? null) === CURLPROTO_HTTPS
    && ($remoteCurlOptions[CURLOPT_PROXY] ?? null) === ''
    && ($remoteCurlOptions[CURLOPT_FOLLOWLOCATION] ?? null) === false, 'native handle requires HTTPS, disables proxy and automatic redirects');
remote_check(($remoteCurlOptions[CURLOPT_CONNECTTIMEOUT_MS] ?? null) === 500
    && ($remoteCurlOptions[CURLOPT_TIMEOUT_MS] ?? null) === 500, 'native connect and transfer timeouts respect the caller deadline');

$requests = [];
$secondDnsPrivate = static fn(string $host) => $host === 'media.tenor.com' ? [$public] : ['127.0.0.1'];
$result = RemoteAnimation::fetch($url, $secondDnsPrivate, static function ($current) use (&$requests, $redirect) {
    $requests[] = $current;
    return ['status' => 301, 'mime' => '', 'redirect' => $redirect];
});
remote_check($result === null && $requests === [$url], 'redirect to allowed hostname with a private DNS answer is rejected before HTTP');

$calls = 0;
remote_check(RemoteAnimation::fetch($url, $countedDns, $reply('', '', 302, 'https://outside.invalid/a.gif')) === null && $calls === 1,
    'redirect outside allowlist rejected before second DNS');
$calls = 0;
remote_check(RemoteAnimation::fetch($url, $countedDns, $reply('', '', 302, $redirect)) === null && $calls === 3, 'only two redirects followed');

$accepted = [];
$oversized = static function ($url, $ip, $timeout, $write) use (&$accepted) {
    $chunk = str_repeat('x', 1024 * 1024);
    for ($i = 0; $i < 9; $i++) $accepted[] = $write($chunk);
    return ['status' => 200, 'mime' => 'image/gif', 'redirect' => null];
};
remote_check(RemoteAnimation::fetch($url, $dns, $oversized) === null && array_sum($accepted) === 8 * 1024 * 1024 && end($accepted) === 0,
    '8 MiB bound applied during streaming');

$limit = ini_get('memory_limit');
try {
    ini_set('memory_limit', (string)(memory_get_usage(true) + 8 * 1024 * 1024));
    $calls = 0;
    remote_check(RemoteAnimation::fetch($url, $countedDns, $reply('image/gif', $gif)) === null && $calls === 0,
        'worker with insufficient free memory keeps the link before DNS');
} finally {
    ini_set('memory_limit', $limit);
}

$time = 100.0;
$timeouts = [];
$result = RequestDeadline::within(120.0, function () use (&$time, &$timeouts, $url, $dns, $redirect) {
    return RemoteAnimation::fetch($url, $dns, static function ($url, $ip, $timeout) use (&$time, &$timeouts, $redirect) {
        $timeouts[] = $timeout;
        $time += 3.0;
        return ['status' => 302, 'mime' => '', 'redirect' => $redirect];
    });
}, static function () use (&$time) { return $time; });
remote_check($result === null && $timeouts === [5000, 2000], 'one 5-second deadline across all hops');
$time = 100.0;
$requests = 0;
$result = RequestDeadline::within(100.25, function () use (&$time, &$requests, $url, $public) {
    return RemoteAnimation::fetch($url, static function () use (&$time, $public) { $time += 0.5; return [$public]; },
        static function () use (&$requests) { $requests++; });
}, static function () use (&$time) { return $time; });
remote_check($result === null && $requests === 0, 'caller deadline covers DNS resolution');
remote_check(RemoteAnimation::fetch($url, $dns, static fn() => null) === null, 'transport timeout falls back');

echo "PASS=$pass FAIL=$fail SKIP=0\n";
if ($fail === 0) echo "ALL PASS\n";
exit((int)($fail > 0));
}
