<?php
require_once __DIR__ . '/integration_helpers.php';
it_require_db()->close();
require_once dirname(__DIR__) . '/src/Components/Chat/class.php';

session_start();
$app = new class {
    public function addCss(string $path): void {}
    public function addJs(string $path): void {}
};
class SnowballHintsChat extends Components\Chat\ChatComponent {
    protected function includeTemplate($templatePage = 'template.php') {}
    public function showsCommand(): bool {
        $this->executeComponent();
        return in_array('/снежок', array_column($this->result['bot_commands'], 'prefix'), true);
    }
}

$db = Infra\Database::getInstance()->getConnection();
$db->begin_transaction();
try {
    $_SESSION['user_id'] = (new Domain\UserManager())->createUser('it555_' . bin2hex(random_bytes(6)), bin2hex(random_bytes(20)), 'user', 'Viewer');
    $winter = Domain\SiteAppearance::isWinter(new DateTimeImmutable());
    foreach ([true, false] as $active) {
        $db->execute_query("UPDATE bot_commands SET is_active=? WHERE handler_type='snowball'", [(int)$active]);
        $knowledge = LLM\ChatKnowledge::forPersona(0);
        check(str_contains($knowledge, '/снежок') === ($active && $winter), 'season and activation in public command knowledge');
        foreach (['user', 'admin'] as $role) {
            $_SESSION['roles'] = [$role];
            $_SESSION['role'] = $role;
            foreach (['embedded', 'popup'] as $template) {
                $chat = new SnowballHintsChat('Chat', $template, []);
                check($chat->showsCommand() === ($active && ($winter || $role === 'admin')), "$role hints in $template");
            }
        }
    }
    $_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
    $app = Core\Application::getInstance();
    ob_start();
    $app->includeComponent('AdminBotCommands');
    $html = ob_get_clean();
    check(str_contains($html, '<option value="snowball">') && str_contains($html, 'name="is_active"'),
        'disabled command remains editable');
    $db->query("CREATE TEMPORARY TABLE bot_commands (handler_type ENUM('text') NOT NULL)");
    check(!(new Domain\BotCommandManager())->supportsSnowball(), 'old schema excludes snowball from the editor');
} finally {
    $db->rollback();
}
it_done();
