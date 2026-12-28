const {test, expect} = require('@playwright/test');
const {dashboard, panels} = require('./dashboard-pages');
const path = require('node:path');

// Локальный стенд с MLP_LOGIN/MLP_PASS администратора и >50 строк chat_messages.
const base = process.env.MLP_BASE_URL;
test.skip(!base || !/^http:\/\/127\.0\.0\.1:\d+$/.test(base), 'Нужен локальный Docker-стенд');
test.use({serviceWorkers:'block'});
test.beforeEach(async ({page}) => {
    await page.route('**/*', route => new URL(route.request().url()).origin === base
        ? route.continue() : route.request().resourceType() === 'image'
            ? route.fulfill({contentType:'image/svg+xml', body:'<svg xmlns="http://www.w3.org/2000/svg"/>'})
            : route.abort());
    await page.goto(base + dashboard('bot'));
    await page.fill('#ajax-login-form [name=username]', process.env.MLP_LOGIN);
    await page.fill('#ajax-login-form [name=password]', process.env.MLP_PASS);
    await page.click('#ajax-login-form button[type=submit]');
    await expect(page).toHaveURL(base + dashboard('bot'));
    if (await page.locator('#privacy-panel').isVisible()) await page.locator('[data-privacy-necessary]').click();
});

test('MLP-550 все вкладки, темы и масштаб', async ({page, browserName}) => {
    test.setTimeout(240000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('console', msg => { if (msg.type() === 'error') errors.push(page.url() + ' ' + msg.text()); });
    await page.waitForLoadState('load');
    await page.evaluate(() => document.fonts.ready.then(() => true));
    for (const width of [390, 1366, 1920]) {
        await page.setViewportSize({width, height: width === 390 ? 844 : 960});
        await page.evaluate(async theme => {
            localStorage.setItem('mlp.theme', theme);
            // При переходе к мобильному меню меняется набор используемых шрифтов.
            await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
            await document.fonts.ready;
        }, width === 1920 ? 'celestia' : 'luna');
        for (const panel of panels) {
            const url = dashboard(panel);
            const response = await page.goto(base + url);
            expect(response.status()).toBe(200);
            await expect(page.locator('.tab-content')).toHaveCount(1);
            await expect(page.locator('#tab-' + panel)).toBeVisible();
            await expect(page.locator('nav[aria-label="Разделы"] [aria-current]')).toHaveCount(1);
            await expect(page.locator('.dashboard-tabs [aria-current=page]')).toHaveAttribute('href', url);
            for (const scale of [100, 150]) {
                const overflow = await page.evaluate(async value => {
                    window.applyFontScale(value);
                    // Дождаться переходов размера шрифта (до 300 мс) и связанных загрузок.
                    await new Promise(resolve => setTimeout(resolve, 400));
                    await document.fonts.ready;
                    return document.documentElement.scrollWidth - document.documentElement.clientWidth;
                }, scale);
                expect.soft(overflow, panel + ' ' + width + ' ' + scale).toBeLessThanOrEqual(0);
                if (scale === 100 && browserName === 'chromium' && process.env.MLP550_SHOTS) {
                    const shot = width === 390 && panel === 'events' ? 'phone'
                        : width === 1366 && ['events','bot','database'].includes(panel) ? panel : '';
                    if (shot) await page.screenshot({animations:'disabled', path:path.join(process.env.MLP550_SHOTS, shot + '.png')});
                }
            }
        }
    }
    expect(errors).toEqual([]);
});

test('MLP-550 закладки, ссылки и история', async ({page}) => {
    test.setTimeout(90000);
    await page.goto(base + '/dashboard/');
    await page.locator('.dashboard-tabs a[href*="tab=playlist"]').press('Enter');
    await expect(page).toHaveURL(base + dashboard('playlist'));
    await page.goBack();
    await expect(page.locator('#tab-events')).toBeVisible();
    for (const panel of [...panels, 'controls', 'library']) {
        await page.goto(base + '/dashboard/#tab-' + panel);
        await expect(page).toHaveURL(base + dashboard(({controls:'settings', library:'episodes'})[panel] || panel));
    }
    for (const [query, panel] of [
        ['db_action=list','database'], ['table=users','database'], ['wn_audience=admin','whats-new'],
        ['wn_entry=1','whats-new'], ['snapshot_id=1#tab-episodes','playlist'],
        ['completion_key=test','playlist'], ['stats_days=7','statistics'],
        ['section[]=bot&tab[]=commands','events'], ['section=site&tab[]=menu','settings'],
    ]) {
        await page.goto(base + '/dashboard/?' + query);
        await expect(page.locator('#tab-' + panel)).toBeVisible();
    }
});

test('MLP-550 DbAdmin сохраняет вкладку, фильтр и сортировку', async ({page}) => {
    await page.goto(base + dashboard('database'));
    const check = async () => {
        await expect(page.locator('#tab-database')).toBeVisible();
        expect(page.url()).toContain(dashboard('database'));
    };
    await page.locator('a.table-link[href$="table=chat_messages"]').click();
    await check();
    await page.locator('.db-admin-container th a').first().click();
    await check();
    await page.locator('select[name="filter_col[]"]').first().selectOption('id', {force:true});
    await page.locator('select[name="filter_op[]"]').first().selectOption('>', {force:true});
    await page.locator('.db-filter-input').first().fill('0');
    await page.locator('.db-filter-btn').click();
    await check();
    const filtered = page.url();
    await page.locator('.pagination a', {hasText:'→'}).click();
    await check();
    const params = new URL(page.url()).searchParams;
    expect(params.get('page')).toBe('2');
    expect(params.get('sort')).toBe('id');
    expect(params.get('filter_col[0]')).toBe('id');
    await page.goBack();
    await expect(page).toHaveURL(filtered);
    await check();
});

test('MLP-550 фоновые запросы только для видимых таблиц', async ({page}) => {
    const expected = {
        events: [], users: ['get_users'], moderation: ['get_audit_logs', 'get_users'],
        stickers: ['get_packs', 'get_stickers'], menu: ['get_menu_items'],
    };
    const actions = new Set(Object.values(expected).flat());
    const calls = [];
    page.on('request', request => {
        const action = new URLSearchParams(request.postData() || '').get('action');
        if (actions.has(action)) calls.push(action);
    });
    for (const [panel, required] of Object.entries(expected)) {
        calls.length = 0;
        await page.goto(base + dashboard(panel));
        // Инициализаторы dashboard.js зарегистрированы до этой функции ready.
        await page.evaluate(() => new Promise(resolve => window.jQuery(() => resolve(true))));
        await page.waitForFunction(() => window.jQuery.active === 0);
        expect(calls.sort(), panel).toEqual(required);
    }
});

// Стенд с событием, набором стикеров, пунктом меню и тестовым пользователем
// claude550 (Claude) с аватаром и записью в журнале действий.
test('MLP-550 окна событий, меню, стикеров и строки БД', async ({page}) => {
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    for (const [panel, modal, buttons] of [
        ['events', 'event-modal', ['button[onclick^="openEventModal"]', 'button[onclick^="editEvent"]']],
        ['menu', 'menu-item-modal', ['button[onclick="openMenuItemModal()"]', 'button[data-item]']],
        ['stickers', 'pack-modal', ['.edit-pack-btn']],
        ['database', 'db-edit-modal', ['.edit-row-btn']],
    ]) {
        const params = panel === 'database' ? {db_action:'view', table:'chat_messages'} : {};
        await page.goto(base + dashboard(panel, params));
        const dialog = page.locator('#' + modal);
        for (const button of buttons) {
            await page.locator(button).first().click();
            await expect(dialog).toBeVisible();
            await dialog.locator('.close-modal').click();
            await expect(dialog).toBeHidden();
        }
    }
    expect(errors).toEqual([]);
});

test('MLP-550 карточка из списка и журнала, окна бана и мута', async ({page}) => {
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    const card = page.locator('#user-modal');
    await page.goto(base + dashboard('users'));
    await page.locator('button[onclick="openUserModal()"]').click();
    await expect(card).toBeVisible();
    await expect(page.locator('#user_id')).toHaveValue('');
    await card.locator('.close-modal').click();
    await expect(card).toBeHidden();
    const row = page.locator('#users-table tbody tr').filter({hasText:'claude550'});
    await row.locator('.lightbox-trigger').click();
    await expect(page.locator('#global-lightbox')).toBeVisible();
    await page.locator('#lightbox-close').click();
    for (const kind of ['Ban','Mute']) {
        await row.locator('button[onclick^="open' + kind + 'Modal"]').click();
        const dialog = page.locator('#' + kind.toLowerCase() + '-modal');
        await expect(dialog).toBeVisible();
        await expect(dialog.locator('strong')).toHaveText('Claude');
        await dialog.locator('.close-modal').click();
        await expect(dialog).toBeHidden();
    }
    async function open(panel) {
        await page.goto(base + dashboard(panel));
        const button = panel === 'users' ? row.locator('button[data-user]')
            : page.locator('#audit-logs-table a', {hasText:'Claude'}).first();
        await button.click();
        await expect(card).toBeVisible();
        await expect(page.locator('#user_login')).toHaveValue('claude550');
        await page.waitForFunction(() => window.jQuery.active === 0);
    }
    async function save(value) {
        await page.locator('#user_email').fill(value);
        await card.locator('button[type=submit]').click();
        await expect(card).toBeHidden();
    }
    await open('moderation');
    const original = await page.locator('#user_email').inputValue();
    const marker = 'mlp550-' + Date.now() + '@test.local';
    await save(marker);
    await open('users');
    await expect(page.locator('#user_email')).toHaveValue(marker);
    await save(original);
    await open('moderation');
    await expect(page.locator('#user_email')).toHaveValue(original);
    expect(errors).toEqual([]);
});

test('MLP-550 неверная таблица не открывает просмотр', async ({page}) => {
    for (const params of [{table:'missing_table_550'}, {table:'unknown`name'}, {'table[]':'users'}]) {
        const response = await page.goto(base + dashboard('database', {db_action:'view', ...params}));
        expect(response.status()).toBe(200);
        await expect(page.getByText('Таблица не найдена', {exact:true})).toBeVisible();
        await expect(page.locator('.db-filter-form')).toHaveCount(0);
    }
});

test('MLP-550 окно настроек cookies на каждой вкладке', async ({page}) => {
    test.setTimeout(120000);
    for (const panel of panels) {
        await page.goto(base + dashboard(panel));
        await page.locator('.privacy-settings-link').click();
        const dialog = page.locator('#privacy-dialog');
        await expect(dialog).toBeVisible();
        await dialog.locator('.privacy-dialog-close button').click();
        await expect(dialog).toBeHidden();
    }
});
