const {test, expect} = require('@playwright/test');
const path = require('node:path');

const archive = process.env.MLP502_ARCHIVE_URL || 'http://127.0.0.1:8488';
const candidate = process.env.MLP502_URL || 'http://127.0.0.1:8487';
for (const origin of [archive, candidate]) {
    if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(origin)) throw Error('Synthetic loopback sites required');
}
const streams = path.resolve(__dirname, '../fixtures/self-hosted-hls');

async function getFixture(request, origin) {
    const loginPage = await request.get(origin + '/login.php');
    const token = (await loginPage.text()).match(/meta name="csrf-token" content="([^"]+)"/)[1];
    const login = await request.post(origin + '/api.php', {form: {
        action: 'login', username: 'synthetic487', password: 'Synthetic487!OnlyLocal', csrf_token: token,
    }});
    expect((await login.json()).success).toBe(true);
    const home = await request.get(origin);
    // Keep the two HTML fixtures on the same profile even when another suite edits the shared account.
    const html = (await home.text()).replace(/window\.privacyChoices = \{[^;]+\};/,
        'window.privacyChoices = {"decided":false,"analytics":false,"external_media":false};')
        .replace(/window\.currentUserFontScale = [^;]+;/, 'window.currentUserFontScale = 100;');
    const csrf = html.match(/meta name="csrf-token" content="([^"]+)"/)[1];
    const api = async (action, params) => (await request.post(origin + '/api.php', {
        form: {action, csrf_token: csrf, ...params},
    })).json();
    const history = await api('get_messages', {limit: 20});
    const messages = history.data.messages;
    expect(messages.some(m => /\[\[poll:\d+\]\]/.test(m.message))).toBe(true);
    expect(messages.some(m => m.message.includes('synthetic487.svg'))).toBe(true);
    // Keep a single initial history page containing the real image and poll.
    const last = messages.at(-1);
    while (messages.length < 19) {
        messages.push({...last, id: messages.at(-1).id + 1, message: 'Сообщение истории.<br>Вторая строка.<br>Третья строка.'});
    }
    return {history, html, serverTime: Number(html.match(/window\.serverTime = (\d+)/)[1]), storageState: await request.storageState()};
}

function observeScroll() {
    localStorage.setItem('mlp.theme', 'luna');
    const sample = window.scrollSample = {};
    const observer = new MutationObserver(() => {
        if (document.querySelector('.player-container[data-await-header] #chat-messages .chat-message')) {
            sample.historyBeforeShow = true;
            observer.disconnect();
        }
    });
    observer.observe(document, {childList: true, subtree: true});
    function frame() {
        const chat = document.getElementById('chat-messages');
        if (!chat?.querySelector('.chat-message')) return requestAnimationFrame(frame);
        const visible = chat.checkVisibility({opacityProperty: true, visibilityProperty: true});
        if (!visible) {
            sample.historyBeforeShow = true;
            return requestAnimationFrame(frame);
        }
        observer.disconnect();
        const gap = () => Math.abs(chat.scrollHeight - chat.clientHeight - chat.scrollTop);
        sample.first = gap();
        sample.range = chat.scrollHeight - chat.clientHeight;
        setTimeout(() => { sample.later = gap(); }, 2000);
    }
    requestAnimationFrame(frame);
}

async function checkHome(browser, origin, fixture, viewport, delay, live) {
    const context = await browser.newContext({viewport, storageState: fixture.storageState, serviceWorkers: 'block'});
    try {
        const page = await context.newPage();
        const errors = [];
        let manifests = 0, delayedFonts = 0;
        page.on('console', message => { if (message.type() === 'error') errors.push(message.text()); });
        page.on('pageerror', error => errors.push(error.message));
        await page.addInitScript(observeScroll);
        await context.route('**/*', async route => {
            const url = new URL(route.request().url());
            if (url.origin !== origin) return route.fulfill({status: 204});
            if (url.pathname === '/') return route.fulfill({contentType: 'text/html;charset=utf-8', body: fixture.html});
            if (url.pathname.endsWith('.woff2') && delay) {
                delayedFonts++;
                await new Promise(resolve => setTimeout(resolve, 1200));
            }
            if (url.pathname === '/chat_stream.php') return route.fulfill({contentType: 'text/event-stream', body: ': idle\n\n'});
            if (url.pathname.startsWith('/live/')) {
                manifests += Number(url.pathname.endsWith('/index.m3u8'));
                if (!live) return route.fulfill({body: 'offline'});
                const file = path.basename(url.pathname);
                return route.fulfill({path: path.join(streams, file), contentType: file.endsWith('.m3u8') ? 'application/vnd.apple.mpegurl' : 'video/mp4'});
            }
            if (url.pathname === '/api.php') {
                const action = url.searchParams.get('action') || new URLSearchParams(route.request().postData()).get('action');
                if (action === 'get_messages') return route.fulfill({json: fixture.history});
                if (action === 'stream_status') {
                    // stream-status.js uses the server timestamp embedded in this HTML response.
                    const now = fixture.serverTime;
                    return route.fulfill({json: {success: true, data: {
                        source: 'self_hosted', state: live ? 'live' : 'offline', revision: now,
                        observed_at: now, expires_at: now + 35, live_since: now - 120,
                    }}});
                }
            }
            return route.continue();
        });
        await page.goto(origin);
        await page.waitForFunction(() => Number.isFinite(window.scrollSample?.later));
        const result = await page.evaluate(() => window.scrollSample);
        expect(result.range).toBeGreaterThan(100);
        expect(await page.evaluate(() => getComputedStyle(document.documentElement).fontSize)).toBe('16px');
        if (delay) expect(delayedFonts).toBeGreaterThan(0);
        const chat = page.locator('#chat-messages');
        expect(await chat.locator('img[src*="synthetic487.svg"]').first().evaluate(i => i.complete && i.naturalWidth > 0)).toBe(true);
        await expect(chat.locator('.poll-question').first()).toBeVisible();
        await expect(page.locator('[data-stream-status-header]')).toHaveAttribute('data-stream-status-state', live ? 'live' : 'offline');
        if (live) {
            await page.waitForFunction(() => {
                const video = document.querySelector('.video-stage video');
                return video.muted && !video.paused && video.currentTime > 0.1 && document.querySelector('.self-hosted-state').hidden;
            });
        } else {
            await expect(page.locator('.self-hosted-state [role=status]')).toContainText('Ожидаем эфир');
            const requests = manifests;
            await page.locator('[data-stream-retry]').click();
            await expect.poll(() => manifests).toBeGreaterThan(requests);
        }
        const panel = page.locator('#privacy-panel'), dialog = page.locator('#privacy-dialog');
        await panel.locator('[data-privacy-open]').click();
        await expect(dialog).toBeVisible();
        await dialog.locator('.privacy-dialog-close button').click();
        await expect(dialog).toBeHidden();
        const input = page.locator('#chat-input');
        await input.fill('Проверка ввода');
        await expect(input).toHaveValue('Проверка ввода');
        if (origin === candidate) {
            // After a reader scrolls up, another layout pass must leave that position alone.
            await chat.hover();
            const distance = () => chat.evaluate(c => c.scrollHeight - c.clientHeight - c.scrollTop);
            // Wheel steps vary by engine and by scrollport height.
            await expect.poll(async () => {
                await page.mouse.wheel(0, -600);
                return distance();
            }).toBeGreaterThan(600);
            result.beforeRefit = await distance();
            await page.evaluate(() => new Promise(resolve => {
                const row = document.querySelector('.player-container');
                const observer = new MutationObserver(() => {
                    observer.disconnect();
                    resolve();
                });
                observer.observe(row, {attributes: true, attributeFilter: ['data-fit-columns']});
                document.fonts.dispatchEvent(new Event('loadingdone'));
            }));
            result.afterRefit = await distance();
            expect(result.afterRefit, 'reader remains in history after refit').toBeGreaterThan(2);
        }
        expect(errors).toEqual([]);
        return result;
    } finally {
        await context.close();
    }
}

for (const [width, height] of [[1920, 945], [1280, 630]]) {
    for (const delay of [1200, 0]) {
        test('MLP-502 homepage scroll and controls ' + width + '×' + height + ' font delay ' + delay, async ({browser, playwright}) => {
            test.setTimeout(150000);
            const viewport = {width, height};
            const results = {};
            for (const origin of [archive, candidate]) {
                const request = await playwright.request.newContext();
                try {
                    const fixture = await getFixture(request, origin);
                    results[origin] = [];
                    for (const live of [false, true]) results[origin].push(await checkHome(browser, origin, fixture, viewport, delay, live));
                } finally {
                    await request.dispose();
                }
            }
            console.log(JSON.stringify({width, delay, results}));
            for (const [i, current] of results[candidate].entries()) {
                if (delay) expect(current.historyBeforeShow, 'history received before columns became visible').toBe(true);
                expect(current.first, 'first visible frame with history').toBeLessThanOrEqual(2);
                expect(current.later, 'two seconds after show').toBeLessThanOrEqual(Math.max(2, results[archive][i].later));
            }
        });
    }
}
