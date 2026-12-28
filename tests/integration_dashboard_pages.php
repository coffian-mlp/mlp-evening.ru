<?php
use Core\DashboardPages as Pages;
use Domain\Auth;
use Infra\Database;

require __DIR__ . '/integration_helpers.php';
if (!is_file('/.dockerenv') || (it_config()['db']['host'] ?? '') !== 'db') it_skip('Docker only');
$db = it_require_db();

// Отдельный запрос на процесс: require_once, сессия, exit в гейте и кеш настроек.
if (isset($argv[1])) {
    [,$role,$section,$tab] = $argv;
    $_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = Pages::url($section, $tab);
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_GET = compact('section','tab');
    if (isset($argv[4])) parse_str($argv[4], $_GET);
    Auth::check();
    if ($role !== 'guest') {
        $id = $db->execute_query('SELECT id FROM users WHERE role=? LIMIT 1', [$role])->fetch_column();
        if (!$id) throw new RuntimeException("Нет тестового пользователя $role");
        $_SESSION['user_id'] = (int)$id;
    }
    $conn = Database::getInstance()->getConnection();
    $questions = static fn() => (int)$conn->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch_row()[1];
    $before = $questions();
    ob_start();
    register_shutdown_function(static function () use ($questions, $before) {
        $html = '';
        while (ob_get_level()) $html = ob_get_clean() . $html;
        $classes = [];
        $loaded = [];
        foreach (get_included_files() as $file) {
            if (preg_match('~/Components/(Admin\w+|DbAdmin|EpisodeCatalogue)/class\.php$~', $file, $m)) {
                $classes[] = $m[1];
            }
            if (preg_match('~/Components/(Admin\w+|DbAdmin|EpisodeCatalogue)/templates/([^/]+)/template.php$~', $file, $m)) {
                $loaded[] = $m[1] . ($m[2] === 'default' ? '' : '/' . $m[2]);
            }
        }
        echo json_encode([http_response_code() ?: 200, $classes, $loaded, strlen($html), $questions()-$before-1, str_contains($html, 'class="nav-grid"'),
            str_contains($html, 'Таблица не найдена'), substr_count($html, 'id="user-modal"')]);
    });
    require dirname(__DIR__) . '/dashboard/index.php';
    exit;
}

foreach (Pages::SECTIONS as $section => $menu) {
    foreach ($menu['tabs'] as $tab => $page) {
        $expected = array_map(fn($args) => implode('/', $args), $page['components']);
        if ($section === 'announcements' && $tab === 'posts') $expected[] = 'AdminSettings/announcements';
        if ($section === 'episodes' && $tab === 'catalogue') $expected[] = 'EpisodeCatalogue';
        if (in_array('AdminBotCommands', $expected, true)) $expected[] = 'AdminUsage';
        // Настройки анонсов подключаются как вложенный шаблон без создания AdminSettings.
        $expectedClasses = [];
        foreach ($expected as $item) {
            if ($item !== 'AdminSettings/announcements') $expectedClasses[] = explode('/', $item)[0];
        }
        foreach (['admin'=>200,'user'=>403,'guest'=>302] as $role=>$code) {
            $command = [PHP_BINARY, __FILE__, $role, $section, $tab];
            $result = shell_exec(implode(' ', array_map('escapeshellarg', $command)));
            [$status,$classes,$loaded,$bytes,$queries,$menuRendered,,$cards] = json_decode($result, true, 512, JSON_THROW_ON_ERROR);
            if ($role === 'admin' && $section === 'users') check($cards === 1, "$tab — одна карточка");
            if ($role === 'admin' && $tab === 'database') $listQueries = $queries;
            check($status === $code && $menuRendered === ($role === 'admin')
                && $classes === ($role === 'admin' ? $expectedClasses : [])
                && $loaded === ($role === 'admin' ? $expected : []) && $queries > 0,
                "$section/$tab $role HTTP=$status bytes=$bytes queries=$queries " . implode(',', $loaded));
        }
    }
}
foreach (['missing_table_550', 'unknown`name', ['users']] as $table) {
    foreach (['list', 'view'] as $action) {
        $query = http_build_query(['table'=>$table, 'db_action'=>$action]);
        $command = [PHP_BINARY, __FILE__, 'admin', 'system', 'database', $query];
        $result = shell_exec(implode(' ', array_map('escapeshellarg', $command)));
        [$status,,,,$queries,,$notFound] = json_decode($result, true, 512, JSON_THROW_ON_ERROR);
        check($status === 200 && $notFound && $queries === $listQueries, "Без дополнительных запросов: $query");
    }
}
it_done();
