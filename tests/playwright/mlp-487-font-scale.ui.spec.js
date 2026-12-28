const {dashboard, panels} = require('./dashboard-pages');
const {test, expect} = require('@playwright/test');
const fs = require('fs');
const path = require('path');

const {prepare, setScale, visit, settleAnimations} = require('../helpers/font_scale_browser');
const output = process.env.MLP487_ARTIFACTS || path.resolve(__dirname, '../../docs/tests/MLP-487');
const baseline = process.env.MLP487_BASELINE === '1';
fs.mkdirSync(output, {recursive: true});
test.use({serviceWorkers: 'block'});

async function noOverflow(page, width) {
    const geometry = await page.evaluate(() => ({document: document.documentElement.scrollWidth, body: document.body.scrollWidth, viewport: innerWidth}));
    expect(geometry.document, JSON.stringify(geometry)).toBeLessThanOrEqual(width + 1);
    expect(geometry.body).toBeLessThanOrEqual(width + 1);
    expect(geometry.viewport).toBe(width);
}

async function scrollRightWithKeyboard(page, region) {
    await region.focus();
    await expect(region).toBeFocused();
    const start = await region.evaluate(e => e.scrollLeft);
    // Keep the key down until the browser processes a keyboard scroll frame.
    await page.keyboard.down('ArrowRight');
    try {
        await expect.poll(() => region.evaluate(e => e.scrollLeft)).toBeGreaterThan(start);
    } finally {
        await page.keyboard.up('ArrowRight');
    }
}

const fontSelectors = {
    '/': ['#chat-form button[type=submit]', '#chat-input', '.chat-toolbar button', '.chat-header .username', '.timestamp', '.chat-text', '.chat-theme-label', '.privacy-settings-link', '.stream-status-tooltip'],
    '/profile.php': ['.form-input[name=nickname]', '.select-selected', '.profile-tab-btn', '#ajax-profile-form button[type=submit]', '.btn-logout'],
    'system': ['.form-input[name=email]', '.form-input[name=password]', '#profile-keywords', '#profile-keywords-save', '.profile-tab-btn'],
    '/schedule.php': ['.username', '#schedule-title', '#next-event h2', '#current-month-label', '.schedule-event-time', '.schedule-event-title', '.schedule-eyebrow', '.schedule-timezone', '.schedule-today', '.schedule-next button', '.schedule-event-desc', '.schedule-event-duration'],
    '/archive.php': ['.evening-archive h1', '.archive-eyebrow'],
    '/privacy.php': ['.privacy-document h1', '.privacy-document p'],
    '/dashboard/': ['.form-input', '.select-selected', '.btn-primary', '.nav-tile .label', '.btn-logout'],
};

for (const width of [1440, 800, 360]) test(`MLP-487 typography baseline and 150% at ${width}`, async ({page, browserName}, info) => {
    test.setTimeout(90000);
    await page.setViewportSize({width, height: 900});
    const {csrf, errors} = await prepare(page, true);
    const measurements = {};
    for (const scale of [100, 150]) {
        await setScale(page, scale, csrf);
        measurements[scale] = {};
        for (const [url, selectors] of Object.entries(fontSelectors)) {
            if (url === 'system') await page.locator('.profile-tab-btn').nth(1).click();
            else await visit(page, url === '/dashboard/' ? dashboard('settings') : url);
            if (url === '/') await expect(page.locator('.chat-message')).toHaveCount(5);
            if (url === '/schedule.php') {
                await expect(page.locator('.schedule-event-card').first()).toBeVisible();
                await expect(page.locator('#next-event h2')).toBeVisible();
            }
            const rows = {};
            for (const selector of selectors) {
                const el = page.locator(selector).first();
                await expect(el, `${url} ${selector}`).toHaveCount(1);
                rows[selector] = await el.evaluate(e => {
                    const c = getComputedStyle(e), r = e.getBoundingClientRect();
                    return {font: parseFloat(c.fontSize), width: r.width, height: r.height, family: c.fontFamily, weight: c.fontWeight};
                });
            }
            measurements[scale][url] = rows;
            if (!baseline && url !== '/dashboard/') await noOverflow(page, width);
        }
    }
    const file = path.join(output, `${info.project.name}-${width}-fonts.json`);
    fs.writeFileSync(file, JSON.stringify(measurements, null, 2));
    const beforeFile = file.replace('-fonts.json', '-before-fonts.json');
    if (baseline) fs.copyFileSync(file, beforeFile);
    else {
        // The WebKit fixture comes from bd75892. For the submit, profile tab and
        // logout buttons it records 12c84b0, which set 5rem/6 instead of
        // WebKit's 11px default and changed the resulting button dimensions.
        const expected = browserName !== 'webkit' && fs.existsSync(beforeFile)
            ? JSON.parse(fs.readFileSync(beforeFile))[100]
            : require('../fixtures/font_scale_100.json')[`${browserName}-ui-${width}`];
        for (const [url, rows] of Object.entries(measurements[100])) for (const [selector, normal] of Object.entries(rows)) {
            const label = `${url} ${selector}`;
            expect(normal.font, label + ' font at 100%').toBeCloseTo(expected[url][selector].font, 2);
            expect(normal.family, label).toBe(expected[url][selector].family);
            expect(normal.weight, label).toBe(expected[url][selector].weight);
            if (width === 1440 && ['/profile.php', 'system'].includes(url)) {
                expect(normal.width, label + ' width at 100%').toBeCloseTo(expected[url][selector].width, 1);
                expect(normal.height, label + ' height at 100%').toBeCloseTo(expected[url][selector].height, 1);
            }
            expect(measurements[150][url][selector].font, label + ' 150%').toBeCloseTo(normal.font * 1.5, 1);
        }
        expect(errors).toEqual([]);
    }
});

for (const width of [700, 760, 800]) for (const scale of [100, 150]) test(`MLP-487 dashboard all tabs ${width} ${scale}%`, async ({page}, info) => {
    test.skip(baseline);
    test.setTimeout(90000);
    await page.setViewportSize({width, height: 900});
    const {errors} = await prepare(page, true, scale);
    await visit(page, '/dashboard/');
    const evidence = [];
    for (const panel of panels) {
        const target = '#tab-' + panel;
        await visit(page, dashboard(panel));
        await expect(page.locator(target)).toBeVisible();
        if (target === '#tab-stickers') await expect(page.locator('#stickers-table tbody tr')).toHaveCount(16);
        await page.waitForTimeout(200);
        await noOverflow(page, width);
        const regions = page.locator(`${target} .dashboard-table-scroll:visible`);
        for (let j = 0; j < await regions.count(); j++) {
            const region = regions.nth(j);
            const metrics = await region.evaluate(e => ({client: e.clientWidth, scroll: e.scrollWidth, overflow: getComputedStyle(e).overflowX, tabindex: e.tabIndex, label: e.getAttribute('aria-label')}));
            expect(metrics.overflow).toBe('auto');
            expect(metrics.tabindex).toBe(0);
            expect(metrics.label).toBeTruthy();
            if (metrics.scroll > metrics.client + 1) {
                await scrollRightWithKeyboard(page, region);
            }
            evidence.push({target, ...metrics});
        }
        if (['#tab-bot-commands', '#tab-stickers'].includes(target)) {
            const columns = await page.locator(target + ' > .dashboard-columns').evaluate(e => [...e.children].map(c => c.getBoundingClientRect().toJSON()));
            expect(columns[1].y).toBeGreaterThanOrEqual(columns[0].bottom);
        }
    }
    await visit(page, dashboard('database', {db_action:'view',table:'users'}));
    await noOverflow(page, width);
    const data = page.getByRole('region', {name: 'Данные таблицы', exact: true});
    await scrollRightWithKeyboard(page, data);
    fs.writeFileSync(path.join(output, `${info.project.name}-${width}-${scale}-dashboard.json`), JSON.stringify(evidence, null, 2));
    expect(errors).toEqual([]);
});

test('MLP-487 mobile toolbar, complete nickname, message actions and profile header', async ({page}) => {
    test.skip(baseline);
    await page.setViewportSize({width: 360, height: 800});
    const {errors} = await prepare(page, false, 150);
    await visit(page, '/');
    await expect(page.locator('.chat-message')).toHaveCount(5);
    await noOverflow(page, 360);
    const toolbar = await page.locator('.chat-toolbar').evaluate(e => {
        const r = e.getBoundingClientRect();
        return [...e.querySelectorAll('button')].map(b => {const t = b.getBoundingClientRect(); return {inside: t.x >= r.x && t.right <= r.right + 1 && t.bottom <= r.bottom + 1, y: t.y};});
    });
    expect(toolbar.every(b => b.inside)).toBe(true);
    expect(new Set(toolbar.map(b => b.y)).size).toBeGreaterThan(1);
    await page.locator('#chat-input').fill('Слово');
    await page.locator('#chat-input').press('ControlOrMeta+A');
    await page.locator('.chat-format-btn[data-format="bold"]').click();
    await expect(page.locator('#chat-input')).toHaveValue('**Слово**');
    const header = page.locator('.chat-header').first();
    const name = header.locator('.username');
    expect(await name.evaluate(e => e.scrollWidth <= e.clientWidth + 1 && e.getBoundingClientRect().height > parseFloat(getComputedStyle(e).lineHeight))).toBe(true);
    await page.locator('.chat-message').first().hover();
    const actions = header.locator('.meta-info');
    const boxes = await Promise.all([name.boundingBox(), actions.boundingBox(), header.boundingBox()]);
    expect(boxes[0].x + boxes[0].width).toBeLessThanOrEqual(boxes[1].x + 1);
    expect(boxes[1].x + boxes[1].width).toBeLessThanOrEqual(boxes[2].x + boxes[2].width + 1);
    const buttons = await header.locator('.chat-actions').boundingBox();
    expect(boxes[0].x + boxes[0].width).toBeLessThanOrEqual(buttons.x + 1);
    expect(buttons.x + buttons.width).toBeLessThanOrEqual(boxes[1].x + 1);
    await page.locator('.chat-actions button').first().focus();
    await expect(page.locator('.chat-actions').first()).toHaveCSS('opacity', '1');
    await page.locator('#chat-menu-btn').click();
    await expect(page.locator('#chat-dropdown-menu')).toBeVisible();
    await visit(page, '/profile.php');
    await noOverflow(page, 360);
    const user = await page.locator('.main-header .user-area').boundingBox();
    expect(user.x + user.width).toBeLessThanOrEqual(360);
    expect(errors).toEqual([]);
});

test('MLP-487 standalone chat keeps wrapped names and controls reachable', async ({page}) => {
    test.skip(baseline);
    await page.setViewportSize({width: 360, height: 800});
    const {errors} = await prepare(page, false, 150);
    await visit(page, '/chat_popup.php');
    await expect(page.locator('.chat-message')).toHaveCount(5);
    await noOverflow(page, 360);
    const geometry = await page.locator('.chat-header').first().evaluate(e => {
        const header = e.getBoundingClientRect();
        return [...e.querySelectorAll('.username,.chat-actions,.meta-info')].every(n => {const r = n.getBoundingClientRect(); return r.x >= header.x && r.right <= header.right + 1;});
    });
    expect(geometry).toBe(true);
    await page.locator('#chat-search-btn').click();
    await expect(page.locator('#chat-search-overlay')).toBeVisible();
    await settleAnimations(page);
    const top = await page.locator('.chat-top-bar').boundingBox();
    const search = await page.locator('#chat-search-overlay').boundingBox();
    expect(search.y).toBeGreaterThanOrEqual(top.y + top.height - 1);
    expect(errors).toEqual([]);
});

test('MLP-487 desktop toolbar stays single row and header menu stays together', async ({page}) => {
    test.skip(baseline);
    const {errors, csrf} = await prepare(page, true);
    await page.setViewportSize({width: 1920, height: 1080});
    await visit(page, '/');
    const ys = await page.locator('.chat-toolbar button').evaluateAll(es => es.map(e => {const r = e.getBoundingClientRect(); return r.y + r.height / 2;}));
    expect(Math.max(...ys) - Math.min(...ys)).toBeLessThan(1);
    await page.setViewportSize({width: 800, height: 900});
    await setScale(page, 150, csrf);
    await visit(page, '/dashboard/');
    await noOverflow(page, 800);
    const nav = await page.locator('.site-nav').boundingBox();
    expect(nav.x + nav.width).toBeLessThanOrEqual(800);
    const logo = await page.locator('.logo-area').boundingBox();
    expect(nav.y).toBeGreaterThanOrEqual(logo.y + logo.height);
    const centers = await page.locator('.site-nav > *').evaluateAll(es => es.filter(e => e.getBoundingClientRect().height).map(e => {const r=e.getBoundingClientRect(); return r.y+r.height/2;}));
    expect(Math.max(...centers) - Math.min(...centers)).toBeLessThan(3);
    expect(errors).toEqual([]);
});

test('MLP-487 numbered before and after screenshots', async ({browser, browserName}) => {
    test.setTimeout(240000);
    const cases = require('../fixtures/font_scale_cases.json').filter(c => c.engine === browserName);
    expect(cases.length, `Screenshot cases for ${browserName}`).toBeGreaterThan(0);
    for (const c of cases) {
        const context = await browser.newContext({viewport: {width: c.w, height: c.h}, deviceScaleFactor: c.dpr, isMobile: c.mobile, hasTouch: c.mobile, serviceWorkers: 'block'});
        const page = await context.newPage();
        try {
            const {errors} = await prepare(page, c.kind.startsWith('dashboard'), c.scale);
            let url = '/';
            if (c.kind.startsWith('profile')) url = '/profile.php';
            if (c.kind === 'schedule') url = '/schedule.php';
            if (c.kind.startsWith('dashboard')) url = dashboard('settings');
            await visit(page, url);
            if (url === '/') {
                await expect(page.locator('.chat-message')).toHaveCount(5);
                await page.locator('#chat-input').fill('Синтетический черновик сообщения для проверки отступа у кнопки отправки');
            }
            if (c.kind === 'profile-system') await page.locator('.profile-tab-btn').nth(1).click();
            if (c.kind === 'home-emoji') await page.locator('#sticker-btn').click();
            if (c.kind.startsWith('dashboard-') && !/settings|header/.test(c.kind)) {
                const target = c.kind.split('-')[1];
                await visit(page, dashboard(target === 'bot' ? 'bot-commands' : target));
                if (target === 'stickers') await expect(page.locator('#stickers-table tbody tr')).toHaveCount(16);
                if (c.kind.endsWith('-detail')) {
                    const anchor = target === 'bot' ? '#tab-bot-commands > .dashboard-columns > :nth-child(2)' : target === 'users' ? '#users-table' : '#menu-items-table';
                    await page.locator(anchor).evaluate(e => window.scrollTo(0, e.getBoundingClientRect().top + scrollY - 40));
                }
            }
            await page.mouse.move(0, 0);
            await page.waitForTimeout(400);
            const filename = path.basename(c.file).replace(/^\d+/, baseline ? String(c.n).padStart(3, '0') : String(c.n + 1000));
            const directory = path.join(output, baseline ? 'before' : 'screens');
            fs.mkdirSync(directory, {recursive: true});
            await page.screenshot({path: path.join(directory, filename), animations: 'disabled', fullPage: (c.mobile && c.kind.startsWith('home')) || c.kind === 'dashboard-stickers', scale: 'css'});
            if (!baseline) {
                await noOverflow(page, c.w);
                expect(errors).toEqual([]);
            }
        } finally { await context.close(); }
    }
});
