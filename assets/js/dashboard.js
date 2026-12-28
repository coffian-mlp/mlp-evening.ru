$(document).ready(function() {
    
    if (sessionStorage.getItem('announcementSettingsSaved')) {
        sessionStorage.removeItem('announcementSettingsSaved');
        window.showFlashMessage('Настройки анонсов сохранены. Расписание обновлено.','success');
    }
    // --- Логика переключения вкладок ---
    $(".nav-tile").click(function() {
        $(".nav-tile").removeClass("active");
        $(".tab-content").removeClass("active");
        $(this).addClass("active");
        
        var target = $(this).data("target");
        $(target).addClass("active");

        if(history.pushState) {
            history.pushState(null, null, target);
        } else {
            window.location.hash = target;
        } 

        // MLP-256: пользователи и модерация живут на одной вкладке
        if (target === '#tab-users') {
            loadUsers();
            loadPunishedUsers();
            loadAuditLogs();
        }
        if (target === '#tab-stickers') {
            loadStickers(1); // MLP-258: вкладка всегда открывается с первой страницы
        }
        if (target === '#tab-menu') {
            loadMenuItems(); // MLP-259
        }
    });

    // --- Открытие вкладки по хешу (при загрузке и при смене хеша) ---
    // MLP-256: мапа старых хешей (закладки до перегруппировки 10 → 7 вкладок)
    var legacyTabs = {
        '#tab-playlist': '#tab-episodes',
        '#tab-library': '#tab-episodes',
        '#tab-history': '#tab-episodes',
        '#tab-moderation': '#tab-users',
        '#tab-controls': '#tab-settings',
        '#tab-bot-commands': '#tab-bot'
    };
    function activateTabFromHash() {
        if (!window.location.hash) return;
        var hash = legacyTabs[window.location.hash] || window.location.hash;
        var $targetTile = $('.nav-tile[data-target="' + hash + '"]');
        if ($targetTile.length && !$targetTile.hasClass('active')) {
            $targetTile.click();
        }
    }
    if (window.location.hash) {
        setTimeout(function() {
            window.scrollTo(0, 0);
        }, 1);
        activateTabFromHash();
    }
    // MLP-256: смена хеша в открытой странице тоже переключает вкладку
    window.addEventListener('hashchange', activateTabFromHash);

    // --- Логика поиска по таблице серий ---
    $("#searchInput").on("keyup", function() {
        var value = $(this).val().toLowerCase();
        $("#fulltable tbody tr").filter(function() {
            $(this).toggle($(this).text().toLowerCase().indexOf(value) > -1)
        });
    });

    // --- Логика поиска по таблице пользователей ---
    $("#userSearchInput").on("keyup", function() {
        var value = $(this).val().toLowerCase();
        $("#users-table tbody tr").filter(function() {
            $(this).toggle($(this).text().toLowerCase().indexOf(value) > -1)
        });
    });

    // --- Логика сортировки таблицы (клиентская, для полных списков) ---
    // MLP-257: таблицы панели БД исключены — у них честная серверная сортировка.
    $('th').not('.db-admin-container th, .episode-catalogue th').click(function(){
        var table = $(this).parents('table').eq(0);
        var rows = table.find('tr:gt(0)').toArray().sort(comparer($(this).index()));
        this.asc = !this.asc;
        if (!this.asc){rows = rows.reverse()}
        for (var i = 0; i < rows.length; i++){table.append(rows[i])}
    });

    function comparer(index) {
        return function(a, b) {
            var valA = getCellValue(a, index), valB = getCellValue(b, index);
            return $.isNumeric(valA) && $.isNumeric(valB) ? valA - valB : valA.localeCompare(valB);
        }
    }

    function getCellValue(row, index){ return $(row).children('td').eq(index).text() }

    $('.announcement-refresh').on('click',function(){location.reload();});
    $('.announcement-go-settings').on('click',function(){document.getElementById('announcement-settings-form').scrollIntoView({behavior:'smooth'});});
    $('.announcement-go-journal').on('click',function(){var journal=document.getElementById('announcement-journal');journal.open=true;journal.scrollIntoView({behavior:'smooth'});});
    var announcementJournalLoading = false;
    function loadAnnouncementJournal() {
        if (announcementJournalLoading) return;
        announcementJournalLoading = true;
        var status = $('#announcement-journal-status');
        var entries = $('#announcement-journal-entries');
        var controls = $('#announcement-errors-only, #announcement-journal-refresh');
        controls.prop('disabled',true);
        status.text('Загрузка журнала…');
        $.ajax({url:'/api.php',type:'POST',dataType:'json',timeout:15000,data:{action:'get_announcement_log',errors_only:$('#announcement-errors-only').prop('checked')?'1':'0'}})
            .done(function(response) {
                entries.empty();
                if (!response.success) {status.text(response.message);return;}
                var rows = response.data.entries;
                rows.forEach(function(row) {
                    var item = $('<li>').addClass('announcement-journal-entry').toggleClass('announcement-journal-error',row.error);
                    $('<p>').addClass('announcement-journal-meta').text(row.at + (row.post?' · '+row.post:'')).appendTo(item);
                    $('<strong>').text(row.stage).appendTo(item);
                    $('<p>').text(row.reason).appendTo(item);
                    if (row.outcome) $('<p>').text(row.outcome).appendTo(item);
                    if (row.details) $('<small>').text(row.details).appendTo(item);
                    item.appendTo(entries);
                });
                status.text((rows.length?'Показано записей: '+rows.length+'.':'Записей с выбранным фильтром пока нет.')+' Часовой пояс: '+response.data.timezone+'.');
            })
            .fail(function(){entries.empty();status.text('Не удалось загрузить журнал. Попробуй обновить его ещё раз.');})
            .always(function(){announcementJournalLoading=false;controls.prop('disabled',false);});
    }
    $('#announcement-journal').on('toggle',function(){if(this.open)loadAnnouncementJournal();});
    $('#announcement-journal-refresh').on('click',loadAnnouncementJournal);
    $('#announcement-errors-only').on('change',loadAnnouncementJournal);

    $('.announcement-edit-post').on('click', function () {
        var editor = document.getElementById(this.getAttribute('aria-controls'));
        editor.hidden = !editor.hidden;
        this.setAttribute('aria-expanded', String(!editor.hidden));
        $(this).closest('form').find('[value=approve], .announcement-regenerate').prop('hidden', !editor.hidden);
        if (!editor.hidden) (editor.elements.event || editor.elements.due_date).focus();
    });

    $('.announcement-editor').each(function () {
        var form = this;
        var fields = form.elements;
        var preview = form.querySelector('img');
        var fileError = form.querySelector('.announcement-upload-error');
        var counter = form.querySelector('output');
        var fileReady = false;
        var events = JSON.parse(form.dataset.events || '{}');
        var selected = null;
        var standalone = {};
        var numberPreview = form.querySelector('.announcement-number-preview');

        function refreshBinding() {
            if (!fields.event) return null;
            var entry = events[fields.event.value];
            var role = fields.namedItem('role');
            var binding = entry && entry[role.value];
            if (selected === binding) return binding;
            form.querySelectorAll('[data-bound]').forEach(function (node) {node.hidden = !binding;});
            role.disabled = fields.number.disabled = !binding;
            fields.number.value = binding ? entry.number : '';
            form.querySelector('.announcement-selected-event').textContent = binding ? fields.event.selectedOptions[0].text : '';
            var confirm = fields.confirm_replace;
            confirm.disabled = confirm.parentElement.hidden = !binding || !binding.confirm;
            confirm.value = binding ? binding.confirm : '';
            confirm.checked = false;
            var warning = form.querySelector('[data-blocked]');
            warning.hidden = !binding || !binding.reason;
            warning.textContent = binding ? binding.reason : '';
            form.querySelector('[data-expiry]').textContent = binding
                ? 'Если оставить поля пустыми, действует срок этой роли.'
                : 'Оставь поля пустыми, чтобы дать на публикацию сутки.';
            if (form.id === 'announcement-new-editor') {
                ['due','expires'].forEach(function (key) {
                    var date = fields[key + '_date'];
                    var time = fields[key + '_time'];
                    if (!selected) standalone[key] = [date.value,time.value];
                    var values = binding ? binding.times[key + '_at'].split('T') : standalone[key];
                    date.value = values[0];
                    time.value = values[1];
                });
            }
            selected = binding;
            return binding;
        }

        function refreshEditor() {
            var binding = refreshBinding();
            var textMode = fields.text_mode.value;
            var imageMode = fields.image_mode.value;
            form.querySelectorAll('[data-text], [data-image]').forEach(function (panel) {
                panel.hidden = panel.dataset.text ? panel.dataset.text !== textMode : panel.dataset.image !== imageMode;
                panel.querySelectorAll('input, textarea').forEach(function (field) {field.disabled = panel.hidden;});
            });
            fields.expires_date.required = !!fields.expires_time.value;
            fields.expires_time.required = !!fields.expires_date.value;
            var textReady = textMode === 'manual' || (form.dataset.textReady === '1'
                && fields.text_prompt.value === fields.text_prompt.defaultValue);
            var caption = textMode === 'manual' ? fields.caption.value : fields.caption.defaultValue;
            // JavaScript string length is measured in UTF-16 code units.
            var limit = imageMode === 'none' ? 4096 : 1024;
            var prefix = binding ? binding.prefix : '';
            numberPreview.hidden = !binding;
            numberPreview.textContent = binding ? prefix + (textReady ? caption : '') : '';
            var left = limit - prefix.length - caption.length;
            counter.parentNode.hidden = !textReady;
            counter.textContent = left < 0 ? 'Сократи текст на ' + (-left) : 'Осталось ' + left + ' из ' + limit;
            counter.classList.toggle('announcement-too-long', left < 0);

            var imageReady = imageMode === 'none' || (imageMode === 'upload' && (fields.image.files.length ? fileReady : !fields.image.required))
                || (imageMode === 'generate' && form.dataset.imageReady === '1'
                    && fields.image_prompt.value === fields.image_prompt.defaultValue);
            var canSave = (!binding || (!binding.reason && (!binding.confirm || fields.confirm_replace.checked)))
                && !form.dataset.saving && fields.due_date.value && fields.due_time.value
                && (textReady ? caption.trim() && left >= 0 : fields.text_prompt.value.trim())
                && (imageMode !== 'upload' || imageReady);
            form.querySelector('[value=manual_save]').disabled = !canSave;
            form.querySelector('[value=manual_schedule]').disabled = !(canSave && textReady && imageReady);
        }

        function showUploadError(message) {
            fileError.textContent = message;
            fileError.hidden = false;
            refreshEditor();
        }

        fields.image.addEventListener('change', function () {
            fileReady = false;
            fileError.hidden = true;
            preview.hidden = true;
            preview.removeAttribute('src');
            var file = fields.image.files[0];
            if (!file) return;
            if (file.size > 10 * 1024 * 1024) return showUploadError('Размер файла превышает 10 МБ.');
            var url = URL.createObjectURL(file);
            var image = new Image();
            image.onload = function () {
                if (fields.image.files[0] !== file) return URL.revokeObjectURL(url);
                var w = image.naturalWidth, h = image.naturalHeight;
                if (w + h > 10000 || Math.max(w,h) > 20 * Math.min(w,h)) {
                    URL.revokeObjectURL(url);
                    return showUploadError('Размеры или пропорции картинки превышают лимит Telegram.');
                }
                preview.onload = function () {URL.revokeObjectURL(url);};
                preview.src = url;
                preview.hidden = false;
                fileReady = true;
                refreshEditor();
            };
            image.onerror = function () {
                URL.revokeObjectURL(url);
                if (fields.image.files[0] === file) showUploadError('Не удалось прочитать картинку. Выбери JPEG, PNG или WebP.');
            };
            image.src = url;
        });
        $(form).on('input change', refreshEditor);
        refreshEditor();
    });

    $('.announcement-action-form').on('submit', function(e) {
        e.preventDefault();
        var form = this;
        var button = e.originalEvent && e.originalEvent.submitter;
        if (!button) return;
        var operation = button.value;
        if ((operation === 'approve' || operation === 'manual_schedule') && !window.confirm('Одобрить публикацию по указанному расписанию? Если время уже наступило, пост будет опубликован при ближайшей проверке.')) return;
        if (operation === 'cancel' && !window.confirm('Отменить этот пост?')) return;
        if (operation === 'delegate' && !window.confirm('Вернуть автоматическую подготовку этой роли? Ручной пост останется в истории.')) return;
        var data = new FormData(form);
        data.set('operation', operation);
        if (form.classList.contains('announcement-editor')) {
            if (form.closest('.announcement-manual-edit')) {
                var card = form.closest('.announcement-post');
                data.set('revision_id',card.dataset.revision);
                data.set('nonce',card.querySelector('[name=nonce]').value);
            }
            ['due','expires'].forEach(function (prefix) {
                var date = data.get(prefix + '_date');
                data.set(prefix + '_at', date ? date + 'T' + data.get(prefix + '_time') : '');
                data.delete(prefix + '_date');
                data.delete(prefix + '_time');
            });
        }
        var post = $(form).closest('.announcement-post');
        var scope = post.length ? post : $(form);
        var buttons = scope.find('button');
        var editors = scope.is('.announcement-editor') ? scope : scope.find('.announcement-editor');
        editors.attr('data-saving', '1');
        var saved = false;
        buttons.prop('disabled', true);
        $.ajax({url:'/api.php',type:'POST',data:data,processData:false,contentType:false,dataType:'json'})
            .done(function(response) {
                window.showFlashMessage(response.message,response.type);
                if (response.success) {saved = true; location.reload();}
            })
            .fail(function(){window.showFlashMessage('Не удалось выполнить действие. Обнови страницу и проверь статус поста перед повтором.','error');})
            .always(function(){
                if (saved) return;
                buttons.prop('disabled', false);
                editors.removeAttr('data-saving').trigger('change');
            });
    });

    // --- AJAX обработка форм (Dashboard + User Modal + Mod Modals) ---
    // Исключаем специальные формы, у которых есть свои обработчики
    // MLP-255: #bot-command-form теперь тоже ходит в /api.php через этот обработчик.
    // Исключены формы DbAdmin: у #db-edit-form свой fetch (раньше двойной сабмит),
    // .db-filter-form — обычная GET-навигация (перехват ломал фильтр ошибкой JSON),
    // #db-export-form — скачивание CSV (не JSON).
    // При старом main.js форму выхода по-прежнему отправляет админка.
    $("form").not('form[data-logout-bound], #profile-form, #add-sticker-form, #create-pack-form, #zip-import-form, #edit-pack-form, .bot-command-delete-form, #db-edit-form, #db-export-form, .db-filter-form, .announcement-action-form, .whats-new-form').on("submit", function(e) {
        e.preventDefault(); 
        
        var $form = $(this);
        var $btn = $form.find("button[type='submit']");
        var originalText = $btn.text();
        
        if ($form.attr('id') === 'user-form') {
            var pass = $('#user_password').val();
            var id = $('#user_id').val();
            if (!id && !pass) {
                window.showFlashMessage("Пароль обязателен для нового пользователя", "error");
                return;
            }
        }

        $btn.prop("disabled", true).text("⏳...");

        // Use FormData for all forms to support files
        var formData = new FormData(this);

        $.ajax({
            url: $form.attr("action"),
            type: $form.attr("method"),
            data: formData,
            processData: false,
            contentType: false,
            dataType: "json",
            success: function(response) {
                if (response.data && response.data.reload) {
                    location.reload();
                    return;
                }

                window.showFlashMessage(response.message, response.type);
                
                if (response.success) {
                    var action = $form.find("input[name='action']").val();
                    
                    // Не очищаем поля для форм с настройками
                    if (action !== 'update_settings' && action !== 'update_announcements' && action !== 'save_stream_settings') {
                        $form.find("input[type='text'], input[type='number'], input[type='password'], input[type='url'], input[type='file'], textarea").val("");
                        // Reset selects if any
                        $form.find("select").prop('selectedIndex', 0);
                    }
                    if (action === 'update_announcements') {
                        sessionStorage.setItem('announcementSettingsSaved','1');
                        location.reload();
                        return;
                    }
                    
                    if (action === 'clear_watching_log') {
                        // MLP-256: таблица истории — по своему id (вкладки перегруппированы)
                        $("#watch-history-table tr:not(:first)").remove();
                        $("#watch-history-table").append("<tr><td colspan='3' style='text-align:center; color:#999;'>История пуста (обновите страницу)</td></tr>");
                    }
                    
                    if (action === 'save_user') {
                        closeUserModal();
                        loadUsers();
                    }
                    if (action === 'save_menu_item') { // MLP-259
                        closeModal('#menu-item-modal');
                        loadMenuItems();
                    }
                    if (action === 'ban_user' || action === 'mute_user') {
                        closeModal('#ban-modal');
                        closeModal('#mute-modal');
                        // Refresh both tables
                        loadUsers();
                        loadPunishedUsers();
                        loadAuditLogs();
                    }
                }
            },
            error: function(xhr, status, error) {
                window.showFlashMessage("❌ Ошибка соединения: " + error, "error");
            },
            complete: function() {
                if (!$btn.prop("disabled") === false) { 
                     $btn.prop("disabled", false).text(originalText);
                }
            }
        });
    });

    // --- Удаление команды бота (MLP-255): confirm + AJAX на /api.php ---
    $('.bot-command-delete-form').on('submit', function(e) {
        e.preventDefault();
        if (!confirm('Точно удалить?')) return;
        $.post('/api.php', $(this).serialize(), function(res) {
            if (res.success) {
                location.reload();
            } else {
                window.showFlashMessage(res.message, res.type);
            }
        }, 'json').fail(function() {
            window.showFlashMessage('❌ Ошибка соединения', 'error');
        });
    });

    // --- Обработка добавления стикера ---
    $('#add-sticker-form').on('submit', function(e) {
        // We handle this inside addSticker function logic or generic form logic?
        // Actually, generic logic handles files. But we want custom reload.
        e.preventDefault();
        var formData = new FormData(this);
        var btn = $(this).find('button');
        btn.prop('disabled', true);

        $.ajax({
            url: '/api.php',
            type: 'POST',
            data: formData,
            contentType: false,
            processData: false,
            success: function(res) {
                if (res.success) {
                    window.showFlashMessage(res.message, 'success');
                    loadStickers();
                    $('#add-sticker-form')[0].reset();
                    // Restore pack selection
                    $('#sticker-pack-select').val(window.currentPackId);
                } else {
                    window.showFlashMessage(res.message, 'error');
                }
            },
            complete: function() { btn.prop('disabled', false); }
        });
    });

    $('#create-pack-form').on('submit', function(e) {
        e.preventDefault();
        var formData = new FormData(this);
        var btn = $(this).find('button');
        btn.prop('disabled', true);
        
        $.ajax({
            url: '/api.php',
            type: 'POST',
            data: formData,
            contentType: false,
            processData: false,
            success: function(res) {
                if (res.success) {
                    window.showFlashMessage(res.message, 'success');
                    $('#create-pack-form')[0].reset();
                    loadPacks();
                } else {
                    window.showFlashMessage(res.message, 'error');
                }
            },
            complete: function() { btn.prop('disabled', false); }
        });
    });

    // --- Обработка формы редактирования пака ---
    $('#edit-pack-form').on('submit', function(e) {
        e.preventDefault();
        var formData = new FormData(this);
        var btn = $(this).find('button');
        btn.prop('disabled', true);
        
        $.ajax({
            url: '/api.php',
            type: 'POST',
            data: formData,
            contentType: false,
            processData: false,
            success: function(res) {
                window.showFlashMessage(res.message, res.success ? 'success' : 'error');
                if (res.success) {
                    closeModal('#pack-modal');
                    loadPacks();
                }
            },
            complete: function() { btn.prop('disabled', false); }
        });
    });

    $('#zip-import-form').on('submit', function(e) {
        e.preventDefault();
        var formData = new FormData(this);
        var btn = $(this).find('button');
        btn.prop('disabled', true).text('Распаковка...');

        $.ajax({
            url: '/api.php',
            type: 'POST',
            data: formData,
            contentType: false,
            processData: false,
            success: function(res) {
                window.showFlashMessage(res.message, res.success ? 'success' : 'error');
                if (res.success) {
                    $('#zip-import-form')[0].reset();
                    loadStickers();
                }
            },
            complete: function() { btn.prop('disabled', false).text('Загрузить ZIP'); }
        });
    });

    // --- Обработка формы профиля (Profile Page) ---
    $('#profile-form').on('submit', function(e) {
        e.preventDefault();
        const form = $(this);
        const btn = form.find('button[type="submit"]');
        const originalText = btn.text();
        
        btn.prop('disabled', true).text('Сохранение...');
        
        $.post(form.attr('action'), form.serialize(), function(res) {
            if (res.success) {
                showFlashMessage(res.message, 'success');
                if (res.data && res.data.reload) {
                    setTimeout(() => location.reload(), 1000);
                }
            } else {
                showFlashMessage(res.message || 'Ошибка сохранения', 'error');
                btn.prop('disabled', false).text(originalText);
            }
        }, 'json')
        .fail(function() {
            showFlashMessage('Ошибка сервера', 'error');
            btn.prop('disabled', false).text(originalText);
        });
    });

}); // End document.ready

    // --- Lightbox Logic ---
    // Removed: Using global lightbox in main.js
    
    // --- Глобальные функции ---

function loadUsers() {
    var $tbody = $('#users-table tbody');
    $tbody.html('<tr><td colspan="7" style="text-align:center;">Загрузка...</td></tr>');
    
    $.ajax({
        url: '/api.php',
        method: 'POST',
        data: { action: 'get_users' },
        dataType: 'json',
        success: function(res) {
            if (res.success) {
                $tbody.empty();
                if (res.data.users.length === 0) {
                    $tbody.html('<tr><td colspan="7" style="text-align:center;">Нет пользователей</td></tr>');
                    return;
                }
                
                res.data.users.forEach(function(u) {
                    var avatar = u.avatar_url 
                        ? `<img class="lightbox-trigger" role="button" tabindex="0" alt="Увеличить аватар" src="${escapeHtml(u.avatar_url)}" style="cursor:zoom-in;width:24px;height:24px;border-radius:50%;vertical-align:middle;margin-right:8px;border:1px solid #eee;">`
                        : '';
                    var nameDisplay = `<span style="color:${escapeHtml(u.chat_color || '#333')}; font-weight:bold;">${escapeHtml(u.nickname)}</span>`;

                    // Status
                    var status = '';
                    if (u.is_banned == 1) status += '<span class="status-badge old" title="'+escapeHtml((u.ban_reason || '') + ' · ' + banTermLabel(u.ban_until))+'">BANNED</span> ';
                    if (u.is_muted) status += '<span class="status-badge" style="background:orange;color:white;" title="Until: '+u.muted_until+'">MUTED</span>';
                    if (!status) status = '<span style="color:#aaa;">OK</span>';

                    var row = `
                        <tr>
                            <td>${u.id}</td>
                            <td>${escapeHtml(u.login)}</td>
                            <td>${avatar}${nameDisplay}</td>
                            <td><span class="status-badge ${u.role === 'admin' ? 'old' : 'fresh'}">${escapeHtml((u.roles||[u.role]).map(r=>({user:'Пользователь',moderator:'Модератор',admin:'Администратор',streamer:'Стример'}[r]||r)).join(', '))}</span></td>
                            <td>${status}</td>
                            <td>${u.created_at ? u.created_at : '-'}</td>
                            <td style="text-align: right;">
                                <button class="btn-warning" data-user="${escapeHtml(JSON.stringify(u))}" onclick="editUser(JSON.parse(this.dataset.user))" style="padding: 5px 10px; font-size: 0.9em;">✏️</button>
                                <button class="btn-danger" onclick="deleteUser(${u.id})" style="padding: 5px 10px; font-size: 0.9em;" title="Удалить">🗑️</button>
                                ${u.is_banned == 1 
                                    ? `<button class="btn-primary" onclick="unbanUser(${u.id})" style="padding: 5px 10px; font-size: 0.9em;" title="Разбанить">🕊️</button>`
                                    : `<button class="btn-danger" onclick='openBanModal(${u.id}, "${escapeHtml(u.nickname)}")' style="padding: 5px 10px; font-size: 0.9em;" title="Бан">🔨</button>`
                                }
                                ${u.is_muted 
                                    ? `<button class="btn-primary" onclick="unmuteUser(${u.id})" style="padding: 5px 10px; font-size: 0.9em;" title="Размутить">🗣️</button>`
                                    : `<button class="btn-warning" onclick='openMuteModal(${u.id}, "${escapeHtml(u.nickname)}")' style="padding: 5px 10px; font-size: 0.9em;" title="Мут">🤐</button>`
                                }
                            </td>
                        </tr>
                    `;
                    $tbody.append(row);
                });
            } else {
                var errorMsg = res.message || 'Неизвестная ошибка';
                $tbody.html('<tr><td colspan="7" style="text-align:center; color:red;">Ошибка: ' + escapeHtml(errorMsg) + '</td></tr>');
            }
        },
        error: function(xhr, status, error) {
             $tbody.html('<tr><td colspan="7" style="text-align:center; color:red;">Сбой сети: ' + escapeHtml(error) + ' <br> ' + xhr.responseText + '</td></tr>');
        }
    });
}

function loadPunishedUsers() {
    var $tbody = $('#punished-users-table tbody');
    $tbody.html('<tr><td colspan="5" style="text-align:center;">Загрузка...</td></tr>');
    
    $.ajax({
        url: '/api.php',
        method: 'POST',
        data: { action: 'get_users' }, // Reuse get_users and filter client-side
        dataType: 'json',
        success: function(res) {
            if (res.success) {
                $tbody.empty();
                
                var punished = res.data.users.filter(u => u.is_banned == 1 || u.is_muted);
                
                if (punished.length === 0) {
                    $tbody.html('<tr><td colspan="5" style="text-align:center;">В Понивилле все спокойно 😇</td></tr>');
                    return;
                }
                
                punished.forEach(function(u) {
                    var type = '';
                    if (u.is_banned == 1) type += 'BAN ';
                    if (u.is_muted) type += 'MUTE ';
                    
                    var expires = u.is_banned == 1 ? banTermLabel(u.ban_until) : (u.muted_until || '-'); // MLP-352: срок бана

                    var row = `
                        <tr>
                            <td>${escapeHtml(u.nickname)} (${escapeHtml(u.login)})</td>
                            <td><span class="status-badge old">${type}</span></td>
                            <td>${escapeHtml(u.ban_reason || '-')}</td>
                            <td>${expires}</td>
                            <td style="text-align: right;">
                                ${u.is_banned == 1 ? `<button class="btn-primary" onclick="unbanUser(${u.id})">Разбанить</button>` : ''}
                                ${u.is_muted ? `<button class="btn-primary" onclick="unmuteUser(${u.id})">Размутить</button>` : ''}
                            </td>
                        </tr>
                    `;
                    $tbody.append(row);
                });
            } else {
                 $tbody.html('<tr><td colspan="5" style="text-align:center; color:red;">Ошибка загрузки</td></tr>');
            }
        },
        error: function(xhr, status, error) {
             $tbody.html('<tr><td colspan="5" style="text-align:center; color:red;">Сбой сети: ' + escapeHtml(error) + '</td></tr>');
        }
    });
}

function loadAuditLogs() {
    var $tbody = $('#audit-logs-table tbody');
    $tbody.html('<tr><td colspan="6" style="text-align:center;">Загрузка...</td></tr>');
    
    $.ajax({
        url: '/api.php',
        method: 'POST',
        data: { action: 'get_audit_logs' },
        dataType: 'json',
        success: function(res) {
            if (res.success) {
                $tbody.empty();
                if (res.data.logs.length === 0) {
                    $tbody.html('<tr><td colspan="6" style="text-align:center;">В Понивилле все спокойно 📜</td></tr>');
                    return;
                }
                
                res.data.logs.forEach(function(log) {
                    var targetName = escapeHtml(log.target_nickname || log.target_login || '?');
                    var targetLink = log.target_id 
                        ? `<a href="#" onclick="openUserCard(${log.target_id}); return false;">${targetName}</a>`
                        : targetName;
                        
                    var row = `
                        <tr>
                            <td>${log.id}</td>
                            <td>${escapeHtml(log.mod_nickname || log.mod_login || 'System')}</td>
                            <td><b>${escapeHtml(log.action)}</b></td>
                            <td>${targetLink} (ID: ${log.target_id})</td>
                            <td>${escapeHtml(log.details || '')}</td>
                            <td>${log.created_at}</td>
                        </tr>
                    `;
                    $tbody.append(row);
                });
            } else {
                 $tbody.html('<tr><td colspan="6" style="text-align:center; color:red;">Ошибка загрузки логов</td></tr>');
            }
        },
        error: function(xhr, status, error) {
             $tbody.html('<tr><td colspan="6" style="text-align:center; color:red;">Сбой сети: ' + escapeHtml(error) + '</td></tr>');
        }
    });
}

// --- Modals ---

function openUserModal() {
    $('#user-modal').css('display', 'flex').hide().fadeIn(200);
    $('#user_id').val('');
    $('#user_login').val('');
    $('#user_nickname').val('');
    $('#user_email').val('');
    $('#user_avatar_file').val('');
    $('#user_avatar_url').val('');
    $('#user_chat_color').val('#6d2f8e');
    $('#user_password').val('');
    $('#user_roles input[type=checkbox]').prop('checked',false).filter('[value=user]').prop('checked',true);
    $('#user_font_preference').val('open_sans'); // Default font
    $('#user_font_scale').val(100);
    $('#user_font_scale_value').text('100%');
    $('#user-meta').hide();
    $('#user-socials-list').html('<small style="color:#999;">—</small>');
    $('#user-modal-title').text('Новый пони');

    // Init Pickers
    if (window.initColorPickers) window.initColorPickers();
    // Update active swatch manually for default
    $('.color-picker-ui .color-swatch').removeClass('active');
    $(`.color-picker-ui .color-swatch[data-color="#6d2f8e"]`).addClass('active');
}


function closeUserModal() {
    $('#user-modal').fadeOut(200);
}

function closeModal(selector) {
    $(selector).fadeOut(200);
}

function openUserCard(userId) {
    // Reuse the existing editUser logic but fetch fresh data first
    $.post('/api.php', { action: 'get_users' }, function(res) {
        if (res.success) {
            var user = res.data.users.find(u => u.id == userId);
            if (user) {
                editUser(user);
            } else {
                window.showFlashMessage("Пользователь не найден", "error");
            }
        }
    }, 'json');
}

function editUser(user) {
    $('#user-modal').css('display', 'flex').hide().fadeIn(200);
    $('#user_id').val(user.id);
    $('#user_login').val(user.login);
    $('#user_nickname').val(user.nickname);
    $('#user_email').val(user.email || '');
    $('#user_avatar_file').val('');
    $('#user_avatar_url').val(user.avatar_url || '');
    $('#user_chat_color').val(user.chat_color || '#6d2f8e');
    $('#user_password').val('');
    var roles=user.roles||['user',user.role];
    $('#user_roles input[type=checkbox]').each(function(){this.checked=this.value==='user'||roles.includes(this.value);});
    $('#user-modal-title').text('Редактировать пони');

    // MLP-258: дата регистрации + статусы (read-only)
    var created = user.created_at ? String(user.created_at).slice(0, 10) : '';
    $('#user-meta-created').text(created ? '📅 С нами с ' + created : '');
    var badges = '';
    if (parseInt(user.is_banned, 10) === 1) {
        badges += '<span class="badge badge-ban" title="' + escapeHtml(user.ban_reason || '') + '">🔨 Забанен ' + escapeHtml(banTermLabel(user.ban_until).toLowerCase()) + '</span>';
    }
    if (user.muted_until && new Date(user.muted_until.replace(' ', 'T') + 'Z') > new Date()) {
        badges += '<span class="badge badge-mute">🤐 Мут до ' + escapeHtml(user.muted_until) + ' UTC</span>';
    }
    if (!badges) badges = '<span class="badge badge-ok">✔ Активен</span>';
    $('#user-meta-badges').html(badges);
    $('#user-meta').css('display', 'flex');

    // Получаем опции пользователя (шрифт + размер шрифта).
    // Сначала сбрасываем слайдер — иначе при медленном/упавшем запросе
    // сохранится значение ПРЕДЫДУЩЕГО открытого юзера (ревью MLP-258).
    $('#user_font_scale').val(100);
    $('#user_font_scale_value').text('100%');
    $.post('/api.php', { action: 'get_user_options', user_id: user.id }, function(res) {
        if (res.success) {
            $('#user_font_preference').val(res.data.options.font_preference || 'open_sans');
            var scale = parseInt(res.data.options.font_scale, 10) || 100;
            $('#user_font_scale').val(scale);
            $('#user_font_scale_value').text(scale + '%');
        } else {
            $('#user_font_preference').val('open_sans');
        }
        if (window.syncCustomSelectLabel) window.syncCustomSelectLabel(document.getElementById('user_font_preference'));
    }, 'json');

    // MLP-258: соц-привязки с кнопкой отвязать
    loadUserSocials(user.id);

    // Init Pickers
    if (window.initColorPickers) window.initColorPickers();
    // Update active swatch
    const color = user.chat_color || '#6d2f8e';
    $('.color-picker-ui .color-swatch').removeClass('active');
    $(`.color-picker-ui .color-swatch[data-color="${color}"]`).addClass('active');
}

// MLP-258: соц-привязки в карточке пользователя
function loadUserSocials(userId) {
    var $box = $('#user-socials-list');
    $box.html('<small style="color:#999;">Загрузка...</small>');
    $.post('/api.php', { action: 'get_user_socials_admin', user_id: userId }, function(res) {
        if (!res.success || !res.data.socials || res.data.socials.length === 0) {
            $box.html('<small style="color:#999;">Нет привязок</small>');
            return;
        }
        $box.empty();
        res.data.socials.forEach(function(s) {
            var label = escapeHtml(s.provider) + (s.username ? ' (@' + escapeHtml(s.username) + ')' : '');
            var $item = $('<div class="user-social-item"><span>🔗 ' + label + '</span></div>');
            var $btn = $('<button type="button" class="btn-xs btn-danger" title="Отвязать">×</button>').click(function() {
                if (!confirm('Отвязать ' + s.provider + ' у этого пользователя?\nЕсли пони входила только через соцсеть — задайте ей пароль, иначе вход станет недоступен.')) return;
                $.post('/api.php', { action: 'unlink_social_admin', user_id: userId, provider: s.provider }, function(r) {
                    window.showFlashMessage(r.message, r.type);
                    if (r.success) loadUserSocials(userId);
                }, 'json');
            });
            $item.append($btn);
            $box.append($item);
        });
    }, 'json');
}


function deleteUser(id) {
    if (!confirm('Точно изгнать этого пони?')) return;
    
    $.ajax({
        url: '/api.php',
        method: 'POST',
        data: { action: 'delete_user', user_id: id },
        dataType: 'json',
        success: function(res) {
            window.showFlashMessage(res.message, res.type);
            if (res.success) {
                loadUsers();
            }
        },
        error: function(xhr, status, error) {
            window.showFlashMessage("Ошибка сети: " + error, 'error');
        }
    });
}

// --- Moderation Actions ---

function openBanModal(id, name) {
    $('#ban_user_id').val(id);
    $('#ban_username_display').text(name);
    $('#ban-modal').css('display', 'flex').hide().fadeIn(200);
}

function openMuteModal(id, name) {
    $('#mute_user_id').val(id);
    $('#mute_username_display').text(name);
    $('#mute-modal').css('display', 'flex').hide().fadeIn(200);
}

function unbanUser(id) {
    if (!confirm('Разбанить пользователя?')) return;
    $.post('/api.php', { action: 'unban_user', user_id: id }, function(res) {
        showFlashMessage(res.message, res.success ? 'success' : 'error');
        if(res.success) { loadUsers(); loadPunishedUsers(); loadAuditLogs(); }
    }, 'json');
}

function unmuteUser(id) {
    if (!confirm('Снять мут?')) return;
    $.post('/api.php', { action: 'unmute_user', user_id: id }, function(res) {
        showFlashMessage(res.message, res.success ? 'success' : 'error');
        if(res.success) { loadUsers(); loadPunishedUsers(); loadAuditLogs(); }
    }, 'json');
}

// --- Stickers Logic ---

// MLP-258: серверная пагинация (по 50) + превью с lazy + серверный фильтр по паку
var stickersPage = 1;
var stickersPackId = null;
var STICKERS_PER_PAGE = 50;

function loadStickers(page, skipPacks) {
    if (page) stickersPage = page;
    var $tbody = $('#stickers-table tbody');
    $tbody.html('<tr><td colspan="4" style="text-align:center;">Загрузка...</td></tr>');

    // Also refresh packs list to stay sync (кроме кликов по пак-фильтру)
    if (!skipPacks) loadPacks();

    $.post('/api.php', {
        action: 'get_stickers',
        limit: STICKERS_PER_PAGE,
        offset: (stickersPage - 1) * STICKERS_PER_PAGE,
        pack_id: stickersPackId || ''
    }, function(res) {
        if (res.success) {
            $tbody.empty();
            if (res.data.stickers.length === 0) {
                $tbody.html('<tr><td colspan="4" style="text-align:center;">Нет стикеров</td></tr>');
                renderStickersPagination(res.data.total || 0);
                return;
            }

            res.data.stickers.forEach(function(s) {
                var imgSrc = s.thumb_url || s.image_url;
                var row = `
                    <tr>
                        <td><img src="${escapeHtml(imgSrc)}" loading="lazy" class="sticker-preview-img" style="height: 32px; vertical-align: middle;"></td>
                        <td>:${escapeHtml(s.code)}:</td>
                        <td><small>${escapeHtml(s.pack_name || 'default')}</small></td>
                        <td style="text-align: right;">
                             <button class="btn-danger" onclick="deleteSticker(${s.id})" style="padding: 5px 10px; font-size: 0.9em;">🗑️</button>
                        </td>
                    </tr>
                `;
                $tbody.append(row);
            });
            renderStickersPagination(res.data.total || res.data.stickers.length);
        } else {
            $tbody.html(`<tr><td colspan="4" style="text-align:center; color:red;">Ошибка: ${escapeHtml(res.message)}</td></tr>`);
        }
    }, 'json').fail(function(xhr, status, error) {
         $tbody.html(`<tr><td colspan="4" style="text-align:center; color:red;">AJAX Error: ${escapeHtml(error)}</td></tr>`);
    });
}

function renderStickersPagination(total) {
    var totalPages = Math.max(1, Math.ceil(total / STICKERS_PER_PAGE));
    var $box = $('#stickers-pagination');
    if (!$box.length) {
        $box = $('<div id="stickers-pagination" style="margin-top:10px; display:flex; gap:8px; justify-content:center; align-items:center;"></div>');
        $('#stickers-table').after($box);
    }
    $box.empty();
    if (totalPages <= 1) return;

    if (stickersPage > 1) {
        $box.append($('<button class="btn-xs">←</button>').click(function() { loadStickers(stickersPage - 1); }));
    }
    $box.append(`<span style="padding:0 6px;">Стр. ${stickersPage} из ${totalPages} <small style="color:#999;">(${total} стикеров)</small></span>`);
    if (stickersPage < totalPages) {
        $box.append($('<button class="btn-xs">→</button>').click(function() { loadStickers(stickersPage + 1); }));
    }
}

function loadPacks() {
    $.post('/api.php', { action: 'get_packs' }, function(res) {
        if (res.success) {
            var $list = $('#packs-list');
            var $select = $('#sticker-pack-select');
            $list.empty();
            $select.empty().append('<option value="">-- Выбрать пак --</option>');
            
            res.data.packs.forEach(function(p) {
                // List Item
                var iconHtml = p.icon_url 
                    ? `<img src="${escapeHtml(p.icon_url)}" style="width:20px; height:20px; margin-right:5px; vertical-align:middle; border-radius:3px;">` 
                    : '';
                    
                var item = $(`<li class="pack-item">
                    <div class="pack-info">
                        ${iconHtml}
                        <span>${escapeHtml(p.name)} <small style="color:#999;">(${p.code})</small></span>
                    </div>
                    <div class="pack-actions">
                        <button class="btn-xs btn-warning edit-pack-btn" title="Редактировать">✏️</button>
                        <button class="btn-xs btn-danger delete-pack-btn" title="Удалить">🗑️</button>
                    </div>
                </li>`);
                
                if (p.author_name || p.author_url) item.find('.pack-info').append($('<small class="pack-author-label">').text('Автор: ' + (p.author_name || p.author_url)));

                // Click on text -> Select
                item.find('.pack-info').click(function() {
                    // Select logic for ZIP upload context
                    $('#zip-upload-card').show();
                    $('#zip-target-pack-name').text(p.name);
                    $('#zip-pack-id').val(p.id);
                    // Also select in dropdown
                    $('#sticker-pack-select').val(p.id);
                    window.currentPackId = p.id;
                    
                    // Highlight active item
                    // MLP-258: фильтр по паку — серверный (список постраничный,
                    // клиентское скрытие фильтровало бы только текущие 50 строк).
                    // Повторный клик по активному паку сбрасывает фильтр.
                    if (stickersPackId === p.id) {
                        stickersPackId = null;
                        $('.pack-item').removeClass('active');
                        $('#current-pack-label').text('');
                    } else {
                        stickersPackId = p.id;
                        $('.pack-item').removeClass('active');
                        item.addClass('active');
                        $('#current-pack-label').text(`(${p.name})`);
                    }
                    loadStickers(1, true);
                });

                // Восстанавливаем активный пак после пере-рендера списка
                if (stickersPackId === p.id) item.addClass('active');

                // Edit Action
                item.find('.edit-pack-btn').click(function(e) {
                    e.stopPropagation();
                    openEditPackModal(p);
                });

                // Delete Action
                item.find('.delete-pack-btn').click(function(e) {
                    e.stopPropagation();
                    deletePack(p.id, p.name);
                });
                
                $list.append(item);

                // Dropdown Option
                $select.append(`<option value="${p.id}">${escapeHtml(p.name)}</option>`);
            });

            // MLP-260: кастомный UI селекта строился по placeholder'у «Загрузка...» —
            // без перестройки он вечно показывает его и не даёт выбрать пак
            if (window.rebuildCustomSelect) window.rebuildCustomSelect($select[0]);
        } else {
             $('#packs-list').html('<li style="color:red">Ошибка: ' + escapeHtml(res.message) + '</li>');
             $('#sticker-pack-select').html('<option>Ошибка загрузки</option>');
             if (window.rebuildCustomSelect) window.rebuildCustomSelect($('#sticker-pack-select')[0]);
        }
    }, 'json').fail(function(xhr, status, error) {
         $('#packs-list').html('<li style="color:red">AJAX Error: ' + escapeHtml(error) + '</li>');
         $('#sticker-pack-select').html('<option>Сбой сети</option>');
         if (window.rebuildCustomSelect) window.rebuildCustomSelect($('#sticker-pack-select')[0]);
    });
}

// --- Pack Actions ---

function openEditPackModal(pack) {
    $('#edit_pack_id').val(pack.id);
    $('#edit_pack_name').val(pack.name);
    $('#edit_pack_code').val(pack.code);
    $('#edit_pack_author_name').val(pack.author_name || '');
    $('#edit_pack_author_url').val(pack.author_url || '');
    $('#pack-modal').css('display', 'flex').hide().fadeIn(200);
}

function deletePack(id, name) {
    if (!confirm(`Точно удалить пак "${name}"?\n\nВНИМАНИЕ: Все стикеры внутри будут удалены безвозвратно!`)) return;
    
    $.post('/api.php', { action: 'delete_pack', id: id }, function(res) {
        window.showFlashMessage(res.message, res.success ? 'success' : 'error');
        if (res.success) {
            loadPacks();
            // Reset right panel if deleted pack was selected
            if (window.currentPackId == id) {
                $('#zip-upload-card').hide();
                $('#sticker-pack-select').val('');
                loadStickers(); // Refresh all
            }
        }
    }, 'json');
}

function deleteSticker(id) {
    if (!confirm('Удалить этот стикер?')) return;
    
    $.post('/api.php', { action: 'delete_sticker', id: id }, function(res) {
        window.showFlashMessage(res.message, res.type);
        if (res.success) {
            loadStickers();
        }
    }, 'json');
}

// === Меню сайта (MLP-259) ===
var menuItemsFlatCache = [];

function loadMenuItems() {
    var $tbody = $('#menu-items-table tbody');
    $tbody.html('<tr><td colspan="7" style="text-align:center;">Загрузка...</td></tr>');

    $.post('/api.php', { action: 'get_menu_items' }, function(res) {
        if (!res.success) {
            $tbody.html(`<tr><td colspan="7" style="text-align:center; color:red;">Ошибка: ${escapeHtml(res.message)}</td></tr>`);
            return;
        }
        $tbody.empty();
        menuItemsFlatCache = [];

        var renderRow = function(item, isChild) {
            menuItemsFlatCache.push(item);
            var vis = { all: 'все', users: 'залогиненные', admins: 'админы' }[item.visibility] || item.visibility;
            var podacha = [];
            if (parseInt(item.show_in_header, 10)) podacha.push('шапка');
            if (parseInt(item.show_in_burger, 10)) podacha.push('бургер');
            var url = item.url
                ? `<span style="font-family:monospace; font-size:0.9em;">${escapeHtml(item.url)}</span>${parseInt(item.is_external, 10) ? ' ↗' : ''}`
                : '<em style="color:#999;">раскрывашка</em>';
            var row = `
                <tr data-id="${item.id}">
                    <td>
                        <button class="btn-xs" onclick="moveMenuItem(${item.id}, 'up')" title="Выше">↑</button>
                        <button class="btn-xs" onclick="moveMenuItem(${item.id}, 'down')" title="Ниже">↓</button>
                    </td>
                    <td>${isChild ? '<span style="color:#999;">└─</span> ' : ''}${escapeHtml(item.title)}</td>
                    <td>${url}</td>
                    <td><small>${vis}</small></td>
                    <td><small>${podacha.join(' + ') || '—'}</small></td>
                    <td>${parseInt(item.is_active, 10) ? '<span style="color:#7bc47f;">вкл</span>' : '<span style="color:#999;">выкл</span>'}</td>
                    <td style="text-align: right;">
                        <button class="btn-xs btn-warning" data-item="${escapeHtml(JSON.stringify(item))}" onclick="openMenuItemModal(JSON.parse(this.dataset.item))">✏️</button>
                        <button class="btn-xs btn-danger" onclick="deleteMenuItem(${item.id})">🗑</button>
                    </td>
                </tr>`;
            $tbody.append(row);
        };

        if (!res.data.items.length) {
            $tbody.html('<tr><td colspan="7" style="text-align:center;">Меню пустое — добавьте первый пункт</td></tr>');
        }
        res.data.items.forEach(function(item) {
            renderRow(item, false);
            (item.children || []).forEach(function(child) { renderRow(child, true); });
        });

        // Селект родителей: только корневые РАСКРЫВАШКИ (url пуст) — у родителя-ссылки
        // дети не рендерятся на сайте (сервер такой выбор тоже отклонит)
        var $parent = $('#menu_item_parent');
        $parent.find('option:not([value="0"])').remove();
        res.data.items.forEach(function(item) {
            if (!item.url) {
                $parent.append(`<option value="${item.id}">${escapeHtml(item.title)}</option>`);
            }
        });
        // MLP-260: перестроить кастомный UI после динамического заполнения
        if (window.rebuildCustomSelect) window.rebuildCustomSelect($parent[0]);
    }, 'json');
}

function openMenuItemModal(item) {
    $('#menu-item-modal').css('display', 'flex').hide().fadeIn(200);
    $('#menu_item_id').val(item ? item.id : '');
    $('#menu_item_title').val(item ? item.title : '');
    $('#menu_item_url').val(item && item.url ? item.url : '');
    $('#menu_item_parent').val(item && item.parent_id ? item.parent_id : '0');
    if (window.syncCustomSelectLabel) window.syncCustomSelectLabel(document.getElementById('menu_item_parent'));
    $('#menu_item_visibility').val(item ? item.visibility : 'all');
    if (window.syncCustomSelectLabel) window.syncCustomSelectLabel(document.getElementById('menu_item_visibility'));
    $('#menu_item_external').prop('checked', !!(item && parseInt(item.is_external, 10)));
    $('#menu_item_in_header').prop('checked', item ? !!parseInt(item.show_in_header, 10) : true);
    $('#menu_item_in_burger').prop('checked', item ? !!parseInt(item.show_in_burger, 10) : true);
    $('#menu_item_active').prop('checked', item ? !!parseInt(item.is_active, 10) : true);
    // Пункт с детьми не может стать чьим-то ребёнком — прячем селект;
    // и себя из вариантов родителя убираем (ревью L3)
    var hasChildren = item && menuItemsFlatCache.some(function(i) { return parseInt(i.parent_id, 10) === parseInt(item.id, 10); });
    $('#menu_item_parent').closest('.form-group').toggle(!hasChildren);
    $('#menu_item_parent option').prop('disabled', false);
    if (item) $(`#menu_item_parent option[value="${item.id}"]`).prop('disabled', true);
    $('#menu-item-modal-title').text(item ? 'Редактировать пункт' : 'Новый пункт меню');
}

function moveMenuItem(id, dir) {
    $.post('/api.php', { action: 'move_menu_item', id: id, dir: dir }, function(res) {
        if (res.success) loadMenuItems();
        else window.showFlashMessage(res.message, res.type);
    }, 'json');
}

function deleteMenuItem(id) {
    if (!confirm('Удалить пункт меню? Его вложенные пункты поднимутся на верхний уровень.')) return;
    $.post('/api.php', { action: 'delete_menu_item', id: id }, function(res) {
        window.showFlashMessage(res.message, res.type);
        if (res.success) loadMenuItems();
    }, 'json');
}

// MLP-352: срок бана — users.ban_until (UTC); пусто — бессрочный бан.
function banTermLabel(banUntil) {
    if (!banUntil) return 'Навсегда';
    var d = new Date(String(banUntil).replace(' ', 'T') + 'Z');
    if (isNaN(d.getTime())) return 'Навсегда';
    return 'до ' + d.toLocaleString('ru-RU', { timeZone: 'Europe/Moscow', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) + ' МСК';
}
