<?php
use Domain\Auth;
/**
 * @var array $arResult
 */
?>
<div class="dashboard-columns">

    <!-- Левая колонка: Форма -->
    <div style="flex: 1; max-width: 400px;">
        <div class="card" id="command-form-card">
            <h3 class="dashboard-title" id="command-form-title">➕ Добавить Команду</h3>
            <form action="/api.php" method="post" id="bot-command-form">
                <input type="hidden" name="action" value="save_bot_command">
                <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrfToken() ?>">
                <input type="hidden" name="id" id="command-id" value="0">

                <div class="form-group">
                    <label class="form-label">Команда (например /joke)</label>
                    <input type="text" name="command_prefix" id="command_prefix" class="form-input" required>
                </div>

                <div class="form-group">
                    <label class="form-label">Краткое описание (для вас)</label>
                    <input type="text" name="description" id="command_description" class="form-input" required>
                </div>

                <div class="form-group">
                    <label class="form-label">Тип обработчика</label>
                    <select name="handler_type" id="handler_type" class="form-input">
                        <option value="text">Текстовый промпт (Обычный)</option>
                        <option value="schedule">Расписание (Спец. логика)</option>
                        <option value="poll">Опрос (Спец. логика)</option>
                        <option value="todo">Беклог /todo (без LLM)</option>
                        <option value="image">Картинка /нарисуй (генерация)</option>
                        <option value="image_chat">Сценка чата /нарисуйчат (режиссёр+генерация)</option>
                        <option value="attendance">Перекличка /перерыв (кнопка «Я тут!»)</option>
                        <?php if (!empty($arResult['supports_snowball'])): ?>
                            <option value="snowball">Снежок (зимняя команда)</option>
                        <?php endif; ?>
                        <option value="whats_new">Что нового (справки о функциях сайта)</option>
                        <option value="memory_add">Память /запомни (без LLM)</option>
                        <option value="memory_show">Память /память (без LLM)</option>
                        <option value="memory_forget">Память /забудь (без LLM)</option>
                        <option value="reminder">Напоминалки /напомни (LLM-парсер времени)</option>
                        <option value="recap">Личный итог вечера /штош (LLM, реплики вызвавшего)</option>
                        <option value="oc_set">Свой пони-облик /яос (память, без прав)</option>
                        <option value="ban">Бан /бан (модераторам — бан, остальным — жалоба с оценкой LLM)</option>
                        <option value="mute">Мут /мут (модераторам — мут, остальным — жалоба с оценкой LLM)</option>
                        <option value="unban">Разбан /разбан (модераторы: снять бан и мут)</option>
                    </select>
                </div>

                <div class="form-group">
                    <label class="form-label">Системный Промпт (Контекст)</label>
                    <textarea name="system_prompt" id="system_prompt" class="form-input" rows="8" placeholder="Инструкции боту для этой команды"></textarea>
                    <div style="font-size: 0.8em; color: #666; margin-top: 5px;">
                        В этом промпте боту объясняется, что он должен ответить. Если оставить пустым — будет стандартный ответ бота.
                    </div>
                </div>

                <div class="form-group">
                    <label style="display: flex; align-items: center; gap: 10px; cursor: pointer;">
                        <input type="checkbox" name="is_active" id="command_is_active" value="1" checked>
                        <span>Активна (включена)</span>
                    </label>
                </div>

                <div style="display: flex; gap: 10px;">
                    <button type="submit" class="btn-primary" style="flex: 1;">Сохранить</button>
                    <button type="button" class="btn-secondary" onclick="resetCommandForm()" id="cancel-edit-btn" style="display: none;">Отмена</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Правая колонка: Список -->
    <div style="flex: 2;">
        <div class="card">
            <h3 class="dashboard-title">🤖 Команды Бота</h3>

            <div class="dashboard-table-scroll" role="region" aria-label="Команды бота" tabindex="0">
            <table class="dashboard-table">
                <thead>
                    <tr>
                        <th width="50">ID</th>
                        <th>Команда</th>
                        <th>Описание</th>
                        <th>Тип</th>
                        <th>Статус</th>
                        <th style="text-align: right;">Действия</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($arResult['commands'])): ?>
                        <tr><td colspan="6" style="text-align:center;">Нет команд. Добавьте первую!</td></tr>
                    <?php else: ?>
                        <?php foreach ($arResult['commands'] as $cmd): ?>
                            <tr>
                                <td><?= $cmd['id'] ?></td>
                                <td style="font-family: monospace; color: #d63384; font-weight: bold;"><?= htmlspecialchars($cmd['command_prefix']) ?></td>
                                <td><?= htmlspecialchars($cmd['description']) ?></td>
                                <td>
                                    <?php
                                    // MLP-288 (AR7-L8): бейдж на каждый handler_type — раньше
                                    // poll/todo/image/image_chat показывались как «Text».
                                    $badges = [
                                        'schedule'   => ['Schedule', '#17a2b8'],
                                        'poll'       => ['Poll',     '#6f42c1'],
                                        'attendance' => ['Attendance', '#6f42c1'],
                                        'snowball'   => ['Снежок', '#426382'],
                                        'whats_new'  => ['Что нового', '#426382'],
                                        'todo'       => ['Todo',     '#fd7e14'],
                                        'image'      => ['Art',      '#d63384'],
                                        'image_chat' => ['ArtChat',  '#a83279'],
                                        'memory_add'    => ['Mem+',   '#8e44ad'],
                                        'memory_show'   => ['Mem?',   '#7d6ba0'],
                                        'memory_forget' => ['Mem-',   '#5d4a7a'],
                                        'reminder'      => ['Remind', '#0d6efd'],
                                        'recap'         => ['Recap',  '#20c997'],
                                        'oc_set'        => ['OC',     '#e83e8c'],
                                        'ban'           => ['Ban',    '#dc3545'],
                                        'mute'          => ['Mute',   '#6c757d'],
                                        'unban'         => ['Unban',  '#198754'],
                                        'text'       => ['Text',     '#28a745'],
                                    ];
                                    [$badgeLabel, $badgeColor] = $badges[$cmd['handler_type']] ?? ['Text', '#28a745'];
                                    ?>
                                    <span style="background: <?= $badgeColor ?>; color: white; padding: 2px 6px; border-radius: 4px; font-size: 0.8em;"><?= $badgeLabel ?></span>
                                </td>
                                <td>
                                    <?= $cmd['is_active'] ? '<span style="color: green;">✔️</span>' : '<span style="color: red;">❌</span>' ?>
                                </td>
                                <td style="text-align: right;">
                                    <button class="btn-xs btn-warning" data-cmd="<?= htmlspecialchars(json_encode($cmd), ENT_QUOTES, 'UTF-8') ?>" onclick="editCommand(JSON.parse(this.dataset.cmd))">✏️</button>
                                    <form action="/api.php" method="post" class="bot-command-delete-form" style="display: inline-block;">
                                        <input type="hidden" name="action" value="delete_bot_command">
                                        <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrfToken() ?>">
                                        <input type="hidden" name="id" value="<?= $cmd['id'] ?>">
                                        <button type="submit" class="btn-xs btn-danger">🗑</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
            </div>
        </div>
    </div>
</div>
