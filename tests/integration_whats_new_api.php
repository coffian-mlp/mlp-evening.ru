<?php
use Domain\Privacy;
use Domain\UserManager;
use Domain\WhatsNewManager;
use Infra\Database;

require __DIR__ . '/integration_helpers.php';
if (PHP_SAPI !== 'cli' || !is_file('/.dockerenv') || (it_config()['db']['host'] ?? '') !== 'db') {
    it_skip('isolated Docker database required');
}

$root = dirname(__DIR__);
$literal = '<b>Текст</b> & "кавычки"';
$fields = ['audience'=>'viewer', 'title'=>$literal, 'list_line'=>'Строка', 'body'=>'Нажми «'.$literal.'».',
    'aliases'=>'пример', 'ticket'=>'MLP-516', 'released_at'=>'2026-12-10T12:00:00'];

// api.php exits after sending its response. Each request has a real role, an
// isolated catalogue and a transaction that rolls back the synthetic account.
if (($argv[1] ?? '') === 'request') {
    [$actor, $post] = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $db = Database::getInstance()->getConnection();
    $definition = $db->query('SHOW CREATE TABLE whats_new_entries')->fetch_row()[1];
    $db->query(str_replace('CREATE TABLE ', 'CREATE TEMPORARY TABLE ', $definition));
    // SHOW CREATE TABLE also copies the live catalogue's next ID.
    $db->query('ALTER TABLE whats_new_entries AUTO_INCREMENT = 1');
    $db->begin_transaction();
    $catalogue = new WhatsNewManager($db);
    $catalogue->save($fields);
    if ($post['action'] === 'announce_whats_new') {
        $catalogue->setPublished(1, 1, true);
        $config = Infra\ConfigManager::getInstance();
        foreach (['ai_enabled'=>1, 'ai_openai_key'=>'synthetic-local'] as $key=>$value) {
            $config->setOption($key, $value);
        }
    }
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['DOCUMENT_ROOT'] = $root;
    $_SERVER['REQUEST_URI'] = '/api.php';
    session_start();
    if ($actor !== 'guest') {
        $id = (new UserManager())->createUser('it_516_'.bin2hex(random_bytes(6)), bin2hex(random_bytes(12)), $actor);
        Privacy::setAccountConsent($id, true, false);
        if ($post['action'] === 'announce_whats_new') {
            $config->setOption('ai_bot_user_id', $id);
        }
        $_SESSION = ['user_id'=>$id, 'username'=>'Тест справок', 'role'=>$actor, 'csrf_token'=>'fixture'];
    }
    register_shutdown_function(static function () use ($db) {
        // Keep the status separate from the actual API response on stdout.
        fwrite(STDERR, (string)(http_response_code() ?: 200));
        $db->rollback();
        session_destroy();
    });
    if ($post['action'] === 'render') {
        $_GET = ['wn_audience'=>'viewer', 'wn_entry'=>'1'];
        $app = Core\Application::getInstance();
        $app->includeComponent('AdminWhatsNew');
        exit;
    }
    $_POST = $post;
    require $root . '/api.php';
    exit(1);
}

it_require_db()->close();
function catalogueRequest(string $actor, array $post): array
{
    $process = proc_open([PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=/dev/stderr', __FILE__, 'request'],
        [0=>['pipe','r'], 1=>['pipe','w'], 2=>['pipe','w']], $pipes);
    fwrite($pipes[0], json_encode([$actor, $post], JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $body = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || !ctype_digit($status)) {
        throw new RuntimeException('Fixture failed for '.$post['action'].' ('.$actor.'): '.$status);
    }
    return [(int)$status, $post['action'] === 'render' ? $body : json_decode($body, true, 512, JSON_THROW_ON_ERROR)];
}

$save = ['action'=>'save_whats_new', 'id'=>'0', 'revision'=>'0'] + $fields;
$publish = ['action'=>'publish_whats_new', 'id'=>'1', 'revision'=>'1', 'published'=>'1'];
$import = ['action'=>'import_whats_new'];
$announce = ['action'=>'announce_whats_new', 'id'=>'1', 'revision'=>'2'];
foreach ([$save, $publish, $import, $announce] as $post) {
    $action = $post['action'];
    [, $guest] = catalogueRequest('guest', $post);
    check($guest['success'] === false && $guest['message'] === 'Unauthorized', "$action denies guest");
    [$status, $user] = catalogueRequest('user', $post + ['csrf_token'=>'fixture']);
    check($status === 403 && $user['success'] === false && $user['message'] === 'Access Denied', "$action denies ordinary user with valid CSRF");
    foreach (['', 'wrong'] as $token) {
        [, $denied] = catalogueRequest('admin', $token === '' ? $post : $post + ['csrf_token'=>$token]);
        check($denied['success'] === false && str_contains($denied['message'], 'безопасности'), "$action rejects missing or invalid CSRF");
    }
    [$status, $result] = catalogueRequest('admin', $post + ['csrf_token'=>'fixture']);
    check($status === 200 && $result['success'] === true, "$action accepts administrator");
    if ($action === 'save_whats_new') check($result['data']['id'] === 2, 'save returns the created card ID');
    if ($action === 'import_whats_new') {
        check($result['data']['added'] === count(glob($root.'/src/Domain/WhatsNewDrafts/*.json')), 'import reports all supplied cards');
    }
}
foreach ([$save, $publish, $announce] as $post) {
    $post = array_replace($post, ['id'=>'1', 'revision'=>'9', 'csrf_token'=>'fixture']);
    [$status, $stale] = catalogueRequest('admin', $post);
    check($status === 409 && !$stale['success'] && str_contains($stale['message'], 'изменилась'), $post['action'].' reports a revision conflict');
}
[$status, $html] = catalogueRequest('admin', ['action'=>'render']);
check($status === 200 && str_contains($html, htmlspecialchars($literal, ENT_QUOTES, 'UTF-8'))
    && !str_contains($html, $literal), 'form renders the stored title, body and required term as text');
it_done();
