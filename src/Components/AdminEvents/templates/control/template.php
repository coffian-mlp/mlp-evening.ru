<div class="card" id="stream-monitor-settings">
    <h3>Контроль эфира</h3>
    <p>Работает с собственным HLS-плеером во время отмеченных событий, после минуты устойчивого эфира. Обрыв: сообщение в чат через 45 секунд, личное уведомление в Telegram через 3 минуты, сообщение о приостановке в чат и канал через 10 минут без ответа стримера. После восстановления ждём 30 секунд устойчивого сигнала.</p>
    <form onsubmit="saveStreamMonitorSettings(event)">
        <label class="form-label" for="default-streamer">Стример по умолчанию</label>
        <select class="form-input no-custom" id="default-streamer" name="default_streamer">
            <option value="0">Не выбран</option>
            <?php foreach($arResult['streamers'] as $user): ?>
            <option value="<?= (int)$user['id'] ?>" <?= (int)$user['id']===$arResult['default_streamer']?'selected':'' ?>><?= htmlspecialchars(($user['nickname']?:$user['login']).($user['telegram_ready']?' — Telegram подключён':' — Telegram не подключён'),ENT_QUOTES,'UTF-8') ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn-primary" style="margin-top:10px">Сохранить стримера</button>
    </form>
    <small>Последняя проверка эфира: <?= htmlspecialchars($arResult['monitor_heartbeat'],ENT_QUOTES,'UTF-8') ?> UTC. Проверка Telegram: <?= htmlspecialchars($arResult['bot_heartbeat'],ENT_QUOTES,'UTF-8') ?> UTC.</small>
    <details style="margin-top:15px"><summary>Журнал сбоев эфира и доставки уведомлений</summary>
        <div class="table-responsive dashboard-table-scroll" role="region" aria-label="Журнал контроля эфира" tabindex="0"><table class="dashboard-table"><thead><tr><th>Время (UTC)</th><th>Событие</th><th>Этап</th><th>Состояние</th><th>Причина</th></tr></thead><tbody>
        <?php foreach($arResult['monitor_journal'] as $entry): ?>
            <tr><?php foreach(['updated_at','title','stage','delivery_state','reason'] as $field): ?><td><?= htmlspecialchars((string)($entry[$field]??'—'),ENT_QUOTES,'UTF-8') ?></td><?php endforeach; ?></tr>
        <?php endforeach; ?>
        <?php if(!$arResult['monitor_journal']): ?><tr><td colspan="5">Сбоев пока не зафиксировано.</td></tr><?php endif; ?>
        </tbody></table></div>
        <p>Если доставка не подтверждена (uncertain), автоматического повтора нет: сообщение могло дойти. Проверь личку или канал.</p>
    </details>
</div>
