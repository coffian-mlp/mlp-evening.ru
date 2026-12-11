<?php
require dirname(__DIR__, 2).'/autoload.php';

use Domain\WhatsNewManager;
use Infra\ConfigManager;
use Infra\Database;
use Tests\AddressedTransport;

if (PHP_SAPI !== 'cli' || !is_file('/.dockerenv') || !is_file(dirname(__DIR__, 2).'/.mlp516-owned')
    || Infra\Env::get('DB_HOST') !== 'db' || Infra\Env::get('DB_NAME') !== 'mlp_phase3') {
    throw new RuntimeException('Для проверки нужен изолированный стенд MLP-516.');
}
require __DIR__.'/addressed_reply_transport.php';
require __DIR__.'/addressed_reply_fixture.php';

$db = Database::getInstance()->getConnection();
$cfg = ConfigManager::getInstance();
$file = dirname(__DIR__, 2).'/cache/mlp516-browser.json';
$action = $argv[1] ?? '';
if ($action === 'setup') {
    if (is_file($file)) throw new RuntimeException('Сначала очисти предыдущую фикстуру.');
    $state = addressedSetup();
    $state['command'] = (int)$db->query("SELECT is_active FROM bot_commands WHERE command_prefix='/чтонового'")->fetch_row()[0];
    $state['entry'] = 0;
    // Только временные синтетические данные контейнера. Nginx запрещает HTTP-доступ к cache/.
    umask(0077);
    file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR));
    // Dispose of the synthetic sign-in greetings before starting the tested user flow.
    $cfg->setOption('ai_enabled', '0');
    AddressedTransport::reset([]);
    addressedTick();
    $cfg->setOption('ai_enabled', '1');
    $cfg->setOption('ai_live_confirm', '1');
    $cfg->setOption('ai_aliases', 'лира');
    $cfg->setOption('chat_rate_limit', '0');
    $db->query("UPDATE bot_commands SET is_active=1 WHERE command_prefix='/чтонового'");
    Domain\Privacy::setAccountConsent($state['bot'], true, false);
    $catalogue = new WhatsNewManager();
    $state['entry'] = $catalogue->save([
        'audience'=>'viewer', 'title'=>'Рисунок на тестовом экране', 'list_line'=>'Новый экран в плеере',
        'body'=>'Сначала нажми «Панель», затем выбери «Экран».', 'aliases'=>['пробный экран', 'телевизор'],
        'ticket'=>'MLP-516', 'released_at'=>gmdate('Y-m-d H:i:s'),
    ]);
    file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR));
    $catalogue->setPublished($state['entry'], 1, true);
    echo json_encode(['entry'=>$state['entry'], 'bot'=>$state['bot']]);
    exit;
}
if (!is_file($file)) {
    if ($action === 'cleanup') { echo '{}'; exit; }
    throw new RuntimeException('Фикстура ещё не создана.');
}
$state = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
switch ($action) {
    case 'cleanup':
        $db->execute_query("DELETE FROM command_interactions WHERE type='whats_new_list' AND bot_user_id=?", [$state['bot']]);
        $db->execute_query('DELETE FROM whats_new_entries WHERE id=?', [$state['entry']]);
        $db->execute_query("UPDATE bot_commands SET is_active=? WHERE command_prefix='/чтонового'", [$state['command']]);
        addressedCleanup($state);
        unlink($file);
        echo '{}';
        break;
    case 'disable':
    case 'enable':
        $cfg->setOption('ai_enabled', $action === 'enable' ? '1' : '0');
        echo '{}';
        break;
    case 'selection-counts':
        $sources = $db->execute_query('SELECT COUNT(*) FROM chat_messages WHERE id>? AND message=?',
            [$state['chat_messages'],$argv[2]]);
        $mentions = $db->execute_query("SELECT COUNT(*) FROM llm_jobs WHERE id>? AND type='mention'", [$state['llm_jobs']]);
        echo json_encode(['sources'=>(int)$sources->fetch_row()[0], 'mentions'=>(int)$mentions->fetch_row()[0]]);
        break;
    case 'routes':
        $jobs = $db->execute_query("SELECT j.type,j.payload->>'$.command.handler_type' AS handler,
                   j.payload->>'$.whats_new_op' AS operation
              FROM llm_jobs j JOIN chat_messages m ON m.id=CAST(j.payload->>'$.message_id' AS UNSIGNED)
             WHERE j.id>? AND m.id>? AND m.message=? ORDER BY j.id",
            [$state['llm_jobs'], $state['chat_messages'], htmlspecialchars($argv[2], ENT_QUOTES, 'UTF-8')]);
        $routes = [];
        foreach ($jobs as $job) {
            $routes[] = $job['type'] === 'dynamic_command'
                ? $job['handler'].':'.$job['operation']
                : $job['type'];
        }
        echo json_encode($routes);
        break;
    case 'tick':
        $text = match ($argv[2] ?? '') {
            'list' => 'Вот новости за месяц. Выбери номер, и я расскажу подробнее.',
            'article' => 'У нас появился тестовый экран. Нажми Панель и выбери Экран.',
            'disabled' => 'SILENCE',
            default => throw new InvalidArgumentException('Неизвестный сценарий воркера.'),
        };
        AddressedTransport::reset(array_fill(0, 12, ['text'=>$text]));
        addressedTick();
        echo json_encode(array_column(AddressedTransport::$calls, 'model'));
        break;
    default:
        throw new InvalidArgumentException('Неизвестное действие.');
}
