<?php
/**
 * @var array $arResult
 */
$config = $arResult['config']; // Helper
?>
<div class="card">
    <h3 class="dashboard-title">Художница</h3>
    <form method="post" action="/api.php">
        <input type="hidden" name="action" value="update_settings">

        <!-- ============ 🎨 Художница (MLP-274/276/277/295) ============ -->
        <h4 style="margin: 18px 0 6px; color: #b085c9;">🎨 Художница</h4>

        <div style="display: flex; gap: 15px;">
            <div class="form-group" style="flex: 1;">
                <label class="form-label">Провайдер генерации картинок</label>
                <?php $ip = $config->getOption('ai_image_provider', 'routerai'); ?>
                <select name="ai_image_provider" class="form-input">
                    <option value="routerai" <?= $ip === 'routerai' ? 'selected' : '' ?>>RouterAI</option>
                    <option value="openai" <?= $ip === 'openai' ? 'selected' : '' ?>>OpenAI-совместимый</option>
                </select>
                <p style="font-size: 0.8em; color: #666; margin-top: 3px;">MLP-296: OpenAI-совместимый ходит в /images/generations по базовому URL и ключу из <a href="<?= htmlspecialchars(\Core\DashboardPages::url('bot', 'models')) ?>">настроек OpenAI</a>.</p>
            </div>
            <div class="form-group" style="flex: 2;">
                <label class="form-label">Модель генерации картинок (/нарисуй)</label>
                <input type="text" name="ai_image_model" value="<?= htmlspecialchars($config->getOption('ai_image_model', 'black-forest-labs/flux.2-klein-4b')) ?>" class="form-input" placeholder="black-forest-labs/flux.2-klein-4b">
                <p style="font-size: 0.8em; color: #666; margin-top: 3px;">Стиль — в поле ниже.</p>
            </div>
        </div>

        <div style="display: flex; gap: 15px;">
            <div class="form-group" style="flex: 1;">
                <label class="form-label">Лимит рисунков в день</label>
                <input type="number" name="ai_image_daily_limit" value="<?= (int)$config->getOption('ai_image_daily_limit', 20) ?>" class="form-input" min="0">
                <p style="font-size: 0.8em; color: #666; margin-top: 3px;">0 = без лимита (не советую — тролли).</p>
            </div>
            <div class="form-group" style="flex: 1;">
                <label class="form-label">Контекст /нарисуйчат, сообщений</label>
                <input type="number" name="ai_image_chat_context" value="<?= (int)$config->getOption('ai_image_chat_context', 10) ?>" class="form-input" min="2" max="50">
                <p style="font-size: 0.8em; color: #666; margin-top: 3px;">Сколько последних сообщений видит режиссёр сценки (MLP-295).</p>
            </div>
        </div>

        <div class="form-group" style="margin-top: 10px;">
            <label style="display: flex; align-items: center; cursor: pointer;">
                <input type="hidden" name="ai_image_llm_caption" value="0">
                <input type="checkbox" name="ai_image_llm_caption" value="1" <?= $config->getOption('ai_image_llm_caption', 1) ? 'checked' : '' ?> style="width: auto; margin-right: 10px;">
                Живой комментарий к рисунку (Лира смотрит на результат)
            </label>
            <p style="font-size: 0.85em; color: #666; margin-top: 4px;">Vision описывает готовый рисунок, основная LLM комментирует в характере (с контекстом чата). Выключено или сбой — фиксированные подписи.</p>
        </div>

        <div class="form-group">
            <label class="form-label">Стиль-промпт художницы (пусто = встроенный «детский рисунок»)</label>
            <textarea name="ai_image_style_prompt" class="form-input" rows="2" placeholder="{technique}. Hand-made amateur artwork… Subject:"><?= htmlspecialchars($config->getOption('ai_image_style_prompt', '')) ?></textarea>
            <p style="font-size: 0.8em; color: #666; margin-top: 3px;">Приставка к сюжету пользователя. Заканчивай словом «Subject:» — дальше подставится запрос. Плейсхолдер <code>{technique}</code> заменяется на случайную технику из списка ниже.</p>
        </div>

        <div class="form-group">
            <label class="form-label">Техники рисования (через «|», пусто = встроенный набор)</label>
            <textarea name="ai_image_techniques" class="form-input" rows="3" placeholder="<?= htmlspecialchars(\LLM\LyraArtist::DEFAULT_TECHNIQUES) ?>"><?= htmlspecialchars($config->getOption('ai_image_techniques', '')) ?></textarea>
            <p style="font-size: 0.8em; color: #666; margin-top: 3px;">Работает, только если в стиль-промпте есть <code>{technique}</code>. Каждая запись — материал вместе с его характерными огрехами (у акварели подтёки, у карандаша штриховка).</p>
        </div>

        <div class="form-group">
            <label class="form-label">Авто-/нарисуйчат: период, сек (0 = выключено, минимум 900)</label>
            <input type="number" name="ai_image_auto_interval" value="<?= htmlspecialchars($config->getOption('ai_image_auto_interval', 0)) ?>" class="form-input">
            <p style="font-size: 0.85em; color: #666; margin-top: 4px;">Лира сама рисует сценку беседы раз в период — только если чат живой; дневной лимит художницы действует, отказы в авто-режиме тихие (MLP-316).</p>
        </div>

        <button type="submit" class="btn-primary">Сохранить</button>
    </form>
</div>
