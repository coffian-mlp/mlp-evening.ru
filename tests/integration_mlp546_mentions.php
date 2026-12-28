<?php
require_once __DIR__.'/integration_helpers.php';

use Domain\UserManager;
use LLM\LyraArtist;
use LLM\ModerationCommand;

it_require_db()->close();
$db = Infra\Database::getInstance()->getConnection();
$db->begin_transaction();
try {
    $users = new UserManager();
    $id = $users->createUser('it546_'.bin2hex(random_bytes(5)), 'Synthetic-546!', 'user', 'Пшеница');
    Domain\Privacy::setAccountConsent($id,true,false);
    Domain\Privacy::unlockAccount($id);
    Infra\ConfigManager::getInstance()->setOption('ai_memory_enabled','0');
    $llm = new class extends LLM\LLMManager {
        public function generateUtility(array $context, string $systemPrompt, ?int $deadlineSec = null, ?int $timeoutSec = null): ?string {
            return null;
        }
    };
    $artist = new LyraArtist($llm);
    $method = new ReflectionMethod($artist,'mentionedDrawingSubject');
    $identities = [];
    foreach (['Пшеница','Пшеницу'] as $name) {
        $subject = "@$name в коробке";
        $context = $llm->commandMentionContext('/нарисуй '.$subject);
        check(array_column($context['users'],'id')===[$id], "command identity @$name");
        $identity = null;
        $scene = $method->invokeArgs($artist,[$subject,&$identity]);
        check(str_contains($scene,$subject) && str_contains((string)$identity,'Пшеница'), "drawing identity @$name");
        $identities[] = $identity;
    }
    check($identities[0]===$identities[1], 'same artist identity');
    foreach (['@Пшеницу 30м','@Пшеницу'] as $args) {
        $target = ModerationCommand::parseArgs($args)['target'];
        check($target==='Пшеницу' && !$users->findByLoginOrNickname($target), "no moderation target for $args");
    }
    check((int)$users->findByLoginOrNickname('Пшеница')['id']===$id, 'exact moderation target');
} finally {
    $db->rollback();
}
it_done();
