const {test: base, expect, devices} = require('@playwright/test');
const path = require('node:path');
const fs = require('node:fs');

// Fullscreen in headless Gecko uses its virtual monitor, independently of setViewportSize.
// Launch Gecko at the requested resolution so the scene uses the real native top layer.
const test = base.extend({
    monitor: [{width: 1366, height: 768}, {option: true}],
    page: async ({page, playwright, browserName, monitor, hasTouch}, use) => {
        if (browserName !== 'firefox') return use(page);
        const firefox = await playwright.firefox.launch({
            firefoxUserPrefs: {'network.proxy.type': 0},
            env: {...process.env, MOZ_HEADLESS_WIDTH: String(monitor.width), MOZ_HEADLESS_HEIGHT: String(monitor.height)},
        });
        try {
            await use(await firefox.newPage({viewport: monitor, screen: monitor, hasTouch, serviceWorkers: 'block'}));
        } finally {
            await firefox.close();
        }
    },
});

const origin = process.env.MLP515_URL;
if (origin && !/^http:\/\/127\.0\.0\.1:\d+$/.test(origin)) throw Error('Synthetic loopback site required');
test.skip(!origin, 'Для MLP-515 задай MLP515_URL синтетического локального стенда.');
const media = path.resolve(__dirname, '../fixtures/self-hosted-hls');
const site = path.resolve(__dirname, '../..');
const rendered = new Map();
const sizes = [[1920, 1080], [1366, 768]];
const scenes = ['Кто узнал эту мелодию?', 'Это тема вечернего эфира.', 'Люблю эту сцену.', 'Смотрю с большого экрана.'];
const names = ['Медный Лист', 'Тихий Компас', 'Бумажный Луч', 'Шёлковый Ветер'];
const message = (id, html, user = 9876) => ({type: 'message', id, user_id: user, username: names[id % 4],
    message: html, created_at: new Date(Date.UTC(2026, 11, 10, 17, id % 60)).toISOString()});
const history = Array.from({length: 45}, (_, i) => message(i + 1, scenes[i % 4]));
history.push(message(46, '[[poll:515]]'));
const options = [{id: 1, text: 'Дневной эфир'}, {id: 2, text: 'Вечерний эфир'}];
const controls = page => page.locator('.video-stage .stream-fullscreen');
const drawer = page => page.locator('.tv-drawer');
const quick = page => page.locator('.tv-quick #chat-input');
const badge = page => page.locator('.tv-badge');
const rows = page => page.locator('.tv-ticker .tv-message');
const feed = page => page.locator('#chat-messages');

test.use({serviceWorkers: 'block', launchOptions: {firefoxUserPrefs: {'network.proxy.type': 0}}});
test.setTimeout(70000);

async function prepare(page, width, height, signedIn = true, offline = false) {
    await page.setViewportSize({width, height});
    if (signedIn && !rendered.has(signedIn)) {
        const login = await page.request.get(origin + '/login.php');
        const csrf = (await login.text()).match(/name="csrf-token" content="([^"]+)"/)[1];
        const response = await page.request.post(origin + '/api.php', {form: {action: 'login',
            username: 'synthetic487', password: 'Synthetic487!OnlyLocal', csrf_token: csrf}});
        expect((await response.json()).success).toBe(true);
    }
    if (!rendered.has(signedIn)) {
        const home = await page.request.get(origin);
        expect(home.ok()).toBe(true);
        const html = (await home.text())
            .replace(/(window\.chatConfig\s*=\s*\{[^}]*?driver:\s*)"[\w]+"/, '$1"centrifugo"')
            .replace(/notification_after_id:\s*\d+/, 'notification_after_id: ' + history.at(-1).id);
        rendered.set(signedIn, {html, cookies: await page.context().cookies()});
    }
    const fixture = rendered.get(signedIn);
    await page.context().addCookies(fixture.cookies);
    // The production chat owns its client and installs its normal subscription handler.
    // This synthetic transport counts connects/subscriptions and can deliver deterministic events.
    await page.addInitScript(() => {
        localStorage.setItem('mlp.theme', 'luna');
        window.tvTransport = {connects: 0, channels: []};
        class Transport {
            connect() { window.tvTransport.connects++; }
            disconnect() {}
            on() {}
            newSubscription(channel) {
                return {
                    subscribe() { window.tvTransport.channels.push(channel); },
                    on(event, callback) {
                        if (event === 'publication') window.publishTV = data => callback({data});
                    },
                };
            }
        }
        window.Centrifuge = Transport;
    });
    const requests = {sent: [], votes: []};
    await page.routeWebSocket('**/*', socket => socket.close());
    await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.fulfill({status: 204});
        if (url.pathname === '/') {
            return route.fulfill({contentType: 'text/html; charset=utf-8', body: fixture.html});
        }
        // Consume the checked-out static assets, including the candidate JS/CSS, while
        // the PHP server is also running the regression suite. Generated fixtures use HTTP.
        if (url.pathname === '/assets/js/centrifuge-5.0.1.js') return route.fulfill({contentType: 'text/javascript', body: ''});
        if (/^\/(assets|src\/Components)\/[a-zA-Z0-9_./-]+\.(?:js|css|woff2?|svg|png|webp|jpg|gif)$/.test(url.pathname)) {
            const file = path.join(site, url.pathname);
            if (fs.existsSync(file)) return route.fulfill({path: file});
        }
        if (url.pathname.startsWith('/live/')) {
            if (offline) return route.fulfill({status: 404});
            const file = path.basename(url.pathname);
            if (!/^(?:(?:index|video_stream|audio_stream)\.m3u8|(?:video|audio)(?:_init\.mp4|\d+\.m4s))$/.test(file)) {
                return route.fulfill({status: 404});
            }
            return route.fulfill({path: path.join(media, file),
                contentType: file.endsWith('.m3u8') ? 'application/vnd.apple.mpegurl' : 'video/mp4'});
        }
        if (url.pathname === '/api.php') {
            const form = new URLSearchParams(route.request().postData() || url.search);
            const success = data => route.fulfill({json: {success: true, data}});
            switch (form.get('action')) {
            case 'get_messages': return success({messages: form.has('before_id') ? [] : history});
            case 'get_pinned': return success({pinned: null});
            case 'get_poll': return success({poll: {id: 515, question: 'Когда удобнее смотреть?', options, status: 'open'},
                results: {total_voters: 0, options}, my_votes: []});
            case 'vote_poll':
                requests.votes.push([form.get('poll_id'), form.get('option_ids[]')]);
                return success({results: {total_voters: 1, options}, my_votes: [2]});
            case 'send_message':
                requests.sent.push(form.get('message'));
                return success({});
            case 'stream_status': {
                const now = Math.floor(Date.now() / 1000);
                return success({source: 'self_hosted', state: offline ? 'offline' : 'live', revision: now, observed_at: now,
                    expires_at: now + 35, live_since: now - 120});
            }
            }
        }
        return route.continue();
    });
    await page.goto(origin, {waitUntil: 'domcontentloaded'});
    const consent = page.locator('[data-privacy-necessary]').first();
    if (await consent.isVisible()) await consent.click();
    await expect(feed(page).locator('.poll-question')).toHaveText('Когда удобнее смотреть?', {timeout: 12000});
    await expect(page.locator('.video-stage')).toBeVisible({timeout: 12000});
    await page.evaluate(() => document.fonts.ready);
    await page.evaluate(() => {
        window.originalFeed = document.querySelector('#chat-messages');
        window.originalInput = document.querySelector('#chat-input');
        document.querySelector('video').loop = true;
    });
    return requests;
}

async function enter(page) {
    const button = controls(page);
    await page.locator('.self-hosted-media').hover();
    // Панель выезжает поверх видео. Активируем кнопку с клавиатуры, чтобы
    // смещение между pointerdown и pointerup не меняло цель в WebKit.
    await button.press('Space');
    await expect.poll(() => page.evaluate(() => !!document.fullscreenElement?.classList.contains('video-stage'))).toBe(true);
    await expect(page.locator('.tv-toggle')).toBeVisible();
    const size = page.viewportSize();
    // Gecko uses the physical headless display for Fullscreen API; match the display
    // to the requested viewport using MOZ_HEADLESS_WIDTH and MOZ_HEADLESS_HEIGHT.
    await expect.poll(() => page.locator('.video-stage').evaluate(e => [e.clientWidth, e.clientHeight]))
        .toEqual([size.width, size.height]);
}

async function publish(page, data) {
    await page.evaluate(m => window.publishTV(m), data);
}

async function keyC(page) {
    await page.evaluate(() => document.activeElement.dispatchEvent(
        new KeyboardEvent('keydown', {key: 'с', code: 'KeyC', bubbles: true, cancelable: true})));
}

async function screenshot(page, info, filename) {
    if (process.env.MLP515_SCREENSHOTS && info.project.name.includes('chromium') && page.viewportSize().width === 1920) {
        await page.screenshot({path: path.join(process.env.MLP515_SCREENSHOTS, filename)});
    }
}

async function drag(page, handle, dx, dy) {
    const box = await handle.boundingBox();
    const x = box.x + box.width / 2, y = box.y + box.height / 2;
    await page.mouse.move(x, y);
    await page.mouse.down();
    const size = page.viewportSize();
    await page.mouse.move(Math.max(0, Math.min(x + dx, size.width - 1)),
        Math.max(0, Math.min(y + dy, size.height - 1)), {steps: 5});
    await page.mouse.up();
}

for (const [width, height] of sizes) test.describe(width + '×' + height, () => {
    test.use({monitor: {width, height}});
    test('MLP-515 ticker, quick composer and shared state ' + width, async ({page}, info) => {
        const requests = await prepare(page, width, height);
        const chatWidth = await page.locator('.chat-container').evaluate(e => e.offsetWidth);
        await enter(page);
        await expect(drawer(page)).toBeHidden();
        await expect(rows(page)).toHaveCount(0);
        for (let id = 47; id <= 50; id++) await publish(page, message(id, scenes[id % 4]));
        await expect(rows(page)).toHaveCount(3);
        await expect(badge(page)).toHaveText('4');
        await publish(page, {type: 'delete', id: 49});
        await expect(rows(page)).toHaveCount(2);
        await publish(page, message(51, '<img class="chat-img" src="/assets/img/default-avatar.png">'));
        await expect.poll(() => rows(page).last().locator('img').evaluate(i => i.naturalWidth)).toBeGreaterThan(0);
        await publish(page, message(52, '<img class="chat-sticker" src="/assets/img/default-avatar.png" alt=":звезда:">'));
        await expect(rows(page).last().locator('img')).toHaveAttribute('alt', ':звезда:');
        await page.mouse.move(140, 150);
        await expect(quick(page)).toBeVisible();
        const corner = await page.locator('.tv-corner').boundingBox();
        expect(corner.x).toBeLessThan(60);
        await expect.poll(() => page.locator('video').evaluate(v => v.currentTime)).toBeGreaterThan(.1);
        await screenshot(page, info, '01-ticker-input.png');
        await expect(quick(page)).toBeHidden({timeout: 6000});
        await expect(rows(page)).toHaveCount(0, {timeout: 7500});
        await page.evaluate(() => document.activeElement.blur());
        await page.keyboard.press('Enter');
        await expect(quick(page)).toBeFocused();
        await page.keyboard.type('c');
        await expect(quick(page)).toHaveValue('c');
        await expect(drawer(page)).toBeHidden();
        await quick(page).fill('Смотрю с большого экрана');
        await quick(page).press('Enter');
        await expect.poll(() => requests.sent).toEqual(['Смотрю с большого экрана']);
        const user = await page.evaluate(() => window.currentUserId);
        await publish(page, message(53, requests.sent[0], user));
        await expect(rows(page).last()).toContainText(requests.sent[0]);
        await expect(quick(page)).toHaveValue('');
        await expect(quick(page)).toBeFocused();
        await quick(page).fill('Общий черновик');
        // Pointer movement over the video wakes the player's auto-hiding toolbar.
        await page.locator('.self-hosted-media').hover({position: {x: 30, y: 30}});
        const toolbar = page.locator('.self-hosted-controls');
        await expect.poll(() => toolbar.evaluate(e => new DOMMatrixReadOnly(getComputedStyle(e).transform).m42)).toBe(0);
        const hits = () => page.locator('.tv-toggle').evaluate(e => {
            const b = e.getBoundingClientRect();
            return e.contains(document.elementFromPoint(b.left + b.width / 2, b.top + b.height / 2));
        });
        await expect.poll(hits).toBe(true);
        await page.locator('.tv-toggle').click({timeout: 5000});
        await expect(drawer(page)).toBeVisible();
        await expect(drawer(page).locator('#chat-input')).toHaveValue('Общий черновик');
        await expect(rows(page)).toHaveCount(0);
        await expect(badge(page)).toBeHidden();
        expect(await drawer(page).locator('#chat-messages').evaluate(e => e === window.originalFeed)).toBe(true);
        const option = drawer(page).locator('.poll-option[data-option-id="2"]');
        await option.click();
        await expect(option).toHaveClass(/poll-option-mine/);
        expect(requests.votes).toEqual([['515', '2']]);
        await page.locator('.tv-close').click();
        await expect(quick(page)).toHaveValue('Общий черновик');
        await controls(page).press('Space');
        await expect(page.locator('.tv-toggle')).toBeHidden();
        expect(await feed(page).evaluate(e => e === window.originalFeed)).toBe(true);
        expect(await page.locator('#chat-input').evaluate(e => e === window.originalInput)).toBe(true);
        await expect(page.locator('#chat-input')).toHaveValue('Общий черновик');
        expect(await page.locator('.chat-container').evaluate(e => e.offsetWidth)).toBe(chatWidth);
        expect(await page.evaluate(() => window.tvTransport)).toEqual({connects: 1, channels: ['public:chat']});
    });

    test('MLP-515 window geometry, preferences and scrolling ' + width, async ({page}, info) => {
        await prepare(page, width, height);
        const font = () => feed(page).locator('.chat-text').first().evaluate(e => parseFloat(getComputedStyle(e).fontSize));
        await page.evaluate(() => window.applyFontScale(125));
        const pageFont = await font();
        const scrollbar = page.getByRole('separator', {name: 'Ширина чата'});
        await scrollbar.focus();
        await page.keyboard.press('ArrowLeft');
        const selectedWidth = await page.locator('.chat-container').evaluate(e => e.offsetWidth);
        await page.evaluate(() => document.fonts.ready);
        const savedTop = await feed(page).evaluate(e => { e.scrollTop = 240; return e.scrollTop; });
        await enter(page);
        await keyC(page);
        await expect(drawer(page)).toBeVisible();
        await publish(page, message(47, 'Сообщение во время чтения истории'));
        await controls(page).press('Space');
        await expect(page.locator('.tv-toggle')).toBeHidden();
        await expect.poll(async () => Math.abs((await feed(page).evaluate(e => e.scrollTop)) - savedTop)).toBeLessThanOrEqual(2);
        await enter(page);
        await keyC(page);
        const panel = drawer(page);
        await expect(panel).toBeVisible();
        expect(await font()).toBeCloseTo(pageFont, 1);
        const initial = await panel.boundingBox();
        const stage = await page.locator('.video-stage').boundingBox();
        expect(initial.width).toBeCloseTo(Math.min(560, Math.max(320, stage.width * .28)), -1);
        expect(initial.x).toBeGreaterThan(stage.width / 2);
        const header = panel.locator('.tv-header');
        const openSettings = panel.getByRole('button', {name: /настройк/i});
        const right = panel.locator('[name=side][value=right]');
        await screenshot(page, info, '02-window.png');
        await drag(page, panel.locator('[data-edge=s]'), 0, -220);
        await drag(page, panel.locator('[data-edge=w]'), 45, 0);
        await drag(page, header, -420, 90);
        const moved = await panel.boundingBox();
        expect(moved.x).toBeLessThan(initial.x - 200);
        expect(moved.height).toBeLessThan(initial.height - 180);
        await screenshot(page, info, '03-moved.png');
        await openSettings.click();
        const largeText = panel.getByLabel('Крупный текст');
        await expect(largeText).not.toBeChecked();
        await largeText.check();
        await expect.poll(font).toBeCloseTo(pageFont * 1.25, 1);
        await expect(panel.locator('[name=ticker]')).toBeChecked();
        await expect(panel.locator('[name=quick]')).toBeChecked();
        await right.check();
        await screenshot(page, info, '04-settings.png');
        await panel.locator('[name=quick]').uncheck();
        await panel.locator('[name=ticker]').uncheck();
        await page.locator('.tv-close').click();
        await publish(page, message(50, 'Новое сообщение'));
        await expect(rows(page)).toHaveCount(0);
        await expect(badge(page)).toHaveText('1');
        await page.mouse.move(150, 100);
        await expect(quick(page)).toBeHidden();
        // Escape is intercepted by the window manager in headed browsers. Some headless
        // engines keep the stage fullscreen for key events injected by Playwright.
        await page.keyboard.press('Escape');
        await page.evaluate(() => document.fullscreenElement && document.exitFullscreen());
        await expect(page.locator('.tv-toggle')).toBeHidden();
        expect(await page.locator('.chat-container').evaluate(e => e.offsetWidth)).toBe(selectedWidth);
        await page.reload({waitUntil: 'domcontentloaded'});
        await page.evaluate(() => window.applyFontScale(125));
        await enter(page);
        await keyC(page);
        await expect(panel).toBeVisible();
        const restored = await panel.boundingBox();
        for (const k of ['x', 'y', 'width', 'height']) expect(restored[k]).toBeCloseTo(moved[k], 0);
        await openSettings.click();
        await expect(right).toBeChecked();
        await expect(largeText).toBeChecked();
        await expect.poll(font).toBeCloseTo(pageFont * 1.25, 1);
        await expect(panel.locator('[name=ticker]')).not.toBeChecked();
        await expect(panel.locator('[name=quick]')).not.toBeChecked();
        await panel.locator('[name=ticker]').check();
        await panel.locator('[name=quick]').check();
        await openSettings.click();
        await drag(page, header, -width, -height);
        const bounded = await panel.boundingBox();
        expect(bounded.x).toBeGreaterThanOrEqual(0);
        expect(bounded.y).toBeGreaterThanOrEqual(0);
        await drag(page, panel.locator('[data-edge=se]'), -bounded.width, -bounded.height);
        const minimum = await panel.boundingBox();
        expect(minimum.width).toBeCloseTo(320, 0);
        expect(minimum.height).toBeCloseTo(280, 0);
        await drag(page, panel.locator('[data-edge=se]'), width, height);
        const maximum = await panel.boundingBox();
        expect(maximum.x + maximum.width).toBeLessThanOrEqual(stage.width - 15);
        expect(maximum.y + maximum.height).toBeLessThanOrEqual(stage.height - 15);
        await header.dblclick();
        const reset = await panel.boundingBox();
        for (const k of ['x', 'y', 'width', 'height']) expect(reset[k]).toBeCloseTo(initial[k], 0);
        await page.locator('.tv-close').click();
        await publish(page, message(55, 'Справа видно продолжение разговора.'));
        await page.mouse.move(120, 100);
        expect((await page.locator('.tv-corner').boundingBox()).x).toBeGreaterThan(stage.width / 2);
        await expect(rows(page).last()).toContainText('Справа');
        await page.evaluate(() => {document.documentElement.dataset.theme = 'celestia';});
        await screenshot(page, info, '05-day.png');
    });

    test('MLP-515 guest ' + width, async ({page}) => {
        await prepare(page, width, height, false);
        const prompt = page.locator('#chat .chat-login-prompt');
        const promptSize = () => prompt.evaluate(el => parseFloat(getComputedStyle(el).fontSize));
        const pageSize = await promptSize();
        await enter(page);
        await publish(page, message(50, 'Сообщение видно гостю'));
        await expect(rows(page)).toContainText('видно гостю');
        await page.mouse.move(200, 150);
        await page.evaluate(() => document.activeElement.blur());
        await page.keyboard.press('Enter');
        await expect(quick(page)).toHaveCount(0);
        await keyC(page);
        await expect(drawer(page)).toContainText(/вой(ти|ди)/i);
        await expect(drawer(page).locator('textarea:visible')).toHaveCount(0);
        await expect.poll(promptSize).toBeCloseTo(pageSize, 1);
        const gear = drawer(page).getByRole('button', {name: 'Настройки чата'});
        await gear.click();
        await drawer(page).getByLabel('Крупный текст').check();
        await expect.poll(promptSize).toBeCloseTo(pageSize * 1.25, 1);
        await gear.click();
        await drawer(page).locator('#login-link').click();
        await expect.poll(() => page.evaluate(() => document.fullscreenElement)).toBeNull();
        await expect(page.locator('#login-modal')).toBeVisible();
    });
});

test('MLP-515 near-bottom reader, follow latest and delegated chat actions', async ({page}) => {
    await prepare(page, 1366, 768);
    const messages = feed(page);
    const gap = () => messages.evaluate(e => e.scrollHeight - e.scrollTop - e.clientHeight);
    await page.evaluate(() => document.fonts.ready);
    const before = await messages.evaluate(async e => {
        e.scrollTop = e.scrollHeight - e.clientHeight - 40;
        await new Promise(requestAnimationFrame);
        return e.scrollTop;
    });
    expect(await gap()).toBeCloseTo(40, 0);
    await enter(page);
    await keyC(page);
    await expect(drawer(page)).toBeVisible();
    await controls(page).press('Space');
    await expect(page.locator('.tv-toggle')).toBeHidden();
    await expect.poll(async () => Math.abs((await messages.evaluate(e => e.scrollTop)) - before)).toBeLessThanOrEqual(2);
    expect(Math.abs((await gap()) - 40)).toBeLessThanOrEqual(2);

    await messages.evaluate(e => { e.scrollTop = e.scrollHeight; });
    await enter(page);
    await keyC(page);
    const row = messages.locator('[data-id="48"]');
    await publish(page, message(48, 'Новый кадр в эфире.'));
    await expect(row).toBeVisible();
    await expect.poll(gap).toBeLessThanOrEqual(2);
    await row.locator('.chat-avatar').click();
    const lightbox = page.locator('.video-stage #global-lightbox');
    await expect(lightbox).toBeVisible();
    await keyC(page);
    await expect(drawer(page)).toBeVisible();
    await lightbox.locator('#lightbox-close').click();
    await expect(page.locator('#global-lightbox')).toBeHidden();
    await expect.poll(() => page.evaluate(() => document.body.style.overflow)).toBe('');
    // WebKit selects the word under a right click on text. Use the row's
    // avatar to exercise the whole-message attachment instead of a selected quote.
    await row.locator('.chat-avatar').click({button: 'right'});
    const menu = page.locator('.video-stage #chat-context-menu');
    await expect(menu).toBeVisible();
    await menu.locator('[data-action=quote]').click();
    await expect(drawer(page).locator('.quote-preview-item')).toContainText('Новый кадр');
    const add = row.locator('.add-reaction-btn');
    await add.focus();
    await add.press('Enter');
    await expect(row.locator('.reaction-picker')).toBeVisible();
    await controls(page).press('Space');
    await expect(page.locator('.tv-toggle')).toBeHidden();
    await expect(page.locator('.chat-container .quote-preview-item')).toContainText('Новый кадр');
    await publish(page, message(49, 'Следующая реплика.'));
    await expect.poll(gap).toBeLessThanOrEqual(2);
    expect(await page.evaluate(() => window.tvTransport)).toEqual({connects: 1, channels: ['public:chat']});
});

test('MLP-515 no Fullscreen API', async ({page}) => {
    await page.addInitScript(() => Object.defineProperty(Element.prototype, 'requestFullscreen', {value: undefined}));
    await prepare(page, 1366, 768, false);
    await expect(controls(page)).toBeHidden();
    await expect(page.locator('.tv-toggle')).toBeHidden();
    await expect(feed(page)).toBeVisible();
});

test.describe('1920×1080 HLS', () => {
    test.use({monitor: {width: 1920, height: 1080}});
    test('MLP-515 moving HLS frame measurements', async ({page, browserName}) => {
        await prepare(page, 1920, 1080);
        await enter(page);
        await keyC(page);
        await expect(drawer(page)).toBeVisible();
        const video = page.locator('.video-stage video');
        await expect.poll(() => video.evaluate(v => v.currentTime), {timeout: 12000}).toBeGreaterThan(.1);
        await expect(page.locator('.video-stage')).toHaveCSS('background-image', 'none');
        await expect(page.locator('.video-stage')).toHaveCSS('background-color', 'rgb(0, 0, 0)');
        const samples = [];
        for (const effect of ['none', 'blur(8px)', 'blur(8px)', 'none']) {
            samples.push(await page.evaluate(async filter => {
                const panel = document.querySelector('.tv-drawer');
                const stream = document.querySelector('.video-stage video');
                panel.style.backdropFilter = filter;
                panel.style.webkitBackdropFilter = filter;
                const frameTimes = [];
                const decoded = () => stream.getVideoPlaybackQuality().totalVideoFrames;
                await new Promise(requestAnimationFrame);
                const firstFrame = decoded();
                const began = performance.now();
                let presented = 0, callback;
                if (stream.requestVideoFrameCallback) {
                    const count = () => { presented++; callback = stream.requestVideoFrameCallback(count); };
                    callback = stream.requestVideoFrameCallback(count);
                }
                let prev = performance.now();
                for (let n = 0; n < 64; n++) {
                    const tick = await new Promise(requestAnimationFrame);
                    if (n > 0) frameTimes.push(tick - prev);
                    prev = tick;
                }
                frameTimes.sort((a, b) => a - b);
                if (callback !== undefined) stream.cancelVideoFrameCallback(callback);
                const frames = callback !== undefined ? presented : decoded() - firstFrame;
                return {effect: filter, frames, videoFps: Math.round(frames * 1000 / (performance.now() - began)),
                    medianMs: Math.round(frameTimes[31]),
                    p95Ms: Math.round(frameTimes[59]), over33ms: frameTimes.filter(ms => ms > 33.4).length};
            }, effect));
        }
        console.log(browserName + ' HLS 1920×1080 ' + JSON.stringify(samples));
        for (const sample of samples) expect(sample.frames, 'video advances during measurement').toBeGreaterThan(0);
    });
});

for (const [width, height] of [[1512, 982], [1920, 1080]]) test.describe('Офлайн ' + width, () => {
    test.use({monitor: {width, height}});
    test('MLP-518 размер текста и фон при смене темы', async ({page, browserName}) => {
        if (width === 1512) await page.addInitScript(() => {
            localStorage.setItem('mlp.tv-chat.settings', JSON.stringify({ticker: true, quick: true, side: 'right'}));
        });
        await prepare(page, width, height, true, true);
        const stage = page.locator('.video-stage');
        const player = stage.locator('.self-hosted-player');
        await expect(player).toHaveClass(/self-hosted-offline/);
        await expect(player.locator('.self-hosted-state')).toContainText('Ожидаем эфир');
        const text = feed(page).locator('.chat-text').first();
        const author = feed(page).locator('.username').first();
        const input = page.locator('#chat-input');
        const size = locator => locator.evaluate(el => parseFloat(getComputedStyle(el).fontSize));
        const normal = {text: await size(text), author: await size(author), input: await size(input)};
        const photo = async name => {
            if (browserName === 'chromium' && process.env.MLP518_SCREENSHOTS) {
                await page.screenshot({path: path.join(process.env.MLP518_SCREENSHOTS, width + 'x' + height + '-' + name + '.png')});
            }
        };
        async function checkTheme(theme) {
            const image = await page.locator('html').evaluate(el => getComputedStyle(el).backgroundImage);
            expect(image).toContain(theme + '-background.webp?v=');
            await expect(stage).toHaveCSS('background-image', image);
            await expect(stage).toHaveCSS('background-size', 'cover');
            await expect(player).toHaveCSS('background-color', 'rgba(0, 0, 0, 0)');
            const tint = await stage.evaluate(el => getComputedStyle(el, '::before').backgroundColor);
            expect(tint).toBe(theme === 'luna' ? 'rgba(15, 19, 43, 0.46)' : 'rgba(255, 250, 246, 0.46)');
        }
        async function checkCorner(scale, id) {
            await publish(page, message(id, 'Сообщение поверх сцены'));
            const card = rows(page).last();
            await expect(card).toBeVisible();
            await expect.poll(() => size(card.locator('.tv-body'))).toBeCloseTo(normal.text * scale, 1);
            await expect.poll(() => size(card.locator('.tv-author'))).toBeCloseTo(normal.author * scale, 1);
            await page.mouse.move(100, 80);
            await expect(quick(page)).toBeVisible();
            await expect.poll(() => size(input)).toBeCloseTo(normal.input * scale, 1);
        }
        async function checkDrawer(scale) {
            await expect(drawer(page)).toBeVisible();
            await expect.poll(() => size(text)).toBeCloseTo(normal.text * scale, 1);
            await expect.poll(() => size(author)).toBeCloseTo(normal.author * scale, 1);
            await expect.poll(() => size(input)).toBeCloseTo(normal.input * scale, 1);
        }
        await enter(page);
        await checkTheme('luna');
        await checkCorner(1, 47);
        await keyC(page);
        await checkDrawer(1);
        await photo('luna');
        const gear = drawer(page).getByRole('button', {name: 'Настройки чата'});
        const large = drawer(page).getByLabel('Крупный текст');
        await gear.click();
        await expect(large).not.toBeChecked();
        if (width === 1512) await expect(drawer(page).locator('[value=right]')).toBeChecked();
        await large.check();
        await gear.click();
        await checkDrawer(1.25);
        await photo('luna-large');
        await page.locator('.tv-close').click();
        await checkCorner(1.25, 48);
        await keyC(page);
        await gear.click();
        await large.uncheck();
        await gear.click();
        await page.evaluate(() => document.querySelector('[data-theme-choice=celestia]').click());
        await checkTheme('celestia');
        await checkDrawer(1);
        await photo('celestia');
    });
});

// Layout-specific key combinations cannot be generated from Playwright's US keyboard map.
async function layoutKey(page, key, code, shiftKey = false) {
    await page.evaluate(init => document.activeElement.dispatchEvent(
        new KeyboardEvent('keydown', {...init, bubbles: true, cancelable: true})), {key, code, shiftKey});
}

async function startQuick(page) {
    const requests = await prepare(page, 1366, 768);
    await enter(page);
    await page.evaluate(() => document.activeElement.blur());
    await page.keyboard.press('Enter');
    await expect(quick(page)).toBeFocused();
    return requests;
}

test('MLP-519 открытие с клавиатуры, скрытие и сохранение текста', async ({page}) => {
    const requests = await startQuick(page);
    const input = quick(page);
    await input.fill('Черновик');
    for (const key of ['Tab', 'Shift+Tab']) {
        await input.press(key);
        await page.mouse.move(220, 220);
        await page.mouse.move(230, 220);
        const id = key === 'Tab' ? 91 : 92;
        await publish(page, message(id, 'Сообщение во время набора'));
        await expect(rows(page).last()).toHaveAttribute('data-id', String(id));
        await expect(input).toBeHidden();
        await page.keyboard.press('t');
        await expect(input).toBeFocused();
        await expect(input).toHaveValue('Черновик');
    }
    await input.press('Tab');
    await layoutKey(page, 'е', 'KeyT');
    await expect(input).toBeFocused();
    await expect(input).toHaveValue('Черновик');
    await input.press('Tab');
    await page.keyboard.press('Shift+t');
    await expect(input).toBeFocused();
    await expect(input).toHaveValue('Черновик');
    await page.locator('.tv-quick button[type=submit]').focus();
    await page.keyboard.press('/');
    await expect(input).toBeFocused();
    await expect(input).toHaveValue('Черновик');
    await input.press('Enter');
    await expect.poll(() => requests.sent).toEqual(['Черновик']);
    await expect(input).toHaveValue('');
    for (const open of [
        () => page.keyboard.press('/'),
        () => layoutKey(page, '/', 'Digit7', true),
        () => layoutKey(page, '.', 'Slash'),
    ]) {
        await input.press('Enter');
        await expect(input).toBeHidden();
        await open();
        await expect(input).toBeFocused();
        await expect(input).toHaveValue('/');
        expect(await input.evaluate(el => [el.selectionStart, el.selectionEnd])).toEqual([1, 1]);
        await input.fill('');
    }
    await input.fill('   ');
    await input.press('Enter');
    await expect(input).toBeHidden();
    for (const key of ['Control+t', 'Alt+t', 'Meta+t', 'Shift+Slash']) {
        await page.keyboard.press(key);
        await expect(input).toBeHidden();
    }
    await page.keyboard.press('Enter');
    await expect(input).toBeFocused();
    await expect(input).toHaveValue('   ');
    await input.press('Tab');
    await page.keyboard.press('/');
    await expect(input).toHaveValue('/');
    await input.press('Tab');
    await keyC(page);
    await expect(drawer(page)).toBeVisible();
    await page.keyboard.press('t');
    await expect(drawer(page).locator('#chat-input')).not.toBeFocused();
    await keyC(page);
    await expect(input).toBeVisible();
    await input.fill('Текст после повторного входа');
    await input.press('Tab');
    await controls(page).press('Space');
    await expect(page.locator('.tv-toggle')).toBeHidden();
    await enter(page);
    await expect(input).toBeVisible();
    await expect(input).toHaveValue('Текст после повторного входа');
});

test('MLP-519 фокус в обоих полях, кнопки плеера, настройки и выключенный ввод', async ({page}) => {
    await startQuick(page);
    const input = quick(page), video = page.locator('.self-hosted-media video');
    await expect.poll(() => video.evaluate(el => el.currentTime)).toBeGreaterThan(0);
    await video.evaluate(el => {
        window.videoEvents = [];
        for (const name of ['pointerdown', 'click']) el.addEventListener(name, () => window.videoEvents.push(name));
    });
    await input.fill('Смотрю');
    await page.mouse.click(130, 160);
    await expect(input).not.toBeFocused();
    await expect(input).toBeVisible();
    await expect(input).toHaveValue('Смотрю');
    expect(await video.evaluate(el => [el.paused, window.videoEvents])).toEqual([false, []]);
    await page.mouse.click(130, 160);
    expect(await page.evaluate(() => window.videoEvents)).toEqual(['pointerdown', 'click']);
    await input.focus();
    await page.mouse.move(135, 161);
    const muted = await video.evaluate(el => el.muted);
    await page.locator('[data-stream-mute]').click();
    await expect.poll(() => video.evaluate(el => el.muted)).toBe(!muted);
    await expect(input).not.toBeFocused();
    await input.focus();
    await page.locator('.tv-toggle').click();
    const inWindow = drawer(page).locator('#chat-input');
    await expect(inWindow).toHaveValue('Смотрю');
    await inWindow.focus();
    await page.mouse.click(130, 160);
    await expect(inWindow).not.toBeFocused();
    expect(await page.evaluate(() => window.videoEvents)).toEqual(['pointerdown', 'click']);
    await inWindow.focus();
    await page.locator('.tv-settings-toggle').click();
    await expect(inWindow).not.toBeFocused();
    const quickSetting = drawer(page).locator('[name=quick]');
    await quickSetting.focus();
    await page.keyboard.press('t');
    await expect(quickSetting).toBeFocused();
    await quickSetting.uncheck();
    await page.locator('.tv-close').click();
    await page.evaluate(() => document.activeElement.blur());
    for (const key of ['t', '/', 'Enter']) {
        await page.keyboard.press(key);
        await expect(input).toBeHidden();
    }
});

test.describe('MLP-519 касание', () => {
    test.use({hasTouch: true});
    test('первое касание видео снимает фокус', async ({page}) => {
        await startQuick(page);
        const player = page.locator('.self-hosted-player');
        const video = player.locator('video');
        const input = quick(page);
        await input.fill('Черновик на телефоне');
        // Пока HLS подключается, касания по тем же координатам принимает плашка состояния.
        await expect.poll(() => video.evaluate(el => el.currentTime)).toBeGreaterThan(0);
        await player.evaluate(root => {
            window.videoPresses = {touch: 0, click: 0};
            root.addEventListener('pointerdown', event => {
                if (event.target.matches('video') && event.pointerType === 'touch' && !event.defaultPrevented) {
                    window.videoPresses.touch++;
                }
            });
            root.addEventListener('click', () => window.videoPresses.click++);
        });
        await video.tap();
        await expect(input).not.toBeFocused();
        await expect(input).toHaveValue('Черновик на телефоне');
        expect(await video.evaluate(el => [el.paused, window.videoPresses])).toEqual([false, {touch: 0, click: 0}]);
        await video.tap();
        expect(await page.evaluate(() => window.videoPresses.touch)).toBe(1);
        await expect(player).not.toHaveClass(/self-hosted-controls-hidden/);
    });
});

test.describe('MLP-519 сторонний плеер', () => {
    test.use({hasTouch: true});
    test('первый клик по стороннему iframe снимает фокус, второй нажимает кнопку', async ({page}) => {
        await prepare(page, 1366, 768);
        // Model the external provider on a distinct origin, with a button covering its viewport.
        const provider = 'http://127.0.0.1:48619/provider';
        await page.route(provider, route => route.fulfill({contentType: 'text/html',
            body: '<button style="position:fixed;inset:0" onclick="this.textContent=Number(this.textContent)+1">0</button>'}));
        await page.evaluate(url => {
            const stage = document.querySelector('.video-stage');
            const tools = stage.querySelector('.stream-reaction-tools');
            tools.classList.remove('stream-reaction-tools--toolbar');
            stage.append(tools);
            const player = document.createElement('div'), iframe = document.createElement('iframe');
            player.className = 'video-content';
            player.dataset.streamUrl = iframe.src = url;
            player.append(iframe);
            stage.querySelector('.video-content').replaceWith(player);
        }, provider);
        const button = page.frameLocator('.video-stage iframe').getByRole('button');
        await expect(button).toHaveText('0');
        await controls(page).press('Space');
        await expect(page.locator('.tv-toggle')).toBeVisible();
        await page.evaluate(() => document.activeElement.blur());
        await page.keyboard.press('t');
        await quick(page).fill('Набираю');
        let presses = 0;
        for (const press of [() => page.mouse.click(130, 160), () => page.touchscreen.tap(130, 160)]) {
            await quick(page).focus();
            await press();
            await expect(quick(page)).not.toBeFocused();
            await expect(quick(page)).toHaveValue('Набираю');
            await expect(button).toHaveText(String(presses));
            await press();
            await expect(button).toHaveText(String(++presses));
        }
    });
});

test('MLP-519 Enter во время загрузки и отправка вложения', async ({page}) => {
    const requests = await startQuick(page);
    const uploads = [];
    await page.route('**/api.php', route => {
        if (!route.request().headers()['content-type']?.startsWith('multipart/form-data')) return route.fallback();
        uploads.push(route);
    });
    for (const [index, name] of ['first.txt', 'note.txt'].entries()) {
        await page.locator('#chat-file-input').setInputFiles({name, mimeType: 'text/plain', buffer: Buffer.from('local')});
        await expect.poll(() => uploads.length).toBe(index + 1);
    }
    await uploads[0].fulfill({json: {success: false, message: 'Первая загрузка отклонена'}});
    await expect(page.locator('#chat-notification-area')).toContainText('Первая загрузка отклонена');
    await quick(page).press('Enter');
    await expect(quick(page)).toBeFocused();
    expect(requests.sent).toEqual([]);
    await uploads[1].fulfill({json: {success: true, data: {name: 'note.txt', url: '/note.txt'}}});
    await expect(quick(page)).toHaveValue('[note.txt](/note.txt)');
    await quick(page).press('Enter');
    await expect.poll(() => requests.sent).toEqual(['[note.txt](/note.txt)']);
});

test('MLP-519 Escape и Keyboard Lock в полноэкранном чате', async ({page, browserName}) => {
    if (browserName === 'chromium') {
        await page.addInitScript(() => {
            const keyboard = navigator.keyboard;
            window.keyboardLocks = [];
            Object.defineProperty(navigator, 'keyboard', {value: {
                async lock(keys) {
                    if (keyboard?.lock) {
                        try {
                            await keyboard.lock(keys);
                            window.keyboardBackend = 'native';
                        } catch { window.keyboardBackend = 'fallback'; }
                    } else { window.keyboardBackend = 'fallback'; }
                    window.keyboardLocks.push(keys);
                },
                unlock() {
                    if (window.keyboardBackend === 'native') keyboard.unlock();
                    window.keyboardLocks.push('unlock');
                },
            }});
        });
    }
    await startQuick(page);
    const input = quick(page);
    await input.fill('Перед выходом');
    const escape = () => page.evaluate(() => document.activeElement.dispatchEvent(
        new KeyboardEvent('keydown', {key: 'Escape', code: 'Escape', bubbles: true, cancelable: true})));
    if (browserName === 'chromium') {
        await expect.poll(() => page.evaluate(() => window.keyboardLocks)).toContainEqual(['Escape']);
        console.log('Chromium Keyboard Lock:', await page.evaluate(() => window.keyboardBackend));
        await page.keyboard.press('Escape');
        await expect(input).toBeHidden();
        expect(await page.evaluate(() => !!document.fullscreenElement)).toBe(true);
        expect(await page.evaluate(() => window.keyboardLocks)).toContain('unlock');
        await keyC(page);
        await expect.poll(() => page.evaluate(() => window.keyboardLocks)).toEqual([['Escape'], 'unlock', ['Escape']]);
        await drawer(page).locator('.tv-settings-toggle').click();
        await page.keyboard.press('Escape');
        await expect(drawer(page).locator('.tv-settings')).toBeHidden();
        await expect(drawer(page)).toBeVisible();
        await drawer(page).locator('#chat-input').focus();
        await page.keyboard.press('Escape');
        await expect(drawer(page)).toBeHidden();
        await expect(quick(page)).toHaveValue('Перед выходом');
        expect(await page.evaluate(() => !!document.fullscreenElement)).toBe(true);
        expect(await page.evaluate(() => window.keyboardLocks)).toEqual([['Escape'], 'unlock', ['Escape'], 'unlock']);
    } else {
        expect(await escape()).toBe(true);
    }
    // Headless engines may retain fullscreen after a protocol-injected Escape.
    await page.keyboard.press('Escape');
    if (browserName === 'chromium') {
        await expect.poll(() => page.evaluate(() => !!document.fullscreenElement)).toBe(false);
    } else {
        await page.evaluate(() => document.fullscreenElement && document.exitFullscreen());
    }
    await expect(page.locator('.chat-container #chat-input')).toHaveValue('Перед выходом');
});

async function phoneShot(page, name) {
    if (process.env.MLP523_SCREENSHOTS) {
        await page.screenshot({path: path.join(process.env.MLP523_SCREENSHOTS, name + '.png'), scale: 'css'});
    }
}

async function checkPhonePanel(page, width, height) {
    const size = await drawer(page).evaluate(el => [el.offsetLeft, el.offsetTop, el.offsetWidth, el.offsetHeight]);
    expect(size[0]).toBeLessThan(3);
    expect(size[1]).toBeLessThan(3);
    expect(size[2]).toBeCloseTo(Math.max(260, width * .4), 0);
    expect(size[3]).toBeCloseTo(height, 0);
    const buttons = page.locator('.tv-header button, .video-stage .stream-reaction-tools > button');
    for (const button of await buttons.all()) {
        const box = await button.boundingBox();
        expect(Math.min(box.width, box.height)).toBeGreaterThanOrEqual(44);
    }
}

test.describe('MLP-523 Android', () => {
    test.use({isMobile: true, hasTouch: true, userAgent: devices['Pixel 7'].userAgent,
        deviceScaleFactor: devices['Pixel 7'].deviceScaleFactor, screen: {width: 412, height: 915}});
    test.skip(({browserName}) => browserName !== 'chromium');
    test.beforeEach(async ({page}) => {
        await page.addInitScript(() => {
            window.orientationCalls = [];
            screen.orientation.lock = async value => {
                window.orientationCalls.push(value);
                throw new DOMException('Orientation is controlled by the test', 'NotSupportedError');
            };
            screen.orientation.unlock = () => window.orientationCalls.push('unlock');
        });
    });
    test('запрос горизонтали из портрета и системный выход', async ({page}) => {
        await prepare(page, 412, 915);
        await controls(page).tap();
        await expect.poll(() => page.evaluate(() => window.orientationCalls)).toEqual(['landscape']);
        await page.evaluate(() => document.exitFullscreen());
        await expect.poll(() => page.evaluate(() => window.orientationCalls)).toEqual(['landscape', 'unlock']);
    });
    test('сенсорное перетаскивание в повёрнутой сцене без Fullscreen API', async ({page}) => {
        await page.addInitScript(() => { delete Element.prototype.requestFullscreen; });
        await prepare(page, 390, 844);
        await controls(page).tap();
        await page.locator('.tv-toggle').tap();
        const before = await drawer(page).boundingBox();
        const title = await page.locator('.tv-header h2').boundingBox();
        const x = title.x + title.width / 2, y = title.y + title.height / 2;
        const client = await page.context().newCDPSession(page);
        await client.send('Input.dispatchTouchEvent', {type: 'touchStart', touchPoints: [{x, y}]});
        await client.send('Input.dispatchTouchEvent', {type: 'touchMove', touchPoints: [{x, y: y + 300}]});
        expect((await drawer(page).boundingBox()).y - before.y).toBeCloseTo(300, 0);
        await client.send('Input.dispatchTouchEvent', {type: 'touchEnd', touchPoints: []});
        await expect.poll(async () => (await drawer(page).boundingBox()).y).toBeCloseTo(844 - before.height, 0);
    });
    for (const [width, height] of [[915, 412], [800, 360]]) {
        test('полный экран, ориентация и чат при ' + width, async ({page}) => {
            await prepare(page, width, height);
            await controls(page).tap();
            await expect.poll(() => page.evaluate(() => window.orientationCalls)).toEqual(['landscape']);
            expect(await page.evaluate(() => document.fullscreenElement?.matches('.video-stage'))).toBe(true);
            await page.locator('.tv-toggle').tap();
            await checkPhonePanel(page, width, height);
            if (width === 915) await phoneShot(page, 'android-chat');
            await page.locator('.tv-close').tap();
            for (let i = 0; i < 3; i++) await publish(page, message(70 + i, scenes[i]));
            await expect(rows(page)).toHaveCount(2);
            for (const row of await rows(page).all()) {
                const box = await row.boundingBox();
                expect(box.x + box.width).toBeLessThan(width / 2);
            }
            const composer = await quick(page).boundingBox();
            const toolbar = await page.locator('.self-hosted-controls').boundingBox();
            expect(composer.y + composer.height).toBeLessThan(toolbar.y);
            if (width === 915) await phoneShot(page, 'android-messages');
            const emotions = page.locator('.video-stage .stream-reaction-toggle');
            await emotions.tap();
            const reaction = page.locator('.video-stage [data-stream-reaction]').last();
            await expect(reaction).toBeInViewport({ratio: 1});
            const hit = await reaction.boundingBox();
            expect(Math.min(hit.width, hit.height)).toBeGreaterThanOrEqual(44);
            await emotions.tap();
            await controls(page).tap();
            await expect.poll(() => page.evaluate(() => window.orientationCalls)).toEqual(['landscape', 'unlock']);
            await expect(page.locator('.player-container > #chat')).toBeVisible();
        });
    }
});

test('MLP-524 клавиша F переключает сцену в обеих раскладках', async ({page}) => {
    await prepare(page, 1366, 768);
    const button = controls(page);
    const inFullscreen = () => page.evaluate(() => document.fullscreenElement === document.querySelector('.video-stage'));
    await expect(button).toHaveAttribute('aria-keyshortcuts', 'F');
    for (const russian of [false, true]) {
        if (russian) {
            // Сохраняем пользовательскую активацию физической клавиши, меняем только символ раскладки.
            await page.evaluate(() => document.addEventListener('keydown', event => {
                if (event.code === 'KeyF') Object.defineProperty(event, 'key', {value: 'а'});
            }, true));
        }
        await page.keyboard.press('f');
        await expect.poll(inFullscreen).toBe(true);
        await expect(page.locator('.tv-toggle')).toBeVisible();
        await page.keyboard.press('t');
        await expect(quick(page)).toBeFocused();
        await page.keyboard.press('f');
        await expect(quick(page)).toHaveValue('f');
        await quick(page).fill('');
        await page.keyboard.press('Tab');
        await page.keyboard.press('c');
        await expect(drawer(page)).toBeVisible();
        await page.keyboard.press('c');
        await expect(drawer(page)).toBeHidden();
        await page.keyboard.press('Enter');
        await expect(quick(page)).toBeFocused();
        await page.keyboard.press('Tab');
        await page.keyboard.press('f');
        await expect.poll(inFullscreen).toBe(false);
        await expect(page.locator('.tv-toggle')).toBeHidden();
    }
});

test('MLP-524 ввод текста, модификаторы, повтор, IME и лайтбокс сохраняют режим страницы', async ({page}) => {
    await prepare(page, 1366, 768);
    await page.locator('#chat-input').press('f');
    await expect(page.locator('#chat-input')).toHaveValue('f');
    expect(await page.evaluate(() => {
        let clicks = 0;
        const button = document.querySelector('.stream-fullscreen');
        button.addEventListener('click', event => { clicks++; event.preventDefault(); }, true);
        const key = (target, init = {}) => target.dispatchEvent(new KeyboardEvent('keydown', {
            key: 'f', code: 'KeyF', bubbles: true, cancelable: true, ...init,
        }));
        const allowed = [];
        for (const html of ['<input>', '<textarea></textarea>', '<select></select>',
            '<div contenteditable><b>x</b></div>', '<div role="textbox" tabindex="0"><b>x</b></div>']) {
            const wrapper = document.createElement('div');
            wrapper.innerHTML = html;
            document.body.append(wrapper);
            wrapper.firstElementChild.focus();
            allowed.push(key(wrapper.querySelector('b') || wrapper.firstElementChild));
            wrapper.remove();
        }
        for (const option of ['ctrlKey', 'altKey', 'metaKey', 'shiftKey', 'repeat', 'isComposing']) {
            allowed.push(key(document.body, {[option]: true}));
        }
        allowed.push(key(document.body, {key: 'f', code: 'KeyG'}));
        const lightbox = document.getElementById('global-lightbox');
        lightbox.style.display = 'flex';
        allowed.push(key(document.body));
        lightbox.style.display = 'none';
        button.remove();
        allowed.push(key(document.body));
        return {clicks, defaultsPreserved: allowed.every(Boolean), fullscreen: !!document.fullscreenElement};
    })).toEqual({clicks: 0, defaultsPreserved: true, fullscreen: false});
});

test.describe('MLP-523 iPhone', () => {
    test.use({isMobile: true, hasTouch: true, userAgent: devices['iPhone 14'].userAgent,
        deviceScaleFactor: devices['iPhone 14'].deviceScaleFactor, screen: {width: 390, height: 844}});
    test.skip(({browserName}) => browserName !== 'webkit');
    test.beforeEach(async ({page}) => {
        await page.addInitScript(() => { delete Element.prototype.requestFullscreen; });
    });
    test('MLP-524 клавиша F включает и выключает псевдорежим', async ({page}) => {
        await prepare(page, 390, 844, false);
        const stage = page.locator('.video-stage');
        await page.keyboard.press('f');
        await expect(stage).toHaveClass(/tv-pseudo/);
        await page.keyboard.press('f');
        await expect(stage).not.toHaveClass(/tv-pseudo/);
        await expect(page.locator('.player-container > #chat')).toBeVisible();
    });
    test('поворот, ввод, перемещение и возврат на страницу', async ({page}) => {
        const requests = await prepare(page, 390, 844);
        const stage = page.locator('.video-stage');
        await controls(page).tap();
        await expect(stage).toHaveClass(/tv-active/);
        await expect(controls(page)).toHaveAccessibleName('Выйти из полноэкранного режима');
        await expect.poll(() => stage.boundingBox()).toEqual({x: 0, y: 0, width: 390, height: 844});
        const video = await page.locator('.video-content').boundingBox();
        expect(video.height / video.width).toBeCloseTo(16 / 9, 2);
        await expect(stage.locator('.self-hosted-state')).toBeHidden();
        await publish(page, message(71, scenes[0]));
        await expect(rows(page)).toHaveCount(1);
        await phoneShot(page, 'iphone-portrait');
        await page.locator('.tv-toggle').tap();
        await checkPhonePanel(page, 844, 390);
        const title = await page.locator('.tv-header h2').boundingBox();
        const x = title.x + title.width / 2, y = title.y + title.height / 2;
        const initial = await drawer(page).boundingBox();
        await page.mouse.move(x, y);
        await page.mouse.down();
        await page.mouse.move(x, y + 270, {steps: 6});
        const moved = await drawer(page).boundingBox();
        expect(moved.y - initial.y).toBeCloseTo(270, 0);
        expect(moved.x).toBeCloseTo(initial.x, 0);
        await page.mouse.up();
        await page.locator('.tv-settings-toggle').tap();
        await expect(page.locator('.tv-settings [value=right]')).toBeChecked();
        await page.locator('.tv-settings [name=largeText]').check();
        await expect(stage).toHaveClass(/tv-large-text/);
        await page.locator('.tv-settings-toggle').tap();
        await drawer(page).locator('.chat-message .chat-avatar').last().click({button: 'right'});
        await expect(stage.locator('#chat-context-menu')).toBeInViewport({ratio: 1});
        await stage.locator('#chat-context-menu [data-action=quote]').tap();
        await expect(drawer(page).locator('.quote-preview-item')).toBeVisible();
        await page.locator('.tv-close').tap();
        await quick(page).tap();
        await quick(page).fill('Горизонтальный эфир');
        await page.touchscreen.tap(195, 420);
        await expect(quick(page)).not.toBeFocused();
        await expect(quick(page)).toHaveValue('Горизонтальный эфир');
        await quick(page).press('Enter');
        await expect.poll(() => requests.sent).toEqual(['Горизонтальный эфир']);
        await page.setViewportSize({width: 844, height: 390});
        await expect.poll(() => stage.boundingBox()).toEqual({x: 0, y: 0, width: 844, height: 390});
        expect(await stage.evaluate(el => getComputedStyle(el).transform)).toBe('none');
        await publish(page, message(72, scenes[2]));
        await phoneShot(page, 'iphone-landscape');
        await expect(quick(page)).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(quick(page)).toBeHidden();
        await expect(stage).toHaveClass(/tv-active/);
        await page.keyboard.press('Escape');
        await expect(stage).not.toHaveClass(/tv-active/);
        await expect(page.locator('.player-container > #chat #chat-input')).toBeVisible();
        await controls(page).tap();
        await controls(page).tap();
        await expect(stage).not.toHaveClass(/tv-active/);
        await controls(page).tap();
        await page.evaluate(() => window.dispatchEvent(new Event('pagehide')));
        await expect(stage).not.toHaveClass(/tv-active/);
    });
    test('поле и черновик доступны при уменьшении видимой области клавиатурой', async ({page}) => {
        await prepare(page, 390, 844, true, true);
        const overflow = () => page.evaluate(() => getComputedStyle(document.documentElement).overflowY);
        const before = await overflow();
        await controls(page).tap();
        await expect.poll(overflow).toBe('hidden');
        await expect(page.locator('.video-container .header')).toBeHidden();
        const background = await page.locator('.video-stage').evaluate(el => getComputedStyle(el).backgroundImage);
        expect(background).toContain('luna');
        await page.keyboard.press('/');
        await expect(quick(page)).toHaveValue('/');
        await quick(page).fill('Черновик');
        await page.evaluate(() => {
            Object.defineProperty(visualViewport, 'height', {value: 360, configurable: true});
            visualViewport.dispatchEvent(new Event('resize'));
        });
        await expect.poll(async () => {
            const {y, height} = await quick(page).boundingBox();
            return y >= 0 && y + height <= 360;
        }).toBe(true);
        await expect(quick(page)).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(quick(page)).toBeHidden();
        await expect(page.locator('.tv-pseudo')).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(page.locator('.player-container > #chat #chat-input')).toHaveValue('Черновик');
        await expect(page.locator('.video-container .header')).toBeVisible();
        await expect.poll(overflow).toBe(before);
    });
    test('гость выходит из сцены для входа в аккаунт', async ({page}) => {
        await prepare(page, 390, 844, false);
        await controls(page).tap();
        await page.locator('.tv-toggle').tap();
        await drawer(page).locator('#login-link').tap();
        await expect(page.locator('.video-stage')).not.toHaveClass(/tv-active/);
        await expect(page.locator('#login-modal')).toBeVisible();
        await expect(page.locator('.player-container > #chat')).toBeVisible();
    });
});

test('MLP-523 настольный полный экран сохраняет свободную ориентацию', async ({page, browserName}) => {
    test.skip(browserName !== 'chromium');
    await page.addInitScript(() => {
        window.orientationCalls = [];
        screen.orientation.lock = async value => window.orientationCalls.push(value);
        screen.orientation.unlock = () => window.orientationCalls.push('unlock');
    });
    await prepare(page, 915, 412);
    await enter(page);
    await expect(page.locator('.video-stage')).not.toHaveClass(/tv-compact/);
    await controls(page).press('Space');
    await expect(page.locator('.tv-toggle')).toBeHidden();
    expect(await page.evaluate(() => window.orientationCalls)).toEqual([]);
});

const tvPicture = '<img class="chat-img" src="/assets/img/bg.jpg" alt="Пейзаж">';
const tvSticker = '<img class="chat-sticker" src="/assets/img/icon-192.png" alt=":star:">';

async function checkThreeThumbnails(card) {
    const images = card.locator('img');
    await expect(images).toHaveCount(3);
    await images.evaluateAll(list => Promise.all(list.map(image => image.decode())));
    for (const image of await images.all()) await expect(image).toBeInViewport({ratio: 1});
    const more = card.getByText('+2');
    await expect(more).toBeInViewport({ratio: 1});
    expect(await more.evaluate(e => e.offsetHeight < 2 * parseFloat(getComputedStyle(e).fontSize))).toBe(true);
}

async function captureCard(page, name) {
    if (process.env.MLP543_SCREENSHOTS) {
        await page.screenshot({path: path.join(process.env.MLP543_SCREENSHOTS, name + '.png')});
    }
}

test.describe('MLP-543', () => {
    const monitor = {width: 1920, height: 945};
    test.use({monitor});
    test.beforeEach(async ({page}) => {
        await prepare(page, monitor.width, monitor.height);
        await enter(page);
    });

    test('стикер, подпись, лимит и удаление', async ({page, browserName}) => {
        const card = rows(page).last();
        await page.evaluate(() => {
            document.querySelector('#chat-messages').addEventListener('mlp:chat-message', ({detail}) => {
                window.tvPreview = {text: detail.text, attachments: detail.attachments};
            }, {once: true});
        });
        await publish(page, message(70, tvSticker));
        expect(await page.evaluate(() => window.tvPreview)).toEqual({text: '', attachments: [
            {kind: 'sticker', src: origin + '/assets/img/icon-192.png', alt: ':star:'},
        ]});
        await expect(card.locator('.tv-body')).toHaveCount(0);
        await expect(card.locator('img')).toHaveCSS('height', '72px');
        if (browserName === 'chromium') await captureCard(page, 'sticker');
        await publish(page, message(71, 'Вечерний пейзаж ' + tvPicture));
        await expect(card.locator('.tv-body')).toHaveText('Вечерний пейзаж');
        await expect(card.locator('img')).toHaveAttribute('alt', 'Пейзаж');
        await expect.poll(() => card.locator('img').evaluate(i => i.naturalWidth)).toBeGreaterThan(0);
        if (browserName === 'chromium') await captureCard(page, 'picture');
        await publish(page, message(72, tvPicture.repeat(5)));
        await checkThreeThumbnails(card);
        if (browserName === 'chromium') await captureCard(page, 'multiple');
        await publish(page, {type: 'delete', id: 72});
        await expect(rows(page)).toHaveCount(2);
        await expect(rows(page).last()).toContainText('Вечерний пейзаж');
        await keyC(page);
        await expect(drawer(page)).toBeVisible();
        await publish(page, message(73, tvSticker));
        await expect(rows(page)).toHaveCount(0);
    });

    test('спойлеры, видео, опросы, ошибки и сторонние адреса', async ({page}) => {
        const card = rows(page).last();
        await publish(page, message(70, '<span class="md-spoiler">' + tvPicture + '</span>' +
            '<div class="video-embed">' + tvPicture + '</div>[[poll:515]]'));
        await expect(card.locator('.tv-body')).toHaveText(/Спойлер\s*▶ Видео\s*📊 Опрос/);
        await expect(card.locator('img, video, iframe, .poll-widget')).toHaveCount(0);
        await publish(page, message(71, tvPicture.replace('/assets/img/bg.jpg', '//outside.invalid/test.jpg')));
        await expect(card).toContainText('Изображение');
        await expect(card.locator('img')).toHaveCount(0);
        await page.route('**/broken.png', route => route.fulfill({status: 404}));
        await publish(page, message(72, tvSticker.replace('icon-192.png', 'broken.png') +
            tvPicture.replace('bg.jpg', 'broken.png')));
        await expect(card).toContainText(/Стикер\s*Изображение/);
        await expect(card.locator('img')).toHaveCount(0);
    });

    test('пропорции, крупный текст и безопасная подпись', async ({page}) => {
        await page.route('**/upload/chat/*.png', route => {
            const wide = route.request().url().endsWith('wide.png');
            return route.fulfill({contentType: 'image/svg+xml', body:
                '<svg xmlns="http://www.w3.org/2000/svg" width="' + (wide ? 900 : 300) +
                '" height="' + (wide ? 300 : 900) + '"><rect width="100%" height="100%"/></svg>'});
        });
        const content = ['wide', 'tall'].map(name =>
            '<img class="chat-img" src="/upload/chat/' + name + '.png" alt="&lt;b&gt;">').join('');
        for (const scale of [1, 1.25]) {
            if (scale > 1) {
                await keyC(page);
                await page.locator('.tv-settings [name=largeText]').evaluate(input => input.click());
                await keyC(page);
            }
            await publish(page, message(scale === 1 ? 70 : 71, content + tvSticker));
            const images = rows(page).last().locator('img');
            await expect(images.first()).toHaveAttribute('alt', '<b>');
            await expect(rows(page).last().locator('b')).toHaveCount(0);
            await expect.poll(() => images.evaluateAll(list => list.map(i => i.naturalWidth))).toEqual([900, 300, 192]);
            const [wide, tall, sticker] = await images.evaluateAll(list => list.map(i => i.getBoundingClientRect()));
            expect(wide.width).toBeCloseTo(180 * scale, 0);
            expect(wide.height).toBeCloseTo(60 * scale, 0);
            expect(tall.height).toBeCloseTo(110 * scale, 0);
            expect(tall.width).toBeCloseTo(110 * scale / 3, 0);
            expect(sticker.height).toBeCloseTo(72 * scale, 0);
        }
    });

    test('GIF и сроки показа 7 и 10 секунд', async ({page}) => {
        await page.route('**/upload/chat/543.gif', route => route.fulfill({contentType: 'image/gif',
            body: Buffer.from('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==', 'base64')}));
        await page.clock.install();
        await page.clock.pauseAt(new Date(Date.now() + 1000));
        await page.route('**/broken.png', route => route.fulfill({status: 404}));
        await publish(page, message(69, tvPicture.replace('bg.jpg', 'broken.png')));
        await expect(rows(page).first()).toContainText('Изображение');
        await publish(page, message(70, 'Текст'));
        await publish(page, message(71, tvPicture.replace('/assets/img/bg.jpg', '/upload/chat/543.gif')));
        await expect(rows(page).last().locator('img')).toHaveJSProperty('naturalWidth', 1);
        await page.clock.fastForward(6999);
        await expect(rows(page).first()).not.toHaveClass(/tv-leaving/);
        await expect(rows(page).nth(1)).not.toHaveClass(/tv-leaving/);
        await page.clock.fastForward(1);
        await expect(rows(page).first()).toHaveClass(/tv-leaving/);
        await expect(rows(page).nth(1)).toHaveClass(/tv-leaving/);
        await page.clock.fastForward(2999);
        await expect(rows(page)).toHaveCount(1);
        await expect(rows(page).last()).not.toHaveClass(/tv-leaving/);
        await page.clock.fastForward(1);
        await expect(rows(page).last()).toHaveClass(/tv-leaving/);
        await page.clock.fastForward(500);
        await expect(rows(page)).toHaveCount(0);
    });
});

test.describe('MLP-543 телефон', () => {
    test.use({monitor: {width: 812, height: 375}, hasTouch: true});
    test('два ряда карточек над вводом и панелью', async ({page, browserName}) => {
        await page.addInitScript(() => localStorage.setItem('mlp.tv-chat.settings', '{"largeText":true}'));
        await prepare(page, 812, 375);
        await enter(page);
        await expect(page.locator('.video-stage')).toHaveClass(/tv-compact/);
        await page.mouse.move(140, 150);
        for (let id = 70; id < 73; id++) await publish(page, message(id, 'Снимки ' + tvPicture.repeat(5)));
        await expect(rows(page)).toHaveCount(2);
        await expect(quick(page)).toBeVisible();
        for (const card of await rows(page).all()) {
            await expect(card).toBeInViewport({ratio: 1});
            await checkThreeThumbnails(card);
            const box = await card.locator('.tv-attachments').boundingBox();
            expect(box.height).toBeGreaterThan(0);
            expect(box.height).toBeLessThanOrEqual(44);
            expect(box.y + box.height).toBeLessThan((await quick(page).boundingBox()).y);
            expect(box.y + box.height).toBeLessThan((await page.locator('.self-hosted-controls').boundingBox()).y);
        }
        if (browserName === 'chromium') await captureCard(page, 'phone');
    });
});

// Native fullscreen with a controlled Keyboard Lock, or a touch device without Fullscreen API.
async function prepareEscape(page, mode) {
    await page.addInitScript(mode => {
        if (mode === 'pseudo') {
            delete Element.prototype.requestFullscreen;
            const media = window.matchMedia.bind(window);
            window.matchMedia = query => query === '(pointer: coarse)' ? media('all') : media(query);
            Object.defineProperty(screen, 'width', {value: 390});
        }
        window.locks = [];
        window.pendingLocks = [];
        Object.defineProperty(navigator, 'keyboard', {value: mode === 'absent' ? undefined : {
            lock(keys) {
                window.locks.push(keys.join());
                if (mode === 'denied') return Promise.reject(new DOMException('Denied', 'NotAllowedError'));
                if (mode === 'pending') return new Promise(resolve => window.pendingLocks.push(resolve));
                return Promise.resolve();
            },
            unlock() { window.locks.push('unlock'); },
        }});
    }, mode);
    await prepare(page, 1366, 768);
    if (mode === 'pseudo') {
        await controls(page).press('Space');
        await expect(page.locator('.tv-pseudo')).toBeVisible();
    } else await enter(page);
    await keyC(page);
    await expect(drawer(page)).toBeVisible();
}

const escapeTV = (page, repeat = false) => page.evaluate(repeat => document.activeElement.dispatchEvent(
    new KeyboardEvent('keydown', {key: 'Escape', code: 'Escape', repeat, bubbles: true, cancelable: true})), repeat);

for (const mode of ['locked', 'pseudo']) {
    test('MLP-549 Esc закрывает по одному окну и сохраняет форму ' + mode, async ({page}) => {
        await prepareEscape(page, mode);
        const panel = drawer(page);
        const close = async selector => {
            const layer = page.locator(selector);
            await expect(layer).toBeVisible();
            expect(await escapeTV(page)).toBe(false);
            await expect(layer).toBeHidden();
            await expect(panel).toBeVisible();
        };
        await publish(page, message(48, 'Цитата для проверки'));
        const row = feed(page).locator('[data-id="48"]');
        await row.locator('.chat-avatar').click();
        await close('#global-lightbox');
        await row.locator('.chat-avatar').click({button: 'right'});
        await close('#chat-context-menu');
        await row.locator('.add-reaction-btn').press('Enter');
        await close('.reaction-picker');
        await panel.locator('.tv-settings-toggle').click();
        await close('.tv-settings');
        await row.locator('.chat-avatar').click({button: 'right'});
        await page.evaluate(() => window.PollWidget.openCreateModal());
        await expect(page.locator('.video-stage .pc-question')).toBeVisible();
        await close('.pc-overlay');
        await close('#chat-context-menu');
        // Inject only the triggers absent from the synthetic viewer's role.
        await row.evaluate(el => {
            const button = document.createElement('button');
            button.className = 'delete-btn';
            el.append(button);
            button.click();
        });
        await close('#chat-confirmation-overlay');
        await page.locator('#chat-context-menu').evaluate(el => {
            const item = document.createElement('li');
            item.dataset.action = 'mute';
            el.append(item);
            item.click();
        });
        await close('#chat-input-overlay');
        await page.locator('#chat-mobile-fab').evaluate(el => el.click());
        await page.locator('#chat-mobile-input-overlay').evaluate(el => el.style.setProperty('display', 'flex', 'important'));
        await close('#chat-mobile-input-overlay');
        // The TV stylesheet normally hides these controls. Exercise their real handlers.
        await page.addStyleTag({content: '.tv-host #chat .chat-top-bar, .tv-host #chat .chat-toolbar {display:flex!important}'});
        await page.locator('#chat-menu-btn').click();
        await close('#chat-dropdown-menu');
        await page.locator('#chat-search-btn').evaluate(el => el.click());
        await page.locator('#chat-search-overlay').evaluate(el => el.style.setProperty('display', 'flex', 'important'));
        await close('#chat-search-overlay');
        await page.locator('#sticker-btn').click();
        await page.locator('#sticker-picker').evaluate(el => el.style.setProperty('display', 'flex', 'important'));
        await close('#sticker-picker');
        await row.locator('.chat-avatar').click({button: 'right'});
        await page.locator('#chat-context-menu [data-action=quote]').click();
        const input = panel.locator('#chat-input');
        await input.fill('/');
        await close('#cmd-preview');
        await input.fill('Текст');
        let upload;
        await page.route('**/api.php', route => {
            if (!route.request().headers()['content-type']?.startsWith('multipart/form-data')) return route.fallback();
            upload = route;
        });
        await page.locator('#chat-file-input').setInputFiles({name: 'note.txt', mimeType: 'text/plain', buffer: Buffer.from('local')});
        await expect.poll(() => !!upload).toBe(true);
        await input.focus();
        expect(await escapeTV(page)).toBe(false);
        await expect(panel).toBeHidden();
        await expect(quick(page)).toHaveValue('Текст');
        await expect(page.locator('.tv-quick .quote-preview-item')).toContainText('Цитата для проверки');
        await upload.fulfill({json: {success: true, data: {name: 'note.txt', url: '/note.txt'}}});
        await expect(quick(page)).toHaveValue(/Текст.*note.txt/s);
        await quick(page).focus();
        await escapeTV(page);
        await expect(quick(page)).toBeHidden();
        await escapeTV(page, true);
        await expect(page.locator('.tv-active')).toBeVisible();
        expect(await page.evaluate(() => window.locks)).toEqual(mode === 'pseudo' ? [] : ['Escape', 'unlock', 'Escape', 'unlock']);
        const stream = page.locator('.video-stage .stream-reaction-toggle');
        await stream.evaluate(el => el.click());
        await expect(stream).toHaveAttribute('aria-expanded', 'true');
        expect(await escapeTV(page)).toBe(false);
        await expect(stream).toHaveAttribute('aria-expanded', 'false');
        await expect(page.locator('.tv-active')).toBeVisible();
        expect(await page.evaluate(() => window.locks)).toEqual(mode === 'pseudo' ? [] :
            ['Escape', 'unlock', 'Escape', 'unlock', 'Escape', 'unlock']);
        await escapeTV(page);
        await expect(page.locator('.tv-active')).toHaveCount(0);
    });
}

for (const mode of ['absent', 'denied']) {
    test('MLP-549 браузер сохраняет Esc без захвата ' + mode, async ({page}) => {
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        page.on('console', msg => { if (msg.type() === 'error') errors.push(msg.text()); });
        await prepareEscape(page, mode);
        expect(await escapeTV(page)).toBe(true);
        await expect(drawer(page)).toBeVisible();
        expect(await page.evaluate(() => window.locks)).toEqual(mode === 'denied' ? ['Escape'] : []);
        await controls(page).press('Space');
        await expect(page.locator('.tv-active')).toHaveCount(0);
        expect(errors).toEqual([]);
    });
}

test('MLP-549 устаревшие обещания, потеря фокуса, повтор и выход', async ({page}) => {
    await prepareEscape(page, 'pending');
    await keyC(page);
    await keyC(page);
    await page.evaluate(() => window.pendingLocks.shift()());
    expect(await escapeTV(page)).toBe(true);
    await expect(drawer(page)).toBeVisible();
    await page.evaluate(() => window.pendingLocks.shift()());
    await page.locator('.tv-settings-toggle').click();
    await escapeTV(page);
    await escapeTV(page, true);
    await expect(drawer(page)).toBeVisible();
    await page.evaluate(() => {
        window.dispatchEvent(new Event('blur'));
        window.dispatchEvent(new Event('focus'));
    });
    await controls(page).press('Space');
    await expect(page.locator('.tv-active')).toHaveCount(0);
    await page.evaluate(() => window.pendingLocks.shift()());
    expect(await page.evaluate(() => window.locks)).toEqual(['Escape', 'unlock', 'Escape', 'unlock', 'Escape', 'unlock']);
    expect(await escapeTV(page)).toBe(true);
});
