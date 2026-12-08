// Measure the original row first: the browser resolves the 3:1 split, chat limits
// and wrapping for this menu, viewport and font. Only give unused width to chat.
(() => {
    const row = document.querySelector('.player-container');
    const column = row.querySelector('.video-container');
    const header = column.querySelector('.header');
    const menu = header.querySelector('.site-nav-stream');
    const burger = header.querySelector('.site-burger');
    const slot = column.querySelector('.video-stage-slot');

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

    function measureColumns() {
        row.removeAttribute('data-fit-columns');
        const inRow = getComputedStyle(row).flexDirection === 'row';
        fitMenu(inRow);
        if (!inRow) return;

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

    function fitColumns(firstShow = false) {
        if (row.hasAttribute('data-await-header')) return;
        const messages = row.querySelector('#chat-messages');
        // Measuring the legacy split temporarily changes the scroll range.
        // Keep the latest message in view across this synchronous layout pass.
        const atBottom = messages && (firstShow ||
            messages.scrollHeight - messages.clientHeight - messages.scrollTop <= 2);
        measureColumns();
        if (header.hasAttribute('data-menu-folded') && burger) {
            // The header can grow or shrink with the stage. Keep even the last
            // item of an open panel reachable in the remaining viewport.
            burger.style.setProperty('--burger-bottom', burger.getBoundingClientRect().bottom + 'px');
        }
        if (atBottom) {
            messages.scrollTop = messages.scrollHeight;
            // Record this programmatic position before another layout change.
            messages.dispatchEvent(new Event('chatpinned'));
        }
    }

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
