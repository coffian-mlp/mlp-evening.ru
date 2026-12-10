(() => {
    'use strict';

    const stage = document.querySelector('.player-container .video-stage');
    const fullscreen = stage?.querySelector('.stream-fullscreen');
    const chat = document.querySelector('.player-container > #chat');
    const feed = chat?.querySelector('#chat-messages');
    if (!stage?.requestFullscreen || !fullscreen || !feed) return;

    // The drawer is allocated on the first actual stage fullscreen transition.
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
    let readingPosition;
    let beforeFullscreen;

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
        if (cards.size === 3) removeCard(cards.keys().next().value);
        const element = document.createElement('article');
        element.className = 'tv-message';
        element.dataset.id = id;
        const author = document.createElement('span');
        author.className = 'tv-author';
        author.textContent = detail.author;
        const body = document.createElement('div');
        body.className = 'tv-body';
        body.textContent = detail.text;
        element.append(author, body);
        ui.ticker.append(element);
        const card = {element, timer: setTimeout(() => {
            element.classList.add('tv-leaving');
            card.timer = setTimeout(() => removeCard(id), 500);
        }, 7000)};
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
        const available = active && ui.drawer.hidden && settings.quick && input;
        const pinned = available && (input.value.length > 0 || ui.quick.contains(document.activeElement));
        ui.quick.hidden = !available || (!wake && !pinned);
        if (available && wake && !pinned) hideTimer = setTimeout(() => refreshQuick(false), 4000);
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
        ui.corner.classList.toggle('tv-corner-right', right.checked);
        ui.settings.addEventListener('change', () => {
            settings.ticker = ticker.checked;
            settings.quick = quick.checked;
            settings.largeText = largeText.checked;
            stage.classList.toggle('tv-large-text', settings.largeText);
            settings.side = right.checked ? 'right' : 'left';
            ui.corner.classList.toggle('tv-corner-right', right.checked);
            try { localStorage.setItem(storageKey, JSON.stringify(settings)); } catch { /* Запрет хранения. */ }
        });

        for (const event of ['input', 'focusin']) ui.quick.addEventListener(event, () => refreshQuick(true));
        ui.quick.addEventListener('focusout', () => queueMicrotask(() => refreshQuick(true)));
        stage.addEventListener('pointermove', () => {
            if (active && ui.drawer.hidden) refreshQuick(true);
        });
        // The login dialog lives on the page outside the fullscreen top layer.
        ui.host.addEventListener('click', async event => {
            if (!event.target.closest('#login-link')) return;
            event.preventDefault();
            event.stopPropagation();
            try { await document.exitFullscreen(); }
            catch { return; }
            window.openLoginModal();
        }, true);
    }

    // Firefox can resize the OS viewport before fullscreenchange. Capture the
    // page layout while it still has the original height and line wrapping.
    fullscreen.addEventListener('click', () => {
        beforeFullscreen = window.MlpChatViewport?.capture(readingPosition);
    }, true);
    document.addEventListener('fullscreenchange', () => {
        const entered = document.fullscreenElement === stage;
        if (active === entered) return;
        active = entered;
        stage.classList.toggle('tv-active', active);
        if (!ui) setup();
        toggle.hidden = !active;
        placeChat(false, false, beforeFullscreen);
        beforeFullscreen = null;
    });

    document.addEventListener('keydown', event => {
        if (!active || stage.querySelector('#global-lightbox') || event.defaultPrevented || event.repeat || event.isComposing ||
            event.ctrlKey || event.altKey || event.metaKey || event.shiftKey ||
            event.target.isContentEditable || event.target.closest?.('input,textarea,select,[role=textbox]')) return;
        if (event.code === 'KeyC') {
            event.preventDefault();
            toggleDrawer();
        } else if (event.key === 'Enter' && ui.drawer.hidden && settings.quick && !ui.quick.contains(event.target)) {
            const input = ui.quick.querySelector('#chat-input');
            if (!input) return;
            event.preventDefault();
            refreshQuick(true);
            input.focus({preventScroll: true});
        }
    });
})();
