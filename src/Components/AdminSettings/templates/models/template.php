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
            <label class="form-label">Прокси (socks5://... или vless://...)</label>
            <?php $secret = 'ai_proxy_url'; require __DIR__ . '/../secret.php'; ?>
        </div>

        <hr style="margin: 15px 0; border: none; border-top: 1px solid #eee;">

        <h4>Провайдер ИИ</h4>
        <p style="font-size: 0.85em; color: #666; margin-bottom: 15px;">Выберите основного провайдера. Остальные (если у них заполнены ключи) будут работать как запасные, если основной не ответит.</p>

        <div class="form-group">
            <select name="ai_primary_provider" class="form-input" onchange="document.querySelectorAll('.ai-provider-group').forEach(el => el.style.display = 'none'); document.getElementById('ai_group_' + this.value).style.display = 'block';">
                <option value="openai" <?= $config->getOption('ai_primary_provider', 'openai') === 'openai' ? 'selected' : '' ?>>OpenAI / GitHub Models / Groq</option>
                <option value="openrouter" <?= $config->getOption('ai_primary_provider', 'openai') === 'openrouter' ? 'selected' : '' ?>>OpenRouter</option>
                <option value="routerai" <?= $config->getOption('ai_primary_provider', 'openai') === 'routerai' ? 'selected' : '' ?>>RouterAI (routerai.ru)</option>
                <option value="yandex" <?= $config->getOption('ai_primary_provider', 'openai') === 'yandex' ? 'selected' : '' ?>>YandexGPT</option>
                <option value="gigachat" <?= $config->getOption('ai_primary_provider', 'openai') === 'gigachat' ? 'selected' : '' ?>>GigaChat</option>
            </select>
        </div>

        <div class="form-group">
            <label class="form-label" for="ai_fast_model">Быстрая модель у основного провайдера</label>
            <input type="text" id="ai_fast_model" name="ai_fast_model" value="<?= htmlspecialchars($config->getOption('ai_fast_model', '')) ?>" class="form-input" placeholder="Пусто — только основная модель" aria-describedby="ai_fast_model_hint">
            <p id="ai_fast_model_hint" style="font-size: 0.85em; color: #666; margin-top: 4px;">Если основная модель не успела ответить на обращение в чате, отвечает быстрая. Она также подбирает слова для поиска, формирует ассоциации памяти, составляет конспект беседы и пишет тексты анонсов. Спонтанные реплики пишет основная модель.</p>
        </div>

        <div class="form-group">
            <label class="form-label">Бюджет ответа, токенов</label>
            <input type="number" name="ai_max_tokens" min="<?= \LLM\TokenBudget::MIN ?>" max="<?= \LLM\TokenBudget::MAX ?>" step="500" value="<?= \LLM\TokenBudget::fromConfig() ?>" class="form-input">
            <p style="font-size: 0.85em; color: #666; margin-top: 4px;">Потолок токенов на один ответ модели (RouterAI, OpenRouter, OpenAI; все вызовы: чат, режиссёр, память, зрение). У reasoning-моделей (z-ai/glm-5.3 и её flashx) рассуждения тратят тот же бюджет, что и ответ: при нехватке ответ обрывается. Оборванный ответ не публикуется и не уходит художнице — режиссёр повторит запрос; в debug-журнале такие вызовы помечены статусом <code>truncated</code>. Это потолок, а не расход: оплачиваются фактически сгенерированные токены. По умолчанию <?= \LLM\TokenBudget::DEFAULT ?>, допустимо <?= \LLM\TokenBudget::MIN ?>–<?= \LLM\TokenBudget::MAX ?>.</p>
        </div>

        <div id="ai_group_openai" class="ai-provider-group" <?= $config->getOption('ai_primary_provider', 'openai') === 'openai' ? '' : 'style="display:none;"' ?>>
            <div class="form-group">
                <label class="form-label">OpenAI API Key (или GitHub Models)</label>
                <?php $secret = 'ai_openai_key'; require __DIR__ . '/../secret.php'; ?>
            </div>
            <div class="form-group" style="display: flex; gap: 10px;">
                <div style="flex: 1;">
                    <label class="form-label">OpenAI Base URL</label>
                    <input type="text" name="ai_openai_base_url" value="<?= htmlspecialchars($config->getOption('ai_openai_base_url', 'https://api.openai.com/v1/chat/completions')) ?>" class="form-input">
                </div>
                <div style="flex: 1;">
                    <label class="form-label">Основная модель (OpenAI)</label>
                    <input type="text" name="ai_openai_model" value="<?= htmlspecialchars($config->getOption('ai_openai_model', 'gpt-4o-mini')) ?>" class="form-input">
                </div>
            </div>
        </div>

        <div id="ai_group_openrouter" class="ai-provider-group" <?= $config->getOption('ai_primary_provider', 'openai') === 'openrouter' ? '' : 'style="display:none;"' ?>>
            <div class="form-group">
                <label class="form-label">OpenRouter API Key</label>
                <?php $secret = 'ai_openrouter_key'; require __DIR__ . '/../secret.php'; ?>
            </div>
            <div class="form-group">
                <label class="form-label">Основная модель (OpenRouter)</label>
                <input type="text" name="ai_openrouter_model" value="<?= htmlspecialchars($config->getOption('ai_openrouter_model', 'qwen/qwen3-coder:free')) ?>" class="form-input">
            </div>
        </div>

        <div id="ai_group_routerai" class="ai-provider-group" <?= $config->getOption('ai_primary_provider', 'openai') === 'routerai' ? '' : 'style="display:none;"' ?>>
            <div class="form-group">
                <label class="form-label">RouterAI API Key</label>
                <?php $secret = 'ai_routerai_key'; require __DIR__ . '/../secret.php'; ?>
                <p style="font-size: 0.85em; color: #666; margin-top: 4px;">Российский агрегатор (routerai.ru), OpenAI-совместимый. Не блокируется по гео, прокси не нужен.</p>
            </div>
            <div class="form-group">
                <label class="form-label">Основная модель (RouterAI)</label>
                <input type="text" name="ai_routerai_model" value="<?= htmlspecialchars($config->getOption('ai_routerai_model', 'openai/gpt-4o-mini')) ?>" class="form-input">
            </div>
            <div class="form-group">
                <label class="form-label" for="ai-routerai-reasoning">Уровень рассуждений RouterAI</label>
                <select id="ai-routerai-reasoning" name="ai_routerai_reasoning_effort" class="form-input">
                    <?php foreach (['auto' => 'Автоматически — выбор модели', 'low' => 'Низкий — рекомендуется', 'high' => 'Высокий', 'max' => 'Максимальный'] as $effort => $label): ?>
                        <option value="<?= $effort ?>" <?= $config->getOption('ai_routerai_reasoning_effort', 'auto') === $effort ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
                <p style="font-size: 0.85em; color: #666; margin-top: 4px;">Для основной и быстрой моделей, режиссёра рисунков, памяти и описания изображений через RouterAI. Низкий уровень обычно ускоряет ответ; поддержка зависит от модели. Поиск эпизодов и короткие подтверждения команд всегда используют low. Бюджет токенов задаётся отдельно.</p>
            </div>
        </div>

        <div id="ai_group_yandex" class="ai-provider-group" <?= $config->getOption('ai_primary_provider', 'openai') === 'yandex' ? '' : 'style="display:none;"' ?>>
            <div class="form-group">
                <label class="form-label">YandexGPT API Key</label>
                <?php $secret = 'ai_yandex_key'; require __DIR__ . '/../secret.php'; ?>
                <label class="form-label" style="margin-top: 5px;">Yandex Folder ID или Model URI</label>
                <input type="text" name="ai_yandex_folder_id" value="<?= htmlspecialchars($config->getOption('ai_yandex_folder_id', '')) ?>" class="form-input" placeholder="b1g... или gpt://...">
                <p style="font-size: 0.85em; color: #666; margin-top: 4px;">Можно указать просто Folder ID (тогда будет использована модель по умолчанию) или полную ссылку на модель, например: <code>gpt://b1g.../deepseek-v32/latest</code></p>
            </div>
        </div>

        <div id="ai_group_gigachat" class="ai-provider-group" <?= $config->getOption('ai_primary_provider', 'openai') === 'gigachat' ? '' : 'style="display:none;"' ?>>
            <div class="form-group">
                <label class="form-label">GigaChat Auth Key</label>
                <?php $secret = 'ai_gigachat_key'; require __DIR__ . '/../secret.php'; ?>
            </div>
        </div>

        <!-- ============ 👁 Зрение (MLP-268/292; порядок — MLP-296) ============ -->
        <h4 style="margin: 18px 0 6px; color: #b085c9;">👁 Зрение</h4>

        <div class="form-group" style="margin-top: 10px;">
            <label style="display: flex; align-items: center; cursor: pointer;">
                <input type="hidden" name="ai_send_images" value="0">
                <input type="checkbox" name="ai_send_images" value="1" <?= $config->getOption('ai_send_images', 1) ? 'checked' : '' ?> style="width: auto; margin-right: 10px;">
                Показывать боту картинки из чата (vision)
            </label>
            <p style="font-size: 0.85em; color: #666; margin-top: 4px;">Главный выключатель. Vision-модель получает картинку напрямую (image_url); не-vision — текстовое описание от помощника (настройки ниже). Стикеры считаются картинками (MLP-292).</p>
        </div>

        <div class="form-group" style="margin-top: 10px;">
            <label style="display: flex; align-items: center; cursor: pointer;">
                <input type="hidden" name="ai_main_is_vision" value="0">
                <input type="checkbox" name="ai_main_is_vision" value="1" <?= $config->getOption('ai_main_is_vision', 1) ? 'checked' : '' ?> style="width: auto; margin-right: 10px;">
                Основная модель понимает картинки (vision)
            </label>
            <p style="font-size: 0.85em; color: #666; margin-top: 4px;">Если выключено, основная модель получает описание от vision-помощника. Резервные провайдеры также получают описание. Успешные описания кешируются на 7 дней.</p>
            <label style="display: flex; align-items: center; cursor: pointer; margin-top: 10px;">
                <input type="hidden" name="ai_fast_is_vision" value="0">
                <input type="checkbox" name="ai_fast_is_vision" value="1" <?= $config->getOption('ai_fast_is_vision', $config->getOption('ai_main_is_vision', 1)) ? 'checked' : '' ?> style="width: auto; margin-right: 10px;">
                Быстрая модель понимает картинки (vision)
            </label>
            <p style="font-size: 0.85em; color: #666; margin-top: 4px;">Настройка относится к указанной быстрой модели. Если она не задана, используется основная модель с её настройкой. Выключи, чтобы отправлять быстрой модели текстовое описание вместо изображения.</p>
        </div>

        <div style="display: flex; gap: 15px;">
            <div class="form-group" style="flex: 1;">
                <label class="form-label">Провайдер vision-помощника</label>
                <?php $vp = $config->getOption('ai_vision_provider', 'routerai'); ?>
                <select name="ai_vision_provider" class="form-input">
                    <option value="routerai" <?= $vp === 'routerai' ? 'selected' : '' ?>>RouterAI</option>
                    <option value="openrouter" <?= $vp === 'openrouter' ? 'selected' : '' ?>>OpenRouter</option>
                    <option value="openai" <?= $vp === 'openai' ? 'selected' : '' ?>>OpenAI-совместимый</option>
                </select>
                <p style="font-size: 0.8em; color: #666; margin-top: 3px;">Ключ берётся из настроек провайдера выше.</p>
            </div>
            <div class="form-group" style="flex: 1;">
                <label class="form-label">Модель vision-помощника</label>
                <input type="text" name="ai_vision_model" value="<?= htmlspecialchars($config->getOption('ai_vision_model', 'google/gemma-3-27b-it')) ?>" class="form-input" placeholder="google/gemma-3-27b-it">
                <p style="font-size: 0.8em; color: #666; margin-top: 3px;">Быстрая и дешёвая: gemma-3-27b-it, gemini-2.5-flash-lite, glm-4.6v.</p>
            </div>
        </div>

        <div class="form-group">
            <label class="form-label">Промпт vision-помощника (пусто = встроенный)</label>
            <textarea name="ai_vision_prompt" class="form-input" rows="2" placeholder="Опиши изображение подробно и по делу…"><?= htmlspecialchars($config->getOption('ai_vision_prompt', '')) ?></textarea>
            <p style="font-size: 0.8em; color: #666; margin-top: 3px;">Простой, без характера Лиры — это техническое описание, не реплика.</p>
        </div>

        <div class="form-group">
            <label class="form-label">Публичный базовый URL (для картинок)</label>
            <input type="text" name="ai_public_base_url" value="<?= htmlspecialchars($config->getOption('ai_public_base_url', 'https://mlp-evening.ru')) ?>" class="form-input" placeholder="https://mlp-evening.ru">
        </div>

        <button type="submit" class="btn-primary">Сохранить ИИ настройки</button>
    </form>
</div>
