<?php
namespace Infra;

use InvalidArgumentException;
use RuntimeException;

/** Decode and re-encode both HTTP uploads and local batch images for Telegram. */
final class AnnouncementImage
{
    private const MAX_BYTES = 10 * 1024 * 1024;

    public static function upload(array $file): string
    {
        $error = $file['error'] ?? null;
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new InvalidArgumentException('Размер картинки не должен превышать 10 МБ.');
        }
        $tmp = $file['tmp_name'] ?? null;
        if ($error !== UPLOAD_ERR_OK || !is_string($tmp) || str_contains($tmp, "\0") || !is_uploaded_file($tmp)) {
            throw new InvalidArgumentException('Не удалось получить загруженную картинку.');
        }
        return self::convert($tmp, true);
    }

    /** A dry run performs the same checks and returns a candidate name without writing it. */
    public static function fromFile(string $path, bool $write): string
    {
        if (PHP_SAPI !== 'cli' || str_contains($path, "\0") || str_contains($path, '://')
            || !($local = realpath($path)) || !is_file($local)) {
            throw new InvalidArgumentException('Укажи локальный файл картинки.');
        }
        return self::convert($local, $write);
    }

    /** Read only the inline SHORT Orientation in TIFF IFD0, including on hosts without ext-exif. */
    private static function orientation(string $app1): int
    {
        if (!str_starts_with($app1, "Exif\0\0") || strlen($app1) < 16) return 1;
        $tiff = substr($app1, 6);
        [$short, $long] = match (substr($tiff, 0, 4)) {
            "II*\0" => ['v', 'V'],
            "MM\0*" => ['n', 'N'],
            default => [null, null],
        };
        if (!$short) return 1;
        $offset = unpack($long, $tiff, 4)[1];
        if ($offset < 8 || $offset > strlen($tiff)-2) return 1;
        $count = unpack($short, $tiff, $offset)[1];
        $offset += 2;
        if ($count > intdiv(strlen($tiff)-$offset, 12)) return 1;
        for ($i = 0; $i < $count; $i++, $offset += 12) {
            if (unpack($short, $tiff, $offset)[1] !== 0x0112) continue;
            $tag = unpack("{$short}type/{$long}count/{$short}value", $tiff, $offset+2);
            return $tag['type'] === 3 && $tag['count'] === 1 && $tag['value'] >= 1 && $tag['value'] <= 8 ? $tag['value'] : 1;
        }
        return 1;
    }

    private static function convert(string $path, bool $write): string
    {
        $bytes = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($bytes === false || $bytes === '') throw new InvalidArgumentException('Не удалось прочитать картинку.');
        if (strlen($bytes) > self::MAX_BYTES) throw new InvalidArgumentException('Размер картинки не должен превышать 10 МБ.');
        $info = @getimagesizefromstring($bytes, $markers);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new InvalidArgumentException('Допустимы картинки JPEG, PNG и WebP.');
        }
        [$w, $h] = $info;
        if ($w < 1 || $h < 1 || $w + $h > 10000 || max($w, $h) > 20 * min($w, $h)) {
            throw new InvalidArgumentException('Сумма сторон картинки должна быть до 10 000 пикселей, соотношение — до 20:1.');
        }
        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (!$image || imagesx($image) !== $w || imagesy($image) !== $h) {
            throw new InvalidArgumentException('Не удалось декодировать картинку.');
        }
        if ($info[2] === IMAGETYPE_JPEG) {
            $orientation = self::orientation($markers['APP1'] ?? '');
            $angle = match ($orientation) {
                3 => 180, 5, 8 => 90, 6, 7 => -90, default => 0,
            };
            if ($orientation === 4) imageflip($image, IMG_FLIP_VERTICAL);
            if (in_array($orientation, [2, 5, 7], true)) imageflip($image, IMG_FLIP_HORIZONTAL);
            if ($angle) {
                $image = @imagerotate($image, $angle, 0);
                if (!$image) throw new InvalidArgumentException('Не удалось повернуть картинку.');
            }
        } else {
            $canvas = imagecreatetruecolor($w, $h);
            imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
            imagecopy($canvas, $image, 0, 0, 0, 0, $w, $h);
            $image = $canvas;
        }
        // Dense PNG or WebP input can exceed Telegram's byte limit after conversion.
        foreach ([90, 75, 55] as $quality) {
            ob_start();
            try {
                $ok = @imagejpeg($image, null, $quality);
                $jpeg = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            if (!$ok || !$jpeg || !str_ends_with($jpeg, "\xff\xd9")) throw new RuntimeException('Не удалось создать JPEG.');
            if (strlen($jpeg) <= self::MAX_BYTES) break;
        }
        if (strlen($jpeg) > self::MAX_BYTES) throw new InvalidArgumentException('JPEG превышает 10 МБ. Уменьши размер картинки.');

        $webPath = '/upload/lyra/manual_'.bin2hex(random_bytes(16)).'.jpg';
        if (!$write) return $webPath;
        $root = dirname(__DIR__, 2);
        $dir = $root.'/upload/lyra';
        if (is_link($root.'/upload') || is_link($dir)
            || (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) || realpath($dir) !== $dir) {
            throw new RuntimeException('Каталог картинок недоступен.');
        }
        $file = @fopen($root.$webPath, 'xb');
        if (!$file) throw new RuntimeException('Не удалось создать файл картинки.');
        $written = @fwrite($file, $jpeg);
        if (!@fclose($file) || $written !== strlen($jpeg)) {
            self::discard($webPath);
            throw new RuntimeException('Не удалось сохранить картинку.');
        }
        return $webPath;
    }

    /** Called only for a new file that was not attached to a revision. */
    public static function discard(string $webPath): void
    {
        $file = dirname(__DIR__, 2).$webPath;
        if (preg_match('~\A/upload/lyra/manual_[a-f0-9]{32}\.jpg\z~D', $webPath)
            && realpath($file) === $file && !is_link($file)) {
            @unlink($file);
        }
    }
}
