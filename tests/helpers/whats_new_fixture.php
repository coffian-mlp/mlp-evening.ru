<?php
require dirname(__DIR__, 2) . '/autoload.php';

if (PHP_SAPI !== 'cli' || !is_file('/.dockerenv') || !is_file(dirname(__DIR__, 2) . '/.mlp516-owned')
    || Infra\Env::get('DB_HOST') !== 'db' || Infra\Env::get('DB_NAME') !== 'mlp_phase3') {
    throw new RuntimeException('Для фикстуры нужен изолированный Docker-стенд MLP-516.');
}

if (($argv[1] ?? '') === 'reset-catalogue') {
    Infra\Database::getInstance()->getConnection()->query('TRUNCATE TABLE whats_new_entries');
    echo "Synthetic catalogue reset\n";
    exit;
}

$users = new Domain\UserManager();
foreach (['admin', 'user'] as $role) {
    $login = 'synthetic516' . $role;
    $existing = $users->getUserByLogin($login);
    $id = $existing['id'] ?? $users->createUser($login, 'Local516Fixture', $role, 'Тест ' . $role);
    Domain\Privacy::setAccountConsent((int)$id, true);
    if (!Domain\Auth::login($login, 'Local516Fixture')) {
        throw new RuntimeException('Не удалось войти в синтетическую учётную запись.');
    }
    Domain\Privacy::saveChoices(false, false);
    Domain\Auth::logout();
}
Infra\ConfigManager::getInstance()->setOption('ai_enabled', 0);
echo "Synthetic accounts ready\n";
