<?php
use Domain\Auth;
use Domain\WhatsNewManager;

$esc = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$url = static function (string $audience, $entry = ''): string {
    $params = ['wn_audience' => $audience];
    if ($entry !== '') {
        $params['wn_entry'] = $entry;
    }
    return '/dashboard/?' . http_build_query($params) . '#tab-whats-new';
};
$audience = $arResult['audience'];
$viewer = $audience === 'viewer';
$entry = $arResult['entry'];
$id = (int)($entry['id'] ?? 0);
$revision = (int)($entry['revision'] ?? 0);
$published = !empty($entry['is_published']);
$terms = WhatsNewManager::requiredTerms($entry['body'] ?? '');
$csrf = $esc(Auth::generateCsrfToken());
?>
<section class="card whats-new-card" aria-labelledby="whats-new-heading">
    <h2 class="dashboard-title" id="whats-new-heading">Что нового</h2>
    <nav class="whats-new-sections" aria-label="Разделы справочника">
        <?php foreach (['viewer' => 'Для зрителей', 'admin' => 'Справочник админа'] as $section => $label): ?>
            <a href="<?= $esc($url($section)) ?>" <?= $section === $audience ? 'aria-current="page"' : '' ?>><?= $label ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if (!empty($arResult['error'])): ?>
        <p><?= $esc($arResult['error']) ?></p>
        <a href="<?= $esc($url($audience)) ?>">К списку справок</a>
    <?php elseif (!$arResult['editing']): ?>
        <div class="whats-new-import">
            <div>
                <h3>Черновики из поставки</h3>
                <p>Осталось добавить <strong id="whats-new-missing"><?= (int)$arResult['missing'] ?></strong></p>
            </div>
            <form class="whats-new-form" method="post" action="/api.php">
                <input type="hidden" name="action" value="import_whats_new">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                <button type="submit" class="btn btn-outline-primary" <?= $arResult['missing'] ? '' : 'disabled' ?>>Добавить черновиками</button>
            </form>
        </div>
        <div class="whats-new-toolbar">
            <h3><?= $viewer ? 'Справки для зрителей' : 'Справки для администраторов' ?></h3>
            <a class="btn btn-primary" href="<?= $esc($url($audience, 'new')) ?>">Новая справка</a>
        </div>
        <?php if (!$arResult['entries']): ?>
            <p>В этом разделе пока нет справок.</p>
        <?php else: ?>
            <div class="dashboard-table-scroll" role="region" aria-label="Список справок" tabindex="0">
                <table class="dashboard-table" id="whats-new-list">
                    <thead><tr><th scope="col">№</th><th scope="col">Название</th><th scope="col">Дата выпуска (UTC)</th><?php if ($viewer): ?><th scope="col">Публикация</th><th scope="col">Анонс в чате</th><?php endif; ?></tr></thead>
                    <tbody>
                    <?php foreach ($arResult['entries'] as $row): ?>
                        <tr>
                            <td><?= (int)$row['id'] ?></td>
                            <td><a href="<?= $esc($url($audience, $row['id'])) ?>"><?= $esc($row['title']) ?></a></td>
                            <td><?= $row['released_at'] ? $esc(substr($row['released_at'], 0, 10)) : '—' ?></td>
                            <?php if ($viewer): ?>
                                <td><?= $row['is_published'] ? 'Опубликовано' : 'Черновик' ?></td>
                                <td>
                                    <?php if ($row['announcement_state'] === 'queued'): ?>
                                        В очереди
                                    <?php elseif ($row['announcement_state'] === 'sent'): ?>
                                        Анонсировано · <?= $esc($row['announced_at']) ?> UTC
                                    <?php elseif ($row['announcement_state'] === 'failed'): ?>
                                        Сбой · <?= $esc($row['announcement_error']) ?>
                                    <?php endif; ?>
                                    <?php if ($row['is_published'] && $row['released'] && in_array($row['announcement_state'], ['none', 'failed'], true)): ?>
                                        <form class="whats-new-form" method="post" action="/api.php">
                                            <input type="hidden" name="action" value="announce_whats_new">
                                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                            <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                            <input type="hidden" name="revision" value="<?= (int)$row['revision'] ?>">
                                            <button class="btn btn-outline-primary" type="submit"><?= $row['announcement_state'] === 'failed' ? 'Повторить' : 'Анонсировать в чат' ?></button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    <?php else: ?>
        <a href="<?= $esc($url($audience)) ?>">← К списку справок</a>
        <h3 class="whats-new-edit-title"><?= $id ? 'Справка №' . $id : 'Новая справка' ?><?= $viewer && $id ? ($published ? ' · Опубликовано' : ' · Черновик') : '' ?></h3>
        <form id="whats-new-editor" class="whats-new-form" method="post" action="/api.php">
            <input type="hidden" name="action" value="save_whats_new">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="audience" value="<?= $audience ?>">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="revision" value="<?= $revision ?>">
            <label class="form-label" for="whats-new-title">Название</label>
            <input class="form-input" type="text" name="title" id="whats-new-title" required maxlength="200" value="<?= $esc($entry['title'] ?? '') ?>">
            <?php if ($viewer): ?>
                <label class="form-label" for="whats-new-line">Строка списка</label>
                <input class="form-input" type="text" id="whats-new-line" name="list_line" maxlength="255" value="<?= $esc($entry['list_line'] ?? '') ?>">
            <?php endif; ?>
            <label class="form-label" for="whats-new-body">Полный текст</label>
            <textarea class="form-input" id="whats-new-body" name="body" rows="7" aria-describedby="whats-new-hint whats-new-terms"><?= $esc($entry['body'] ?? '') ?></textarea>
            <p id="whats-new-hint">Заключай названия кнопок и клавиш в «ёлочки».<?= $viewer ? ' Лира сохранит их дословно.' : '' ?></p>
            <p class="whats-new-terms">Обязательные слова — <span id="whats-new-terms"><?= $terms ? $esc(implode(', ', $terms)) : 'нет' ?></span></p>
            <?php if ($viewer): ?>
                <label class="form-label" for="whats-new-aliases">Синонимы (через запятую)</label>
                <input class="form-input" type="text" id="whats-new-aliases" name="aliases" value="<?= $esc(implode(', ', $entry['aliases'] ?? [])) ?>">
            <?php endif; ?>
            <div class="whats-new-metadata">
                <div>
                    <label class="form-label" for="whats-new-ticket">Задача</label>
                    <input class="form-input" type="text" id="whats-new-ticket" name="ticket" maxlength="80" value="<?= $esc($entry['ticket'] ?? '') ?>">
                </div>
                <div>
                    <label class="form-label" for="whats-new-date">Дата выпуска (UTC)</label>
                    <input class="form-input" type="datetime-local" step="1" id="whats-new-date" name="released_at" value="<?= $esc(str_replace(' ', 'T', $entry['released_at'] ?? '')) ?>">
                </div>
            </div>
            <div class="whats-new-actions">
                <button class="btn btn-primary" type="submit"><?= !$viewer ? 'Сохранить' : ($published ? 'Сохранить изменения' : 'Сохранить черновик') ?></button>
                <?php if ($viewer && $id): ?>
                    <button class="btn btn-outline-primary" type="submit" form="whats-new-publication"><?= $published ? 'Снять с публикации' : 'Опубликовать' ?></button>
                <?php endif; ?>
            </div>
            <?php if ($viewer && $id): ?><p id="whats-new-unsaved" hidden>Сохрани изменения перед сменой публикации.</p><?php endif; ?>
        </form>
        <?php if ($viewer && $id): ?>
            <form id="whats-new-publication" class="whats-new-form" method="post" action="/api.php">
                <input type="hidden" name="action" value="publish_whats_new">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="revision" value="<?= $revision ?>">
                <input type="hidden" name="published" value="<?= $published ? '0' : '1' ?>">
            </form>
        <?php endif; ?>
    <?php endif; ?>
    <p id="whats-new-feedback" role="status" aria-live="polite"></p>
</section>
