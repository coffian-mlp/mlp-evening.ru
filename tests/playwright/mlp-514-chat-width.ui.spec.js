const {test, expect} = require('@playwright/test');
const path = require('node:path');

const origin = process.env.MLP514_URL || 'http://127.0.0.1:8487';
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(origin)) throw Error('Synthetic loopback site required');
const key = 'mlp.home.chatWidth';
const windows = [[1920, 945], [1280, 630], [1366, 768], [1536, 864], [2560, 1300], [1440, 1500], [800, 630], [1025, 700]];
const near = (actual, expected, label) => expect(Math.abs(actual - expected), label).toBeLessThanOrEqual(1);

function checkVerticalLayout(current, initial) {
    for (const [element, top] of Object.entries(initial.tops)) near(current.tops[element], top, element + ' top');
    near(current.playerGap, initial.playerGap, 'header to player gap');
    near(current.spaceBelow - initial.spaceBelow, initial.height - current.height, 'space below player');
}

test.use({serviceWorkers: 'block', colorScheme: 'dark'});
test.beforeEach(async ({page}) => {
    await page.routeWebSocket('**/*', () => {});
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.fulfill({status: 204});
        if (url.pathname === '/chat_stream.php') return route.fulfill({contentType: 'text/event-stream', body: ': idle\n\n'});
        if (url.pathname.startsWith('/live/')) return route.fulfill({body: 'offline'});
        return route.continue();
    });
});

async function sample(page) {
    return page.evaluate(async () => {
        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        const box = selector => document.querySelector(selector).getBoundingClientRect();
        const chat = box('.chat-container'), menu = box('.site-nav-stream'), video = box('.video-stage');
        const messages = document.querySelector('#chat-messages');
        const handle = document.querySelector('[role="separator"]');
        const header = box('.video-container .header');
        return {tops: {header: header.top, logo: box('.site-logo').top, burger: box('.site-burger-btn').top,
                menu: menu.top, player: video.top},
            playerGap: video.top - header.bottom, spaceBelow: box('.video-container').bottom - video.bottom,
            width: chat.width, video: video.width, height: video.height, column: box('.video-container').width,
            menuGap: chat.left - menu.right, menuLine: menu.y + menu.height / 2 - box('.site-burger-btn').y - box('.site-burger-btn').height / 2,
            folded: document.querySelector('.video-container .header').hasAttribute('data-menu-folded'),
            bottom: messages.scrollHeight - messages.clientHeight - messages.scrollTop,
            range: messages.scrollHeight - messages.clientHeight,
            min: Number(handle.getAttribute('aria-valuemin')), max: Number(handle.getAttribute('aria-valuemax')),
            now: Number(handle.getAttribute('aria-valuenow'))};
    });
}

const grip = page => page.getByRole('separator', {name: 'Ширина чата'});
async function drag(page, delta) {
    const {x, y, width, height} = await grip(page).boundingBox();
    const start = x + width / 2, center = y + height / 2;
    await page.mouse.move(start, center);
    await page.mouse.down();
    await page.mouse.move(Math.min(page.viewportSize().width - 1, Math.max(0, start + delta)), center, {steps: 5});
    await page.mouse.up();
}

async function openHome(page, width, height) {
    await page.setViewportSize({width, height});
    await page.goto(origin);
    await expect(grip(page)).toBeVisible();
    if (await page.locator('#privacy-panel').isVisible()) await page.locator('[data-privacy-necessary]').click();
    await page.locator('#chat-messages .chat-message').first().waitFor();
}

for (const [width, height] of windows) {
    test('MLP-514 drag limits, menu, scroll and reset at ' + width + '×' + height, async ({page, browserName}) => {
        await openHome(page, width, height);
        // Exercise dragging while reading the latest message. Cold history and
        // delayed attachments have their own MLP-503 regression suite.
        await page.waitForFunction(() => [...document.querySelectorAll('#chat-messages img')].every(img => img.complete));
        await page.locator('#chat-messages').evaluate(el => { el.scrollTop = el.scrollHeight; });
        const initial = await sample(page);
        const handle = grip(page);
        expect(initial.range).toBeGreaterThan(0);
        expect(Math.abs(initial.bottom)).toBeLessThanOrEqual(2);
        expect((await handle.boundingBox()).width).toBeGreaterThanOrEqual(12);
        await expect(handle).toHaveAttribute('aria-orientation', 'vertical');
        const dir = width === 1920 && browserName === 'firefox' && process.env.MLP514_SCREENSHOTS;
        if (dir) {
            await page.mouse.move(0, 0);
            await page.screenshot({path: path.join(dir, 'default.png')});
            const box = await handle.boundingBox();
            const clip = {x: Math.floor(box.x - 50), y: Math.floor(box.y - 30), width: 120, height: Math.ceil(box.height + 60)};
            await page.screenshot({path: path.join(dir, 'handle.png'), clip});
            await handle.hover();
            await page.screenshot({path: path.join(dir, 'handle-hover.png'), clip});
        }
        const middleWidth = width === 1920 ? 700 : Math.round((initial.width + initial.max) / 2);
        await drag(page, initial.width - middleWidth);
        const middle = await sample(page);
        near(middle.width, middleWidth);
        checkVerticalLayout(middle, initial);
        if (dir) await page.screenshot({path: path.join(dir, 'mid.png')});

        await drag(page, -width);
        const wide = await sample(page);
        near(wide.width, wide.max);
        checkVerticalLayout(wide, initial);
        near(wide.now, wide.width);
        expect(wide.width).toBeGreaterThan(initial.width + 16);
        expect(wide.menuGap).toBeGreaterThanOrEqual(15);
        expect(wide.menuGap).toBeLessThanOrEqual(24);
        near(wide.menuLine, initial.menuLine);
        expect(wide.folded).toBe(initial.folded);
        near(wide.video, wide.height * 16 / 9);
        expect(Math.abs(wide.bottom)).toBeLessThanOrEqual(2);
        if (dir) await page.screenshot({path: path.join(dir, 'widest.png')});
        await drag(page, width);
        const narrow = await sample(page);
        near(narrow.width, narrow.min);
        expect(narrow.width).toBeGreaterThanOrEqual(320);
        near(narrow.column - narrow.video, Math.max(0, initial.column - initial.video));
        if (height > width) near(narrow.width, 320);
        if (width === 1920) near(narrow.width, initial.width);
        expect(narrow.video).toBeGreaterThan(wide.video);
        expect(narrow.folded).toBe(initial.folded);
        expect(Math.abs(narrow.bottom)).toBeLessThanOrEqual(2);
        await handle.dblclick();
        near((await sample(page)).width, initial.width);
        expect(await page.evaluate(k => localStorage.getItem(k), key)).toBeNull();
    });
}

// A null minimum marks a viewport where the default split is the lower stop.
for (const [width, height, minimum] of [
    [1707, 960, 376], [1920, 1080, 423], [1920, 945, null], [1440, 900, 320], [2560, 1440, null],
]) {
    test('MLP-521 minimum chat width at ' + width + '×' + height, async ({page, browserName}) => {
        await openHome(page, width, height);
        const initial = await sample(page);
        const stop = minimum ?? initial.width;
        const handle = grip(page);
        expect(initial.min).toBe(Math.round(stop));
        expect(initial.width).toBeGreaterThanOrEqual(stop);
        await drag(page, width);
        near((await sample(page)).width, stop, 'drag limit');
        await handle.press('ArrowRight');
        near((await sample(page)).width, stop, 'keyboard limit');
        const dir = process.env.MLP521_SCREENSHOTS;
        if (dir && browserName === 'chromium' && (minimum === 376 || minimum === 423)) {
            await page.mouse.move(0, 0);
            await page.screenshot({path: path.join(dir, width + 'x' + height + '.png'), scale: 'css'});
        }
        await handle.press('ArrowLeft');
        near((await sample(page)).width, stop + 16, 'expand from lower limit');
        await handle.dblclick();
        near((await sample(page)).width, initial.width, 'reset to default');
        expect(await page.evaluate(k => localStorage.getItem(k), key)).toBeNull();
    });
}

for (const [width, height] of [[2048, 1152], [2560, 1440], [3440, 1440]]) {
    test('MLP-522 default width, saved width and reset at ' + width + '×' + height, async ({page, browserName}) => {
        await openHome(page, width, height);
        const handle = grip(page);
        const initial = await sample(page);
        const viewport = await page.evaluate(() => document.documentElement.clientWidth);
        const expected = viewport * 0.22;
        expect(Math.abs(initial.width - expected)).toBeLessThan(0.02);
        expect(initial.min).toBe(Math.round(initial.width));
        const pair = await page.evaluate(() => {
            const row = document.querySelector('.player-container');
            const video = row.querySelector('.video-container').getBoundingClientRect();
            const chat = row.querySelector('.chat-container').getBoundingClientRect();
            const header = row.querySelector('.header').getBoundingClientRect();
            const menu = row.querySelector('.site-nav-stream').getBoundingClientRect();
            return {fit: row.hasAttribute('data-fit-columns'), left: video.left,
                right: document.documentElement.clientWidth - chat.right,
                overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                menuFits: menu.left >= header.left && menu.right <= header.right};
        });
        expect(pair.overflow).toBe(0);
        expect(pair.menuFits).toBe(true);
        near(pair.left, pair.right, 'centered pair');
        if (width === 3440) {
            expect(pair.fit).toBe(true);
            expect(pair.left).toBeGreaterThan(12);
        }
        if (width === 2560 && browserName === 'chromium' && process.env.MLP522_SCREENSHOTS) {
            await page.mouse.move(0, 0);
            await page.screenshot({path: path.join(process.env.MLP522_SCREENSHOTS, '2560x1440.png'), scale: 'css'});
        }
        await handle.press('ArrowLeft');
        await page.reload();
        await expect(handle).toHaveAttribute('aria-valuenow', String(Math.round(initial.width + 16)));
        near((await sample(page)).width, initial.width + 16, 'restored preference');
        await handle.dblclick();
        expect((await sample(page)).width).toBe(initial.width);
        expect(await page.evaluate(k => localStorage.getItem(k), key)).toBeNull();
    });
}

test('MLP-521 restores a saved 320 px and reuses it when the window narrows', async ({page}) => {
    await openHome(page, 1707, 960);
    await page.evaluate(k => localStorage.setItem(k, '320'), key);
    await page.reload();
    const handle = grip(page);
    await expect(handle).toHaveAttribute('aria-valuenow', '376');
    near((await sample(page)).width, 376, 'reload');
    await page.setViewportSize({width: 1920, height: 1080});
    await expect(handle).toHaveAttribute('aria-valuenow', '423');
    near((await sample(page)).width, 423, 'larger viewport');
    await page.setViewportSize({width: 1440, height: 900});
    await expect(handle).toHaveAttribute('aria-valuenow', '320');
    near((await sample(page)).width, 320, 'original preference');
    expect(await page.evaluate(k => localStorage.getItem(k), key)).toBe('320');
});

test('MLP-514 keyboard, first visible frame, resize and stacked layout', async ({page}) => {
    await openHome(page, 1920, 945);
    const initial = await sample(page), handle = grip(page);
    await handle.focus();
    await page.keyboard.press('ArrowLeft');
    near((await sample(page)).width, initial.width + 16);
    await page.keyboard.press('ArrowRight');
    near((await sample(page)).width, initial.width);
    await drag(page, -1920);
    const saved = await page.evaluate(k => localStorage.getItem(k), key);
    const selected = (await sample(page)).width;
    await page.addInitScript(() => {
        function frame() {
            const chat = document.querySelector('.chat-container');
            if (!chat || getComputedStyle(chat).visibility === 'hidden') return requestAnimationFrame(frame);
            window.firstChatWidth = chat.getBoundingClientRect().width;
        }
        requestAnimationFrame(frame);
    });
    await page.reload();
    await page.waitForFunction(() => window.firstChatWidth > 0);
    near(await page.evaluate(() => window.firstChatWidth), selected);
    const restored = await sample(page);
    near(restored.width, selected);
    checkVerticalLayout(restored, initial);
    await page.setViewportSize({width: 1280, height: 630});
    await expect.poll(async () => (await sample(page)).max).toBeLessThan(selected);
    const clamped = await sample(page);
    near(clamped.width, clamped.max);
    expect(clamped.width).toBeLessThan(selected);
    await page.evaluate(() => window.applyFontScale(150));
    const scaled = await sample(page);
    near(scaled.width, Math.min(Number(saved), scaled.max));
    expect(await page.evaluate(k => localStorage.getItem(k), key)).toBe(saved);
    await page.setViewportSize({width: 390, height: 844});
    await expect(handle).toHaveCount(0);
    await page.setViewportSize({width: 1920, height: 945});
    await page.evaluate(() => window.applyFontScale(100));
    await expect.poll(async () => (await sample(page)).width).toBe(selected);
    await handle.focus();
    await page.keyboard.press('Enter');
    near((await sample(page)).width, initial.width);
    expect(await page.evaluate(k => localStorage.getItem(k), key)).toBeNull();
});

test('MLP-514 capture over the player, cancellation and selection', async ({page}) => {
    await openHome(page, 1920, 945);
    const initial = await sample(page);
    // Exercise an embedded player even when the local site uses HLS.
    await page.locator('.video-content').evaluate(player => {
        const iframe = document.createElement('iframe');
        iframe.id = 'test-player';
        iframe.style.cssText = 'position:absolute;inset:0;width:100%;height:100%';
        player.append(iframe);
    });
    const handle = grip(page);
    await handle.evaluate(el => el.addEventListener('gotpointercapture', e => { el.dataset.pointer = e.pointerId; }));
    const box = await handle.boundingBox(), x = box.x + box.width / 2, y = box.y + box.height / 2;
    await page.mouse.move(x, y);
    await page.mouse.down();
    await page.mouse.move(x - 160, y);
    near((await sample(page)).width, initial.width + 160);
    expect(await handle.evaluate(el => el.hasPointerCapture(Number(el.dataset.pointer)))).toBe(true);
    expect(await page.locator('#test-player').evaluate(el => getComputedStyle(el).pointerEvents)).toBe('none');
    expect(await page.locator('#chat-messages').evaluate(el => {
        const style = getComputedStyle(el);
        return style.userSelect || style.webkitUserSelect;
    })).toBe('none');
    await handle.evaluate(el => el.releasePointerCapture(Number(el.dataset.pointer)));
    await page.mouse.move(x - 168, y);
    await page.mouse.up();
    near((await sample(page)).width, initial.width);
    expect(await page.evaluate(k => localStorage.getItem(k), key)).toBeNull();
    expect(await page.locator('#test-player').evaluate(el => getComputedStyle(el).pointerEvents)).toBe('auto');
});

test.describe('MLP-514 native touch and pen', () => {
    test.use({hasTouch: true});
    // CDP exposes native touch-move and pen input on Chromium.
    test('pointer drags persist for both device types', async ({page, browserName}) => {
        test.skip(browserName !== 'chromium', 'Native drag injection uses the Chromium DevTools Protocol');
        await openHome(page, 1920, 945);
        const client = await page.context().newCDPSession(page);
        const handle = grip(page);
        for (const type of ['touch', 'pen']) {
            const start = (await sample(page)).width;
            const box = await handle.boundingBox(), x = box.x + box.width / 2, y = box.y + box.height / 2;
            if (type === 'touch') {
                await client.send('Input.dispatchTouchEvent', {type: 'touchStart', touchPoints: [{x, y}]});
                await client.send('Input.dispatchTouchEvent', {type: 'touchMove', touchPoints: [{x: x - 48, y}]});
                await client.send('Input.dispatchTouchEvent', {type: 'touchEnd', touchPoints: []});
            } else {
                for (const [action, offset, buttons] of [['mousePressed', 0, 1], ['mouseMoved', 48, 1], ['mouseReleased', 48, 0]]) {
                    await client.send('Input.dispatchMouseEvent', {type: action, x: x - offset, y,
                        pointerType: 'pen', button: 'left', buttons});
                }
            }
            near((await sample(page)).width, start + 48);
            near(Number(await page.evaluate(k => localStorage.getItem(k), key)), start + 48);
        }
    });
});

test.describe('MLP-517 admin chat at Windows 150% display scale', () => {
    test.use({deviceScaleFactor: 1.5});

    const normal = {width: 1707, height: 830};
    const fullscreen = {width: 1707, height: 960};
    const pinned = '#chat-pinned-banner';

    test.beforeEach(async ({page}) => {
        const login = await page.request.get(origin + '/login.php');
        const csrf = (await login.text()).match(/name="csrf-token" content="([^"]+)"/)[1];
        const response = await page.request.post(origin + '/api.php', {form: {
            action: 'login', username: 'synthetic487admin', password: 'Synthetic487!OnlyLocal', csrf_token: csrf,
        }});
        expect((await response.json()).success).toBe(true);
        const options = [{id: 1, text: '30 декабря вечером', image_url: '/assets/img/default-avatar.png', percent: 100, votes: 12},
            {id: 2, text: 'После новогодних праздников', percent: 0, votes: 0}];
        await page.route(origin + '/api.php', route => {
            const form = new URLSearchParams(route.request().postData());
            if (form.get('action') === 'get_pinned') return route.fulfill({json: {success: true, data: {
                pinned: {id: 517, username: 'Северный Ветер', message: '[[poll:517]]'},
            }}});
            if (form.get('action') === 'get_poll' && form.get('poll_id') === '517') {
                return route.fulfill({json: {success: true, data: {
                    poll: {id: 517, status: 'open', question: 'Когда проведём праздничный вечер?', options},
                    results: {total_voters: 12, options},
                }}});
            }
            return route.fallback();
        });
        await openHome(page, normal.width, normal.height);
        await expect(page.locator(pinned + ' .poll-option')).toHaveCount(2);
        await expect(page.locator(pinned + ' .pinned-unpin')).toBeVisible();
        await expect(page.locator('.site-nav-stream')).toContainText('Админка');
    });

    test('drag, reload and return from a taller browser window', async ({page}) => {
        const initial = await sample(page);
        const checkStop = async () => {
            const state = await sample(page);
            expect(state.min).toBeGreaterThanOrEqual(320);
            expect(state.width).toBeGreaterThanOrEqual(320);
            near(state.width, state.min, 'rendered minimum');
            near(state.width, state.now, 'announced width');
            return state;
        };
        expect(await page.evaluate(() => devicePixelRatio)).toBe(1.5);
        await drag(page, 1600);
        const short = await checkStop();
        await page.setViewportSize(fullscreen);
        await drag(page, 1600);
        const tall = await checkStop();
        expect(tall.min).toBe(376);
        expect(await page.evaluate(k => Number(localStorage.getItem(k)), key)).toBe(376);
        await page.reload();
        await expect(page.locator(pinned + ' .poll-card')).toBeVisible();
        await checkStop();
        await page.setViewportSize(normal);
        await expect.poll(async () => (await sample(page)).min).toBe(short.min);
        await checkStop();
        await page.setViewportSize(fullscreen);
        await expect.poll(async () => (await sample(page)).width).toBe(tall.width);
        await page.evaluate(() => window.applyFontScale(150));
        await checkStop();
        console.log('MLP-517 CSS px', {initial: initial.width, normal: short.width, fullscreen: tall.width,
            video: tall.column});
    });

    test.describe('2560 CSS pixel viewport', () => {
        test.use({deviceScaleFactor: 1});
        test('clamps an old saved width at both browser heights', async ({page}) => {
            await page.setViewportSize({width: 2560, height: 1440});
            const initial = await sample(page);
            await page.evaluate(k => localStorage.setItem(k, '212'), key);
            await page.setViewportSize({width: 2560, height: 1356});
            await page.reload();
            await expect(page.locator(pinned + ' .poll-card')).toBeVisible();
            const short = await sample(page);
            near(short.width, short.min, 'restored at normal height');
            expect(short.min).toBeGreaterThan(320);
            await page.setViewportSize({width: 2560, height: 1440});
            await expect.poll(async () => (await sample(page)).width).toBe(initial.width);
            await page.setViewportSize({width: 2560, height: 1356});
            await expect.poll(async () => (await sample(page)).width).toBe(short.width);
        });
    });

    test('assigned width survives row shrink before the next measurement', async ({page}) => {
        await drag(page, -100);
        await sample(page);
        // Read layout during resize, before the pending ResizeObserver fit.
        await page.evaluate(() => {
            window.addEventListener('resize', () => {
                const chat = document.getElementById('chat');
                window.firstChatResize = {width: chat.getBoundingClientRect().width,
                    selected: parseFloat(getComputedStyle(chat).getPropertyValue('--chat-column-width'))};
            }, {once: true});
        });
        await page.setViewportSize({width: 1600, height: 830});
        await page.waitForFunction(() => window.firstChatResize);
        const {width, selected} = await page.evaluate(() => window.firstChatResize);
        near(width, selected, 'before ResizeObserver');
        const fitted = await sample(page);
        near(fitted.width, fitted.now, 'after ResizeObserver');
    });

    test('pinned poll wraps words and contains unbroken text at 320 px', async ({page, browserName}) => {
        await page.setViewportSize({width: 1440, height: 900});
        await drag(page, 1400);
        await expect.poll(async () => (await sample(page)).width).toBe(320);
        const banner = page.locator(pinned);
        // Measure each word with a Range. A split word occupies multiple lines.
        const split = await banner.evaluate(el => {
            const broken = [];
            for (const field of el.querySelectorAll('.pinned-author, .poll-question, .poll-option-text')) {
                const node = field.firstChild;
                for (const match of node.textContent.matchAll(/\S+/g)) {
                    const range = document.createRange();
                    range.setStart(node, match.index);
                    range.setEnd(node, match.index + match[0].length);
                    if (range.getClientRects().length > 1) broken.push(match[0]);
                }
            }
            return broken;
        });
        expect(split).toEqual([]);
        if (process.env.MLP517_SCREENSHOTS) {
            await page.locator('#chat').screenshot({path: path.join(process.env.MLP517_SCREENSHOTS, browserName + '-320.png')});
        }
        for (const selector of ['.pinned-author', '.poll-question', '.poll-option-text']) {
            const overflow = await banner.locator(selector).first().evaluate(el => {
                el.textContent = 'Неразрывноеслово'.repeat(10);
                const range = document.createRange();
                range.selectNodeContents(el);
                const bounds = el.getBoundingClientRect();
                return [...range.getClientRects()].some(rect => rect.right > bounds.right + 1 || rect.left < bounds.left - 1);
            });
            expect(overflow, selector).toBe(false);
        }
    });
});
