const {test, expect} = require('@playwright/test');

// Header lab seeded with menu_groups_fixture.php and mlp-506-header-menu.sql.
const origin = process.env.MLP506_URL || 'http://127.0.0.1:8487';
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(origin)) throw Error('Synthetic loopback lab required');
const nav = '.site-nav-stream';
const items = nav + ' .site-nav-link';
test.use({serviceWorkers: 'block', colorScheme: 'dark'});

test.beforeEach(async ({page}) => {
    await page.routeWebSocket('**/*', () => {});
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.fulfill({status: 204});
        if (url.pathname.startsWith('/live/')) return route.fulfill({body: 'offline'});
        if (url.pathname === '/chat_stream.php') return route.fulfill({contentType: 'text/event-stream', body: ': idle\n\n'});
        return route.continue();
    });
});

async function openHome(page, width) {
    await page.setViewportSize({width, height: 700});
    await page.goto(origin);
    await expect(page.locator('.site-burger-btn')).toBeVisible();
    if (await page.locator('#privacy-panel').isVisible()) await page.locator('[data-privacy-necessary]').click();
}

test('MLP-506: links fold and return together across live viewport and font changes', async ({page}) => {
    await openHome(page, 760);
    const allItems = await page.locator(items).count();
    expect(allItems).toBeGreaterThan(1);

    // Observe actual frames, including the first frame after each resize.
    await page.evaluate(selector => {
        window.menuFrames = [];
        function sample() {
            const count = Array.from(document.querySelectorAll(selector)).filter(item => item.getClientRects().length).length;
            window.menuFrames.push({width: innerWidth, count});
            requestAnimationFrame(sample);
        }
        sample();
    }, items);
    for (const [width, expected] of [[760, 0], [800, 0], [1100, allItems], [800, 0], [1920, allItems]]) {
        await page.evaluate(() => { window.menuFrames.length = 0; });
        await page.setViewportSize({width, height: 700});
        await page.waitForFunction(w => window.menuFrames.filter(frame => frame.width === w).length >= 10, width);
        const counts = await page.evaluate(w => window.menuFrames.filter(frame => frame.width === w).map(frame => frame.count), width);
        expect(counts.at(-1), 'settled width ' + width).toBe(expected);
        expect(counts.every(count => count === 0 || count === allItems)).toBe(true);
        expect(counts.filter((count, index) => index && count !== counts[index - 1]).length,
            'repeated toggles at ' + width).toBeLessThanOrEqual(1);
    }

    await page.setViewportSize({width: 880, height: 700});
    for (const [scale, expected] of [[50, allItems], [150, 0], [50, allItems]]) {
        await page.evaluate(value => window.applyFontScale(value), scale);
        await expect(page.locator(items + ':visible')).toHaveCount(expected);
    }
});

test('MLP-506: changing an admin-defined label changes the threshold at the same viewport', async ({page}) => {
    await openHome(page, 1100);
    const episodes = page.locator(nav + ' a[href="/episodes.php"]');
    await expect(episodes).toBeVisible();
    // Serve a second menu configuration only to this browser, preserving the
    // site's actual header and panel markup and the shared lab's database.
    const title = 'Эпизоды с обсуждениями и дополнительными материалами к вечернему просмотру';
    await page.route(origin + '/', async route => {
        const response = await route.fetch({maxRedirects: 0});
        const body = (await response.text()).replace(/>\s*Эпизоды\s*</g, '>' + title + '<');
        await route.fulfill({response, body});
    });
    await page.reload();
    await expect(episodes).toHaveText(title);
    await expect(page.locator(items + ':visible')).toHaveCount(0);
    await page.locator('.site-burger-btn').click();
    await expect(page.locator('.site-burger-panel').getByRole('link', {name: title})).toBeVisible();
});

test('MLP-506: keyboard focus and logo controls survive folding and unfolding', async ({page}) => {
    await openHome(page, 1920);
    const burger = page.getByRole('button', {name: 'Меню', exact: true});
    const panel = page.locator('.site-burger-panel');
    const headerOnly = panel.locator(':scope > a[href="/episodes.php"]');
    const status = page.locator('[data-stream-status-header]');
    await page.locator(nav + ' > a.site-nav-link').first().focus();
    await page.setViewportSize({width: 800, height: 700});
    await expect(burger).toBeFocused();
    await expect(page.locator(items + ':visible')).toHaveCount(0);
    const [button, dot, logo] = await Promise.all([burger, status, page.locator('.site-logo img:visible')].map(node => node.boundingBox()));
    const letteringY = logo.y + logo.height * 262 / 462;
    for (const rect of [button, dot]) expect(Math.abs(rect.y + rect.height / 2 - letteringY)).toBeLessThanOrEqual(1);
    await status.focus();
    await expect(page.getByRole('tooltip')).toBeVisible();
    await page.keyboard.press('Tab');
    expect(await page.evaluate(selector => document.activeElement.matches(selector), items)).toBe(false);
    await burger.focus();
    await page.keyboard.press('Enter');
    await expect(burger).toHaveAttribute('aria-expanded', 'true');
    await expect(headerOnly).toBeVisible();
    await headerOnly.focus();
    await page.setViewportSize({width: 790, height: 700});
    await expect(page.locator(items + ':visible')).toHaveCount(0);
    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    await expect(headerOnly).toBeFocused();
    await page.setViewportSize({width: 1920, height: 700});
    await expect(headerOnly).toBeHidden();
    await expect(burger).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(panel).toBeHidden();
    await expect(burger).toHaveAttribute('aria-expanded', 'false');
});

test('MLP-506: every folded header link navigates from the burger, including header-only entries', async ({page}) => {
    test.setTimeout(90000);
    await openHome(page, 1920);
    const panel = page.locator('.site-burger-panel');
    const burger = page.locator('.site-burger-btn');
    const expectedLinks = await page.locator(nav + ' a:not([data-stream-status-header])').evaluateAll(links =>
        links.map(link => ({name: link.textContent.trim(), href: link.href})));
    expect(expectedLinks.some(link => new URL(link.href).pathname === '/episodes.php')).toBe(true);
    await burger.click();
    await expect(panel.locator(':scope > a[href="/episodes.php"]')).toBeHidden();
    await expect(panel.getByRole('button', {name: 'Группа B'})).toBeHidden();
    await page.keyboard.press('Escape');
    await page.setViewportSize({width: 800, height: 700});
    for (const {name, href} of expectedLinks) {
        await expect(page.locator(items + ':visible')).toHaveCount(0);
        await burger.click();
        for (const group of await panel.locator('.site-burger-parent:visible').all()) await group.click();
        await expect(panel.getByRole('link', {name: 'Ссылка шапки', exact: true})).toBeVisible();
        const link = panel.getByRole('link', {name, exact: true});
        await expect(link).toHaveCount(1);
        await expect(link).toBeVisible();
        expect(await link.evaluate(node => node.href)).toBe(href);
        await Promise.all([
            page.waitForRequest(request => request.isNavigationRequest() && request.url() === href),
            link.click(),
        ]);
        await expect(page).toHaveURL(href);
        await page.goto(origin);
    }
});

test('MLP-506: the last menu group can be reached and navigated in a low window', async ({page, browserName}) => {
    await openHome(page, 784);
    await page.setViewportSize({width: 784, height: 360});
    await page.evaluate(() => window.applyFontScale(150));
    await expect(page.locator(items + ':visible')).toHaveCount(0);
    const panel = page.locator('.site-burger-panel');
    await page.locator('.site-burger-btn').click();
    const group = panel.getByRole('button', {name: 'Группа B'});
    const child = panel.locator('.site-menu-child', {hasText: 'Ссылка шапки'});
    await expect(group).toHaveAttribute('aria-expanded', 'false');
    await expect(child).toBeHidden();
    await group.focus();
    // WebKit on macOS includes links in the tab order with Option+Tab.
    const nextLink = browserName === 'webkit' && process.platform === 'darwin' ? 'Alt+Tab' : 'Tab';
    await page.keyboard.press(nextLink);
    await expect(child).not.toBeFocused();

    const firstGroup = panel.getByRole('button', {name: 'Группа A'});
    await firstGroup.click();
    await group.click();
    await expect(group).toHaveAttribute('aria-expanded', 'true');
    await group.focus();
    await page.keyboard.press(nextLink);
    await expect(child).toBeFocused();
    expect(await panel.evaluate(node => node.scrollHeight > node.clientHeight && node.scrollTop > 0)).toBe(true);
    await expect(child).toBeInViewport();
    await page.keyboard.press('Escape');
    await expect(panel).toBeHidden();
    await page.locator('.site-burger-btn').click();
    await expect(group).toHaveAttribute('aria-expanded', 'false');
    await expect(child).toBeHidden();
    await group.click();
    await child.click();
    await expect(page).toHaveURL(origin + '/episodes.php');
});
