<?php
use Infra\AnnouncementImage;

require_once __DIR__.'/integration_helpers.php';
if ((it_config()['db']['host'] ?? '') !== 'db') it_skip('requires isolated Docker database');
$db = it_require_db();
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir().'/ann535_'.bin2hex(random_bytes(8));
mkdir($tmp, 0700);
$marker = basename($tmp);
$future = new DateTimeImmutable('+5 days', new DateTimeZone('Europe/Moscow'));
$posts = [
    ['text'=>$marker.' A', 'image'=>'photo.png', 'due_at'=>$future->format('Y-m-d\TH:i')],
    ['text'=>$marker.' B', 'due_at'=>$future->modify('+1 hour')->format('Y-m-d\TH:i'),
     'expires_at'=>$future->modify('+3 hours')->format('Y-m-d\TH:i')],
];
$rows = static function () use ($db, $posts): array {
    return $db->execute_query('SELECT c.id,c.run_id,c.stream_number,p.kind,p.due_at,p.expires_at,r.caption,r.image_path,r.state,r.approved_at
        FROM telegram_announcement_campaigns c JOIN telegram_announcement_posts p ON p.campaign_id=c.id
        JOIN telegram_announcement_revisions r ON r.id=p.current_revision WHERE r.caption IN (?,?) ORDER BY r.caption',
        array_column($posts, 'text'))->fetch_all(MYSQLI_ASSOC);
};
$import = static function (array $entries, string ...$args) use ($root, $tmp): array {
    file_put_contents($tmp.'/batch.json', json_encode($entries, JSON_THROW_ON_ERROR));
    $p = proc_open([PHP_BINARY,$root.'/import_announcements.php','--file',$tmp.'/batch.json',...$args],
        [1=>['pipe','w'],2=>['pipe','w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($p);
    check($err === '', 'CLI runs without PHP diagnostics');
    return [$code, json_decode($out, true, 16, JSON_THROW_ON_ERROR)];
};
$photos = static fn()=>glob($root.'/upload/lyra/manual_*.jpg') ?: [];
$before = $photos();
try {
    imagepng(imagecreatetruecolor(16, 16), $tmp.'/photo.png');
    [$code, $report] = $import($posts);
    check($code === 0 && $report['status'] === 'dry-run' && $report['total'] === 2, 'dry-run is the default');
    check(!$rows() && $photos() === $before, 'dry-run writes no campaigns or images');
    foreach (['image'=>'https://invalid.example/file', 'due_at'=>'invalid', 'approve'=>true, 'text'=>'   '] as $key=>$value) {
        $bad = $posts;
        $bad[1][$key] = $value;
        [$code, $report] = $import($bad, '--apply');
        check($code !== 0 && $report['status'] === 'error' && !$rows() && $photos() === $before, "invalid $key leaves no partial batch");
    }
    check($import($posts, '--dry-run', '--apply')[0] !== 0 && !$rows(), 'contradictory arguments never apply');
    $db->query("SELECT GET_LOCK('telegram_announcements',0)");
    try {
        [$code, $report] = $import($posts, '--apply');
        check($code!==0 && !$rows() && $photos()===$before,'destination change lock blocks import and discards staged images');
    } finally {
        $db->query("DO RELEASE_LOCK('telegram_announcements')");
    }
    [$code, $report] = $import($posts, '--apply');
    $saved = $rows();
    check($code === 0 && $report['created'] === 2 && count($saved) === 2, 'apply creates both drafts');
    foreach ($saved as $i=>$post) {
        check(preg_match('/^manual:[0-9a-f]{16}$/D', $post['run_id']) && $post['stream_number'] === null && $post['kind'] === 'manual', 'manual campaign has no number');
        check($post['state'] === 'preview_pending' && $post['approved_at'] === null, 'no implicit approval');
        check($post['caption'] === $posts[$i]['text'] && $post['due_at'] === gmdate('Y-m-d H:i:00', $future->getTimestamp()+3600*$i), 'text and Moscow publication time');
        check($post['expires_at'] === gmdate('Y-m-d H:i:00', $future->getTimestamp()+($i ? 3 : 24)*3600), 'explicit or default expiry');
    }
    check(count($saved) === 2 && is_file($root.$saved[0]['image_path']) && $saved[1]['image_path'] === null, 'relative image resolved against manifest');
    $after = $photos();
    [$code, $report] = $import($posts, '--apply');
    check($code === 0 && $report['created'] === 0 && $report['skipped'] === 2 && $rows() === $saved, 'repeat is idempotent');
    check($photos() === $after && count($after) === count($before)+1, 'repeat leaves no duplicate image');
} finally {
    foreach ($rows() as $post) {
        $db->execute_query('DELETE r,p,c FROM telegram_announcement_campaigns c JOIN telegram_announcement_posts p ON p.campaign_id=c.id
            JOIN telegram_announcement_revisions r ON r.post_id=p.id WHERE c.id=?', [$post['id']]);
        if ($post['image_path']) AnnouncementImage::discard($post['image_path']);
    }
    foreach (['batch.json','photo.png'] as $file) if (is_file($tmp.'/'.$file)) unlink($tmp.'/'.$file);
    rmdir($tmp);
}
it_done();
