const {test, expect} = require('@playwright/test');
const {dashboard} = require('./dashboard-pages');
const path = require('node:path');

// Локальный стенд с MLP_LOGIN/MLP_PASS администратора и демокомандами.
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

async function save(page, form, action) {
    const response = page.waitForResponse(r => r.url().endsWith('/api.php') && r.request().postData()?.includes(action));
    await form.locator('button[type=submit]').click();
    const result = await response;
    expect(result.ok()).toBe(true);
    // Команда сразу перезагружает документ при success. Chromium удаляет тело XHR при навигации.
    if (action !== 'save_bot_command') expect((await result.json()).success).toBe(true);
}

const pages = {
    bot: '[name=ai_system_prompt]', behavior: '[name=ai_context_messages]', models: '#ai_fast_model',
    artist: '[name=ai_image_model]', memory: '[name=ai_memory_interval]', 'bot-commands': '#bot-command-form',
    diagnostics: '#llm-usage', control: '[name=stream_command_owner_id]', backlog: '#fb-count',
};
const reads = {memory:['get_memory'], diagnostics:['get_llm_usage','get_lyra_metrics'], backlog:['get_feedback']};

for (const width of [390,1366]) test('MLP-551 вкладки и сохранение ' + width, async ({page, browserName}) => {
    test.setTimeout(120000);
    await page.setViewportSize({width, height:width === 390 ? 844 : 960});
    const ready = async () => {
        await page.waitForLoadState('load');
        await page.evaluate(async () => {
            await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
            await document.fonts.ready;
        });
    };
    await ready();
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    page.on('console', msg => { if (msg.type() === 'error') errors.push(msg.text()); });
    const requests = [];
    page.on('request', r => {
        const action = new URLSearchParams(r.postData() || '').get('action');
        if (Object.values(reads).flat().includes(action)) requests.push(action);
    });
    for (const [panel, selector] of Object.entries(pages)) {
        requests.length = 0;
        const url = base + dashboard(panel);
        const legacy = ['bot','bot-commands'].includes(panel);
        if (legacy) await page.evaluate(id => { location.hash = 'tab-' + id; }, panel);
        else await page.goto(url);
        await expect(page).toHaveURL(url);
        await expect(page.locator('#tab-' + panel)).toBeVisible();
        await ready();
        await expect(page.locator(selector)).toBeVisible();
        if (panel === 'memory') await expect(page.locator('#mem-count')).toContainText('в выборке');
        if (panel === 'backlog') await expect(page.locator('#fb-count')).toContainText('в выборке');
        if (panel === 'diagnostics') {
            await expect(page.locator('#lyra-metrics')).toContainText('Воркер');
            await expect(page.locator('#usage-status')).toContainText('За последние');
        }
        expect(requests.sort()).toEqual(reads[panel] || []);
        expect.soft(await page.evaluate(() => document.documentElement.scrollWidth), panel).toBeLessThanOrEqual(width);
        if (width === 1366 && browserName === 'chromium' && process.env.MLP551_SHOTS && url.includes('section=bot')) {
            await page.screenshot({path:path.join(process.env.MLP551_SHOTS, new URL(url).searchParams.get('tab') + '.png'),
                animations:'disabled', fullPage:true});
        }
        if (panel === 'bot-commands') {
            await page.locator('button[data-cmd]').first().click();
            await expect(page.locator('#cancel-edit-btn')).toBeVisible();
            await Promise.all([page.waitForEvent('framenavigated'), save(page, page.locator(selector), 'save_bot_command')]);
        } else if (panel === 'diagnostics') {
            await page.locator('.usage-pricing summary').click();
            await save(page, page.locator('#usage-rates-form'), 'save_llm_usage_rates');
        } else if (panel !== 'backlog') {
            await save(page, page.locator('form').filter({has:page.locator(selector)}), 'update_settings');
        }
        await expect(page).toHaveURL(url);
        await expect(page.locator(selector)).toBeVisible();
        await ready();
    }
    expect(errors).toEqual([]);
});

// Одноразовая БД без сохранённых ключей. Серверная проверка всех восьми полей — integration_lyra_pages.php.
test('MLP-551 состояние секрета после сохранения и удаления', async ({page}) => {
    for (const [panel, key] of [['models','ai_proxy_url'], ['auth','telegram_bot_token'], ['auth','smtp_pass']]) {
        await page.goto(base + dashboard(panel));
        const input = page.locator('[name="' + key + '"]');
        const status = page.locator('[data-secret="' + key + '"] span');
        const clear = page.locator('[name="clear_' + key + '"]');
        const form = page.locator('form').filter({has:input});
        await expect(status).toHaveText('не задан');
        await expect(clear).toBeHidden();
        await input.fill('synthetic-' + Date.now());
        await save(page, form, 'update_settings');
        await expect(status).toHaveText('задан');
        await expect(clear).toBeVisible();
        await expect(input).toHaveValue('');
        await save(page, form, 'update_settings');
        await page.reload();
        await expect(status).toHaveText('задан');
        await expect(clear).toBeVisible();
        await expect(input).toHaveValue('');
        await clear.check();
        await save(page, form, 'update_settings');
        await expect(clear).toBeHidden();
        await expect(clear).not.toBeChecked();
        await expect(status).toHaveText('не задан');
        await page.reload();
        await expect(status).toHaveText('не задан');
    }
});
