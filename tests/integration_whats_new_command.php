<?php
use Domain\BotCommandManager;
use Infra\Database;
use LLM\BotWorker;
use LLM\JobQueue;
use LLM\LLMManager;

require __DIR__ . '/integration_helpers.php';
it_require_db()->close();
Domain\Auth::check(); // Открыть синтетическую CLI-сессию до вывода результатов.
$_SESSION['user_id'] = 1;
$_SESSION['roles'] = ['admin'];
$_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
$app = Core\Application::getInstance();
$db = Database::getInstance()->getConnection();
$commands = new BotCommandManager();
$prefix = '/чтонового';
$seed = $db->query("SELECT * FROM bot_commands WHERE command_prefix='/чтонового'")->fetch_assoc();
check(($seed['handler_type'] ?? '') === 'whats_new', 'supplied command exists');
if (!$seed) it_done();

$db->begin_transaction();
try {
    $db->query("UPDATE bot_commands SET is_active=1 WHERE command_prefix='/чтонового'");
    $command = BotCommandManager::matchCommand($commands->getActive(), $prefix);
    check(($command['handler_type'] ?? '') === 'whats_new', 'enabled command matches the supplied prefix');

    // Exercise the worker's reactive path with only this test job.
    $queue = new class extends JobQueue {
        public array $job;
        public array $completed = [];
        public function claimDue(int $limit = 50): array { return [$this->job]; }
        public function claimMentionBurst(int $windowSeconds = 10): array { return []; }
        public function complete(array $ids): void { $this->completed = $ids; }
    };
    $queue->job = ['id'=>1, 'type'=>'dynamic_command', 'data'=>['command'=>$command, 'message'=>$prefix]];
    $llm = new class extends LLMManager {
        public array $results = [];
        public function isEnabled() { return true; }
        public function processTrigger($triggerType, $contextData = []) {
            return $this->results[] = parent::processTrigger($triggerType, $contextData);
        }
        public function contextLimit(): int {
            throw new LogicException('The inactive help handler reached text generation');
        }
    };
    $worker = new BotWorker();
    (new ReflectionProperty(BotWorker::class, 'queue'))->setValue($worker, $queue);
    (new ReflectionProperty(BotWorker::class, 'llm'))->setValue($worker, $llm);
    $messageCount = fn() => (int)$db->query('SELECT COUNT(*) FROM chat_messages')->fetch_row()[0];
    $before = $messageCount();
    (new ReflectionMethod(BotWorker::class, 'reactive'))->invoke($worker);
    check($llm->results === [true] && $queue->completed === [1], 'worker handles and completes the command');
    check($messageCount() === $before, 'worker sends no chat reply');

    ob_start();
    $app->includeComponent('AdminBotCommands');
    $html = ob_get_clean();
    check(str_contains($html, '<option value="whats_new">'), 'administrator can select the command type');
    check((bool)preg_match('/<span[^>]*>Что нового<\/span>/u', $html), 'administrator sees the correct type badge');
} finally {
    $db->rollback();
}
it_done();
