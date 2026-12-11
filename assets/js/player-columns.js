// Measure the original row first: the browser resolves the 3:1 split, chat limits
// and wrapping for this menu, viewport and font before applying a saved width.
(() => {
    const row = document.querySelector('.player-container');
    const column = row.querySelector('.video-container');
    const header = column.querySelector('.header');
    const menu = header.querySelector('.site-nav-stream');
    const burger = header.querySelector('.site-burger');
    const slot = column.querySelector('.video-stage-slot');

    const chat = row.querySelector('.chat-container');
    const handle = document.createElement('div');
    handle.className = 'chat-width-handle';
    handle.tabIndex = 0;
    handle.setAttribute('role', 'separator');
    handle.setAttribute('aria-label', 'Ширина чата');
    handle.setAttribute('aria-controls', chat.id);
    handle.setAttribute('aria-orientation', 'vertical');
    handle.title = 'Потяните, чтобы изменить ширину чата. Двойной клик — ширина по умолчанию';
    chat.prepend(handle);

    const storageKey = 'mlp.home.chatWidth';
    const keyStep = 16;
    let preferred = null;
    try {
        const saved = Number(localStorage.getItem(storageKey));
        if (Number.isFinite(saved) && saved > 0) preferred = saved;
    } catch { /* Storage can be disabled. Keep the setting for this page. */ }

    let limits;
    let drag;

    function fitMenu(inRow) {
        // Measure the expanded menu in the original column. Neither the compact
        // indicator nor the width handed to chat can change this decision.
        let folded = false;
        if (inRow) {
            menu.setAttribute('data-measure-menu', '');
            const right = header.getBoundingClientRect().right - parseFloat(getComputedStyle(header).paddingRight);
            folded = menu.getBoundingClientRect().right > right + 0.02;
            menu.removeAttribute('data-measure-menu');
        }
        if (folded === header.hasAttribute('data-menu-folded')) return;
        const focus = document.activeElement;
        header.toggleAttribute('data-menu-folded', folded);
        if (header.contains(focus) && !focus.getClientRects().length) {
            header.querySelector('.site-burger-btn')?.focus({preventScroll: true});
        }
    }

    function fitDefaultColumns() {
        const original = slot.getBoundingClientRect();
        const target = original.height * 16 / 9;
        if (original.width - target < 0.5) return;

        const originalHeight = header.getBoundingClientRect().height;
        const overflow = Math.max(0, header.scrollWidth - header.clientWidth);
        function headerFits(width) {
            header.style.width = width + 'px';
            return header.getBoundingClientRect().height <= originalHeight + 0.01
                && header.scrollWidth - header.clientWidth <= overflow;
        }

        // The smallest safe width may lie between the stage width and the
        // original column width when a narrower header would gain a line.
        let width = target;
        if (!headerFits(width)) {
            let low = width;
            width = original.width;
            while (width - low > 0.25) {
                const middle = (width + low) / 2;
                if (headerFits(middle)) width = middle;
                else low = middle;
            }
        }
        header.style.removeProperty('width');
        row.style.setProperty('--video-column-width', width + 'px');
        row.setAttribute('data-fit-columns', '');
    }

    function applyWidth() {
        let width = limits.initial;
        if (preferred !== null) {
            width = Math.min(limits.max, Math.max(limits.min, preferred));
            row.style.setProperty('--chat-column-width', width + 'px');
            row.style.setProperty('--video-column-width', (limits.total - width) + 'px');
            row.setAttribute('data-user-columns', width > limits.initial ? 'wide-chat' : '');
        }
        handle.setAttribute('aria-valuenow', Math.round(width));
    }

    function measureColumns() {
        row.removeAttribute('data-user-columns');
        row.removeAttribute('data-fit-columns');
        const inRow = getComputedStyle(row).flexDirection === 'row';
        fitMenu(inRow);
        if (!inRow) {
            limits = null;
            if (drag) cancelDrag();
            return;
        }

        fitDefaultColumns();
        const initial = chat.getBoundingClientRect().width;
        const columnBox = column.getBoundingClientRect();
        // Keep both outer edges of the default pair fixed, including the
        // centered pair on ultrawide displays.
        const total = columnBox.width + initial;
        // Preserve the default header including any space it already takes
        // above a width-limited player. Recompute on each viewport or font fit.
        row.style.setProperty('--default-header-height', header.getBoundingClientRect().height + 'px');
        const headerStyle = getComputedStyle(header);
        const gap = parseFloat(getComputedStyle(row).columnGap);
        const menuBox = menu.getBoundingClientRect();
        let menuRight = menuBox.right;
        if (getComputedStyle(menu).flexBasis === '100%') {
            // At intermediate widths the menu fills a separate line. Only
            // its contents and the logo above it need to fit after a drag.
            menu.style.flexBasis = 'max-content';
            menuRight = Math.max(menuBox.left + menu.getBoundingClientRect().width,
                header.querySelector('.site-logo').getBoundingClientRect().right);
            menu.style.removeProperty('flex-basis');
        }
        const headerWidth = menuRight - columnBox.left + Math.max(parseFloat(headerStyle.paddingRight), 16 - gap);

        // The header normally consumes spare vertical space. Its natural
        // height gives the largest 16:9 video that the viewport can hold.
        header.style.flexGrow = '0';
        const availableHeight = columnBox.height - header.getBoundingClientRect().height
            - parseFloat(headerStyle.marginBottom);
        header.style.removeProperty('flex-grow');
        const heightMinimum = Math.ceil(total - availableHeight * 16 / 9);
        const viewportMinimum = Math.ceil(document.documentElement.clientWidth * 0.22);
        const minimum = Math.max(320, heightMinimum, viewportMinimum);
        // Keep the default split reachable, including when a higher floor
        // would leave less than one keyboard step of travel.
        const min = minimum > 320 && initial - minimum < keyStep ? initial : minimum;
        limits = {
            initial, total, min,
            max: Math.max(initial, Math.floor(total - headerWidth)),
        };
        handle.setAttribute('aria-valuemin', Math.round(limits.min));
        handle.setAttribute('aria-valuemax', Math.round(limits.max));
        applyWidth();
    }

    function keepChatPosition(update, firstShow = false) {
        const messages = row.querySelector('#chat-messages');
        // Measuring the legacy split temporarily changes the scroll range.
        // Keep the latest message in view across this synchronous layout pass.
        const atBottom = messages && (firstShow ||
            messages.scrollHeight - messages.clientHeight - messages.scrollTop <= 2);
        update();
        if (header.hasAttribute('data-menu-folded') && burger) {
            burger.style.setProperty('--burger-bottom', burger.getBoundingClientRect().bottom + 'px');
        }
        if (atBottom) {
            messages.scrollTop = messages.scrollHeight;
            // Record this programmatic position before another layout change.
            messages.dispatchEvent(new Event('chatpinned'));
        }
    }

    function fitColumns(firstShow = false) {
        // The fullscreen drawer temporarily owns the chat. Measure its page column after exit.
        if (slot.querySelector('.tv-active') || (document.fullscreenElement && slot.contains(document.fullscreenElement))) return;
        if (!row.hasAttribute('data-await-header')) keepChatPosition(measureColumns, firstShow);
    }

    function setWidth(value) {
        const width = Math.min(limits.max, Math.max(limits.min, value));
        if (Math.abs(width - chat.getBoundingClientRect().width) < 0.02) return;
        preferred = width;
        keepChatPosition(applyWidth);
    }

    function saveWidth() {
        try {
            if (preferred === null) localStorage.removeItem(storageKey);
            else localStorage.setItem(storageKey, String(preferred));
        } catch { /* Keep resizing available without storage. */ }
    }

    function resetWidth() {
        preferred = null;
        saveWidth();
        fitColumns();
    }

    function moveDrag(x) {
        setWidth(drag.width + drag.x - x);
    }

    function endDrag() {
        cancelAnimationFrame(drag.frame);
        const id = drag.id;
        drag = null;
        row.removeAttribute('data-resizing-chat');
        if (handle.hasPointerCapture(id)) handle.releasePointerCapture(id);
    }

    function cancelDrag() {
        preferred = drag.previous;
        endDrag();
        if (limits) fitColumns();
    }

    handle.addEventListener('pointerdown', event => {
        if (!limits || drag || !event.isPrimary || event.button !== 0) return;
        drag = {id: event.pointerId, x: event.clientX, width: chat.getBoundingClientRect().width,
            previous: preferred, frame: 0};
        handle.setPointerCapture(event.pointerId);
        row.setAttribute('data-resizing-chat', '');
    });
    handle.addEventListener('pointermove', event => {
        if (drag?.id !== event.pointerId) return;
        drag.latestX = event.clientX;
        if (drag.frame) return;
        drag.frame = requestAnimationFrame(() => {
            drag.frame = 0;
            moveDrag(drag.latestX);
        });
    });
    handle.addEventListener('pointerup', event => {
        if (drag?.id !== event.pointerId) return;
        if (event.clientX !== drag.x || drag.latestX !== undefined) {
            moveDrag(event.clientX);
            saveWidth();
        }
        endDrag();
    });
    handle.addEventListener('lostpointercapture', event => {
        if (drag?.id === event.pointerId) cancelDrag();
    });
    handle.addEventListener('dblclick', resetWidth);
    handle.addEventListener('keydown', event => {
        if (!limits) return;
        if (event.key === 'Enter') resetWidth();
        else if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            setWidth(chat.getBoundingClientRect().width + (event.key === 'ArrowLeft' ? keyStep : -keyStep));
            saveWidth();
        } else return;
        event.preventDefault();
    });

    // A webfont swap can change the number of menu lines. Prepare just the
    // visible menu faces and the active logo before presenting the desktop row.
    function showColumns() {
        const wasHidden = getComputedStyle(row).visibility === 'hidden';
        row.removeAttribute('data-await-header');
        fitColumns(wasHidden);
    }

    function prepareHeader() {
        if (getComputedStyle(row).visibility !== 'hidden') return showColumns();

        const links = header.querySelectorAll('.site-nav-link');
        const text = menu?.textContent || '';
        const fonts = new Set(Array.from(links, link => {
            const style = getComputedStyle(link);
            return [style.fontStyle, style.fontWeight, style.fontSize, style.fontFamily].join(' ');
        }));
        const logo = Array.from(header.querySelectorAll('.site-logo img[data-custom-logo]')).find(
            image => getComputedStyle(image).display !== 'none' && !image.complete
        );
        // Track successful loads explicitly. WebKit can report check() as true
        // for a face with a failed subset while another subset is still loading.
        let fontsReady = false;
        const menuFonts = Promise.all([...fonts].map(font => document.fonts.load(font, text)))
            .then(() => { fontsReady = true; });
        const pending = [menuFonts];
        if (logo) pending.push(logo.decode());

        // A stalled font or a remote custom image must not keep the homepage
        // blank. Keep the fallback metrics for this visit if the deadline wins.
        function finish() {
            if (!row.hasAttribute('data-await-header')) return;
            clearTimeout(timeout);
            if (!fontsReady && menu) {
                menu.style.fontFamily = "'Segoe UI', Tahoma, sans-serif";
            }
            if (logo && !logo.complete) {
                logo.style.aspectRatio = logo.getAttribute('width') + ' / ' + logo.getAttribute('height');
            }
            showColumns();
        }
        const timeout = setTimeout(finish, 1500);
        Promise.allSettled(pending).then(finish);
    }
    prepareHeader();
    if (!window.ResizeObserver) return;

    // A font or viewport change can notify several boxes in one batch.
    // Run outside observer delivery so resizing chat cannot invalidate a
    // pending notification for its children in the same delivery cycle.
    let scheduled = false;
    function scheduleFit() {
        if (scheduled) return;
        scheduled = true;
        requestAnimationFrame(() => {
            scheduled = false;
            fitColumns();
        });
    }
    document.addEventListener('fullscreenchange', scheduleFit);
    slot.addEventListener('mlp:tv-mode', scheduleFit);
    const observer = new ResizeObserver(scheduleFit);
    observer.observe(row);
    for (const item of header.querySelectorAll('.site-logo, .site-burger-btn, .site-nav > *')) {
        observer.observe(item);
    }
    // A profile scale change also needs a measurement when every link is hidden.
    new MutationObserver(scheduleFit).observe(document.documentElement, {
        attributes: true, attributeFilter: ['style', 'class'],
    });
    document.fonts?.addEventListener('loadingdone', scheduleFit);
})();
