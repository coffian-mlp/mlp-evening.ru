<?php

namespace Domain;

use Infra\ConfigManager;
use Infra\Database;
use Infra\Transaction;

/** A list receipt survives the personal selection window so old public quotes still resolve. */
final class WhatsNewLists
{
    private \mysqli $db;

    public function __construct()
    {
        $this->db = Database::getInstance()->getConnection();
    }

    /** Called by the chat insert's bind callback, on the same connection and transaction. */
    public function bind(int $owner, int $source, string $version, array $ids, int $bot, int $message): void
    {
        $numbers = json_encode(array_values(array_map('intval', $ids)), JSON_THROW_ON_ERROR);
        $this->db->execute_query(
            "INSERT INTO command_interactions
                (type,owner_id,source_message_id,source_version,options_json,context_json,bot_user_id,bot_message_id,expires_at)
             SELECT 'whats_new_list',?,?,?,CAST(? AS JSON),JSON_OBJECT('parts',JSON_ARRAY()),?,?,created_at+INTERVAL 5 MINUTE
               FROM chat_messages WHERE id=?
             ON DUPLICATE KEY UPDATE
                options_json=IF(bot_message_id=? OR JSON_CONTAINS(context_json,CAST(? AS JSON),'$.parts'),
                                options_json,CAST(? AS JSON)),
                context_json=IF(bot_message_id=? OR JSON_CONTAINS(context_json,CAST(? AS JSON),'$.parts'),
                                context_json,JSON_ARRAY_APPEND(context_json,'$.parts',CAST(? AS UNSIGNED)))",
            [$owner,$source,$version,$numbers,$bot,$message,$message,
             $message,(string)$message,$numbers,$message,(string)$message,$message]
        );
    }

    /** Only the most recently delivered list opens a window for the author. */
    public function personal(int $owner, int $source): ?array
    {
        $list = $this->db->execute_query(
            "SELECT i.*, m.created_at AS requested_at,
                    m.created_at BETWEEN i.expires_at-INTERVAL 5 MINUTE AND i.expires_at AS in_window
             FROM command_interactions i JOIN chat_messages m ON m.id=? AND m.user_id=i.owner_id
             WHERE i.type='whats_new_list' AND i.owner_id=? AND i.bot_message_id<m.id
             ORDER BY i.bot_message_id DESC LIMIT 1", [$source,$owner]
        )->fetch_assoc();
        if (!$list || !$list['in_window']) return null;
        $competing = $this->db->execute_query(
            "SELECT 1 FROM command_interactions WHERE owner_id=? AND type<>'whats_new_list'
               AND state IN ('pending','clarifying','resolving') AND expires_at>?
               AND bot_message_id<? LIMIT 1", [$owner,$list['requested_at'],$source]
        )->fetch_row();
        return !$competing && $this->visible($list, (int)$list['bot_message_id']) ? $list : null;
    }

    /** Return one visible saved part per quoted list. Several parts of the same list agree. */
    public function quoted(array $quotes): array
    {
        if (!$quotes) return [];
        $quotes = array_values(array_unique(array_map('intval', $quotes)));
        $in = implode(',', array_fill(0, count($quotes), '?'));
        $rows = $this->db->execute_query(
            "SELECT * FROM command_interactions WHERE type='whats_new_list'
                AND (bot_message_id IN ($in) OR JSON_OVERLAPS(context_json->'$.parts',CAST(? AS JSON)))",
            [...$quotes,json_encode($quotes, JSON_THROW_ON_ERROR)]
        )->fetch_all(MYSQLI_ASSOC);
        $result = [];
        foreach ($rows as $row) {
            foreach (array_intersect($quotes, self::parts($row)) as $part) {
                if ($this->visible($row, $part)) {
                    $result[] = ['list'=>$row,'quote_id'=>$part];
                    break;
                }
            }
        }
        return $result;
    }

    public function validContext(array $payload): bool
    {
        $id = (int)($payload['whats_new_list_id'] ?? 0);
        if (!$id) return true;
        $lock = Transaction::depth($this->db) ? ' FOR SHARE' : '';
        $list = $this->db->execute_query(
            "SELECT * FROM command_interactions WHERE id=? AND type='whats_new_list'" . $lock, [$id]
        )->fetch_assoc();
        if (!$list || (int)$list['owner_id'] !== (int)($payload['owner_id'] ?? 0)) return false;
        $quote = (int)$payload['whats_new_quote_id'];
        if ($quote) {
            if (!in_array($quote, $payload['quoted_msg_ids'], true) || !in_array($quote, self::parts($list), true)) return false;
        } elseif ((int)$payload['user_id'] !== (int)$list['owner_id']) {
            return false;
        }
        return $this->visible($list, $quote ?: (int)$list['bot_message_id']);
    }

    public static function numbers(array $list): array
    {
        return json_decode($list['options_json'], true, 512, JSON_THROW_ON_ERROR);
    }

    private static function parts(array $list): array
    {
        $context = json_decode($list['context_json'], true, 512, JSON_THROW_ON_ERROR);
        return [(int)$list['bot_message_id'], ...$context['parts']];
    }

    private function visible(array $list, int $part): bool
    {
        $owner = (int)$list['owner_id'];
        $bot = (int)$list['bot_user_id'];
        if ($list['state'] !== 'pending' || Privacy::isWithdrawn($owner)
            || $bot !== (int)ConfigManager::getInstance()->getOption('ai_bot_user_id', 0)) return false;
        $lock = Transaction::depth($this->db) ? ' FOR SHARE' : '';
        $source = $this->db->execute_query(
            'SELECT message,edited_at FROM chat_messages WHERE id=? AND user_id=? AND is_deleted=0' . $lock,
            [$list['source_message_id'],$owner]
        )->fetch_assoc();
        if (!$source || !hash_equals($list['source_version'], ChatManager::interactionSourceVersion($source))) return false;
        return (bool)$this->db->execute_query(
            'SELECT 1 FROM chat_messages WHERE id=? AND user_id=? AND is_deleted=0' . $lock, [$part,$bot]
        )->fetch_row();
    }
}
