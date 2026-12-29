<?php

namespace Domain;

use Exception;
use Infra\Database;
use Infra\ConfigManager;
use Infra\CentrifugoService;


class ChatManager {
    private $db;
    private $centrifugo;

    public function __construct() {
        $this->db = Database::getInstance()->getConnection();
        // Initialize Centrifugo Service (lazy or direct)
        // Only if configured? The service handles empty config gracefully.
        $this->centrifugo = new CentrifugoService();
    }

    // --- Helper to broadcast via Centrifugo ---
    private function broadcast($data) {
        // Check config if enabled? Or let service decide.
        // We only broadcast if driver is centrifugo OR just always (hybrid mode).
        // Let's broadcast always if configured, client will decide whether to listen.
        // But better check config to avoid useless curl calls if not needed.
        
        $config = ConfigManager::getInstance(); 
        // We can check 'chat_driver' from config.php, but ConfigManager is for DB options.
        // Let's rely on config.php loaded in CentrifugoService.
        
        try {
            $this->centrifugo->publish('public:chat', $data);
        } catch (Exception $e) {
            // Silently fail or log?
            // error_log("Centrifugo Error: " . $e->getMessage());
        }
    }

    public function checkRateLimit($userId, $limitSeconds) {
        if ($limitSeconds <= 0) return true; // Ограничение отключено

        $stmt = $this->db->prepare("SELECT created_at FROM chat_messages WHERE user_id = ? ORDER BY id DESC LIMIT 1");
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        
        if ($res && $row = $res->fetch_assoc()) {
            $lastTime = strtotime($row['created_at'] . ' UTC'); // MLP-322: created_at — UTC; без суффикса strtotime брал TZ сервера
            $currentTime = time();
            if (($currentTime - $lastTime) < $limitSeconds) {
                return false; // Слишком быстро!
            }
        }
        return true;
    }

    /** Проверить санкции перед отправкой; не записывает данные. */
    public function assertCanSend(int $userId, bool $current = false): void {
        if (Privacy::isWithdrawn($userId)) throw new \Core\UserError('Учётная запись неактивна. Проверь согласие в профиле.');
        // --- Moderation Check ---
        $userManager = new UserManager();
        $status = $userManager->getBanStatus($userId, $current);
        if ($current && !$status) throw new \Core\UserError('Участник не найден.');
        
        if ($status) {
            // MLP-352: UserError — текст уходит пользователю как есть. Обычное Exception граница API
            // (MLP-261) превращала в общую ошибку, и забаненный видел «что-то пошло не так».
            if (!empty($status['is_banned'])) {
                 throw new \Core\UserError(ModerationPolicy::bannedNotice($status['ban_reason'] ?? null, $status['ban_until'] ?? null, time()));
            }
            
            if (!empty($status['muted_until'])) {
                // Assuming DB returns Y-m-d H:i:s in UTC
                $muteUntil = strtotime($status['muted_until'] . ' UTC');
                if ($muteUntil > time()) {
                    throw new \Core\UserError(ModerationPolicy::mutedNotice($muteUntil - time(), $status['ban_reason'] ?? null));
                }
            }
        }
        // ------------------------

    }

    public function addMessage($userId, $username, $message, $quotedMsgIds = [], bool $deferTransport = false) {
        $this->assertCanSend((int)$userId);

        $message = SnowballMarker::isBot((int)$userId) ? SnowballMarker::strip($message) : trim($message);
        if (empty($message)) {
            return false;
        }
        
        // Basic HTML escaping to prevent XSS
        $message = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');

        // --- Anti-Duplicate (Idempotency) + Race Fix ---
        // Serialize addMessage per user so two concurrent requests (e.g. double submit / network retry)
        // cannot both pass the duplicate check before either INSERT commits.
        $lockName = 'chat_add_' . (int)$userId;
        $acquired = $this->db->query("SELECT GET_LOCK('" . $this->db->real_escape_string($lockName) . "', 5) AS ok");
        if (!$acquired || !($row = $acquired->fetch_assoc()) || empty($row['ok'])) {
            if ($acquired) $acquired->free();
            return false; // Could not acquire lock (timeout or error)
        }
        if ($acquired) $acquired->free();

        try {
            // Check if user sent the exact same message within last 3 seconds
            $dupStmt = $this->db->prepare("SELECT id FROM chat_messages WHERE user_id = ? AND message = ? AND created_at > (UTC_TIMESTAMP() - INTERVAL 3 SECOND) LIMIT 1");
            if ($dupStmt) {
                $dupStmt->bind_param("is", $userId, $message);
                $dupStmt->execute();
                if ($dupStmt->get_result()->fetch_assoc()) {
                    $dupStmt->close();
                    $this->db->query("SELECT RELEASE_LOCK('" . $this->db->real_escape_string($lockName) . "')");
                    return true; // Silently ignore duplicate
                }
                $dupStmt->close();
            }

            $quotedJson = null;
            if (!empty($quotedMsgIds) && is_array($quotedMsgIds)) {
                $quotedMsgIds = array_filter($quotedMsgIds, 'is_numeric');
                $quotedMsgIds = array_map('intval', $quotedMsgIds);
                if (!empty($quotedMsgIds)) {
                    $quotedMsgIds = array_unique($quotedMsgIds);
                    $quotedMsgIds = array_values($quotedMsgIds);
                    $quotedJson = json_encode($quotedMsgIds);
                }
            }

            // Используем UTC для хранения!
            $stmt = $this->db->prepare("INSERT INTO chat_messages (user_id, username, message, created_at, quoted_msg_ids) VALUES (?, ?, ?, UTC_TIMESTAMP(), ?)");
            $stmt->bind_param("isss", $userId, $username, $message, $quotedJson);
            $result = $stmt->execute();
            $newId = $stmt->insert_id;
            $stmt->close();

            if ($result && $newId) {
                $fullMsg = $this->getMessageById($newId);
                if ($fullMsg && !$deferTransport) {
                    $fullMsg['type'] = 'message';
                    $this->broadcast($fullMsg);
                }
                $this->db->query("SELECT RELEASE_LOCK('" . $this->db->real_escape_string($lockName) . "')");
                return $newId;
            }
            $this->db->query("SELECT RELEASE_LOCK('" . $this->db->real_escape_string($lockName) . "')");
            return false;
        } catch (Exception $e) {
            $this->db->query("SELECT RELEASE_LOCK('" . $this->db->real_escape_string($lockName) . "')");
            throw $e;
        }
    }

    public function editMessage($messageId, $userId, $newMessage) {
        $newMessage = SnowballMarker::isBot((int)$userId) ? SnowballMarker::strip($newMessage) : trim($newMessage);
        if (empty($newMessage)) return false;

        $stmt = $this->db->prepare("SELECT user_id, created_at, is_deleted FROM chat_messages WHERE id = ?");
        $stmt->bind_param("i", $messageId);
        $stmt->execute();
        $res = $stmt->get_result();

        if (!$res || !($row = $res->fetch_assoc())) {
            return false; // Сообщение не найдено
        }

        if ($row['is_deleted']) return false; // Нельзя редактировать удаленное

        if ($row['user_id'] != $userId) {
            return false; // Чужое сообщение
        }

        // Проверка времени (10 минут)
        $msgTime = strtotime($row['created_at'] . ' UTC'); // MLP-322: иначе окно правки уезжало на смещение TZ сервера (на проде — ~4 часа)
        // Сравниваем с UTC текущим временем, раз уж в базе UTC
        if ((time() - $msgTime) > 600) {
            return false; // Время вышло
        }

        $newMessage = htmlspecialchars($newMessage, ENT_QUOTES, 'UTF-8');
        
        $updateStmt = $this->db->prepare("UPDATE chat_messages SET message = ?, edited_at = UTC_TIMESTAMP(),conversation_revision=conversation_revision+1 WHERE id = ?");
        $updateStmt->bind_param("si", $newMessage, $messageId);
        $res = MemoryEpisodeManager::change('chat', [(int)$messageId], fn() => $updateStmt->execute());
        
        if ($res) {
            // Broadcast Update
            // We need to send parsed markdown!
            // But getMessageById does parsing.
            $fullMsg = $this->getMessageById($messageId);
            if ($fullMsg) {
                $fullMsg['type'] = 'update'; // Event type
                $this->broadcast($fullMsg);
            }
        }
        
        return $res;
    }

    public function deleteMessage($messageId, $userId, $actorRole = null) {
        // Fetch message AND user role to check hierarchy
        $stmt = $this->db->prepare("
            SELECT cm.user_id, u.role as owner_role, u.roles_json as owner_roles_json
            FROM chat_messages cm
            LEFT JOIN users u ON cm.user_id = u.id
            WHERE cm.id = ?
        ");
        $stmt->bind_param("i", $messageId);
        $stmt->execute();
        $res = $stmt->get_result();

        if (!$res || !($row = $res->fetch_assoc())) {
            return false; 
        }

        $isOwner = ($row['user_id'] == $userId);
        $ownerRole = UserRoles::primary(UserRoles::fromUser(['role'=>$row['owner_role']??'user','roles_json'=>$row['owner_roles_json']??null]));

        if (!$isOwner) {
            // Not owner -> Check moderation rights
            if (!$actorRole) return false; // Not a moderator

            // Hierarchy Check
            if ($actorRole === 'moderator') {
                if ($ownerRole === 'admin' || $ownerRole === 'moderator') return false; // Mod vs Mod/Admin
            }
            if ($actorRole === 'admin') {
                if ($ownerRole === 'admin') return false; // Admin vs Admin
            }
            // If passed these checks, proceed
        }

        // Удаление с установкой времени deleted_at
        // Также обновляем edited_at, чтобы стрим заметил изменение!
        $updateStmt = $this->db->prepare("UPDATE chat_messages SET is_deleted = 1, deleted_at = UTC_TIMESTAMP(), edited_at = UTC_TIMESTAMP(),conversation_revision=conversation_revision+1 WHERE id = ?");
        $updateStmt->bind_param("i", $messageId);
        $res = MemoryEpisodeManager::change('chat', [(int)$messageId], fn() => $updateStmt->execute());
        
        if ($res) {
            // Broadcast Delete
            $this->broadcast([
                'type' => 'delete',
                'id' => $messageId
            ]);
        }
        
        return $res;
    }

    public function restoreMessage($messageId, $userId, $actorRole = null) {
        $stmt = $this->db->prepare("
            SELECT cm.user_id, cm.deleted_at, u.role as owner_role, u.roles_json as owner_roles_json
            FROM chat_messages cm
            LEFT JOIN users u ON cm.user_id = u.id
            WHERE cm.id = ?
        ");
        $stmt->bind_param("i", $messageId);
        $stmt->execute();
        $res = $stmt->get_result();

        if (!$res || !($row = $res->fetch_assoc())) {
            return false;
        }

        $isOwner = ($row['user_id'] == $userId);
        $ownerRole = UserRoles::primary(UserRoles::fromUser(['role'=>$row['owner_role']??'user','roles_json'=>$row['owner_roles_json']??null]));

        if (!$actorRole) {
            // Not a moderator, must be owner
            if (!$isOwner) return false; 

            // Проверка времени на восстановление (10 минут)
            if ($row['deleted_at']) {
                $delTime = strtotime($row['deleted_at']);
                // Сравниваем с UTC, так как deleted_at в UTC
                if ((time() - $delTime) > 600) {
                    return false; // Время вышло
                }
            } else {
                // Если deleted_at нет, но оно удалено - странно, но запретим
                return false;
            }
        } else {
            // Moderator/Admin trying to restore
            // Hierarchy Check
            if ($actorRole === 'moderator') {
                if ($ownerRole === 'admin' || $ownerRole === 'moderator') return false; 
            }
            if ($actorRole === 'admin') {
                if ($ownerRole === 'admin') return false;
            }
        }

        // Восстановление: сбрасываем флаг и таймер, обновляем edited_at чтобы чат увидел изменение
        // edited_at обновляется принудительно, чтобы стрим подхватил изменение статуса
        $updateStmt = $this->db->prepare("UPDATE chat_messages SET is_deleted = 0, deleted_at = NULL, edited_at = UTC_TIMESTAMP(),conversation_revision=conversation_revision+1 WHERE id = ?");
        $updateStmt->bind_param("i", $messageId);
        $res = MemoryEpisodeManager::change('chat', [(int)$messageId], fn() => $updateStmt->execute());
        
        if ($res) {
            // Broadcast Restore (send full message again)
            $fullMsg = $this->getMessageById($messageId);
            if ($fullMsg) {
                $fullMsg['type'] = 'message'; // Treat as new/update
                $this->broadcast($fullMsg);
            }
        }
        
        return $res;
    }

    public function purgeMessages($targetUserId, $limit = 50) {
        // 1. Находим последние N не удаленных сообщений
        $stmt = $this->db->prepare("SELECT id FROM chat_messages WHERE user_id = ? AND is_deleted = 0 ORDER BY id DESC LIMIT ?");
        $stmt->bind_param("ii", $targetUserId, $limit);
        $stmt->execute();
        $res = $stmt->get_result();
        
        $ids = [];
        while ($row = $res->fetch_assoc()) {
            $ids[] = $row['id'];
        }
        
        if (empty($ids)) return 0;
        
        // 2. Массово удаляем (помечаем)
        $idsList = implode(',', $ids);
        // Обновляем edited_at, чтобы клиенты увидели изменение
        $updateSql = "UPDATE chat_messages SET is_deleted = 1, deleted_at = UTC_TIMESTAMP(), edited_at = UTC_TIMESTAMP(),conversation_revision=conversation_revision+1 WHERE id IN ($idsList)";
        if (MemoryEpisodeManager::change('chat', $ids, fn() => $this->db->query($updateSql))) {
            // Broadcast Purge (send list of IDs)
            $this->broadcast([
                'type' => 'purge',
                'ids' => $ids
            ]);
            return count($ids);
        }
        return 0;
    }

    public function searchMessages($query, $limit = 50, $offset = 0) {
        $query = trim($query);
        if (empty($query)) return [];
        
        // Escape query for LIKE
        $searchTerm = '%' . $this->db->real_escape_string($query) . '%';
        $limit = (int)$limit;
        $offset = (int)$offset;
        
        $sql = "SELECT cm.*, 
                 COALESCE(NULLIF(u.nickname, ''), u.login, cm.username) as username,
                 u.role, 
                 uo_color.option_value as chat_color,
                 uo_avatar.option_value as avatar_url
          FROM chat_messages cm 
          LEFT JOIN users u ON cm.user_id = u.id 
          LEFT JOIN user_options uo_color ON u.id = uo_color.user_id AND uo_color.option_key = 'chat_color'
          LEFT JOIN user_options uo_avatar ON u.id = uo_avatar.user_id AND uo_avatar.option_key = 'avatar_url'
          WHERE " . SnowballMarker::visibleSql(true) . " LIKE ? AND cm.is_deleted = 0 " . Privacy::sqlFilter('cm.user_id') . "
          ORDER BY cm.id DESC LIMIT ? OFFSET ?";
          
        $stmt = $this->db->prepare($sql);
        $stmt->bind_param("sii", $searchTerm, $limit, $offset);
        $stmt->execute();
        $result = $stmt->get_result();
        
        $messages = [];
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                if (empty($row['chat_color'])) $row['chat_color'] = '#6d2f8e';
                $messages[] = $row;
            }
        }
        
        return $this->processMessages($messages); // Don't reverse here, user wants search results (newest first usually)
    }

    // --- Helper to fetch single full message ---
    public function getMessageById($id) {
        // COALESCE logic: Try nickname -> login -> historical username
        $query = "SELECT cm.*, 
                         COALESCE(NULLIF(u.nickname, ''), u.login, cm.username) as username,
                         u.role, 
                         uo_color.option_value as chat_color,
                         uo_avatar.option_value as avatar_url
                  FROM chat_messages cm 
                  LEFT JOIN users u ON cm.user_id = u.id 
                  LEFT JOIN user_options uo_color ON u.id = uo_color.user_id AND uo_color.option_key = 'chat_color'
                  LEFT JOIN user_options uo_avatar ON u.id = uo_avatar.user_id AND uo_avatar.option_key = 'avatar_url'
                  WHERE cm.id = ?";
        
        $stmt = $this->db->prepare($query);
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $res = $stmt->get_result();
        
        if ($res && $row = $res->fetch_assoc()) {
            if (empty($row['chat_color'])) $row['chat_color'] = '#6d2f8e';
            $processed = $this->processMessages([$row]);
            return $processed[0] ?? null;
        }
        return null;
    }

    /** Shared by PCRE for the question and MySQL REGEXP for quoted bot replies. */
    public const DRAWING_TOPIC = 'чернови[кч]|кноп(?:к|ок|оч)|рису[йнюеёя]|рисов|рисунк|картинк|нарис';

    /** One snapshot for a single recipient. Never return draft text or job payloads. */
    public function drawingReplyFacts(int $actor, int $bot, array $quotes): array {
        $ids = array_values(array_unique(array_map('intval', $quotes)));
        $quoted = '0';
        $params = [];
        if ($ids) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $quoted = "EXISTS(SELECT 1 FROM chat_messages WHERE id IN ($marks) AND user_id=? AND is_deleted=0
                AND message REGEXP ?)";
            $params = [...$ids, $bot, '!\[[^]]*\][(]/upload/lyra/[a-zA-Z0-9_.-]+[)]|'.self::DRAWING_TOPIC];
        }
        $drafts = CommandInteractionManager::activeDrawingDraftsSql();
        $job = \LLM\JobQueue::drawingPhaseSql();
        $sql = "SELECT $quoted AS quoted,
            (SELECT c.state FROM ($drafts) c
             JOIN chat_messages src ON src.id=c.source_message_id AND src.user_id=c.owner_id AND src.is_deleted=0
             JOIN chat_messages reply ON reply.id=c.bot_message_id AND reply.user_id=c.bot_user_id AND reply.is_deleted=0
             WHERE INSTR(reply.message, CONCAT('[[command:',c.id,']]'))>0
               AND c.source_version=SHA2(CONCAT(src.message,'|',COALESCE(src.edited_at,'')),256)
             ORDER BY c.state='pending' DESC, c.id DESC LIMIT 1) AS draft,
            ($job) AS job";
        return $this->db->execute_query($sql, [...$params, $actor, $bot, (string)$actor])->fetch_assoc();
    }

    /** Locate an existing live bot reply for retry recovery; no direct chat SQL in consumers. */
    public function findBotReplyTo(int $sourceMessageId, ?string $requiredMarker = null): ?array {
        $botId = (int)ConfigManager::getInstance()->getOption('ai_bot_user_id', 0);
        if ($botId < 1 || $sourceMessageId < 1) return null;
        $stmt = $this->db->prepare('SELECT id,message,quoted_msg_ids FROM chat_messages WHERE user_id=? AND id>? AND is_deleted=0 AND quoted_msg_ids IS NOT NULL ORDER BY id DESC');
        $stmt->bind_param('ii', $botId, $sourceMessageId);
        $stmt->execute();
        $rows = $stmt->get_result();
        while ($row = $rows->fetch_assoc()) {
            $quotes = json_decode($row['quoted_msg_ids'], true);
            if (!is_array($quotes) || !in_array($sourceMessageId, array_map('intval', $quotes), true)) continue;
            $text = html_entity_decode($row['message'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($requiredMarker !== null && !str_contains($text, $requiredMarker)) continue;
            return $this->getMessageById((int)$row['id']);
        }
        return null;
    }

    // --- Закреплённое сообщение (MLP-242): одно активное на весь чат ---

    /** Закрепить сообщение (снимает прошлое закрепление). Возвращает false, если цель не найдена/удалена. */
    public function pinMessage(int $messageId): bool {
        $chk = $this->db->prepare("SELECT id FROM chat_messages WHERE id = ? AND is_deleted = 0");
        $chk->bind_param("i", $messageId);
        $chk->execute();
        if ($chk->get_result()->num_rows === 0) return false;

        $this->db->query("UPDATE chat_messages SET is_pinned = 0 WHERE is_pinned = 1");
        $stmt = $this->db->prepare("UPDATE chat_messages SET is_pinned = 1 WHERE id = ?");
        $stmt->bind_param("i", $messageId);
        $stmt->execute();

        $this->broadcastPinned();
        return true;
    }

    /** Снять текущее закрепление. */
    public function unpinMessage(): bool {
        $this->db->query("UPDATE chat_messages SET is_pinned = 0 WHERE is_pinned = 1");
        $this->broadcastPinned();
        return true;
    }

    /** Текущее закреплённое сообщение (готовое к выводу) или null. */
    public function getPinnedMessage(): ?array {
        $res = $this->db->query("SELECT id FROM chat_messages WHERE is_pinned = 1 AND is_deleted = 0 LIMIT 1");
        if ($res && $row = $res->fetch_assoc()) {
            return $this->getMessageById((int)$row['id']);
        }
        return null;
    }

    private function broadcastPinned(): void {
        $this->broadcast(['type' => 'pin_update', 'pinned' => $this->getPinnedMessage()]);
    }

    // ✨ Parse Markdown and Mentions (Safe after htmlspecialchars)
    private function parseMarkdown($text) {
        $text = preg_replace('/\[\[command-delivery:(?:(?:source|interaction|notice)_\d+|work_[a-zA-Z0-9_-]+)\]\]/', '', $text);
        // Protect explicit autolinks from media expansion and Markdown substitutions.
        // Input is already HTML-escaped by addMessage/editMessage.
        $plainLinks = [];
        $linkToken = "\x1Aplain-link-";
        while (str_contains($text, $linkToken)) $linkToken .= '-';
        $text = preg_replace_callback('~&lt;(https?://(?:(?!&(?:lt|gt);)[^\s<>])+)&gt;~i',
            static function ($match) use (&$plainLinks, $linkToken) {
                $token = $linkToken . count($plainLinks) . "\x1A";
                $plainLinks[$token] = '<a href="' . $match[1] . '" target="_blank" rel="noopener noreferrer" class="chat-link">' . $match[1] . '</a>';
                return $token;
            }, $text);
        // 0. Blockquote: > text (standard Markdown style)
        // We use multiline modifier 'm'
        // Regex matches lines starting with > (possibly with space) and wraps content in <blockquote>
        $text = preg_replace('/^&gt;\s?(.*?)$/m', '<blockquote class="md-quote">$1</blockquote>', $text);
        
        // Also support >> for nested or alternative style if needed, but let's stick to standard > for now.
        // Or we can map >> to nested quote? Let's just treat multiple > as nested.
        // Actually, simple replacement might not handle nested well without recursion, 
        // but for single level > it's fine.
        // Let's also support &gt;&gt; for "greentext" style specifically if user wants it separate? 
        // User asked for "standard quotes" instead of "greentext".
        // So > text => blockquote.

        // 1. Spoilers: ||text|| => <span class="md-spoiler">text</span>
        $text = preg_replace('/\|\|(.*?)\|\|/s', '<span class="md-spoiler" title="Спойлер!">$1</span>', $text);

        // 2. Bold: **text** => <b>text</b>
        $text = preg_replace('/\*\*(.*?)\*\*/s', '<b class="md-bold">$1</b>', $text);

        // 3. Italic: *text* => <i>text</i> (using only * for standard MD, ignoring _ to avoid mess with names)
        // Using lookbehind/lookahead to ensure it's not part of another word if needed, but simple is fine for now
        $text = preg_replace('/(?<!\*)\*(?!\*)(.*?)\*/s', '<i class="md-italic">$1</i>', $text);

        // 4. Strikethrough: ~~text~~ => <s>text</s>
        $text = preg_replace('/~~(.*?)~~/s', '<s class="md-strike">$1</s>', $text);

        // 5. Monospace/Code: `text` => <code>text</code>
        $text = preg_replace('/`(.*?)`/s', '<code class="md-code">$1</code>', $text);

        // Mentions are rendered after links so attributes and code are protected.

        // 7. Auto-Embeds (Raw URLs)
        
        // 7.1 Images (Ends with extension)
        // Matches http(s)://... .jpg/png/gif/webp NOT inside quotes/attributes
        $text = preg_replace('/(?<!href="|src="|\[|!\[)(https?:\/\/[^\s<]+\.(?:jpg|jpeg|png|gif|webp))(?![^<]*>|\])/i', '<img src="$1" class="chat-img">', $text);

        // 7.2 YouTube (Standard & Short)
        // Revert to standard embed without fancy policies for now, as localhost is tricky
        $text = preg_replace('/(?<!href="|src="|\[|!\[)(https?:\/\/(?:www\.)?(?:youtube\.com\/watch\?v=|youtu\.be\/)([a-zA-Z0-9_-]{11}))(?![^<]*>|\])/', '<div class="video-embed"><iframe src="https://www.youtube.com/embed/$2?mute=1" frameborder="0" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe></div>', $text);

        // 7.3 Rutube
        // https://rutube.ru/video/123456.../
        $text = preg_replace('/(?<!href="|src="|\[|!\[)(https?:\/\/rutube\.ru\/video\/([a-zA-Z0-9]+)\/?)(?![^<]*>|\])/', '<div class="video-embed"><iframe src="https://rutube.ru/play/embed/$2?muted=1" frameborder="0" allowfullscreen></iframe></div>', $text);

        // 7.4 HTML5 Video (Direct MP4/WebM)
        $text = preg_replace('/(?<!href="|src="|\[|!\[)(https?:\/\/[^\s<]+\.(?:mp4|webm))(?![^<]*>|\])/i', '<div class="video-embed" style="max-width:300px;"><video controls muted src="$1" style="width:100%; max-height:300px;"></video></div>', $text);

        // 8. Explicit Markdown Images: ![alt](url)
        // Basic check for http/https/relative url to prevent javascript:
        $text = preg_replace('/!\[(.*?)\]\(((https?:\/\/|\/)[^\s\)]+)\)/', '<img src="$2" alt="$1" class="chat-img">', $text);

        // 9. Explicit Markdown Links: [text](url)
        $text = preg_replace('/\[(.*?)\]\(((https?:\/\/|\/)[^\s\)]+)\)/', '<a href="$2" target="_blank" rel="noopener noreferrer" class="chat-link">$1</a>', $text);

        // 10. Auto-Linkify remaining URLs (that are not already links/imgs/iframes)
        // We need to be careful not to linkify URLs inside the tags we just created.
        // A simple way is difficult with regex alone without complex lookarounds.
        // But since we wrapped our embeds in tags, we can try to match URLs that are NOT preceded by specific chars?
        // Or simpler: We just let users use Markdown for links if auto-fail.
        // But let's try a safe auto-link for plain text.
        // Use a negative lookbehind to ensure we aren't in a tag attribute like src="..." or href="..."
        $text = preg_replace('/(?<!href="|src=")(?<!>)(https?:\/\/[^\s<]+)(?![^<]*>)/', '<a href="$1" target="_blank" rel="noopener noreferrer" class="chat-link">$1</a>', $text);

        $text = strtr($text, $plainLinks);
        return str_contains($text, '@') ? UserMention::render($text, UserMention::directory()) : $text;
    }

    /** Model reactions are additive; repeated delivery must not remove an existing reaction. */
    public function setBotReaction(int $messageId, int $botId, string $type): array {
        if (!in_array($type, \LLM\ReactionParser::ALLOWED, true)) return ['success' => false];
        $stmt = $this->db->prepare('INSERT IGNORE INTO chat_reactions (message_id,user_id,reaction) SELECT id,?,? FROM chat_messages WHERE id=? AND is_deleted=0');
        $stmt->bind_param('isi', $botId, $type, $messageId); $stmt->execute();
        $added = $stmt->affected_rows > 0;
        if ($added) $this->broadcast(['type'=>'reaction_update', 'id'=>$messageId, 'reactions'=>$this->getReactionsForMessage($messageId)]);
        return ['success'=>true, 'added'=>$added];
    }

    public function toggleReaction($messageId, $userId, $reactionType) {
        // Validate reaction type
        $allowed = ['like', 'dislike', 'laugh', 'cry', 'neutral', 'heart', 'fire', 'wow', 'think', 'party', 'cool', 'eyes', 'skull', 'clown', 'hundred', 'poop', 'eggplant', 'hand', 'anchor', 'pie'];
        if (!in_array($reactionType, $allowed)) {
            return ['success' => false, 'message' => 'Неизвестная реакция'];
        }

        // Check if exists
        $stmt = $this->db->prepare("SELECT id FROM chat_reactions WHERE message_id = ? AND user_id = ? AND reaction = ?");
        $stmt->bind_param("iis", $messageId, $userId, $reactionType);
        $stmt->execute();
        $res = $stmt->get_result();
        
        $action = 'added';
        if ($res && $row = $res->fetch_assoc()) {
            // Remove
            $del = $this->db->prepare("DELETE FROM chat_reactions WHERE id = ?");
            $del->bind_param("i", $row['id']);
            $del->execute();
            $action = 'removed';
        } else {
            // Add
            $ins = $this->db->prepare("INSERT INTO chat_reactions (message_id, user_id, reaction) VALUES (?, ?, ?)");
            $ins->bind_param("iis", $messageId, $userId, $reactionType);
            $ins->execute();
        }
        
        // Broadcast Update
        $reactions = $this->getReactionsForMessage($messageId);
        
        $this->broadcast([
            'type' => 'reaction_update',
            'id' => $messageId,
            'reactions' => $reactions
        ]);
        
        return ['success' => true, 'action' => $action, 'reactions' => $reactions];
    }

    private function getReactionsForMessage($messageId) {
        // Get counts and users
        $stmt = $this->db->prepare("SELECT cr.reaction, COUNT(*) as count, 
                                           GROUP_CONCAT(
                                              CONCAT_WS('|', 
                                                  COALESCE(NULLIF(u.nickname, ''), u.login),
                                                  COALESCE(uo_color.option_value, ''),
                                                  COALESCE(uo_avatar.option_value, '')
                                              ) SEPARATOR ';;'
                                           ) as users_data
                                    FROM chat_reactions cr
                                    LEFT JOIN users u ON cr.user_id = u.id
                                    LEFT JOIN user_options uo_color ON u.id = uo_color.user_id AND uo_color.option_key = 'chat_color'
                                    LEFT JOIN user_options uo_avatar ON u.id = uo_avatar.user_id AND uo_avatar.option_key = 'avatar_url'
                                    WHERE cr.message_id = ? " . Privacy::sqlFilter('cr.user_id') . "
                                    GROUP BY cr.reaction");
        $stmt->bind_param("i", $messageId);
        $stmt->execute();
        $res = $stmt->get_result();
        
        $counts = [];
        while($row = $res->fetch_assoc()) {
            $counts[$row['reaction']] = [
                'count' => (int)$row['count'],
                'users' => $row['users_data']
            ];
        }
        
        return $counts;
    }

    private function processMessages($messages, bool $captureQuoteVersions = false) {
        if (empty($messages)) return [];
        $messages = Privacy::redactRows($messages);
        UserMention::invalidateDirectory();

        // Collect all quoted message IDs & Current IDs
        $allQuotedIds = [];
        $currentMsgIds = [];
        
        foreach ($messages as $msg) {
            $currentMsgIds[] = $msg['id'];
            if (!empty($msg['quoted_msg_ids'])) {
                $ids = json_decode($msg['quoted_msg_ids'], true);
                if (is_array($ids)) {
                    $allQuotedIds = array_merge($allQuotedIds, $ids);
                }
            }
        }
        
        // --- Reaction Fetching (Batch) ---
        $reactionsData = [];
        $myReactions = [];
        $currentUserId = $_SESSION['user_id'] ?? 0;
        
        if (!empty($currentMsgIds)) {
            $idsStr = implode(',', array_map('intval', $currentMsgIds));
            
            // 1. Counts & Users with Details
            $rQuery = "SELECT cr.message_id, cr.reaction, COUNT(*) as count,
                              GROUP_CONCAT(
                                  CONCAT_WS('|', 
                                      COALESCE(NULLIF(u.nickname, ''), u.login),
                                      COALESCE(uo_color.option_value, ''),
                                      COALESCE(uo_avatar.option_value, '')
                                  ) SEPARATOR ';;'
                              ) as users_data
                       FROM chat_reactions cr
                       LEFT JOIN users u ON cr.user_id = u.id
                       LEFT JOIN user_options uo_color ON u.id = uo_color.user_id AND uo_color.option_key = 'chat_color'
                       LEFT JOIN user_options uo_avatar ON u.id = uo_avatar.user_id AND uo_avatar.option_key = 'avatar_url'
                       WHERE cr.message_id IN ($idsStr) " . Privacy::sqlFilter('cr.user_id') . "
                       GROUP BY cr.message_id, cr.reaction";
            $rRes = $this->db->query($rQuery);
            if ($rRes) {
                while($rRow = $rRes->fetch_assoc()) {
                    $reactionsData[$rRow['message_id']][$rRow['reaction']] = [
                        'count' => (int)$rRow['count'],
                        'users' => $rRow['users_data']
                    ];
                }
            }
            
            // 2. My Reactions
            if ($currentUserId) {
                $myQuery = "SELECT message_id, reaction 
                            FROM chat_reactions 
                            WHERE message_id IN ($idsStr) AND user_id = $currentUserId";
                $myRes = $this->db->query($myQuery);
                if ($myRes) {
                    while($myRow = $myRes->fetch_assoc()) {
                        $myReactions[$myRow['message_id']][] = $myRow['reaction'];
                    }
                }
            }
        }
        
        $quotedDetails = [];
        if (!empty($allQuotedIds)) {
            $allQuotedIds = array_unique($allQuotedIds);
            // Fetch details for these messages
            // Beware of too many IDs, but usually it's small.
            $idsStr = implode(',', array_map('intval', $allQuotedIds));
            
            if ($idsStr) {
                // Fetch minimal details for quoting
                $versionFields = $captureQuoteVersions ? 'cm.edited_at, cm.conversation_revision,' : '';
                $qQuery = "SELECT cm.id, cm.user_id, $versionFields
                                  COALESCE(NULLIF(u.nickname, ''), u.login, cm.username) as username,
                                  cm.message, cm.created_at, cm.is_deleted, 
                                  uo_color.option_value as chat_color, 
                                  uo_avatar.option_value as avatar_url 
                           FROM chat_messages cm
                           LEFT JOIN users u ON cm.user_id = u.id
                           LEFT JOIN user_options uo_color ON u.id = uo_color.user_id AND uo_color.option_key = 'chat_color'
                           LEFT JOIN user_options uo_avatar ON u.id = uo_avatar.user_id AND uo_avatar.option_key = 'avatar_url'
                           WHERE cm.id IN ($idsStr)";
                $qRes = $this->db->query($qQuery);
                if ($qRes) {
                    foreach (Privacy::redactRows($qRes->fetch_all(MYSQLI_ASSOC)) as $qRow) {
                        if (!$qRow['is_deleted']) SnowballMarker::extract($qRow, false);
                        if ($captureQuoteVersions && !$qRow['is_deleted']) {
                            $qRow['interaction_source_version'] = self::interactionSourceVersion($qRow);
                        }
                        // Default color
                        if (empty($qRow['chat_color'])) $qRow['chat_color'] = '#6d2f8e';
                        
                        // Format date for quoted msg too
                         if ($qRow['created_at']) {
                            $qRow['created_at'] = gmdate('Y-m-d\TH:i:s\Z', strtotime($qRow['created_at'] . ' UTC'));
                        }
                        
                        // Handle deleted content
                        if ($qRow['is_deleted']) {
                             $qRow['message'] = '<em style="color:#999;">Сообщение удалено</em>';
                             $qRow['deleted'] = true;
                        } elseif (preg_match('/^\s*\[\[poll:(\d+)\]\]\s*$/', $qRow['message'], $pm)) {
                            // MLP-315: цитата опроса. Виджет в мини-карточку не монтируется —
                            // показываем компактную заглушку с вопросом (клик по карточке и так
                            // ведёт к оригиналу с живым виджетом). Вопрос — через владельца polls.
                            $poll = (new PollManager())->getPoll((int)$pm[1]);
                            $qRow['message'] = '📊 Опрос' . ($poll ? ': ' . htmlspecialchars($poll['question']) : '');
                        } elseif (str_contains($qRow['message'], '[[command:')) {
                            $qRow['message'] = $this->parseMarkdown(preg_replace('/\[\[command:\d+\]\]/', '[Выбор команды]', $qRow['message']));
                        } else {
                            // Parse markdown in quote too!
                            $qRow['message'] = $this->parseMarkdown($qRow['message']);
                        }
                        $quotedDetails[$qRow['id']] = $qRow;
                    }
                }
            }
        }

        foreach ($messages as &$msg) {
            if (empty($msg['is_deleted'])) {
                SnowballMarker::extract($msg, true);
                $msg['interaction_source_version'] = self::interactionSourceVersion($msg);
            }
            // Форматируем дату в ISO 8601 UTC (добавляем Z)
            if ($msg['created_at']) {
                $msg['created_at'] = gmdate('Y-m-d\TH:i:s\Z', strtotime($msg['created_at'] . ' UTC'));
            }
            if ($msg['edited_at']) {
                $msg['edited_at'] = gmdate('Y-m-d\TH:i:s\Z', strtotime($msg['edited_at'] . ' UTC'));
            } else {
                $msg['edited_at'] = null; // Явно null, если нет
            }
            if ($msg['deleted_at']) {
                $msg['deleted_at'] = gmdate('Y-m-d\TH:i:s\Z', strtotime($msg['deleted_at'] . ' UTC'));
            } else {
                $msg['deleted_at'] = null;
            }

            if (!empty($msg['is_deleted'])) {
                $msg['message'] = '<em style="color:#999;">Сообщение удалено</em>';
                // Можно добавить флаг, чтобы фронтенд знал
                $msg['deleted'] = true;
            } else {
                // Save raw message for editing BEFORE parsing
                $msg['raw_message'] = $msg['message'];
                
                // Apply Markdown Parsing here!
                // It is already htmlspecialchars()'d in DB save, so we are safe to add HTML tags.
                $msg['message'] = $this->parseMarkdown($msg['message']);
            }

            // Attach Quoted Messages
            $msg['quotes'] = [];
            if (!empty($msg['quoted_msg_ids'])) {
                $ids = json_decode($msg['quoted_msg_ids'], true);
                if (is_array($ids)) {
                    foreach ($ids as $qid) {
                        if (isset($quotedDetails[$qid])) {
                            $msg['quotes'][] = $quotedDetails[$qid];
                        }
                    }
                }
            }
            
            // Attach Reactions 
            $msg['reactions'] = $reactionsData[$msg['id']] ?? [];
            $msg['my_reactions'] = $myReactions[$msg['id']] ?? [];
        }
        return $messages;
    }

    /**
     * Автор последнего живого сообщения (MLP-260): надёжный гейт для проактива
     * бота «не писать, если последнее сообщение — моё» (проверка по контексту
     * ломалась закрепом). null — чат пуст.
     */
    public function getLastMessageAuthorId(): ?int {
        $res = $this->db->query("SELECT user_id FROM chat_messages WHERE is_deleted = 0 ORDER BY id DESC LIMIT 1");
        $row = $res ? $res->fetch_assoc() : null;
        return $row ? (int)$row['user_id'] : null;
    }

    /**
     * Время (created_at, UTC) последнего сообщения пользователя (MLP-283, AR7-3):
     * rate-лимиты бота по собственной активности. null — сообщений нет.
     */
    public function getLastMessageTimeByUser(int $userId): ?string {
        $stmt = $this->db->prepare("SELECT created_at FROM chat_messages WHERE user_id = ? ORDER BY id DESC LIMIT 1");
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        return $row ? (string)$row['created_at'] : null;
    }

    public function getMessages($limit = 50, $beforeId = null) {
        return $this->fetchMessages($limit, $beforeId, false);
    }

    /** Internal answer-path source versions, before UTC/markdown/display-name formatting. */
    public function getMessagesWithMemoryVersions($limit = 50, $beforeId = null) {
        return $this->fetchMessages($limit, $beforeId, true);
    }

    /** Internal source versions for quotations used by queued drawing jobs. */
    public function getMessagesForDrawing($limit, $beforeId, bool $captureMemoryVersion) {
        return $this->fetchMessages($limit, $beforeId, $captureMemoryVersion, true);
    }

    private function fetchMessages($limit, $beforeId, bool $captureMemoryVersion, bool $captureQuoteVersions = false) {
        $limit = (int)$limit;
        
        $sql = "SELECT cm.*, 
                 COALESCE(NULLIF(u.nickname, ''), u.login, cm.username) as username,
                 u.role, 
                 uo_color.option_value as chat_color,
                 uo_avatar.option_value as avatar_url
          FROM chat_messages cm 
          LEFT JOIN users u ON cm.user_id = u.id 
          LEFT JOIN user_options uo_color ON u.id = uo_color.user_id AND uo_color.option_key = 'chat_color'
          LEFT JOIN user_options uo_avatar ON u.id = uo_avatar.user_id AND uo_avatar.option_key = 'avatar_url'";

        $params = [];
        $types = "";

        if ($beforeId) {
            $sql .= " WHERE cm.id < ?";
            $params[] = $beforeId;
            $types .= "i";
        }

        if ($captureMemoryVersion) $sql = str_replace('SELECT cm.*,', 'SELECT cm.*, cm.username AS memory_source_username,', $sql);
        $sql .= " ORDER BY cm.id DESC LIMIT ?";
        $params[] = $limit;
        $types .= "i";
        
        $stmt = $this->db->prepare($sql);
        if ($types) {
             $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        
        $messages = [];
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                if (empty($row['chat_color'])) $row['chat_color'] = '#6d2f8e';
                if ($captureMemoryVersion) {
                    $source = $row; $source['username'] = $row['memory_source_username'];
                    SnowballMarker::extract($source, false);
                    $row['_memory_signature'] = \LLM\MemoryEpisodeBuilder::signature($source, 'chat');
                    $row['_memory_utc'] = $row['created_at'];
                    $row['_memory_revision'] = (int)($row['conversation_revision']??0);
                    unset($row['memory_source_username']);
                }
                $messages[] = $row;
            }
        }
        // Переворачиваем массив, чтобы на клиенте старые были сверху, новые снизу
        return $this->processMessages(array_reverse($messages), $captureQuoteVersions);
    }

    /**
     * Инкремент для SSE (MLP-224, R1): новые сообщения (id > $lastId) + изменённые
     * (отредактированные/удалённые) с момента $since. Хронологический порядок.
     * Форма строк идентична getMessages().
     */
    public function getMessagesAfter($lastId, $since) {
        $lastId = (int)$lastId;

        $sql = "SELECT cm.*,
                 COALESCE(NULLIF(u.nickname, ''), u.login, cm.username) as username,
                 u.role,
                 uo_color.option_value as chat_color,
                 uo_avatar.option_value as avatar_url
          FROM chat_messages cm
          LEFT JOIN users u ON cm.user_id = u.id
          LEFT JOIN user_options uo_color ON u.id = uo_color.user_id AND uo_color.option_key = 'chat_color'
          LEFT JOIN user_options uo_avatar ON u.id = uo_avatar.user_id AND uo_avatar.option_key = 'avatar_url'
          WHERE cm.id > ? OR cm.edited_at > ? OR cm.deleted_at > ?
          ORDER BY cm.id ASC";

        $stmt = $this->db->prepare($sql);
        $stmt->bind_param("iss", $lastId, $since, $since);
        $stmt->execute();
        $result = $stmt->get_result();

        $messages = [];
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                if (empty($row['chat_color'])) $row['chat_color'] = '#6d2f8e';
                $messages[] = $row;
            }
        }
        return $this->processMessages($messages);
    }

    public function getMessagesContext($messageId, $radius = 20) {
        $messageId = (int)$messageId;
        $radius = (int)$radius;
        if ($radius < 1) $radius = 1;
        if ($radius > 50) $radius = 50;

        // 1. Get Target + Radius older
        $sqlOlder = "SELECT id FROM chat_messages WHERE id <= ? ORDER BY id DESC LIMIT ?";
        // Radius + 1 (target itself)
        $limit = $radius + 1; 
        
        $stmt = $this->db->prepare($sqlOlder);
        $stmt->bind_param("ii", $messageId, $limit);
        $stmt->execute();
        $res = $stmt->get_result();
        
        $ids = [];
        while ($row = $res->fetch_assoc()) {
            $ids[] = $row['id'];
        }
        
        // 2. Get Radius newer
        $sqlNewer = "SELECT id FROM chat_messages WHERE id > ? ORDER BY id ASC LIMIT ?";
        $stmt = $this->db->prepare($sqlNewer);
        $stmt->bind_param("ii", $messageId, $radius);
        $stmt->execute();
        $res = $stmt->get_result();
        
        while ($row = $res->fetch_assoc()) {
            $ids[] = $row['id'];
        }
        
        if (empty($ids)) return [];
        
        // 3. Fetch full data for these IDs
        $idsStr = implode(',', $ids);
        
        $sqlFull = "SELECT cm.*, 
                 COALESCE(NULLIF(u.nickname, ''), u.login, cm.username) as username,
                 u.role, 
                 uo_color.option_value as chat_color,
                 uo_avatar.option_value as avatar_url
          FROM chat_messages cm 
          LEFT JOIN users u ON cm.user_id = u.id 
          LEFT JOIN user_options uo_color ON u.id = uo_color.user_id AND uo_color.option_key = 'chat_color'
          LEFT JOIN user_options uo_avatar ON u.id = uo_avatar.user_id AND uo_avatar.option_key = 'avatar_url'
          WHERE cm.id IN ($idsStr)
          ORDER BY cm.id ASC";
          
        $res = $this->db->query($sqlFull);
        $finalMessages = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                if (empty($row['chat_color'])) $row['chat_color'] = '#6d2f8e';
                $finalMessages[] = $row;
            }
        }

        return $this->processMessages($finalMessages);
    }

    /**
     * Живые сообщения после id (MLP-314, гейт и батч автописи памяти).
     * Отличается от getMessagesAfter(): только живые (без правок/удалённых как события),
     * с LIMIT, сырые поля без processMessages. Поле text = chat_messages.message как хранится
     * (htmlspecialchars-экранированный текст; декодирование — на потребителе).
     */
    public function getLiveMessagesSince(int $afterId, int $limit = 200): array {
        $limit = max(1, min(500, $limit));
        $stmt = $this->db->prepare(
            "SELECT cm.id, cm.user_id,
                    COALESCE(NULLIF(u.nickname, ''), u.login, cm.username) AS username,
                    " . SnowballMarker::visibleSql(true) . " AS text, cm.created_at, cm.edited_at, cm.conversation_revision
             FROM chat_messages cm
             LEFT JOIN users u ON cm.user_id = u.id
             WHERE cm.id > ? AND cm.is_deleted = 0 " . Privacy::sqlFilter('cm.user_id') . "
             ORDER BY cm.id ASC
             LIMIT ?"
        );
        $stmt->bind_param('ii', $afterId, $limit);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Реплики пользователя за последние $hours часов (MLP-325, /штош): id, message (как хранится,
     * htmlspecialchars), created_at (UTC) — в хронологическом порядке, самые свежие $limit.
     * Удалённые не отдаются.
     */
    public function getUserMessagesSince(int $userId, int $hours, int $limit = 500): array {
        if (Privacy::isWithdrawn($userId)) return [];
        $hours = max(1, $hours);
        $limit = max(1, min(2000, $limit));
        $stmt = $this->db->prepare(
            "SELECT id, " . SnowballMarker::visibleSql() . " AS message, created_at FROM chat_messages
             WHERE user_id = ? AND is_deleted = 0 AND created_at > UTC_TIMESTAMP() - INTERVAL ? HOUR
             ORDER BY id DESC LIMIT ?"
        );
        $stmt->bind_param('iii', $userId, $hours, $limit);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        return array_reverse($rows);
    }

    /** Visible bot messages containing a possible address, newest first, read in bounded pages. */
    public function recentAddressCandidates(int $botId, int $hours): \Generator {
        $before = PHP_INT_MAX;
        $stmt = $this->db->prepare(
            "SELECT id, " . SnowballMarker::visibleSql() . " AS message, created_at FROM chat_messages
             WHERE user_id = ? AND is_deleted = 0 AND id < ?
               AND created_at > UTC_TIMESTAMP() - INTERVAL ? HOUR AND message LIKE '%@%'
             ORDER BY id DESC LIMIT 64"
        );
        do {
            $stmt->execute([$botId, $before, $hours]);
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            foreach ($rows as $row) {
                $before = (int)$row['id'];
                yield $row;
            }
        } while (count($rows) === 64);
    }

    /**
     * Первая и последняя реплика каждого пользователя за $hours часов (MLP-331, строка присутствия):
     * [user_id => ['first' => ts, 'last' => ts]] (UTC timestamp). Кого нет в ответе — реплик не было.
     */
    public function getActivityByUsers(array $userIds, int $hours = 24): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn($i) => $i > 0)));
        if (!$ids) {
            return [];
        }
        $in = implode(',', $ids);
        $hours = max(1, $hours);
        $stmt = $this->db->prepare(
            "SELECT user_id, MIN(created_at) AS first_at, MAX(created_at) AS last_at FROM chat_messages
             WHERE is_deleted = 0 AND user_id IN ($in) AND created_at > UTC_TIMESTAMP() - INTERVAL ? HOUR
             GROUP BY user_id"
        );
        $stmt->bind_param('i', $hours);
        $stmt->execute();
        $res = $stmt->get_result();
        $out = [];
        while ($row = $res->fetch_assoc()) {
            $out[(int)$row['user_id']] = [
                'first' => strtotime($row['first_at'] . ' UTC') ?: 0,
                'last'  => strtotime($row['last_at'] . ' UTC') ?: 0,
            ];
        }
        return $out;
    }

    /** Публиковал ли бот рисунок (markdown-картинку из /upload/lyra/) начиная с $sinceUtc (MLP-344, дедуп рисунков). */
    public function botPostedImageSince(string $sinceUtc, int $botId): bool {
        if ($botId <= 0) return false;
        $stmt = $this->db->prepare(
            "SELECT 1 FROM chat_messages WHERE user_id = ? AND is_deleted = 0 AND created_at >= ? AND message LIKE '%/upload/lyra/%' LIMIT 1"
        );
        $stmt->bind_param('is', $botId, $sinceUtc);
        $stmt->execute();
        return $stmt->get_result()->num_rows > 0;
    }
    /** Caller must hold a transaction. Bindings: id, user_id, optional version/marker. */
    public function lockInteractionMessages(array $bindings): array {
        if (\Infra\Transaction::depth($this->db) < 1) {
            throw new \RuntimeException('Interaction guards require a transaction');
        }
        usort($bindings, static fn($a, $b) => $a['id'] <=> $b['id']);
        $result = [];
        foreach ($bindings as $binding) {
            $id = (int)($binding['id'] ?? 0);
            $stmt = $this->db->prepare('SELECT * FROM chat_messages WHERE id=? FOR UPDATE');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            if (!$row || !empty($row['is_deleted']) || (int)$row['user_id'] !== (int)$binding['user_id']) {
                throw new \Core\UserError('Исходная команда недоступна. Повтори команду.');
            }
            SnowballMarker::extract($row, false);
            $row['raw_message'] = $row['message'];
            $row['interaction_source_version'] = self::interactionSourceVersion($row);
            $version = self::interactionSourceVersion($row, $binding['version_encoding'] ?? 'storage_v2');
            if (isset($binding['version']) && !hash_equals($binding['version'], $version)
                || isset($binding['marker']) && !str_contains($row['raw_message'], $binding['marker'])) {
                throw new \Core\UserError('Исходная команда недоступна. Повтори команду.');
            }
            $result[$id] = $row;
        }
        return $result;
    }

    /** Owns a short transaction; guard/bind callbacks perform DB work only, transport follows commit. */
    public function addInteractionMessageGuarded(int $botId, string $username, string $text,
        array $quotes, callable $guard, callable $bind, bool $deferTransport = false, ?int $snowballTarget = null): int {
        if (\Infra\Transaction::depth($this->db) !== 0) {
            throw new \RuntimeException('Guarded publication must own its transaction');
        }
        $text = htmlspecialchars(SnowballMarker::strip($text), ENT_QUOTES, 'UTF-8');
        if ($text === '') throw new \RuntimeException('Empty interaction reply');
        if ($snowballTarget !== null) {
            if (!SnowballMarker::isBot($botId)) throw new \RuntimeException('Invalid snowball author');
            $text .= SnowballMarker::marker($snowballTarget);
        }
        $id = \Infra\Transaction::run($this->db, function () use ($botId, $username, $text, $quotes, $guard, $bind) {
            $guard();
            $this->assertCanSend($botId);
            $quotedJson = json_encode(array_values(array_unique(array_map('intval', $quotes))), JSON_THROW_ON_ERROR);
            $stmt = $this->db->prepare('INSERT INTO chat_messages (user_id,username,message,created_at,quoted_msg_ids) VALUES (?,?,?,UTC_TIMESTAMP(),?)');
            $stmt->bind_param('isss', $botId, $username, $text, $quotedJson);
            $stmt->execute();
            $id = (int)$stmt->insert_id;
            $bind($id);
            return $id;
        });
        if (!$deferTransport) $this->publishInteractionMessage($id);
        return $id;
    }

    /** Invoke after releasing interaction locks. SSE reads the already committed row. */
    public function publishInteractionMessage(int $id): void {
        if (\Infra\Transaction::depth($this->db) !== 0) throw new \RuntimeException('Publication requires commit');
        $message = $this->getMessageById($id);
        if ($message) { $message['type'] = 'message'; $this->broadcast($message); }
    }

    /** Stored HTML without snowball metadata and one UTC timestamp form; legacy encodings are origin-specific. */
    public static function interactionSourceVersion(array $message, string $encoding = 'storage_v2'): string
    {
        $text = (string)($message['raw_message'] ?? $message['message'] ?? '');
        $edited = $message['edited_at'] ?? null;
        $sqlTime = self::interactionEditedAt($edited);
        if ($encoding === 'getter_read_v1') {
            $edited = $sqlTime === '' ? '' : str_replace(' ', 'T', $sqlTime) . 'Z';
        } elseif ($encoding === 'lock_decoded_v1') {
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $edited = $sqlTime;
        } elseif ($encoding === 'storage_v2') {
            $edited = $sqlTime;
        } else {
            throw new \RuntimeException('Unknown interaction version encoding');
        }
        return hash('sha256', $text . '|' . $edited);
    }

    private static function interactionEditedAt(mixed $edited): string
    {
        if ($edited === null) return '';
        if (!is_string($edited) || !preg_match('/^\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}:\d{2}|T\d{2}:\d{2}:\d{2}Z)$/D', $edited)) {
            throw new \RuntimeException('Invalid interaction edit timestamp');
        }
        $sql = str_replace(['T', 'Z'], [' ', ''], $edited);
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $sql, new \DateTimeZone('UTC'));
        if (!$time || $time->format('Y-m-d H:i:s') !== $sql) throw new \RuntimeException('Invalid interaction edit timestamp');
        return $sql;
    }
    /** Bounded public, nondeleted evidence for a past viewing window; never current chat. */
    public function getAnnouncementEvidence(string $fromUtc, string $toUtc, int $limit = 180): array {
        $limit = max(1, min(180, $limit));
        $stmt = $this->db->prepare('SELECT cm.id,cm.user_id,COALESCE(NULLIF(u.nickname,""),u.login,cm.username) AS username,LEFT(' . SnowballMarker::visibleSql(true) . ',1200) AS message,cm.created_at FROM chat_messages cm LEFT JOIN users u ON u.id=cm.user_id WHERE cm.is_deleted=0 ' . Privacy::sqlFilter('cm.user_id') . ' AND cm.created_at>=? AND cm.created_at<? ORDER BY cm.id DESC LIMIT ?');
        $stmt->bind_param('ssi', $fromUtc, $toUtc, $limit);
        $stmt->execute();
        return array_reverse($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
    }

    public function latestMessageId(): int {
        return (int)$this->db->query('SELECT COALESCE(MAX(id),0) AS id FROM chat_messages')->fetch_assoc()['id'];
    }

    public function publishPrivacyChange(int $userId): void {
        $this->broadcast(['type'=>'privacy_changed','user_id'=>$userId]);
    }


    public function eraseUserData(int $userId): void {
        \Infra\Transaction::run($this->db, function () use ($userId) {
            (new MemoryEpisodeManager($this->db))->eraseUser($userId);
            foreach (['UPDATE chat_messages SET user_id=NULL,username=\'Удалённый пользователь\',message=\'\',quoted_msg_ids=NULL,is_deleted=1,is_pinned=0,deleted_at=UTC_TIMESTAMP(),edited_at=UTC_TIMESTAMP(),conversation_revision=conversation_revision+1 WHERE user_id=?','DELETE FROM chat_reactions WHERE user_id=?'] as $sql) {
                $stmt=$this->db->prepare($sql);$values=array_fill(0,substr_count($sql,"?"),$userId);
                $stmt->bind_param(str_repeat("i",count($values)),...$values);$stmt->execute();
            }
        });
    }

    public function privacyExport(int $userId): array {
        $stmt=$this->db->prepare('SELECT id,username,message FROM chat_messages WHERE user_id=?');$stmt->bind_param('i',$userId);$stmt->execute();
        $out=['message_ids'=>[],'aliases'=>[],'files'=>[]];
        $stmt->bind_result($messageId,$username,$message);
        while($stmt->fetch()){
            $out['message_ids'][]=(int)$messageId;$out['aliases'][$username]=$username;
            preg_match_all('~/upload/(?:avatars|chat)/[a-zA-Z0-9_.-]+~',html_entity_decode($message),$matches);
            $out['files']=array_merge($out['files'],$matches[0]);
        }
        $stmt->close();$out['aliases']=array_values($out['aliases']);$out['files']=array_values(array_unique($out['files']));
        return $out;
    }
    public function privacySources(array $ids): array {
        $ids=array_values(array_unique(array_filter(array_map('intval',$ids))));if(!$ids)return [];
        return $this->db->query('SELECT id,user_id,username FROM chat_messages WHERE id IN ('.implode(',',$ids).')')->fetch_all(MYSQLI_ASSOC);
    }
    public function touchPrivacy(int $userId): void {
        $stmt=$this->db->prepare('UPDATE chat_messages SET edited_at=UTC_TIMESTAMP() WHERE user_id=?');$stmt->bind_param('i',$userId);$stmt->execute();
    }

    /** Raw source rows for the background indexer; eligibility is checked before indexing. */
    public function memorySourceRows(?array $ids = null, bool $lock = false): array {
        $where = '';
        if ($ids !== null) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            if (!$ids) return [];
            $where = ' WHERE id IN (' . implode(',', $ids) . ')';
        }
        return $this->db->query('SELECT chat_messages.*, ' . SnowballMarker::visibleSql() . ' AS message FROM chat_messages' . $where . ' ORDER BY id' . ($lock ? ' FOR UPDATE' : ''))->fetch_all(MYSQLI_ASSOC);
    }

    /** Prefix candidates are confirmed by PHP stem equality before IDs leave the owner. */
    public function memoryRecallTopicMasks(array $roots, array $weights, callable $confirm): array {
        $roots=array_slice(array_values($roots),0,12);if(!$roots)return [];
        $parts=[];$values=[];$types='';
        foreach($roots as$root){$parts[]='IF(message LIKE ?,?,0)';$values[]='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$root).'%';$values[]=(float)($weights[$root]??1.0);$types.='sd';}
        $stmt=$this->db->prepare('SELECT id,message,('.implode('+',$parts).') AS candidate_score FROM (SELECT id,'.SnowballMarker::visibleSql().' AS message FROM chat_messages WHERE is_deleted=0) visible_chat HAVING candidate_score>0 ORDER BY candidate_score DESC,id DESC LIMIT 80');
        $stmt->bind_param($types,...$values);$stmt->execute();$masks=[];
        foreach($stmt->get_result()->fetch_all(MYSQLI_ASSOC)as$row){$mask=(int)$confirm($row['message'],$roots);if($mask)$masks[(int)$row['id']]=$mask;}
        $scores=[];foreach($masks as$id=>$mask){$scores[$id]=0.0;foreach($roots as$i=>$root)if($mask&(1<<$i))$scores[$id]+=(float)($weights[$root]??1.0);}
        uksort($masks,static fn($a,$b)=>($scores[$b]<=>$scores[$a])?:($b<=>$a));return array_slice($masks,0,40,true);
    }

    /** One bounded lexical predicate; only IDs leave this candidate stage. */
    public function memoryRecallIds(string $term, array $required = []): array {
        if($term==='')return [];
        $terms=array_slice(array_values(array_unique(array_merge([$term],$required))),0,12);
        $values=[];$conditions=[];
        foreach($terms as$word){
            $word=mb_substr($word,0,80);$values[]='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$word).'%';
            if(!$required){$conditions[]='message LIKE ?';continue;}
            $values[]='(^|[^[:alnum:]_])'.preg_quote($word,'~').(str_contains($word,'-')?'([^[:alnum:]_-]|$)':'');
            $conditions[]="(message LIKE ? AND REGEXP_LIKE(REPLACE(REPLACE(message,'ё','е'),'Ё','Е'),?))";
        }
        $where=implode(' AND ',$conditions);
        $stmt=$this->db->prepare('SELECT id FROM (SELECT id,'.SnowballMarker::visibleSql().' AS message FROM chat_messages WHERE is_deleted=0) visible_chat WHERE '.$where.' ORDER BY id DESC LIMIT 40');
        $stmt->bind_param(str_repeat('s',count($values)),...$values);$stmt->execute();return array_map('intval',array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC),'id'));
    }

    /** Bounded source window; raw rows stay inside memory composition. */
    public function conversationMemoryRows(int $since, bool $lock = false): array {
        $date = gmdate('Y-m-d H:i:s', $since);
        $stmt = $this->db->prepare('SELECT chat_messages.*, ' . SnowballMarker::visibleSql() . ' AS message FROM chat_messages WHERE created_at>=? ORDER BY created_at,id LIMIT 5001' . ($lock ? ' FOR UPDATE NOWAIT' : ''));
        $stmt->bind_param('s', $date); $stmt->execute();
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }

    /** Count all live messages after this bot's last drawing, excluding only its own images. */
    public function hasMessagesSinceLastDrawing(int $botId, int $minimum): bool {
        $drawing='!\\[[^\\]]*\\]\\(/upload/lyra/[a-zA-Z0-9_.-]+\\)';
        $stmt=$this->db->prepare("SELECT id FROM chat_messages WHERE user_id=? AND is_deleted=0
            AND REGEXP_LIKE(message,?,'c') ORDER BY id DESC LIMIT 1");
        $stmt->bind_param('is',$botId,$drawing);$stmt->execute();
        $row=$stmt->get_result()->fetch_assoc();
        if (!$row) return true;
        $id=(int)$row['id'];$minimum=max(1,$minimum);
        // Participant images count as messages; only this bot's pictures are excluded.
        $image='!\\[[^\\]]*\\]\\((https?://|/)[^)[:space:]]+\\)|https?://[^[:space:]<>]+[.](jpg|jpeg|png|gif|webp)([?][^[:space:]<>]*)?($|[[:space:]])';
        $stmt=$this->db->prepare("SELECT id FROM chat_messages WHERE id>? AND is_deleted=0
            AND (user_id IS NULL OR user_id<>? OR NOT REGEXP_LIKE(message,?,'i')) ORDER BY id LIMIT ?");
        $stmt->bind_param('iisi',$id,$botId,$image,$minimum);$stmt->execute();
        return $stmt->get_result()->num_rows >= $minimum;
    }

    /** Recent visible bot drawings, regardless of automatic/manual origin; captions are data. */
    public function recentBotDrawings(int $botId): array {
        $stmt = $this->db->prepare("SELECT id," . SnowballMarker::visibleSql() . " AS message FROM chat_messages WHERE user_id=? AND is_deleted=0 AND message LIKE '%](/upload/lyra/%' ORDER BY id DESC LIMIT 5");
        $stmt->bind_param('i', $botId);
        $stmt->execute();
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }
}
