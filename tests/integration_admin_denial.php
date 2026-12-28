<?php
require __DIR__ . '/integration_helpers.php';

// Each entry point calls exit on denial. Isolate the request so that the runner
// can verify its status, complete output and PHP diagnostics.
if (PHP_SAPI !== 'cli') exit(1);
if ((it_config()['db']['host'] ?? '') !== 'db' || !is_file('/.dockerenv')) it_skip('isolated Docker database required');
$actions = ['update_announcements', 'save_stream_settings', 'self_hosted_stream_status', 'self_hosted_stream_credentials'];
if (($argv[1] ?? '') === 'request') {
    $root = dirname(__DIR__);
    $_SERVER['DOCUMENT_ROOT'] = $root;
    $_SERVER['REQUEST_URI'] = '/stream-preview.php';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    session_start();
    if ($argv[3] !== 'guest') {
        $_SESSION = ['user_id' => (int)$argv[3], 'username' => 'Test reader', 'role' => 'user', 'csrf_token' => 'fixture'];
    }
    register_shutdown_function(static function () {
        fwrite(STDERR, 'HTTP ' . (http_response_code() ?: 200));
        session_destroy();
    });
    if ($argv[2] === 'preview') require $root . '/stream-preview.php';
    elseif ($argv[2] === 'statistics') {
        require $root . '/init.php';
        $app->includeComponent('AdminStatistics');
    } elseif (in_array($argv[2], $actions, true)) {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => $argv[2], 'csrf_token' => 'fixture'];
        require $root . '/api.php';
    }
    exit(1);
}

it_require_db();
$users = new Domain\UserManager();
$userId = $users->createUser('it_509_' . bin2hex(random_bytes(6)), bin2hex(random_bytes(16)));
try {
    Domain\Privacy::setAccountConsent($userId, true, false);
    Domain\Privacy::unlockAccount($userId);
    $request = static function (string $target, string $actor, int $status): string {
        $proc = proc_open([PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=/dev/stderr', __FILE__, 'request', $target, $actor],
            [1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
        $body = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $log = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        check(proc_close($proc) === 0 && $log === 'HTTP ' . $status, "$target ($actor) returns $status without PHP diagnostics");
        return $body;
    };
    foreach (['preview', 'statistics'] as $page) {
        $body = $request($page, (string)$userId, 403);
        foreach (['<!DOCTYPE html>', 'class="main-header"', '/assets/js/theme.js', 'class="error-content"', 'id="privacy-panel"', '</html>'] as $marker) {
            check(str_contains($body, $marker), "$page contains $marker");
        }
        check(trim($request($page, 'guest', 302)) === '', "$page redirects guest before rendering");
    }
    foreach ($actions as $action) {
        $json = json_decode($request($action, (string)$userId, $action === 'update_announcements' ? 200 : 403), true);
        check($json === ['success'=>false, 'message'=>'Access Denied', 'type'=>'error'], "$action returns the API permission error");
    }
} finally {
    Domain\Privacy::stageErasure($userId, []);
    $users->deleteUser($userId);
}
it_done();
