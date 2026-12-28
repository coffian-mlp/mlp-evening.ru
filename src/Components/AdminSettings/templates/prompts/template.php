<?php
$settings = \Domain\AnnouncementSettings::generationValues();
$escape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
?>
<div class="card" id="announcement-prompts">
    <h3 class="dashboard-title">Промпты и контекст генерации</h3>
    <form method="post" action="/api.php" id="announcement-settings-form" autocomplete="off">
        <input type="hidden" name="action" value="update_announcements">
        <details id="announcement-generation-settings" class="announcement-details">
            <summary>Промпты и контекст генерации — раскрыть настройки <span aria-hidden="true">▾</span></summary>
            <p>Если включены серии, сначала модель получает их нейтральные резюме. Затем Лира пишет пост со своим характером и выбранным контекстом. Правки применятся при следующей генерации; готовые черновики сохраняются до переделки в боте.</p>
            <?php foreach (['main'=>'Основной анонс','reminder'=>'Напоминание'] as $kind=>$label): ?>
                <div class="form-group">
                    <label class="form-label" for="announcements_<?= $kind ?>_chars"><?= $label ?>: целевая длина текста</label>
                    <input class="form-input" id="announcements_<?= $kind ?>_chars" name="announcements_<?= $kind ?>_chars" type="number" min="200" max="900" required value="<?= $escape($settings['announcements_'.$kind.'_chars']) ?>">
                </div>
            <?php endforeach; ?>
            <p>Целевая длина задаёт ориентир модели. Подпись вместе с номером всегда проверяется на лимит Telegram.</p>
            <?php foreach (['synopsis'=>'Резюме серий: нейтральный первый этап','common'=>'Общие инструкции для текстов Лиры','main'=>'Основной анонс','reminder'=>'Напоминание','image_main'=>'Картинка основного анонса','image_reminder'=>'Картинка напоминания'] as $key=>$label): ?>
                <div class="form-group">
                    <label class="form-label" for="announcements_prompt_<?= $key ?>"><?= $label ?></label>
                    <p><?php $help=[
                        'synopsis'=>'Этап 1, нейтральный. Получает названия и ID серий, проверенные синопсисы или источники поиска и эту инструкцию. Общий системный промпт Лиры, её память и чат сюда не передаются. Результат — проверенные резюме для следующего этапа.',
                        'common'=>'Этап 2, общий для обоих постов. Дополняет основной системный промпт Лиры. Для каждого поста отдельно выбирается контекст ниже. Дата, время, ссылка и характер Лиры обязательны. Можно описать дебют по признаку is_first_publication; отдельного промпта первого поста нет.',
                        'main'=>'Этап 2, только основной пост. Используется вместе с общими инструкциями и характером Лиры. Серии, память, чат и дополнительные сведения поступают только при включённых флажках. Задаёт структуру и подробность основного анонса.',
                        'reminder'=>'Этап 2, только напоминание. Контекст выбирается независимо от основного поста. Отключи серии для простого приглашения без программы; этап резюме тогда не вызывается. reminder_minutes — срок до начала из настроек. Дата, время и ссылка сохраняются.',
                        'image_main'=>'Только картинка основного анонса. Получает этот промпт, замечания владельца и выбранные ниже источники. Системный промпт общения Лиры сюда не передаётся. Память и чат по умолчанию выключены; при включении используются только как тематическое вдохновение.',
                        'image_reminder'=>'Только картинка напоминания. Можно задать простой постер без серий и другой стиль. Все флажки независимы от основного изображения. Системный промпт общения Лиры сюда не передаётся.'
                    ]; echo $escape($help[$key]); ?></p>
                    <?php if (in_array($key,['main','reminder','image_main','image_reminder'],true)): ?>
                        <fieldset class="announcement-context" data-context="<?= $key ?>">
                            <legend>Что передавать для <?= str_starts_with($key,'image_')?'этой картинки':'этого текста' ?></legend>
                            <?php foreach (\Domain\AnnouncementContext::sources($key) as $source=>$label): $flag='announcements_'.$key.'_use_'.$source; ?>
                                <label for="<?= $flag ?>"><input type="hidden" name="<?= $flag ?>" value="0"><input type="checkbox" id="<?= $flag ?>" name="<?= $flag ?>" value="1" <?= $settings[$flag]==='1'?'checked':'' ?>> <?= $escape($label) ?></label>
                            <?php endforeach; ?>
                        </fieldset>
                    <?php endif; ?>
                    <textarea class="form-input" style="width:100%;box-sizing:border-box;resize:vertical" rows="5" maxlength="6000" required id="announcements_prompt_<?= $key ?>" name="announcements_prompt_<?= $key ?>"><?= $escape($settings['announcements_prompt_'.$key]) ?></textarea>
                </div>
            <?php endforeach; ?>
            <p>Для постов еженедельной серии обязательны дата, время, ссылка и номер. Описание события и ночной показ можно отключить. Характер Лиры остаётся, дополнительная память включается отдельно. Выключенные источники не передаются, старый вариант текста при смене состава контекста не используется. Источники могут пересекаться: например, включённый текст поста может содержать названия серий для картинки. Общий художественный стиль применяется только при включённом флажке.</p>
        </details>
        <button type="submit" class="btn btn-primary">Сохранить настройки анонсов</button>
    </form>
</div>
