<?php
// Рендер обоих шаблонов без подключения к БД, конфигурации сайта и сессии браузера.
namespace Domain;

if (PHP_SAPI !== 'cli') {
    exit;
}
class Auth
{
    public static function check(): bool { return true; }
    public static function isModerator(): bool { return false; }
    public static function generateCsrfToken(): string { return ''; }
}
$app = new class {
    public function includeComponent(string $name): void {}
};
$_SESSION = ['user_id' => 21, 'username' => 'Зритель'];
$popup = ($argv[1] ?? '') === 'popup';
$arResult = [
    'mode' => $popup ? 'popup' : 'local',
    'user' => ['avatar_url' => ''],
    'user_options' => [],
    'telegram_bot_username' => '',
    'telegram_auth_enabled' => false,
    'notification_after_id' => 40,
    'chat_driver' => $popup ? 'sse' : 'centrifugo',
    'centrifugo_url' => '',
    'centrifugo_token' => '',
    'sticker_map' => [],
    'frontend_sticker_data' => ['packs' => [], 'stickers' => []],
];
require __DIR__ . '/../../src/Components/Chat/templates/' . ($popup ? 'popup' : 'embedded') . '/template.php';
