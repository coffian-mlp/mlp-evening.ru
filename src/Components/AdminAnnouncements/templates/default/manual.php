<?php
/** @var ?array $editorPost */
$editorId = $editorPost ? 'announcement-edit-'.(int)$editorPost['id'] : 'announcement-new-editor';
$editorFacts = $editorPost ? json_decode($editorPost['facts_json'],true,512,JSON_THROW_ON_ERROR) : [];
$textMode = $editorFacts['text_mode'] ?? 'manual';
$imageMode = $editorFacts['image_mode'] ?? 'none';
$hasImage = !empty($editorPost['image_path']);
$formatMoscow = static fn(string $date) => (new DateTimeImmutable($date,new DateTimeZone('UTC')))
    ->setTimezone(new DateTimeZone('Europe/Moscow'))->format('Y-m-d\TH:i');
$useDefaultEnd = !$editorPost || strtotime($editorPost['expires_at'].' UTC') - strtotime($editorPost['due_at'].' UTC') === 86400;
?>
<form id="<?= $editorId ?>" class="announcement-action-form announcement-editor" method="post" action="/api.php" enctype="multipart/form-data"
      data-text-ready="<?= $textMode==='generate' && $editorPost['caption'] !== null ? '1' : '0' ?>"
      data-image-ready="<?= $imageMode==='generate' && $hasImage ? '1' : '0' ?>" autocomplete="off" hidden>
    <input type="hidden" name="action" value="announcement_post_action">
    <?php if ($editorPost): ?>
        <input type="hidden" name="revision_id" value="<?= (int)$editorPost['id'] ?>">
        <input type="hidden" name="nonce" value="<?= $escape($editorPost['nonce']) ?>">
    <?php endif; ?>
    <div class="announcement-editor-dates">
        <?php foreach (['due'=>'Публикация', 'expires'=>'Не публиковать позже'] as $key=>$label):
            $value=$editorPost && ($key==='due' || !$useDefaultEnd) ? $formatMoscow($editorPost[$key.'_at']) : '';
        ?>
        <fieldset>
            <legend><?= $label ?>, МСК</legend>
            <div class="announcement-datetime">
                <label class="form-label">Дата
                    <input class="form-input" type="date" name="<?= $key ?>_date" <?= $key==='due' ? 'required' : '' ?> value="<?= substr($value,0,10) ?>">
                </label>
                <label class="form-label">Время
                    <input class="form-input" type="time" name="<?= $key ?>_time" <?= $key==='due' ? 'required' : '' ?> value="<?= substr($value,11) ?>">
                </label>
            </div>
            <?php if ($key==='expires'): ?><small>Оставь поля пустыми, чтобы дать на публикацию сутки.</small><?php endif; ?>
        </fieldset>
        <?php endforeach; ?>
    </div>
    <div class="announcement-editor-content">
        <fieldset>
            <legend>Текст</legend>
            <div class="announcement-modes">
                <label><input type="radio" name="text_mode" value="manual" <?= $textMode==='manual' ? 'checked' : '' ?>> Написать вручную</label>
                <label><input type="radio" name="text_mode" value="generate" <?= $textMode==='generate' ? 'checked' : '' ?>> Попросить Лиру написать</label>
            </div>
            <div data-text="manual">
                <label class="form-label">Текст поста
                    <textarea class="form-input" name="caption" rows="7" required>
<?= $escape($editorPost['caption'] ?? '') ?></textarea>
                </label>
            </div>
            <div data-text="generate">
                <label class="form-label">Задание для текста
                    <textarea class="form-input" name="text_prompt" rows="6" maxlength="2000" required placeholder="О чём написать и какие факты сохранить">
<?= $escape($editorFacts['text_prompt'] ?? '') ?></textarea>
                </label>
                <small><?= $textMode==='generate' && $editorPost['caption'] !== null
                    ? 'Новое задание заменит текст. Чтобы отредактировать готовый вариант, выбери «Написать вручную».'
                    : 'Сохрани черновик. Когда текст будет готов, его можно будет отредактировать вручную.' ?></small>
            </div>
            <div class="announcement-counter">
                <output aria-live="polite"></output>
                <small>Без разметки. Некоторые эмодзи занимают два символа.</small>
            </div>
        </fieldset>
        <fieldset>
            <legend>Картинка</legend>
            <div class="announcement-modes">
                <label><input type="radio" name="image_mode" value="none" <?= $imageMode==='none' ? 'checked' : '' ?>> Без картинки</label>
                <label><input type="radio" name="image_mode" value="upload" <?= $imageMode==='upload' ? 'checked' : '' ?>> Загрузить файл</label>
                <label><input type="radio" name="image_mode" value="generate" <?= $imageMode==='generate' ? 'checked' : '' ?>> Нарисовать</label>
            </div>
            <div data-image="none">
                <small>Пост выйдет только с текстом. К нему можно добавить одну картинку, если текст укладывается в 1024 символа.</small>
            </div>
            <div data-image="upload">
                <label class="form-label"><?= $imageMode==='upload' && $hasImage ? 'Заменить картинку' : 'Файл для поста' ?>
                    <input type="file" class="form-input" name="image" accept="image/jpeg,image/png,image/webp" <?= $imageMode==='upload' && $hasImage ? '' : 'required' ?>>
                </label>
                <small>JPEG, PNG или WebP до 10 МБ. Сумма сторон до 10 000 пикселей, пропорции до 20:1.</small>
                <?php if ($imageMode==='upload' && $hasImage): ?><small>Без нового файла сохранится текущая картинка.</small><?php endif; ?>
                <p class="announcement-upload-error" role="alert" hidden></p>
                <img alt="Предпросмотр картинки" hidden>
            </div>
            <div data-image="generate">
                <label class="form-label">Описание картинки
                    <textarea class="form-input" name="image_prompt" rows="5" maxlength="2000" placeholder="Если оставить пустым, Лира нарисует по тексту поста">
<?= $escape($editorFacts['image_prompt'] ?? '') ?></textarea>
                </label>
                <small><?= $imageMode==='generate' && $hasImage ? 'Чтобы создать новую картинку, измени описание.' : 'Генерация начнётся после сохранения черновика.' ?></small>
            </div>
        </fieldset>
    </div>
    <p><?= $editorPost ? 'Сохранение черновика снимает одобрение.' : 'Черновик не публикуется без одобрения.' ?> «Запланировать» сохраняет и сразу одобряет готовый пост.</p>
    <div class="announcement-actions">
        <button type="submit" class="btn btn-secondary" name="operation" value="manual_save">Сохранить черновик</button>
        <button type="submit" class="btn btn-primary" name="operation" value="manual_schedule" disabled>Запланировать</button>
    </div>
</form>
