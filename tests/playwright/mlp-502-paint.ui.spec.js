const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');

const origin = process.env.MLP502_URL || 'http://127.0.0.1:8487';
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(origin)) throw Error('Synthetic loopback site required');
const guestViewports = [[1920, 945], [1920, 920], [1280, 630]];
const extraGeometryCases = [
    [1920, 1080], [1920, 950], [1920, 950, 125], [1920, 950, 150], [1920, 830],
    [1536, 760], [1536, 760, 125], [1536, 760, 150], [1536, 720], [1512, 860],
    [1470, 830], [1440, 760], [1366, 630], [1280, 650], [1280, 1024], [1024, 768],
    [2560, 1300], [2560, 960], [3440, 1300],
];
const median = values => [...values].sort((a, b) => a - b)[Math.floor(values.length / 2)];

function observePaint(scale) {
    // The profile bootstrap receives this value from PHP for signed-in viewers.
    window.currentUserFontScale = scale;
    localStorage.setItem('mlp.theme', 'luna');
    const rects = () => {
        const bounds = {};
        for (const selector of [
            '.video-container', '.video-stage', '.chat-container', '.video-container .header',
            '.video-container .site-logo', '.video-container .site-nav', '.video-container .site-burger-btn',
        ]) {
            const element = document.querySelector(selector);
            if (!element || !element.checkVisibility({opacityProperty: true, visibilityProperty: true})) return null;
            const {x, y, width, height} = element.getBoundingClientRect();
            if (!width || !height) return null;
            bounds[selector] = [x, y, width, height];
        }
        return bounds;
    };
    const visibleMenuItems = () => Array.from(document.querySelectorAll('.site-nav-stream .site-nav-link'))
        .filter(item => item.getClientRects().length).map(item => item.textContent.trim());
    const observation = window.homePaint = {rects, visibleMenuItems, shifts: [], first: null};
    if (PerformanceObserver.supportedEntryTypes.includes('layout-shift')) {
        new PerformanceObserver(list => {
            for (const entry of list.getEntries()) {
                if (entry.hadRecentInput) continue;
                observation.shifts.push({
                    value: entry.value,
                    sources: (entry.sources || []).map(source => source.node?.id || source.node?.className || source.node?.nodeName),
                });
            }
        }).observe({type: 'layout-shift', buffered: true});
    }
    // A task posted from rAF runs after this rendering opportunity's layout and
    // ResizeObserver delivery. Arm it in the document initialization script.
    const channel = new MessageChannel();
    channel.port1.onmessage = () => {
        const boxes = rects();
        if (!boxes) return requestAnimationFrame(() => channel.port2.postMessage(0));
        observation.first = boxes;
        observation.firstMenuItems = visibleMenuItems();
        observation.firstTime = performance.now();
        observation.fontStatus = document.fonts.status;
        channel.port1.close();
        channel.port2.close();
    };
    requestAnimationFrame(() => channel.port2.postMessage(0));
}

async function coldLoad(browser, [width, height], scale, delay = 0) {
    const context = await browser.newContext({
        viewport: {width, height}, deviceScaleFactor: width === 1280 ? 1.5 : width === 1536 ? 1.25 : 1, serviceWorkers: 'block',
    });
    try {
        const page = await context.newPage();
        await page.addInitScript(observePaint, scale);
        await page.routeWebSocket('**/*', () => {});
        await page.route('**/*', async route => {
            const url = new URL(route.request().url());
            if (url.origin !== origin) return route.fulfill({status: 204});
            if (delay && (url.pathname.endsWith('.woff2') || url.pathname.endsWith('luna-logo.webp'))) {
                await new Promise(resolve => setTimeout(resolve, delay));
            }
            if (url.pathname.startsWith('/live/')) return route.fulfill({body: 'offline'});
            if (url.pathname === '/chat_stream.php') return route.fulfill({contentType: 'text/event-stream', body: ': idle\n\n'});
            return route.continue();
        });
        await page.goto(origin);
        await page.locator('#load-more-btn').waitFor({state: 'attached'});
        await page.waitForFunction(() => window.homePaint.first && document.fonts.status === 'loaded' &&
            [...document.querySelectorAll('.site-logo img, #chat-messages img')].every(image => image.complete));
        // Include the first asynchronous chat history, consent panel and CSS transitions.
        await page.waitForTimeout(900);
        return await page.evaluate(() => {
            const {first, rects, shifts, fontStatus, firstTime, firstMenuItems, visibleMenuItems} = window.homePaint;
            return {
                viewport: [innerWidth, innerHeight], scale: window.currentUserFontScale,
                fontSize: parseFloat(getComputedStyle(document.documentElement).fontSize),
                first, final: rects(), fontStatus, firstTime, firstMenuItems, finalMenuItems: visibleMenuItems(),
                firstContentfulPaint: performance.getEntriesByName('first-contentful-paint')[0]?.startTime ?? null,
                sum: PerformanceObserver.supportedEntryTypes.includes('layout-shift') ?
                    shifts.reduce((total, entry) => total + entry.value, 0) : null,
                shifts,
            };
        });
    } finally {
        await context.close();
    }
}

function expectStableGeometry({first, final}, label) {
    for (const key of Object.keys(first)) {
        for (const [i, value] of first[key].entries()) {
            expect.soft(Math.abs(value - final[key][i]), label + ' ' + key + ' xywh[' + i + ']').toBeLessThanOrEqual(1);
        }
    }
}

test('MLP-502: cold first-frame geometry and guest layout shifts', async ({browser, browserName}, info) => {
    test.setTimeout(240000);
    const observations = [];
    for (const scale of [100, 125, 150]) {
        for (const viewport of guestViewports) observations.push(await coldLoad(browser, viewport, scale));
    }
    const sumMedian = browserName === 'chromium' ? median(observations.map(sample => sample.sum)) : null;
    const geometry = [];
    for (const [width, height, scale = 100] of extraGeometryCases) {
        geometry.push(await coldLoad(browser, [width, height], scale));
    }
    const output = {browserName, sumMedian, observations, geometry};
    const dir = process.env.MLP502_PAINT_OUTPUT;
    if (dir) {
        fs.mkdirSync(dir, {recursive: true});
        fs.writeFileSync(path.join(dir, browserName + '.json'), JSON.stringify(output, null, 2));
    }
    await info.attach('cold-load', {body: Buffer.from(JSON.stringify(output)), contentType: 'application/json'});
    for (const sample of [...observations, ...geometry]) {
        expect(sample.fontSize).toBe(16 * sample.scale / 100);
        expectStableGeometry(sample, sample.viewport.join('×') + ' ' + sample.scale + '%');
    }
    if (browserName === 'chromium' && process.env.MLP502_PAINT_BASELINE) {
        const baseline = JSON.parse(fs.readFileSync(process.env.MLP502_PAINT_BASELINE, 'utf8'));
        expect(sumMedian, 'median of nine cold guest loads').toBeLessThanOrEqual(baseline.sumMedian);
    }
});

test('MLP-502: late header assets preserve first-frame geometry', async ({browser}) => {
    const sample = await coldLoad(browser, [1536, 760], 150, 500);
    expectStableGeometry(sample, 'delayed header assets');
});

test('MLP-506: menu and column geometry are final on the first visible frame', async ({browser}) => {
    test.setTimeout(90000);
    for (const [viewport, scale, collapsed] of [[[800, 700], 100, true], [[784, 360], 150, true], [[1920, 945], 100, false]]) {
        const sample = await coldLoad(browser, viewport, scale, 400);
        expect(sample.firstMenuItems).toEqual(sample.finalMenuItems);
        expect(sample.finalMenuItems.length === 0).toBe(collapsed);
        expectStableGeometry(sample, viewport.join('×') + ' at ' + scale + '%');
    }
});

test('MLP-502: no-script desktop keeps the original visible player and chat', async ({browser}) => {
    const context = await browser.newContext({javaScriptEnabled: false, viewport: {width: 1280, height: 630}, serviceWorkers: 'block'});
    try {
        const page = await context.newPage();
        await page.route('**/*', route => new URL(route.request().url()).origin === origin ?
            route.continue() : route.fulfill({status: 204}));
        await page.goto(origin);
        const stage = page.locator('.video-stage');
        const chat = page.locator('.chat-container');
        await expect(stage).toBeVisible();
        await expect(chat).toBeVisible();
        const box = await stage.boundingBox();
        expect(Math.abs(box.width - box.height * 16 / 9)).toBeLessThanOrEqual(1);
        expect((await chat.boundingBox()).x).toBeGreaterThan(box.x + box.width);
    } finally {
        await context.close();
    }
});

for (const mixedFailure of [false, true]) {
    test('MLP-502: ' + (mixedFailure ? 'failed Latin subset and stalled Cyrillic subset' : 'stalled fonts and custom logo'), async ({browser}, info) => {
        const context = await browser.newContext({viewport: {width: 1280, height: 630}, serviceWorkers: 'block'});
        let release;
        const stalled = new Promise(resolve => { release = resolve; });
        let fontRequests = 0;
        let logoRequests = 0;
        try {
            const page = await context.newPage();
            await page.addInitScript(observePaint, 100);
            await page.route('**/*', async route => {
                const url = new URL(route.request().url());
                if (url.origin !== origin) return route.fulfill({status: 204});
                if (!mixedFailure && url.pathname === '/') {
                    const response = await route.fetch();
                    const html = await response.text();
                    // Emit the same attributes as the site's custom-logo branch.
                    const fixture = html.replace(/<img[^>]*class="logo theme-logo-luna"[^>]*>/,
                        '<img class="logo theme-logo-luna" src="/synthetic-logo.svg" width="600" height="225" alt="Test logo" data-custom-logo>');
                    return route.fulfill({response, body: fixture});
                }
                if (url.pathname === '/synthetic-logo.svg') {
                    logoRequests++;
                    await stalled;
                    return route.fulfill({contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="120"/>'});
                }
                if (mixedFailure && url.pathname.endsWith('-lat.woff2')) return route.abort('failed');
                if (url.pathname.endsWith('.woff2')) {
                    fontRequests++;
                    await stalled;
                }
                if (url.pathname === '/chat_stream.php') return route.fulfill({contentType: 'text/event-stream', body: ': idle\n\n'});
                if (url.pathname.startsWith('/live/')) return route.fulfill({body: 'offline'});
                return route.continue();
            });
            // A load event requires the deliberately held resources.
            await page.goto(origin, {waitUntil: 'commit'});
            await page.waitForFunction(() => window.homePaint?.first, undefined, {timeout: 5000});
            expect(fontRequests).toBeGreaterThan(0);
            expect(logoRequests).toBe(mixedFailure ? 0 : 1);
            await expect(page.locator('.chat-input-area')).toBeVisible();
            await expect(page.locator('.site-burger-btn')).toBeVisible();
            const headerState = () => {
                const menu = document.querySelector('.site-nav');
                return {font: getComputedStyle(menu).fontFamily, inlineFont: menu.style.fontFamily,
                    menu: menu.getBoundingClientRect().toJSON(), logo: document.querySelector('.theme-logo-luna').getBoundingClientRect().toJSON(),
                    boxes: window.homePaint.rects(), time: performance.now()};
            };
            const beforeRelease = await page.evaluate(headerState);
            release();
            await page.waitForFunction(() => document.fonts.status === 'loaded' &&
                (!document.querySelector('[data-custom-logo]') || document.querySelector('[data-custom-logo]').naturalWidth === 1200));
            await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
            const sample = await page.evaluate(() => ({
                first: window.homePaint.first, final: window.homePaint.rects(), firstTime: window.homePaint.firstTime,
            }));
            if (process.env.MLP502_PAINT_OUTPUT) {
                fs.mkdirSync(process.env.MLP502_PAINT_OUTPUT, {recursive: true});
                fs.writeFileSync(path.join(process.env.MLP502_PAINT_OUTPUT,
                    info.project.name + '-' + (mixedFailure ? 'failed-subset' : 'late-logo') + '.json'),
                    JSON.stringify({sample, beforeRelease, afterRelease: await page.evaluate(headerState)}, null, 2));
            }
            await info.attach('late-response', {body: Buffer.from(JSON.stringify(sample)), contentType: 'application/json'});
            expectStableGeometry(sample, 'stalled header assets');
        } finally {
            release();
            await context.close();
        }
    });
}
