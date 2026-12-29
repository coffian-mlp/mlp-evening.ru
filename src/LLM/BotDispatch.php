<?php

namespace LLM;

use Infra\ConfigManager;


/**
 * Продюсер реактивных триггеров бота. Решает: положить в очередь (воркер ответит)
 * или обработать inline в текущем процессе (прежнее поведение, фоллбек для слабого хостинга).
 *
 * Уровни (ai_worker_mode): daemon/cron/auto → очередь; inline или отсутствие живого
 * воркера в auto → inline. Мастер-флаг ai_use_queue=0 → всегда inline (как раньше).
 */
class BotDispatch {

    /** Диспетчеризация триггера: очередь или inline (с lifelike-задержкой). */
    public static function dispatch(string $type, array $payload): void {
        if (!\Domain\Privacy::payloadAllowed($payload)) return;
        if ($type === 'dynamic_command' && ($payload['command']['handler_type'] ?? '') === 'snowball') {
            SnowballCommand::dispatch($payload);
            return;
        }
        if ($type === 'dynamic_command' && ($payload['command']['handler_type'] ?? '') === 'whats_new') {
            WhatsNewCommand::enqueue($payload);
            return;
        }
        if ($type==='dynamic_command' && in_array($payload['command']['handler_type'] ?? '',['image','image_chat'],true) && !empty($payload['message_id'])) {
            $source=(new \Domain\ChatManager())->getMessageById((int)$payload['message_id']);
            if (!$source || (int)$source['user_id']!==(int)($payload['user_id'] ?? 0) || !empty($source['is_deleted'])) return;
            $payload['drawing_source_version']=\Domain\ChatManager::interactionSourceVersion($source);
        }
        if ($type === 'dynamic_command' && in_array($payload['command']['handler_type'] ?? '', ['playlist', 'command_interaction_reply'], true)) {
            // Interactive commands remain recoverable even with AI disabled or a stale worker.
            (new JobQueue())->enqueue($type, $payload, 0);
            return;
        }

        // ГЕЙТ: на обычное сообщение бот реагирует, ТОЛЬКО если к нему обратились
        // (@упоминание, алиас, цитата). Иначе — молчим (не ставим задачу, не отвечаем).
        // Команды и приветствия проходят всегда.
        if ($type === 'mention') {
            $probe = new LLMManager();
            if (!$probe->messageAddressesBot($payload['message'] ?? '', $payload['quoted_msg_ids'] ?? [])) {
                return;
            }
        }

        // Троттл приветствий (MLP-254): если этому пользователю уже здоровались
        // в пределах ai_greeting_cooldown (сек, 0 = выкл) — молчим ДО очереди и
        // до LLM: ни задачи, ни запроса токенов. Вход-выход-вход — не повод для
        // шестнадцати «добро пожаловать» подряд.
        if ($type === 'greeting') {
            $cooldown = (int)ConfigManager::getInstance()->getOption('ai_greeting_cooldown', 600);
            $username = (string)($payload['username'] ?? '');
            if ($cooldown > 0 && $username !== ''
                && (new JobQueue())->hasRecentByUsername('greeting', $username, $cooldown)) {
                return;
            }
            if (ConversationMemory::enabled('ai_return_memory_enabled') && (int)($payload['user_id'] ?? 0) > 0
                && !(new \Domain\ConversationMemoryStore())->reserveReturnGreeting((int)$payload['user_id'])) return;
        }

        // MLP-326: дедуп одинаковых команд — та же команда (с теми же аргументами) уже в очереди
        // или отвечена в пределах окна → payload помечается dedup_of, и вместо повторной генерации
        // уйдёт короткая реплика «смотри выше» (LLMManager). Персональные команды не дедупятся.
        $delay = self::delayFor($type);
        if ($type === 'dynamic_command') {
            $window = (int)ConfigManager::getInstance()->getOption('ai_command_dedup_window', 60);
            $key = CommandDedup::key($payload['command'] ?? [], (string)($payload['message'] ?? ''));
            if (($payload['command']['handler_type'] ?? '') === 'image' && !empty($payload['quoted_msg_ids'])) $key = null;
            if ($window > 0 && $key !== null) {
                $original = CommandDedup::findOriginal((new JobQueue())->recentDynamicCommands($window), $key);
                // MLP-344: для рисовальных команд «отвечена» значит «картинка опубликована» — отказ фильтра
                // безопасности оставляет задачу done без результата (04:13 20.09: двоим сказали «уже рисуется»).
                if ($original !== null && $original['status'] === 'done'
                    && in_array((string)($payload['command']['handler_type'] ?? ''), ['image', 'image_chat'], true)) {
                    $botId = (int)ConfigManager::getInstance()->getOption('ai_bot_user_id', 0);
                    $since = gmdate('Y-m-d H:i:s', time() - (int)$original['age'] - 5);
                    $chat=new \Domain\ChatManager();
                    $image=isset($original['image_message_id']) ? $chat->getMessageById((int)$original['image_message_id']) : null;
                    $exists=isset($original['image_message_id'])
                        ? ($image && empty($image['deleted']) && empty($image['is_deleted']) && (int)$image['user_id']===$botId && str_contains($image['raw_message'],'/upload/lyra/'))
                        : $chat->botPostedImageSince($since,$botId);
                    if (!$exists) {
                        $original = null;
                    }
                }
                if ($original !== null) {
                    $payload['dedup_of'] = $original;
                    $delay = min($delay, CommandDedup::NOTICE_DELAY);
                }
            }
        }
        if (self::shouldQueue()) {
            (new JobQueue())->enqueue($type, $payload, $delay);
            return;
        }
        $reply = ['type' => $type, 'data' => $payload];
        if (CommandReplyDelivery::handles($reply)) {
            self::inlineReply($payload, $delay);
            return;
        }
        if ($type === 'dynamic_command' && empty($payload['dedup_of'])
            && in_array($payload['command']['handler_type'] ?? '', ['image', 'image_chat'], true)) {
            self::inlineDrawing($payload, $delay);
            return;
        }
        // Inline-фоллбек: прежнее поведение — «раздумье» + синхронная обработка.
        // Приветствие журналируем в llm_jobs (done) ДО обработки — троттл видит
        // его сразу, даже пока Лира «думает» (гонка вход-выход-вход закрыта).
        if ($type === 'greeting') {
            (new JobQueue())->logDone($type, $payload);
        }
        // MLP-326: inline-режим — команду тоже журналируем (done) ДО обработки, чтобы дедуп её видел.
        if ($type === 'dynamic_command' && empty($payload['dedup_of'])) {
            (new JobQueue())->logDone($type, $payload);
        }
        if (function_exists('set_time_limit')) { @set_time_limit(0); }
        @ignore_user_abort(true);
        $mentionJob = $type === 'mention' ? (new JobQueue())->reserveInline($type, $payload, $delay) : null;
        sleep($delay);
        if ($type === 'stream_command') {
            // MLP-307: обрабатывается собственным классом, не LLMManager::processTrigger.
            (new StreamCommand())->handle($payload);
            return;
        }
        $llm = new LLMManager();
        $llm->processTrigger($type, $payload);
        if ($mentionJob !== null) {
            $queue = new JobQueue();
            if ($llm->addressedReplyFailure() !== null) $queue->failAddressedReply([$mentionJob], $llm->addressedReplyFailure());
            else $queue->complete([$mentionJob]);
        }
    }

    private static function inlineDrawing(array $payload, int $delay, ?callable $execute = null, ?LLMManager $llm = null): void {
        $queue = new JobQueue();
        $id = $queue->reserveInline('dynamic_command', $payload, $delay);
        self::runInlineDrawing($id, $payload, $delay, $execute, $llm);
    }

    /** Execute an already reserved drawing; also used after the chat-wish collection window. */
    public static function runInlineDrawing(int $id, array $payload, int $delay, ?callable $execute = null, ?LLMManager $llm = null): void {
        $queue = new JobQueue();
        if (function_exists('set_time_limit')) @set_time_limit(0);
        @ignore_user_abort(true);
        sleep($delay);
        $until = time() + 180;
        $managed = false;
        try {
            if ($execute === null) {
                $llm ??= new LLMManager();
                $execute = function() use ($llm,$queue,$id,$payload,&$managed,$until): void {
                    $db=\Infra\Database::getInstance()->getConnection();
                    if (!(int)$db->query("SELECT GET_LOCK('bot_worker',0) AS n")->fetch_assoc()['n']) throw new DrawingBusy('Drawing admission worker busy');
                    $after=[];
                    try { $managed=DrawingJob::route($llm,$queue->drawingRow($id),true,$after); }
                    finally { $db->query("SELECT RELEASE_LOCK('bot_worker')"); }
                    foreach ($after as $continue) $continue();
                    if (!$managed) return;
                    do {
                        DrawingJob::prepareOne($llm,$id);
                        $job=$queue->drawingRow($id);
                        if (!$job || ($job['data']['drawing_v1']['phase'] ?? '')!=='prepare') break;
                        sleep(1);
                    } while (time()<$until);
                    if (($job['data']['drawing_v1']['phase'] ?? '')==='prepare') {
                        $queue->changeDrawing($id,static function(array $row): ?array {
                            if (($row['data']['drawing_v1']['phase'] ?? '')!=='prepare' || !empty($row['data']['drawing_v1']['lease_token'])) return null;
                            $row['data']['drawing_v1']['phase']='terminal'; $row['data']['drawing_v1']['terminal_code']='admission_timeout';
                            return ['data'=>$row['data'],'status'=>'failed'];
                        });
                        return;
                    }
                    DrawingJob::inlineDeliver($llm,$id);
                };
            }
            do {
                try {
                    $execute();
                    if (!$managed) $queue->complete([$id]);
                    return;
                } catch (DrawingBusy $busy) {
                    sleep(1);
                }
            } while (time() < $until);
        } catch (\Throwable $error) {
            // Only lock contention is known to precede every external side effect.
            if (!$managed) $queue->fail([$id]);
            throw $error;
        }
        // Inline mode cannot rely on an external queue consumer after admission times out.
        $queue->fail([$id]);
        $llm ??= new LLMManager();
        $username = \Domain\UserMention::currentAddressName((int)($payload['user_id'] ?? 0), (string)($payload['username'] ?? 'Гость'));
        $llm->withAddressedMessages([(string)($payload['message'] ?? '')], fn() => $llm->botSayLive(
            "@{$username} попросил рисунок, но ты уже три минуты занята другим рисунком. Этот запрос не начинался и не стоит в очереди. "
                . "Коротко объясни @{$username}, что сейчас занята, и попроси повторить команду чуть позже. Не обещай автоматического выполнения.",
            "@{$username}, сейчас занята другим рисунком. Повтори команду чуть позже — этот ещё не начинала.",
            [], "@{$username}"
        ));
    }

    /** Read-only commands share the queue receipt contract even on synchronous hosting. */
    private static function inlineReply(array $payload, int $delay, ?LLMManager $llm = null): void {
        $queue = new JobQueue();
        $id = $queue->reserveInline('dynamic_command', $payload, $delay);
        if (function_exists('set_time_limit')) @set_time_limit(0);
        @ignore_user_abort(true);
        sleep($delay);
        $llm ??= new LLMManager();
        CommandReplyDelivery::processJob($llm, $queue,
            ['id' => $id, 'type' => 'dynamic_command', 'data' => $payload, 'attempts' => 0], $llm->isEnabled());
    }

    /** Задержка по типу: команды стрима (MLP-307) отвечаются немедленно, остальным — lifelike. */
    public static function delayFor(string $type): int {
        return $type === 'stream_command' ? 0 : self::delaySeconds();
    }

    /** Идёт ли ответ через очередь (иначе inline). */
    public static function shouldQueue(): bool {
        $c = ConfigManager::getInstance();
        if (!$c->getOption('ai_use_queue', 0)) {
            return false; // мастер-флаг выключен → строго прежнее поведение
        }
        $mode = $c->getOption('ai_worker_mode', 'auto');
        if ($mode === 'inline') {
            return false;
        }
        if ($mode === 'auto' && self::workerStale($c)) {
            return false; // нет живого воркера → деградация в inline
        }
        return true; // daemon / cron / auto+живой воркер
    }

    /** lifelike-задержка «на подумать», сек (диапазон из настроек). */
    public static function delaySeconds(): int {
        $c = ConfigManager::getInstance();
        $min = (int)$c->getOption('ai_delay_min', 4);
        $max = (int)$c->getOption('ai_delay_max', 42);
        return ($max > $min) ? rand($min, $max) : max(0, $min);
    }

    private static function workerStale(ConfigManager $c): bool {
        $hb = (int)$c->getOption('bot_worker_heartbeat', 0);
        return (time() - $hb) > 90; // >90с без тика = воркера нет
    }
}
