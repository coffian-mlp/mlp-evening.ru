<button type="button" data-theme-choice="auto" aria-pressed="true">🖥️ Как на устройстве</button>
<button type="button" data-theme-choice="luna" aria-pressed="false">🌙 Луна</button>
<button type="button" data-theme-choice="celestia" aria-pressed="false">☀️ Селестия</button>
<?php if (!empty($GLOBALS['winter'])): ?>
    <div class="snow-choices" role="group" aria-label="Снег">
        <span class="chat-theme-label">Снег</span>
        <button type="button" data-snow-choice="all">Везде</button>
        <button type="button" data-snow-choice="outside">Кроме видео</button>
        <button type="button" data-snow-choice="off">Выключен</button>
    </div>
<?php endif; ?>
