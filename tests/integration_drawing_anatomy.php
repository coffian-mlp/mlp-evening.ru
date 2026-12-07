<?php
require __DIR__ . '/integration_helpers.php';
$db = it_require_db();
if (!is_file(dirname(__DIR__) . '/.mlp468-owned')) it_skip('Requires drawing_environment.sh synthetic laboratory');
require __DIR__ . '/helpers/drawing_fixture.php';
require __DIR__ . '/helpers/drawing_process.php';

$state = drawingFixture('setup');
$directory = dirname(__DIR__) . '/cache/mlp468';
$config = Infra\ConfigManager::getInstance();
$defect = 'На переднем плане у пони пятая нога';
$gross = json_encode(['gross' => true, 'issues' => [$defect]], JSON_UNESCAPED_UNICODE);
$clean = '{"gross":false,"issues":[]}';
$cases = [
    // Transport answers, redraw attempted, redraw published, original issue passed to caption.
    'clean original' => [[$clean], false, false, false],
    'original signal rejected' => [[$gross, $clean], false, false, false],
    'original signal confirmed' => [[$gross, $gross, $clean], true, true, false],
    'redraw signal rejected' => [[$gross, $gross, $gross, $clean], true, true, false],
    'redraw signal confirmed' => [[$gross, $gross, $gross, $gross], true, false, true],
    'unreadable first view of redraw' => [[$gross, $gross, 'invalid JSON'], true, false, true],
    'unreadable redraw confirmation' => [[$gross, $gross, $gross, 'invalid JSON'], true, true, false],
];
try {
    $config->setOption('ai_image_llm_caption', '1');
    foreach ($cases as $name => [$answers, $redrawn, $useRedraw, $hasIssue]) {
        $fixture = drawingFixture('read');
        $fixture['anatomy_answers'] = $answers;
        file_put_contents($directory . '/state.json', json_encode($fixture));
        @unlink($directory . '/checked.jsonl');
        @unlink($directory . '/caption.txt');
        $imageFiles = dirname(__DIR__) . '/upload/lyra/*.jpg';
        $beforeFiles = glob($imageFiles);
        $lastUsage = (int)$db->query('SELECT COALESCE(MAX(id),0) FROM llm_usage')->fetch_row()[0];
        $beforeCount = LLM\ImageGenerator::todayCount();
        $id = drawingEnqueue($state, $name);
        drawingFinish(drawingStart('tick'));
        drawingFinish(drawingStart('deliver', $id));
        $row = (new LLM\JobQueue())->drawingRow($id);
        $result = $row['data']['drawing_v1'] ?? [];
        $url = $result['image_url'] ?? '';
        $checks = array_map(static fn($line) => json_decode($line, true),
            is_file($directory . '/checked.jsonl') ? file($directory . '/checked.jsonl') : []);
        $original = $checks[0]['saved'] ?? '';
        $usage = array_column($db->query("SELECT task FROM llm_usage WHERE id>$lastUsage AND task IN ('image','image_redraw') ORDER BY id")->fetch_all(), 0);
        $reviewUsage = $db->query("SELECT COUNT(*) FROM llm_usage WHERE id>$lastUsage AND task='vision' AND model='google/gemini-3.8-flash'")->fetch_row()[0];
        check((int)$reviewUsage === count($answers), "$name: one usage record per B3 HTTP call");
        check(count($checks) === count($answers), "$name: actual B3 requests");
        check($original && $url && ($original !== $url) === $useRedraw, "$name: selected image URL");
        $newFiles = array_values(array_diff(glob($imageFiles), $beforeFiles));
        $owner = $db->prepare('SELECT user_id FROM privacy_files WHERE path=?');
        $owner->bind_param('s', $url);
        $owner->execute();
        check($newFiles === [dirname(__DIR__) . $url] && (int)($owner->get_result()->fetch_row()[0] ?? 0) === $state['owner'],
            "$name: selected file retained and registered to the requester");
        check($usage === ($redrawn ? ['image', 'image_redraw'] : ['image']), "$name: paid HTTP attempts in llm_usage");
        check(LLM\ImageGenerator::todayCount() === $beforeCount + 1, "$name: one logical daily drawing");
        $caption = is_file($directory . '/caption.txt') ? file_get_contents($directory . '/caption.txt') : '';
        check($caption !== '' && str_contains($caption, $defect) === $hasIssue, "$name: caption uses the selected image's issues");
        $post = (new Domain\ChatManager())->getMessageById((int)($result['image_message_id'] ?? 0));
        check($row['status'] === 'done' && $url && str_contains($post['raw_message'] ?? '', $url), "$name: delivery publishes the selected image");
    }
} finally {
    drawingFixture('cleanup');
}
it_done();
