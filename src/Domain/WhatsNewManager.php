<?php

namespace Domain;

use Infra\Database;
use Infra\Transaction;

final class WhatsNewManager
{
    private \mysqli $db;

    public function __construct(?\mysqli $db = null)
    {
        $this->db = $db ?? Database::getInstance()->getConnection();
    }

    public static function requiredTerms(string $body): array
    {
        preg_match_all('/«([^«»\r\n]+)»/u', $body, $matches);
        $terms = [];
        foreach ($matches[1] as $text) {
            $term = preg_replace('/^[\s\x{FEFF}]+|[\s\x{FEFF}]+$/u', '', $text);
            if ($term !== '') {
                $terms[] = $term;
            }
        }
        return array_values(array_unique($terms));
    }

    public function adminEntries(string $audience): array
    {
        return $this->db->execute_query(
            'SELECT id,title,released_at,is_published,revision,announcement_state,announced_at,announcement_error,
                    released_at<=UTC_TIMESTAMP() AS released FROM whats_new_entries
             WHERE audience=? ORDER BY released_at DESC,id DESC', [$audience]
        )->fetch_all(MYSQLI_ASSOC);
    }

    public function adminEntry(int $id): ?array
    {
        $row = $this->db->execute_query('SELECT * FROM whats_new_entries WHERE id=?', [$id])->fetch_assoc();
        return self::decodeRow($row);
    }

    public function recentPublic(): array
    {
        return $this->db->query(
            "SELECT id,title,list_line,released_at,revision FROM whats_new_entries
             WHERE audience='viewer' AND is_published=1
               AND released_at BETWEEN UTC_TIMESTAMP() - INTERVAL 30 DAY AND UTC_TIMESTAMP()
             ORDER BY released_at DESC,id DESC"
        )->fetch_all(MYSQLI_ASSOC);
    }

    /** Verify that each prepared line still describes the published revision. */
    public function revisionsVisible(array $revisions): bool
    {
        if (!$revisions) return true;
        $ids = array_keys($revisions);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->db->execute_query(
            "SELECT id,revision FROM whats_new_entries WHERE id IN ($marks)
             AND audience='viewer' AND is_published=1 AND released_at<=UTC_TIMESTAMP() ORDER BY id FOR SHARE", $ids
        )->fetch_all(MYSQLI_ASSOC);
        foreach ($rows as $row) {
            if ((int)$row['revision'] !== (int)$revisions[$row['id']]) return false;
        }
        return count($rows) === count($ids);
    }

    public function publicTopics(): array
    {
        $rows = $this->db->query(
            "SELECT id,title,list_line,aliases,revision FROM whats_new_entries
             WHERE audience='viewer' AND is_published=1 AND released_at<=UTC_TIMESTAMP() ORDER BY id"
        )->fetch_all(MYSQLI_ASSOC);
        return array_map(self::decodeRow(...), $rows);
    }

    public function publicById(int $id): ?array
    {
        $row = $this->db->execute_query(
            "SELECT id,title,list_line,body,aliases,released_at,revision FROM whats_new_entries
             WHERE id=? AND audience='viewer' AND is_published=1 AND released_at<=UTC_TIMESTAMP()", [$id]
        )->fetch_assoc();
        return self::decodeRow($row);
    }

    private static function decodeRow(?array $row): ?array
    {
        if ($row !== null) {
            $row['aliases'] = json_decode($row['aliases'], true, 512, JSON_THROW_ON_ERROR);
        }
        return $row;
    }

    public function save(array $fields, int $id = 0, int $revision = 0): int
    {
        $entry = self::normalize($fields);
        if ($id === 0 && $revision === 0) {
            return $this->insert($entry, null);
        }

        $current = $this->currentRevision($id, $revision);
        if ($current['audience'] !== $entry['audience']) {
            throw new \InvalidArgumentException('Нельзя перенести справку в другой раздел.');
        }
        if ($current['is_published']) {
            self::requireComplete($entry);
        }
        $this->updateRevision(
            'UPDATE whats_new_entries SET title=?,list_line=?,body=?,aliases=?,ticket=?,released_at=?,revision=revision+1
             WHERE id=? AND revision=?',
            [$entry['title'], $entry['list_line'], $entry['body'], $entry['aliases'], $entry['ticket'], $entry['released_at'], $id, $revision]
        );
        return $id;
    }

    public function setPublished(int $id, int $revision, bool $published): void
    {
        $entry = $this->currentRevision($id, $revision);
        if ($entry['audience'] !== 'viewer') {
            throw new \InvalidArgumentException('Публиковать можно только справки для зрителей.');
        }
        if ($published) {
            self::requireComplete($entry);
        }
        $this->updateRevision(
            'UPDATE whats_new_entries SET is_published=?,revision=revision+1 WHERE id=? AND revision=?',
            [(int)$published, $id, $revision]
        );
    }

    private function currentRevision(int $id, int $revision): array
    {
        $entry = $this->adminEntry($id);
        if (!$entry || (int)$entry['revision'] !== $revision) {
            throw self::stale();
        }
        return $entry;
    }

    private function updateRevision(string $sql, array $args): void
    {
        $this->db->execute_query($sql, $args);
        if ($this->db->affected_rows !== 1) {
            throw self::stale();
        }
    }

    private static function stale(): \DomainException
    {
        return new \DomainException('Справка уже изменилась. Обнови страницу и проверь правки.', 409);
    }

    private static function requireComplete(array $entry): void
    {
        if ($entry['title'] === '' || $entry['list_line'] === '' || $entry['body'] === '' || !$entry['released_at']) {
            throw new \InvalidArgumentException('Для публикации заполни название, строку списка, полный текст и дату выпуска.');
        }
    }

    private static function normalize(array $fields): array
    {
        $audience = $fields['audience'] ?? '';
        if (!in_array($audience, ['viewer', 'admin'], true)) {
            throw new \InvalidArgumentException('Выбери раздел справочника.');
        }
        foreach (['title', 'list_line', 'body', 'ticket', 'released_at'] as $key) {
            $value = $fields[$key] ?? '';
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
                throw new \InvalidArgumentException('Некорректный формат поля справки.');
            }
            $fields[$key] = trim($value);
        }
        if ($fields['title'] === '' || mb_strlen($fields['title']) > 200) {
            throw new \InvalidArgumentException('Введи название длиной до 200 символов.');
        }
        $listLine = $audience === 'viewer' ? $fields['list_line'] : '';
        if (mb_strlen($listLine) > 255 || mb_strlen($fields['ticket']) > 80) {
            throw new \InvalidArgumentException('Строка списка вмещает до 255 символов, поле задачи — до 80.');
        }
        if (strlen($fields['body']) > 16777215) {
            throw new \InvalidArgumentException('Полный текст превышает размер поля справки.');
        }
        $aliases = $audience === 'viewer' ? ($fields['aliases'] ?? []) : [];
        if (is_string($aliases)) {
            $aliases = preg_split('/[,\r\n]+/', $aliases);
        }
        if (!is_array($aliases) || !array_is_list($aliases)) {
            throw new \InvalidArgumentException('Некорректный список синонимов.');
        }
        $words = [];
        foreach ($aliases as $alias) {
            if (!is_string($alias) || !mb_check_encoding($alias, 'UTF-8')) {
                throw new \InvalidArgumentException('Синоним должен быть текстом.');
            }
            $alias = trim($alias);
            if ($alias !== '') {
                $words[] = $alias;
            }
        }
        return [
            'audience' => $audience,
            'title' => $fields['title'],
            'list_line' => $listLine,
            'body' => $fields['body'],
            'aliases' => json_encode(array_values(array_unique($words)), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'ticket' => $fields['ticket'],
            'released_at' => self::releaseDate($fields['released_at']),
        ];
    }

    private static function releaseDate(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        if (!preg_match('/\A([1-9]\d{3})-(\d{2})-(\d{2})(?:[T ]([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?)?\z/', $value, $parts)
            || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
            throw new \InvalidArgumentException('Проверь дату и время выпуска (UTC).');
        }
        return substr($value, 0, 10).' '.($parts[4] ?? '00').':'.($parts[5] ?? '00').':'.($parts[6] ?? '00');
    }

    private function insert(array $entry, ?string $draftKey): int
    {
        $this->db->execute_query(
            'INSERT INTO whats_new_entries (audience,title,list_line,body,aliases,ticket,released_at,draft_key)
             VALUES (?,?,?,?,?,?,?,?)',
            [$entry['audience'], $entry['title'], $entry['list_line'], $entry['body'], $entry['aliases'], $entry['ticket'], $entry['released_at'], $draftKey]
        );
        return (int)$this->db->insert_id;
    }

    /** Ключ принадлежит файлу и сохраняется после правок его текста в панели. */
    private function missingDraftFiles(): array
    {
        $added = $this->db->query('SELECT draft_key FROM whats_new_entries WHERE draft_key IS NOT NULL')->fetch_all(MYSQLI_ASSOC);
        $files = [];
        foreach (glob(__DIR__.'/WhatsNewDrafts/*.json') as $path) {
            $key = basename($path, '.json');
            if (strlen($key) > 100 || !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $key)) {
                throw new \UnexpectedValueException('Некорректное имя файла поставочной справки.');
            }
            $files[$key] = $path;
        }
        return array_diff_key($files, array_column($added, 'draft_key', 'draft_key'));
    }

    public function missingDraftCount(): int
    {
        return count($this->missingDraftFiles());
    }

    public function importDrafts(): int
    {
        $drafts = [];
        foreach ($this->missingDraftFiles() as $key => $path) {
            $entry = self::normalize(json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR));
            $entry['draft_key'] = $key;
            $drafts[] = $entry;
        }
        usort($drafts, static fn($a, $b) =>
            [$a['audience'] === 'admin', $a['released_at'], $a['draft_key']] <=> [$b['audience'] === 'admin', $b['released_at'], $b['draft_key']]);
        return Transaction::run($this->db, function () use ($drafts) {
            $added = 0;
            foreach ($drafts as $entry) {
                try {
                    $this->insert($entry, $entry['draft_key']);
                    $added++;
                } catch (\mysqli_sql_exception $error) {
                    // Уникальный ключ закрывает гонку двух загрузок одного файла.
                    if ($error->getCode() !== 1062) {
                        throw $error;
                    }
                }
            }
            return $added;
        });
    }
}
