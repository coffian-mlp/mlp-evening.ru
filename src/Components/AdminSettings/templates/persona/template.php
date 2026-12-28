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
            <label class="form-label">Системный Промпт (Характер)</label>
            <textarea name="ai_system_prompt" class="form-input" rows="4"><?= htmlspecialchars($config->getOption('ai_system_prompt', 'Ты — Лира Хартстрингс, мятная единорожка из Понивилля...')) ?></textarea>
        </div>

        <div class="form-group">
            <label class="form-label" for="ai_additional_instructions">Дополнительные инструкции Лире</label>
            <textarea id="ai_additional_instructions" name="ai_additional_instructions" class="form-input" rows="4" aria-describedby="ai_additional_instructions_hint"><?= htmlspecialchars($config->getOption('ai_additional_instructions', ''), ENT_QUOTES, 'UTF-8') ?></textarea>
            <p id="ai_additional_instructions_hint" style="font-size: 0.85em; color: #666; margin-top: 4px;">Дополняют системный промпт в репликах Лиры, включая анонсы. Например, задают тему вечерка. Действуют до очистки поля. Изменения применятся в течение минуты после сохранения.</p>
        </div>

        <div class="form-group">
            <label class="form-label">Правила чата</label>
            <textarea name="ai_chat_rules" class="form-input" rows="5" placeholder="1. …&#10;2. …"><?= htmlspecialchars($config->getOption('ai_chat_rules', '')) ?></textarea>
            <p style="font-size: 0.85em; color: #666; margin-top: 4px;">Лира знает эти правила во всех репликах и вспоминает их к месту, но не обвиняет участников в нарушениях. Команда <code>/правила</code> берёт текст отсюда же через плейсхолдер <code>{rules}</code> в своём промпте. Пусто — Лира правил не знает.</p>
        </div>

        <div class="form-group">
            <label class="form-label">Имена-упоминания (через запятую)</label>
            <input type="text" name="ai_aliases" value="<?= htmlspecialchars($config->getOption('ai_aliases', 'лира, lyra, хартстрингс, lyra heartstrings, лирочка')) ?>" class="form-input" placeholder="Например: лира, lyra, хартстрингс">
            <p style="font-size: 0.85em; color: #666; margin-top: 4px;">На эти слова бот будет откликаться без @. Работает без учета регистра.</p>
        </div>

        <button type="submit" class="btn-primary">Сохранить ИИ настройки</button>
    </form>
</div>
