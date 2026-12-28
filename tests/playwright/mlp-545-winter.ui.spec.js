const {dashboard} = require('./dashboard-pages');
const {test, expect} = require('@playwright/test');
const path = require('node:path');

// Disposable PHP copy only. clock545 substitutes the DateTimeImmutable argument
// in the lab header, never in the deployed application. See MLP-545.tests.md.
const base = process.env.MLP545_URL;
test.skip(!base, 'Set MLP545_URL to the isolated winter fixture');
if (base && !/^http:\/\/127\.0\.0\.1:\d+$/.test(base)) throw Error('Loopback required');
test.use({serviceWorkers: 'block'});
const winter = '/?clock545=2026-12-31';
const shots = path.resolve(__dirname, '../../docs/tests/MLP-545');
const snow = page => page.locator('canvas.site-snow');
const pressed = (page, value) => page.locator('[data-snow-choice="' + value + '"][aria-pressed="true"]');

test.beforeEach(async ({context}) => {
    await context.routeWebSocket('**/*', socket => socket.close());
    await context.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== base || url.pathname === '/chat_stream.php') return route.abort();
        if (url.pathname.startsWith('/live/')) return route.fulfill({status: 404});
        return route.continue();
    });
});

async function visit(page, url = winter) {
    await page.goto(base + url, {waitUntil: 'domcontentloaded'});
    const consent = page.locator('[data-privacy-necessary]').first();
    if (await page.evaluate(() => !window.privacyChoices.decided) && await consent.count()) {
        await consent.click();
        await expect(page.locator('#privacy-panel')).toBeHidden();
    }
    await page.evaluate(() => document.fonts.ready);
    if (url === winter) {
        await expect(page.locator('.player-container:not([data-await-header])')).toBeVisible();
    }
}

async function login(page, admin = false) {
    const html = await (await page.request.get(base + '/login.php')).text();
    const csrf = html.match(/name="csrf-token" content="([^"]+)"/)[1];
    const result = await page.request.post(base + '/api.php', {form: {action: 'login', csrf_token: csrf,
        username: admin ? 'synthetic487admin' : 'synthetic487', password: 'Synthetic487!OnlyLocal'}});
    expect((await result.json()).success).toBe(true);
}

async function choose(page, value) {
    const header = page.locator('[data-theme-toggle]');
    const toggle = await header.isVisible() ? header : page.locator('#chat-menu-btn');
    await toggle.click();
    await expect(page.locator('.snow-choices:visible')).toBeVisible();
    await page.locator('[data-snow-choice="' + value + '"]:visible').click();
    await expect(pressed(page, value)).toHaveCount(2);
    expect(await page.evaluate(() => localStorage.getItem('mlp.snow'))).toBe(value);
}

async function pixels(page, selector = '.video-stage') {
    return snow(page).evaluate((c, selector) => {
        const box = document.querySelector(selector).getBoundingClientRect();
        const {width, height} = c;
        const data = c.getContext('2d').getImageData(0, 0, width, height).data;
        let inside = 0, outside = 0;
        for (let i = 3; i < data.length; i += 4) {
            if (!data[i]) continue;
            const x = ((i >> 2) % width) * c.clientWidth / width;
            const y = Math.floor((i >> 2) / width) * c.clientHeight / height;
            if (x >= box.left && x < box.right && y >= box.top && y < box.bottom) inside++;
            else outside++;
        }
        return {inside: inside > 0, outside: outside > 0};
    }, selector);
}

for (const [width, height, colorScheme] of [[1920,945,'dark'], [1366,633,'light'], [390,844,'light']]) {
    test('guest, clip, menus and storage ' + width, async ({page, context, browserName}) => {
        await page.setViewportSize({width, height});
        await page.emulateMedia({colorScheme});
        await visit(page);
        await expect(pressed(page, 'outside')).toHaveCount(2);
        await expect(snow(page)).toHaveCSS('pointer-events', 'none');
        await expect(snow(page)).toHaveAttribute('aria-hidden', 'true');
        await expect.poll(() => pixels(page)).toEqual({inside:true, outside:true});
        const other = await context.newPage();
        await visit(other);
        await choose(page, 'all');
        await expect(pressed(other, 'all')).toHaveCount(2);
        await expect.poll(async () => (await pixels(page)).inside).toBe(true);
        if (browserName === 'chromium') {
            await page.screenshot({path:path.join(shots, width + '-home.png')});
            await page.locator(width === 390 ? '[data-theme-toggle]' : '#chat-menu-btn').click();
            await expect(page.locator('.snow-choices:visible')).toBeVisible();
            await page.screenshot({path:path.join(shots, width + '-menu.png')});
            await page.keyboard.press('Escape');
        }
        await page.reload({waitUntil:'domcontentloaded'});
        await expect(pressed(page, 'all')).toHaveCount(2);
        await choose(page, 'outside');
        await page.locator('.video-content').evaluate(el => el.classList.remove('self-hosted-offline'));
        await expect.poll(() => pixels(page)).toEqual({inside:false, outside:true});
        await page.setViewportSize({width:390, height:650});
        await page.evaluate(() => {
            document.body.style.overflow = 'auto';
            document.body.style.height = '1600px';
            window.scrollTo(0, 65);
        });
        await expect.poll(() => page.evaluate(() => scrollY)).toBeGreaterThan(0);
        await expect.poll(() => pixels(page)).toEqual({inside:false, outside:true});
        await page.locator('.video-content').evaluate(el => el.classList.add('self-hosted-offline'));
        await expect.poll(() => pixels(page)).toEqual({inside:true, outside:true});
        await choose(other, 'off');
        await expect(snow(page)).toHaveCount(0);
        await expect(pressed(page, 'off')).toHaveCount(2);
    });
}

test('participant, motion override and visibility lifecycle', async ({page}) => {
    await login(page);
    await page.emulateMedia({reducedMotion:'reduce'});
    await visit(page);
    await expect(pressed(page, 'off')).toHaveCount(2);
    await expect(snow(page)).toHaveCount(0);
    await choose(page, 'all');
    await expect(snow(page)).toBeVisible();
    await page.locator('#chat-confirmation-overlay').evaluate(el => el.style.display = 'flex');
    await expect(page.locator('#chat-confirmation-overlay')).toBeVisible();
    await expect.poll(() => pixels(page, '#chat-confirmation-overlay')).toEqual({inside:false, outside:true});
    await page.locator('#chat-confirmation-overlay').evaluate(el => el.style.display = 'none');
    await page.locator('#chat-menu-btn').click();
    await page.locator('#chat-search-btn').click();
    await expect(page.locator('#chat-search-overlay')).toBeVisible();
    for (const hidden of [true, false]) {
        await page.evaluate(value => {
            Object.defineProperty(document, 'hidden', {value, configurable:true});
            document.dispatchEvent(new Event('visibilitychange'));
        }, hidden);
        await expect(snow(page)).toHaveCount(hidden ? 0 : 1);
    }
});

for (const pseudo of [false, true]) {
    test('TV canvas follows stage, pseudo=' + pseudo, async ({page, browserName}) => {
        if (pseudo) await page.addInitScript(() => {
            Object.defineProperty(Element.prototype, 'requestFullscreen', {value:undefined});
            const match = window.matchMedia.bind(window);
            window.matchMedia = q => q === '(pointer: coarse)' ? {matches:true} : match(q);
            Object.defineProperty(screen, 'width', {value:390});
        });
        await visit(page);
        await choose(page, 'all');
        const stage = page.locator('.video-stage');
        const button = stage.locator('.stream-fullscreen');
        await button.click();
        await expect(stage).toHaveClass(/tv-active/);
        expect(await stage.evaluate(s => document.fullscreenElement === s)).toBe(!pseudo);
        await expect(stage.locator('.site-snow')).toBeVisible();
        await expect.poll(async () => (await pixels(page)).inside).toBe(true);
        if (browserName === 'chromium') await page.screenshot({path:path.join(shots, 'tv-' + pseudo + '.png')});
        await button.press('Space');
        await expect(page.locator('body > .site-snow')).toBeVisible();
        await choose(page, 'outside');
        await button.press('Space');
        await expect(stage).toHaveClass(/tv-active/);
        await expect(stage.locator('.site-snow')).toBeVisible();
        const player = stage.locator('.video-content');
        await player.evaluate(el => el.classList.remove('self-hosted-offline'));
        await expect(snow(page)).toHaveCount(0);
        await player.evaluate(el => el.classList.add('self-hosted-offline'));
        await expect(stage.locator('.site-snow')).toBeVisible();
    });
}

test('season exclusion and admin-only preview', async ({page}) => {
    const requests = [];
    page.on('request', r => { if (/\/snow\.(js|css)/.test(r.url())) requests.push(r.url()); });
    for (const url of ['/?winter=1', '/chat_popup.php?clock545=2026-12-31']) {
        await visit(page, url);
        await expect(page.locator('[data-snow-choice],.site-snow')).toHaveCount(0);
    }
    await login(page);
    await visit(page, '/?winter=1');
    await expect(snow(page)).toHaveCount(0);
    await page.context().clearCookies();
    await login(page, true);
    await visit(page, dashboard('events', {clock545:'2026-12-31'}));
    await expect(page.locator('[data-snow-choice],.site-snow')).toHaveCount(0);
    expect(requests).toEqual([]);
    await visit(page, '/?winter=1');
    await expect(snow(page)).toBeVisible();
});

test('iframe is excluded even with an offline placeholder', async ({page}) => {
    await visit(page);
    await page.locator('.video-content').evaluate(el => el.append(document.createElement('iframe')));
    await expect.poll(() => pixels(page)).toEqual({inside:false, outside:true});
});

test('sprite depth, rotation, density and live theme change', async ({page}) => {
    await page.setViewportSize({width:1920, height:945});
    await page.emulateMedia({colorScheme:'dark'});
    await page.addInitScript(() => {
        const proto = CanvasRenderingContext2D.prototype;
        const draw = proto.drawImage;
        const sprites = new Set();
        const clear = proto.clearRect;
        window.sample = {};
        proto.clearRect = function (x, y, width, height) {
            if (this.canvas.classList.contains('site-snow') && x === 0 && y === 0) {
                window.sample.layers = [0, 0, 0];
            }
            return clear.apply(this, arguments);
        };
        proto.drawImage = function (image, x, y, w, h) {
            if (this.canvas.classList.contains('site-snow')) {
                sprites.add(image);
                window.sample.layers[w < 5 ? 0 : w < 10 ? 1 : 2]++;
                if (w >= 10) {
                    const m = this.getTransform();
                    const key = document.documentElement.dataset.theme;
                    const sample = window.sample[key] ??= {angles:[], sizes:[], source:image};
                    if (sample.angles.length < 40) {
                        sample.angles.push(Math.atan2(m.b, m.a));
                        sample.sizes.push(w);
                    }
                    window.sample.count = sprites.size;
                }
            }
            return draw.apply(this, arguments);
        };
    });
    await visit(page);
    for (const theme of ['luna','celestia']) {
        if (theme === 'celestia') await page.emulateMedia({colorScheme:'light'});
        await expect.poll(() => page.evaluate(t => window.sample[t]?.angles.length, theme)).toBe(40);
        const result = await page.evaluate(t => {
            const {angles, sizes, source} = window.sample[t];
            const pixel = source.getContext('2d').getImageData(source.width >> 1, source.height >> 1, 1, 1).data;
            return {layers:window.sample.layers, angles:new Set(angles).size, count:window.sample.count, min:Math.min(...sizes),
                max:Math.max(...sizes), blue:pixel[2] - pixel[0]};
        }, theme);
        const [far, middle, near] = result.layers;
        expect(far + middle + near).toBe(90);
        expect(Math.abs(far / 90 - 0.65)).toBeLessThan(0.01);
        expect(Math.abs(middle / 90 - 0.25)).toBeLessThan(0.01);
        expect(near).toBe(9);
        expect(result.angles).toBeGreaterThan(10);
        expect(result.count).toBeGreaterThanOrEqual(theme === 'luna' ? 4 : 8);
        expect(result.min).toBeGreaterThanOrEqual(10);
        expect(result.max).toBeLessThanOrEqual(18);
        if (theme === 'luna') expect(result.blue).toBeLessThan(25);
        else expect(result.blue).toBeGreaterThan(40);
    }
});

for (const width of [1920,390]) {
    test('outside, offline and local HLS ' + width, async ({page, browserName}) => {
        await page.setViewportSize({width,height:width === 390 ? 844 : 945});
        await visit(page);
        const player = page.locator('.video-content');
        for (const live of [false,true]) {
            if (live) {
                await page.route('**/live/**', route => {
                    const file = path.basename(new URL(route.request().url()).pathname);
                    if (!/^[\w-]+\.(m3u8|mp4|m4s)$/.test(file)) return route.abort();
                    return route.fulfill({path:path.join(__dirname,'../fixtures/self-hosted-hls',file),
                        contentType:file.endsWith('.m3u8') ? 'application/vnd.apple.mpegurl' : 'video/mp4'});
                });
                await page.locator('[data-stream-retry]').click();
                await expect.poll(() => page.locator('video').evaluate(v => v.readyState)).toBeGreaterThanOrEqual(2);
            }
            for (const colorScheme of ['dark','light']) {
                await page.emulateMedia({colorScheme});
                await expect(page.locator('html')).toHaveAttribute('data-theme',colorScheme === 'dark' ? 'luna' : 'celestia');
                await expect.poll(() => player.evaluate(el => el.classList.contains('self-hosted-offline'))).toBe(!live);
                await expect.poll(() => pixels(page)).toEqual({inside:!live, outside:true});
                if (browserName === 'chromium') {
                    await page.screenshot({path:path.join(shots, width + '-' + colorScheme + (live ? '-live' : '-idle') + '.png')});
                }
            }
        }
        if (width === 1920) {
            await choose(page, 'all');
            const stage = page.locator('.video-stage');
            await stage.locator('.stream-fullscreen').press('Space');
            await expect(stage.locator('.site-snow')).toBeVisible();
            await expect.poll(async () => (await pixels(page)).inside).toBe(true);
            await expect(player).not.toHaveClass(/self-hosted-offline/);
            if (browserName === 'chromium') {
                await page.screenshot({path:path.join(shots, 'tv-live-all.png')});
            }
        }
    });
}
