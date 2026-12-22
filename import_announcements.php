<?php
/** Import a local JSON list of {text,due_at,expires_at?,image?} as unapproved drafts. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/autoload.php';

use Domain\AnnouncementStore;
use Domain\ManualAnnouncement;
use Infra\AnnouncementImage;
use Infra\Database;
use Infra\Transaction;

$staged = [];
$line = 0;
try {
    $args = [];
    $remaining = array_slice($argv, 1);
    while ($remaining) {
        $flag = array_shift($remaining);
        if (!in_array($flag, ['--file','--apply','--dry-run'], true) || isset($args[$flag])) {
            throw new InvalidArgumentException('Некорректный или повторный параметр.');
        }
        $args[$flag] = $flag === '--file' ? array_shift($remaining) : true;
    }
    $apply = isset($args['--apply']);
    $file = $args['--file'] ?? '';
    if ($file === '' || str_starts_with($file, '--') || ($apply && isset($args['--dry-run']))) {
        throw new InvalidArgumentException('php import_announcements.php --file manifest.json [--dry-run|--apply]');
    }
    $manifest = realpath($file);
    if (!$manifest || !is_file($manifest) || !($json = @file_get_contents($manifest, false, null, 0, 1048577)) || strlen($json) > 1048576) {
        throw new InvalidArgumentException('Нужен локальный JSON-файл до 1 МБ.');
    }
    $entries = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($entries) || !array_is_list($entries) || !$entries) {
        throw new InvalidArgumentException('Нужен непустой массив постов.');
    }

    $drafts = [];
    if ($apply) $db = Database::getInstance()->getConnection();
    foreach ($entries as $i=>$row) {
        $line = $i + 1;
        if (!is_array($row) || !isset($row['text'], $row['due_at'])
            || array_diff(array_keys($row), ['text','due_at','expires_at','image'])
            || array_filter($row, static fn($v)=>!is_string($v))) {
            throw new InvalidArgumentException('Укажи text и due_at. Допустимые дополнительные поля — expires_at и image.');
        }
        $image = $row['image'] ?? '';
        $expires = $row['expires_at'] ?? '';
        // Identity is independent of JSON formatting, row order and random output filenames.
        $key = json_encode([$row['text'], $row['due_at'], $expires, $image], JSON_THROW_ON_ERROR);
        $runId = 'manual:'.substr(hash('sha256', $key), 0, 16);
        if (isset($drafts[$runId])) continue;

        $photo = null;
        if ($image !== '') {
            $path = str_starts_with($image, '/') ? $image : dirname($manifest).'/'.$image;
            $photo = AnnouncementImage::fromFile($path, $apply);
            if ($apply) $staged[$runId] = $photo;
        }
        $drafts[$runId] = ManualAnnouncement::parse([
            'caption'=>$row['text'], 'text_mode'=>'manual', 'image_mode'=>$photo ? 'upload' : 'none',
            'due_at'=>$row['due_at'], 'expires_at'=>$expires,
        ], 0, null, $photo);
    }
    $line = 0;
    $report = ['status'=>'dry-run', 'total'=>count($entries), 'created'=>0];
    if ($apply) {
        $store = new AnnouncementStore($db);
        if (!(int)$db->query("SELECT GET_LOCK('telegram_announcements',5) AS ok")->fetch_assoc()['ok']) {
            throw new InvalidArgumentException('Анонсы сейчас обрабатываются. Повтори импорт позже.');
        }
        try {
            $created = Transaction::run($db, static function () use ($drafts, $store): array {
                $ids = [];
                foreach ($drafts as $runId=>$draft) {
                    $id = $store->saveManual($draft, runId:$runId);
                    if ($id) $ids[$runId] = $id;
                }
                return $ids;
            });
            $staged = array_diff_key($staged, $created);
        } finally {
            $db->query("DO RELEASE_LOCK('telegram_announcements')");
        }
        $report['status'] = 'applied';
        $report['created'] = count($created);
        $report['skipped'] = count($entries) - count($created);
        $report['revision_ids'] = array_values($created);
    }
} catch (Throwable $error) {
    $reason = match (true) {
        $error instanceof InvalidArgumentException => $error->getMessage(),
        $error instanceof JsonException => 'Некорректный JSON.',
        default => 'Ошибка импорта. Проверь миграции, доступ к БД и каталогу картинок.',
    };
    $report = ['status'=>'error', 'row'=>$line, 'reason'=>$reason];
} finally {
    foreach ($staged as $photo) AnnouncementImage::discard($photo);
}
echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
exit($report['status'] === 'error' ? 1 : 0);
