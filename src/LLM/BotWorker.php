<?php

namespace LLM;

use Domain\EpisodeManager;

use Domain\BotCommandManager;
use Infra\ConfigManager;
use Infra\Database;
use Domain\EventManager;
use Domain\PollManager;


/**
 * Единый «голос» бота: реактив (очередь ответов) + проактив (спонтанные + анонсы по таймеру).
 * Один процесс, сериализация через GET_LOCK — никаких гонок cron↔веб.
 *
 * Реактивные ответы кладёт в очередь продюсер (api.php) с run_after (lifelike-задержка).
 * Проактив времязависимый — живёт таймером здесь, а НЕ в очереди.
 */
class BotWorker {
    private $config;
    private $db;
    private $queue;
    private $llm;
    private $commands;
    private $events;
    private $polls;
    /** MLP-357: когда последний раз запускался реапер зависших реактивных задач (раз в минуту). */
    private int $lastReapAt = 0;
    private bool $conversationInstalled = false;
    private bool $drawingEnabled = false;

    public function __construct() {
        $this->config   = ConfigManager::getInstance();
        $this->db       = Database::getInstance()->getConnection();
        $this->queue    = new JobQueue();
        $this->llm      = new LLMManager();
        $this->conversationInstalled=ConversationMemory::installed();
        $this->commands = new BotCommandManager();
        $this->events   = new EventManager();
        $this->polls    = new PollManager();
    }

    /** Голосовой тик под общим замком, затем подготовка рисунка вне него. */
    public function tick(): void {
        $this->drawingEnabled=false;
        $this->voiceTick();
        if ($this->drawingEnabled) DrawingJob::prepareOne($this->llm);
    }

    private function voiceTick(): void {
        // Синглтон ConfigManager живёт всё время процесса; в daemon-режиме без
        // сброса кеша тик не увидит правок ai_*-опций из дашборда (AR2-1).
        $this->config->flushCache();
        // Cleanup runs even when another process owns the publishing worker lock.
        if($this->conversationInstalled){try{(new \Domain\ConversationMemoryStore())->purge();}catch(\Throwable $e){error_log('Conversation cleanup deferred: '.get_class($e));}}

        $res = $this->db->query("SELECT GET_LOCK('bot_worker', 0) AS ok");
        $row = $res ? $res->fetch_assoc() : null;
        if (!$row || (int)$row['ok'] !== 1) {
            return; // другой тик уже идёт
        }
        try {
        try { $this->reapStale(); } catch (\Throwable $e) { error_log('BotWorker reaper error: ' . get_class($e)); } // MLP-357
        try { (new \Domain\PlaylistLifecycle())->tick(); } catch (\Throwable $e) { error_log('BotWorker playlist lifecycle error: ' . get_class($e)); }
        try { DrawingJob::deliver($this->llm); } catch (\Throwable $e) { error_log('BotWorker drawing delivery error: '.get_class($e)); }
        // reactive и proactive изолированы: сбой одного (напр. миграция ещё не прогнана) не роняет другой.
        try { $this->reactive(); }  catch (\Throwable $e) { error_log('BotWorker reactive error: ' . get_class($e)); }
        try { $this->proactive(); } catch (\Throwable $e) { error_log('BotWorker proactive error: ' . get_class($e)); }
        try { $this->pollParticipation(); } catch (\Throwable $e) { error_log('BotWorker poll error: ' . get_class($e)); }
        try { $this->autoDrawSchedule(); } catch (\Throwable $e) { error_log('BotWorker autodraw error: ' . get_class($e)); }
        try { $this->deliverReminders(); } catch (\Throwable $e) { error_log('BotWorker reminders error: ' . get_class($e)); }
        // MLP-251: страховка авто-закрытия опросов (основной путь — лениво при чтении).
        try { (new PollManager())->closeExpired(); } catch (\Throwable $e) { error_log('BotWorker closeExpired error: ' . get_class($e)); }
        try { $this->config->setOption('bot_worker_heartbeat', (string)time()); } catch (\Throwable $e) {}
        try { $this->queue->purgeOld(168); /* MLP-280: неделя журнала — окно метрик */ } catch (\Throwable $e) {}
        try { (new \Domain\MemoryVerificationStore())->purge(); } catch (\Throwable $e) {}
        try { (new \Domain\LlmUsage())->purgeExpired(); } catch (\Throwable $e) {}
        try { (new \Domain\StreamReactions())->purgeExpired(); } catch (\Throwable $e) {}
        // MLP-314: автопись памяти — ПОСЛЕ heartbeat: бюджет scribe (75с) отсчитывается
        // от свежей отметки живости, к концу шага возраст ≤ 75с+ε < 90с (workerStale) —
        // иначе reactive-часть тика съедала бы запас и диспетчер уходил в inline.
        try { $summaryBusy=$this->conversationMemoryStep(); } catch (\Throwable $e) { $summaryBusy=false;error_log('ConversationMemory: '.get_class($e)); }
        try { if(!$summaryBusy)$this->memoryScribeSchedule(); } catch (\Throwable $e) { MemoryScribe::logError('schedule', $e); }
        try { if(!$summaryBusy)$this->memoryScribeProcess(); } catch (\Throwable $e) { MemoryScribe::logError('process', $e); }
        try { $this->config->setOption('bot_worker_heartbeat', (string)time()); } catch (\Throwable $e) {}
        } finally { $this->db->query("SELECT RELEASE_LOCK('bot_worker')"); }
    }

    // Крутиться заданное время (для cron-режима: cron раз в минуту запускает воркер на ~55с).
    public function runFor(int $seconds, int $pollSeconds = 3): void {
        $start = time();
        do {
            $this->tick();
            if (time() - $start >= $seconds) break;
            sleep(max(1, $pollSeconds));
        } while (time() - $start < $seconds);
    }

    // ---------------- Реактив (очередь ответов) ----------------

    private function reactive(): void {
        $enabled = $this->llm->isEnabled();
        $this->drawingEnabled=$enabled;

        // Durable interaction intent survives queue enqueue/claim/process failures.
        CommandInteractionContinuation::reconcile(CommandInteractions::registry());

        // Индивидуальные задачи: приветствия и команды (переиспользуем существующие триггеры).
        foreach ($this->queue->claimDue(50) as $job) {
            $id = (int)$job['id'];
            if (($job['data']['whats_new_op'] ?? '') === 'announce' && CommandReplyDelivery::handles($job)) {
                CommandReplyDelivery::processJob($this->llm, $this->queue, $job, $enabled);
                continue;
            }
            if (!\Domain\Privacy::payloadAllowed($job['data'] ?? [])) { $this->queue->complete([$id]); continue; }
            if (!$enabled && in_array($job['data']['command']['handler_type'] ?? '',['image','image_chat'],true)) {
                $this->queue->pauseReply($id);
                continue;
            }
            if (in_array($job['data']['schedule_announcement'] ?? '', ['finished', 'playlist_finished'], true)) {
                ScheduleAnnouncement::processJob($this->llm, $this->queue, $job, $enabled);
                continue;
            }
            if (CommandReplyDelivery::handles($job)) {
                CommandReplyDelivery::processJob($this->llm, $this->queue, $job, $enabled);
                continue;
            }
            $playlistJob = $job['type'] === 'dynamic_command' && in_array($job['data']['command']['handler_type'] ?? '', ['playlist', 'command_interaction_reply'], true);
            if ($enabled || $playlistJob) {
                if ($job['type'] === 'greeting') {
                    $this->llm->processTrigger('greeting', $job['data'] ?? []);
                } elseif ($job['type'] === 'dynamic_command') {
                    if (in_array($job['data']['command']['handler_type'] ?? '',['image','image_chat'],true)) {
                        try { $deferred=DrawingJob::route($this->llm,$job); }
                        catch (DrawingBusy $busy) { $this->queue->waitDrawing($id); continue; }
                        if (!$deferred) $this->queue->complete([$id]);
                        continue;
                    }
                    if ($playlistJob) $this->config->setOption('bot_worker_heartbeat', (string)time());
                    try { $this->llm->processTrigger('dynamic_command', ($job['data'] ?? []) + ['_durable_confirmations' => true]); }
                    catch (DrawingBusy $busy) { $this->queue->release([$id], 3); continue; }
                    finally { if ($playlistJob) $this->config->setOption('bot_worker_heartbeat', (string)time()); }
                } elseif ($job['type'] === 'stream_command') {
                    // MLP-307: ответ Лиры на команду управления стримом
                    (new StreamCommand())->handle($job['data'] ?? []);
                } elseif ($job['type'] === 'cron_spontaneous') {
                    // MLP-279: проактив теперь журналируется через очередь (единый путь).
                    // MLP-321: если ждёт mention (в т.ч. несозревший lifelike) — молчим:
                    // спонтанка между вопросом и ответом выглядит двойным ответом (26843/26844).
                    // MLP-355: то же для ждущих команд, приветствий и стрим-команд (26.09, «/мятный»).
                    if (!$this->queue->hasPendingAny(JobQueue::ANSWER_TYPES)) {
                        $this->llm->processTrigger('cron_spontaneous', $job['data'] ?? []);
                    }
                }
            }
            $this->queue->complete([$id]);
        }

        // Упоминания — пачкой (дебаунс): одно осмысленное сообщение на всплеск упоминаний.
        $window = (int)$this->config->getOption('ai_debounce_window', 10);
        $burst = $this->queue->claimMentionBurst($window);
        if (!$burst) return;

        $ids = array_map(static fn($j) => (int)$j['id'], $burst);
        if (!$enabled) {
            $this->queue->complete($ids);
            return;
        }
        $mentions = array_map(static fn($j) => [
            'id'       => (int)$j['id'],
            'attempts' => (int)($j['attempts'] ?? 0), // кап переносов при rate-limit (MLP-320)
        ] + ($j['data'] ?? []), $burst);
        $this->handleMentions($mentions);
    }

    /** Максимум переносов mention при rate-limit — защита от вечного откладывания. */
    private const MENTION_DEFER_MAX = 3;

    private function handleMentions(array $mentions): void {
        $ids = array_map(static fn($m) => (int)$m['id'], $mentions);
        $directory = (new \Domain\UserManager())->mentionDirectory();
        $byId = array_column($directory, null, 'id');
        foreach ($mentions as &$mention) {
            $user = $byId[(int)($mention['user_id'] ?? 0)] ?? null;
            if ($user !== null) $mention['username'] = \Domain\UserMention::addressName($user, $directory);
        }
        unset($mention);

        $decision = ReplyPolicy::decide($mentions, [
            'spam_threshold'    => (int)$this->config->getOption('ai_spam_threshold', 4),
            'reply_min_gap'     => (int)$this->config->getOption('ai_reply_min_gap', 20),
            'now'               => time(),
            'last_bot_reply_ts' => $this->lastBotReplyTs(),
        ]);

        if ($decision['action'] !== 'reply') {
            // MLP-320: пауза rate-limit откладывает вопрос, а не съедает (боевой кейс
            // 22.08: прямой вопрос попал в паузу и остался без ответа навсегда).
            $retryIn = (int)($decision['retry_in'] ?? 0);
            if ($decision['reason'] === 'rate_limited' && $retryIn > 0) {
                $defer = $done = [];
                foreach ($mentions as $m) {
                    if ((int)($m['attempts'] ?? 0) < self::MENTION_DEFER_MAX) {
                        $defer[] = (int)$m['id'];
                    } else {
                        $done[] = (int)$m['id'];
                    }
                }
                if ($defer) $this->queue->release($defer, $retryIn + 1);
                if ($done)  $this->queue->complete($done);
                return;
            }
            $this->queue->complete($ids); // consumed без ответа
            return;
        }

        // MLP-260: длина контекста — из настроек (ai_context_messages, default 24).
        // Контекст всегда свежий: обрезка beforeId прятала собственные ответы бота
        // и порождала дубли (кейс ГТА 22.08); прицел на цитируемое сообщение теперь
        // даёт инструкция ПОСЛЕДНЕЙ РЕПЛИКОЙ, не system (уроки MLP-293/308).
        $this->llm->withMemoryVerification([
            'path'=>'worker', 'task'=>'mention', 'delivery_owner'=>'bot_worker', 'job_ids'=>$ids,
            'quoted_message_ids'=>empty($decision['quote_message_id'])?[]:[(int)$decision['quote_message_id']],
            'source_message_ids'=>array_column($mentions, 'message_id'),
            'actor_ids'=>array_values(array_unique(array_map(static fn($m)=>(int)($m['user_id']??0), $mentions))),
            'identity_available'=>!array_filter($mentions, static fn($m)=>empty($m['user_id']) || !isset($byId[(int)$m['user_id']])),
            'question'=>$decision['quote_text']??implode(' ', array_column($mentions, 'message')),
        ], function () use ($mentions, $decision) {
        $ctxLimit = max(4, min(100, (int)$this->config->getOption('ai_context_messages', 24)));
        $context = $this->llm->buildReplyContext($ctxLimit, null, null, true, null, $decision['quote_text'] ?? implode(' ', array_column($mentions, 'message')));
        $context = $this->llm->recallOrdinaryContext($context, $decision['quote_text'] ?? implode(' ', array_column($mentions, 'message')), array_map(static fn($m) => (int)($m['user_id'] ?? 0), $mentions));
        $context = $this->llm->conversationContext($context, array_map(static fn($m) => (int)($m['user_id'] ?? 0), $mentions));
        try {
        $context = $this->llm->withDrawingContext($context, $mentions);
        $instr = ReplyPolicy::instruction($decision);
        if ($instr !== '') {
            $context[] = ['role' => 'user', 'content' => $instr];
        }
        $raw = $this->llm->withAddressedMessages(array_column($mentions, 'message'),
            fn() => $this->llm->generateAddressedReply($context));

        $raw = $this->llm->observeMemoryReply($raw);

        // Бот может поставить реакцию вместо/вместе с текстом.
        // Реакцию вешаем на цитируемое (single) или новейшее сообщение из пачки.
        $reactTarget = $decision['quote_message_id'] ?? null;
        if (!$reactTarget) {
            $lastMention = end($mentions);
            $reactTarget = $lastMention['message_id'] ?? null;
        }
        $text = $this->llm->applyReplyReaction($raw, $context, (int)($reactTarget ?? 0));
        if (preg_match('/^[^a-zа-яё0-9]*silence[^a-zа-яё0-9]*$/iu', trim($text ?? ''))) $text = '';

        $sent = false;
        if ($text !== null && $text !== '') {
            $quoted = $decision['quote_message_id'] ? [(int)$decision['quote_message_id']] : [];
            $sent = $this->llm->publishConversationReply($text, $quoted);
        }
        $this->llm->finishConversationMemory((bool)$sent);
        } finally { $this->llm->finishConversationMemory(false); }
        });
        if ($this->llm->addressedReplyFailure() !== null) {
            $this->queue->failAddressedReply($ids, $this->llm->addressedReplyFailure());
        } else {
            $this->queue->complete($ids);
        }
    }

    private function lastBotReplyTs(): ?int {
        // MLP-283 (AR7-3): chat_messages — только через владельца ChatManager.
        $at = $this->llm->getChatManager()->getLastMessageTimeByUser((int)$this->llm->getBotUserId());
        return $at !== null ? (strtotime($at . ' UTC') ?: null) : null;
    }

    // ---------------- Проактив (спонтанные + анонсы) ----------------

    private function proactive(): void {
        if (!$this->llm->isEnabled()) return;

        $interval = (int)$this->config->getOption('ai_proactive_interval', 240);
        $last = (int)$this->config->getOption('bot_last_proactive', 0);
        if (time() - $last < $interval) {
            return; // ещё рано
        }
        $this->config->setOption('bot_last_proactive', (string)time());

        $announced = $this->runAnnouncements();
        if (!$announced) {
            // MLP-279: спонтанное — через очередь (журнал в llm_jobs; обработает
            // следующий тик — даже живее). Триггер сам решает молчать/писать.
            // MLP-321: не влезаем в идущий разговор — при ждущем mention спонтанку
            // даже не ставим (второй рубеж — при обработке job, mention мог прилететь позже).
            // MLP-355: ждущая команда, приветствие или стрим-команда — тоже повод промолчать.
            if (!$this->queue->hasPendingAny(JobQueue::ANSWER_TYPES) && !$this->queue->hasFailedAddressedReply()) {
                $this->queue->enqueue('cron_spontaneous', [], 0);
            }
        }
    }

    /**
     * Анонсы расписания (перенос из cron_llm.php). Возвращает true, если что-то анонсировали.
     * Генерация идёт через рабочий dynamic_command+schedule (чинит мёртвый 'schedule_command').
     */
    private function runAnnouncements(): bool {
        $announcedJson = $this->config->getOption('announced_events', '{}');
        $announced = json_decode($announcedJson, true) ?: [];

        $now = time();
        // AR3-1: recurrence-раскрытие — единая точка в EventManager.
        $expanded = EventManager::expandOccurrences($this->events->getAllRaw(), 7, $now);

        $scheduleCmd = $this->scheduleCommandRow();
        $sent = false;

        foreach ($expanded as $evt) {
            $start = $evt['real_start_time'];
            $end   = $start + ($evt['duration_minutes'] * 60);
            $runId = $evt['run_id'];
            $minsToStart  = ($start - $now) / 60;
            $minsSinceEnd = ($now - $end) / 60;

            if ($minsToStart > 0 && $minsToStart <= 60 && empty($announced[$runId]['60m'])) {
                $this->announce("Напиши анонс, что через час начнётся событие '{$evt['title']}'.", $scheduleCmd, $runId, '60m');
                $announced[$runId]['60m'] = true; $sent = true;
            }
            if ($minsToStart > 0 && $minsToStart <= 15 && empty($announced[$runId]['15m'])) {
                // Анти-копипаста (полевое наблюдение 22.08: GLM продублировала 60м-анонс
                // почти дословно): второй анонс обязан звучать иначе — первый есть в окне контекста.
                $this->announce("Напиши срочный анонс, что событие '{$evt['title']}' начнётся уже через 15 минут! "
                    . "Часовой анонс уже прозвучал и виден в чате — НЕ повторяй его формулировки: скажи заметно иначе, короче и с другим настроением.", $scheduleCmd, $runId, '15m');
                $announced[$runId]['15m'] = true; $sent = true;
            }
            if ($minsSinceEnd >= 0 && ($minsSinceEnd <= 10 || (!empty($evt['generate_new_playlist']) && $minsSinceEnd <= 10080)) && empty($announced[$runId]['finished'])) {
                // MLP-322: если следом (в пределах часа) идёт другое событие — это не конец
                // вечера, а стык частей (05.09: StarGate 19:00–23:00 → Феникс Райт в 00:00).
                $follow = ScheduleData::following($expanded, $runId, $now);
                $msg = $follow
                    ? "Событие '{$evt['title']}' подошло к концу, но вечер продолжается: дальше по расписанию — '{$follow['title']}' (данные ниже). Поблагодари за первую часть и позови на следующую."
                    : "Спасибо всем за просмотр! Вечерок подошёл к концу.";
                $episodeManager = new EpisodeManager();
                $outcome = $episodeManager->getOccurrenceOutcome($runId);
                $playlistPrepared = !empty($evt['generate_new_playlist'])
                    && $outcome && ($outcome['run_id'] ?? '') === $runId
                    && ($outcome['state'] ?? '') === 'completed'
                    && (int)($outcome['generated_snapshot_id'] ?? 0) > 0
                    && $episodeManager->getSnapshot((int)$outcome['generated_snapshot_id']) !== null;
                // Completed playlist transitions may become available after a temporary failure.
                if (!empty($evt['generate_new_playlist']) && !$playlistPrepared) continue;
                if ($minsSinceEnd > 10 && !$playlistPrepared) continue;
                if ($playlistPrepared) {
                    $msg .= " А вот и расписание на следующий раз! Напиши об этом в чат в своём стиле.";
                } else {
                    $msg .= " Напиши об этом в чат тепло и дружелюбно. Подготовка новой подборки для этого события не подтверждена; не утверждай, что она готова.";
                }
                $this->announce($msg, $scheduleCmd, $runId, ($playlistPrepared && !empty($outcome['view_accounted'])) ? 'playlist_finished' : 'finished');
                $announced[$runId]['finished'] = true; $sent = true;
            }
        }

        if (count($announced) > 50) {
            $announced = array_slice($announced, -50, null, true);
        }
        $this->config->setOption('announced_events', json_encode($announced));
        return $sent;
    }

    private function announce(string $message, array $scheduleCmd, ?string $runId = null, string $kind = 'upcoming'): void {
        // MLP-279: анонсы — через очередь (единый путь с реактивом, журнал в llm_jobs).
        // MLP-322: run_id анонсируемого события — хендлер schedule строит данные под него,
        // а не под «первое незакончившееся» (иначе анонс Феникса уезжал с данными StarGate).
        $this->queue->enqueueAnnouncement([
            'message'      => $message,
            'command'      => $scheduleCmd,
            'event_run_id' => $runId,
            'schedule_announcement' => $kind,
        ]);
    }

    // ---------------- Опросы (бот голосует) ----------------

    /** Бот голосует в одном ещё не отголосованном активном опросе за тик + пишет реплику (MLP-241). */
    private function pollParticipation(): void {
        if (!$this->llm->isEnabled()) return;
        $botId = $this->llm->getBotUserId();
        $now = time();
        foreach ($this->polls->listActive() as $row) {
            $created = strtotime(($row['created_at'] ?? '') . ' UTC');
            if ($created && $created > $now - 20) continue;        // не пялиться на свежие (<20с) — дать людям первыми
            $pollId = (int)$row['id'];
            if ($this->polls->hasVoted($pollId, $botId)) continue; // уже голосовал
            $poll = $this->polls->getPoll($pollId);
            if ($poll && $this->llm->voteOnPoll($poll)) return;    // один опрос за тик — не спамим
        }
    }

    private function scheduleCommandRow(): array {
        return $this->commands->getScheduleCommand()
            ?? ['handler_type' => 'schedule', 'system_prompt' => ''];
    }

    /**
     * Авто-/нарисуйчат (MLP-316): раз в ai_image_auto_interval секунд (0 = выкл)
     * Лира сама рисует сценку по мотивам беседы. Гейты: чат живой (последнее
     * сообщение не её), команда image_chat активна; дневной лимит художницы
     * действует внутри обработчика (в авто-режиме отказы тихие). Маркер времени —
     * ДО enqueue (образец proactive, анти-дубль между тиками).
     */
    private function autoDrawSchedule(): void {
        if (!(int)$this->config->getOption('ai_enabled', 0)) {
            return;
        }
        $interval = (int)$this->config->getOption('ai_image_auto_interval', 0);
        if ($interval <= 0) {
            return; // выключено (дефолт)
        }
        if (DrawingSchedule::automaticBlocked()) return;
        $interval = max(900, $interval); // рисование дорогое: не чаще раза в 15 минут
        $last = (int)$this->config->getOption('bot_last_autodraw', 0);
        if (time() - $last < $interval) {
            return;
        }
        // Чат живой? Пустой чат или последняя реплика — её собственная → не рисуем
        // (прецедент гейта проактива MLP-260: не разговаривать с пустотой).
        $lastAuthor = $this->llm->getChatManager()->getLastMessageAuthorId();
        if ($lastAuthor === null || $lastAuthor === $this->llm->getBotUserId()) {
            return;
        }
        $cmd = null;
        foreach ($this->commands->getActive() as $c) {
            if (($c['handler_type'] ?? '') === 'image_chat') { $cmd = $c; break; }
        }
        if ($cmd === null) {
            return; // команда выключена в дашборде — авто-режим уважает это
        }
        $this->config->setOption('bot_last_autodraw', (string)time()); // ДО enqueue
        $this->queue->enqueue('dynamic_command', [
            'message'  => '/нарисуйчат',
            'command'  => $cmd,
            // username в auto-режиме не используется (подписи и отказы безадресные)
            'auto'     => true,
        ], 0);
    }

    /**
     * Доставка созревших напоминаний (MLP-318): точность ±poll-интервал тика.
     * Живая фраза с fallback'ом — напоминание обязано дойти даже при лежащем LLM
     * (botSay работает без провайдеров); гейт только на ai_bot_user_id (кому постить).
     */
    private function deliverReminders(): void {
        if ((int)$this->config->getOption('ai_bot_user_id', 0) <= 0) {
            return;
        }
        foreach ((new \Domain\ReminderManager())->claimDue(5) as $r) {
            $this->llm->withPrivacyActor((int)$r['user_id'],function() use ($r) {
            $r['username'] = \Domain\UserMention::currentAddressName((int)$r['user_id'], (string)$r['username']);
            $fallback = "@{$r['username']}, напоминаю: {$r['text']} ⏰";
            if ($this->llm->isEnabled()) {
                $this->llm->withAddressedMessages([], fn() => $this->llm->botSayLive(
                    "Ты обещала @{$r['username']} напомнить, и время пришло — напомни СЕЙЧАС о: «{$r['text']}». "
                    . "Одна-две фразы в своём стиле, ОБЯЗАТЕЛЬНО обратись @{$r['username']} и передай суть напоминания. Не задавай вопросов.",
                    $fallback, [], '@' . $r['username']
                ));
            } else {
                $this->llm->botSay($fallback);
            }
            });
        }
    }

    // ---------------- Автопись памяти (MLP-314, фаза 2) ----------------

    /**
     * Планировщик memory_scribe (образец proactive, MLP-279): гейты, маркер, интервал.
     * Маркер last_run пишется ДО enqueue — защита от дублей между тиками.
     */
    private function memoryScribeSchedule(): void {
        $this->queue->failStale('memory_scribe', 1800); // реапер «вечного processing»

        if (!(int)$this->config->getOption('ai_enabled', 0)
            || !(int)$this->config->getOption('ai_memory_enabled', 1)
            || !(int)$this->config->getOption('ai_memory_auto', 0)) {
            return;
        }
        if ($this->queue->hasPending('memory_scribe')) {
            return; // job уже в работе/ожидании — дубли не плодим
        }

        // Маркера нет (миграция не сидировала?) — фиксируем текущий конец чата БЕЗ LLM:
        // бэкфилл истории исключён (Non-goal), первый содержательный прогон — следующий.
        $markerRaw = $this->config->getOption('bot_memory_last_id', null);
        if ($markerRaw === null) {
            $res = $this->db->query("SELECT COALESCE(MAX(id), 0) m FROM chat_messages");
            $this->config->setOption('bot_memory_last_id', (string)(int)($res->fetch_assoc()['m'] ?? 0));
            return;
        }

        // Интервал — ДО выборки (дешёвый гейт впереди дорогого: иначе LEFT JOIN на 200
        // строк гонялся бы каждый тик ~3с). Обычный — ai_memory_interval (кламп ≥300);
        // режим догона (прошлый батч был полным, флаг ставит сам job) — не чаще 600с.
        $interval = max(300, (int)$this->config->getOption('ai_memory_interval', 21600));
        if ((int)$this->config->getOption('bot_memory_backlog', 0) === 1) {
            $interval = min($interval, 600);
        }
        $lastRun = (int)$this->config->getOption('bot_memory_last_run', 0);
        if (time() - $lastRun < $interval) {
            return;
        }

        $rows = $this->llm->getChatManager()->getLiveMessagesSince((int)$markerRaw, MemoryScribe::BATCH_MSGS);
        if (!$rows) {
            return; // новых сообщений нет — ни job, ни LLM (AC-6, «тихая неделя»)
        }
        // Только сообщения бота (спонтанные/анонсы двигают MAX(id) чата) — сдвигаем
        // маркер без job: холостых LLM-вызовов нет, маркер не застревает.
        $botId = $this->llm->getBotUserId();
        $humans = array_filter($rows, static fn($r) => (int)($r['user_id'] ?? 0) !== $botId || $botId <= 0);
        if (!$humans) {
            $maxId = max(array_map(static fn($r) => (int)$r['id'], $rows));
            $this->config->setOption('bot_memory_last_id', (string)$maxId);
            return;
        }

        $this->config->setOption('bot_memory_last_run', (string)time()); // ДО enqueue (анти-дубль)
        $this->queue->enqueue('memory_scribe', [], 0);
    }

    /**
     * Обработка memory_scribe: отдельный claim ПОСЛЕ реактивных шагов и только при
     * пустом реактивном бэклоге (pending без run_after — mention с lifelike-задержкой
     * тоже «ждущий»). Выключатели гасят и уже поставленные job'ы (rollback-рычаг, AC-8).
     */
    private function memoryScribeProcess(): void {
        $enabled = (int)$this->config->getOption('ai_enabled', 0)
            && (int)$this->config->getOption('ai_memory_enabled', 1)
            && (int)$this->config->getOption('ai_memory_auto', 0);

        if (!$enabled) {
            // Консьюм без работы (образец reactive при ai_enabled=0): pending-job
            // после выключения не должен ни звать LLM, ни висеть вечно.
            foreach ($this->queue->claimScribe(1) as $job) {
                $this->queue->complete([(int)$job['id']]);
            }
            return;
        }
        if ($this->queue->hasReactiveDue()) {
            return; // живые ответы важнее — scribe подождёт следующего тика
        }
        foreach ($this->queue->claimScribe(1) as $job) {
            $id = (int)$job['id'];
            try {
                (new MemoryScribe($this->llm))->runScribe($job['data'] ?? []);
                $this->queue->complete([$id]);
            } catch (MemoryScribeFailure $e) {
                MemoryScribe::logError('extraction', $e);
                $this->queue->failMemoryScribe($id, $e);
            } catch (\Throwable $e) {
                MemoryScribe::logError('process', $e);
                $this->queue->fail([$id]); // маркер не сдвинут — батч повторится
            }
        }
    }

    /**
     * Реапер зависших реактивных задач (MLP-357): processing дольше 10 минут — мёртв (живая реакция,
     * даже рисунок с режиссёром и повторами, укладывается в минуты). Закрываем как failed — отвечать
     * на реплику десятиминутной давности уже поздно. Не чаще раза в минуту: тик идёт каждые ~3 с.
     */
    private function reapStale(): void {
        if (time() - $this->lastReapAt < 60) {
            return;
        }
        $this->lastReapAt = time();
        $this->queue->recoverStaleAnnouncements(600);
        $this->queue->recoverStaleCommandReplies(600);
        DrawingJob::recover();
        $n = $this->queue->failStaleAny(JobQueue::REACTIVE_TYPES, 600);
        if ($n > 0) {
            error_log("BotWorker: реапер закрыл зависших задач: {$n}");
        }
    }
    /** Runs under bot_worker; at most one new background generation per tick. */
    private function conversationMemoryStep(): bool {
        if(!ConversationMemory::installed())return false;
        if(!ConversationMemory::enabled('ai_evening_summary_enabled'))return false;
        if ($this->queue->hasConversationReactiveBacklog()) return false;
        ConversationMemory::schedule($this->llm);
        $jobs = $this->queue->claimConversationSummary();
        foreach ($jobs as $job) {
            $this->config->setOption('bot_worker_heartbeat', (string)time());
            try { ConversationMemory::process($this->llm, $job['data'] ?? []); $this->queue->complete([(int)$job['id']]); }
            catch (\Throwable $e) { $this->queue->fail([(int)$job['id']]); error_log('Conversation summary failed: ' . get_class($e)); }
            finally { $this->config->setOption('bot_worker_heartbeat', (string)time()); }
        }
        return (bool)$jobs;
    }

}
