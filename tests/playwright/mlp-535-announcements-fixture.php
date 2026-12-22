<?php
require_once dirname(__DIR__).'/integration_helpers.php';
if (PHP_SAPI !== 'cli' || !is_file('/.dockerenv') || (it_config()['db']['host'] ?? '') !== 'db') {
    throw new RuntimeException('Isolated Docker database required');
}

$db = it_require_db();
$account = json_decode(file_get_contents(dirname(__DIR__,2).'/docs/private/mlp425-local.json'),true,512,JSON_THROW_ON_ERROR)['users']['admin'];
$author = (int)$account['id'];
if (!$author || !str_starts_with($account['login'],'it_mlp425_') || (new Domain\UserManager())->getUserById($author)['login'] !== $account['login']) {
    throw new RuntimeException('Invalid test account');
}

$stmt = $db->prepare('SELECT p.id, p.campaign_id, p.current_revision, c.facts_json
    FROM telegram_announcement_campaigns c JOIN telegram_announcement_posts p ON p.campaign_id=c.id
    WHERE p.kind="manual" AND JSON_EXTRACT(c.facts_json, "$.author_id")=?');
$stmt->bind_param('i',$author);
$stmt->execute();
$posts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
if (($argv[1] ?? '') === 'generate') {
    if (count($posts) !== 1 || json_decode($posts[0]['facts_json'],true)['text_prompt'] !== 'Поздравить читателей с праздником') {
        throw new RuntimeException('Expected one test draft with a text prompt');
    }
    // Simulate the worker completing generation. Never call Telegram or a model.
    $id = (int)$posts[0]['current_revision'];
    $store = new Domain\AnnouncementStore($db);
    if (!$store->change($id, 'text_pending', 'text_generating')
        || !$store->change($id, 'text_generating', 'preview_pending', ['caption'=>'С праздником!'])) {
        throw new RuntimeException('Unexpected draft state');
    }
} elseif (($argv[1] ?? '') === 'cleanup') {
    foreach ($posts as $post) {
        $postId = (int)$post['id'];
        $paths = $db->query("SELECT DISTINCT image_path FROM telegram_announcement_revisions WHERE post_id=$postId AND image_path IS NOT NULL");
        foreach ($paths as $row) Infra\AnnouncementImage::discard($row['image_path']);
        $db->query('DELETE FROM telegram_announcement_revisions WHERE post_id='.$postId);
        $db->query('DELETE FROM telegram_announcement_posts WHERE id='.$postId);
        $db->query('DELETE FROM telegram_announcement_campaigns WHERE id='.(int)$post['campaign_id']);
    }
} else {
    throw new RuntimeException('Use generate or cleanup');
}
