<?php
/** Public stream indicator; its snapshot never probes the media server. */
$streamStatus = \Domain\PublicStreamStatus::current();
$streamState = $streamStatus['state'];
$streamLabels = ['live'=>'В эфире','offline'=>'Эфир не идёт','degraded'=>'Проблема с эфиром'];
$streamDetails = ['offline'=>'как только поток появится, метка загорится сама','degraded'=>'поток прерывается, картинка может стоять'];
if ($streamState === 'live' && is_int($streamStatus['live_since'] ?? null)) {
    $streamDetails['live'] = 'поток идёт с '.gmdate('H:i', $streamStatus['live_since'] + 10800).' МСК';
}
$streamLabel = $streamLabels[$streamState] ?? '';
$streamInitial = htmlspecialchars(json_encode($streamStatus, JSON_THROW_ON_ERROR), ENT_QUOTES, 'UTF-8');
?>
<?php if (($streamStatusPlacement ?? 'header') === 'player'): ?>
<div class="stream-status-player" data-stream-status-player data-stream-status-initial="<?= $streamInitial ?>" aria-live="polite" aria-atomic="true"<?= $streamState === 'unknown' ? ' hidden' : '' ?>>
    <span class="stream-status-pill" data-stream-status-state="<?= htmlspecialchars($streamState, ENT_QUOTES, 'UTF-8') ?>"><span class="stream-status-dot" aria-hidden="true"></span><span data-stream-status-label><?= $streamLabel ?></span></span>
    <span class="stream-status-detail" data-stream-status-detail><?= $streamDetails[$streamState] ?? '' ?></span>
</div>
<?php else: ?>
<a class="stream-status-pill" data-stream-status-header data-stream-status-state="<?= htmlspecialchars($streamState, ENT_QUOTES, 'UTF-8') ?>" data-stream-status-initial="<?= $streamInitial ?>" href="/"<?= !in_array($streamState, ['live','degraded'], true) ? ' hidden' : '' ?>><span class="stream-status-dot" aria-hidden="true"></span><span data-stream-status-label><?= $streamLabel ?></span></a>
<?php endif; ?>
