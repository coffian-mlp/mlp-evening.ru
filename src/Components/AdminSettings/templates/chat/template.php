<?php
/**
 * @var array $arResult
 */
$config = $arResult['config']; // Helper
?>
<div class="card">
    <h3 class="dashboard-title">💬 Настройки Чата</h3>
    <form method="post" action="/api.php">
        <input type="hidden" name="action" value="update_settings">

        <div class="chat-options" style="display: flex; gap: 20px; margin-bottom: 15px;">
            <label style="cursor: pointer;">
                <input type="radio" name="chat_mode" value="local" <?= $arResult['currentChatMode'] === 'local' ? 'checked' : '' ?>>
                🦄 Локальный чат (Новый)
            </label>
            <label style="cursor: pointer;">
                <input type="radio" name="chat_mode" value="none" <?= $arResult['currentChatMode'] === 'none' ? 'checked' : '' ?>>
                🚫 Без чата
            </label>
        </div>

        <label for="chat_rate_limit" style="display: block; margin-bottom: 5px; font-weight: bold;">Анти-спам задержка (сек):</label>
        <input type="number" id="chat_rate_limit" name="chat_rate_limit" value="<?= $arResult['currentRateLimit'] ?>" min="0" max="60" style="width: 60px; padding: 5px;">
        <span style="color: #666; font-size: 0.9em;">(0 = отключено)</span>

        <br><br>
        <label for="polls_create_role" style="display: block; margin-bottom: 5px; font-weight: bold;">📊 Кто может создавать опросы:</label>
        <?php $pollsRole = $config->getOption('polls_create_role', 'moderator'); ?>
        <select id="polls_create_role" name="polls_create_role" style="padding: 6px;">
            <option value="admin" <?= $pollsRole === 'admin' ? 'selected' : '' ?>>Только админы</option>
            <option value="moderator" <?= $pollsRole === 'moderator' ? 'selected' : '' ?>>Модераторы и админы</option>
            <option value="all" <?= $pollsRole === 'all' ? 'selected' : '' ?>>Все залогиненные</option>
        </select>

        <br><br>
        <button type="submit" class="btn-primary">Сохранить режим</button>
    </form>
</div>
