/**
 * Ядро чата (MLP-267, AR6-3) — ЕДИНЫЙ script для обоих шаблонов (popup и
 * embedded). База — бывший embedded/script.js (делегирование событий работает
 * и на статичном popup-DOM, и при reloadChatMessages, перетирающем innerHTML).
 * Режимные различия решаются feature-detection по DOM (см. метки MLP-267).
 * Подключается из ChatComponent::executeComponent(), шаблонных script.js нет.
 */
// Local Chat Logic using SSE (Server-Sent Events)
// Updated by Twilight Sparkle

$(document).ready(function() {
    const chatMessages = document.getElementById('chat-messages');

    // Wrapped account names can make the header taller than its base 60px.
    const chatTopBar = document.querySelector('.chat-top-bar');
    if (chatTopBar) {
        const updateHeaderHeight = () => {
            chatTopBar.parentElement.style.setProperty('--chat-header-height', chatTopBar.getBoundingClientRect().height + 'px');
        };
        updateHeaderHeight();
        if (window.ResizeObserver) new ResizeObserver(updateHeaderHeight).observe(chatTopBar);
        else window.addEventListener('resize', updateHeaderHeight);
    }

    // === Custom Tooltip Logic ===
    let tooltipTimeout;
    
    function showReactionTooltip(element) {
        const usersData = $(element).attr('data-users');
        if (!usersData) return;

        // Remove existing
        $('.reaction-user-tooltip').remove();

        const tooltip = $('<div class="reaction-user-tooltip"></div>');
        const list = $('<div class="reaction-tooltip-list"></div>');
        
        // Header
        const reactionType = $(element).data('reaction');
        const reactionIcon = REACTION_ICONS[reactionType] || '';
        tooltip.append(`<div class="reaction-tooltip-header">${reactionIcon} Реакции</div>`);

        // Parse Users: "Name|Color|Avatar;;Name2|..."
        const users = usersData.split(';;');
        users.forEach(userStr => {
            const parts = userStr.split('|');
            const name = parts[0] || 'Аноним';
            const color = parts[1] || '#ce93d8'; // Default lilac
            let avatar = parts[2] || '/assets/img/default-avatar.png';
            if (avatar === 'default-avatar.png') avatar = '/assets/img/default-avatar.png';

            const userRow = $(`
                <div class="reaction-tooltip-user">
                    <img src="${escapeHtml(avatar)}" class="reaction-tooltip-avatar">
                    <span class="reaction-tooltip-name" style="color: ${escapeHtml(color)}">${escapeHtml(name)}</span>
                </div>
            `);
            list.append(userRow);
        });

        tooltip.append(list);
        const stage = element.closest('.video-stage');
        $(stage || document.body).append(tooltip);

        // Position
        const rect = element.getBoundingClientRect();
        
        tooltip.css({
            position: stage ? 'fixed' : 'absolute',
            top: (rect.top + (stage ? 0 : window.scrollY) - tooltip.outerHeight() - 8) + 'px',
            left: (rect.left + (stage ? 0 : window.scrollX) + rect.width / 2) + 'px'
        });

        // Animate
        requestAnimationFrame(() => {
            tooltip.addClass('visible');
        });
    }

    function hideReactionTooltip() {
        const tooltip = $('.reaction-user-tooltip');
        tooltip.removeClass('visible');
        setTimeout(() => tooltip.remove(), 200);
    }

    // Delegated Tooltip Events
    $(document).on('mouseenter', '.reaction-item', function() {
        const el = this;
        clearTimeout(tooltipTimeout);
        tooltipTimeout = setTimeout(() => {
            showReactionTooltip(el);
        }, 300); // Small delay to prevent flashing
    });

    $(document).on('mouseleave', '.reaction-item', function() {
        clearTimeout(tooltipTimeout);
        hideReactionTooltip();
    });
    
    // Also hide on click (toggle)
    $(document).on('click', '.reaction-item', function() {
        hideReactionTooltip();
    });

    // === Reaction Logic 🦄 ===
    const REACTION_ICONS = {
        like: '👍',
        heart: '❤️',
        laugh: '😂',
        wow: '😮',
        fire: '🔥',
        party: '🎉',
        cool: '😎',
        think: '🤔',
        neutral: '😐',
        cry: '😢',
        eyes: '👀',
        dislike: '👎',
        skull: '💀',
        clown: '🤡',
        hundred: '💯',
        poop: '💩', eggplant: '🍆', hand: '✋', anchor: '⚓', pie: '🥧'
    };
    const REACTION_LABELS = {
        like: 'Нравится', heart: 'Сердце', laugh: 'Смех', wow: 'Удивление',
        fire: 'Огонь', party: 'Праздник', cool: 'Круто', think: 'Задумчивость',
        neutral: 'Без эмоций', cry: 'Грусть', eyes: 'Глазки', dislike: 'Не нравится',
        skull: 'Череп', clown: 'Клоун', hundred: 'Сто процентов', poop: 'Какашка', eggplant: 'Баклажан', hand: 'Ладонь', anchor: 'Якорь', pie: 'Пирог'
    };

    function toggleReaction(msgId, reaction) {
        if (!window.currentUserId) {
            showChatNotification("Войди, чтобы реагировать!", 'error');
            return;
        }
        
        $.post('/api.php', {
            action: 'toggle_reaction',
            message_id: msgId,
            reaction: reaction
        }, function(res) {
            if (res.success) {
                updateMessageReactions(msgId, res.data.reactions, res.data.action, reaction);
            } else {
                showChatNotification(res.message, 'error');
            }
        }, 'json');
    }

    function updateMessageReactions(msgId, reactions, action = null, myReaction = null) {
        const msgEl = $(`.chat-message[data-id="${msgId}"]`);
        if (!msgEl.length) return;
        
        const container = msgEl.find('.message-reactions');
        let myReactions = [];
        
        // Recover existing "my reactions" from DOM
        container.find('.reaction-item.active').each(function() {
            myReactions.push($(this).data('reaction'));
        });
        
        // Update "my reactions" based on action (if triggered by me)
        if (action === 'added' && myReaction) {
            if (!myReactions.includes(myReaction)) myReactions.push(myReaction);
        } else if (action === 'removed' && myReaction) {
            myReactions = myReactions.filter(r => r !== myReaction);
        }
        
        renderReactionsDOM(container, reactions, myReactions);
    }

    function reactionItemsHtml(reactions, myReactions) {
        let html = '';
        for (const [type, data] of Object.entries(reactions)) {
            const count = typeof data === 'object' && data !== null ? data.count : parseInt(data, 10);
            if (!(count > 0)) continue;

            const active = myReactions.includes(type);
            const users = data?.users ? ` data-users="${escapeHtml(data.users)}"` : '';
            html += `<button type="button" class="reaction-item${active ? ' active' : ''}"
                data-reaction="${escapeHtml(type)}" aria-pressed="${active}"${users}>
                ${escapeHtml(REACTION_ICONS[type] || type)} <span class="reaction-count">${escapeHtml(count)}</span>
            </button>`;
        }
        return html;
    }

    function renderReactionsDOM(container, reactions, myReactions) {
        const focused = container.find('.reaction-item:focus').attr('data-reaction');
        container.html(reactionItemsHtml(reactions, myReactions));

        // Add "Gray Thumb" Button (Trigger)
        // Using a DIV instead of BUTTON to allow valid nesting of the picker
        const addBtn = $('<div class="add-reaction-btn" role="button" tabindex="0" aria-label="Добавить реакцию" aria-expanded="false" title="Нравится (или выбери другое)">' +
            '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M1 21h4V9H1v12zm22-11c0-1.1-.9-2-2-2h-6.31l.95-4.57.03-.32c0-.41-.17-.79-.44-1.06L14.17 1 7.59 7.59C7.22 7.95 7 8.11 7 8.5V21h14c.83 0 1.54-.5 1.84-1.22l3.02-7.05c.09-.23.14-.47.14-.73v-1.91l-.01-.01L23 10z"/></svg>' +
            '</div>');
        container.append(addBtn);
        if (focused) {
            const next = container.find('.reaction-item').toArray().find(item => item.dataset.reaction === focused);
            (next || addBtn[0]).focus({preventScroll: true});
        }
    }

    const reactionHover = window.matchMedia('(hover: hover) and (pointer: fine)');

    function closeReactionPickers() {
        $(document).off('.reactionTransit');
        $('.reaction-picker').remove();
        $('.add-reaction-btn.active').removeClass('active').attr('aria-expanded', 'false').removeData('picker-mode');
    }

    function positionReactionPicker(picker, trigger) {
        const feed = trigger.closest('.chat-messages');
        const rotated = trigger.closest('.tv-pseudo') && matchMedia('(orientation: portrait)').matches;
        // В портретном псевдополноэкранном режиме CSS-оси сцены повёрнуты на 90°.
        const bounds = rect => rotated
            ? {left: rect.top, top: -rect.right, right: rect.bottom, bottom: -rect.left}
            : rect;
        const viewport = bounds({left: 0, top: 0, right: window.innerWidth, bottom: window.innerHeight});
        const button = bounds(trigger.getBoundingClientRect());
        const chat = feed ? bounds(feed.getBoundingClientRect()) : viewport;
        const chatLeft = chat.left + (feed?.clientLeft || 0);
        const chatTop = chat.top + (feed?.clientTop || 0);
        const left = Math.max(chatLeft, viewport.left);
        const right = Math.min(feed ? chatLeft + feed.clientWidth : chat.right, viewport.right);
        const top = Math.max(chatTop, viewport.top);
        const bottom = Math.min(feed ? chatTop + feed.clientHeight : chat.bottom, viewport.bottom);

        // Координаты абсолютного потомка отсчитываются от внутреннего края рамки кнопки.
        const originX = button.left + trigger.clientLeft;
        const originY = button.top + trigger.clientTop;
        const width = Math.min(232, right - left);
        const preferRight = button.left - chat.left < 220;
        const x = Math.max(left, Math.min(preferRight ? originX : originX + trigger.clientWidth - width, right - width));
        const above = originY - top;
        const below = bottom - (originY + trigger.clientHeight);
        picker.toggleClass('opens-down', below > above).css({left: x - originX, width});
        picker.css('max-height', Math.floor(Math.max(above, below)));
    }

    function showReactionPicker(msgId, btn, mode = 'hover') {
        if (btn.find('.reaction-picker').length) {
            $(document).off('.reactionTransit');
            btn.data('picker-mode', mode);
            return;
        }

        closeReactionPickers();
        btn.data('picker-mode', mode).addClass('active').attr('aria-expanded', 'true');
        
        const picker = $('<div class="reaction-picker"></div>');
        
        for (const [type, icon] of Object.entries(REACTION_ICONS)) {
            const label = REACTION_LABELS[type] || type;
            const item = $('<button type="button" class="reaction-picker-item"></button>')
                .attr({ 'data-reaction': type, 'title': label, 'aria-label': label })
                .text(icon);
            item.click(function(e) {
                e.stopPropagation();
                toggleReaction(msgId, type);
                closeReactionPickers();
            });
            picker.append(item);
        }
        
        positionReactionPicker(picker, btn[0]);
        btn.append(picker);
    }

    // Delegated Events for Reactions
    $(document).on('click', '.reaction-item', function(e) {
        e.stopPropagation();
        const msgId = $(this).closest('.chat-message').data('id');
        const reaction = $(this).data('reaction');
        toggleReaction(msgId, reaction);
    });

    // Touch compatibility mouse events must not open a picker before the tap completes.
    $(document).on('pointerover pointerdown touchstart', '.add-reaction-btn', function(e) {
        if ($(e.target).closest('.reaction-picker').length) return;
        $(this).data('reaction-pointer', e.type === 'touchstart' ? 'touch' : e.originalEvent.pointerType);
    });

    // Hover remains available for an actual mouse.
    $(document).on('mouseenter', '.add-reaction-btn', function(e) {
        if (!reactionHover.matches || ['touch', 'pen'].includes($(this).data('reaction-pointer'))) return;
        const msgId = $(this).closest('.chat-message').data('id');
        showReactionPicker(msgId, $(this));
    });

    $(document).on('mouseleave', '.add-reaction-btn', function(e) {
        if ($(this).data('picker-mode') !== 'hover') return;
        const picker = this.querySelector('.reaction-picker');
        if (!picker) return;

        // На диагонали указатель может пересечь текст или соседнюю плашку между
        // кнопкой и сеткой. Коридор удерживает сетку и пропускает клик по плашке.
        const button = this.getBoundingClientRect();
        const grid = picker.getBoundingClientRect();
        const between = event => event.clientX >= Math.min(button.left, grid.left)
            && event.clientX <= Math.max(button.right, grid.right)
            && event.clientY >= Math.min(button.top, grid.top)
            && event.clientY <= Math.max(button.bottom, grid.bottom);
        if (!e.relatedTarget || !between(e)) {
            closeReactionPickers();
            return;
        }
        $(document).off('.reactionTransit').on('mousemove.reactionTransit', event => {
            if (this.contains(event.target)) $(document).off('.reactionTransit');
            else if (!this.isConnected || !between(event)) closeReactionPickers();
        }).one('mouseleave.reactionTransit', closeReactionPickers);
    });

    // Mouse keeps the quick like; touch explicitly opens/closes the choice without voting.
    $(document).on('click', '.add-reaction-btn', function(e) {
        e.stopPropagation();
        if ($(e.target).closest('.reaction-picker').length) return;

        const btn = $(this);
        const msgId = $(this).closest('.chat-message').data('id');
        const pointer = e.originalEvent?.pointerType || btn.data('reaction-pointer');
        if (!reactionHover.matches || ['touch', 'pen'].includes(pointer) || e.originalEvent?.detail === 0) {
            if (btn.find('.reaction-picker').length && btn.data('picker-mode') !== 'hover') closeReactionPickers();
            else showReactionPicker(msgId, btn, 'tap');
            return;
        }
        toggleReaction(msgId, 'like');
    });

    $(document).on('keydown', '.add-reaction-btn', function(e) {
        if ($(e.target).closest('.reaction-picker').length) return;
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault(); e.stopPropagation();
            showReactionPicker($(this).closest('.chat-message').data('id'), $(this), 'keyboard');
        }
    });
    $(document).on('keydown mlp:close-reactions', function(e) {
        if (e.type === 'keydown' && e.key !== 'Escape') return;
        const trigger = $('.reaction-picker').closest('.add-reaction-btn')[0];
        if (trigger) { closeReactionPickers(); trigger.focus(); }
    });
    
    $(document).on('click', function(e) {
        if (!$(e.target).closest('.add-reaction-btn').length) {
            closeReactionPickers();
        }
    });

    // === Notification Logic (Title Alert) ===
    
    // Default Settings
    const defaultSettings = {
        chat_title_enabled: 'true'
    };

    // Load Settings from DB (injected via PHP) or fallback to defaults
    // window.userOptions is populated in index.php
    const userOpts = window.userOptions || {};
    
    let titleAlertEnabled = (userOpts.chat_title_enabled !== undefined) ? (userOpts.chat_title_enabled === 'true') : (defaultSettings.chat_title_enabled === 'true');

    // Helper to save option
    function saveOption(key, value) {
        if (!window.currentUserId) return; // Only for logged in users
        
        $.post('/api.php', {
            action: 'save_user_option',
            key: key,
            value: value
        });
    }

    // State
    let originalTitle = document.title;
    let unreadCount = 0;
    let windowFocused = true;
    let titleInterval = null;

    // Track Window Focus
    $(window).on('focus', function() {
        windowFocused = true;
        unreadCount = 0;
        if (titleInterval) {
            clearInterval(titleInterval);
            titleInterval = null;
        }
        document.title = originalTitle;
    }).on('blur', function() {
        windowFocused = false;
    });

    function toggleTitleAlert(enable) {
        titleAlertEnabled = enable;
        saveOption('chat_title_enabled', enable ? 'true' : 'false');
        updateNotificationUI();
    }

    // Update UI
    function updateNotificationUI() {
        const titleBtn = $('#toggle-title-alert');
        
        // MLP-267: в embedded кнопка — пункт меню (с подписью), в popup — иконка топ-бара.
        const titleLabel = $('#chat-menu-btn').length ? ' Моргание вкладки' : '';
        titleBtn.text((titleAlertEnabled ? '🔔' : '🔕') + titleLabel);
        titleBtn.toggleClass('active', titleAlertEnabled);

        $('#profile-title-toggle').prop('checked', titleAlertEnabled);
    }
    
    // Blink Title
    function blinkTitle() {
        if (!titleAlertEnabled || windowFocused) return;
        
        unreadCount++;
        
        if (!titleInterval) {
            let isOriginal = false;
            titleInterval = setInterval(() => {
                document.title = isOriginal ? originalTitle : `(${unreadCount}) Новые сообщения!`;
                isOriginal = !isOriginal;
            }, 1000);
        }
    }

    // Bind Events
    $('#toggle-title-alert').on('click', function() { toggleTitleAlert(!titleAlertEnabled); });
    $('#profile-title-toggle').on('change', function() { toggleTitleAlert(this.checked); });

    // Initialize UI immediately
    updateNotificationUI();
    
    // Remember the last pinned offset. A layout change can increase the
    // scroll range without moving the reader, even before 'scroll' fires.
    let followingLatest = true;
    let pinnedTop = 0;
    let readingAnchor = null;

    function projectedTop(state) {
        const row = state.id && chatMessages.querySelector('.chat-message[data-id="' + CSS.escape(state.id) + '"]');
        const edge = chatMessages.getBoundingClientRect().top + chatMessages.clientTop;
        const target = row ? chatMessages.scrollTop + row.getBoundingClientRect().top - edge - state.offset : state.top;
        return Math.max(0, Math.min(target, chatMessages.scrollHeight - chatMessages.clientHeight));
    }

    function followLatest(enabled) {
        followingLatest = enabled;
        if (enabled) readingAnchor = null;
        // Native scroll anchoring can otherwise move the offset when a row
        // above the viewport grows, just as another row below it expands.
        chatMessages.style.overflowAnchor = enabled || readingAnchor ? 'none' : '';
    }
    function scrollToBottom() {
        followLatest(true);
        chatMessages.scrollTop = chatMessages.scrollHeight;
        pinnedTop = chatMessages.scrollTop;
    }

    function updateFollowing() {
        const top = chatMessages.scrollTop;
        const max = chatMessages.scrollHeight - chatMessages.clientHeight;
        if (readingAnchor) {
            // Removing the composer or resizing the drawer can physically clamp a
            // reader to the bottom. Keep the logical row until the reader scrolls.
            const target = projectedTop(readingAnchor.state);
            if (Math.abs(top - Math.min(readingAnchor.top, max)) <= 1 || Math.abs(top - target) <= 1) {
                if (Math.abs(top - target) > 1) chatMessages.scrollTop = target;
                readingAnchor.top = chatMessages.scrollTop;
                return;
            }
            readingAnchor = null;
            followLatest(false);
        }
        const gap = max - top;
        if (gap <= 2) {
            followLatest(true);
            pinnedTop = top;
        } else if (top !== pinnedTop) {
            followLatest(false);
        }
    }

    function keepLatestVisible() {
        updateFollowing();
        if (followingLatest) scrollToBottom();
    }

    if (chatMessages) {
        chatMessages.addEventListener('chatpinned', updateFollowing);
        chatMessages.addEventListener('load', keepLatestVisible, true);
        chatMessages.addEventListener('scroll', updateFollowing, {passive: true});
    }

    // Reflow in the floating window can change the height of every row.
    // Preserve the first visible message and its offset across both layouts.
    if (chatMessages?.closest('#chat')) {
        window.MlpChatViewport = {
            capture(previous) {
                if (!chatMessages.clientHeight && previous) return previous;
                updateFollowing();
                if (readingAnchor) return readingAnchor.state;
                if (followingLatest) return {following: true};
                const top = chatMessages.scrollTop;
                if (previous && !previous.following && Math.abs(projectedTop(previous) - top) <= 1) return previous;
                const edge = chatMessages.getBoundingClientRect().top + chatMessages.clientTop;
                const row = Array.from(chatMessages.children).find(child =>
                    child.matches('.chat-message') && child.getBoundingClientRect().bottom > edge);
                return {following: false, top, id: row?.dataset.id,
                    offset: row ? row.getBoundingClientRect().top - edge : 0};
            },
            restore(state) {
                if (!state) return;
                contextMenu.hide();
                clearTimeout(tooltipTimeout);
                $('.reaction-user-tooltip').remove();
                if (state.following) {
                    scrollToBottom();
                    return;
                }
                readingAnchor = document.querySelector('.video-stage.tv-active') ? {state, top: 0} : null;
                followLatest(false);
                chatMessages.scrollTop = projectedTop(state);
                if (readingAnchor) readingAnchor.top = chatMessages.scrollTop;
            }
        };
    }

    if (chatMessages && window.ResizeObserver) {
        // Both the viewport and individual rows can change size after layout
        // (wrapped controls, fonts, images, or an asynchronously mounted poll).
        const sizes = new ResizeObserver(keepLatestVisible);
        sizes.observe(chatMessages);
        for (const row of chatMessages.children) sizes.observe(row, {box: 'border-box'});
        new MutationObserver(records => {
            if (records.every(record => record.target.closest('.add-reaction-btn, .reaction-picker'))) return;
            for (const record of records) {
                if (record.target !== chatMessages) continue;
                for (const row of record.removedNodes) {
                    if (row.nodeType === 1) sizes.unobserve(row);
                }
                for (const row of record.addedNodes) {
                    if (row.nodeType === 1) sizes.observe(row, {box: 'border-box'});
                }
            }
            keepLatestVisible();
        }).observe(chatMessages.parentElement, {childList: true, subtree: true});
    }

    // Connection Instances
    let centrifugeInstance = null;
    let evtSourceInstance = null;
    
    // Calculate Clock Skew
    // window.serverTime is PHP time() (seconds)
    // Date.now() is Client time (milliseconds)
    // skew = ServerTime - ClientTime
    let timeSkew = 0;
    if (window.serverTime) {
        const clientNowSeconds = Math.floor(Date.now() / 1000);
        timeSkew = window.serverTime - clientNowSeconds;
    }
    
    // Store Page Load Server Time to filter history notifications
    // We add a small buffer (e.g. 1 sec) so we don't miss messages arriving *right now*
    const startClientTime = Date.now() / 1000;
    window.chatStartServerTime = startClientTime + timeSkew;

    // Helper for Chat Notifications
    function showChatNotification(message, type = 'info') {
        const area = $('#chat-notification-area');
        if (!area.length) {
            // Fallback to global flash message if area not found
            if (window.showFlashMessage) window.showFlashMessage(message, type);
            return;
        }

        // Remove existing to prevent overlap (since absolute positioned)
        area.empty();

        const notification = $('<div class="chat-notification"></div>')
            .addClass(type)
            .text(message);
        
        area.append(notification);
        notification.fadeIn(200);

        // Auto hide
        setTimeout(() => {
            notification.fadeOut(300, () => {
                notification.remove();
            });
        }, 3000);

        // Click to close
        notification.on('click', function() {
            $(this).remove();
        });
    }

    // Append message to UI
    function createMessageElement(data) {
        const div = document.createElement('div');
        div.className = 'chat-message';
        div.dataset.id = data.id; // Store message ID
        div.dataset.userId = data.user_id; // Store User ID for moderation
        div.dataset.userRole = data.role || 'user'; // Store User Role for moderation check
        div.dataset.timestamp = data.created_at; // Store ISO timestamp for calculations

        // Store raw message for editing
        if (data.raw_message) {
             div.dataset.raw = data.raw_message;
        }

        // Check for Mention (Direct @Nick)
        const myNick = window.currentUserNickname || window.currentUsername;
        let isMentioned = false;
        
        const mentionContent = document.createElement('template');
        mentionContent.innerHTML = data.message || '';
        isMentioned = Array.from(mentionContent.content.querySelectorAll('.md-mention[data-mention-user-id]'))
            .some(node => String(node.dataset.mentionUserId) === String(window.currentUserId));
        if (isMentioned) div.classList.add('message-mentioned');

        // Check for Quote Mention (Soft Highlight)
        // If NOT directly mentioned, but one of the quotes is mine
        if (!isMentioned && data.quotes && data.quotes.length > 0 && window.currentUserId) {
            // Check if any quote author is me (by username comparison, as quotes stores username snapshot usually)
            // But better to check original ID? We don't have original author ID in quote object easily,
            // quotes array in msg usually has: id, username, message, etc.
            // Let's check by username.
            const isQuoted = data.quotes.some(q => q.username === myNick);
            
            if (isQuoted) {
                div.classList.add('message-quoted');
            }
        }
        
        // Format time (HH:MM)
        // Since backend now sends ISO 8601 (e.g. 2023-10-27T10:00:00Z), we can parse it directly
        const date = new Date(data.created_at);
        const timeStr = date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        
        // Color & Avatar
        const colorStyle = data.chat_color ? `style="color: ${escapeHtml(data.chat_color)}"` : '';
        let avatarUrl = data.avatar_url ? escapeHtml(data.avatar_url) : '/assets/img/default-avatar.png';
        // Fix for old relative paths or just filenames being treated as uploads
        if (avatarUrl === 'default-avatar.png') avatarUrl = '/assets/img/default-avatar.png';
        
        const avatarHtml = `<img src="${avatarUrl}" class="chat-avatar" alt="">`;

        // Format message (handles quotes and fixes double escaping)
        // Backend already uses htmlspecialchars(), so data.message is safe HTML entities.
        function formatMessage(text) {
            // Stickers Logic 🦄
            // window.stickerMap is injected in index.php { code: url, ... }
            if (window.stickerMap) {
                // We use a regex to match :code:
                // Note: text is already HTML escaped, so special chars are entities. 
                // But colons are safe.
                // We assume codes are alphanumeric + underscore.
                text = text.replace(/:([a-zA-Z0-9_]+):/g, function(match, code) {
                    if (window.stickerMap[code]) {
                        return `<img src="${window.stickerMap[code]}" class="chat-sticker" alt=":${code}:" title=":${code}:">`;
                    }
                    return match;
                });
            }

            // Опросы: маркер [[poll:ID]] → точка монтирования виджета (MLP-239).
            // Текст уже HTML-escaped, но [[poll:N]] спецсимволов не содержит и доживает целым.
            text = text.replace(/\[\[poll:(\d+)\]\]/g, function(match, id) {
                return `<div class="poll-widget" data-poll-id="${id}"></div>`;
            });

            text = text.replace(/\[\[command:(\d+)\]\]/g, function(match, id) {
                return `<div class="command-interaction" data-interaction-id="${id}"></div>`;
            });

            // New lines
            return text.replace(/\n/g, '<br>');
        }
        
        // Quoted Cards HTML
        let quotesHtml = '';
        if (data.quotes && data.quotes.length > 0) {
            data.quotes.forEach(q => {
                 let qAvatar = q.avatar_url ? escapeHtml(q.avatar_url) : '/assets/img/default-avatar.png';
                 if (qAvatar === 'default-avatar.png') qAvatar = '/assets/img/default-avatar.png';
                 
                 const qColor = q.chat_color ? `style="color: ${escapeHtml(q.chat_color)}"` : '';
                 let qContent = q.message || '';
                 if (q.deleted) {
                     qContent = '<em style="color:#999;">Сообщение удалено</em>';
                 }
                 
                 quotesHtml += `
                    <div class="quote-card" data-id="${q.id}">
                        <div class="quote-header">
                            <span class="quote-author" ${qColor}>${escapeHtml(q.username)}</span>
                            <div style="display:flex; gap:5px; align-items:center;">
                                <span>${new Date(q.created_at).toLocaleTimeString([], {hour: '2-digit', minute:'2-digit'})}</span>
                                <a href="#" class="quote-link-btn" title="Перейти к сообщению" data-target-id="${q.id}">🔗</a>
                            </div>
                        </div>
                        <div class="quote-content">${qContent}</div>
                    </div>
                 `;
            });
        }

        // Actions (Edit/Delete/Quote)
        let actionsHtml = '';
        const isMyMessage = (window.currentUserId && parseInt(data.user_id) === parseInt(window.currentUserId));
        const canModerate = (window.currentUserRole === 'admin' || window.currentUserRole === 'moderator');
        
        // Target Role logic for Moderation
        const targetRole = data.role || 'user';
        let canPunish = false;
        
        if (canModerate && !isMyMessage) {
            if (window.currentUserRole === 'admin') {
                // Admin can punish anyone EXCEPT other admins
                if (targetRole !== 'admin') {
                    canPunish = true; 
                }
            } else if (window.currentUserRole === 'moderator') {
                // Moderator can punish only normal users
                canPunish = (targetRole === 'user');
            }
        }

        // Quote button (Available for everyone if not deleted)
        if (!data.deleted) {
            actionsHtml += `<button class="chat-action-btn quote-btn" title="Цитировать">❝</button>`;
        }

        // Fix for Timezone Diff using Skew:
        // We want to compare Message Time vs Server Time (calculated via client time + skew)
        // Message Date (object) is correct local time (from UTC).
        // Corrected Now = Date.now() + skew*1000
        const correctedNow = new Date(Date.now() + (timeSkew * 1000));
        const diffMinutes = (correctedNow - date) / 1000 / 60;
        
        // Check 10 mins limit (allow small negative drift -1m just in case)
        const isRecent = diffMinutes >= -1 && diffMinutes < 10; 

        if ((isMyMessage && isRecent) || canModerate) {
            // Edit only for self and recent
            if (isMyMessage && isRecent) {
                actionsHtml += `<button class="chat-action-btn edit-btn" title="Редактировать">✎</button>`;
            }
            // Delete for self or Admin (ALWAYS allowed for self)
            if (isMyMessage || canModerate) {
                actionsHtml += `<button class="chat-action-btn delete-btn" title="Удалить">🗑</button>`;
            }
        } else if (isMyMessage) {
            // Even if not recent, allow delete for self
             actionsHtml += `<button class="chat-action-btn delete-btn" title="Удалить">🗑</button>`;
        }

        // Add Mod Menu Button if allowed to punish
        if (canPunish) {
             actionsHtml += `<button class="chat-action-btn mod-menu-btn" title="Модерация">⚡</button>`;
        }

        // Закреп: одна кнопка по состоянию (MLP-253, вынесено из контекстного меню).
        const isModUser = (window.currentUserRole === 'admin' || window.currentUserRole === 'moderator');
        if (isModUser && !data.deleted) {
             actionsHtml += `<button class="chat-action-btn pin-btn" title="Закрепить">📌</button>`;
        }

        let editedMark = '';
        if (data.edited_at) {
            const editDate = new Date(data.edited_at);
            editedMark = `<span class="edited-mark" title="Отредактировано: ${editDate.toLocaleString()}">(изм.)</span>`;
        }
        
        // Debug display inside message (Temporary) - hidden now
        const debugInfo = ''; 

        // Reactions HTML
        let reactionsHtml = '<div class="message-reactions">';
        reactionsHtml += reactionItemsHtml(data.reactions || {}, data.my_reactions || []);
        reactionsHtml += `<div class="add-reaction-btn" role="button" tabindex="0" aria-label="Добавить реакцию" aria-expanded="false" title="Нравится (или выбери другое)">
            <svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M1 21h4V9H1v12zm22-11c0-1.1-.9-2-2-2h-6.31l.95-4.57.03-.32c0-.41-.17-.79-.44-1.06L14.17 1 7.59 7.59C7.22 7.95 7 8.11 7 8.5V21h14c.83 0 1.54-.5 1.84-1.22l3.02-7.05c.09-.23.14-.47.14-.73v-1.91l-.01-.01L23 10z"/></svg>
        </div></div>`;

        // Deleted State Special Content
        if (data.deleted) {
             let restoreHtml = '';
             // Check if can restore: Admin OR (My Message AND Deleted recently)
             if (canModerate || isMyMessage) {
                 if (canModerate) {
                     // Admins can always restore
                     restoreHtml = `<button class="chat-action-btn restore-btn" title="Восстановить">↺</button>`;
                 } else if (data.deleted_at) {
                     // Users within 10 mins
                     const delDate = new Date(data.deleted_at);
                     // Using correctedNow for consistency
                     const delDiff = (correctedNow - delDate) / 1000 / 60;
                     // Logic: recently deleted (0-10m)
                     if (delDiff >= -1 && delDiff < 10) {
                         restoreHtml = `<button class="chat-action-btn restore-btn" title="Восстановить">↺</button>`;
                     }
                 }
             }

             div.innerHTML = `
                <div class="chat-avatar-wrapper">
                    ${avatarHtml}
                </div>
                <div class="chat-content">
                    <div class="chat-header">
                        <div class="user-info">
                            <span class="username" ${colorStyle}>${escapeHtml(data.username)}</span>
                            <span class="chat-actions">${restoreHtml}</span>
                        </div>
                        <span class="meta-info">
                            <span class="timestamp" title="${data.created_at}">${timeStr}</span>
                        </span>
                    </div>
                    ${quotesHtml}
                    <div class="chat-text" style="color:#999; font-style:italic;">
                        Сообщение удалено
                    </div>
                </div>
            `;
            // Note: We return the div, we don't append it here anymore for createMessageElement
        } else {
            div.innerHTML = `
                <div class="chat-avatar-wrapper">
                    ${avatarHtml}
                </div>
                <div class="chat-content">
                    <div class="chat-header">
                        <div class="user-info">
                            <span class="username" ${colorStyle}>${escapeHtml(data.username)}</span>
                            <span class="chat-actions">${actionsHtml}</span>
                        </div>
                        <span class="meta-info">
                            <span class="timestamp" title="${data.created_at}">${timeStr}</span>
                        </span>
                    </div>
                    ${quotesHtml}
                    <div class="chat-text">
                        ${formatMessage(data.message)} ${editedMark} ${debugInfo}
                        ${reactionsHtml}
                    </div>
                </div>
            `;
        }
        return div;
    }

    function appendMessage(data) {
        // Smart Scroll Logic 🧠
        // Check if user is near bottom (within 150px)
        const threshold = 150; 
        if (readingAnchor) updateFollowing();
        const isNearBottom = !readingAnchor && (chatMessages.scrollHeight - chatMessages.scrollTop - chatMessages.clientHeight) <= threshold;
        const isMyMessage = (window.currentUserId && parseInt(data.user_id) === parseInt(window.currentUserId));

        const div = createMessageElement(data);
        chatMessages.appendChild(div);

        // Опросы: монтируем виджет на плейсхолдеры [[poll:ID]] (MLP-239).
        if (window.PollWidget) {
            div.querySelectorAll('.poll-widget[data-poll-id]').forEach(el => window.PollWidget.mount(el));
        }

        // Scroll only if near bottom OR if I sent the message
        if (isNearBottom || isMyMessage) {
            scrollToBottom();
        }
        return div;
    }


    // Helper for Chat Confirmation
    function showChatConfirmation(text, onConfirm) {
        const overlay = $('#chat-confirmation-overlay');
        const msg = $('#chat-confirm-text');
        const yesBtn = $('#chat-confirm-yes');
        const noBtn = $('#chat-confirm-no');

        if (!overlay.length) {
            // Fallback if overlay is missing
            if (confirm(text)) onConfirm();
            return;
        }

        msg.text(text);
        overlay.css('display', 'flex').hide().fadeIn(200);

        // Remove previous handlers
        yesBtn.off('click');
        noBtn.off('click');

        yesBtn.on('click', function() {
            overlay.fadeOut(200);
            onConfirm();
        });

        noBtn.on('click', function() {
            overlay.fadeOut(200);
        });
    }

    // Helper for Chat Input (Ban/Mute/Purge)
    function showChatInput(title, desc, type, onConfirm) {
        const overlay = $('#chat-input-overlay');
        if (!overlay.length) return;

        $('#chat-input-title').text(title);
        $('#chat-input-desc').text(desc);
        $('#chat-input-reason').val(''); // Clear input
        
        // Reset visibility
        $('#chat-input-mute-opts').hide();
        $('#chat-input-purge-opts').hide();
        $('#chat-input-reason').show(); // Show by default

        if (type === 'mute') {
            $('#chat-input-mute-opts').show();
        } else if (type === 'purge') {
            $('#chat-input-purge-opts').show();
            $('#chat-input-reason').hide(); // No reason for purge needed usually, or use as optional?
            // API doesn't take reason for purge currently, so hide it.
        }

        overlay.css('display', 'flex').hide().fadeIn(200);

        const submitBtn = $('#chat-input-submit');
        const cancelBtn = $('#chat-input-cancel');

        submitBtn.off('click').on('click', function() {
            const reason = $('#chat-input-reason').val().trim() || 'Нарушение правил';
            const minutes = type === 'mute' ? $('#chat-mute-time').val() : null;
            const count = type === 'purge' ? $('#chat-purge-count').val() : null;
            
            overlay.fadeOut(200);
            onConfirm(reason, minutes, count);
        });

        cancelBtn.off('click').on('click', function() {
            overlay.fadeOut(200);
        });
    }

    // 11. Context Menu (Right Click)
    const contextMenu = $('#chat-context-menu');
    let contextTargetId = null;
    let contextTargetUsername = null;
    let contextTargetUserId = null;
    // MLP-346 (прод-беклог №17): фрагмент, выделенный в сообщении на момент открытия меню.
    let contextSelectedText = '';

    if (contextMenu.length) {
        // MLP-253: меню живёт в body — внутри контейнеров чата absolute-координаты
        // страницы ломались о positioned/overflow-предков (Firefox на index.php:
        // меню улетало за клип и «не открывалось»).
        contextMenu.appendTo('body');

        // Show Menu
        function showContextMenu(e, targetMsgEl) {
            e.preventDefault();
            e.stopPropagation(); // Prevent propagation
            // Fixed menus must belong to the fullscreen scene to be visible.
            const host = targetMsgEl[0].closest('.video-stage') || document.body;
            if (contextMenu[0].parentElement !== host) contextMenu.appendTo(host);

            contextTargetId = targetMsgEl.data('id');
            contextTargetUsername = targetMsgEl.find('.username').text();
            contextTargetUserId = targetMsgEl.data('userId');
            // MLP-346: снимок выделения. mousedown по пункту меню сбрасывает выделение
            // до события click, поэтому «Цитата» из меню теряла выделенный фрагмент
            // и всегда цитировала сообщение целиком (в отличие от кнопки ❝).
            contextSelectedText = selectedFragmentIn(targetMsgEl[0]);

            // Position: вьюпорт-координаты (меню position:fixed, MLP-253)
            let x = e.clientX;
            let y = e.clientY;
            
            // Hide Punish options if not allowed
            const targetRole = targetMsgEl.data('userRole') || 'user';
            const msgUserId = targetMsgEl.data('userId'); // Ensure we get UserID from DOM
            const isSelf = (window.currentUserId && msgUserId == window.currentUserId);
            const isMyMessage = isSelf; // Alias for clarity

            // Check Time Limit for Edit/Delete (10 mins)
            // We need created_at. Let's store it in data attribute or parse from time element?
            // Parsing time element is unreliable (formatted).
            // Let's rely on data attribute or just allow click and let server reject? 
            // Better UX: check time.
            // We don't have raw timestamp in DOM. Let's add it in createMessageElement!
            const rawTime = targetMsgEl.data('timestamp'); 
            let isRecent = false;
            if (rawTime) {
                const msgDate = new Date(rawTime);
                const correctedNow = new Date(Date.now() + (timeSkew * 1000));
                const diffMinutes = (correctedNow - msgDate) / 1000 / 60;
                isRecent = diffMinutes >= -1 && diffMinutes < 10;
            }

            // --- User Actions (Edit/Delete) ---
            const canEdit = (isMyMessage && isRecent);
            
            // Hierarchy Check for Delete
            let canDelete = isMyMessage; // Owner always can (if logic permits, e.g. recent?) - backend checks owner rights separately
            if (!isMyMessage) {
                if (window.currentUserRole === 'admin') {
                     if (targetRole !== 'admin') canDelete = true;
                } else if (window.currentUserRole === 'moderator') {
                     if (targetRole === 'user') canDelete = true;
                }
            }
            
            if (canEdit) {
                contextMenu.find('[data-action="edit"]').show();
            } else {
                contextMenu.find('[data-action="edit"]').hide();
            }

            if (canDelete) {
                contextMenu.find('[data-action="delete"]').show();
            } else {
                contextMenu.find('[data-action="delete"]').hide();
            }

            // --- Moderation Actions ---
            let canPunish = false;
            if (!isSelf) {
                if (window.currentUserRole === 'admin') {
                    if (targetRole !== 'admin') canPunish = true;
                } else if (window.currentUserRole === 'moderator') {
                    if (targetRole === 'user') canPunish = true;
                }
            }
            
            if (canPunish) {
                contextMenu.find('.mod-only').show(); // Using class for cleaner selection
            } else {
                contextMenu.find('.mod-only').hide();
            }

            // Temporarily show to calculate dimensions (after hiding items)
            contextMenu.css({ visibility: 'hidden', display: 'block' });
            const menuHeight = contextMenu.outerHeight();
            const menuWidth = contextMenu.outerWidth();
            contextMenu.css({ visibility: 'visible', display: 'none' }); // Hide again properly

            const windowHeight = $(window).height();
            const windowWidth = $(window).width();

            // Clamp во вьюпорт (MLP-253): надёжнее флипа — высокое меню у нижних
            // сообщений прижимается к краю, а не уезжает за экран.
            x = Math.max(8, Math.min(x, windowWidth - menuWidth - 8));
            y = Math.max(8, Math.min(y, windowHeight - menuHeight - 8));

            contextMenu.css({
                top: y + 'px',
                left: x + 'px'
            }).show();
        }

        $(document).on('contextmenu', '.chat-message', function(e) {
            showContextMenu(e, $(this));
        });

        // Handle Mod Button Click
        $(document).on('click', '.mod-menu-btn', function(e) {
            showContextMenu(e, $(this).closest('.chat-message'));
        });

        // Hide Menu
        $(document).on('click', function(e) {
            // If click is not on menu, hide
            if (!$(e.target).closest('#chat-context-menu').length) {
                contextMenu.hide();
            }
        });

        // Menu Actions
        contextMenu.on('click', 'li', function() {
            const action = $(this).data('action');
            if (!action) return;
            
            contextMenu.hide(); // Hide immediately
            
            if (!contextTargetId) return;

            switch(action) {
                case 'quote':
                    // MLP-346: та же логика, что у кнопки ❝, но с выделением на момент открытия меню
                    quoteMessage($(`.chat-message[data-id="${contextTargetId}"]`), contextSelectedText);
                    break;
                case 'edit':
                    // Manually trigger edit logic
                    {
                        const msgDiv = $(`.chat-message[data-id="${contextTargetId}"]`);
                        let text = msgDiv.data('raw');
                        
                        if (text) {
                            const txt = document.createElement('textarea');
                            txt.innerHTML = text;
                            text = txt.value;
                        } else {
                            text = msgDiv.find('.chat-text').clone().children().remove().end().text().trim();
                        }

                        const chatInput = document.getElementById('chat-input');
                        if (chatInput) {
                            chatInput.value = text;
                            chatInput.focus();
                            chatInput.dataset.editingId = contextTargetId;
                            chatInput.classList.add('editing-mode');
                            chatInput.dispatchEvent(new Event('input')); // Adjust height
                            const chatForm = document.getElementById('chat-form');
            const submitBtn = chatForm ? chatForm.querySelector('button') : null;
            if (submitBtn) submitBtn.textContent = '✔'; // Checkmark
        }
                    }
                    break;
                case 'reply':
                    // Just mention
                    const chatInput = document.getElementById('chat-input');
                    if (chatInput && contextTargetUsername) {
                        chatInput.value += `@${contextTargetUsername} `;
                        chatInput.focus();
                        chatInput.dispatchEvent(new Event('input')); // Adjust height
                    }
                    break;
                case 'delete':
                    // Trigger delete logic
                    $(`.chat-message[data-id="${contextTargetId}"] .delete-btn`).click();
                    break;
                case 'purge':
                    showChatInput(`Purge: ${contextTargetUsername}`, 'Удалить последние сообщения:', 'purge', function(reason, minutes, count) {
                        $.post('/api.php', { 
                            action: 'purge_messages', 
                            user_id: contextTargetUserId,
                            count: count || 50
                        }, function(res) {
                            showChatNotification(res.message, res.success ? 'success' : 'error');
                        }, 'json');
                    });
                    break;
                case 'ban':
                    showChatInput(`Бан: ${contextTargetUsername}`, 'Укажите причину бана:', 'ban', function(reason) {
                        $.post('/api.php', { 
                            action: 'ban_user', 
                            user_id: contextTargetUserId, 
                            reason: reason 
                        }, function(res) {
                            showChatNotification(res.message, res.success ? 'success' : 'error');
                        }, 'json');
                    });
                    break;
                case 'mute':
                    showChatInput(`Мут: ${contextTargetUsername}`, 'Выберите срок и причину:', 'mute', function(reason, minutes) {
                        $.post('/api.php', {
                            action: 'mute_user',
                            user_id: contextTargetUserId,
                            minutes: minutes,
                            reason: reason
                        }, function(res) {
                            showChatNotification(res.message, res.success ? 'success' : 'error');
                        }, 'json');
                    });
                    break;
            }
        });
    }

    // === Chat Connection Logic (Centrifugo / SSE) ===
    
    // Helper to update online counter UI
    function updateOnlineCounter(count, users) {
        const counterEl = document.getElementById('online-counter');
        if (counterEl) {
            counterEl.textContent = `(${count})`;
            if (users && users.length > 0) {
                const names = users.map(u => u.nickname).join(', ');
                counterEl.title = "Онлайн: " + names;
            } else {
                counterEl.title = "Никого нет... 👻";
            }
        }
    }

    // --- Закреплённое сообщение (MLP-242; кнопка-переключатель — MLP-253) ---
    let currentPinnedId = null;
    // Cache overrides also preserve hide/restore when browser storage is unavailable.
    const hiddenPins = new Map();
    const hiddenPinKey = id => 'mlp.chat.hiddenPin.' + id;
    function isPinHidden(id) {
        if (!hiddenPins.has(id)) {
            let hidden = false;
            try { hidden = localStorage.getItem(hiddenPinKey(id)) === '1'; } catch (error) {}
            hiddenPins.set(id, hidden);
        }
        return hiddenPins.get(id);
    }
    function setPinHidden(hidden) {
        if (!currentPinnedId) return;
        hiddenPins.set(currentPinnedId, hidden);
        try {
            if (hidden) localStorage.setItem(hiddenPinKey(currentPinnedId), '1');
            else localStorage.removeItem(hiddenPinKey(currentPinnedId));
        } catch (error) {}
        updatePinnedVisibility();
    }
    function updatePinnedVisibility() {
        const hidden = currentPinnedId && isPinHidden(currentPinnedId);
        const banner = document.getElementById('chat-pinned-banner');
        const restore = document.getElementById('chat-pinned-restore');
        if (banner) banner.style.display = currentPinnedId && !hidden ? 'block' : 'none';
        if (restore) restore.hidden = !hidden;
    }
    function updatePinButtons() {
        document.querySelectorAll('.pin-btn').forEach(btn => {
            const msgId = btn.closest('.chat-message')?.dataset.id;
            const isPinned = currentPinnedId && msgId == currentPinnedId;
            btn.classList.toggle('active', !!isPinned);
            btn.title = isPinned ? 'Открепить' : 'Закрепить';
        });
    }
    $(document).on('click', '.pin-btn', function() {
        const msgId = $(this).closest('.chat-message').data('id');
        const params = (currentPinnedId && msgId == currentPinnedId)
            ? { action: 'unpin_message' }
            : { action: 'pin_message', message_id: msgId };
        $.post('/api.php', params, function(res) {
            showChatNotification(res.message, res.success ? 'success' : 'error');
        }, 'json');
    });
    function renderPinnedBanner(pinned) {
        const banner = document.getElementById('chat-pinned-banner');
        if (!banner) return;
        currentPinnedId = pinned?.id != null ? String(pinned.id) : null;
        updatePinButtons();
        if (!pinned) { banner.innerHTML = ''; updatePinnedVisibility(); return; }
        const canUnpin = (window.currentUserRole === 'admin' || window.currentUserRole === 'moderator');
        const body = String(pinned.message || '')
            .replace(/\[\[command:\d+\]\]/g, '[Выбор команды]')
            .replace(/\[\[poll:(\d+)\]\]/g, (m, id) => `<div class="poll-widget" data-poll-id="${id}"></div>`)
            .replace(/\n/g, '<br>');
        banner.innerHTML =
            '<div class="pinned-inner">' +
                '<span class="pinned-icon">📌</span>' +
                '<div class="pinned-body">' +
                    '<span class="pinned-author" style="color:' + (pinned.chat_color || '#ce93d8') + '">' + (pinned.username || '') + '</span> ' +
                    '<span class="pinned-text">' + body + '</span>' +
                '</div>' +
                '<div class="pinned-actions">' +
                    '<button type="button" class="pinned-hide" title="Скрыть закреп (только у вас)" aria-label="Скрыть закреп (только у вас)">⌃ Скрыть</button>' +
                    (canUnpin ? '<button type="button" class="pinned-unpin" title="Открепить" aria-label="Открепить">✕</button>' : '') +
                '</div>' +
            '</div>';
        updatePinnedVisibility();
        if (window.PollWidget) banner.querySelectorAll('.poll-widget[data-poll-id]').forEach(el => window.PollWidget.mount(el));
    }
    $(document).on('click', '#chat-pinned-banner .pinned-hide', function() {
        setPinHidden(true);
        document.getElementById('chat-pinned-restore')?.focus();
    });
    $(document).on('click', '#chat-pinned-restore', function() {
        setPinHidden(false);
        document.querySelector('#chat-pinned-banner .pinned-hide')?.focus();
    });
    function fetchPinned() {
        $.post('/api.php', { action: 'get_pinned' }, function(res) {
            if (res && res.success) renderPinnedBanner(res.data.pinned);
        }, 'json');
    }
    $(document).on('click', '#chat-pinned-banner .pinned-unpin', function() {
        $.post('/api.php', { action: 'unpin_message' }, function(res) {
            showChatNotification(res.message, res.success ? 'success' : 'error');
        }, 'json');
    });

    // Read the rendered message only when a visible ticker needs it.
    function previewText(node, attachments) {
        if (node.nodeType === Node.TEXT_NODE) return node.textContent;
        if (node.nodeType !== Node.ELEMENT_NODE) return '';
        if (node.matches('.message-reactions, .edited-mark')) return '';
        if (node.matches('.md-spoiler')) return 'Спойлер';
        if (node.matches('img.chat-sticker, img.chat-img')) {
            const sticker = node.matches('.chat-sticker');
            let src;
            try { src = new URL(node.src); } catch { return sticker ? 'Стикер' : 'Изображение'; }
            // Only local static files. Never repeat a request to an external host or redirect endpoint.
            if (src.origin !== location.origin || src.username || src.password ||
                !/^\/(?:upload\/(?:chat|stickers|avatars|lyra)|assets\/img)\/[\w.-]+\.(?:jpe?g|png|gif|webp|avif)$/i.test(src.pathname)) {
                return sticker ? 'Стикер' : 'Изображение';
            }
            attachments.push({kind: sticker ? 'sticker' : 'image', src: src.href, alt: node.alt});
            return '';
        }
        if (node.matches('img')) return 'Изображение';
        if (node.matches('.video-embed, video, iframe')) return '▶ Видео';
        if (node.matches('.poll-widget')) return '📊 Опрос';
        if (node.matches('.command-interaction')) return 'Команда';
        if (node.matches('br')) return ' ';
        return Array.from(node.childNodes, child => previewText(child, attachments)).join('');
    }

    let notificationAfterId = Number(window.chatConfig?.notification_after_id || 0);
    let latestMessageId = notificationAfterId;
    function notifyDeleted(ids) {
        chatMessages.dispatchEvent(new CustomEvent('mlp:chat-delete', {detail: {ids}}));
    }

    // Unified Message Handler
    function processIncomingData(data, live = true) {
        if(data.type === 'stream_reaction') {
            if(live) window.dispatchEvent(new CustomEvent('mlp:stream-reaction',{detail:data}));
            return;
        }
        // Handle specialized events
        if (data.type === 'privacy_changed') {
            if (Number(data.user_id) === Number(window.currentUserId)) window.dispatchEvent(new Event('accountprivacychange'));
            if (window.reloadChatMessages) window.reloadChatMessages();
            return;
        }
        if (data.type === 'reaction_update') {
             updateMessageReactions(data.id, data.reactions);
             return;
        }

        // Опросы: live-обновление карточки, не трогая само сообщение (MLP-239).
        if (data.type === 'poll_vote' || data.type === 'poll_closed') {
            const pw = document.querySelector(`.poll-widget[data-poll-id="${data.poll_id}"]`);
            if (pw && window.PollWidget) window.PollWidget.update(pw, data);
            return;
        }

        // Закреплённое сообщение: показать/обновить/скрыть баннер (MLP-242).
        if (data.type === 'pin_update') {
            renderPinnedBanner(data.pinned);
            return;
        }

        if (data.type === 'delete') {
             notifyDeleted([data.id]);
             const existingMsg = document.querySelector(`.chat-message[data-id="${data.id}"]`);
             if (existingMsg) {
                 existingMsg.classList.add('deleted');
                 const content = existingMsg.querySelector('.chat-content');
                 if(content) content.innerHTML = '<em style="color:#999;">Сообщение удалено</em>';
             }
             return;
        }
        
        if (data.type === 'purge') {
            if (data.ids && Array.isArray(data.ids)) {
                notifyDeleted(data.ids);
                data.ids.forEach(id => {
                    const el = document.querySelector(`.chat-message[data-id="${id}"]`);
                    if (el) {
                        el.classList.add('deleted');
                        const content = el.querySelector('.chat-content');
                        if(content) content.innerHTML = '<em style="color:#999;">Сообщение удалено</em>';
                    }
                });
            }
            return;
        }

        // Standard Message Object (New or Update)
        latestMessageId = Math.max(latestMessageId, Number(data.id) || 0);
        const existingMsg = document.querySelector(`.chat-message[data-id="${data.id}"]`);
        // The SSE fallback sends a full tombstone rather than a delete event.
        if (live && data.deleted) notifyDeleted([data.id]);
        
        if (existingMsg) {
            const newMsg = createMessageElement(data);
            // History/SSE may repeat the same message. Preserve mounted choice state and in-flight requests.
            newMsg.querySelectorAll('.command-interaction[data-interaction-id]').forEach(placeholder => {
                const previous = existingMsg.querySelector(`.command-interaction[data-interaction-id="${placeholder.dataset.interactionId}"]`);
                if (previous) placeholder.replaceWith(previous);
            });
            if (chatMessages.contains(existingMsg)) {
                chatMessages.replaceChild(newMsg, existingMsg);
            } else {
                chatMessages.appendChild(newMsg);
            }
            if (window.PollWidget) {
                newMsg.querySelectorAll('.poll-widget[data-poll-id]').forEach(el => window.PollWidget.mount(el));
            }
        } else {
            const row = appendMessage(data);
            // The initial SSE batch is the same history returned by get_messages.
            if (live && !data.deleted && !data.edited_at && data.type !== 'update' && Number(data.id) > notificationAfterId) {
                let preview;
                function getPreview() {
                    if (!preview) {
                        const attachments = [];
                        const text = previewText(row.querySelector('.chat-text'), attachments).trim();
                        preview = {text, attachments};
                    }
                    return preview;
                }
                const detail = {
                    id: data.id,
                    author: data.username,
                    own: !!window.currentUserId && Number(data.user_id) === Number(window.currentUserId),
                    get text() { return getPreview().text; },
                    get attachments() { return getPreview().attachments; }
                };
                chatMessages.dispatchEvent(new CustomEvent('mlp:chat-message', {detail}));
            }
            if (live && window.ChatKeywordAlerts) window.ChatKeywordAlerts.notify(data);

            // Notification Logic
            const msgDate = new Date(data.created_at);
            const msgTime = msgDate.getTime() / 1000;
            if (msgTime > window.chatStartServerTime && data.user_id != window.currentUserId) {
                blinkTitle();
            }
        }
    }

    // Helper to fetch initial history (needed for Centrifugo)
    let oldestMessageId = null;
    let isLoadingHistory = false;

    function addLoadMoreButton() {
        if ($('#load-more-btn').length === 0) {
            const btn = $('<button id="load-more-btn" class="chat-load-more-btn" style="width:100%; padding:8px; background:none; border:none; color:#6d2f8e; cursor:pointer; font-size:0.9em;">⬆ Загрузить еще...</button>');
            btn.on('click', loadMoreHistory);
            $(chatMessages).prepend(btn);
        }
    }

    function loadMoreHistory() {
        if (isLoadingHistory || !oldestMessageId) return;
        isLoadingHistory = true;
        const btn = $('#load-more-btn');
        const originalText = btn.text();
        btn.text('Загрузка...');

        // Save scroll height before insert
        const oldScrollHeight = chatMessages.scrollHeight;
        const oldScrollTop = chatMessages.scrollTop;

        $.post('/api.php', { action: 'get_messages', limit: 20, before_id: oldestMessageId }, function(res) {
            isLoadingHistory = false;
            btn.text(originalText);
            
            if (res.success && res.data && res.data.messages && res.data.messages.length > 0) {
                // Messages come oldest -> newest in the batch.
                // Example: Batch [100, 101... 119], Current Top is 120.
                // We want: [Button] -> 100 -> 101 ... -> 119 -> 120
                
                // We need to insert them after the button, in order.
                // So we iterate and insertAfter(btn) but in REVERSE order?
                // No. If we insert 100 after btn -> [Btn, 100]
                // Then insert 101 after btn -> [Btn, 101, 100] - WRONG order.
                // So we should iterate normal order and insertBefore the *first message*.
                
                const firstMsg = $(chatMessages).find('.chat-message').first();
                
                // We must handle the batch so that the order is preserved.
                // Batch is [Oldest ... Newest]
                // We insert the Batch before FirstMsg.
                
                // Let's create a fragment
                const fragment = document.createDocumentFragment();
                res.data.messages.forEach(msg => {
                     if (!msg.type) msg.type = 'message';
                     const div = createMessageElement(msg);
                     fragment.appendChild(div);
                });
                
                if (firstMsg.length) {
                    firstMsg[0].parentNode.insertBefore(fragment, firstMsg[0]);
                } else {
                    // No messages yet? Append after button
                     chatMessages.appendChild(fragment);
                }

                // Опросы в подгруженной истории (mount идемпотентен — guard _pollMounted). MLP-239.
                if (window.PollWidget) {
                    chatMessages.querySelectorAll('.poll-widget[data-poll-id]').forEach(el => window.PollWidget.mount(el));
                }

                // Update oldest ID (from the first message in the batch, which is the oldest)
                oldestMessageId = res.data.messages[0].id;

                // Restore scroll position
                // New height - Old height = delta
                const newScrollHeight = chatMessages.scrollHeight;
                chatMessages.scrollTop = newScrollHeight - oldScrollHeight + oldScrollTop;
                
                if (res.data.messages.length < 20) {
                    btn.hide();
                }
                
            } else {
                btn.hide();
                showChatNotification("Больше сообщений нет", 'info');
            }
        }, 'json').fail(() => {
            isLoadingHistory = false;
            btn.text(originalText);
        });
    }

    function fetchHistory() {
        $.post('/api.php', { action: 'get_messages', limit: 20 }, function(res) {
            if (res.success && res.data && res.data.messages) {
                addLoadMoreButton();
                
                res.data.messages.forEach(msg => {
                    // Add type 'message' if missing
                    if (!msg.type) msg.type = 'message';
                    processIncomingData(msg, false);
                });
                
                if (res.data.messages.length > 0) {
                    oldestMessageId = res.data.messages[0].id;
                }
                
                // If we got fewer than limit, hide button
                if (res.data.messages.length < 20) {
                    $('#load-more-btn').hide();
                }
                
                // Adjust scroll after history load
                scrollToBottom();

                // Infinite Scroll Handler
                chatMessages.addEventListener('scroll', function() {
                    // Если скролл меньше 50px от верха, и мы не грузимся, и есть кнопка (значит есть история)
                    if (this.scrollTop < 50 && !isLoadingHistory && $('#load-more-btn').is(':visible')) {
                        loadMoreHistory();
                    }
                });
            }
        }, 'json');
    }

    // Initialize Connection
    function initChatConnection() {
        // Clean up existing
        if (centrifugeInstance) {
            centrifugeInstance.disconnect();
            centrifugeInstance = null;
        }
        if (evtSourceInstance) {
            evtSourceInstance.close();
            evtSourceInstance = null;
        }

        const chatConfig = window.chatConfig || { driver: 'sse' };
        console.log("🦄 Chat Driver:", chatConfig.driver);

        if (chatConfig.driver === 'centrifugo') {
             if (window.Centrifuge) {
                centrifugeInstance = new Centrifuge(chatConfig.centrifugo.url, {
                    token: chatConfig.centrifugo.token
                });
                centrifugeInstance.on('error',function(){window.dispatchEvent(new CustomEvent('uxerror',{detail:'chat'}));});

                const sub = centrifugeInstance.newSubscription("public:chat");

                sub.on('publication', function(ctx) {
                    processIncomingData(ctx.data);
                });

                sub.subscribe();
                centrifugeInstance.connect();
                console.log("✅ Centrifugo connected");
            } else {
                console.error("❌ Centrifuge library is missing!");
            }
        } else {
            // SSE Fallback
            console.log("🔌 Connecting via SSE...");
            evtSourceInstance = new EventSource('/chat_stream.php');
            evtSourceInstance.addEventListener('stream_reaction',function(e){
                try{processIncomingData(JSON.parse(e.data));}catch(error){}
            });

            evtSourceInstance.addEventListener('online_count', function(e) {
                try {
                    const data = JSON.parse(e.data);
                    updateOnlineCounter(data.count, data.users);
                } catch (err) {
                    console.error("Online parse error", err);
                }
            });

            evtSourceInstance.onmessage = function(e) {
                try {
                    if (e.data === 'keepalive') return;
                    const data = JSON.parse(e.data);
                    processIncomingData(data);
                } catch (err) {
                    console.error("Chat parse error", err);
                }
            };

            evtSourceInstance.onerror = function(e) {
                window.dispatchEvent(new CustomEvent('uxerror',{detail:'chat'}));
                console.log("EventSource failed. Reconnecting...", e);
            };
        }
    }
    
    // Initial Load
    // Always fetch history on load/reload
    fetchHistory();
    fetchPinned(); // текущее закреплённое сообщение (MLP-242)
    initChatConnection();
    
    // Expose for updates
    window.reloadChatMessages = function() {
        const chatMessages = document.getElementById('chat-messages');
        if (chatMessages) {
            notificationAfterId = latestMessageId;
            chatMessages.dispatchEvent(new Event('mlp:chat-reset'));
            chatMessages.innerHTML = '';
        }
        oldestMessageId = null;
        fetchHistory();
    };
    window.addEventListener('privacyexit',function(){
        if(centrifugeInstance)centrifugeInstance.disconnect();
        if(evtSourceInstance)evtSourceInstance.close();
    });
    
    window.updateChatConnection = function(config) {
        if (config) window.chatConfig = config;
        initChatConnection();
    };

    // State for quoting
    let pendingQuotes = [];
    const quotePreviewArea = $('#quote-preview-area');
    
    // Update Quote Preview UI
    function updateQuotePreview() {
        quotePreviewArea.empty();
        if (pendingQuotes.length === 0) {
            quotePreviewArea.addClass('hidden').hide(); // Добавляем класс и скрываем
            return;
        }
        
        quotePreviewArea.removeClass('hidden').css('display', 'flex'); // Убираем класс (!) и ставим flex
        pendingQuotes.forEach(q => {
            const item = $(`
                <div class="quote-preview-item">
                    <span style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                        <b>${escapeHtml(q.username)}</b>: ${escapeHtml(q.text.substring(0, 50))}${q.text.length>50?'...':''}
                    </span>
                    <button class="quote-preview-remove" data-id="${q.id}" title="Убрать">&times;</button>
                </div>
            `);
            quotePreviewArea.append(item);
        });
    }

    // Handle Remove Quote
    $(document).on('click', '.quote-preview-remove', function() {
        const id = $(this).data('id');
        pendingQuotes = pendingQuotes.filter(q => q.id != id);
        updateQuotePreview();
    });

    // Выделенный текст, если он непустой и начинается внутри данного сообщения; иначе ''.
    function selectedFragmentIn(msgEl) {
        const selection = window.getSelection();
        if (!msgEl || !selection || !selection.anchorNode) return '';
        const text = selection.toString().trim();
        return (text.length > 0 && msgEl.contains(selection.anchorNode)) ? text : '';
    }

    // Цитирование сообщения — общая логика кнопки ❝ и пункта «Цитата» контекстного меню (MLP-346).
    // selectedText непустой → markdown-blockquote фрагмента в поле ввода; иначе — цитата-вложение.
    function quoteMessage(msgDiv, selectedText) {
        if (!msgDiv || !msgDiv.length) return;
        const msgId = msgDiv.attr('data-id');
        const username = msgDiv.find('.username').text().trim();
        const chatInput = document.getElementById('chat-input');

        // --- Smart Quoting (Selection) ---
        if (selectedText && selectedText.length > 0) {
            if (chatInput) {
                // Format as Markdown Blockquote
                const quoteText = selectedText.split('\n').map(line => `> ${line}`).join('\n') + '\n\n';
                
                const start = chatInput.selectionStart;
                const end = chatInput.selectionEnd;
                const currentVal = chatInput.value;
                
                // Add newline before if needed (if not empty and not already newlined)
                const prefix = (start > 0 && currentVal[start-1] !== '\n') ? '\n' : '';
                
                chatInput.value = currentVal.substring(0, start) + prefix + quoteText + currentVal.substring(end);
                
                // Move cursor to end of inserted quote
                const newPos = start + prefix.length + quoteText.length;
                chatInput.selectionStart = newPos;
                chatInput.selectionEnd = newPos;
                
                chatInput.focus();
                chatInput.dispatchEvent(new Event('input')); // Auto-resize
                
                // Clear selection to avoid confusion
                const selection = window.getSelection();
                if (selection) selection.removeAllRanges();
            }
            return; // Stop here, don't add as attachment
        }

        // --- Standard Full Quote (Attachment) ---
        // Get text for preview
        let text = msgDiv.find('.chat-text').clone().children().remove().end().text().trim();

        // MLP-315: у сообщения-опроса текст живёт в детях-виджете и после children().remove()
        // предпросмотр оставался пустым — подставляем компактную заглушку с вопросом.
        if (!text && msgDiv.find('.poll-widget').length) {
            const q = msgDiv.find('.poll-question').first().text().trim();
            text = '📊 Опрос' + (q ? ': ' + q : '');
        }
        
        // Avoid duplicate quotes
        if (!pendingQuotes.find(q => q.id == msgId)) {
            pendingQuotes.push({ id: msgId, username: username, text: text });
            updateQuotePreview();
            if (chatInput) chatInput.focus();
        }
    }

    // Handle Quote Button
    $(document).on('click', '.quote-btn', function(e) {
        e.preventDefault();
        const msgDiv = $(this).closest('.chat-message');
        quoteMessage(msgDiv, selectedFragmentIn(msgDiv[0]));
    });

    // --- Context Navigation Logic ---
    function loadMessageContext(targetId) {
        const targetEl = $(`.chat-message[data-id="${targetId}"]`);
        
        if (targetEl.length) {
            targetEl[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
            targetEl.addClass('highlight-message');
            setTimeout(() => targetEl.removeClass('highlight-message'), 2000);
        } else {
            // Not in DOM -> Load Context
            showChatNotification("Ищу сообщение в архивах...", 'info');
            
            $.post('/api.php', { action: 'get_message_context', id: targetId }, function(res) {
                if (res.success && res.data.messages && res.data.messages.length > 0) {
                    // Clear Chat
                    chatMessages.innerHTML = '';
                    
                    // Hide Load More Button
                    $('#load-more-btn').hide();
                    oldestMessageId = null; 
                    
                    // Use Fragment for performance and avoid auto-scroll side effects
                    const fragment = document.createDocumentFragment();
                    res.data.messages.forEach(msg => {
                        if (!msg.type) msg.type = 'message';
                        const div = createMessageElement(msg);
                        fragment.appendChild(div);
                    });
                    
                    chatMessages.appendChild(fragment);
                    
                    // Scroll to target
                    const newTarget = $(`.chat-message[data-id="${targetId}"]`);
                    if (newTarget.length) {
                        newTarget[0].scrollIntoView({ behavior: 'auto', block: 'center' });
                        newTarget.addClass('highlight-message');
                    }
                    
                    // Show "Return to Present" Button
                    if ($('#return-to-present-btn').length === 0) {
                        const returnBtn = $('<button id="return-to-present-btn" class="chat-return-btn">⬇ Вернуться к новым</button>');
                        
                        returnBtn.css({
                            position: 'absolute',
                            bottom: '80px',
                            left: '50%',
                            transform: 'translateX(-50%)',
                            zIndex: 100,
                            padding: '8px 16px',
                            borderRadius: '20px',
                            border: 'none',
                            background: 'var(--primary-color)',
                            color: 'white',
                            cursor: 'pointer',
                            boxShadow: '0 4px 10px rgba(0,0,0,0.3)',
                            fontWeight: 'bold'
                        });
                        
                        $('.chat-input-wrapper').append(returnBtn);
                        
                        returnBtn.on('click', function() {
                            $(this).remove();
                            chatMessages.innerHTML = '';
                            fetchHistory(); 
                        });
                    }
                    
                } else {
                    showChatNotification("Сообщение не найдено (возможно, удалено)", 'error');
                }
            }, 'json').fail(() => {
                showChatNotification("Ошибка связи с архивом", 'error');
            });
        }
    }

    // Handle Link to Message (Refactored)
    $(document).on('click', '.quote-link-btn', function(e) {
        e.preventDefault();
        e.stopPropagation();
        const targetId = $(this).data('targetId');
        loadMessageContext(targetId);
    });

    // --- Search Logic ---
    const searchBtn = $('#chat-search-btn');
    const searchOverlay = $('#chat-search-overlay');
    const searchInput = $('#chat-search-input');
    const searchClose = $('#chat-search-close');
    const searchResults = $('#chat-search-results');
    let searchDebounceTimer;

    searchBtn.click(function() {
        searchOverlay.css('display', 'flex').hide().slideDown(200);
        searchInput.focus();
    });

    searchClose.click(function() {
        searchOverlay.slideUp(200);
        searchInput.val('');
        searchResults.empty();
    });

    searchInput.on('input', function() {
        const query = $(this).val().trim();
        clearTimeout(searchDebounceTimer);
        
        if (query.length < 2) {
            searchResults.empty();
            return;
        }
        
        searchDebounceTimer = setTimeout(() => {
            performSearch(query);
        }, 500);
    });

    function performSearch(query) {
        searchResults.html('<div style="text-align:center; padding:20px; color:#888;">Поиск... 🔍</div>');
        
        $.post('/api.php', { action: 'search_messages', query: query, limit: 50 }, function(res) {
            searchResults.empty();
            if (res.success && res.data.messages && res.data.messages.length > 0) {
                res.data.messages.forEach(msg => {
                    const date = new Date(msg.created_at).toLocaleString();
                    // Strip tags for preview
                    let plainText = msg.message.replace(/<[^>]*>?/gm, ''); 
                    
                    const item = $(`
                        <div class="search-result-item" data-id="${msg.id}">
                            <div class="search-result-meta">
                                <span class="search-result-author" style="color:${escapeHtml(msg.chat_color)}">${escapeHtml(msg.username)}</span>
                                <span>${date}</span>
                            </div>
                            <div class="search-result-text"></div> 
                        </div>
                    `);
                    
                    // Highlight query
                    const regex = new RegExp(`(${escapeRegExp(query)})`, 'gi');
                    const highlighted = plainText.replace(regex, '<span class="search-result-highlight">$1</span>');
                    
                    item.find('.search-result-text').html(highlighted);
                    
                    searchResults.append(item);
                });
            } else {
                searchResults.html('<div class="search-no-results">Ничего не найдено 🤷‍♀️</div>');
            }
        }, 'json');
    }

    $(document).on('click', '.search-result-item', function() {
        const id = $(this).data('id');
        searchOverlay.slideUp(200);
        loadMessageContext(id);
    });

    // Handle Click on Quote Card (Expand)
    $(document).on('click', '.quote-card', function() {
        const content = $(this).find('.quote-content');
        if (content.hasClass('expanded')) {
            content.removeClass('expanded');
        } else {
            content.addClass('expanded');
        }
    });

    // --- Mobile Compact Mode Logic ---
    const mobileFab = $('#chat-mobile-fab');
    const mobileOverlay = $('#chat-mobile-input-overlay');
    const mobileInput = $('#chat-mobile-input');
    const mobileClose = $('#chat-mobile-close');
    const mobileForm = $('#chat-mobile-form');
    const mobileStickerBtn = $('#mobile-sticker-btn');
    const mobileUploadBtn = $('#mobile-upload-btn');

    // Helper to get active input
    function getActiveInput() {
        if (mobileOverlay.is(':visible')) {
            return document.getElementById('chat-mobile-input');
        }
        return document.getElementById('chat-input');
    }

    if (mobileFab.length) {
        mobileFab.click(function() {
            mobileOverlay.css('display', 'flex').hide().fadeIn(200);
            mobileInput.focus();
        });

        function closeMobileModal() {
            mobileOverlay.fadeOut(200);
            // Move picker back to desktop if needed
            if ($('#sticker-picker').parent().is('.chat-mobile-input-box')) {
                $('#sticker-picker').hide().appendTo('.chat-input-area');
            }
        }

        mobileClose.click(closeMobileModal);

        mobileOverlay.click(function(e) {
            if (e.target === this) {
                closeMobileModal();
            }
        });

        // Sync Mobile Send
        mobileForm.on('submit', function(e) {
            e.preventDefault();
            const text = mobileInput.val().trim();
            const chatInput = document.getElementById('chat-input');
            if (text && chatInput) {
                const mobileBtn = $(this).find('button[type="submit"]');
                mobileBtn.prop('disabled', true);
                
                // Transfer to main input
                chatInput.value = text;
                
                // Trigger main submit
                const event = new Event('submit', { bubbles: true, cancelable: true });
                // We add a custom property to pass the callback
                event.detail = { 
                    callback: function(success) {
                         mobileBtn.prop('disabled', false);
                         if (success) {
                             mobileInput.val('');
                             closeMobileModal();
                         }
                    }
                };
                
                document.getElementById('chat-form').dispatchEvent(event);
            }
        });

        // Mobile Sticker Button
        mobileStickerBtn.click(function(e) {
            e.stopPropagation();
            const picker = $('#sticker-picker');
            
            if (picker.is(':visible') && picker.parent().is('.chat-mobile-input-box')) {
                picker.fadeOut(100);
            } else {
                if (!stickersInitialized) initStickerPicker();
                // Move picker to mobile modal
                picker.hide().appendTo('.chat-mobile-input-box').fadeIn(200);
            }
        });

        // Close sticker picker in mobile
        $('.sticker-close-btn').click(function() {
            $('#sticker-picker').fadeOut(100);
        });

        // Mobile Upload Button
        mobileUploadBtn.click(function(e) {
            e.preventDefault();
            if (fileInput) fileInput.click();
        });
    }

    // 2. Handle Send Message (Delegated)
    $(document).on('submit', '#chat-form', function(e) {
        e.preventDefault();
        
        // Re-grab input dynamically to support HTML replacement
        const chatInput = document.getElementById('chat-input');
        if (!chatInput) return;

        // Check for callback from mobile (passed via event detail if using native dispatch, 
        // but since we replaced the element, mobile might need update too?
        // Actually, mobile modal dispatches event to #chat-form. 
        // If #chat-form is replaced, mobile sync might fail if it holds reference to old form.
        // But mobile sync uses document.getElementById('chat-form').dispatchEvent. 
        // So it should work if ID is preserved.
        const callback = (e.detail && e.detail.callback) ? e.detail.callback : null;

        const message = chatInput.value.trim();
        if (!message) {
             if (callback) callback(false);
             return;
        }

        // Block form immediately
        const $form = $(this);
        const submitBtn = $form.find('button[type="submit"]');
        submitBtn.prop('disabled', true);

        // Check if we are in "Edit Mode"
        const editingId = chatInput.dataset.editingId;
        const action = editingId ? 'edit_message' : 'send_message';
        const data = {
            action: action,
            message: message
        };
        if (editingId) data.message_id = editingId;
        
        // Add Quoted IDs
        if (pendingQuotes.length > 0 && !editingId) {
             const ids = pendingQuotes.map(q => q.id);
             data.quoted_msg_ids = ids.join(',');
        }

        $.ajax({
            url: '/api.php',
            method: 'POST',
            data: data,
            success: function(response) {
                if (response.success) {
                    // Clear input only on success
                    chatInput.value = '';
                    chatInput.dispatchEvent(new Event('input')); // Reset height
                    
                    // Clear quotes locally
                    pendingQuotes = [];
                    updateQuotePreview();
                    
                    // Clear editing state visual
                    if (editingId) {
                        chatInput.removeAttribute('data-editing-id');
                        submitBtn.text('➤'); // Use text() for jQuery obj
                        chatInput.classList.remove('editing-mode');
                    }
                    
                    if (callback) callback(true);
                } else {
                    showChatNotification(response.message, 'error');
                    if (callback) callback(false);
                }
            },
            error: function() {
                showChatNotification("Ошибка сети. Попробуй позже.", 'error');
                if (callback) callback(false);
            },
            complete: function() {
                // Unlock button
                submitBtn.prop('disabled', false);
                // Focus back to input only if NOT mobile callback
                if (!callback) chatInput.focus();
            }
        });
    });

    // 2.5 Handle Message Actions (Event Delegation)
    $(document).on('click', '.edit-btn', function(e) {
        e.preventDefault();
        const msgDiv = $(this).closest('.chat-message');
        const msgId = msgDiv.attr('data-id');
        
        let text = msgDiv.data('raw');
        
        if (text) {
            // Decode HTML entities (since backend sends safely escaped HTML)
            const txt = document.createElement('textarea');
            txt.innerHTML = text;
            text = txt.value;
        } else {
             // Fallback for old messages without raw data
             text = msgDiv.find('.chat-text').clone().children().remove().end().text().trim();
        }
        
        // Set input to edit mode
        const chatInput = document.getElementById('chat-input');
        if (chatInput) {
            chatInput.value = text;
            chatInput.focus();
            chatInput.dataset.editingId = msgId;
            chatInput.classList.add('editing-mode');
            chatInput.dispatchEvent(new Event('input')); // Adjust height
            const chatForm = document.getElementById('chat-form');
            const submitBtn = chatForm ? chatForm.querySelector('button') : null;
            if (submitBtn) submitBtn.textContent = '✔'; // Checkmark
        }
    });

    $(document).on('click', '.delete-btn', function(e) {
        e.preventDefault();
        const msgDiv = $(this).closest('.chat-message');
        const msgId = msgDiv.attr('data-id');

        showChatConfirmation('Удалить сообщение?', function() {
            $.post('/api.php', { action: 'delete_message', message_id: msgId }, function(res) {
                if(!res.success) {
                    showChatNotification(res.message, 'error');
                }
            }, 'json');
        });
    });

    $(document).on('click', '.restore-btn', function(e) {
        e.preventDefault();
        const msgDiv = $(this).closest('.chat-message');
        const msgId = msgDiv.attr('data-id');

        showChatConfirmation('Восстановить сообщение?', function() {
            $.post('/api.php', { action: 'restore_message', message_id: msgId }, function(res) {
                if(!res.success) {
                    showChatNotification(res.message, 'error');
                }
            }, 'json');
        });
    });

    // 3. Auth Modal Logic moved to main.js


    // Logout Logic
    $('#logout-form').on('submit', function(e) {
        e.preventDefault();
        $.post('/api.php', $(this).serialize(), function(res) {
            if (res.success) {
                location.reload();
            } else {
                if (window.showFlashMessage) window.showFlashMessage(res.message, 'error');
            }
        }, 'json').fail(function() {
             if (window.showFlashMessage) window.showFlashMessage('Ошибка сети :(', 'error');
        });
    });

    // 4. Profile Modal Logic
    const profileModal = $('#profile-modal');

    // window.openProfileModal удален отсюда, так как он теперь в main.js

    $('.close-modal-profile').on('click', function() {
        profileModal.fadeOut(200);
    });

    $(window).on('click', function(e) {
        if ($(e.target).is(profileModal)) {
            profileModal.fadeOut(200);
        }
    });

    // Profile submission is owned by main.js; do not send a second request.

    // 5. Chat Toolbar Logic
    
    // --- Sticker Picker Logic 🦄 ---
    let stickersInitialized = false;

    function initStickerPicker() {
        if (stickersInitialized) return;
        
        const data = window.stickerData || { packs: [], stickers: {} };
        const packs = data.packs;
        const stickersByPack = data.stickers;
        
        const stickerTabs = $('#sticker-tabs');
        const stickerGrid = $('#sticker-grid');

        if (!packs || packs.length === 0) {
            stickerGrid.html('<div style="padding:10px; color:#999; text-align:center;">Нет стикеров :(</div>');
            return;
        }

        // Render Tabs
        stickerTabs.empty();
        packs.forEach((pack, index) => {
            const isActive = index === 0 ? 'active' : '';
            const iconUrl = pack.icon_url || '/assets/img/default-pack.png'; // Fallback?
            // Use name as fallback for icon text if no icon?
            const tabContent = pack.icon_url 
                ? `<img src="${escapeHtml(pack.icon_url)}" title="${escapeHtml(pack.name)}">`
                : `<span style="font-size:.75rem;">${escapeHtml(pack.name.substring(0, 3))}</span>`;
                
            const btn = $(`<button class="sticker-tab-btn ${isActive}" data-pack-id="${pack.id}">${tabContent}</button>`);
            
            btn.on('click', function(e) {
                e.preventDefault();
                $('.sticker-tab-btn').removeClass('active');
                $(this).addClass('active');
                renderStickerGrid(pack.id);
            });
            
            stickerTabs.append(btn);
        });

        // Render Initial Grid (First Pack)
        if (packs.length > 0) {
            renderStickerGrid(packs[0].id);
        }

        stickersInitialized = true;
    }

    // --- Sticker Zoom Preview Helpers ---
    let longPressTimer;
    let isLongPress = false;

    function showZoomPreview(src) {
        const zoomPreview = $('#sticker-zoom-preview');
        // Выносим превью в body, иначе .chat-container с overflow:hidden его обрезает (параспрайты!)
        if (zoomPreview.length && zoomPreview.parent()[0] !== document.body) {
            zoomPreview.appendTo('body');
        }
        const zoomImg = zoomPreview.find('img');
        
        zoomImg.attr('src', src);
        zoomPreview.css({ position: 'fixed', zIndex: 99999 }).fadeIn(100);
        isLongPress = true;

        // --- Dynamic Positioning Logic ---
        const isMobile = window.innerWidth <= 768 || window.matchMedia('(pointer: coarse)').matches;
        
        if (isMobile) {
            // Mobile: Center Screen
            zoomPreview.css({
                top: '50%',
                left: '50%',
                transform: 'translate(-50%, -50%)',
                bottom: 'auto'
            });
        } else {
            // Desktop: Position Above Chat/Picker (viewport coordinates — мы уже в body)
            const chatContainer = document.querySelector('.chat-container');
            if (chatContainer) {
                const rect = chatContainer.getBoundingClientRect();
                const leftPos = rect.left + (rect.width / 2);
                const bottomOffset = 280;
                const topPos = rect.bottom - bottomOffset;

                zoomPreview.css({
                    top: topPos + 'px',
                    left: leftPos + 'px',
                    transform: 'translate(-50%, -100%)',
                    bottom: 'auto'
                });
            } else {
                zoomPreview.css({
                    top: '50%',
                    left: '50%',
                    transform: 'translate(-50%, -50%)',
                    bottom: 'auto'
                });
            }
        }
    }

    function hideZoomPreview() {
        $('#sticker-zoom-preview').fadeOut(100);
        // Не сбрасываем isLongPress здесь сразу, чтобы обработчик mouseup мог понять, что произошло
    }

    function renderStickerGrid(packId) {
        const stickerGrid = $('#sticker-grid');
        stickerGrid.empty();
        const pack = (window.stickerData.packs || []).find(p => Number(p.id) === Number(packId));
        const credit = $('#sticker-pack-credit').empty().prop('hidden', true);
        if (pack && (pack.author_name || pack.author_url)) {
            credit.prop('hidden', false).append(document.createTextNode('Автор: '));
            let url = null;
            try {
                const parsed = new URL(pack.author_url);
                if (['http:', 'https:'].includes(parsed.protocol) && !parsed.username && !parsed.password) url = parsed.href;
            } catch (_) {}
            const label = pack.author_name || 'Страница автора';
            if (url) credit.append($('<a>').attr({href: url, target: '_blank', rel: 'noopener noreferrer'}).text(label));
            else credit.append($('<span>').text(label));
        }
        const stickers = (window.stickerData.stickers[packId] || []);
        
        if (stickers.length === 0) {
            stickerGrid.html('<div style="padding:10px; color:#999; text-align:center;">Пусто...</div>');
            return;
        }

        stickers.forEach(s => {
            // MLP-258: в сетке — превью (thumb) с lazy; зум и отправка — оригинал
            const img = $(`<img src="${escapeHtml(s.thumb_url || s.image_url)}" loading="lazy" class="picker-sticker" title=":${escapeHtml(s.code)}:" draggable="false">`);
            
            // --- Smart Click/Hold Logic ---
            let startX = 0;
            let startY = 0;
            let startScrollTop = 0;
            let isDragging = false;
            
            // 1. Mouse/Touch Down: Start Timer
            img.on('mousedown touchstart', function(e) {
                isLongPress = false;
                isDragging = false;
                
                if (e.type === 'touchstart') {
                    const touch = e.originalEvent.touches[0];
                    startX = touch.clientX;
                    startY = touch.clientY;
                    startScrollTop = stickerGrid.scrollTop();
                }
                
                longPressTimer = setTimeout(() => {
                    if (!isDragging) showZoomPreview(s.image_url);
                }, 300); // 300ms hold time
            });

            // 1.1 Touch Move: Check movement
            img.on('touchmove', function(e) {
                const touch = e.originalEvent.touches[0];
                if (Math.abs(touch.clientX - startX) > 10 || Math.abs(touch.clientY - startY) > 10) {
                     isDragging = true;
                     clearTimeout(longPressTimer);
                }
            });

            // 2. Mouse/Touch Up: Decide Action
            img.on('mouseup touchend', function(e) {
                clearTimeout(longPressTimer); // Cancel timer if fast tap
                
                // Double check drag for touchend
                if (e.type === 'touchend') {
                    const touch = e.originalEvent.changedTouches[0];
                    const currentScrollTop = stickerGrid.scrollTop();
                    
                    if (Math.abs(touch.clientX - startX) > 10 || 
                        Math.abs(touch.clientY - startY) > 10 ||
                        Math.abs(currentScrollTop - startScrollTop) > 5) {
                        isDragging = true;
                    }
                }

                if (isDragging) {
                     if (e.cancelable) e.preventDefault(); // Stop mouse emulation
                     return; 
                }

                if (isLongPress) {
                    // It was a long press (preview shown) -> Just hide preview
                    hideZoomPreview();
                    isLongPress = false; // Reset
                    if (e.cancelable) e.preventDefault(); // Prevent ghost clicks
                } else {
                    // Fast tap -> Insert Sticker
                    insertSticker(s.code);
                    
                    // Mobile: Prevent phantom clicks/zoom
                    if (e.type === 'touchend' && e.cancelable) e.preventDefault(); 
                }
            });

            // 3. Mouse Leave / Touch Cancel: Abort everything
            img.on('mouseleave touchcancel', function() {
                clearTimeout(longPressTimer);
                if (isLongPress) {
                    hideZoomPreview();
                    isLongPress = false;
                }
            });
            
            // 4. Disable Context Menu on Stickers (to prevent menu on hold)
            img.on('contextmenu', function(e) {
                e.preventDefault();
                return false;
            });

            stickerGrid.append(img);
        });
    }

    function insertSticker(code) {
        const input = getActiveInput();
        if (!input) return;
        
        const codeStr = `:${code}: `; // Add space after
        
        // Insert at cursor
        const start = input.selectionStart;
        const end = input.selectionEnd;
        const text = input.value;
        
        // Add space before if needed
        const prefix = (start > 0 && text[start-1] !== ' ') ? ' ' : '';
        
        input.value = text.substring(0, start) + prefix + codeStr + text.substring(end);
        
        input.focus();
        const newPos = start + prefix.length + codeStr.length;
        input.selectionStart = newPos;
        input.selectionEnd = newPos;
        input.dispatchEvent(new Event('input')); // Adjust height
        
        // Hide picker on mobile? Or keep open for multi-select?
        // Close on mobile to return to keyboard
        if (input.id === 'chat-mobile-input') {
             $('#sticker-picker').fadeOut(100);
        }
    }

    // Toggle Picker (Delegated)
    $(document).on('click', '#sticker-btn', function(e) {
        e.preventDefault();
        e.stopPropagation();
        
        const stickerPicker = $('#sticker-picker');
        if (stickerPicker.is(':visible')) {
            stickerPicker.fadeOut(200);
        } else {
            if (!stickersInitialized) initStickerPicker();
            stickerPicker.fadeIn(200).css('display', 'flex'); // Flex for layout
        }
    });

    // Close on click outside
    $(window).on('click', function(e) {
        // stickerPicker объявлен в scope обработчика кнопки — здесь запрашиваем локально,
        // иначе ReferenceError на любом клике до window (вскрылось модалкой опроса, MLP-239).
        const stickerPicker = $('#sticker-picker');
        if (stickerPicker.is(':visible')) {
            if (!$(e.target).closest('#sticker-picker').length && !$(e.target).closest('#sticker-btn').length) {
                stickerPicker.fadeOut(200);
            }
        }
    });

    // Кнопка «Создать опрос» (тулбар + мобильная) — открывает модалку виджета (MLP-239).
    $(document).on('click', '#poll-btn, #mobile-poll-btn', function(e) {
        e.preventDefault(); e.stopPropagation();
        if (window.PollWidget) window.PollWidget.openCreateModal();
    });

    $(document).on('click', '.chat-format-btn', function(e) {
        const id = $(this).attr('id');
        // Skip special buttons
        if (id === 'sticker-btn' || id === 'chat-upload-btn' || id === 'mobile-sticker-btn' || id === 'mobile-upload-btn') return;
        if (id === 'poll-btn' || id === 'mobile-poll-btn') return; // Опрос — отдельно (MLP-239)

        e.preventDefault();
        const format = $(this).data('format');
        const input = document.getElementById('chat-input'); 
        if (!input) return;
        
        const start = input.selectionStart;
        const end = input.selectionEnd;
        const text = input.value;
        let selectedText = text.substring(start, end);
        
        // NEW: Check for external selection if internal is empty
        // This allows selecting text in chat and clicking a button to copy & format it
        if (start === end) {
            const globalSel = window.getSelection().toString();
            if (globalSel && globalSel.trim().length > 0) {
                selectedText = globalSel.trim();
            }
        }
        
        let replacement = '';
        let newStart = start; // Cursor position after
        let newEnd = end;

        if (format === 'quote') {
             // Blockquote logic: prepend > to lines
             if (selectedText.length > 0) {
                 replacement = selectedText.split('\n').map(line => '> ' + line).join('\n');
             } else {
                 replacement = '> ';
             }
             // For quote, we usually want to select the whole block or place cursor at end?
             // Let's place cursor after the inserted text
             newStart = start + replacement.length;
             newEnd = newStart;
        } else {
            let startTag = '', endTag = '';
            switch(format) {
                case 'bold': startTag = '**'; endTag = '**'; break;
                case 'italic': startTag = '*'; endTag = '*'; break;
                case 'strike': startTag = '~~'; endTag = '~~'; break;
                case 'code': startTag = '`'; endTag = '`'; break;
                case 'spoiler': startTag = '||'; endTag = '||'; break;
                case 'plainlink': startTag = '<'; endTag = '>'; break;
            }
            replacement = startTag + selectedText + endTag;
            
            if (start === end) {
                // Empty selection: place cursor inside tags
                newStart = start + startTag.length;
                newEnd = newStart;
            } else {
                // Wrap selection: keep selection around text (including tags? or just text?)
                // Usually editors keep selection around the whole thing or just text.
                // Let's select the whole new block
                newStart = start;
                newEnd = start + replacement.length;
            }
        }
        
        input.value = text.substring(0, start) + replacement + text.substring(end);
        
        input.focus();
        input.selectionStart = newStart;
        input.selectionEnd = newEnd;
        
        // Trigger auto-resize
        input.dispatchEvent(new Event('input'));
    });

    // 9. Auto-resize Textarea & Handle Enter
    $(document).on('input', '#chat-input', function() {
        this.style.height = 'auto'; // Reset to re-calculate
        this.style.height = (this.scrollHeight) + 'px';
    });

    $(document).on('keydown', '#chat-input', function(e) {
        if (e.key === 'Enter' && !e.shiftKey && !e.originalEvent?.isComposing) {
            e.preventDefault(); // Prevent newline
            // Trigger submit
            // IMPORTANT: bubbles: true is required for delegated event handlers!
            const event = new Event('submit', { bubbles: true, cancelable: true });
            const form = document.getElementById('chat-form');
            if (form) form.dispatchEvent(event);
        }
    });

    // 6. Handle Spoiler Reveal
    $(document).on('click', '.md-spoiler', function() {
        $(this).toggleClass('revealed');
    });

    // 7. Helper: Insert Mention
    window.insertMention = function(username) {
        const chatInput = document.getElementById('chat-input');
        if (chatInput && username) {
            const safeName = username.trim().replace(/\s+/g, ' ');
            chatInput.value += (chatInput.value ? ' ' : '') + '@' + safeName + ' ';
            chatInput.focus();
            chatInput.dispatchEvent(new Event('input')); // Adjust height
        }
    };

    // 7.1 Handle Mention Click (Insert into input)
    $(document).on('click', '.md-mention', function() {
        const username = $(this).text().replace('@', ''); 
        window.insertMention(username);
    });

    // 8. Handle Username Click (Insert Mention)
    $(document).on('click', '.chat-message .username', function(e) {
        // Only if not holding modifier keys (to allow default selection if needed)
        if (e.ctrlKey || e.metaKey) return;
        
        const username = $(this).text();
        window.insertMention(username);
    });

    // 10. File Upload Logic
    const fileInput = document.getElementById('chat-file-input');
    const uploadBtn = document.getElementById('chat-upload-btn');
    // chatTextarea is defined above in section 9

    function uploadFile(file) {
        // Basic validation
        if (file.size > 30 * 1024 * 1024) {
             showChatNotification("Файл слишком большой (макс 30 МБ)", 'error');
             return;
        }

        const formData = new FormData();
        formData.append('action', 'upload_file');
        formData.append('file', file);
        
        // Show loading state?
        const activeInput = getActiveInput();
        const originalPlaceholder = activeInput ? activeInput.placeholder : '';
        if (activeInput) activeInput.placeholder = "Загрузка файла...";
        if (uploadBtn) {
            uploadBtn.textContent = '⏳';
            uploadBtn.disabled = true;
        }

        $.ajax({
            url: '/api.php',
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            // MLP-272: живой прогресс загрузки (важно на мобильной сети с большими файлами)
            xhr: function() {
                const xhr = new window.XMLHttpRequest();
                xhr.upload.addEventListener('progress', function(evt) {
                    if (!evt.lengthComputable) return;
                    const pct = Math.round(evt.loaded / evt.total * 100);
                    if (activeInput) activeInput.placeholder = 'Загрузка ' + pct + '%…';
                    if (uploadBtn) uploadBtn.textContent = pct < 100 ? pct + '%' : '⏳';
                });
                return xhr;
            },
            success: function(res) {
                if (res.success) {
                    const name = res.data.name;
                    const url = res.data.url;
                    let markdown = '';
                    if (res.data.is_image) {
                        markdown = `![${name}](${url})`;
                    } else {
                        markdown = `[${name}](${url})`;
                    }
                    
                    if (activeInput) {
                        // Insert at cursor
                        const start = activeInput.selectionStart;
                        const end = activeInput.selectionEnd;
                        const text = activeInput.value;
                        
                        // Add newline if needed (not at start and not after newline)
                        const prefix = (start > 0 && text[start-1] !== '\n') ? ' ' : '';
                        
                        activeInput.value = text.substring(0, start) + prefix + markdown + text.substring(end);
                        
                        activeInput.focus();
                        // Move cursor after
                        const newPos = start + prefix.length + markdown.length;
                        activeInput.selectionStart = newPos;
                        activeInput.selectionEnd = newPos;
                        
                        // Trigger resize if it's the main textarea
                        if(activeInput.id === 'chat-input') {
                             activeInput.dispatchEvent(new Event('input'));
                        }
                    }
                } else {
                    showChatNotification(res.message, 'error');
                }
            },
            error: function() {
                showChatNotification("Ошибка загрузки файла.", 'error');
            },
            complete: function() {
                if (activeInput) activeInput.placeholder = originalPlaceholder;
                if (uploadBtn) {
                    uploadBtn.textContent = '📎';
                    uploadBtn.disabled = false;
                }
            }
        });
    }

    $(document).on('click', '#chat-upload-btn', function(e) {
        e.preventDefault();
        const fileInput = document.getElementById('chat-file-input');
        if (fileInput) fileInput.click();
    });

    $(document).on('change', '#chat-file-input', function() {
        if (this.files && this.files[0]) {
            uploadFile(this.files[0]);
            this.value = ''; // Reset
        }
    });

    // Paste Handler (Delegated)
    $(document).on('paste', '#chat-input', function(e) {
        const items = (e.clipboardData || e.originalEvent.clipboardData).items;
        for (let i = 0; i < items.length; i++) {
            if (items[i].kind === 'file') {
                e.preventDefault();
                const file = items[i].getAsFile();
                uploadFile(file);
                return; 
            }
        }
    });
        
    // Drag & Drop (Delegated)
    $(document).on('dragenter dragover dragleave drop', '.chat-input-area', function(e) {
         e.preventDefault();
         e.stopPropagation();
    });
    
    $(document).on('dragenter', '.chat-input-area', function() {
         $(this).addClass('highlight-drop');
    });
    
    $(document).on('dragleave', '.chat-input-area', function() {
         $(this).removeClass('highlight-drop');
    });
    
    $(document).on('drop', '.chat-input-area', function(e) {
         $(this).removeClass('highlight-drop');
         const dt = e.originalEvent.dataTransfer;
         const files = dt.files;
         if (files && files[0]) {
             uploadFile(files[0]);
         }
    });
});

// MLP-267: на попап-странице (/chat_popup.php) main.js не подключён — если
// хелперы профиля никто не определил, даём локальный fallback (бывший popup-код).
if (typeof window.openProfileModal !== 'function') {
    window.switchProfileTab = function(tabName) {
        $('.profile-tab-content').hide();
        $('#tab-' + tabName).fadeIn(200);
        $('.profile-tab-btn').removeClass('active');
        $('.profile-tab-btn[onclick*="' + tabName + '"]').addClass('active');
    };
    window.openProfileModal = function(e) {
        if (e) e.preventDefault();
        $('#profile-modal').css('display', 'flex').hide().fadeIn(200, function() {
            // loadUserSocials живёт в main.js (только на основном сайте) — на попапе пропускаем.
            if (typeof window.loadUserSocials === 'function') window.loadUserSocials();
        });
    };
}

// === MLP-278: превью команд при вводе «/» (как в Telegram/Discord) ===
// MLP-354 (прод-беклог №21, №23): выделенная команда показывает описание целиком, стрелки
// выбирают, Enter и Tab подставляют. После закрытия списка Enter отправляет сообщение.
(function () {
    let cmdActive = 0; // индекс выделенной команды в текущем списке

    function cmdItems() {
        const el = document.getElementById('cmd-preview');
        return el ? el.querySelectorAll('.cmd-preview-item') : [];
    }

    function cmdPreviewOpen() {
        const el = document.getElementById('cmd-preview');
        return !!el && el.style.display !== 'none' && cmdItems().length > 0;
    }

    function setCmdActive(idx) {
        const items = cmdItems();
        if (!items.length) return;
        cmdActive = (idx % items.length + items.length) % items.length;
        items.forEach(function (it, i) {
            const on = i === cmdActive;
            it.classList.toggle('active', on);
            it.setAttribute('aria-selected', on ? 'true' : 'false');
            if (on) it.scrollIntoView({ block: 'nearest' });
        });
    }

    function acceptCmd(input, item) {
        const it = item || cmdItems()[cmdActive] || cmdItems()[0];
        if (!it || !input) return false;
        input.value = it.dataset.prefix + ' ';
        input.focus();
        input.setSelectionRange(input.value.length, input.value.length);
        input.dispatchEvent(new Event('input', { bubbles: true })); // авторесайз; превью скроется (есть пробел)
        return true;
    }
    function ensureCmdPreview() {
        let el = document.getElementById('cmd-preview');
        if (!el) {
            el = document.createElement('div');
            el.id = 'cmd-preview';
            el.className = 'cmd-preview';
            el.style.display = 'none';
            const wrapper = document.querySelector('.chat-input-wrapper');
            if (!wrapper) return null;
            wrapper.appendChild(el);
        }
        return el;
    }

    function hideCmdPreview() {
        const el = document.getElementById('cmd-preview');
        if (el) { el.style.display = 'none'; el.innerHTML = ''; }
    }

    function renderCmdPreview(filter) {
        const cmds = (window.botCommands || []).filter(c =>
            c.prefix.toLowerCase().startsWith(filter.toLowerCase()));
        const el = ensureCmdPreview();
        if (!el) return;
        if (!cmds.length) { hideCmdPreview(); return; }
        // MLP-289 (AR7-L1): узлы вместо innerHTML-конкатенации — префикс и
        // описание команды экранированы, как пользовательский текст в беклоге.
        el.innerHTML = '';
        el.setAttribute('role', 'listbox');
        cmds.forEach(function (c) {
            const item = document.createElement('div');
            item.className = 'cmd-preview-item';
            item.dataset.prefix = c.prefix;
            item.setAttribute('role', 'option');
            item.title = c.prefix + (c.description ? ' — ' + c.description : ''); // MLP-354: полный текст при наведении
            const prefix = document.createElement('span');
            prefix.className = 'cmd-preview-prefix';
            prefix.textContent = c.prefix;
            const desc = document.createElement('span');
            desc.className = 'cmd-preview-desc';
            desc.textContent = c.description || '';
            item.appendChild(prefix);
            item.appendChild(desc);
            el.appendChild(item);
        });
        const hint = document.createElement('div');
        hint.className = 'cmd-preview-hint';
        hint.textContent = 'Enter / Tab — подставить · ↑↓ — выбрать · Esc — закрыть';
        el.appendChild(hint);
        el.style.display = 'block';
        setCmdActive(0); // по мере набора выделена самая подходящая (верхняя) команда
    }

    $(document).on('input', '#chat-input', function () {
        const v = this.value;
        // Показываем только пока набирается первое слово, начинающееся с «/»
        if (v.startsWith('/') && !/\s/.test(v)) {
            renderCmdPreview(v);
        } else {
            hideCmdPreview();
        }
    });

    // Capture selection before the delegated submit handler receives Enter.
    document.addEventListener('keydown', function (e) {
        if (e.target.id !== 'chat-input' || e.key !== 'Enter' || e.shiftKey || e.altKey || e.ctrlKey || e.metaKey || e.isComposing || !cmdPreviewOpen()) return;
        e.preventDefault(); e.stopPropagation(); acceptCmd(e.target);
    }, true);

    $(document).on('keydown', '#chat-input', function (e) {
        if (e.key === 'Escape') { hideCmdPreview(); return; }
        if (!cmdPreviewOpen()) return;
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            setCmdActive(cmdActive + 1);
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            setCmdActive(cmdActive - 1);
        } else if (e.key === 'Tab' && !e.shiftKey && !e.altKey && !e.ctrlKey && !e.metaKey) {
            e.preventDefault(); // Tab подставляет команду, а не уводит фокус
            acceptCmd(this);
        }
    });

    $(document).on('mouseenter', '.cmd-preview-item', function () {
        setCmdActive(Array.prototype.indexOf.call(cmdItems(), this)); // мышь и стрелки — одно выделение
    });

    $(document).on('click', '.cmd-preview-item', function () {
        acceptCmd(document.getElementById('chat-input'), this);
    });

    $(document).on('click', function (e) {
        if (!e.target.closest('#cmd-preview') && e.target.id !== 'chat-input') hideCmdPreview();
    });
})();
