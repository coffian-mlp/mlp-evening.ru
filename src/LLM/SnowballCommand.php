<?php
namespace LLM;

use Domain\BotCommandManager;
use Domain\ChatManager;
use Domain\Snowball;
use Domain\SnowballMarker;
use Domain\UserManager;
use Domain\UserMention;
use Domain\UserRoles;
use Infra\ConfigManager;
use Infra\Database;
use Infra\Transaction;

final class SnowballCommand
{
    private const TIMEOUT = 8;
    private const DETAILS = [
        'пушистый иней на ветке', 'скрип свежего снега', 'серебристая метель',
        'красный шарф снеговика', 'замёрзшая лужа', 'следы зайца в сугробе',
        'узоры на замёрзшем окне', 'снежинка на носу', 'звон сосулек',
        'заснеженная еловая лапа', 'пар от горячего какао', 'полосатые варежки',
        'санки на горке', 'фонарь в снежной дымке',
    ];
    private const FALLBACKS = [
        'я попала снежком прямо в кончик носа!',
        'мой снежок угодил тебе за воротник!',
        'точное попадание! Снежная почта доставлена.',
        'я попала с первого броска! Как тебе снежная шапка?',
        'мой снежок попал в тебя и рассыпался на сотню снежинок!',
        'я угодила снежком прямо в твою аватарку!',
        'прямое попадание! Теперь у тебя снежные усы.',
        'мой снежок попал в цель, теперь ты в инее!',
    ];

    /** The first unknown or ambiguous name must not silently redirect to a later mention. */
    public static function resolve(string $args, int $actor, int $bot, array $directory): int
    {
        if ($args === '') return $actor;
        // The bot's display name may be the full name, while chat addresses it by its first name.
        $directory[] = ['id'=>$bot, 'nickname'=>'Лира'];
        $first = UserMention::matches($args, $directory)[0] ?? null;
        if (!$first || $first['offset'] !== strpos($args, '@')) return 0;
        $id = (int)$first['user']['id'];
        return $id === $bot ? $actor : $id;
    }

    public static function dispatch(array $data): void
    {
        $config = ConfigManager::getInstance();
        $bot = (int)$config->getOption('ai_bot_user_id', 0);
        $actor = (int)($data['user_id'] ?? 0);
        $source = (int)($data['message_id'] ?? 0);
        if (!$bot || !$actor || !$source || !$config->getOption('ai_enabled', 0)) return;

        $db = Database::getInstance()->getConnection();
        $queue = new JobQueue();
        $queued = BotDispatch::shouldQueue();
        // Serialize admission per sender, including inline hosting. Never keep a lock across generation.
        $job = Transaction::run($db, static function () use ($db,$queue,$queued,$actor,$data,$bot) {
            $user = $db->execute_query('SELECT role,roles_json FROM users WHERE id=? FOR UPDATE',[$actor])->fetch_assoc();
            if (!$user) return null;
            if (!Snowball::available(UserRoles::has($user,'admin'))) return false;
            $recent = $db->execute_query("SELECT 1 FROM llm_jobs WHERE type='dynamic_command'
                AND created_at>NOW()-INTERVAL 60 SECOND AND payload->>'$.user_id'=?
                AND payload->>'$.snowball_target'>0 LIMIT 1",[$actor]);
            if ($recent->num_rows) return false;
            $args = BotCommandManager::stripPrefix($data['command'],$data['message'],'снежок');
            $data['snowball_target'] = self::resolve($args,$actor,$bot,(new UserManager())->mentionDirectory());
            $id = $queued ? $queue->enqueue('dynamic_command',$data,0) : $queue->reserveInline('dynamic_command',$data,0);
            return ['id'=>$id,'type'=>'dynamic_command','data'=>$data,'attempts'=>0];
        });
        if ($job === false) {
            (new ChatManager())->setBotReaction($source,$bot,'cool');
        } elseif ($job && !$queued) {
            $llm = new LLMManager();
            CommandReplyDelivery::processJob($llm,$queue,$job,$llm->isEnabled());
        }
    }

    /** Revalidate on retry and inside the transaction recording delivery. */
    public static function allowed(array $data, ?string $reply = null): bool
    {
        $lock = $reply !== null;
        $db = Database::getInstance()->getConnection();
        $row = $db->execute_query("SELECT u.role,u.roles_json FROM chat_messages m
            JOIN users u ON u.id=m.user_id JOIN bot_commands c ON c.id=?
            LEFT JOIN account_privacy p ON p.user_id=u.id
            WHERE m.id=? AND m.user_id=? AND m.is_deleted=0
            AND (p.state IS NULL OR p.state NOT IN ('withdrawn','deleted'))
            AND c.is_active=1 AND c.handler_type='snowball'".($lock?' FOR SHARE':''),
            [$data['command']['id'],$data['message_id'],$data['user_id']])->fetch_assoc();
        if (!$row || !Snowball::available(UserRoles::has($row,'admin'))) return false;
        $target = $data['snowball_target'];
        if (!$target) return true;
        if (!$db->execute_query("SELECT 1 FROM users u
            LEFT JOIN account_privacy p ON p.user_id=u.id
            WHERE u.id=? AND (p.state IS NULL OR p.state NOT IN ('withdrawn','deleted'))".($lock?' FOR SHARE':''),
            [$target])->num_rows) return false;
        // Address ownership can change while generation is in flight or a reply waits for retry.
        return !$lock || self::addresses($reply,$target,(new UserManager())->mentionDirectory());
    }

    private static function addresses(string $text, int $target, array $directory): bool
    {
        $mentions = UserMention::matches($text,$directory);
        return count($mentions) === 1 && (int)$mentions[0]['user']['id'] === $target;
    }

    public static function prepare(LLMManager $llm, array $data): array
    {
        $target = $data['snowball_target'];
        $directory = (new UserManager())->mentionDirectory();
        $user = array_column($directory,null,'id')[$target] ?? null;
        if ($target && !$user) throw new \RuntimeException('Snowball recipient unavailable');
        $address = $user ? '@'.UserMention::addressName($user,$directory) : '';
        $task = $target
            ? "Начни с обращения «{$address}, …». Не склоняй имя и не упоминай других. Одной короткой фразой от первого лица расскажи, как ты бросила снежок и попала прямо в адресата. Снежок долетел точно в цель, без промахов и рикошетов.\nЗимняя деталь: ".self::DETAILS[array_rand(self::DETAILS)]
            : 'Коротко скажи, что не видишь такого пони и снежок не бросала. Без имён и упоминаний.';
        $instruction = ($target ? ($data['command']['system_prompt'] ?? '') : '')."\n".$task;
        $deadline = RequestDeadline::now()+self::TIMEOUT;
        try {
            $live = RequestDeadline::within($deadline, fn() => UsageMeter::within('command_snowball',
                fn() => $llm->fastLiveTextBounded($instruction, self::TIMEOUT)));
        } catch (\Throwable $error) {
            error_log('Snowball fallback: '.get_class($error));
            $live = null;
        }
        $text = RequestDeadline::now() >= $deadline ? '' : trim(SnowballMarker::strip((string)$live));
        if (!$target) {
            if (str_contains($text,'@') || mb_stripos($text,'не вижу') === false) $text = 'Не вижу такого пони. Снежок пока оставлю у себя!';
        } else {
            if (!self::addresses($text,$target,$directory)) {
                $text = $address.', '.self::FALLBACKS[array_rand(self::FALLBACKS)];
            }
        }
        return ['text'=>$text,'quotes'=>[(int)$data['message_id']]];
    }
}
