const {test, expect} = require('@playwright/test');
const path = require('node:path');

const root = path.resolve(__dirname, '../..');
const origin = 'http://127.0.0.1:8526';
const core = '/src/Components/Chat/assets/chat-core';
const assets = new Set([core + '.js', core + '.css', '/assets/css/main.css',
    '/assets/js/jquery.min.js', '/assets/img/default-avatar.png']);

test.use({serviceWorkers: 'block', launchOptions: {ignoreDefaultArgs: ['--hide-scrollbars']}});

async function openChat(page, {long, right, classic, height = 360}) {
    const history = Array.from({length: 19}, (_, i) => ({
        id: i + 1, user_id: 23, username: 'Автор', message: 'Строка ' + (i + 1),
        created_at: '2026-12-12T12:00:00Z',
    }));
    const lastLine = right ? 'Да' : 'Уже начинается трансляция';
    history[18].message = (long ? 'Продолжение сообщения '.repeat(16) + '<br>' : '') + lastLine;
    const votes = [];
    const html = `<!doctype html><html lang="ru"><meta charset="utf-8">
        <link rel="stylesheet" href="/assets/css/main.css"><link rel="stylesheet" href="${core}.css">
        <style>
          #chat {position:absolute; right:0; bottom:0; height:${height}px; width:min(499px,100vw); display:flex; flex-direction:column}
          ${classic ? '#chat-messages {scrollbar-width:auto;scrollbar-color:auto} #chat-messages::-webkit-scrollbar {width:17px} #chat-messages::-webkit-scrollbar-thumb {background:#888}' : ''}
        </style>
        <div id="chat" class="chat-container"><div id="chat-messages" class="chat-messages"></div></div>
        <script>window.currentUserId=21; window.escapeHtml=String;</script>
        <script src="/assets/js/jquery.min.js"></script><script src="${core}.js"></script></html>`;
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname === '/') return route.fulfill({contentType: 'text/html', body: html});
        if (assets.has(url.pathname)) return route.fulfill({path: path.join(root, url.pathname)});
        if (url.pathname === '/api.php') {
            const fields = new URLSearchParams(route.request().postData());
            const action = fields.get('action');
            let data = {pinned: null};
            if (action === 'get_messages') data = {messages: history};
            if (action === 'toggle_reaction') {
                votes.push([fields.get('message_id'), fields.get('reaction')]);
                data = {action: 'added', reactions: {[fields.get('reaction')]: 1}};
            }
            return route.fulfill({json: {success: true, data}});
        }
        return route.fulfill({status: 204});
    });
    await page.goto(origin);
    await expect(page.locator('.chat-message')).toHaveCount(history.length);
    return votes;
}

async function centre(locator) {
    const box = await locator.boundingBox();
    return {x: box.x + box.width / 2, y: box.y + box.height / 2};
}

// Include the synchronous insertion, before subsequent JS can correct its position,
// as well as mutation delivery and every rendered frame during the fade.
function recordGeometry(feed) {
    const row = feed.lastElementChild;
    const read = () => {
        const {top, right, bottom, left} = row.getBoundingClientRect();
        return [feed.scrollTop, feed.scrollHeight, top, right, bottom, left];
    };
    const before = read();
    const delta = Array(before.length).fill(0);
    const sample = () => {
        read().forEach((value, i) => { delta[i] = Math.max(delta[i], Math.abs(value - before[i])); });
    };
    const append = Node.prototype.appendChild;
    Node.prototype.appendChild = function (node) {
        const result = append.call(this, node);
        if (row.contains(this)) sample();
        return result;
    };
    const observer = new MutationObserver(sample);
    observer.observe(row, {subtree: true, childList: true});
    let frame;
    function tick() { sample(); frame = requestAnimationFrame(tick); }
    tick();
    window.finishGeometry = () => {
        cancelAnimationFrame(frame);
        observer.disconnect();
        Node.prototype.appendChild = append;
        sample();
        return delta;
    };
}

for (const classic of [false, true]) test.describe(classic ? 'classic scrollbar' : 'native scrollbar', () => {
    if (classic) {
        test.skip(({browserName}) => browserName !== 'chromium', 'Chromium classic scrollbar');
    }
    for (const [width, height] of [[1920, 945], [390, 844]]) {
        for (const long of [false, true]) for (const right of [false, true]) {
            test(`MLP-526 ${width}×${height} ${long ? 'long' : 'short'} row opens ${right ? 'right' : 'left'}`, async ({page}) => {
                await page.setViewportSize({width, height});
                const votes = await openChat(page, {long, right, classic});
                const feed = page.locator('#chat-messages');
                const last = feed.locator('[data-id="19"]');
                const button = last.locator('.add-reaction-btn');
                const picker = last.locator('.reaction-picker');
                await expect.poll(() => feed.evaluate(el => el.scrollHeight - el.scrollTop - el.clientHeight)).toBeLessThanOrEqual(1);
                expect(await feed.evaluate(el => el.scrollTop)).toBeGreaterThan(0);
                if (classic) expect(await feed.evaluate(el => el.offsetWidth - el.clientWidth - el.clientLeft * 2)).toBe(17);
                const anchor = await button.boundingBox(), bounds = await feed.boundingBox();
                expect(anchor.x - bounds.x < 220).toBe(right);
                await feed.evaluate(recordGeometry);
                const start = await centre(button);
                await page.mouse.move(start.x, start.y);
                await expect(picker).toHaveCSS('opacity', '1');
                const rect = await picker.boundingBox();
                expect(rect.y + rect.height).toBeLessThanOrEqual(anchor.y + 1);
                expect(rect.x + rect.width / 2 > start.x).toBe(right);
                expect(rect.x).toBeGreaterThanOrEqual(bounds.x - 1);
                expect(rect.x + rect.width).toBeLessThanOrEqual(bounds.x + bounds.width + 1);
                await page.mouse.move(1, 1);
                await expect(picker).toHaveCount(0);
                await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
                const delta = await page.evaluate(() => window.finishGeometry());
                test.info().annotations.push({type: 'maxGeometryDelta', description: String(Math.max(...delta))});
                expect(Math.max(...delta), 'Δ scrollTop, scrollHeight, top, right, bottom, left: ' + delta).toBeLessThanOrEqual(1);

                // From the far edge of the trigger, cross diagonally toward the far
                // option in the last (nearest) row. Use physical hit testing before voting.
                const edge = {x: right ? anchor.x + 5 : anchor.x + anchor.width - 5, y: anchor.y + anchor.height - 5};
                expect(await button.evaluate((el, p) => el.contains(document.elementFromPoint(p.x, p.y)), edge)).toBe(true);
                await page.mouse.move(edge.x, edge.y);
                await expect(picker).toBeVisible();
                const choice = await picker.locator('.reaction-picker-item').evaluateAll((items, right) => {
                    const boxes = items.map(el => ({type: el.dataset.reaction, ...el.getBoundingClientRect().toJSON()}));
                    const lastY = Math.max(...boxes.map(box => box.y));
                    const lastRow = boxes.filter(box => box.y === lastY);
                    return right ? lastRow.at(-1) : lastRow[0];
                }, right);
                const x = choice.x + choice.width / 2, y = choice.y + choice.height / 2;
                await page.mouse.move(x, y, {steps: 24});
                expect(await page.evaluate(({x, y}) => document.elementFromPoint(x, y)?.dataset.reaction, {x, y})).toBe(choice.type);
                await page.mouse.click(x, y);
                await expect(last.locator('.reaction-item.active')).toHaveAttribute('data-reaction', choice.type);
                expect(votes).toEqual([['19', choice.type]]);
            });
        }
    }
});

test('MLP-526 first visible row opens downward in a short feed and all choices are reachable', async ({page}) => {
    await openChat(page, {height: 144, right: true});
    const feed = page.locator('#chat-messages');
    await feed.evaluate(el => { el.scrollTop = 0; });
    const button = feed.locator('[data-id="1"] .add-reaction-btn');
    const picker = button.locator('.reaction-picker');
    const anchor = await button.boundingBox();
    await page.mouse.move(anchor.x + anchor.width / 2, anchor.y + anchor.height / 2);
    await expect(picker).toHaveCSS('opacity', '1');
    const rect = await picker.boundingBox(), bounds = await feed.boundingBox();
    expect(rect.y).toBeGreaterThanOrEqual(anchor.y + anchor.height - 1);
    expect(rect.y + rect.height).toBeLessThanOrEqual(bounds.y + bounds.height + 1);
    for (const item of await picker.locator('.reaction-picker-item').all()) {
        await item.scrollIntoViewIfNeeded();
        const point = await centre(item);
        expect(await item.evaluate((el, p) => el.contains(document.elementFromPoint(p.x, p.y)), point)).toBe(true);
    }
    expect(await feed.evaluate(el => el.scrollTop)).toBeLessThanOrEqual(1);
});

test('MLP-526 picker mutations are ignored and a new message in the same batch keeps the end', async ({page}) => {
    await openChat(page, {right: true});
    const feed = page.locator('#chat-messages');
    await expect.poll(() => feed.evaluate(el => el.scrollHeight - el.scrollTop - el.clientHeight)).toBeLessThanOrEqual(1);
    const result = await feed.evaluate(async el => {
        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        const top = Object.getOwnPropertyDescriptor(Element.prototype, 'scrollTop');
        let writes = 0;
        Object.defineProperty(el, 'scrollTop', {configurable: true, get() { return top.get.call(this); },
            set(value) { writes++; top.set.call(this, value); }});
        try {
            const button = el.lastElementChild.querySelector('.add-reaction-btn');
            button.dispatchEvent(new KeyboardEvent('keydown', {key:'Enter', bubbles:true}));
            await Promise.resolve(); // Deliver the mutation observer before the next resize/frame.
            const picker = button.querySelector('.reaction-picker');
            picker.append(document.createTextNode(''));
            await Promise.resolve();
            const pickerWrites = writes;
            document.dispatchEvent(new KeyboardEvent('keydown', {key:'Escape', bubbles:true}));
            const row = document.createElement('div');
            row.className = 'chat-message';
            row.textContent = 'Новое сообщение';
            el.append(row);
            await Promise.resolve();
            return {pickerWrites, mixedWrites: writes - pickerWrites, gap: el.scrollHeight - el.clientHeight - el.scrollTop};
        } finally { delete el.scrollTop; }
    });
    expect(result.pickerWrites).toBe(0);
    expect(result.mixedWrites).toBeGreaterThan(0);
    expect(result.gap).toBeLessThanOrEqual(1);
});

test('MLP-526 keyboard takes over a picker while the mouse is between the trigger and the options', async ({page}) => {
    const votes = await openChat(page, {right: true});
    const button = page.locator('[data-id="19"] .add-reaction-btn');
    const picker = button.locator('.reaction-picker');
    await button.focus();
    const start = await centre(button);
    await page.mouse.move(start.x, start.y);
    await expect(picker).toHaveCSS('opacity', '1');
    const grid = await picker.boundingBox();
    const transit = {x: grid.x + grid.width / 2, y: start.y};
    await page.mouse.move(transit.x, transit.y, {steps: 12});
    expect(await button.evaluate((el, p) => el.contains(document.elementFromPoint(p.x, p.y)), transit)).toBe(false);
    await expect(picker).toBeVisible();
    await page.keyboard.press('Space');
    await page.mouse.move(1, 1);
    await expect(picker).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(picker).toHaveCount(0);
    await expect(button).toBeFocused();
    expect(votes).toEqual([]);
});
