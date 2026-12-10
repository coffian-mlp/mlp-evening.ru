<?php

namespace LLM;

/** Разбирает анимированный RIFF/WebP. GD получает по одному статическому кадру. */
final class WebpStoryboard {
    /** Достаточно первых 21 байта файла, в том числе до чтения большого статического WebP. */
    public static function isAnimatedHeader(string $bytes): bool {
        return strlen($bytes) >= 21 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 8) === 'WEBPVP8X'
            && unpack('V', $bytes, 16)[1] === 10 && (ord($bytes[20]) & 2) !== 0;
    }

    /** Validate still-image bitstream dimensions before GD allocates a remote thumbnail. */
    public static function isStill(string $bytes, int $width, int $height): bool {
        if (strlen($bytes) < 20 || unpack('V', $bytes, 4)[1] !== strlen($bytes) - 8
            || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP') return false;
        try {
            $end = strlen($bytes);
            $pos = 12;
            if (substr($bytes, $pos, 4) === 'VP8X') {
                if (unpack('V', $bytes, 16)[1] !== 10 || strlen($bytes) < 30 || (ord($bytes[20]) & 2)
                    || self::u24($bytes, 24) + 1 !== $width || self::u24($bytes, 27) + 1 !== $height) return false;
                $pos = 30;
                if (substr($bytes, $pos, 4) === 'ICCP') [, , $pos] = self::chunk($bytes, $pos, $end);
            }
            [$length] = self::frameChunks($bytes, $pos, $end, $width, $height);
            $pos += $length;
            foreach (['EXIF', 'XMP '] as $meta) {
                if (substr($bytes, $pos, 4) === $meta) [, , $pos] = self::chunk($bytes, $pos, $end);
            }
            return $pos === $end;
        } catch (\RuntimeException) {
            return false;
        }
    }

    /** @return ?array{jpeg: string, frames: int} */
    public static function render(string $bytes): ?array {
        try {
            if (strlen($bytes) > StoryboardSheet::MAX_BYTES || !function_exists('imagecreatefromwebp')) return null;
            $deadline = hrtime(true) + RequestDeadline::milliseconds(2) * 1000000;
            [$width, $height, $background, $frames] = self::parse($bytes, $deadline);
            if (count($frames) < 2) return null;

            // Буферы GD и libwebp, строки растра, копии сжатого кадра при сборке RIFF.
            $maxFrame = max(array_column($frames, 'pixels'));
            $maxEncoded = max(array_column($frames, 'length'));
            $workingBytes = $width * $height * 4 + $height * 64 + $maxFrame * 24 + $maxEncoded * 3;
            $sheet = new StoryboardSheet($width, $height, $frames, $workingBytes, $deadline);
            $canvas = imagecreatetruecolor($width, $height);
            imagealphablending($canvas, false);
            imagefill($canvas, 0, 0, $background);
            foreach ($frames as $index => $frame) {
                StoryboardSheet::budget($deadline);
                // Для ALPH + VP8 статическому декодеру нужен заголовок VP8X с флагом альфы.
                $extended = $frame['alpha'] ? "VP8X\x0a\0\0\0\x10\0\0\0"
                    . substr(pack('V', $frame['w'] - 1), 0, 3) . substr(pack('V', $frame['h'] - 1), 0, 3) : '';
                $single = 'RIFF' . pack('V', 4 + strlen($extended) + $frame['length']) . 'WEBP' . $extended
                    . substr($bytes, $frame['start'], $frame['length']);
                $image = @imagecreatefromstring($single);
                if (!$image) return null;
                StoryboardSheet::budget($deadline);
                imagealphablending($canvas, !($frame['flags'] & 2));
                imagecopy($canvas, $image, $frame['x'], $frame['y'], 0, 0, $frame['w'], $frame['h']);
                unset($image, $single);
                $sheet->sample($canvas, $index);
                if ($frame['flags'] & 1) {
                    imagealphablending($canvas, false);
                    imagefilledrectangle($canvas, $frame['x'], $frame['y'], $frame['x'] + $frame['w'] - 1,
                        $frame['y'] + $frame['h'] - 1, $background);
                }
            }
            return $sheet->finish();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function parse(string $bytes, int $deadline): array {
        $end = strlen($bytes);
        if ($end < 30 || !self::isAnimatedHeader($bytes) || unpack('V', $bytes, 4)[1] !== $end - 8) {
            throw new \RuntimeException('Missing WebP animation header');
        }
        $width = 1 + self::u24($bytes, 24);
        $height = 1 + self::u24($bytes, 27);
        if ($width * $height > VisionFormatter::MAX_PIXELS) throw new \RuntimeException('WebP canvas limit');

        $background = null;
        $frames = [];
        $pixels = 0;
        for ($pos = 30; $pos < $end; $pos = $next) {
            StoryboardSheet::budget($deadline);
            [$type, $size, $next] = self::chunk($bytes, $pos, $end);
            $data = $pos + 8;
            if ($type === 'ANIM') {
                if ($size !== 6 || $background !== null) throw new \RuntimeException('Invalid ANIM');
                $bg = unpack('V', $bytes, $data)[1]; // BGRA в порядке байтов RIFF
                $background = ((127 - (($bg >> 25) & 127)) << 24) | ($bg & 0xffffff);
            } elseif ($type === 'ANMF') {
                if ($size < 16 || $background === null || count($frames) >= StoryboardSheet::MAX_FRAMES) {
                    throw new \RuntimeException('Invalid ANMF');
                }
                $x = 2 * self::u24($bytes, $data);
                $y = 2 * self::u24($bytes, $data + 3);
                $w = 1 + self::u24($bytes, $data + 6);
                $h = 1 + self::u24($bytes, $data + 9);
                $delay = self::u24($bytes, $data + 12);
                $flags = ord($bytes[$data + 15]);
                if ($x + $w > $width || $y + $h > $height) throw new \RuntimeException('Invalid WebP frame rectangle');
                $pixels += $w * $h;
                if ($pixels > StoryboardSheet::MAX_DECODED_PIXELS) throw new \RuntimeException('WebP pixel budget');
                $start = $data + 16;
                [$length, $alpha] = self::frameChunks($bytes, $start, $data + $size, $w, $h);
                $frames[] = ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'pixels' => $w * $h,
                    'delay' => $delay <= 10 ? 100 : $delay, 'flags' => $flags,
                    'start' => $start, 'length' => $length, 'alpha' => $alpha];
            } elseif (in_array($type, ['VP8X', 'ALPH', 'VP8 ', 'VP8L'], true)) {
                throw new \RuntimeException('Unexpected top-level WebP chunk');
            }
        }
        return [$width, $height, $background, $frames];
    }

    /** Проверяет размеры непосредственно в кодированном изображении до вызова libwebp. */
    private static function frameChunks(string $bytes, int $start, int $end, int $w, int $h): array {
        [$type, $size, $next] = self::chunk($bytes, $start, $end);
        $alpha = $type === 'ALPH';
        $pos = $start;
        if ($alpha) {
            $pos = $next;
            [$type, $size, $next] = self::chunk($bytes, $pos, $end);
        }
        $data = $pos + 8;
        if ($type === 'VP8 ' && $size >= 10 && !(ord($bytes[$data]) & 1)
            && substr($bytes, $data + 3, 3) === "\x9d\x01\x2a") {
            $dims = unpack('vw/vh', $bytes, $data + 6);
            $width = $dims['w'] & 0x3fff;
            $height = $dims['h'] & 0x3fff;
        } elseif (!$alpha && $type === 'VP8L' && $size >= 5 && ord($bytes[$data]) === 0x2f) {
            $bits = unpack('V', $bytes, $data + 1)[1];
            $width = 1 + ($bits & 0x3fff);
            $height = 1 + (($bits >> 14) & 0x3fff);
        } else {
            throw new \RuntimeException('Missing WebP frame bitstream');
        }
        if ($width !== $w || $height !== $h) throw new \RuntimeException('WebP bitstream dimension mismatch');
        // После изображения разрешены метаданные. В декодер передаём только ALPH и битстрим.
        return [$next - $start, $alpha];
    }

    private static function chunk(string $bytes, int $pos, int $end): array {
        if ($end - $pos < 8) throw new \RuntimeException('Truncated WebP chunk header');
        $size = unpack('V', $bytes, $pos + 4)[1];
        $next = $pos + 8 + $size + ($size % 2);
        if ($next > $end) throw new \RuntimeException('Truncated WebP chunk');
        return [substr($bytes, $pos, 4), $size, $next];
    }

    private static function u24(string $bytes, int $pos): int {
        return ord($bytes[$pos]) | (ord($bytes[$pos + 1]) << 8) | (ord($bytes[$pos + 2]) << 16);
    }
}
