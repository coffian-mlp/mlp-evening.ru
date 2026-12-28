const {test, expect} = require('@playwright/test');
const {dashboard} = require('./dashboard-pages');
const path = require('node:path');

// Локальный стенд с MLP_LOGIN/MLP_PASS администратора и синтетическими данными MLP-552.
const base = process.env.MLP_BASE_URL;
test.skip(!base || !/^http:\/\/127\.0\.0\.1:\d+$/.test(base), 'Нужен локальный Docker-стенд');
test.use({serviceWorkers:'block'});
test.beforeEach(async ({page}) => {
    await page.route('**/*', route => new URL(route.request().url()).origin === base
        ? route.continue() : route.request().resourceType() === 'image'
            ? route.fulfill({contentType:'image/svg+xml', body:'<svg xmlns="http://www.w3.org/2000/svg"/>'})
            : route.abort());
    const login = await page.request.post(base + '/api.php', {form:{
        action:'login', username:process.env.MLP_LOGIN, password:process.env.MLP_PASS,
    }});
    expect((await login.json()).success).toBe(true);
    await page.goto(base + dashboard('bot'));
    if (await page.locator('#privacy-panel').isVisible()) await page.locator('[data-privacy-necessary]').click();
});

const sections = {
    events:'#events-table', player:'#stream-settings', control:'#stream-monitor-settings',
    announcements:'#announcement-posts', 'announcement-settings':'#announcements_next_number',
    prompts:'#announcement-generation-settings', 'announcement-log':'#announcement-journal',
    'chat-settings':'#chat_rate_limit', moderation:'#punished-users-table', audit:'#audit-logs-table',
    settings:'#appearance-settings', auth:'[name=smtp_host]', privacy:'#privacy-settings',
    debug:'[type=checkbox][name=debug_mode]',
};

for (const width of [390,1366,1920]) test('MLP-552 разделы при 150% ' + width, async ({page,browserName}) => {
    test.setTimeout(120000);
    await page.setViewportSize({width,height:width === 390 ? 844 : 960});
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    page.on('console', m => { if (m.type() === 'error') errors.push(page.url() + ' ' + m.text()); });
    for (const [panel,selector] of Object.entries(sections)) {
        await page.goto(base + dashboard(panel));
        // Как в MLP-550, сначала завершаем отрисовку при обычном масштабе.
        // WebKit может аварийно завершить WebContent при смене шрифта во время загрузки.
        await page.evaluate(async () => {
            window.applyFontScale(100);
            await new Promise(resolve => setTimeout(resolve,400));
            await document.fonts.ready;
            window.applyFontScale(150);
        });
        if (panel === 'prompts') await page.locator('#announcement-generation-settings summary').click();
        await expect(page.locator(selector)).toBeVisible();
        await expect(page.locator(Object.values(sections).join(','))).toHaveCount(1);
        await page.waitForFunction(() => window.jQuery.active === 0);
        await page.evaluate(async () => {
            await new Promise(resolve => setTimeout(resolve,400));
            await document.fonts.ready;
        });
        expect.soft(await page.evaluate(() => document.documentElement.scrollWidth),panel).toBeLessThanOrEqual(width);
        if (panel === 'announcement-log') await expect(page.locator('#announcement-journal-status')).toContainText('Часовой пояс');
        if (width === 1366 && browserName === 'chromium' && process.env.MLP552_SHOTS) {
            await page.screenshot({path:path.join(process.env.MLP552_SHOTS,panel+'.png'),animations:'disabled',fullPage:true});
        }
    }
    expect(errors).toEqual([]);
});

test('MLP-552 переходы из постов и карточка из журнала', async ({page}) => {
    await page.goto(base + dashboard('announcements'));
    const [log] = await Promise.all([page.waitForEvent('popup'),page.locator('.announcement-go-journal').click()]);
    await expect(log).toHaveURL(base + dashboard('announcement-log'));
    await expect(log.locator('#announcement-journal-status')).toContainText('Часовой пояс');
    await log.close();
    await page.locator('.announcement-go-settings').click();
    await expect(page).toHaveURL(base + dashboard('announcement-settings'));
    for (const [panel,table] of [['audit','#audit-logs-table'],['moderation','#punished-users-table']]) {
        await page.goto(base + dashboard(panel));
        await page.locator(table + ' a',{hasText:'Claude'}).first().click();
        await expect(page.locator('#user-modal')).toBeVisible();
        await expect(page.locator('#user_login')).toHaveValue('claude550');
    }
});

// MLP-376. Только изолированная БД с выключенными анонсами, тестовым токеном и владельцем.
test('MLP-552 независимые формы, маскирование и откат при ошибках', async ({page}) => {
    test.setTimeout(60000);
    const settings = base + dashboard('announcement-settings');
    const prompts = base + dashboard('prompts');
    await page.goto(settings);
    const form = page.locator('#announcement-settings-form');
    const number = form.locator('#announcements_next_number');
    const time = form.locator('[name=announcements_prepare_time]');
    const enabled = form.locator('#announcements_enabled');
    const token = form.locator('#announcements_token');
    const proxy = form.locator('#announcements_proxy_url');
    const submit = async () => {
        const [response] = await Promise.all([
            page.waitForResponse(r => r.request().postData()?.includes('update_announcements')),
            form.locator('button[type=submit]').click(),
        ]);
        expect(response.ok()).toBe(true);
    };
    const save = async message => {
        await Promise.all([page.waitForNavigation(),submit()]);
        await expect(page.locator('.flash-message')).toContainText(message);
    };
    await expect(enabled).not.toBeChecked();
    for (const input of [token,proxy]) {
        await expect(input).toHaveValue('');
        await expect(input).toHaveAttribute('type','password');
    }
    const original = await number.inputValue();
    const oldTime = await time.inputValue();
    const next = String(Number(original)+1);
    await number.fill(next);
    await save('Расписание обновлено');
    await expect(page).toHaveURL(settings);
    await expect(number).toHaveValue(next);
    await expect(time).toHaveValue(oldTime);
    await expect(token).toHaveAttribute('placeholder','Токен сохранён');
    await expect(token).toHaveValue('');
    await expect(proxy).toHaveValue('');
    await proxy.fill('invalid://example.org');
    await number.fill(String(Number(next)+1));
    await submit();
    await expect(page.locator('.flash-message')).toContainText('Поддерживаются');
    await page.reload();
    await expect(number).toHaveValue(next);
    await proxy.fill('socks5h://127.0.0.1:1');
    await enabled.check();
    await submit();
    await expect(page.locator('.flash-message')).toContainText('Не удалось проверить');
    await page.reload();
    await expect(enabled).not.toBeChecked();
    await expect(number).toHaveValue(next);
    await page.goto(prompts);
    const expand = () => page.locator('#announcement-generation-settings summary').click();
    await expand();
    const length = form.locator('#announcements_main_chars');
    const oldLength = await length.inputValue();
    const changed = oldLength === '711' ? '712' : '711';
    await length.fill(changed);
    await save('Промпты сохранены');
    await expect(page).toHaveURL(prompts);
    await page.goto(settings);
    await expect(number).toHaveValue(next);
    await expect(time).toHaveValue(oldTime);
    await number.fill(original);
    await save('Расписание обновлено');
    await page.goto(prompts);
    await expand();
    await expect(length).toHaveValue(changed);
    await length.fill(oldLength);
    await save('Промпты сохранены');
});

test('MLP-552 период и обновление диагностики', async ({page,browserName}) => {
    await page.setViewportSize({width:1366,height:960});
    await page.goto(base + dashboard('diagnostics'));
    await expect(page.locator('#usage-status')).toContainText('За последние');
    await page.evaluate(() => window.applyFontScale(150));
    const period = page.locator('#usage-days');
    const refresh = page.locator('#usage-refresh');
    await expect(period).toBeVisible();
    await expect(refresh).toHaveClass(/btn-primary/);
    await page.evaluate(async () => {
        await new Promise(resolve => setTimeout(resolve,400));
        await document.fonts.ready;
    });
    const fits = await period.evaluate(select => {
        const style = getComputedStyle(select);
        const context = document.createElement('canvas').getContext('2d');
        context.font = style.fontSize + ' ' + style.fontFamily;
        const room = select.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
        return parseFloat(style.paddingRight) >= 2 * parseFloat(style.fontSize)
            && Array.from(select.options).every(option => context.measureText(option.text).width <= room + 1);
    });
    expect(fits).toBe(true);
    const updated = () => page.waitForResponse(r => r.request().postData()?.includes('get_llm_usage'));
    await Promise.all([updated(),period.selectOption('90')]);
    await expect(page.locator('#usage-status')).toContainText('90');
    await Promise.all([updated(),refresh.click()]);
    await expect(page.locator('#usage-status')).toContainText('90');
    if (browserName === 'chromium' && process.env.MLP552_SHOTS) {
        await page.locator('.usage-heading').screenshot({path:path.join(process.env.MLP552_SHOTS,'diagnostics.png')});
    }
});
