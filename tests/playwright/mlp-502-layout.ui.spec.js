const {test, expect} = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');

const origin = process.env.MLP502_URL || 'http://127.0.0.1:8487';
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(origin)) throw new Error('Synthetic loopback lab required');
const artifacts = process.env.MLP502_ARTIFACTS;
const hls = path.resolve(__dirname, '../fixtures/self-hosted-hls');
const sizes = [
    [1920, 1080], [1920, 950], [1920, 945], [1920, 920], [1920, 830],
    [1536, 760], [1536, 720], [1512, 860], [1470, 830], [1440, 760],
    [1366, 630], [1280, 630], [1280, 650], [1280, 1024], [1024, 768],
    [2560, 1300], [2560, 960], [3440, 1300],
];
const scaled = new Set(['1920x950', '1536x760', '1280x630']);
const captures = new Set([...scaled, '1920x945', '2560x960']);
const dprFor = width => width === 1280 ? 1.5 : width === 1536 ? 1.25 : 1;
const errorsOn = page => {
    const errors = [];
    page.on('console', msg => { if (msg.type() === 'error') errors.push(msg.text()); });
    page.on('pageerror', e => errors.push(e.message));
    return errors;
};

async function openHome(page, state) {
    await page.addInitScript(() => localStorage.setItem('mlp.theme', 'luna'));
    await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.fulfill({status: 204});
        if (url.pathname === '/chat_stream.php') {
            return route.fulfill({contentType: 'text/event-stream', body: ': synthetic idle\n\n'});
        }
        if (url.pathname.startsWith('/live/')) {
            if (state !== 'live') return route.fulfill({body: 'offline'});
            const file = path.join(hls, path.basename(url.pathname));
            return route.fulfill({path: file, contentType: file.endsWith('.m3u8') ? 'application/vnd.apple.mpegurl' : 'video/mp4'});
        }
        if (url.searchParams.get('action') === 'stream_status') {
            const now = Math.floor(Date.now() / 1000);
            return route.fulfill({json: {success: true, data: {
                source: 'self_hosted', state: state === 'live' ? 'live' : 'offline',
                revision: now, observed_at: now, expires_at: now + 35, live_since: now - 100,
            }}});
        }
        return route.fallback();
    });
    await page.goto(origin);
    await page.locator('#load-more-btn').waitFor({state: 'attached'});
    await expect(page.locator('[data-stream-status-header]')).toHaveAttribute('data-stream-status-state', state === 'live' ? 'live' : 'offline');
    const panel = page.locator('#privacy-panel');
    if (state !== 'privacy' && await panel.isVisible()) await page.locator('[data-privacy-necessary]').click();
    if (state === 'privacy') await expect(panel).toBeVisible();
    else await expect(panel).toBeHidden();
    await page.waitForFunction(() => [...document.querySelectorAll('.site-logo img, #chat-messages img')].every(img => img.complete));
    if (state === 'live') {
        const video = page.locator('.video-stage video');
        await expect.poll(() => video.evaluate(v => v.currentTime), {timeout: 15000}).toBeGreaterThan(0.1);
        await video.evaluate(v => v.pause());
        await expect(page.locator('.self-hosted-state')).toBeHidden();
        await expect(video).toBeVisible();
    } else {
        await expect(page.locator('.self-hosted-offline [data-stream-retry]')).toBeVisible();
    }
}

async function measure(page, width, height, scale) {
    await page.setViewportSize({width, height});
    await page.evaluate(async percent => {
        window.applyFontScale(percent);
        document.querySelector('.site-nav').getBoundingClientRect();
        await document.fonts.ready;
        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    }, scale);
    return page.evaluate(() => {
        const row = document.querySelector('.player-container');
        const column = row.querySelector('.video-container');
        const chat = row.querySelector('.chat-container');
        const header = column.querySelector('.header');
        const box = el => {
            const {x, y, width, height} = el.getBoundingClientRect();
            return [x, y, width, height];
        };
        const bounds = () => ({
            column: box(column), header: box(header), slot: box(column.querySelector('.video-stage-slot')),
            stage: box(column.querySelector('.video-stage')), chat: box(chat),
            player: box(column.querySelector('.video-content')), overlay: box(column.querySelector('.stream-emotions')),
            logo: box(header.querySelector('.site-logo')), nav: box(header.querySelector('.site-nav')),
            headerPaddingRight: parseFloat(getComputedStyle(header).paddingRight),
        });
        const current = bounds();
        const panel = document.querySelector('#privacy-panel');
        current.privacy = box(panel);
        current.input = box(chat.querySelector('.chat-input-area'));
        current.privacyInChat = chat.contains(panel);
        current.overflow = document.documentElement.scrollWidth - innerWidth;
        // Measure the unsolved 3:1 split with the default cap, live fonts and menu.
        // Keep probes synchronous so ResizeObserver cannot change the reference mid-read.
        const original = [row, column, chat].map(el => el.style.cssText);
        try {
            row.style.setProperty('display', 'flex', 'important');
            row.style.setProperty('justify-content', 'flex-start', 'important');
            column.style.setProperty('flex', '3 1 0%', 'important');
            chat.style.setProperty('flex', '1 1 0%', 'important');
            chat.style.setProperty('max-width', Math.max(450, document.documentElement.clientWidth * 0.22) + 'px', 'important');
            const before = bounds();
            // Prove a residual gutter is required: a further 2 px reduction must
            // either wrap the header, overflow the nav, or shrink the old video.
            const probeWidth = current.column[2] - 2;
            column.style.setProperty('flex', '0 0 ' + probeWidth + 'px', 'important');
            const narrower = bounds();
            return {current, before, narrower};
        } finally {
            [row, column, chat].forEach((el, i) => { el.style.cssText = original[i]; });
        }
    });
}

function checkGeometry({current: c, before: b, narrower: n}, width, height, state) {
    const right = box => box[0] + box[2];
    const bottom = box => box[1] + box[3];
    const near = (actual, expected, field) => expect(Math.abs(actual - expected), field).toBeLessThanOrEqual(1);
    near(c.stage[2], c.stage[3] * 16 / 9, 'aspect ratio');
    c.stage.forEach((v, i) => {
        near(v, c.player[i], 'video bounds');
        near(v, c.overlay[i], 'emotion overlay bounds');
    });
    expect(c.stage[1]).toBeGreaterThanOrEqual(Math.max(bottom(c.header), bottom(c.logo), bottom(c.nav)) - 1);
    near(bottom(c.stage), bottom(c.column), 'column bottom');
    near(bottom(c.column), height - 12, 'viewport bottom');
    expect(c.stage[2]).toBeGreaterThanOrEqual(b.stage[2] - 1);
    expect(c.header[3]).toBeLessThanOrEqual(b.header[3] + 1);
    expect(c.chat[2]).toBeGreaterThanOrEqual(b.chat[2] - 1);
    const fittedCap = Math.max(640, width * 0.22);
    expect(c.chat[2]).toBeLessThanOrEqual(fittedCap + 1);
    near(c.chat[0] - right(c.column), 12, 'column gap');
    near(c.chat[2], Math.min(fittedCap, width - 36 - c.column[2]), 'remaining chat width');
    near(c.column[0], width - right(c.chat), 'outer margins');
    const left = c.stage[0] - c.column[0];
    const rightMargin = right(c.column) - right(c.stage);
    near(left, rightMargin, 'stage centered');
    expect(left).toBeGreaterThanOrEqual(-1);
    expect(left).toBeLessThanOrEqual(b.stage[0] - b.column[0] + 1);
    if (left > 1) {
        const navOutside = right(n.nav) > right(n.column) - n.headerPaddingRight + 1;
        expect(n.header[3] > b.header[3] + 1 || n.stage[2] < b.stage[2] - 1 || navOutside,
            'remaining side margins must be necessary for the original header or player').toBe(true);
    }
    if (Math.abs(b.column[2] - b.stage[2]) < 1) {
        near(c.column[2], b.column[2], 'width-limited column');
        near(c.header[3], b.header[3], 'height of flexible header');
        near(c.chat[2], b.chat[2], 'ordinary chat width');
    }
    expect(c.overflow).toBeLessThanOrEqual(1);
    if (state === 'privacy') {
        expect(c.privacyInChat).toBe(true);
        expect(c.privacy[1]).toBeGreaterThanOrEqual(c.chat[1]);
        expect(bottom(c.privacy)).toBeLessThanOrEqual(c.input[1] + 1);
    }
}

test.use({serviceWorkers: 'block'});
for (const state of ['offline', 'privacy', 'live']) {
    test('MLP-502 desktop geometry: ' + state, async ({browser, browserName}) => {
        test.setTimeout(150000);
        const rows = [];
        const archive = process.env.MLP502_BASELINE;
        const baseline = archive ? JSON.parse(fs.readFileSync(path.join(archive, browserName + '.json'), 'utf8')) : [];
        for (const dpr of [1, 1.25, 1.5]) {
            const context = await browser.newContext({serviceWorkers: 'block', deviceScaleFactor: dpr});
            try {
                const page = await context.newPage();
                const errors = errorsOn(page);
                await openHome(page, state);
                for (const [w, h] of sizes.filter(([w]) => dprFor(w) === dpr)) {
                    const size = w + 'x' + h;
                    for (const scale of scaled.has(size) ? [100, 125, 150] : [100]) {
                        await test.step(size + ' ' + scale + '%', async () => {
                            const result = await measure(page, w, h, scale);
                            checkGeometry(result, w, h, state);
                            if (archive) {
                                const old = baseline.find(row => row.w === w && row.h === h && row.scale === scale && row.state === 'offline');
                                expect(old, 'archived baseline for ' + size + ' ' + scale + '%').toBeDefined();
                                const current = result.current;
                                expect(current.stage[2]).toBeGreaterThanOrEqual(old.stage[2] - 1);
                                expect(current.header[3]).toBeLessThanOrEqual(old.header[3] + 1);
                                expect(current.chat[2]).toBeGreaterThanOrEqual(old.chat[2] - 1);
                                expect(current.stage[0] - current.column[0]).toBeLessThanOrEqual(old.stage[0] - old.column[0] + 1);
                            }
                            if (w === 1920 && [945, 950, 920].includes(h) && scale === 100) {
                                expect(Math.abs(result.current.column[2] - result.current.stage[2])).toBeLessThanOrEqual(1);
                            }
                            rows.push({w, h, dpr, scale, state, ...result.current});
                            if (artifacts && state !== 'privacy' && browserName !== 'webkit' && scale === 100 && captures.has(size)) {
                                fs.mkdirSync(artifacts, {recursive: true});
                                await page.screenshot({path: path.join(artifacts, browserName + '-' + size + '-100-' + state + '.png'), scale: 'css', animations: 'disabled'});
                            }
                        });
                    }
                }
                if (state === 'live') {
                    await page.evaluate(() => window.dispatchEvent(new CustomEvent('mlp:stream-reaction', {
                        detail: {reaction: 'fire', event_id: 'sr-502', expires_at: Date.now() + 7000},
                    })));
                    await expect(page.locator('.video-stage .stream-emotions .stream-emotion')).toHaveText('🔥');
                }
                expect(errors).toEqual([]);
            } finally {
                await context.close();
            }
        }
        if (artifacts) {
            fs.mkdirSync(artifacts, {recursive: true});
            fs.writeFileSync(path.join(artifacts, browserName + '-' + state + '.json'), JSON.stringify(rows));
        }
    });
}

test('MLP-502 resize without navigation', async ({page}) => {
    const errors = errorsOn(page);
    await openHome(page, 'offline');
    const start = await page.evaluate(() => performance.timeOrigin);
    for (const [w, h] of [[1920, 1080], [1280, 630], [2560, 960], [1920, 920]]) {
        checkGeometry(await measure(page, w, h, 100), w, h, 'offline');
        expect(await page.evaluate(() => performance.timeOrigin)).toBe(start);
    }
    expect(errors).toEqual([]);
});

test('MLP-502 messages, artwork, pin and input fit a 640px chat', async ({page}) => {
    const errors = errorsOn(page);
    await page.setViewportSize({width: 2560, height: 960});
    const loginPage = await page.request.get(origin + '/login.php');
    const csrf = (await loginPage.text()).match(/meta name="csrf-token" content="([^"]+)"/)[1];
    const login = await page.request.post(origin + '/api.php', {form: {
        action: 'login', username: 'synthetic487', password: 'Synthetic487!OnlyLocal', csrf_token: csrf,
    }});
    expect((await login.json()).success).toBe(true);
    await page.route('**/api.php', async route => {
        const action = new URLSearchParams(route.request().postData()).get('action');
        if (action === 'get_pinned') {
            return route.fulfill({json: {success: true, data: {pinned: {id: 1, username: 'Synthetic', message: 'Тестовое закреплённое сообщение'}}}});
        }
        if (action === 'get_messages') {
            const response = await route.fetch();
            const json = await response.json();
            const messages = json.data.messages;
            const sample = messages.find(m => m.message.includes('synthetic487.svg'));
            expect(sample, 'seed font_scale_fixture.php').toBeTruthy();
            messages.push({...sample, id: 9999, username: 'Лира', message: '<img class="chat-img" src="/upload/lyra/test502.svg" alt="Тестовый рисунок">'});
            return route.fulfill({json});
        }
        return route.fallback();
    });
    await page.route('**/upload/lyra/test502.svg', route => route.fulfill({
        contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="320" height="160"><rect width="320" height="160" fill="purple"/></svg>',
    }));
    await openHome(page, 'offline');
    const chat = page.locator('#chat');
    const image = chat.locator('img[src="/upload/lyra/test502.svg"]');
    await expect(image).toBeVisible();
    await expect(chat.locator('#chat-pinned-banner')).toBeVisible();
    await expect(chat.locator('#chat-input')).toBeVisible();
    for (const scale of [100, 125, 150]) {
        await measure(page, 2560, 960, scale);
        const bad = await chat.evaluate(node => {
            const r = node.getBoundingClientRect();
            const problems = [];
            if (Math.abs(r.width - 640) > 1) problems.push('chat width: ' + r.width);
            for (const el of node.querySelectorAll('.chat-message, .chat-text, .pinned-inner, .pinned-body, .chat-input-area, .chat-toolbar button, #chat-form button, #chat-input, .chat-img')) {
                const b = el.getBoundingClientRect();
                if (b.width && (b.left < r.left - 1 || b.right > r.right + 1 || el.scrollWidth > el.clientWidth + 1)) {
                    problems.push({element: el.className || el.id, width: el.clientWidth, scrollWidth: el.scrollWidth});
                }
                if (el.matches('img') && (!el.naturalWidth || b.width > el.naturalWidth + 2 ||
                    Math.abs((b.width - 2) / (b.height - 2) - el.naturalWidth / el.naturalHeight) > 0.05)) {
                    problems.push('distorted image');
                }
            }
            return problems;
        });
        expect(bad, 'chat contents at ' + scale + '%').toEqual([]);
    }
    expect(errors).toEqual([]);
});
