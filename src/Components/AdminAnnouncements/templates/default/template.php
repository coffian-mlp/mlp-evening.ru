<?php
$settings=\Domain\AnnouncementSettings::values();
$escape=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
$tz=new \DateTimeZone($settings['announcements_timezone']);
$when=static fn($v)=>(new \DateTimeImmutable(is_int($v)?'@'.$v:$v,new \DateTimeZone('UTC')))->setTimezone($tz)->format('d.m.Y H:i');
$moscow=static fn($v)=>(new \DateTimeImmutable($v,new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i');
$labels=['text_pending'=>'В очереди: текст','text_generating'=>'Генерируется текст','image_pending'=>'В очереди: изображение','image_generating'=>'Генерируется изображение','preview_pending'=>'Готов, ожидает отправки в личку','preview_sending'=>'Отправляется в личку','controls_pending'=>'Ожидает кнопок в Telegram','controls_sending'=>'Отправляются кнопки','pending'=>'Ожидает одобрения','approved'=>'Одобрен, запланирован','published'=>'Опубликован','cancelled'=>'Отменён','expired'=>'Срок истёк','uncertain'=>'Доставку нужно проверить','failed'=>'Ошибка','feedback_text'=>'Ожидает замечаний к тексту','feedback_image'=>'Ожидает замечаний к изображению','feedback_both'=>'Ожидает замечаний','sending'=>'Публикуется'];
?>
<section class="card announcement-overview">
    <h2 class="dashboard-title">Анонсы</h2>
    <button type="button" class="btn btn-primary announcement-edit-post" aria-expanded="false" aria-controls="announcement-new-editor">Новый анонс</button>
    <p>Создай отдельный пост на любую дату. Одобрить его можно здесь или в Telegram.</p>
    <?php if ($settings['announcements_token']==='' || (int)$settings['announcements_owner_id']<=0): ?>
        <p class="announcement-warning">Сначала задай бота, владельца и канал в настройках. Пока есть активные посты, эти настройки изменить нельзя.</p>
    <?php endif; ?>
    <?php if ($settings['announcements_enabled'] !== '1'): ?><p class="announcement-warning">Telegram-анонсы выключены. Черновики сохраняются, но генерация и отправка начнутся только после включения в настройках.</p><?php endif; ?>
    <?php $editorPost=null; include __DIR__.'/manual.php'; ?>
    <?php if (!empty($arResult['upcoming'])): $up=$arResult['upcoming']; ?>
        <h3><?= $escape($up['event']['title']) ?> — <?= $escape($when((int)$up['event']['real_start_time'])) ?></h3>
        <dl class="announcement-timeline">
            <?php foreach (['prepare_at'=>'Подготовка черновиков','main_at'=>'Основной пост','reminder_at'=>'Напоминание'] as $key=>$label): ?>
                <div><dt><?= $label ?></dt><dd><?= $escape($when((int)$up['schedule'][$key])) ?></dd></div>
            <?php endforeach; ?>
        </dl>
        <p>Часовой пояс: <?= $escape($settings['announcements_timezone']) ?>. Дата и время показа берутся из <a href="/dashboard/#tab-events">календаря</a>, плейлист — из снимка, закреплённого за этим показом.</p>
        <?php if ($settings['announcements_enabled']==='1'): ?>
            <form class="announcement-action-form" method="post" action="/api.php">
                <input type="hidden" name="action" value="announcement_post_action">
                <button class="btn btn-primary" type="submit" name="operation" value="prepare">Подготовить ближайший вечерок</button>
            </form>
            <p>Можно подготовить раньше срока. Если посты уже созданы, кнопка не меняет тексты и не отправляет дубликаты.</p>
        <?php endif; ?>
    <?php else: ?>
        <p><?= $escape($arResult['scheduleError']??'Для автоматической подготовки постов выбери еженедельное событие с плейлистом в настройках.') ?></p>
    <?php endif; ?>
    <p class="announcement-actions"><button type="button" class="btn btn-secondary announcement-refresh">Обновить статусы</button> <button type="button" class="btn btn-secondary announcement-go-journal">Журнал ошибок</button> <button type="button" class="btn btn-secondary announcement-go-settings">Настройки</button></p>
</section>
<section class="card" id="announcement-posts">
    <h3 class="dashboard-title">Посты и согласование</h3>
    <p>Одобрение назначает публикацию на указанное время. Если оно уже наступило, воркер опубликует пост при ближайшей проверке. Редактура и перегенерация снимают прежнее одобрение.</p>
    <?php if (!$arResult['posts']): ?><p>Постов пока нет.</p><?php endif; ?>
    <?php foreach ($arResult['posts'] as $r):
        $manual=$r['kind']==='manual';
        $canText=\Domain\ManualAnnouncement::canRegenerate($r,'text');
        $canImage=\Domain\ManualAnnouncement::canRegenerate($r,'image');
        $canBoth=\Domain\ManualAnnouncement::canRegenerate($r,'both');
        $editable=in_array($r['state'],['pending','approved','preview_pending','failed','feedback_text','feedback_image','feedback_both'],true) && time()<strtotime($r['expires_at'].' UTC');
        $cancelable=$editable || (in_array($r['state'],['text_pending','image_pending','controls_pending'],true) && time()<strtotime($r['expires_at'].' UTC'));
        $restorable=!$manual && $r['state']==='cancelled' && time()<strtotime($r['expires_at'].' UTC');
        $ready=$editable && \Domain\ManualAnnouncement::ready($r) && in_array($r['state'],['pending','preview_pending','failed'],true);
        $manualEditor=$manual && $cancelable && $r['state']!=='controls_pending';
    ?>
        <article class="announcement-post<?= $manual ? ' announcement-manual-post' : '' ?>" data-revision="<?= (int)$r['id'] ?>">
            <?php if ($manual): ?>
            <h4>Вручную · <?= $escape(\Domain\ManualAnnouncement::title($r)) ?> · версия <?= (int)$r['version'] ?></h4>
            <p><strong><?= $escape($labels[$r['state']]??$r['state']) ?></strong> · публикация <?= $moscow($r['due_at']) ?> МСК · не позже <?= $moscow($r['expires_at']) ?> МСК</p>
            <?php else: ?>
            <h4>#<?= (int)$r['stream_number'] ?> · <?= $r['kind']==='main'?'Основной анонс':'Напоминание' ?> · версия <?= (int)$r['version'] ?></h4>
            <p><strong><?= $escape($labels[$r['state']]??$r['state']) ?></strong> · публикация <?= $escape($when($r['due_at'])) ?> · показ <?= $escape($when($r['start_at'])) ?></p>
            <p>Публикация доступна до <?= $escape($when($r['expires_at'])) ?> · <?= $escape($settings['announcements_timezone']) ?></p>
            <?php endif; ?>
            <?php if ($r['state']==='uncertain'): ?><p class="announcement-warning">Telegram не подтвердил доставку. Автоматического повтора нет. Проверь личку и канал, затем используй /help в боте для подтверждения доставки.</p><?php endif; ?>
            <?php if ($r['last_error']): ?><p class="announcement-error">Последняя ошибка: <?= $escape(\Domain\AnnouncementError::describe($r['last_error'],json_decode($r['facts_json'],true)??[])) ?><?php if ($r['state']==='failed'): ?> Автоматические попытки закончились. <?= $manual ? 'Проверь пост и сохрани черновик ещё раз.' : 'Используй «Переделать текст», «Переделать картинку» или «Переделать оба» ниже.' ?><?php elseif ($r['retry_at'] && in_array($r['state'],['text_pending','image_pending','preview_pending','controls_pending','approved'],true)): ?> Следующая попытка: <?= $escape($manual ? $moscow($r['retry_at']).' МСК' : $when($r['retry_at'])) ?><?php endif; ?></p><?php endif; ?>
            <div class="announcement-preview">
                <?php if ($r['image_path'] && preg_match('~\A/upload/lyra/[A-Za-z0-9_-]+\.jpg\z~D',$r['image_path'])): ?><img src="<?= $escape($r['image_path']) ?>" alt="Изображение анонса" loading="lazy"><?php endif; ?>
                <div class="announcement-caption"><?= $escape($r['caption']??'Текст ещё не подготовлен.') ?></div>
            </div>
            <?php if ($editable || $cancelable || $restorable): ?>
                <form class="announcement-action-form" method="post" action="/api.php">
                    <input type="hidden" name="action" value="announcement_post_action">
                    <input type="hidden" name="revision_id" value="<?= (int)$r['id'] ?>">
                    <input type="hidden" name="nonce" value="<?= $escape($r['nonce']) ?>">
                    <div class="announcement-actions">
                        <?php if ($ready): ?><button type="submit" class="btn btn-primary" name="operation" value="approve">Одобрить публикацию</button><?php endif; ?>
                        <?php if ($manualEditor): ?><button type="button" class="btn btn-secondary announcement-edit-post" aria-expanded="false" aria-controls="announcement-edit-<?= (int)$r['id'] ?>">Изменить пост</button><?php endif; ?>
                        <?php if ($restorable): ?><button type="submit" class="btn btn-secondary" name="operation" value="both">Создать черновик заново</button><?php else: ?><button type="submit" class="btn btn-secondary" name="operation" value="cancel">Отменить пост</button><?php endif; ?>
                    </div>
                    <?php if ($editable && !$manual): ?><details class="announcement-details announcement-manual-edit">
                        <summary>Изменить текст вручную <span aria-hidden="true">▾</span></summary>
                        <p>Текст сохранится как есть, без перегенерации. Картинка останется прежней. Новую версию нужно одобрить заново.</p>
                        <label class="form-label">Текст поста<textarea name="caption" class="form-input" rows="8"><?= $escape($r['caption']??'') ?></textarea></label>
                        <p>Сохрани дату и время показа в формате «дд.мм.гггг чч:мм МСК» и ссылку https://mlp-evening.ru/. Лимит — 1024 символа вместе с номером; некоторые эмодзи занимают два символа. Номер добавится автоматически.</p>
                        <button type="submit" class="btn btn-secondary" name="operation" value="edit">Сохранить текст без генерации</button>
                    </details><?php endif; ?>
                    <?php if ($editable && ($canText || $canImage)): ?>
                    <details class="announcement-details announcement-regenerate">
                        <summary>Попросить Лиру переделать <span aria-hidden="true">▾</span></summary>
                        <label class="form-label">Замечания для модели<textarea name="feedback" class="form-input" rows="3" maxlength="2000" placeholder="Что изменить в следующем варианте"></textarea></label>
                        <div class="announcement-actions">
                            <?php if ($canText): ?><button type="submit" class="btn btn-secondary" name="operation" value="text">Переделать текст</button><?php endif; ?>
                            <?php if ($canImage): ?><button type="submit" class="btn btn-secondary" name="operation" value="image">Переделать картинку</button><?php endif; ?>
                            <?php if ($canBoth): ?><button type="submit" class="btn btn-secondary" name="operation" value="both">Переделать оба</button><?php endif; ?>
                        </div>
                    </details><?php endif; ?>
                </form>
                <?php if ($manualEditor) { $editorPost=$r; include __DIR__.'/manual.php'; } ?>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
</section>
<section class="card">
    <details class="announcement-details" id="announcement-journal">
        <summary>Журнал доставки и ошибок <span aria-hidden="true">▾</span></summary>
        <p>Последние 100 записей из текущего и предыдущего файла журнала. История сохраняется после успешной отправки; назначенный тогда повтор не означает, что пост всё ещё ждёт отправки. Текущий статус смотри в карточке поста.</p>
        <div class="announcement-journal-controls">
            <label><input type="checkbox" id="announcement-errors-only" checked> Только ошибки</label>
            <button type="button" class="btn btn-secondary" id="announcement-journal-refresh">Обновить журнал</button>
        </div>
        <p id="announcement-journal-status" role="status" aria-live="polite">Открой журнал, чтобы загрузить записи.</p>
        <ol id="announcement-journal-entries" aria-label="Записи журнала анонсов"></ol>
    </details>
</section>
<?php include dirname(__DIR__,3).'/AdminSettings/templates/announcements/template.php'; ?>
