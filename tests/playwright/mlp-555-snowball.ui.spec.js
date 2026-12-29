const {test, expect} = require('@playwright/test');
const {execFileSync} = require('node:child_process');
const path = require('node:path');

const origin = 'http://127.0.0.1:8555';
const root = path.resolve(__dirname, '../..');
const shots = path.join(root, 'docs/tests/MLP-555');
const chat = '/src/Components/Chat';
const target = '.chat-message[data-user-id="23"]';
const flight = '.snowball-flight';
const message = (id, user = 22) => ({
    type: 'message', id, user_id: user, username: user === 23 ? 'Листопад' : 'Север',
    message: 'Строка ' + id, created_at: '2026-12-29T09:00:00Z',
});
const snowball = (id, user = 23) => ({
    ...message(id, 2), username: 'Лира', snowball: {target: user},
    message: 'Лови снежок, <span class="md-mention" data-mention-user-id="' + user + '">@Листопад</span>!',
});

test.use({serviceWorkers: 'block', viewport: {width: 1366, height: 900}});

// Изолируем только транспорт. Обе страницы используют настоящие шаблоны и ядро чата.
async function openChat(page, mode = 'embedded', scale = 100) {
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    page.on('console', m => { if (['error', 'warning'].includes(m.type())) errors.push(m.text()); });
    const popup = mode === 'popup';
    const template = execFileSync('php', [path.join(__dirname, 'mlp-555-snowball-fixture.php'), mode], {encoding: 'utf8'});
    const history = Array.from({length: 40}, (_, i) => message(i + 1, [9, 26, 36, 37, 38].includes(i + 1) ? 23 : 22));
    const html = `<!doctype html><html lang="ru" data-theme="luna" style="font-size:${scale}%"><meta charset="utf-8">
        <link rel="stylesheet" href="/assets/css/fonts.css">
        <link rel="stylesheet" href="/assets/css/main.css">
        <link rel="stylesheet" href="${chat}/assets/chat-core.css">
        ${popup ? '<link rel="stylesheet" href="' + chat + '/templates/popup/style.css">' : ''}
        <link rel="stylesheet" href="/assets/css/themes.css">
        <style>#chat {width:min(100vw,500px)} body {background-color:var(--page-color)}</style>
        <body><div class="video-stage"></div>${template}
        <script src="/assets/js/jquery.min.js"></script>
        <script src="${chat}/assets/command-interactions.js"></script>
        <script src="${chat}/assets/chat-snowball.js"></script>
        <script src="${chat}/assets/chat-core.js"></script></body></html>`;
    await page.addInitScript(() => {
        window.escapeHtml = String;
        window.events = [];
        new MutationObserver(records => {
            for (const r of records) for (const node of r.addedNodes) {
                if (node.matches?.('.snowball-flight, .snowball-splash')) window.events.push(node.className);
                if (node.matches?.('.snowball-splash')) {
                    window.shaken = document.querySelector('[data-id="38"] .chat-avatar').getAnimations().length > 0;
                }
            }
        }).observe(document, {childList: true, subtree: true});
        window.EventSource = class {
            constructor() { window.publish = data => this.onmessage({data: JSON.stringify(data)}); }
            addEventListener() {}
            close() {}
        };
        window.Centrifuge = class {
            connect() {}
            on() {}
            newSubscription() {
                const listeners = {};
                window.publish = data => listeners.publication({data});
                window.recover = () => listeners.subscribed({recovered: true});
                return {on: (event, callback) => listeners[event] = callback, subscribe() {}};
            }
        };
    });
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.abort();
        if (['/', '/chat_popup.php'].includes(url.pathname)) return route.fulfill({contentType: 'text/html', body: html});
        if (url.pathname === '/assets/js/centrifuge-5.0.1.js') return route.fulfill({contentType: 'text/javascript', body: ''});
        if (/^\/(assets|src\/Components\/Chat)\/[\w./-]+\.(css|js|woff2|png)$/.test(url.pathname)) {
            return route.fulfill({path: path.join(root, url.pathname)});
        }
        if (url.pathname === '/api.php') {
            const form = new URLSearchParams(route.request().postData());
            if (form.get('action') === 'get_message_context') {
                return route.fulfill({json: {success: true, data: {messages: [message(1, 23), snowball(2)]}}});
            }
            const rows = history.filter(row => !form.has('before_id') || row.id < Number(form.get('before_id')));
            const data = form.get('action') === 'get_messages' ? {messages: rows.slice(-20)} : {pinned: null};
            return route.fulfill({json: {success: true, data}});
        }
        return route.fulfill({status: 204});
    });
    await page.goto(origin + (popup ? '/chat_popup.php' : '/'));
    await expect(page.locator('.chat-message')).toHaveCount(20);
    await page.evaluate(() => document.fonts.ready);
    return {errors, history};
}

async function send(page, ...rows) {
    await page.evaluate(batch => batch.forEach(row => window.publish(row)), rows);
}

async function level(page, value) {
    const count = await page.locator(target).count();
    expect(count).toBeGreaterThan(0);
    await expect(page.locator('[data-snow-level]')).toHaveCount(value ? count : 0);
    if (value) await expect(page.locator(target + '[data-snow-level="' + value + '"]')).toHaveCount(count);
    for (const part of ['.chat-avatar-wrapper', '.username']) {
        await expect(page.locator(target + ' ' + part + ' .snow-cap[aria-hidden="true"]')).toHaveCount(value ? count : 0);
    }
}

for (const mode of ['embedded', 'popup']) {
    test(mode + ' — полёт, попадание, таяние, история и повторная доставка', async ({page}) => {
        const {errors, history} = await openChat(page, mode, 150);
        const rows = page.locator(target);
        const heights = () => rows.evaluateAll(nodes => nodes.map(n => n.offsetHeight));
        const before = await heights();
        await send(page, snowball(41));
        await expect(page.locator(flight + '[data-hit="avatar"]')).toBeVisible();
        await page.waitForFunction(() => window.events.includes('snowball-splash'));
        expect(await page.evaluate(() => window.shaken)).toBe(true);
        await expect(page.locator(flight)).toHaveCount(0);
        await level(page, 4);
        expect(await heights()).toEqual(before);
        await expect(rows.last().locator('.username .snow-cap')).toHaveCSS('pointer-events', 'none');
        await send(page, snowball(41));
        expect(await page.evaluate(() => window.events.filter(e => e.includes('flight')).length)).toBe(1);

        const thaw = Array.from({length: 20}, (_, i) => message(42 + i, i === 5 ? 23 : 22));
        for (let i = 0; i < 20; i += 5) {
            await send(page, ...thaw.slice(i, i + 4));
            await level(page, 4 - i / 5);
            await send(page, thaw[i + 4]);
            await level(page, 3 - i / 5);
            if (i !== 5) continue;
            history.push(snowball(41), ...thaw.slice(0, 10));
            await page.reload();
            await expect(page.locator('.chat-message')).toHaveCount(20);
            await level(page, 2);
            const feed = page.locator('#chat-messages');
            await feed.evaluate(el => el.scrollTop = 0);
            await expect(page.locator('.chat-message')).toHaveCount(40);
            await level(page, 2);
            expect(await page.evaluate(() => window.events)).toEqual([]);
            await feed.evaluate(el => el.scrollTop = 180);
            await send(page, {...message(51), type: 'update'});
            await expect.poll(() => feed.evaluate(el => el.scrollTop)).toBe(180);
        }
        await send(page, snowball(62));
        await level(page, 4);
        expect(errors).toEqual([]);
    });

    test(mode + ' — восстановление, скрытая вкладка, настройки движения и ТВ', async ({page}) => {
        const {errors} = await openChat(page, mode);
        await page.evaluate(row => {
            if (window.recover) window.recover();
            else row.backlog = true;
            window.publish(row);
        }, snowball(41));
        await level(page, 4);
        await page.evaluate(() => localStorage.setItem('mlp.snow', 'off'));
        await send(page, snowball(42));
        await level(page, 4);
        await page.evaluate(() => localStorage.removeItem('mlp.snow'));
        await page.emulateMedia({reducedMotion: 'reduce'});
        await send(page, snowball(43));
        await level(page, 4);
        await page.emulateMedia({reducedMotion: 'no-preference'});
        await page.evaluate(() => {
            Object.defineProperty(document, 'hidden', {configurable: true, value: true});
            Object.defineProperty(document, 'visibilityState', {configurable: true, value: 'hidden'});
        });
        await send(page, snowball(44));
        await level(page, 4);
        await page.evaluate(() => {
            delete document.hidden;
            delete document.visibilityState;
            const stage = document.querySelector('.video-stage');
            stage.classList.add('tv-active');
            stage.append(document.querySelector('#chat'));
            stage.dispatchEvent(new Event('mlp:tv-mode', {bubbles: true}));
        });
        await send(page, snowball(45));
        await expect(page.locator('[data-id="45"] .chat-text')).toContainText('Лови снежок');
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        await expect(page.locator('.snow-cap').first()).toHaveCSS('display', 'none');
        expect(await page.evaluate(() => window.events)).toEqual([]);
        expect(errors).toEqual([]);
    });
}

test('Переход к старой цитате не возвращает растаявший снег', async ({page}) => {
    const {errors} = await openChat(page);
    await page.evaluate(() => {
        const link = document.createElement('button');
        link.className = 'quote-link-btn';
        link.dataset.targetId = '1';
        document.body.append(link);
        link.click();
    });
    await expect(page.locator('#return-to-present-btn')).toBeVisible();
    await expect(page.locator('[data-id="2"]')).toHaveCount(1);
    await level(page, 0);
    expect(await page.evaluate(() => window.events)).toEqual([]);
    expect(errors).toEqual([]);
});

test('Аватарка за экраном, максимум три полёта, прокрутка при чтении истории', async ({page}) => {
    const {errors} = await openChat(page);
    await send(page, message(21, 24), message(22, 25),
        {...message(39), message: '[[snowball:23]]'},
        {...message(40), snowball: {target: '23"] #chat'}});
    await expect(page.locator('[data-id="39"] .chat-text')).toContainText('[[snowball:23]]');
    await level(page, 0);
    await expect(page.locator('[data-id="21"] .chat-avatar')).not.toBeInViewport();
    await send(page, snowball(41, 24));
    await expect(page.locator(flight + '[data-hit="mention"]')).toBeVisible();
    await expect(page.locator('[data-id="21"]')).toHaveAttribute('data-snow-level', '4');
    await send(page, snowball(42), snowball(43), snowball(44), snowball(45, 25));
    await expect(page.locator(flight)).toHaveCount(3);
    await expect(page.locator('[data-id="22"]')).toHaveAttribute('data-snow-level', '4');
    await expect(page.locator(flight)).toHaveCount(0);
    expect(await page.evaluate(() => window.events.filter(e => e.includes('flight')).length)).toBe(4);
    const feed = page.locator('#chat-messages');
    await feed.evaluate(el => el.scrollTop = 310);
    const offset = () => page.locator('[data-id="26"]').evaluate(row => row.getBoundingClientRect().top);
    const top = await offset();
    await send(page, ...Array.from({length: 20}, (_, i) => message(46 + i)));
    await level(page, 0);
    expect(await offset()).toBe(top);
    await send(page, snowball(66));
    await level(page, 4);
    expect(await offset()).toBe(top);
    expect(errors).toEqual([]);
});

test('Траектория от Лиры до последней видимой аватарки', async ({page, browserName}) => {
    const {errors} = await openChat(page);
    const duration = await page.evaluate(row => {
        window.publish(row);
        const animation = document.querySelector('.snowball-flight').getAnimations()[0];
        animation.pause();
        return animation.effect.getTiming().duration;
    }, snowball(41));
    expect(duration).toBeCloseTo(900, -2);
    const center = async locator => {
        const box = await locator.boundingBox();
        return [box.x + box.width / 2, box.y + box.height / 2];
    };
    const start = await center(page.locator('[data-id="41"] .chat-avatar'));
    const end = await center(page.locator(target + ' .chat-avatar').last());
    const positions = [];
    for (const progress of [0, .25, .5, .999]) {
        await page.locator(flight).evaluate(async (el, time) => {
            const animation = el.getAnimations()[0];
            await animation.ready;
            animation.currentTime = time;
            await new Promise(resolve => requestAnimationFrame(resolve));
        }, progress * duration);
        positions.push(await center(page.locator(flight)));
        if (browserName === 'chromium') {
            await page.locator('#chat-messages').screenshot({path: path.join(shots, 'flight-' + positions.length + '.png')});
        }
    }
    for (const i of [0, 1]) {
        expect(Math.abs(positions[0][i] - start[i])).toBeLessThan(2);
        expect(Math.abs(positions[3][i] - end[i])).toBeLessThan(2);
    }
    expect(positions[2][0]).toBeGreaterThan(start[0] + 20);
    expect(errors).toEqual([]);
});

test.describe('Размеры и темы', () => {
    test.use({deviceScaleFactor: 2});
    test('Четыре степени, длинный ник и контрастные аватарки', async ({page, browserName}) => {
        const {errors} = await openChat(page, 'embedded', 150);
        const avatars = ['#fff', '#141529', '#d74974'];
        await send(page, ...avatars.map((color, i) => {
            const stripes = i === 2 ? '<path d="M0 12L40 32M6 0L40 18" stroke="#7ce" stroke-width="9"/>' : '';
            const svg = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40"><rect width="40" height="40" fill="${color}"/>${stripes}</svg>`;
            return {...message(36 + i, 23), username: i === 1 ? 'Хранитель зимнего леса' : 'Листопад',
                message: ['Уже зима!', 'Пойдём гулять?', 'Снег идёт.'][i],
                avatar_url: 'data:image/svg+xml,' + encodeURIComponent(svg)};
        }));
        await page.evaluate(() => localStorage.setItem('mlp.snow', 'off'));
        await send(page, snowball(41));
        for (let degree = 4; degree > 0; degree--) {
            await level(page, degree);
            await page.evaluate(() => Promise.all(document.getAnimations().filter(a => a.effect?.target?.matches('.snow-cap')).map(a => a.finished)));
            for (const [width, scale] of [[360, 200], [1920, 100], [390, 150], [1366, 150]]) {
                await page.setViewportSize({width, height: 960});
                const clip = await page.evaluate(async percent => {
                    document.documentElement.style.fontSize = percent + '%';
                    await document.fonts.ready;
                    const first = document.querySelector('[data-id="36"]');
                    const last = document.querySelector('[data-id="38"]');
                    const feed = document.querySelector('#chat-messages');
                    feed.scrollTop += first.getBoundingClientRect().top - feed.getBoundingClientRect().top - 10;
                    const {x, y, width} = first.getBoundingClientRect();
                    return {x: x - 9, y: y - 4, width: width + 18, height: last.getBoundingClientRect().bottom - y + 8};
                }, scale);
                const nickname = page.locator('[data-id="37"] .username');
                expect(await nickname.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
                if (width === 390) expect(await nickname.evaluate(el => el.offsetHeight / parseFloat(getComputedStyle(el).lineHeight))).toBeCloseTo(2, 1);
                if (browserName !== 'chromium' || scale !== 150) continue;
                for (const theme of ['luna', 'celestia']) {
                    await page.evaluate(name => document.documentElement.dataset.theme = name, theme);
                    await page.screenshot({clip, path: path.join(shots, `snow-${width}-${theme}-${degree}.png`)});
                }
            }
            await send(page, ...Array.from({length: 5}, (_, i) => message(42 + (4 - degree) * 5 + i)));
        }
        expect(errors).toEqual([]);
    });
});
