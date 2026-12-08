const {test, expect} = require('@playwright/test');
const path = require('node:path');

const origin = process.env.MLP503_URL || 'http://127.0.0.1:8487';
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(origin)) throw Error('Synthetic loopback site required');

const hls = path.resolve(__dirname, '../fixtures/self-hosted-hls');
const imagePath = '/assets/img/synthetic487.svg';
const message = (id, text) => ({
    id, type: 'message', user_id: 9876, username: 'Читатель',
    created_at: '2026-10-05T12:00:00Z', message: text,
});
const inlineImage = suffix => '<img src="' + imagePath + suffix + '" alt="Иллюстрация">';
const history = Array.from({length: 17}, (_, i) => message(i + 1, 'Сообщение ' + (i + 1) + '<br>Вторая строка<br>Третья строка'));
history.push(message(18, inlineImage('?history')), message(19, '[[poll:503]]'));
const options = ['Первый вариант', 'Второй вариант с длинной подписью'].map((text, i) => (
    {id: i + 1, text, votes: 0, percent: 0}
));
const poll = {poll: {id: 503, question: 'Какой вариант выбрать?', options, status: 'open'},
    results: {total_voters: 0, options}, my_votes: [], voters: {}};

test.use({serviceWorkers: 'block'});
test.describe.configure({mode: 'parallel'});

function observe() {
    localStorage.setItem('mlp.theme', 'luna');
    // Deliver deterministic publications to the same SSE listener as the server.
    const EventSourceImpl = window.EventSource;
    window.EventSource = class extends EventSourceImpl {
        constructor(url, options) {
            super(url, options);
            if (new URL(url, location.href).pathname === '/chat_stream.php') window.chatEvents = this;
        }
    };
    const result = window.scrollSample = {};
    function frame() {
        const chat = document.querySelector('#chat-messages');
        if (!chat?.querySelector('[data-id="19"]') ||
            !chat.checkVisibility({opacityProperty: true, visibilityProperty: true})) {
            return requestAnimationFrame(frame);
        }
        const gap = () => Math.abs(chat.scrollHeight - chat.clientHeight - chat.scrollTop);
        result.first = gap();
        result.range = chat.scrollHeight - chat.clientHeight;
        setTimeout(() => { result.later = gap(); }, 2000);
    }
    requestAnimationFrame(frame);
}

// Each cold browser context receives the same PHP-rendered home page for its role.
const pages = new Map();
async function getHome(page, signedIn) {
    if (pages.has(signedIn)) {
        const fixture = pages.get(signedIn);
        await page.context().addCookies(fixture.cookies);
        return fixture.html;
    }
    if (signedIn) {
        const login = await page.request.get(origin + '/login.php');
        const csrf = (await login.text()).match(/name="csrf-token" content="([^"]+)"/)[1];
        const res = await page.request.post(origin + '/api.php', {form: {
            action: 'login', username: 'synthetic487', password: 'Synthetic487!OnlyLocal', csrf_token: csrf,
        }});
        expect((await res.json()).success).toBe(true);
    }
    const response = await page.request.get(origin);
    const html = (await response.text()).replace(/(window\.chatConfig\s*=\s*\{[^}]*?driver:\s*)"[\w]+"/, '$1"sse"')
        .replace(/window\.privacyChoices = \{[^;]+\};/,
            'window.privacyChoices = {"decided":false,"analytics":false,"external_media":false};');
    pages.set(signedIn, {html, cookies: await page.context().cookies()});
    return html;
}

async function loadPage(page, {signedIn, live, delay, heartbeat}) {
    const html = await getHome(page, signedIn);
    await page.addInitScript(observe);
    let fonts = 0, images = 0, releaseImage;
    const readerImage = new Promise(resolve => { releaseImage = resolve; });
    await page.routeWebSocket('**/*', () => {});
    await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.fulfill({status: 204});
        if (url.pathname === '/') return route.fulfill({contentType: 'text/html;charset=utf-8', body: html});
        if (url.pathname === '/chat_stream.php') return route.fulfill({contentType: 'text/event-stream', body: ': idle\n\n'});
        if (url.pathname.endsWith('.woff2') && delay) {
            fonts++;
            await new Promise(resolve => setTimeout(resolve, 1200));
        }
        if (url.pathname === imagePath) {
            images++;
            if (url.search === '?reader') await readerImage;
            else await new Promise(resolve => setTimeout(resolve, 1000));
        }
        if (url.pathname.startsWith('/live/')) {
            if (!live) return route.fulfill({body: 'offline'});
            const file = path.basename(url.pathname);
            return route.fulfill({path: path.join(hls, file),
                contentType: file.endsWith('.m3u8') ? 'application/vnd.apple.mpegurl' : 'video/mp4'});
        }
        if (url.pathname === '/api.php') {
            const action = url.searchParams.get('action') || new URLSearchParams(route.request().postData()).get('action');
            if (action === 'heartbeat' && heartbeat) {
                await heartbeat;
                return route.fulfill({json: {success: true, data: {online_stats: {total: 17, guests_count: 17, users: []}}}});
            }
            if (action === 'get_messages') return route.fulfill({json: {success: true, data: {messages: history}}});
            if (action === 'get_pinned') return route.fulfill({json: {success: true, data: {pinned: null}}});
            if (action === 'get_poll') return route.fulfill({json: {success: true, data: poll}});
            if (action === 'stream_status') {
                const now = Number(html.match(/window\.serverTime = (\d+)/)[1]);
                return route.fulfill({json: {success: true, data: {source: 'self_hosted',
                    state: live ? 'live' : 'offline', revision: now, observed_at: now, expires_at: now + 35, live_since: now - 120}}});
            }
        }
        return route.continue();
    });
    await page.goto(origin, {waitUntil: 'domcontentloaded'});
    await page.waitForFunction(() => Number.isFinite(window.scrollSample.later));
    expect(await page.evaluate(() => !!window.currentUserId)).toBe(signedIn);
    expect(images).toBeGreaterThan(0);
    if (delay) expect(fonts).toBeGreaterThan(0);
    return releaseImage;
}

async function publish(page, id, html) {
    await page.evaluate(data => window.chatEvents.dispatchEvent(new MessageEvent('message', {data: JSON.stringify(data)})),
        message(id, html));
    await expect(page.locator('#chat-messages .chat-message').last()).toHaveAttribute('data-id', String(id));
}

for (const [width, height] of [[1920, 945], [1366, 630], [1280, 630]]) {
    for (const delay of [0, 1200]) for (const live of [false, true]) for (const signedIn of [false, true]) {
        test('MLP-503 scroll ' + width + ' font=' + delay + ' live=' + live + ' signedIn=' + signedIn, async ({page}) => {
            await page.setViewportSize({width, height});
            const releaseImage = await loadPage(page, {signedIn, live, delay});
            const sample = await page.evaluate(() => window.scrollSample);
            expect(sample.range).toBeGreaterThan(600);
            expect(sample.first, 'first visible frame with history').toBeLessThanOrEqual(2);
            expect(sample.later, 'two seconds after the first visible frame').toBeLessThanOrEqual(2);
            const chat = page.locator('#chat-messages');
            await expect(chat.locator('.chat-message').last().locator('.poll-question')).toBeVisible();
            await expect(page.locator('[data-stream-status-header]')).toHaveAttribute('data-stream-status-state', live ? 'live' : 'offline');
            expect(await chat.locator('img[src$="?history"]').evaluate(i => i.complete && i.naturalWidth > 0)).toBe(true);
            const gap = () => chat.evaluate(c => Math.abs(c.scrollHeight - c.clientHeight - c.scrollTop));
            const top = () => chat.evaluate(c => c.scrollTop);

            // Browser scroll anchoring can adjust scrollTop after concurrent row changes.
            await chat.evaluate(async c => {
                c.querySelector('.chat-message').style.paddingBottom = '40px';
                c.querySelector('.chat-message:last-child').style.paddingBottom = '80px';
                await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
            });
            expect(await gap(), 'first and last history rows grow together').toBeLessThanOrEqual(2);

            // HEAD follows a publication at the bottom, even before its image has loaded.
            await publish(page, 20, inlineImage('?reader'));
            try {
                expect(await gap()).toBeLessThanOrEqual(2);
                await chat.hover();
                // Gecko can cap each wheel step to a short scrollport.
                await expect.poll(async () => {
                    await page.mouse.wheel(0, -540);
                    return gap();
                }, {intervals: [120]}).toBeGreaterThan(150);
                // Wait for async wheel scrolling to finish before recording the reader's position.
                await chat.evaluate(async c => {
                    let last = c.scrollTop, stable = 0;
                    while (stable < 4) {
                        await new Promise(requestAnimationFrame);
                        stable = last === c.scrollTop ? stable + 1 : 0;
                        last = c.scrollTop;
                    }
                });
                const before = await top();
                releaseImage();
                await chat.locator('img[src$="?reader"]').evaluate(i => i.decode());
                await page.evaluate(async () => {
                    document.fonts.dispatchEvent(new Event('loadingdone'));
                    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                });
                expect(Math.abs(await top() - before), 'late image and column refit').toBeLessThanOrEqual(2);
                await publish(page, 21, 'Новое сообщение во время чтения истории');
                expect(Math.abs(await top() - before), 'incoming publication while reading history').toBeLessThanOrEqual(2);
            } finally {
                releaseImage();
            }
        });
    }
}

// Run independently on the comparator as well: exact follow/ignore semantics
// must remain observable even when a later image fails a geometry assertion.
test('MLP-503 incoming and own publications preserve HEAD behavior', async ({page}) => {
    await page.setViewportSize({width: 1280, height: 630});
    await loadPage(page, {signedIn: true, live: false, delay: 0});
    const chat = page.locator('#chat-messages');
    const distance = () => chat.evaluate(c => c.scrollHeight - c.clientHeight - c.scrollTop);
    for (const [id, offset] of [[20, 0], [21, 100], [22, 450]]) {
        const before = await chat.evaluate((c, d) => {
            c.scrollTop = c.scrollHeight - c.clientHeight - d;
            return c.scrollTop;
        }, offset);
        await publish(page, id, 'Сообщение собеседника ' + id);
        if (offset <= 150) expect(Math.abs(await distance())).toBeLessThanOrEqual(2);
        else expect(Math.abs(await chat.evaluate(c => c.scrollTop) - before)).toBeLessThanOrEqual(2);
    }
    await page.evaluate(msg => {
        msg.user_id = window.currentUserId;
        window.chatEvents.dispatchEvent(new MessageEvent('message', {data: JSON.stringify(msg)}));
    }, message(23, 'Собственное сообщение'));
    await expect(chat.locator('.chat-message').last()).toHaveAttribute('data-id', '23');
    expect(Math.abs(await distance())).toBeLessThanOrEqual(2);
});

test('MLP-503 heartbeat wraps the chat header after initial history', async ({page, browserName}) => {
    await page.setViewportSize({width: 1280, height: 630});
    let release;
    const heartbeat = new Promise(resolve => { release = resolve; });
    const geometry = () => page.evaluate(() => {
        const chat = document.querySelector('#chat-messages');
        return {header: document.querySelector('.chat-top-bar').getBoundingClientRect().height,
            history: chat.clientHeight, gap: Math.abs(chat.scrollHeight - chat.clientHeight - chat.scrollTop)};
    });
    try {
        await loadPage(page, {signedIn: true, live: false, delay: 0, heartbeat});
        const counter = page.locator('#online-counter');
        await expect(counter).toHaveText('(0)');
        const before = await geometry();
        expect(before.gap).toBeLessThanOrEqual(2);
        release();
        await expect(counter).toHaveText('(17)');
        const after = await geometry();
        if (browserName === 'chromium') {
            expect(after.header - before.header).toBeCloseTo(18, 0);
            expect(before.history - after.history).toBe(18);
        }
        expect(after.gap).toBeLessThanOrEqual(2);
    } finally {
        release();
    }
});
