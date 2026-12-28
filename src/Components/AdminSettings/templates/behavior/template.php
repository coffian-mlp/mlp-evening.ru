<?php
/**
 * @var array $arResult
 */
$config = $arResult['config']; // Helper
?>
<div class="card">
    <h3 class="dashboard-title">🧠 Настройки ИИ Бота (Живая Пони)</h3>
    <form method="post" action="/api.php">
        <input type="hidden" name="action" value="update_settings">

        <div class="form-group">
            <label style="display: flex; align-items: center; cursor: pointer;">
                <input type="hidden" name="ai_enabled" value="0">
                <input type="checkbox" name="ai_enabled" value="1" <?= $config->getOption('ai_enabled', 0) ? 'checked' : '' ?> style="width: auto; margin-right: 10px;">
                <strong>Включить ИИ-бота в чате</strong>
            </label>
        </div>

        <div class="form-group">
            <label class="form-label">ID Пользователя Бота</label>
            <input type="number" name="ai_bot_user_id" value="<?= htmlspecialchars($config->getOption('ai_bot_user_id', '')) ?>" class="form-input" placeholder="ID пользователя (например, 2)">
            <p style="font-size: 0.85em; color: #666; margin-top: 4px;">От имени этого пользователя бот будет писать в чат.</p>
        </div>

        <div class="form-group">
            <label class="form-label">ID владельца сайта</label>
            <input type="number" name="ai_owner_user_id" min="0" value="<?= (int)$config->getOption('ai_owner_user_id', 0) ?>" class="form-input" placeholder="0 — не задан">
            <p style="font-size: 0.85em; color: #666; margin-top: 4px;">Лира знает роли участников: владельца сайта, админов и модераторов (роли — из карточек пользователей). 0 — владелец не указывается.</p>
        </div>

        <h4 style="margin-top: 25px;">Очередь и поведение бота</h4>
        <p style="font-size: 0.85em; color: #666; margin-bottom: 15px;">Ответы через фоновый воркер (не блокирует чат) + анти-спам. Если выключено — прежнее поведение (ответ прямо в запросе).</p>

        <div class="form-group">
            <label style="display: flex; align-items: center; cursor: pointer;">
                <input type="hidden" name="ai_use_queue" value="0">
                <input type="checkbox" name="ai_use_queue" value="1" <?= $config->getOption('ai_use_queue', 0) ? 'checked' : '' ?> style="width: auto; margin-right: 10px;">
                Использовать очередь и воркер
            </label>
        </div>

        <div class="form-group">
            <label class="form-label">Режим воркера</label>
            <?php $wm = $config->getOption('ai_worker_mode', 'auto'); ?>
            <select name="ai_worker_mode" class="form-input">
                <option value="auto"   <?= $wm === 'auto'   ? 'selected' : '' ?>>auto — очередь, inline-фоллбек если нет воркера</option>
                <option value="cron"   <?= $wm === 'cron'   ? 'selected' : '' ?>>cron — воркер по расписанию</option>
                <option value="daemon" <?= $wm === 'daemon' ? 'selected' : '' ?>>daemon — постоянный процесс</option>
                <option value="inline" <?= $wm === 'inline' ? 'selected' : '' ?>>inline — без очереди, в запросе</option>
            </select>
        </div>

        <div class="form-group" style="display: flex; gap: 10px; flex-wrap: wrap;">
            <div style="flex: 1; min-width: 130px;">
                <label class="form-label">Задержка ответа, сек (мин)</label>
                <input type="number" name="ai_delay_min" value="<?= htmlspecialchars($config->getOption('ai_delay_min', 4)) ?>" class="form-input">
            </div>
            <div style="flex: 1; min-width: 130px;">
                <label class="form-label">Задержка ответа, сек (макс)</label>
                <input type="number" name="ai_delay_max" value="<?= htmlspecialchars($config->getOption('ai_delay_max', 42)) ?>" class="form-input">
            </div>
            <div style="flex: 1; min-width: 130px;">
                <label class="form-label">Окно дебаунса, сек</label>
                <input type="number" name="ai_debounce_window" value="<?= htmlspecialchars($config->getOption('ai_debounce_window', 10)) ?>" class="form-input">
            </div>
        </div>

        <div class="form-group" style="display: flex; gap: 10px; flex-wrap: wrap;">
            <div style="flex: 1; min-width: 130px;">
                <label class="form-label">Порог спама (упоминаний)</label>
                <input type="number" name="ai_spam_threshold" value="<?= htmlspecialchars($config->getOption('ai_spam_threshold', 4)) ?>" class="form-input">
            </div>
            <div style="flex: 1; min-width: 130px;">
                <label class="form-label">Пауза между ответами, сек</label>
                <input type="number" name="ai_reply_min_gap" value="<?= htmlspecialchars($config->getOption('ai_reply_min_gap', 20)) ?>" class="form-input">
            </div>
            <div style="flex: 1; min-width: 130px;">
                <label class="form-label">Дедуп команд, сек (0 = выкл)</label>
                <input type="number" name="ai_command_dedup_window" value="<?= htmlspecialchars($config->getOption('ai_command_dedup_window', 60)) ?>" class="form-input" title="Та же команда с теми же аргументами в этом окне — короткая реплика «смотри выше» вместо повторной генерации (MLP-326). Персональные команды не дедупятся.">
            </div>
            <div style="flex: 1; min-width: 130px;">
                <label class="form-label">Опрос воркера, сек</label>
                <input type="number" name="ai_worker_poll" value="<?= htmlspecialchars($config->getOption('ai_worker_poll', 3)) ?>" class="form-input">
            </div>
            <div style="flex: 1; min-width: 130px;">
                <label class="form-label">Интервал проактива, сек</label>
                <input type="number" name="ai_proactive_interval" value="<?= htmlspecialchars($config->getOption('ai_proactive_interval', 240)) ?>" class="form-input">
            </div>
        </div>

        <div class="form-group" style="display: flex; gap: 10px; flex-wrap: wrap;">
            <div style="flex: 1; min-width: 130px;">
                <label class="form-label">Тишина после приветствия, сек</label>
                <input type="number" name="ai_greeting_cooldown" value="<?= htmlspecialchars($config->getOption('ai_greeting_cooldown', 600)) ?>" class="form-input">
                <p style="font-size: 0.8em; color: #666; margin-top: 3px;">Повторный вход пони в этом окне — без приветствия (0 = здороваться всегда).</p>
            </div>
            <div style="flex: 1; min-width: 130px;">
                <label class="form-label">Приветствие после отсутствия, ч</label>
                <input type="number" name="ai_greeting_absence_hours" min="0" max="168" value="<?= htmlspecialchars($config->getOption('ai_greeting_absence_hours', 4)) ?>" class="form-input">
                <p style="font-size: 0.8em; color: #666; margin-top: 3px;">Появился в онлайне (heartbeat) после стольких часов без визитов — Лира здоровается, как при входе. Ловит зрителей с «запомнить меня». 0 = только при входе.</p>
            </div>
            <div style="flex: 1; min-width: 130px;">
                <label class="form-label">Контекст, сообщений</label>
                <input type="number" name="ai_context_messages" min="4" max="100" value="<?= htmlspecialchars($config->getOption('ai_context_messages', 24)) ?>" class="form-input">
                <p style="font-size: 0.8em; color: #666; margin-top: 3px;">Сколько последних сообщений чата видит модель (4–100). Мощным моделям можно больше.</p>
            </div>
        </div>

        <div class="form-group" style="margin-top: 10px;">
            <label style="display: flex; align-items: center; cursor: pointer;">
                <input type="hidden" name="ai_reactions" value="0">
                <input type="checkbox" name="ai_reactions" value="1" <?= $config->getOption('ai_reactions', 1) ? 'checked' : '' ?> style="width: auto; margin-right: 10px;">
                Разрешить боту ставить реакции на сообщения
            </label>
            <p style="font-size: 0.85em; color: #666; margin-top: 4px;">Лира сможет реагировать (❤️ 😂 🔥 и др.) на сообщение, которому отвечает — вместо или вместе с текстом.</p>
        </div>

        <div class="form-group">
            <label style="display: flex; align-items: center; cursor: pointer;">
                <input type="hidden" name="ai_live_confirm" value="0">
                <input type="checkbox" name="ai_live_confirm" value="1" <?= $config->getOption('ai_live_confirm', 1) ? 'checked' : '' ?> style="width: auto; margin-right: 10px;">
                <strong>Живые подтверждения команд (/todo, /запомни, /забудь)</strong>
            </label>
            <p style="font-size: 0.85em; color: #666; margin-top: 4px;">Лира отвечает на команды своими словами с учётом беседы (+1 LLM-вызов на команду). При сбое или потере номера записи — откат на фикс-фразы (MLP-317).</p>
        </div>

        <!-- ============ 👀 Кто в чате (MLP-323) ============ -->
        <div class="form-group">
            <label style="display: flex; align-items: center; cursor: pointer;">
                <input type="hidden" name="ai_online_in_context" value="0">
                <input type="checkbox" name="ai_online_in_context" value="1" <?= $config->getOption('ai_online_in_context', 1) ? 'checked' : '' ?> style="width: auto; margin-right: 10px;">
                <strong>Лира видит, кто сейчас в чате</strong>
            </label>
            <p style="font-size: 0.85em; color: #666; margin-top: 4px;">В контекст ответа добавляется список онлайн (как в сайдбаре, окно 3 минуты) и число гостей, а досье молчащих участников подмешиваются в блок памяти после говоривших. Выключено = бот знает только тех, кто писал в окне контекста.</p>
        </div>

        <button type="submit" class="btn-primary">Сохранить ИИ настройки</button>
    </form>
</div>
