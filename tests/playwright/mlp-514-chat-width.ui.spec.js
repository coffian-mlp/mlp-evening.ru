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
