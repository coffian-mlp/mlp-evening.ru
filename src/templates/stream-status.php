<?php
/** Public stream indicator; reading its snapshot never probes the media server. */
$streamStatus = \Domain\PublicStreamStatus::current();
$streamState = $streamStatus['state'];
$streamLabel = 'Статус эфира уточняется';
$streamDetail = '';
if ($streamState === 'live') {
    $streamTime = gmdate('H:i', $streamStatus['live_since'] + 10800).' МСК';
    $streamLabel = 'В эфире с '.$streamTime;
    $streamDetail = 'В эфире · поток идёт с '.$streamTime;
} elseif ($streamState === 'degraded') {
    $streamLabel = 'Сбой эфира: поток прерывается';
    $streamDetail = $streamLabel;
} elseif ($streamState === 'offline') {
    $streamEnded = $streamStatus['ended_at'] ?? null;
    $streamLabel = is_int($streamEnded) && $streamEnded > 0 && $streamEnded <= time() && time() - $streamEnded < 7200
        ? 'Эфир закончился в '.gmdate('H:i', $streamEnded + 10800).' МСК' : 'Эфира сейчас нет';
    $streamDetail = $streamLabel;
}
$streamInitial = htmlspecialchars(json_encode($streamStatus, JSON_THROW_ON_ERROR), ENT_QUOTES, 'UTF-8');
?>
<?php if (($streamStatusPlacement ?? 'header') === 'player'): ?>
<div class="stream-status-player" data-stream-status-player data-stream-status-initial="<?= $streamInitial ?>" aria-live="polite" aria-atomic="true"<?= $streamState === 'unknown' ? ' hidden' : '' ?>>
    <span class="stream-status-pill" data-stream-status-state="<?= htmlspecialchars($streamState, ENT_QUOTES, 'UTF-8') ?>"><span class="stream-status-dot" aria-hidden="true"></span><span data-stream-status-label><?= htmlspecialchars($streamDetail, ENT_QUOTES, 'UTF-8') ?></span></span>
</div>
<?php else: ?>
<a class="stream-status-pill stream-status-indicator" data-stream-status-header data-stream-status-state="<?= htmlspecialchars($streamState, ENT_QUOTES, 'UTF-8') ?>" data-stream-status-initial="<?= $streamInitial ?>" href="/" aria-label="<?= htmlspecialchars($streamLabel, ENT_QUOTES, 'UTF-8') ?>"><span class="stream-status-dot" aria-hidden="true"></span></a>
<?php endif; ?>
