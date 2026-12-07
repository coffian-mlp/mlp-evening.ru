<?php

namespace LLM;

/** Downloads GIF/WebP media from the supported CDN hosts for local storyboard generation. */
final class RemoteAnimation {
    private const MAX_BYTES = 8 * 1024 * 1024;
    private const MAX_SECONDS = 5;
    private const MAX_REDIRECTS = 2;

    public static function accepts(string $url): bool {
        return self::host($url) !== null
            && preg_match('/\.(gif|webp)$/iD', (string)parse_url($url, PHP_URL_PATH)) === 1;
    }

    private static function host(string $url): ?string {
        if (strlen($url) > 8192 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) return null;
        // Check the literal authority before passing the same URL to libcurl.
        if (!preg_match('~\Ahttps://((?:media|c)\.tenor\.com|(?:media[0-9]*|i)\.giphy\.com)(?::443)?(?=[/?#]|$)~iD', $url, $match)) return null;
        return strtolower($match[1]);
    }

    /**
     * Optional resolver and transport allow offline tests. The transport receives the
     * validated IPv4 address, remaining milliseconds, and a bounded body writer.
     */
    public static function fetch(string $url, ?callable $resolve = null, ?callable $request = null): ?string {
        if (!self::accepts($url)) return null;
        $resolve ??= self::resolve(...);
        $request ??= self::request(...);
        try {
            return RequestDeadline::within(RequestDeadline::now() + self::MAX_SECONDS,
                static function () use ($url, $resolve, $request) {
                    $interfaces = net_get_interfaces();
                    if ($interfaces === false) return null;
                    $local = [];
                    foreach ($interfaces as $interface) {
                        foreach ($interface['unicast'] ?? [] as $address) {
                            if (isset($address['address'])) $local[$address['address']] = true;
                        }
                    }
                    $remaining = StoryboardSheet::inputBudget(self::MAX_BYTES);
                    if ($remaining === 0) return null;
                    for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
                        $host = self::host($url);
                        if ($host === null || RequestDeadline::expired()) return null;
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
                        $reply = $request($url, $ips[0], RequestDeadline::milliseconds(self::MAX_SECONDS), $write);
                        if (!$reply || $overflow || RequestDeadline::expired()) return null;
                        if (in_array($reply['status'], [301, 302, 303, 307, 308], true)) {
                            $url = $reply['redirect'] ?? '';
                            continue;
                        }
                        if ($reply['status'] !== 200) return null;
                        $mime = strtolower(trim(explode(';', $reply['mime'] ?? '', 2)[0]));
                        if ($mime === 'image/gif' && in_array(substr($body, 0, 6), ['GIF87a', 'GIF89a'], true)) return $body;
                        if ($mime === 'image/webp' && str_starts_with($body, 'RIFF') && substr($body, 8, 4) === 'WEBP') return $body;
                        return null;
                    }
                    return null;
                });
        } catch (\Throwable) {
            return null;
        }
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

    private static function request(string $url, string $ip, int $milliseconds, callable $write): ?array {
        $host = self::host($url);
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
            CURLOPT_MAXFILESIZE => self::MAX_BYTES,
            CURLOPT_HTTPHEADER => ['Accept: image/gif, image/webp', 'Accept-Encoding: identity'],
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
