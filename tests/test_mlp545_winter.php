<?php
require_once dirname(__DIR__) . '/autoload.php';

use Domain\SiteAppearance;

$passed = 0;
$check = static function ($actual, $expected) use (&$passed) {
    if ($actual !== $expected) throw new RuntimeException(var_export([$actual, $expected], true));
    ++$passed;
};
foreach ([
    '2026-12-30 20:59:59' => false,
    '2026-12-30 21:00:00' => true,
    '2027-01-01 00:00:00' => true,
    '2027-01-14 20:59:59' => true,
    '2027-01-14 21:00:00' => false,
    '2028-12-31 15:00:00' => true,
] as $utc => $expected) {
    $check(SiteAppearance::isWinter(new DateTimeImmutable($utc . ' UTC')), $expected);
}
$summer = new DateTimeImmutable('2026-06-01 UTC');
foreach (['guest' => false, 'user' => false, 'admin' => true] as $role => $allowed) {
    $check(SiteAppearance::isWinter($summer, '1', $role === 'admin'), $allowed);
}
$check(SiteAppearance::isWinter($summer, '0', true), false);
foreach (['luna', 'celestia'] as $name) {
    $key = "theme_{$name}_background";
    $default = SiteAppearance::DEFAULTS[$key];
    $check(SiteAppearance::resolveAsset($key, '', true, fn() => false), $default);
    $check(SiteAppearance::resolveAsset($key, '', false, fn() => true), $default);
    $check(SiteAppearance::resolveAsset($key, '/custom.webp', true, fn() => true), '/custom.webp');
    $winter = "/assets/img/themes/{$name}-winter.webp";
    $check(SiteAppearance::resolveAsset($key, '', true, fn($path) => str_ends_with($path, $winter)), $winter . '?v=20261228');
}
echo "ALL PASS $passed\n";
