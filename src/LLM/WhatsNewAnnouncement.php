<?php

namespace LLM;

use Domain\Privacy;
use Domain\WhatsNewManager;
use Infra\Database;
use Infra\Transaction;

final class WhatsNewAnnouncement
{
    private const NOT_READY = 'Бот выключен или не готов к отправке.';
    private const REVISED = 'Справка изменилась или снята с публикации.';
    private const CANCELED = 'Отправка отменена.';

    public static function enqueue(int $id, int $revision, int $actor, LLMManager $llm): string
    {
        $db = Database::getInstance()->getConnection();
        return Transaction::run($db, function () use ($db, $id, $revision, $actor, $llm) {
            $row = self::lockedEntry($id);
            if (!$row || (int)$row['revision'] !== $revision) {
                throw new \DomainException('Справка уже изменилась. Обнови страницу и проверь правки.', 409);
            }
            if (!$row['visible']) {
                throw new \DomainException('Анонсировать можно только выпущенную и опубликованную справку для зрителей.');
            }
            if (in_array($row['announcement_state'], ['queued', 'sent'], true)) {
                return $row['announcement_state'];
            }
            if (!$llm->isEnabled()) {
                throw new \DomainException(self::NOT_READY);
            }
            try {
                $llm->getChatManager()->assertCanSend($llm->getBotUserId(), true);
            } catch (\Core\UserError $error) {
                throw new \DomainException('Бот не может писать в чат. Проверь его учётную запись.');
            }

            $db->execute_query("UPDATE whats_new_entries SET announcement_state='queued',
                announced_at=UTC_TIMESTAMP(), announcement_error=NULL WHERE id=?", [$id]);
            (new JobQueue())->enqueue('dynamic_command', [
                'command' => ['handler_type' => 'whats_new'],
                'whats_new_op' => 'announce', 'entry_id' => $id, 'revision' => $revision, 'user_id' => $actor,
            ], 0);
            return 'queued';
        });
    }

    public static function processJob(LLMManager $llm, JobQueue $queue, array $job, bool $enabled): void
    {
        $data = $job['data'];
        $id = (int)$data['entry_id'];
        $jobId = (int)$job['id'];
        $revision = (int)$data['revision'];
        try {
            if ((int)($job['attempts'] ?? 0) > 0) {
                throw new \DomainException('Воркер прервал отправку. Часть анонса могла попасть в чат.');
            }
            if (!$enabled) {
                throw new \DomainException(self::NOT_READY);
            }
            if (!Privacy::payloadAllowed($data)) {
                throw new \DomainException(self::CANCELED);
            }
            $entry = (new WhatsNewManager())->publicById($id);
            if (!$entry || (int)$entry['revision'] !== $revision) {
                throw new \DomainException(self::REVISED);
            }
            $parts = WhatsNewText::parts(WhatsNewText::article($entry, true, $llm));
            if (!$parts) {
                throw new \RuntimeException('Empty announcement');
            }
            $chat = $llm->getChatManager();
            $name = $llm->getBotNickname();
            foreach ($parts as $index => $part) {
                // Публикация и проверка видимости под одной блокировкой. Модель и транспорт работают вне транзакции.
                $chat->addInteractionMessageGuarded($llm->getBotUserId(), $name, $part, [],
                    function () use ($id, $revision, $jobId, $data) {
                        $row = self::lockedEntry($id);
                        if (!$row || $row['announcement_state'] !== 'queued' || !self::processing($jobId)) {
                            throw new \DomainException(self::CANCELED);
                        }
                        if ((int)$row['revision'] !== $revision || !$row['visible']) {
                            throw new \DomainException(self::REVISED);
                        }
                        if (!Privacy::payloadAllowed($data)) {
                            throw new \DomainException(self::CANCELED);
                        }
                    },
                    function () use ($id, $jobId, $index, $parts, $queue) {
                        if ($index === array_key_last($parts)) {
                            Database::getInstance()->getConnection()->execute_query("UPDATE whats_new_entries
                                SET announcement_state='sent', announced_at=UTC_TIMESTAMP(), announcement_error=NULL WHERE id=?", [$id]);
                            $queue->complete([$jobId]);
                        }
                    }
                );
            }
        } catch (\Throwable $error) {
            if (Database::connectionLost($error)) throw $error; // Зависшую попытку отметит восстановленный воркер.
            $reason = $error instanceof \DomainException ? $error->getMessage() : 'Не удалось отправить анонс в чат.';
            if (!$error instanceof \DomainException) {
                error_log('WhatsNew announcement failed: job='.$jobId.' class='.get_class($error));
            }
            $db = Database::getInstance()->getConnection();
            Transaction::run($db, function () use ($db, $queue, $id, $jobId, $reason) {
                $row = self::lockedEntry($id);
                if (!self::processing($jobId)) return;
                if (($row['announcement_state'] ?? '') === 'queued') {
                    $db->execute_query("UPDATE whats_new_entries SET announcement_state='failed', announcement_error=? WHERE id=?", [$reason, $id]);
                }
                $queue->fail([$jobId]);
            });
        }
    }

    private static function lockedEntry(int $id): ?array
    {
        return Database::getInstance()->getConnection()->execute_query(
            "SELECT revision,announcement_state,
                (audience='viewer' AND is_published=1 AND released_at<=UTC_TIMESTAMP()) AS visible
             FROM whats_new_entries WHERE id=? FOR UPDATE", [$id]
        )->fetch_assoc();
    }

    private static function processing(int $jobId): bool
    {
        $row = Database::getInstance()->getConnection()->execute_query('SELECT status FROM llm_jobs WHERE id=? FOR UPDATE', [$jobId])->fetch_assoc();
        return ($row['status'] ?? '') === 'processing';
    }

    /** До удаления заданий участника закрыть связанные состояния каталога. */
    public static function cancelForActor(int $userId): void
    {
        Database::getInstance()->getConnection()->execute_query(
            "UPDATE whats_new_entries e JOIN llm_jobs j ON e.id=CAST(j.payload->>'$.entry_id' AS UNSIGNED)
             SET e.announcement_state='failed', e.announcement_error=?
             WHERE e.announcement_state='queued' AND j.type='dynamic_command' AND j.status IN ('pending','processing')
               AND j.payload->>'$.whats_new_op'='announce' AND j.payload->>'$.user_id'=?",
            [self::CANCELED, (string)$userId]
        );
    }
}
