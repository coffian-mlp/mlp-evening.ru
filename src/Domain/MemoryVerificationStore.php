<?php
namespace Domain;

use Infra\Database;
use LLM\MemoryVerificationPolicy;
use LLM\MemoryVerificationTurn;

/** Metadata-only append. No generic payload or exception text can enter this store. */
final class MemoryVerificationStore
{
    public function record(MemoryVerificationTurn $turn, string $reason, float $rulesMs): void
    {
        $bundle = $turn->bundle;
        if (!$bundle || !in_array($reason, MemoryVerificationPolicy::REASONS, true)) return;
        $path = in_array($turn->scope['path'] ?? '', ['worker','worker_mention','inline'], true) ? $turn->scope['path'] : 'unsupported';
        $ids = static function (array $values): string {
            return json_encode(array_slice(array_values(array_unique(array_filter(array_map('intval', $values), static fn($id) => $id > 0))), 0, 24), JSON_THROW_ON_ERROR);
        };
        $jobs = $ids($turn->scope['job_ids'] ?? []);
        $messages = $ids($turn->scope['source_message_ids'] ?? []);
        $sources = json_encode($bundle->sourceMetadata(), JSON_THROW_ON_ERROR);
        $complete = in_array($bundle->completeness, ['complete','partial','none','legacy_only'], true) ? $bundle->completeness : 'partial';
        $ms = max(0, min(100000, (int)ceil($rulesMs)));
        $version = MemoryVerificationPolicy::VERSION; $mode = 'observe'; $id = $turn->id;
        $stmt = Database::getInstance()->getConnection()->prepare('INSERT INTO llm_memory_verification_events (turn_id,policy_version,mode,reason,path,job_ids,source_message_ids,source_refs,completeness,rules_ms,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6))');
        $stmt->bind_param('sssssssssi', $id, $version, $mode, $reason, $path, $jobs, $messages, $sources, $complete, $ms);
        try { $stmt->execute(); } finally { $stmt->close(); }
    }

    /** Bounded retention, only this diagnostic table; never touches chat or source records. */
    public function purge(): void
    {
        Database::getInstance()->getConnection()->query('DELETE FROM llm_memory_verification_events WHERE created_at < UTC_TIMESTAMP() - INTERVAL 30 DAY ORDER BY id LIMIT 1000');
    }
}
