const {test, expect, devices} = require('@playwright/test');

const origin = process.env.MLP503_URL || 'http://127.0.0.1:8487';
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(origin)) throw Error('Synthetic loopback lab required');

// Coordinates on the original 1200 × 462 artwork, independent of the CSS.
const lettering = {luna: 262, celestia: 264};
const desktop = [
    [1920, 1080], [1920, 950], [1920, 945], [1920, 920], [1920, 830],
    [1536, 760], [1536, 720], [1512, 860], [1470, 830], [1440, 760],
    [1366, 630], [1280, 630], [1280, 650], [1280, 1024], [1024, 768],
    [2560, 1300], [2560, 960], [3440, 1300],
];
const touch = [
    'iPhone SE (3rd gen)', 'iPhone 15', 'iPhone 15 Pro Max', 'iPhone 15 landscape',
    'iPhone 15 Pro Max landscape', 'iPad Pro 11', 'iPad Pro 11 landscape',
];
const commonPages = [
    '/privacy.php', '/login.php', '/episodes.php', '/archive.php', '/schedule.php',
    '/profile.php', '/dashboard/', '/stream-preview.php',
];
const restricted = new Set(['/profile.php', '/dashboard/', '/stream-preview.php']);

test.use({serviceWorkers: 'block', reducedMotion: 'reduce'});

async function open(page, pathname) {
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    page.on('console', m => { if (m.type() === 'error') errors.push(m.text()); });
    await page.routeWebSocket('**/*', () => {});
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.fulfill({status: 204});
        if (url.pathname.startsWith('/live/')) return route.fulfill({body: 'offline'});
        if (url.pathname === '/chat_stream.php') return route.fulfill({contentType: 'text/event-stream', body: ': idle\n\n'});
        if (url.searchParams.get('action') === 'stream_status') {
            const now = Math.floor(Date.now() / 1000);
            return route.fulfill({json: {success: true, data: {
                source: 'self_hosted', state: 'offline', observed_at: now, revision: now, expires_at: now + 35,
            }}});
        }
        return route.continue();
    });
    if (restricted.has(pathname)) {
        const login = await page.request.get(origin + '/login.php');
        const csrf = (await login.text()).match(/meta name="csrf-token" content="([^"]+)"/)[1];
        const response = await page.request.post(origin + '/api.php', {form: {
            action: 'login', username: 'synthetic487admin', password: 'Synthetic487!OnlyLocal', csrf_token: csrf,
        }});
        expect((await response.json()).success).toBe(true);
    }
    await page.goto(origin + pathname);
    await expect(page).toHaveURL(origin + pathname);
    await expect(page.locator('[data-stream-status-header]')).toHaveAttribute('data-stream-status-state', 'offline');
    await expect(page.locator('.site-logo')).toBeVisible();
    return errors;
}

async function sample(page, theme, scale) {
    return page.evaluate(async ({theme, scale, sourceLine}) => {
        document.documentElement.dataset.theme = theme;
        window.applyFontScale(scale);
        const header = document.querySelector('.video-container .header, .main-header .header-content');
        const image = header.querySelector('.theme-logo-' + theme);
        await image.decode();
        header.getBoundingClientRect();
        await document.fonts.ready;
        // The column solver schedules another frame from ResizeObserver.
        // Read its final layout after observer delivery and menu font transitions.
        const transitions = header.getAnimations({subtree: true}).filter(a => a instanceof CSSTransition);
        await Promise.all(transitions.map(a => a.finished.catch(() => {})));
        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(() => setTimeout(resolve, 0))));
        const box = el => el?.getBoundingClientRect().toJSON();
        const logo = box(image);
        const artworkHeight = Math.min(logo.height, logo.width * image.naturalHeight / image.naturalWidth);
        const line = logo.top + (logo.height - artworkHeight) / 2 + artworkHeight * sourceLine / 462;
        const nav = box(header.querySelector('.site-nav'));
        const centers = selector => Array.from(header.querySelectorAll(selector)).map(el => {
            const r = box(el);
            return {name: el.className, y: r.top + r.height / 2, height: r.height};
        }).filter(r => r.height > 0);
        return {
            header: box(header), logo, nav, line, naturalWidth: image.naturalWidth, naturalHeight: image.naturalHeight,
            controls: centers('.site-burger-btn, .theme-switch'),
            items: centers('.site-nav .site-nav-link, [data-stream-status-header], [data-stream-status-header] .stream-status-dot'),
            stage: box(document.querySelector('.player-container .video-stage')),
            column: box(document.querySelector('.video-container')),
            chat: box(document.querySelector('.player-container .chat-container')),
            overflow: document.documentElement.scrollWidth - innerWidth,
        };
    }, {theme, scale, sourceLine: lettering[theme]});
}

const near = (a, b, field) => expect(Math.abs(a - b), field + ' (' + a + ' vs ' + b + ')').toBeLessThanOrEqual(1);

function check(sample, targetWidth) {
    const {header, logo, line, nav, controls, items, stage, column, chat} = sample;
    expect([sample.naturalWidth, sample.naturalHeight]).toEqual([1200, 462]);
    expect(sample.overflow).toBeLessThanOrEqual(1);
    expect(items.some(item => item.name.includes('stream-status-dot'))).toBe(true);
    // MLP-485 moves the whole panel onto its own row. Controls alongside
    // the logo share its lettering axis; the next row keeps its own center.
    const separateRow = nav.top >= logo.bottom - 1;
    if (header.width >= 1400) expect(separateRow, 'menu fits beside the logo').toBe(false);
    const navLine = separateRow ? nav.top + nav.height / 2 : line;
    for (const item of items) near(item.y, navLine, item.name);
    for (const control of controls) {
        if (control.name.includes('site-burger-btn') || control.y - control.height / 2 < logo.bottom - 1) {
            near(control.y, line, control.name);
        }
    }
    expect(Math.max(logo.bottom, nav.bottom)).toBeLessThanOrEqual(header.bottom + 1);
    if (!stage) return;
    expect(controls.some(control => control.name.includes('site-burger-btn'))).toBe(true);
    expect(stage.top).toBeGreaterThanOrEqual(header.bottom - 1);
    near(stage.width, stage.height * 16 / 9, 'player aspect');
    if (targetWidth) {
        near(stage.width, column.width, 'full column');
        near(stage.width, 1434, 'video width');
        near(chat.width, 450, 'chat width');
    }
}

async function dimensions(page, width, height, home) {
    await page.setViewportSize({width, height});
    for (const scale of [100, 125, 150]) {
        for (const theme of ['luna', 'celestia']) {
            await test.step(width + '×' + height + ' ' + scale + '% ' + theme, async () => {
                check(await sample(page, theme, scale), home && width === 1920 && [945, 950].includes(height) && scale === 100);
            });
        }
    }
}

test('MLP-503 lettering across desktop resize and font changes', async ({page}) => {
    test.setTimeout(120000);
    const errors = await open(page, '/');
    for (const [width, height] of desktop) await dimensions(page, width, height, true);
    // A single-pixel viewport change must not switch between two logo sizes.
    const heights = [];
    for (let height = 910; height <= 1010; height++) {
        await page.setViewportSize({width: 1920, height});
        heights.push(await page.locator('.site-logo').evaluate(el => el.getBoundingClientRect().height));
    }
    expect(heights.at(-1) - heights[0]).toBeGreaterThan(50);
    near(heights.at(-1), 430 * 462 / 1200, 'tall desktop logo');
    for (let i = 1; i < heights.length; i++) {
        const delta = heights[i] - heights[i - 1];
        expect(delta).toBeGreaterThanOrEqual(-0.1);
        expect(delta).toBeLessThan(3);
    }
    expect(errors).toEqual([]);
});

test('MLP-503 no transient horizontal scroll when a fitted row narrows', async ({page}) => {
    await page.setViewportSize({width: 1920, height: 830});
    const errors = await open(page, '/');
    await sample(page, 'luna', 150);
    await page.evaluate(() => {
        window.resizeFrames = [];
        function observe() {
            window.resizeFrames.push({viewport: innerWidth, overflow: document.documentElement.scrollWidth - innerWidth});
            window.resizeObservation = requestAnimationFrame(observe);
        }
        observe();
    });
    await page.setViewportSize({width: 1536, height: 760});
    await sample(page, 'luna', 100);
    const frames = await page.evaluate(() => {
        cancelAnimationFrame(window.resizeObservation);
        return window.resizeFrames;
    });
    expect(frames.some(frame => frame.viewport === 1536)).toBe(true);
    expect(frames.filter(frame => frame.overflow > 1)).toEqual([]);
    expect(errors).toEqual([]);
});

for (const name of touch) {
    test.describe(name, () => {
        const {viewport, deviceScaleFactor} = devices[name];
        test.use({viewport, deviceScaleFactor, hasTouch: true,
            isMobile: async ({browserName}, use) => use(browserName !== 'firefox')});
        test('MLP-503 touch header', async ({page}) => {
            const errors = await open(page, '/');
            await dimensions(page, viewport.width, viewport.height, true);
            expect(errors).toEqual([]);
        });
    });
}

for (const pathname of commonPages) {
    test('MLP-503 common header ' + pathname, async ({page}) => {
        const errors = await open(page, pathname);
        for (const [width, height] of [[1920, 1080], [1366, 630], [390, 844]]) await dimensions(page, width, height, false);
        expect(errors).toEqual([]);
    });
}

test('MLP-503 theme picker and fullscreen restore the header', async ({page}) => {
    await page.setViewportSize({width: 1920, height: 945});
    const errors = await open(page, '/');
    if (await page.locator('#privacy-panel').isVisible()) await page.locator('[data-privacy-necessary]').click();
    await page.locator('#chat-menu-btn').click();
    await page.locator('[data-theme-choice="celestia"]:visible').click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'celestia');
    const initial = await sample(page, 'celestia', 100);
    check(initial, true);
    const stage = page.locator('.video-stage');
    await stage.getByRole('button', {name: 'На весь экран с эмоциями'}).click();
    await expect.poll(() => stage.evaluate(node => node === document.fullscreenElement)).toBe(true);
    const player = await stage.locator('.video-content').boundingBox();
    near(player.width, player.height * 16 / 9, 'fullscreen video');
    await page.evaluate(() => document.exitFullscreen());
    await expect.poll(() => stage.evaluate(node => node === document.fullscreenElement)).toBe(false);
    const restored = await sample(page, 'celestia', 100);
    near(restored.line, initial.line, 'restored lettering line');
    check(restored, true);
    expect(errors).toEqual([]);
});
