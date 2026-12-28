const {dashboard} = require('./dashboard-pages');
const {test, expect, devices} = require('@playwright/test');
const {prepare, setScale, visit} = require('../helpers/font_scale_browser');

const viewports = [
    'iPhone SE (3rd gen)', 'iPhone 15', 'iPhone 15 Pro Max', 'iPhone 15 landscape',
    'iPhone 15 Pro Max landscape', 'iPad Pro 11', 'iPad Pro 11 landscape',
    [1920, 920], [1440, 760], [1366, 630], [1470, 830],
];

async function checkFields(page, scale) {
    const fields = page.locator('input:visible, select:visible, textarea:visible, .select-selected:visible');
    const sizes = await fields.evaluateAll(fields => fields.map(field => ({
        name: field.name || field.className,
        font: parseFloat(getComputedStyle(field).fontSize),
    })));
    expect(sizes.length).toBeGreaterThan(1);
    expect(sizes.filter(field => field.font < 16 * scale / 100)).toEqual([]);
}

for (const size of viewports) {
    const touch = typeof size === 'string';
    const device = touch ? devices[size] : {viewport: {width: size[0], height: size[1]}, deviceScaleFactor: 1};
    const name = touch ? size : size.join('×');
    const stackedLandscape = name === 'iPhone 15 landscape';

    test.describe(name, () => {
        test.use({
            viewport: device.viewport, deviceScaleFactor: device.deviceScaleFactor, hasTouch: touch,
            isMobile: async ({browserName}, use) => use(touch && browserName !== 'firefox'),
            serviceWorkers: 'block',
        });

        test('плеер и меню', async ({page, browserName}, info) => {
            const {errors, csrf} = await prepare(page);
            for (const scale of [100, 150]) {
                if (scale !== 100) await setScale(page, scale, csrf);
                await visit(page, '/');
                if (touch) await expect(page.locator('#chat-input')).toHaveCSS('font-size', (16 * scale / 100) + 'px');
                const stage = await page.locator('.video-stage').boundingBox();
                const video = await page.locator('.video-stage > .video-content').boundingBox();
                const column = await page.locator('.video-container').boundingBox();
                const header = await page.locator('.video-container .header').boundingBox();
                const menu = page.locator('.site-nav-stream');
                await expect(menu.locator('[data-stream-status-header]')).toBeVisible();
                const centers = await menu.locator(':scope > :visible').evaluateAll(items => items.map(item => {
                    const r = item.getBoundingClientRect();
                    return r.y + r.height / 2;
                }));
                expect(Math.max(...centers) - Math.min(...centers)).toBeLessThan(3);
                if (stackedLandscape && browserName === 'webkit' && scale === 100) {
                    await page.screenshot({path: info.outputPath('109.png')});
                }
                expect(stage.y).toBeGreaterThanOrEqual(header.y + header.height - 1);
                expect(Math.abs(video.width - video.height * 16 / 9)).toBeLessThan(1);
                expect(Math.abs(video.x + video.width / 2 - column.x - column.width / 2)).toBeLessThan(1);
                const chat = await page.locator('.chat-container').boundingBox();
                if (stackedLandscape || (touch && device.viewport.height > device.viewport.width)) {
                    expect(chat.y).toBeGreaterThanOrEqual(stage.y + stage.height - 1);
                } else {
                    expect(chat.x).toBeGreaterThanOrEqual(column.x + column.width - 1);
                }
                if (touch && device.viewport.height > device.viewport.width) {
                    expect(Math.abs(video.width - column.width)).toBeLessThan(1);
                } else {
                    const bottom = await page.evaluate(() => window.visualViewport.height);
                    expect(video.y + video.height).toBeLessThanOrEqual(bottom + 1);
                    // Reveal auto-hiding controls without scrolling the page to the target.
                    const x = video.x + video.width / 2, y = video.y + video.height / 4;
                    if (touch) await page.touchscreen.tap(x, y);
                    else await page.mouse.move(x, y);
                    const controls = page.locator('.self-hosted-controls');
                    await expect(controls).toBeVisible();
                    const bar = await controls.boundingBox();
                    expect(bar.y).toBeGreaterThanOrEqual(video.y - 1);
                    expect(bar.y + bar.height).toBeLessThanOrEqual(video.y + video.height + 1);
                    if (touch) {
                        const items = controls.locator('button:visible, input:visible');
                        const unreachable = await items.evaluateAll((items, video) => items.filter(item => {
                            const r = item.getBoundingClientRect();
                            const hit = document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2);
                            return r.left < video.x - 1 || r.right > video.x + video.width + 1 ||
                                r.top < video.y - 1 || r.bottom > video.y + video.height + 1 || !item.contains(hit);
                        }).map(item => item.getAttribute('aria-label')), video);
                        expect(unreachable).toEqual([]);
                    }
                    if (stackedLandscape) expect(video.width).toBeLessThan(column.width);
                }
            }
            expect(errors).toEqual([]);
        });

        if (!touch) return;
        for (const url of ['/profile.php', '/dashboard/']) {
            test('поля ' + url, async ({page, browserName}, info) => {
                const admin = url === '/dashboard/';
                const {errors, csrf} = await prepare(page, admin);
                for (const scale of [100, 150]) {
                    if (scale !== 100) await setScale(page, scale, csrf);
                    await visit(page, url);
                    if (admin) {
                        await visit(page, dashboard('settings'));
                        await page.locator('#tab-settings input:visible').first().scrollIntoViewIfNeeded();
                    }
                    if (browserName === 'webkit' && scale === 100 && ['iPhone 15', 'iPhone SE (3rd gen)'].includes(name)) {
                        const number = name === 'iPhone 15' ? (admin ? 152 : 126) : (admin ? 155 : 132);
                        await page.screenshot({path: info.outputPath(number + '.png')});
                    }
                    expect(await page.evaluate(() => matchMedia('(pointer: coarse)').matches)).toBe(true);
                    await checkFields(page, scale);
                    if (!admin) {
                        await page.locator('.profile-tab-btn').nth(1).click();
                        await expect(page.locator('#profile-keywords')).toBeVisible();
                        await checkFields(page, scale);
                    }
                }
                expect(errors).toEqual([]);
            });
        }
    });
}
