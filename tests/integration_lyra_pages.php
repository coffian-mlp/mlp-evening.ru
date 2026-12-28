<?php
use Core\DashboardPages as Pages;
use Domain\Auth;
use Api\SettingsController;

require __DIR__ . '/integration_helpers.php';
if (!is_file('/.dockerenv') || (it_config()['db']['host'] ?? '') !== 'db') it_skip('Docker only');
$db = it_require_db();
if (isset($argv[1])) {
    $_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['REQUEST_METHOD'] = $argv[1] === 'save' ? 'POST' : 'GET';
    $_SERVER['REQUEST_URI'] = '/dashboard/';
    Auth::check();
    $_SESSION['user_id'] = (int)$db->query("SELECT id FROM users WHERE role='admin' LIMIT 1")->fetch_column();
    if ($argv[1] === 'save') {
        Auth::refreshRoles();
        $_POST = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        if ($argv[2] === 'save_stream_settings') Api\SelfHostedStreamController::save();
        if ($argv[2] === 'save_stream_monitor_settings') Api\EventController::saveMonitoring();
        if ($argv[2] === 'update_announcements') SettingsController::updateAnnouncements();
        SettingsController::update();
    }
    if (in_array($argv[1], ['row','csv','edit'], true)) {
        $_POST = ['table'=>'site_options'] + json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        if ($argv[1] === 'edit') Api\DbAdminController::updateRow();
        if ($argv[1] === 'row') Api\DbAdminController::getRow();
        Api\DbAdminController::export();
    }
    parse_str($argv[1], $_GET);
    require dirname(__DIR__) . '/dashboard/index.php';
    exit;
}

function request551(string $query, array $data = [], string $action = "update_settings"): string {
    $proc = proc_open([PHP_BINARY, __FILE__, $query, $action], [['pipe','r'],['pipe','w']], $pipes);
    fwrite($pipes[0], json_encode($data, JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $body = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($proc) !== 0) throw new RuntimeException('Ошибка дочернего запроса');
    return $body;
}

$snapshot = fn() => array_column($db->query('SELECT key_name,value FROM site_options ORDER BY key_name')->fetch_all(MYSQLI_ASSOC), 'value', 'key_name');
$original = $snapshot();
$keys = (new ReflectionClassConstant(SettingsController::class, 'KEYS'))->getValue();
$secrets = ['ai_openai_key','ai_openrouter_key','ai_routerai_key','ai_yandex_key','ai_gigachat_key','ai_proxy_url','smtp_pass','telegram_bot_token'];
$fake = [];
foreach ($secrets as $key) $fake[$key] = 'fake551_' . bin2hex(random_bytes(12));
$announcementSecrets = [
    'announcements_token' => '123456:' . bin2hex(random_bytes(16)),
    'announcements_proxy_url' => 'https://user:' . bin2hex(random_bytes(16)) . '@proxy.invalid',
];
$clean = fn($body) => !array_filter($fake + $announcementSecrets, fn($v) => str_contains($body, $v));
$save = function ($fields) use ($clean) {
    $body = request551('save', $fields);
    check($clean($body) && (json_decode($body,true)['success'] ?? false), 'Ответ сохранения');
};
try {
    $announcement = Domain\AnnouncementSettings::values();
    $generation = Domain\AnnouncementPrompts::defaults() + Domain\AnnouncementContext::defaults();
    $stream = ['stream_source'=>'external','self_hosted_hls_url'=>'/live/evening/index.m3u8','stream_monitor_default_streamer'=>'0'];
    $save($fake);
    check(array_intersect_key($snapshot(), $fake) == $fake, 'Новые значения');
    $before = $snapshot();
    $save(array_fill_keys($secrets, ''));
    check($snapshot() === $before, 'Пустые значения старой формы');
    $save(array_fill_keys($secrets, '  '));
    check($snapshot() === $before, 'Пробельные значения');
    $save($fake);
    $before = $snapshot();
    $edit = request551('edit', ['__pk_value'=>'smtp_pass', 'value'=>'']);
    check($clean($edit) && $snapshot() === $before, 'Старая карточка БД не изменяет секрет');
    foreach ($announcementSecrets as $key => $value) {
        Infra\ConfigManager::getInstance()->setOption($key, $value);
        check(($snapshot()[$key] ?? null) === $value, "Подготовлена строка $key");
        $table = request551('section=system&tab=database&db_action=view&table=site_options&filter_column=key_name&filter_value=' . $key);
        check($clean($table) && str_contains($table, 'id="tab-database"') && str_contains($table, 'Нет данных'), "Скрыта строка $key в таблице");
    }
    $csv = request551('csv');
    foreach ($announcementSecrets as $key => $_) {
        check(!str_contains($csv, $key), "Нет строки $key в CSV");
    }
    check($clean($csv) && str_contains($csv, 'key_name') && str_contains($csv, 'value'), 'Экспорт CSV');
    foreach (array_keys($fake + $announcementSecrets) as $key) {
        $row = request551('row', ['id'=>$key]);
        check($clean($row) && (json_decode($row,true)['success'] ?? null) === false, "Закрыта строка $key");
    }
    foreach ($announcementSecrets as $key => $value) {
        $edit = request551('edit', ['__pk_value'=>$key, 'value'=>'changed']);
        check($clean($edit) && ($snapshot()[$key] ?? null) === $value, "Защищена запись $key");
        Infra\ConfigManager::getInstance()->setOption($key, $value);
    }
    $owners = [];
    $forms = [];
    $otherForms = [];
    foreach (Pages::SECTIONS as $section=>$menu) {
        foreach ($menu['tabs'] as $tab=>$page) {
            $query = http_build_query(compact('section','tab'));
            $body = request551($query);
            check($clean($body) && str_contains($body, 'id="tab-'.$page['panel'].'"'), "$section/$tab без секретов");
            $doc = new DOMDocument();
            @$doc->loadHTML($body);
            $xpath = new DOMXPath($doc);
            foreach ($xpath->query('//form[input[@name="action" and (@value="update_settings" or @value="save_stream_settings" or @value="update_announcements")] or @onsubmit="saveStreamMonitorSettings(event)"]') as $form) {
                $action = $xpath->query('input[@name="action"]', $form)->item(0)?->getAttribute('value') ?? 'save_stream_monitor_settings';
                $fields = [];
                foreach ($xpath->query('.//*[@name]', $form) as $field) {
                    $name = $field->getAttribute('name');
                    if ($name === 'default_streamer') $name = 'stream_monitor_default_streamer';
                    if (!isset($keys[$name]) && !isset($announcement[$name]) && !isset($stream[$name])) continue;
                    $type = $field->getAttribute('type');
                    if ($type === 'hidden') {
                        $fields[$name] = $field->getAttribute('value');
                        continue;
                    }
                    if ($type === 'radio' && !$field->hasAttribute('checked')) continue;
                    $owners[$name][] = "$section/$tab";
                    if (isset($fake[$name])) {
                        $fields[$name] = '';
                        check($field->getAttribute('value') === '' && $type === 'password'
                            && $xpath->query('.//input[@type="checkbox" and @name="clear_'.$name.'"]', $form)->length === 1, $name);
                    } elseif ($type === 'checkbox') {
                        check(($fields[$name] ?? null) === '0', "$name выключен");
                    } elseif ($field->tagName === 'select') {
                        $option = $xpath->query('option[@selected]', $field)->item(0) ?? $xpath->query('option', $field)->item(0);
                        $fields[$name] = $option->getAttribute('value');
                    } else {
                        $fields[$name] = $field->tagName === 'textarea' ? $field->textContent : $field->getAttribute('value');
                    }
                }
                if ($section === 'bot' || ($tab === 'control' && $action === 'update_settings')) {
                    $forms[$tab] = $fields;
                } else {
                    $otherForms[] = [$section, $tab, $action, $fields];
                }
            }
        }
    }
    check(!array_diff_key($announcement + $stream, $owners), 'Все поля анонсов, плеера и контроля');
    check(count($otherForms) === 10, 'Десять дополнительных форм');
    foreach ($otherForms as [$section, $tab, $action, $fields]) {
        foreach ($fields as $name=>$_) {
            $expected = match (true) {
                isset($generation[$name]) => 'announcements/prompts',
                isset($announcement[$name]) => 'announcements/settings',
                $name === 'stream_monitor_default_streamer' => 'stream/control',
                isset($stream[$name]), $name === 'stream_url' => 'stream/player',
                str_starts_with($name, 'privacy_') => 'site/privacy',
                str_starts_with($name, 'theme_') => 'site/appearance',
                str_starts_with($name, 'smtp_'), str_starts_with($name, 'telegram_') => 'site/auth',
                $name === 'debug_mode' => 'system/debug',
                default => 'chat/settings',
            };
            check("$section/$tab" === $expected, "$name на $expected");
        }
        if ($tab === 'prompts') $fields['announcements_main_chars'] = '721';
        if ($section === 'announcements' && $tab === 'settings') $fields['announcements_reminder_minutes'] = '121';
        $before = $snapshot();
        $post = $action === 'save_stream_monitor_settings' ? ['default_streamer'=>$fields['stream_monitor_default_streamer']] : $fields;
        $body = request551('save', $post, $action);
        $after = $snapshot();
        check($clean($body) && (json_decode($body,true)['success'] ?? false)
            && array_diff_key($before, $fields) === array_diff_key($after, $fields)
            && !array_diff_key($fields, $after) && array_intersect_key($after, $fake) == $fake, "$section/$tab $action изолирована");
    }
    check($after['announcements_main_chars'] === '721' && $after['announcements_reminder_minutes'] === '121', 'Обе правки сохранены');
    check(array_keys(array_diff_key($keys, $owners)) === ['ai_debug_log','ai_memory_recall_enabled','ai_memory_recall_expand'], 'Ключи без поля');
    check(!array_filter($owners, fn($tabs) => count($tabs) !== 1), 'Каждое поле ровно один раз');
    check(array_keys($forms) === ['control','persona','behavior','models','artist','memory'], 'Шесть форм');
    foreach ($forms as $tab=>$fields) {
        foreach ($fields as $name=>$_) {
            $expected = match (true) {
                str_starts_with($name, 'stream_command_') => 'control',
                str_starts_with($name, 'ai_image_') => 'artist',
                str_starts_with($name, 'ai_memory_'), $name === 'ai_oc_auto' => 'memory',
                in_array($name, ['ai_system_prompt','ai_additional_instructions','ai_chat_rules','ai_aliases'], true) => 'persona',
                preg_match('/^ai_(openai_|openrouter_|routerai_|gigachat_|yandex_|vision_|fast_|main_)/', $name) === 1,
                in_array($name, ['ai_proxy_url','ai_primary_provider','ai_max_tokens','ai_send_images','ai_public_base_url'], true) => 'models',
                default => 'behavior',
            };
            check($tab === $expected, "$name на $expected");
        }
        $flags = array_filter($fields, fn($v,$k) => $v === '0' && $keys[$k] === 'int', ARRAY_FILTER_USE_BOTH);
        if ($flags) $save(array_fill_keys(array_keys($flags), '1'));
        $before = $snapshot();
        $save($fields);
        $after = $snapshot();
        check(array_diff_key($before, $fields) === array_diff_key($after, $fields)
            && !array_diff_key($fields, $after)
            && array_intersect_key($after, $flags) == $flags && array_intersect_key($after, $fake) == $fake, "$tab изолирована");
    }
    check($clean(request551('section=system&tab=database&db_action=view&table=site_options')), 'Таблица настроек');
    foreach ($secrets as $key) {
        $before = $snapshot();
        $save(['clear_'.$key=>'1']);
        $before[$key] = '';
        check($snapshot() === $before, "Удаление $key");
    }
} finally {
    foreach ($keys + $announcement + $announcementSecrets + $stream as $key=>$_) {
        if (array_key_exists($key, $original)) {
            $db->execute_query('UPDATE site_options SET value=? WHERE key_name=?', [$original[$key],$key]);
        } else {
            $db->execute_query('DELETE FROM site_options WHERE key_name=?', [$key]);
        }
    }
}
it_done();
