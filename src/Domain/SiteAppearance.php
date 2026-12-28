<?php
namespace Domain;

use Infra\ConfigManager;

/** Shared theme asset defaults and validation for administration and rendering. */
class SiteAppearance {
    public const DEFAULTS = [
        'theme_luna_background' => '/assets/img/themes/luna-background.webp?v=20261209',
        'theme_luna_logo' => '/assets/img/themes/luna-logo.webp',
        'theme_celestia_background' => '/assets/img/themes/celestia-background.webp?v=20261209',
        'theme_celestia_logo' => '/assets/img/themes/celestia-logo.webp',
    ];

    public static function normalizeImageUrl($value): string {
        if (!is_string($value)) throw new \InvalidArgumentException('Укажи путь к изображению или ссылку HTTP(S).');
        $value = trim($value);
        if ($value === '') return '';
        if (strlen($value) > 2048 || preg_match('~[\x00-\x20\x7f\x22\x27<>\\\\(){};]~', $value)) {
            throw new \InvalidArgumentException('Укажи путь к изображению или ссылку HTTP(S) без пробелов.');
        }
        if (str_starts_with($value, '/') && !str_starts_with($value, '//')) return $value;
        if (filter_var($value, FILTER_VALIDATE_URL) && in_array(strtolower(parse_url($value, PHP_URL_SCHEME) ?? ''), ['http', 'https'], true)
            && parse_url($value, PHP_URL_USER) === null && parse_url($value, PHP_URL_PASS) === null) return $value;
        throw new \InvalidArgumentException('Укажи путь от корня сайта (/upload/…) или ссылку HTTP(S).');
    }

    public static function isWinter(\DateTimeImmutable $now, mixed $preview = null, bool $admin = false): bool {
        $day = $now->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('md');
        return $day === '1231' || $day <= '0114' || ($admin && $preview === '1');
    }

    public static function resolveAsset(string $key, mixed $value, bool $winter, ?callable $exists = null): string {
        try { $value = self::normalizeImageUrl($value); }
        catch (\InvalidArgumentException $e) { $value = ''; }
        if ($value !== '') return $value;

        if ($winter && str_ends_with($key, '_background')) {
            $path = str_replace('-background.webp', '-winter.webp', explode('?', self::DEFAULTS[$key])[0]);
            if (($exists ?? 'is_file')(dirname(__DIR__, 2) . $path)) return $path . '?v=20261228';
        }
        return self::DEFAULTS[$key];
    }

    public static function assets(bool $winter = false): array {
        $config = ConfigManager::getInstance();
        $assets = [];
        foreach (array_keys(self::DEFAULTS) as $key) {
            $assets[$key] = self::resolveAsset($key, $config->getOption($key, ''), $winter);
        }
        return $assets;
    }
}
