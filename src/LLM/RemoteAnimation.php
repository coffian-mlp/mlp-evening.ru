<?php

namespace LLM;

/** Downloads GIF/WebP media from public HTTPS hosts for local storyboard generation. */
final class RemoteAnimation {
    private const USER_AGENT = 'mlp-evening.ru/1.0 (+https://mlp-evening.ru)';
    private const MAX_BYTES = 8 * 1024 * 1024;
    private const MAX_SECONDS = 5;
    private const MAX_REDIRECTS = 2;
    private const PAGE_BYTES = 512 * 1024;
    private const PAGE_SECONDS = 3;

    public static function accepts(string $url): bool {
        return self::source($url) !== null;
    }

    /** Parse the literal authority once. DNS, TLS and the HTTP request all use the same ASCII name. */
    private static function address(string $url): ?array {
        if (strlen($url) > 8192 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || !preg_match('~\Ahttps://([^/?#:@]+)(?::443)?([/?#].*)?\z~iD', $url, $match)) return null;
        $host = $match[1];
        if (preg_match('/[^\x00-\x7f]/', $host)) {
            if (!function_exists('idn_to_ascii')) return null;
            $host = idn_to_ascii($host, IDNA_USE_STD3_RULES | IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            if ($host === false) return null;
        }
        $host = strtolower($host);
        if (str_ends_with($host, '.')) $host = substr($host, 0, -1);
        // localhost names have special loopback semantics in HTTP clients.
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) return null;
        if (strlen($host) > 253 || str_ends_with($host, '.') || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || preg_match('~(?:^|\.)(?:[0-9]+|0x[0-9a-f]*)\z~', $host)) return null;
        return [$host, 'https://' . $host . ($match[2] ?? '')];
    }

    private static function isMediaPath(string $path): bool {
        return preg_match('~\.(gif|webp)\z~i', $path) === 1;
    }

    /** Return the first URL to download and whether it is a Tenor HTML page. */
    private static function source(string $url): ?array {
        $address = self::address($url);
        if ($address === null) return null;
        [$host, $url] = $address;
        $path = (string)parse_url($url, PHP_URL_PATH);
        if (self::isMediaPath($path)) return [$url, false];
        if ($host === 'tenor.com' && preg_match('~^/(?:[a-z]{2,3}(?:[-_][a-z]{2,4})?/)?view/(?:[^/]+-)?[0-9]+/?$~iD', $path)) return [$url, true];
        if (($host === 'giphy.com' && preg_match('~^/(?:gifs/(?:[^/]*-)?|embed/)([a-zA-Z0-9]+)/?$~D', $path, $id))
            || (preg_match('~^media\d*\.giphy\.com$~D', $host)
                && preg_match('~^/media/(?:v1\.[a-zA-Z0-9_-]+/)?([a-zA-Z0-9]+)(?:/[^/]*)?$~D', $path, $id))) {
            return ["https://media.giphy.com/media/{$id[1]}/giphy.gif", false];
        }
        if (($host === 'imgur.com' && !in_array(trim($path, '/'), ['gallery', 'upload', 'about', 'signin'], true)
                && preg_match('~^/([a-zA-Z0-9]{5,7})/?$~D', $path, $id))
            || ($host === 'i.imgur.com' && preg_match('~^/([a-zA-Z0-9]{5,7})\.gifv$~iD', $path, $id))) {
            return ["https://i.imgur.com/{$id[1]}.gif", false];
        }
        return null;
    }

    private static function tenorImage(string $html): ?string {
        // Bound the number of native parser nodes as well as the HTTP response size.
        if ($html === '' || substr_count($html, '<') > 8192) return null;
        $doc = new \DOMDocument();
        if (!@$doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) return null;
        foreach ($doc->getElementsByTagName('meta') as $meta) {
            if (strtolower($meta->getAttribute('property')) !== 'og:image') continue;
            $url = trim($meta->getAttribute('content'));
            if (self::address($url) !== null && self::isMediaPath((string)parse_url($url, PHP_URL_PATH))) return $url;
        }
        return null;
    }

    /** Optional resolver and transport allow offline tests without changing the validation path. */
    public static function fetch(string $url, ?callable $resolve = null, ?callable $request = null): ?string {
        $source = self::source($url);
        if ($source === null) return null;
        [$url, $page] = $source;
        $resolve ??= self::resolve(...);
        $request ??= self::request(...);
        try {
            $end = RequestDeadline::now() + self::MAX_SECONDS + ($page ? self::PAGE_SECONDS : 0);
            return RequestDeadline::within($end, static function () use ($url, $page, $resolve, $request) {
                $interfaces = net_get_interfaces();
                if ($interfaces === false) return null;
                $local = [];
                foreach ($interfaces as $interface) {
                    foreach ($interface['unicast'] ?? [] as $address) {
                        if (isset($address['address'])) $local[$address['address']] = true;
                    }
                }
                $redirects = self::MAX_REDIRECTS;
                if ($page) {
                    $url = RequestDeadline::within(RequestDeadline::now() + self::PAGE_SECONDS,
                        static function () use ($url, $resolve, $request, $local, &$redirects) {
                            $html = self::download($url, true, $resolve, $request, $local, $redirects);
                            if ($html === null) return null;
                            $image = self::tenorImage($html);
                            return RequestDeadline::expired() ? null : $image;
                        });
                    if ($url === null) return null;
                }
                return RequestDeadline::within(RequestDeadline::now() + self::MAX_SECONDS,
                    static fn() => self::download($url, false, $resolve, $request, $local, $redirects));
            });
        } catch (\Throwable) {
            return null;
        }
    }

    private static function download(string $url, bool $page, callable $resolve, callable $request, array $local, int &$redirects): ?string {
        $remaining = StoryboardSheet::inputBudget($page ? self::PAGE_BYTES : self::MAX_BYTES);
        if ($remaining === 0) return null;
        while (!RequestDeadline::expired()) {
            $address = self::address($url);
            if ($address === null) return null;
            [$host, $url] = $address;
            if ($page && $host !== 'tenor.com') return null;
            $ips = $resolve($host);
            if (!$ips) return null;
            foreach ($ips as $ip) {
                if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)
                    || isset($local[$ip]) || ip2long($ip) >= ip2long('224.0.0.0') || str_starts_with($ip, '192.88.99.')) return null;
            }
            $body = '';
            $overflow = false;
            $write = static function (string $chunk) use (&$body, &$remaining, &$overflow): int {
                $size = strlen($chunk);
                if ($size > $remaining || $overflow) {
                    $overflow = true;
                    return 0;
                }
                $remaining -= $size;
                $body .= $chunk;
                return $size;
            };
            $reply = $request($url, $ips[0], RequestDeadline::milliseconds(self::MAX_SECONDS), $write, $remaining, $page);
            if (!$reply || $overflow || RequestDeadline::expired()) return null;
            if (in_array($reply['status'], [301, 302, 303, 307, 308], true)) {
                if ($redirects-- <= 0) return null;
                $url = $reply['redirect'] ?? '';
                continue;
            }
            if ($reply['status'] !== 200) return null;
            $mime = strtolower(trim(explode(';', $reply['mime'] ?? '', 2)[0]));
            if ($page) return $mime === 'text/html' ? $body : null;
            if ($mime === 'image/gif' && in_array(substr($body, 0, 6), ['GIF87a', 'GIF89a'], true)) return $body;
            if ($mime === 'image/webp' && str_starts_with($body, 'RIFF') && substr($body, 8, 4) === 'WEBP') return $body;
            return null;
        }
        return null;
    }

    /** The system resolver is blocking. Run it in the installed PHP CLI under the same deadline as HTTP. */
    private static function resolve(string $host): array {
        $php = PHP_SAPI === 'cli' ? PHP_BINARY : PHP_BINDIR . '/php';
        $lookup = '$ips = gethostbynamel($argv[1] . "."); if ($ips && count($ips) <= 64) echo json_encode($ips);';
        $process = proc_open([$php, '-n', '-r', $lookup, '--', $host],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) return [];
        try {
            stream_set_blocking($pipes[1], false);
            $json = '';
            while (!feof($pipes[1])) {
                $ms = RequestDeadline::milliseconds(self::MAX_SECONDS);
                $read = [$pipes[1]];
                $write = $except = null;
                if (stream_select($read, $write, $except, intdiv($ms, 1000), ($ms % 1000) * 1000) !== 1) return [];
                $part = fread($pipes[1], 4096);
                if ($part === false || strlen($json) + strlen($part) > 4096) return [];
                $json .= $part;
            }
            return json_decode($json, true) ?: [];
        } finally {
            fclose($pipes[1]);
            if (proc_get_status($process)['running']) proc_terminate($process, 9);
            proc_close($process);
        }
    }

    private static function request(string $url, string $ip, int $milliseconds, callable $write, int $limit, bool $page): ?array {
        $host = parse_url($url, PHP_URL_HOST);
        $curl = curl_init($url);
        if (!$curl || $host === null) return null;
        $headerBytes = 0;
        if (!curl_setopt_array($curl, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_RESOLVE => ["$host:443:$ip"],
            CURLOPT_CONNECTTIMEOUT_MS => $milliseconds,
            CURLOPT_TIMEOUT_MS => $milliseconds,
            CURLOPT_MAXFILESIZE => $limit,
            CURLOPT_HTTPHEADER => [
                $page ? 'Accept: text/html' : 'Accept: image/gif, image/webp',
                'Accept-Encoding: identity',
                'User-Agent: ' . self::USER_AGENT,
            ],
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headerBytes): int {
                $size = strlen($line);
                $headerBytes += $size;
                return $headerBytes <= 32768 ? $size : 0;
            },
            CURLOPT_WRITEFUNCTION => static fn($handle, string $chunk) => $write($chunk),
        ]) || curl_exec($curl) === false) return null;

        return [
            'status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
            'mime' => curl_getinfo($curl, CURLINFO_CONTENT_TYPE),
            // libcurl resolves relative Location values without following them.
            'redirect' => curl_getinfo($curl, CURLINFO_REDIRECT_URL),
        ];
    }
}
