(() => {
    'use strict';

    const stage = document.querySelector('.player-container .video-stage');
    const fullscreen = stage?.querySelector('.stream-fullscreen');
    const chat = document.querySelector('.player-container > #chat');
    const feed = chat?.querySelector('#chat-messages');
    if (!fullscreen || !feed) return;

    // Создаём окно при первом входе в режим телевизора.
    let ui;
    let active = false;
    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'tv-toggle';
    toggle.title = 'Чат (C)';
    toggle.hidden = true;
    toggle.setAttribute('aria-expanded', 'false');
    toggle.setAttribute('aria-controls', 'tv-chat-drawer');
    toggle.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 14a3 3 0 0 1-3 3H9l-5 4v-4a3 3 0 0 1-2-3V6a3 3 0 0 1 3-3h12a3 3 0 0 1 3 3zM7 8h8m-8 4h5"/></svg>Чат <span class="tv-badge" hidden></span><kbd aria-hidden="true">C</kbd>';
    const badge = toggle.querySelector('.tv-badge');
    const unread = new Set();
    const cards = new Map();
    const feedTabIndex = feed.getAttribute('tabindex');
    const storageKey = 'mlp.tv-chat.settings';
    let hideTimer;
    let quickDismissed = false;
    let escapeRequest;
    let escapeLocked = false;
    let uploadsInFlight = 0;
    let readingPosition;
    let beforeFullscreen;

    // Вставка или перетаскивание может запустить ещё одну загрузку до конца первой.
    $(document).on('ajaxSend', (_event, request, options) => {
        if (!(options.data instanceof FormData) || options.data.get('action') !== 'upload_file') return;
        if (!document.getElementById('chat-upload-btn')?.disabled) return;
        uploadsInFlight++;
        request.always(() => { uploadsInFlight--; });
    });

    function markPosition(node) {
        const marker = document.createComment('tv-chat');
        node.before(marker);
        return marker;
    }

    let pageSlot, inputSlot, noticeSlot;
    const notice = chat.querySelector('#chat-notification-area');
    const settings = {ticker: true, side: 'left', quick: true, largeText: false};
    try {
        const saved = JSON.parse(localStorage.getItem(storageKey));
        settings.largeText = saved?.largeText === true;
        settings.ticker = saved?.ticker !== false;
        settings.quick = saved?.quick !== false;
        settings.side = saved?.side === 'right' ? 'right' : 'left';
    } catch { /* Используются исходные настройки. */ }

    function updateBadge() {
        badge.textContent = String(unread.size);
        badge.hidden = unread.size === 0;
        const open = !ui.drawer.hidden;
        toggle.setAttribute('aria-expanded', String(open));
        toggle.setAttribute('aria-label', open ? 'Закрыть чат' : 'Открыть чат' +
            (unread.size ? ', непрочитанных сообщений ' + unread.size : ''));
    }

    function removeCard(id) {
        const card = cards.get(id);
        if (!card) return;
        clearTimeout(card.timer);
        card.element.remove();
        cards.delete(id);
    }

    function clearMessages() {
        for (const id of cards.keys()) removeCard(id);
        unread.clear();
        updateBadge();
    }

    feed.addEventListener('mlp:chat-message', ({detail}) => {
        if (!active || !ui.drawer.hidden) return;
        const id = String(detail.id);
        if (!detail.own) unread.add(id);
        updateBadge();
        if (!settings.ticker) return;
        const limit = stage.classList.contains('tv-compact') ? 2 : 3;
        while (cards.size >= limit) removeCard(cards.keys().next().value);
        const element = document.createElement('article');
        element.className = 'tv-message';
        element.dataset.id = id;
        const author = document.createElement('span');
        author.className = 'tv-author';
        author.textContent = detail.author;
        element.append(author);
        if (detail.text) {
            const body = document.createElement('div');
            body.className = 'tv-body';
            body.textContent = detail.text;
            element.append(body);
        }
        const attachments = detail.attachments || [];
        const textDeadline = Date.now() + 7000;
        if (attachments.length) {
            const strip = document.createElement('div');
            strip.className = 'tv-attachments';
            for (const item of attachments.slice(0, 3)) {
                const image = document.createElement('img');
                const sticker = item.kind === 'sticker';
                const fallback = sticker ? 'Стикер' : 'Изображение';
                if (sticker) image.className = 'tv-sticker';
                image.alt = item.alt || fallback;
                image.addEventListener('error', () => {
                    const label = document.createElement('span');
                    label.textContent = fallback;
                    image.replaceWith(label);
                    if (cards.get(id) === card && !strip.querySelector('img') && !element.classList.contains('tv-leaving')) {
                        clearTimeout(card.timer);
                        card.timer = setTimeout(fade, Math.max(0, textDeadline - Date.now()));
                    }
                }, {once: true});
                image.src = item.src;
                strip.append(image);
            }
            if (attachments.length > 3) {
                const more = document.createElement('span');
                more.className = 'tv-more';
                more.textContent = '+' + (attachments.length - 3);
                strip.append(more);
            }
            element.append(strip);
        }
        ui.ticker.append(element);
        function fade() {
            element.classList.add('tv-leaving');
            card.timer = setTimeout(() => removeCard(id), 500);
        }
        const card = {element, timer: setTimeout(fade, attachments.length ? 10000 : 7000)};
        cards.set(id, card);
    });
    feed.addEventListener('mlp:chat-delete', ({detail}) => {
        if (!active) return;
        for (const id of detail.ids) {
            unread.delete(String(id));
            removeCard(String(id));
        }
        updateBadge();
    });
    feed.addEventListener('mlp:chat-reset', () => { if (active) clearMessages(); });

    function refreshQuick(wake) {
        clearTimeout(hideTimer);
        const input = ui.quick.querySelector('#chat-input');
        const available = active && !quickDismissed && ui.drawer.hidden && settings.quick && input;
        const pinned = available && (input.value.length > 0 || ui.quick.contains(document.activeElement));
        ui.quick.hidden = !available || (!wake && !pinned);
        if (available && wake && !pinned) hideTimer = setTimeout(() => refreshQuick(false), 4000);
    }

    function lockEscape() {
        if (document.fullscreenElement !== stage || !navigator.keyboard?.lock) return;
        const request = navigator.keyboard.lock(['Escape']);
        escapeRequest = request;
        request.then(() => {
            if (escapeRequest === request) escapeLocked = true;
        }, () => { /* При отказе браузера остаются Tab и пустой Enter. */ });
    }

    function releaseEscape() {
        if (escapeRequest) navigator.keyboard.unlock();
        escapeRequest = null;
        escapeLocked = false;
    }

    function handleQuickKey(event) {
        const input = event.target;
        if (input.id !== 'chat-input' || event.defaultPrevented || event.isComposing ||
            event.ctrlKey || event.altKey || event.metaKey) return;
        const emptyEnter = event.key === 'Enter' && !event.shiftKey && !input.value.trim() &&
            uploadsInFlight === 0 && !ui.quick.querySelector('.quote-preview-item');
        if (event.key !== 'Tab' && !emptyEnter && !(event.key === 'Escape' && escapeLocked)) return;
        event.preventDefault();
        event.stopPropagation();
        quickDismissed = true;
        input.blur();
        refreshQuick(false);
    }

    // Удерживаем слой над iframe до конца жеста. WebKit может завершить касание без click.
    function handleStagePress(event) {
        const input = document.activeElement;
        if (!active || input?.id !== 'chat-input' || event.target === input) return;
        if (event.target.closest('.tv-drawer, .tv-quick, .self-hosted-controls, .stream-reaction-tools, ' +
            'button, a, input, select, textarea, label, [role=button], #global-lightbox, #chat-context-menu')) {
            if (event.type === 'pointerdown') input.blur();
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        if (event.type === 'click' || event.type === 'touchend') input.blur();
    }

    // Keep the original form (including quotes, edits and pending submits) and
    // the mounted feed. The page continues to lay out the feed while the drawer is closed.
    function placeChat(open, wake = false, beforeResize) {
        // An offscreen page feed can grow and clamp a reader to the bottom.
        // Keep the last visible reading position until the drawer opens again.
        readingPosition = beforeResize || window.MlpChatViewport?.capture(readingPosition);
        const area = document.querySelector('.chat-input-area');
        const editing = document.activeElement?.id === 'chat-input';
        if (open) {
            releaseEscape();
            quickDismissed = false;
            ui.drawer.hidden = false;
            ui.layout();
            ui.host.append(chat);
        } else if (chat.parentNode !== pageSlot.parentNode) {
            pageSlot.after(chat);
        }
        if (area && active && !open && area.querySelector('#chat-input')) {
            ui.quick.append(area);
        } else if (area && area.previousSibling !== inputSlot) {
            inputSlot.after(area);
        }
        if (notice) {
            if (active && !open) stage.append(notice);
            else noticeSlot.after(notice);
        }
        ui.drawer.hidden = !open;
        ui.corner.hidden = !active || open;
        ui.closeSettings();
        refreshQuick(wake);
        window.MlpChatViewport?.restore(readingPosition);
        if (!active) readingPosition = null;
        if (open) {
            const reactionToggle = stage.querySelector('.stream-reaction-toggle[aria-expanded="true"]');
            reactionToggle?.click();
            feed.tabIndex = 0;
            feed.focus({preventScroll: true});
        } else {
            if (feedTabIndex === null) feed.removeAttribute('tabindex');
            else feed.setAttribute('tabindex', feedTabIndex);
            if (!active && editing) area?.querySelector('#chat-input')?.focus({preventScroll: true});
        }
        clearMessages();
    }

    function closeDrawer() {
        placeChat(false, true);
        toggle.focus({preventScroll: true});
    }

    function toggleDrawer() {
        if (ui.drawer.hidden) placeChat(true);
        else closeDrawer();
    }

    function setup() {
        pageSlot = markPosition(chat);
        inputSlot = markPosition(chat.querySelector('.chat-input-area'));
        if (notice) noticeSlot = markPosition(notice);
        ui = window.MlpTvWindow.create(stage);
        fullscreen.before(toggle);
        toggle.addEventListener('click', toggleDrawer);
        ui.close.addEventListener('click', closeDrawer);

        const ticker = ui.settings.querySelector('[name=ticker]');
        const largeText = ui.settings.querySelector('[name=largeText]');
        const quick = ui.settings.querySelector('[name=quick]');
        const right = ui.settings.querySelector('[value=right]');
        ticker.checked = settings.ticker;
        quick.checked = settings.quick;
        largeText.checked = settings.largeText;
        stage.classList.toggle('tv-large-text', settings.largeText);
        ui.settings.querySelector('[value=' + settings.side + ']').checked = true;
        stage.classList.toggle('tv-side-right', right.checked);
        ui.corner.classList.toggle('tv-corner-right', right.checked);
        ui.settings.addEventListener('change', () => {
            settings.ticker = ticker.checked;
            settings.quick = quick.checked;
            settings.largeText = largeText.checked;
            stage.classList.toggle('tv-large-text', settings.largeText);
            settings.side = right.checked ? 'right' : 'left';
            stage.classList.toggle('tv-side-right', right.checked);
            ui.corner.classList.toggle('tv-corner-right', right.checked);
            ui.layout();
            try { localStorage.setItem(storageKey, JSON.stringify(settings)); } catch { /* Запрет хранения. */ }
        });

        ui.quick.addEventListener('input', () => refreshQuick(true));
        ui.quick.addEventListener('focusin', event => {
            refreshQuick(true);
            if (event.target.id === 'chat-input') lockEscape();
        });
        ui.quick.addEventListener('focusout', event => {
            if (event.target.id === 'chat-input') releaseEscape();
            queueMicrotask(() => refreshQuick(true));
        });
        ui.quick.addEventListener('keydown', handleQuickKey);
        for (const event of ['pointerdown', 'mousedown', 'click']) {
            stage.addEventListener(event, handleStagePress, true);
        }
        stage.addEventListener('touchend', handleStagePress, {capture: true, passive: false});
        stage.addEventListener('pointerup', event => {
            if (active && ui.drawer.hidden && event.pointerType === 'touch') refreshQuick(true);
        });
        stage.addEventListener('pointermove', () => {
            if (active && ui.drawer.hidden) refreshQuick(true);
        });
        // The login dialog lives on the page outside the fullscreen top layer.
        ui.host.addEventListener('click', async event => {
            if (!event.target.closest('#login-link')) return;
            event.preventDefault();
            event.stopPropagation();
            try { await stage.exitTvMode(); }
            catch { return; }
            window.openLoginModal();
        }, true);
    }

    // Firefox can resize the OS viewport before fullscreenchange. Capture the
    // page layout while it still has the original height and line wrapping.
    fullscreen.addEventListener('click', () => {
        beforeFullscreen = window.MlpChatViewport?.capture(readingPosition);
    }, true);
    stage.addEventListener('mlp:tv-mode', () => {
        const entered = stage.classList.contains('tv-active');
        if (active === entered) return;
        active = entered;
        quickDismissed = false;
        if (!active) releaseEscape();
        if (!ui) setup();
        toggle.hidden = !active;
        placeChat(false, false, beforeFullscreen);
        beforeFullscreen = null;
    });

    document.addEventListener('keydown', event => {
        if (!active || stage.querySelector('#global-lightbox') || event.defaultPrevented || event.repeat || event.isComposing ||
            event.ctrlKey || event.altKey || event.metaKey ||
            event.target.isContentEditable || event.target.closest?.('input,textarea,select,[role=textbox]')) return;
        const slash = event.key === '/' || (!event.shiftKey && event.code === 'Slash');
        if (event.shiftKey && !slash && event.code !== 'KeyT') return;
        if (event.code === 'KeyC') {
            event.preventDefault();
            toggleDrawer();
        } else if ((slash || event.code === 'KeyT' || (event.key === 'Enter' && !ui.quick.contains(event.target))) &&
            ui.drawer.hidden && settings.quick) {
            const input = ui.quick.querySelector('#chat-input');
            if (!input) return;
            event.preventDefault();
            quickDismissed = false;
            refreshQuick(true);
            input.focus({preventScroll: true});
            if (slash && !input.value.trim()) {
                input.setRangeText('/', 0, input.value.length, 'end');
                input.dispatchEvent(new Event('input', {bubbles: true}));
            }
        } else if (event.key === 'Escape' && navigator.keyboard?.lock && ui.drawer.hidden &&
            settings.quick && ui.quick.querySelector('#chat-input')) {
            // Вне поля Chromium может передать Escape странице уже после unlock().
            stage.exitTvMode().catch(() => {});
        }
    });
})();
