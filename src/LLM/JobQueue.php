<?php

namespace LLM;

use Infra\Database;


/**
 * Очередь задач бота (таблица llm_jobs). Тонкая обёртка над mysqli.
 *
 * Атомарность «одного голоса» обеспечивается на уровне воркера (GET_LOCK на тик),
 * поэтому claimDue() читает и помечает задачи без claim-токена.
 */
class JobQueue {
    private $db;

    public function __construct() {
        $this->db = Database::getInstance()->getConnection();
    }

    /** Scalar subquery for ChatManager::drawingReplyFacts, bound to one actor.
     * Before admission, distinguish draft creation from a request to generate. */
    public static function drawingPhaseSql(): string {
        return "SELECT CASE WHEN status='pending' THEN 'queued' ELSE COALESCE(payload->>'$.drawing_v1.phase','queued') END
             FROM llm_jobs FORCE INDEX (idx_due) WHERE status IN ('pending','processing') AND type='dynamic_command'
               AND payload->>'$.user_id'=? AND payload->>'$.command.handler_type' IN ('image','image_chat')
               AND COALESCE(payload->>'$.auto','false') NOT IN ('true','1')
               AND COALESCE(payload->>'$.drawing_v1.phase','')<>'terminal'
               AND (payload->>'$.drawing_v1.phase' IS NOT NULL OR payload->'$.drawing_request' IS NOT NULL
                    OR (COALESCE(payload->>'$.drawing_reply','false') NOT IN ('true','1')
                        AND COALESCE(JSON_LENGTH(payload,'$.quoted_msg_ids'),0)=0
                        AND payload->>'$.message' REGEXP '^[^[:space:]]+[[:space:]]+[^[:space:]]'
                        AND payload->>'$.message' NOT REGEXP '^[^[:space:]]+[[:space:]]+черновик([[:space:]]|$)'))
             ORDER BY status='processing' DESC, id DESC LIMIT 1";
    }

    /**
     * Поставить задачу с отложенным запуском (lifelike-задержка).
     * @return int id задачи
     */
    public function enqueue(string $type, array $payload, int $delaySeconds): int {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $stmt = $this->db->prepare(
            "INSERT INTO llm_jobs (type, payload, run_after, status, created_at)
             VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), 'pending', NOW())"
        );
        $stmt->bind_param('ssi', $type, $json, $delaySeconds);
        $stmt->execute();
        return (int)$this->db->insert_id;
    }

    /** Caller holds bot_worker lock; recover enqueue/marker interruption without another job. */
    public function enqueueAnnouncement(array $payload): int {
        $run = (string)$payload['event_run_id'];
        $kind = (string)$payload['schedule_announcement'];
        $stmt = $this->db->prepare(
            "SELECT id FROM llm_jobs WHERE type='dynamic_command'
             AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.event_run_id'))=?
             AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.schedule_announcement'))=? LIMIT 1"
        );
        $stmt->bind_param('ss', $run, $kind);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        return $existing ? (int)$existing['id'] : $this->enqueue('dynamic_command', $payload, 0);
    }

    /**
     * Типы, которые claimDue забирает поштучно (MLP-314: единый источник истины).
     * mention сюда НЕ входит — он клеймится дебаунс-пачкой claimMentionBurst().
     * Новый клеймящийся тип добавляется сюда и автоматически учитывается
     * гейтом hasReactiveDue() (см. REACTIVE_TYPES).
     */
    public const CLAIM_TYPES = ['greeting', 'dynamic_command', 'cron_spontaneous', 'stream_command'];

    /**
     * «Реактивный бэклог» для гейта фоновой автописи (MLP-314): CLAIM_TYPES + mention.
     * Позитивный список намеренно: негативный (type <> 'memory_scribe') блокировался бы
     * навсегда осиротевшим pending неклеймящегося типа (прецедент — machine_spirit
     * после MLP-307; purgeOld чистит только done/failed).
     */
    public const REACTIVE_TYPES = ['mention', 'greeting', 'dynamic_command', 'cron_spontaneous', 'stream_command'];
    /**
     * На что Лира вот-вот ответит (MLP-355): пока такая задача ждёт, спонтанная реплика молчит —
     * иначе двойной ответ (26.09: спонтанка ответила на «/мятный» за 11 с до ответа самой команды).
     */
    public const ANSWER_TYPES = ['mention', 'dynamic_command', 'greeting', 'stream_command'];

    /**
     * Забрать созревшие ИНДИВИДУАЛЬНЫЕ задачи (greeting, dynamic_command) и пометить processing.
     * Упоминания обрабатываются пачкой отдельно — см. claimMentionBurst().
     * Вызывать под воркер-локом.
     * @return array<int,array> задачи с декодированным payload в ключе 'data'
     */
    public function claimDue(int $limit = 50): array {
        $limit = max(1, (int)$limit);
        $typesIn = "'" . implode("','", self::CLAIM_TYPES) . "'";
        $stmt = $this->db->prepare(
            // MLP-311: команды и события стрима — вперёд очереди. Их ответ привязан
            // к тому, что зрители видят прямо сейчас, и устаревает за секунды,
            // в отличие от приветствий и спонтанных реплик.
            "SELECT * FROM llm_jobs
             WHERE status='pending' AND run_after <= NOW() AND type IN ($typesIn)
             ORDER BY (type = 'stream_command') DESC, id ASC LIMIT ?"
        );
        $stmt->bind_param('i', $limit);
        $stmt->execute();
        return $this->collectAndMark($stmt->get_result());
    }

    /**
     * Дебаунс упоминаний: когда созрело самое раннее упоминание, забираем ВСЕ упоминания,
     * созданные в пределах $windowSeconds от него (даже если их run_after ещё не наступил),
     * чтобы ответить на пачку одним сообщением. Вызывать под воркер-локом.
     */
    public function claimMentionBurst(int $windowSeconds = 10): array {
        $w = max(0, (int)$windowSeconds);
        $res = $this->db->query(
            "SELECT created_at FROM llm_jobs
             WHERE status='pending' AND type='mention' AND run_after <= NOW()
             ORDER BY id ASC LIMIT 1"
        );
        if (!$res || $res->num_rows === 0) {
            return [];
        }
        $oldest = $res->fetch_assoc()['created_at'];

        $stmt = $this->db->prepare(
            "SELECT * FROM llm_jobs
             WHERE status='pending' AND type='mention'
               AND created_at BETWEEN ? AND DATE_ADD(?, INTERVAL ? SECOND)
             ORDER BY id ASC"
        );
        $stmt->bind_param('ssi', $oldest, $oldest, $w);
        $stmt->execute();
        return $this->collectAndMark($stmt->get_result());
    }

    private function collectAndMark($res): array {
        $jobs = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $id = (int)$row['id'];
                $stmt = $this->db->prepare("UPDATE llm_jobs SET status='processing', claimed_at=NOW() WHERE id=? AND status='pending'");
                $stmt->bind_param('i', $id); $stmt->execute();
                if ($stmt->affected_rows !== 1) continue;
                $row['data'] = json_decode($row['payload'] ?? '{}', true) ?: [];
                $jobs[] = $row;
            }
        }
        return $jobs;
    }

    /** Reserve synchronous work before its lifelike delay; workers cannot claim it. */
    public function reserveInline(string $type, array $payload, int $delay): int {
        return \Infra\Transaction::run($this->db, function () use ($type, $payload, $delay): int {
            $id = $this->enqueue($type, $payload, $delay);
            $this->db->query("UPDATE llm_jobs SET status='processing',claimed_at=NOW() WHERE id=" . $id);
            return $id;
        });
    }

    public function releaseProcessing(int $id, int $delay): void {
        $stmt = $this->db->prepare("UPDATE llm_jobs SET status='pending',run_after=DATE_ADD(NOW(),INTERVAL ? SECOND),attempts=attempts+1 WHERE id=? AND status='processing'");
        $stmt->bind_param('ii', $delay, $id); $stmt->execute();
    }

    /**
     * Была ли недавняя задача типа $type для пользователя $username (MLP-254).
     * Смотрит payload.username по всем статусам (pending считается: поздороваться
     * уже решили). Для троттла приветствий — LLM-запрос не должен даже создаваться.
     */
    public function hasRecentByUsername(string $type, string $username, int $seconds): bool {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM llm_jobs
             WHERE type = ? AND created_at > DATE_SUB(NOW(), INTERVAL ? SECOND)
               AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.username')) = ?
             LIMIT 1"
        );
        $stmt->bind_param('sis', $type, $seconds, $username);
        $stmt->execute();
        return $stmt->get_result()->num_rows > 0;
    }

    /**
     * Была ли недавняя задача типа $type для пользователя с payload.user_id (MLP-294).
     * Как hasRecentByUsername, но по id: greeting несёт логин, mention — ник,
     * сверять их между собой по имени нельзя.
     */
    public function hasRecentByUserId(string $type, int $userId, int $seconds): bool {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM llm_jobs
             WHERE type = ? AND created_at > DATE_SUB(NOW(), INTERVAL ? SECOND)
               AND JSON_EXTRACT(payload, '$.user_id') = ?
             LIMIT 1"
        );
        $stmt->bind_param('sii', $type, $seconds, $userId);
        $stmt->execute();
        return $stmt->get_result()->num_rows > 0;
    }

    /**
     * Журнальная запись задачи, обработанной inline (MLP-254): статус сразу done.
     * Даёт троттлу единое состояние независимо от пути (очередь/inline)
     * и приближает «единый путь через llm_jobs» (TODO: проактив).
     */
    public function logDone(string $type, array $payload): void {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $stmt = $this->db->prepare(
            "INSERT INTO llm_jobs (type, payload, run_after, status, created_at, claimed_at)
             VALUES (?, ?, NOW(), 'done', NOW(), NOW())"
        );
        $stmt->bind_param('ss', $type, $json);
        $stmt->execute();
    }

    /** Есть ли созревшие задачи (для heartbeat/inline-решений). */
    public function hasDue(): bool {
        $res = $this->db->query("SELECT 1 FROM llm_jobs WHERE status='pending' AND run_after <= NOW() LIMIT 1");
        return $res && $res->num_rows > 0;
    }

    /** Persist prepared reply before publication; caller holds the worker lock. */
    public function savePayload(int $id, array $payload): array {
        return \Infra\Transaction::run($this->db, function () use ($id, $payload): array {
            $stmt = $this->db->prepare('SELECT payload FROM llm_jobs WHERE id=? FOR UPDATE');
            $stmt->bind_param('i', $id); $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            if (!$row) throw new \RuntimeException('Missing reply job');
            $stored = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
            // A stale generator cannot replace committed delivery facts or the first prepared reply.
            foreach (['prepared_reply', 'reply_message_id'] as $key) {
                if (isset($stored[$key])) $payload[$key] = $stored[$key];
            }
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $stmt = $this->db->prepare('UPDATE llm_jobs SET payload=? WHERE id=?');
            $stmt->bind_param('si', $json, $id); $stmt->execute();
            return $payload;
        });
    }

    /** Administrative pause does not consume the delivery retry budget. */
    public function pauseReply(int $id): void {
        $stmt = $this->db->prepare("UPDATE llm_jobs SET status='pending',run_after=DATE_ADD(NOW(),INTERVAL 60 SECOND) WHERE id=?");
        $stmt->bind_param('i', $id); $stmt->execute();
    }

    public function recoverStaleCommandReplies(int $seconds = 600): void {
        $stmt = $this->db->prepare("UPDATE llm_jobs SET status='pending',run_after=DATE_ADD(NOW(),INTERVAL 60 SECOND),attempts=attempts+1
            WHERE status='processing' AND type='dynamic_command' AND claimed_at<DATE_SUB(NOW(),INTERVAL ? SECOND)
            AND (JSON_UNQUOTE(JSON_EXTRACT(payload,'$.command.handler_type')) IN ('text','schedule','command_reply_delivery','whats_new','snowball'))");
        $stmt->bind_param('i', $seconds); $stmt->execute();
    }

    public function complete(array $ids): void {
        $this->markStatus($ids, 'done');
    }

    public function fail(array $ids): void {
        if (!$ids) return;
        $list = implode(',', array_map('intval', $ids));
        $this->db->query("UPDATE llm_jobs SET status='failed', attempts=attempts+1 WHERE id IN ($list)");
    }

    public function failMemoryScribe(int $id, MemoryScribeFailure $failure): void {
        // Планировщик ставит задание с пустым JSON-массивом. Для именованного поля нужен объект.
        $reasons = json_encode($failure->reasons, JSON_THROW_ON_ERROR);
        $stmt = $this->db->prepare("UPDATE llm_jobs SET status='failed', attempts=attempts+1,
            payload=JSON_SET(IF(JSON_TYPE(payload)='OBJECT',payload,JSON_OBJECT()),'$.scribe_failure',CAST(? AS JSON))
            WHERE id=? AND type='memory_scribe' AND status='processing'");
        $stmt->bind_param('si', $reasons, $id);
        $stmt->execute();
    }

    private function markStatus(array $ids, string $status): void {
        if (!$ids) return;
        $list = implode(',', array_map('intval', $ids));
        $safe = $this->db->real_escape_string($status);
        $this->db->query("UPDATE llm_jobs SET status='$safe' WHERE id IN ($list)");
    }

    /**
     * Метрики за период (MLP-280): счётчики по типам/статусам и по дням.
     * llm_jobs хранится 7 дней (purgeOld в воркере) — окно метрик такое же.
     */
    public function stats(int $hours = 168): array {
        // MLP-289 (AR7-L5): интервалы — через bind, единый prepared-стиль класса.
        $h = max(1, min(720, $hours));
        $byType = [];
        $stmt = $this->db->prepare(
            "SELECT type, status, COUNT(*) c FROM llm_jobs
             WHERE created_at > DATE_SUB(NOW(), INTERVAL ? HOUR)
             GROUP BY type, status"
        );
        $stmt->bind_param('i', $h);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($res && $row = $res->fetch_assoc()) {
            $byType[$row['type']][$row['status']] = (int)$row['c'];
        }
        $byDay = [];
        $stmt = $this->db->prepare(
            "SELECT DATE(created_at) d, COUNT(*) c FROM llm_jobs
             WHERE created_at > DATE_SUB(NOW(), INTERVAL ? HOUR)
             GROUP BY DATE(created_at) ORDER BY d"
        );
        $stmt->bind_param('i', $h);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($res && $row = $res->fetch_assoc()) {
            $byDay[$row['d']] = (int)$row['c'];
        }
        return ['by_type' => $byType, 'by_day' => $byDay];
    }

    /** Очистка старых завершённых задач (вызывать периодически из воркера). */
    public function purgeOld(int $olderThanHours = 24): void {
        $h = max(1, (int)$olderThanHours);
        $stmt = $this->db->prepare(
            "DELETE FROM llm_jobs WHERE status IN ('done','failed') AND created_at < DATE_SUB(NOW(), INTERVAL ? HOUR)"
        );
        $stmt->bind_param('i', $h);
        $stmt->execute();
    }

    /**
     * Забрать pending-задачи автописи (MLP-314). Отдельно от claimDue намеренно:
     * scribe низкоприоритетен и не должен конкурировать с ответами бота
     * (сортировка claimDue по id ставила бы его впереди свежих реплик).
     * Вызывать под воркер-локом, после reactive-шагов.
     */
    public function claimScribe(int $limit = 1): array {
        $limit = max(1, (int)$limit);
        $stmt = $this->db->prepare(
            "SELECT * FROM llm_jobs WHERE status='pending' AND type='memory_scribe' ORDER BY id ASC LIMIT ?"
        );
        $stmt->bind_param('i', $limit);
        $stmt->execute();
        return $this->collectAndMark($stmt->get_result());
    }

    /**
     * Есть ли невыполненная задача типа (pending ИЛИ processing) — гейт планировщика
     * автописи от дублей. Processing учитывается: job, чей процесс умер, не должен
     * порождать параллельные дубли до реапера failStale().
     */
    public function hasPending(string $type): bool {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM llm_jobs WHERE status IN ('pending','processing') AND type = ? LIMIT 1"
        );
        $stmt->bind_param('s', $type);
        $stmt->execute();
        return $stmt->get_result()->num_rows > 0;
    }

    /** Includes delayed jobs and the whole claimed batch, not just the current command. */
    public function hasManualDrawing(): bool {
        $result = $this->db->query(
            "SELECT 1 FROM llm_jobs
             WHERE type='dynamic_command' AND status IN ('pending','processing')
               AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.command.handler_type')) IN ('image','image_chat')
               AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.auto')), 'false') NOT IN ('true','1')
             LIMIT 1"
        );
        return $result->num_rows > 0;
    }

    /**
     * Реапер зависших processing (процесс умер во время выполнения): старше порога —
     * failed с attempts+1. Возвращает число реанимированных.
     */
    public function failStale(string $type, int $olderSec = 1800): int {
        $sec = max(60, (int)$olderSec);
        $stmt = $this->db->prepare(
            "UPDATE llm_jobs SET status='failed', attempts = attempts + 1
             WHERE status='processing' AND type = ? AND claimed_at < DATE_SUB(NOW(), INTERVAL ? SECOND)"
        );
        $stmt->bind_param('si', $type, $sec);
        $stmt->execute();
        return $stmt->affected_rows;
    }

    /**
     * Ждёт ли реактивная работа (гейт запуска scribe, MLP-314). Намеренно БЕЗ
     * run_after <= NOW(): mention с lifelike-задержкой 4–42с — тоже «ждущий»
     * (прецедент трактовки — claimMentionBurst забирает несозревшие).
     */
    public function hasReactiveDue(?MemoryVerifierDatabase $bounded = null): bool {
        $typesIn = "'" . implode("','", self::REACTIVE_TYPES) . "'";
        $sql = "SELECT 1 FROM llm_jobs WHERE status='pending' AND type IN ($typesIn) LIMIT 1";
        if ($bounded !== null) return self::hasReactiveDueBounded($bounded);
        $res = $this->db->query($sql);
        return $res && $res->num_rows > 0;
    }

    /**
     * Вернуть заклеймленные задачи в очередь с отсрочкой (MLP-320): пауза
     * rate-limit не съедает вопрос, а откладывает ответ. attempts++ — кап
     * числа переносов считает вызывающий.
     */
    public function release(array $ids, int $delaySeconds): void {
        if (!$ids) return;
        $list = implode(',', array_map('intval', $ids));
        $d = max(1, (int)$delaySeconds);
        $this->db->query(
            "UPDATE llm_jobs SET status='pending', run_after = DATE_ADD(NOW(), INTERVAL $d SECOND),
                    attempts = attempts + 1
             WHERE id IN ($list)"
        );
    }

    /**
     * Недавние команды бота для дедупа (MLP-326): status, age (сек) и payload в data,
     * свежие первыми. failed тоже отдаются — фильтрует CommandDedup::findOriginal.
     */
    public function recentDynamicCommands(int $seconds, int $limit = 30): array {
        $seconds = max(1, $seconds);
        $limit = max(1, min(200, $limit));
        $stmt = $this->db->prepare(
            "SELECT status, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age, payload FROM llm_jobs
             WHERE type = 'dynamic_command' AND created_at > DATE_SUB(NOW(), INTERVAL ? SECOND)
             ORDER BY id DESC LIMIT ?"
        );
        $stmt->bind_param('ii', $seconds, $limit);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($row = $res->fetch_assoc()) {
            $row['data'] = json_decode($row['payload'] ?? '{}', true) ?: [];
            unset($row['payload']);
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Любая ожидающая задача или недавно взятая в обработку подавляет спонтанную реплику.
     * Окно по времени исключает задачи, зависшие после падения воркера.
     */
    public function hasPendingAny(array $types, int $maxAgeSec = 600): bool {
        if (!$types) {
            return false;
        }
        $in = implode(',', array_fill(0, count($types), '?'));
        $stmt = $this->db->prepare(
            "SELECT 1 FROM llm_jobs WHERE type IN ($in) AND (status='pending' OR
               (status='processing' AND COALESCE(claimed_at, created_at) > DATE_SUB(NOW(), INTERVAL ? SECOND))) LIMIT 1"
        );
        $params = array_merge(array_values($types), [$maxAgeSec]);
        $stmt->bind_param(str_repeat('s', count($types)) . 'i', ...$params);
        $stmt->execute();
        return $stmt->get_result()->num_rows > 0;
    }

    /** Recover interrupted schedule deliveries before the ordinary stale-job reaper. */
    public function recoverStaleAnnouncements(int $olderSec = 600): int {
        $seconds = max(60, $olderSec);
        $stmt = $this->db->prepare(
            "UPDATE llm_jobs SET status='pending', run_after=DATE_ADD(NOW(), INTERVAL 60 SECOND), attempts=attempts+1
             WHERE type='dynamic_command' AND status='processing'
               AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.schedule_announcement')) IN ('finished','playlist_finished')
               AND claimed_at < DATE_SUB(NOW(), INTERVAL ? SECOND)"
        );
        $stmt->bind_param('i', $seconds);
        $stmt->execute();
        return $stmt->affected_rows;
    }

    /**
     * Реапер зависших processing для нескольких типов (MLP-357): старше порога по claimed_at —
     * failed с attempts+1. Задача 21364 (/штош) висела 6 дней после фатала воркера 20.09 —
     * реапер был только у memory_scribe. Возвращает число закрытых.
     */
    public function failStaleAny(array $types, int $olderSec = 600): int {
        if (!$types) {
            return 0;
        }
        $sec = max(60, (int)$olderSec);
        $in = implode(',', array_fill(0, count($types), '?'));
        $stmt = $this->db->prepare(
            "UPDATE llm_jobs SET status='failed', attempts = attempts + 1
             WHERE status='processing' AND type IN ($in) AND claimed_at < DATE_SUB(NOW(), INTERVAL ? SECOND)"
        );
        $params = array_merge(array_values($types), [$sec]);
        $stmt->bind_param(str_repeat('s', count($types)) . 'i', ...$params);
        $stmt->execute();
        return $stmt->affected_rows;
    }

    public function eraseUserData(int $userId,array $messageIds): void {
        WhatsNewAnnouncement::cancelForActor($userId);
        $json=json_encode(array_values(array_map('intval',$messageIds)));
        $actor=json_encode($userId);
        $stmt=$this->db->prepare('DELETE FROM llm_jobs WHERE JSON_UNQUOTE(JSON_EXTRACT(payload,"$.user_id"))=? OR JSON_UNQUOTE(JSON_EXTRACT(payload,"$.owner_id"))=? OR JSON_CONTAINS(?,JSON_EXTRACT(payload,"$.message_id")) OR JSON_OVERLAPS(?,COALESCE(JSON_EXTRACT(payload,"$.confirmation.quotes"),JSON_ARRAY())) OR JSON_OVERLAPS(?,COALESCE(JSON_EXTRACT(payload,"$.prepared_reply.quotes"),JSON_ARRAY())) OR JSON_OVERLAPS(?,COALESCE(JSON_EXTRACT(payload,"$.drawing_v1.bindings[*].id"),JSON_ARRAY())) OR JSON_CONTAINS(COALESCE(JSON_EXTRACT(payload,"$.drawing_v1.users"),JSON_ARRAY()),?)');
        $stmt->bind_param('iisssss',$userId,$userId,$json,$json,$json,$json,$actor);$stmt->execute();
    }

    public function claimConversationSummary(): array {
        $res = $this->db->query("SELECT * FROM llm_jobs WHERE type='evening_summary' AND status='pending' AND run_after<=UTC_TIMESTAMP() ORDER BY id LIMIT 1");
        return $this->collectAndMark($res);
    }
    public function hasConversationReactiveBacklog(): bool {
        $types = "'" . implode("','", self::REACTIVE_TYPES) . "'";
        return $this->db->query("SELECT 1 FROM llm_jobs WHERE status IN ('pending','processing') AND type IN ($types) LIMIT 1")->num_rows > 0;
    }

    /** A delayed reply is still owed; automatic drawing has no age-based exception. */
    public function hasAwaitingParticipantReply(): bool {
        return $this->db->query("SELECT 1 FROM llm_jobs WHERE status IN ('pending','processing')
            AND type IN ('mention','greeting') LIMIT 1")->num_rows > 0;
    }

    public function drawingRow(int $id, bool $lock = false): ?array {
        $stmt=$this->db->prepare('SELECT * FROM llm_jobs WHERE id=?'.($lock ? ' FOR UPDATE' : ''));
        $stmt->bind_param('i',$id); $stmt->execute();
        $row=$stmt->get_result()->fetch_assoc();
        if (!$row) return null;
        $row['data']=json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);
        return $row;
    }

    /** Only drawing-owned staged rows; pending legacy commands stay with the ordinary consumer. */
    public function drawingJobs(): array {
        $rows=$this->db->query("SELECT * FROM llm_jobs WHERE type='dynamic_command' AND status IN ('processing','failed')
            AND JSON_EXTRACT(payload,'$.drawing_v1.phase') IS NOT NULL
            AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.drawing_v1.phase'))<>'terminal' ORDER BY id LIMIT 100")->fetch_all(MYSQLI_ASSOC);
        foreach ($rows as &$row) $row['data']=json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);
        return $rows;
    }

    /** Row-locked compare-and-set. Callback must perform DB work only and reject stale tokens. */
    public function changeDrawing(int $id, callable $change): ?array {
        return \Infra\Transaction::run($this->db,function() use ($id,$change): ?array {
            $row=$this->drawingRow($id,true);
            if (!$row) return null;
            $next=$change($row);
            if ($next===null) return null;
            $json=json_encode($next['data'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            $status=$next['status'] ?? $row['status'];
            $refresh=!empty($next['refresh']) ? ',claimed_at=UTC_TIMESTAMP()' : '';
            $stmt=$this->db->prepare("UPDATE llm_jobs SET payload=?,status=?$refresh WHERE id=?");
            $stmt->bind_param('ssi',$json,$status,$id); $stmt->execute();
            return $this->drawingRow($id);
        });
    }

    /** Slot contention is waiting, not a failed generation attempt; never overflow attempts. */
    public function waitDrawing(int $id, int $seconds = 3): void {
        $stmt=$this->db->prepare("UPDATE llm_jobs SET status='pending',run_after=DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND)
            WHERE id=? AND status='processing' AND JSON_EXTRACT(payload,'$.drawing_v1.phase') IS NULL");
        $stmt->bind_param('ii',$seconds,$id);$stmt->execute();
    }

    /** Terminal provider failure, with no automatic retry and no raw request/response data. */
    public function failAddressedReply(array $ids, array $failure): void {
        if (!$ids) return;
        $list = implode(',', array_map('intval', $ids));
        $json = json_encode($failure, JSON_THROW_ON_ERROR);
        $stmt = $this->db->prepare("UPDATE llm_jobs SET status='failed',payload=JSON_SET(payload,'$.reply_failure',CAST(? AS JSON),
            '$.reply_failure.failed_at',DATE_FORMAT(UTC_TIMESTAMP(),'%Y-%m-%d %H:%i:%s')) WHERE id IN ($list) AND status='processing'");
        $stmt->bind_param('s', $json); $stmt->execute();
    }

    public const FAILED_ADDRESSED_REPLY_BLOCK_SECONDS = 600;

    /** Temporarily suppress timer replies after a failed latest addressed turn. */
    public function hasFailedAddressedReply(): bool {
        $row = $this->db->query("SELECT status,JSON_UNQUOTE(JSON_EXTRACT(payload,'$.reply_failure.reason')) reason,
            TIMESTAMPDIFF(SECOND,JSON_UNQUOTE(JSON_EXTRACT(payload,'$.reply_failure.failed_at')),UTC_TIMESTAMP()) failed_age_seconds
            FROM llm_jobs WHERE type='mention' AND status IN ('done','failed') ORDER BY id DESC LIMIT 1")->fetch_assoc();
        return $row !== null && $row['status'] === 'failed' && $row['reason'] === 'addressed_models_failed'
            && $row['failed_age_seconds'] !== null && (int)$row['failed_age_seconds'] >= 0
            && (int)$row['failed_age_seconds'] < self::FAILED_ADDRESSED_REPLY_BLOCK_SECONDS;
    }
    /** The bounded verifier path must not open the ordinary unbounded owner connection. */
    public static function hasReactiveDueBounded(MemoryVerifierDatabase $db):bool {
        $typesIn="'".implode("','",self::REACTIVE_TYPES)."'";
        return (bool)$db->run("SELECT 1 FROM llm_jobs WHERE status='pending' AND type IN ($typesIn) LIMIT 1");
    }

}
