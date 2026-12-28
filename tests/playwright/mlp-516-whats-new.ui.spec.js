const {dashboard} = require('./dashboard-pages');
const {test, expect} = require('@playwright/test');
const {randomUUID} = require('node:crypto');
const {execFileSync} = require('node:child_process');
const {mkdirSync, readdirSync, readFileSync} = require('node:fs');
const path = require('node:path');

const repo = path.resolve(__dirname, '../..');
const base = 'http://127.0.0.1:8516';
const draftDir = path.join(repo, 'src/Domain/WhatsNewDrafts');
const drafts = readdirSync(draftDir).filter(name => name.endsWith('.json'))
    .map(name => JSON.parse(readFileSync(path.join(draftDir, name), 'utf8')));
const tvTitle = require('../../src/Domain/WhatsNewDrafts/fullscreen-chat.json').title;
const playlistTitle = require('../../src/Domain/WhatsNewDrafts/upcoming-playlist.json').title;
const shots = process.env.MLP516_SCREENSHOTS;

test.use({serviceWorkers: 'block', viewport: {width: 1512, height: 982}});
test.beforeEach(async ({context}) => {
    await context.route('**/*', route => {
        const url = new URL(route.request().url());
        return url.origin === base ? route.continue() : route.abort();
    });
});

async function login(page, role) {
    const start = await page.request.get(base + '/login.php');
    const csrf = (await start.text()).match(/name="csrf-token" content="([^"]+)"/)[1];
    const reply = await page.request.post(base + '/api.php', {form: {
        action: 'login', username: 'synthetic516' + role, password: 'Local516Fixture', csrf_token: csrf,
    }});
    expect((await reply.json()).success).toBe(true);
    const consent = await page.request.post(base + '/api.php', {form: {
        action: 'privacy_choices', analytics: '0', external_media: '0', csrf_token: csrf,
    }});
    expect((await consent.json()).success).toBe(true);
    return csrf;
}

async function openCatalogue(page, audience = 'viewer', entry = '') {
    const url = new URL(dashboard('whats-new'), base);
    url.searchParams.set('wn_audience', audience);
    if (entry) url.searchParams.set('wn_entry', entry);
    await page.goto(url.href, {waitUntil: 'domcontentloaded'});
    await expect(page.locator('#whats-new-heading')).toBeVisible();
}

async function capture(page, browserName, name) {
    if (!shots || browserName !== 'chromium') return;
    mkdirSync(shots, {recursive: true});
    for (const viewport of [{width: 1512, height: 982}, {width: 1920, height: 945}]) {
        await page.setViewportSize(viewport);
        await page.reload({waitUntil: 'load'});
        await page.locator('.whats-new-card').evaluate(async card => {
            await document.fonts.ready;
            const bounds = card.getBoundingClientRect();
            const offset = Math.min(bounds.top - 12, bounds.bottom + 12 - innerHeight);
            window.scrollBy({top: offset, behavior: 'instant'});
            await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        });
        await expect(page.locator('#tab-whats-new')).toHaveCSS('opacity', '1');
        await page.screenshot({path: path.join(shots, name + '-' + viewport.width + 'x' + viewport.height + '.png'), animations: 'disabled'});
    }
}

test('Поставка справок загружается один раз и разделяется по аудиториям', async ({page, browserName}) => {
    // The CLI additionally checks Docker, the owned workspace marker and the synthetic DB.
    execFileSync('bash', [path.join(repo, 'tests/helpers/whats_new_environment.sh'),
        'exec', 'php', 'tests/helpers/whats_new_fixture.php', 'reset-catalogue']);
    const csrf = await login(page, 'admin');
    await page.goto(base + dashboard('settings'), {waitUntil: 'domcontentloaded'});
    const tile = page.locator('.dashboard-tabs a[href="' + dashboard('whats-new') + '"]');
    const neighbor = page.locator('.dashboard-tabs a[href="' + dashboard('menu') + '"]');
    await expect(tile).toHaveJSProperty('tagName', 'A');
    await expect(tile).toHaveJSProperty('tabIndex', await neighbor.evaluate(el => el.tabIndex));
    await expect(tile.locator('.label')).toHaveCSS('text-decoration-line', 'none');
    await tile.click();
    const panel = page.locator('#tab-whats-new');
    const add = panel.getByRole('button', {name: 'Добавить черновиками'});
    await expect(panel.locator('#whats-new-missing')).toHaveText(String(drafts.length));
    await add.click();
    await expect(panel.locator('#whats-new-missing')).toHaveText('0');
    await expect(add).toBeDisabled();
    const rows = panel.locator('#whats-new-list tbody tr');
    const viewerCount = drafts.filter(draft => draft.audience === 'viewer').length;
    await expect(rows).toHaveCount(viewerCount);
    await expect(rows.filter({hasText: 'Черновик'})).toHaveCount(viewerCount);
    const repeat = await page.request.post(base + '/api.php', {form: {action: 'import_whats_new', csrf_token: csrf}});
    expect((await repeat.json()).data.added).toBe(0);
    await page.reload({waitUntil: 'domcontentloaded'});
    await expect(rows).toHaveCount(viewerCount);
    await capture(page, browserName, 'viewer-list');
    await panel.getByRole('link', {name: tvTitle, exact: true}).click();
    await expect(panel.getByLabel('Название', {exact: true})).toHaveValue(tvTitle);
    await expect(panel.locator('#whats-new-terms')).toContainText('Крупный текст');
    await capture(page, browserName, 'fullscreen-help');
    await panel.getByRole('link', {name: 'Справочник админа', exact: true}).click();
    await expect(rows).toHaveCount(drafts.length - viewerCount);
    await expect(panel.getByRole('columnheader', {name: 'Публикация'})).toHaveCount(0);
    await expect(panel.getByRole('button', {name: 'Анонсировать в чат'})).toHaveCount(0);
    await capture(page, browserName, 'admin-list');
    await panel.getByRole('link', {name: playlistTitle, exact: true}).click();
    await expect(panel.getByRole('button', {name: 'Опубликовать'})).toHaveCount(0);
    await expect(panel.locator('[name=aliases], [name=list_line]')).toHaveCount(0);
    await panel.getByLabel('Полный текст').fill('Изменённая справка администратора.');
    const revision = Number(await panel.locator('#whats-new-editor [name=revision]').inputValue());
    await panel.getByRole('button', {name: 'Сохранить', exact: true}).click();
    await expect(panel.locator('#whats-new-editor [name=revision]')).toHaveValue(String(revision + 1));
    await expect(panel.getByLabel('Полный текст')).toHaveValue('Изменённая справка администратора.');
});

test('Создание, правка, публикация и снятие сохраняют текст и проверяют ревизию', async ({page, context}) => {
    await login(page, 'admin');
    await openCatalogue(page);
    const panel = page.locator('#tab-whats-new');
    const editor = page.locator('#whats-new-editor');
    await panel.getByRole('link', {name: 'Новая справка', exact: true}).click();
    const title = 'Инструкция <i>плеера</i> ' + randomUUID().slice(0, 8);
    const body = 'Нажми «Чат», затем «<b>Читать</b>». Снова открой «Чат».';
    await editor.getByLabel('Название', {exact: true}).fill(title);
    await editor.getByLabel('Строка списка').fill('Инструкция к плееру');
    await editor.getByLabel('Полный текст').fill('Выбери «0».');
    await expect(panel.locator('#whats-new-terms')).toHaveText('0');
    await editor.getByLabel('Полный текст').fill(body);
    await expect(panel.locator('#whats-new-terms')).toHaveText('Чат, <b>Читать</b>');
    await expect(panel.locator('#whats-new-terms b')).toHaveCount(0);
    await editor.getByLabel('Синонимы', {exact: false}).fill('плеер, настройка');
    await editor.getByLabel('Задача').fill('MLP-516');
    await editor.getByLabel('Дата выпуска (UTC)').fill('2026-12-10T17:55:14');
    await editor.getByRole('button', {name: 'Сохранить черновик'}).click();
    await expect(editor.locator('[name=id]')).not.toHaveValue('0');
    await expect(editor.getByLabel('Полный текст')).toHaveValue(body);
    const stale = await context.newPage();
    try {
        await stale.goto(page.url(), {waitUntil: 'domcontentloaded'});
        await expect(stale.locator('#whats-new-editor [name=revision]')).toHaveValue('1');
        await editor.getByLabel('Строка списка').fill('Новая версия инструкции');
        await editor.getByLabel('Полный текст').fill('Выбери «0».');
        await expect(panel.getByRole('button', {name: 'Опубликовать'})).toBeDisabled();
        await expect(panel.locator('#whats-new-unsaved')).toBeVisible();
        await editor.getByRole('button', {name: 'Сохранить черновик'}).click();
        await expect(editor.locator('[name=revision]')).toHaveValue('2');
        await expect(panel.locator('#whats-new-terms')).toHaveText('0');
        await stale.locator('#whats-new-editor [name=title]').fill('Устаревшая правка');
        await stale.getByRole('button', {name: 'Сохранить черновик'}).click();
        await expect(stale.locator('#whats-new-feedback')).toContainText('Справка уже изменилась');
        await expect(stale.locator('#whats-new-editor [name=title]')).toHaveValue('Устаревшая правка');
    } finally {
        await stale.close();
    }
    await panel.getByRole('button', {name: 'Опубликовать'}).click();
    await expect(editor.locator('[name=revision]')).toHaveValue('3');
    await panel.getByRole('link', {name: 'К списку справок', exact: false}).click();
    const row = panel.getByRole('row').filter({has: page.getByRole('link', {name: title, exact: true})});
    await expect(row).toContainText('Опубликовано');
    await expect(row.locator('i')).toHaveCount(0);
    await row.getByRole('link').click();
    await expect(editor.getByLabel('Строка списка')).toHaveValue('Новая версия инструкции');
    await panel.getByRole('button', {name: 'Снять с публикации'}).click();
    await expect(editor.locator('[name=revision]')).toHaveValue('4');
    await expect(panel.getByRole('button', {name: 'Опубликовать'})).toBeEnabled();
});

test('Прямой запрос к странице и действиям запрещён гостю и зрителю', async ({page}) => {
    await page.goto(base + dashboard('whats-new', {wn_audience:'admin'}), {waitUntil: 'domcontentloaded'});
    await expect(page).toHaveURL(/\/login\.php\?redirect=/);
    const csrf = await login(page, 'user');
    const denied = await page.goto(base + dashboard('whats-new', {wn_audience:'admin'}), {waitUntil: 'domcontentloaded'});
    expect(denied.status()).toBe(403);
    await expect(page.locator('#tab-whats-new')).toHaveCount(0);
    for (const action of ['import_whats_new', 'save_whats_new', 'publish_whats_new', 'announce_whats_new']) {
        const result = await page.request.post(base + '/api.php', {form: {action, csrf_token: csrf}});
        expect(result.status()).toBe(403);
        expect((await result.json()).success).toBe(false);
    }
});

test('Панель команд показывает тип и выключенное состояние /чтонового', async ({page}) => {
    await login(page, 'admin');
    await page.goto(base + dashboard('bot-commands'), {waitUntil: 'domcontentloaded'});
    const bot = page.locator('#tab-bot-commands');
    const command = bot.getByRole('row').filter({hasText: '/чтонового'});
    await expect(command).toContainText('Что нового');
    await command.locator('button[data-cmd]').click();
    await expect(bot.locator('#handler_type')).toHaveValue('whats_new');
    await expect(bot.locator('#command_is_active')).not.toBeChecked();
});

function chatFixture(...args) {
    const output = execFileSync('bash', [path.join(repo, 'tests/helpers/whats_new_environment.sh'),
        'exec', 'php', 'tests/helpers/whats_new_chat_fixture.php', ...args], {encoding: 'utf8'});
    return JSON.parse(output);
}

async function sendChat(page, message, expectedRoute, repeat = false) {
    await page.locator('#chat-input').fill(message);
    const sent = page.waitForResponse(response => response.url().endsWith('/api.php') &&
        response.request().postData()?.includes('action=send_message'));
    await page.locator('#chat-form button[type=submit]').click();
    const original = await sent;
    const receipt = await original.json();
    expect(receipt.success).toBe(true);
    if (repeat) {
        const duplicate = await page.request.post(base + '/api.php', {
            headers: {'X-CSRF-Token': await original.request().headerValue('x-csrf-token')},
            form: Object.fromEntries(new URLSearchParams(original.request().postData())),
        });
        expect(await duplicate.json()).toEqual(receipt);
    }
    await expect(page.locator('#chat-input')).toHaveValue('');
    await expect.poll(() => chatFixture('routes', message)).toEqual([expectedRoute]);
}

test.describe('Доставка справок в чат', () => {
    test.beforeEach(async ({page}) => {
        await page.route('**/chat_stream.php*', route => route.abort());
    });
    test.afterEach(() => { chatFixture('cleanup'); });

    for (const retry of [false, true]) {
        test(retry ? 'Повторить анонс после сбоя и перезагрузки страницы'
            : 'Анонсировать справку кнопкой и прочитать сообщение в чате', async ({page}) => {
            await login(page, 'admin');
            const {bot} = chatFixture('setup');
            await openCatalogue(page);
            const row = page.locator('#whats-new-list tbody tr').filter({has: page.getByRole('link', {name: 'Рисунок на тестовом экране', exact: true})});
            await row.getByRole('button', {name: 'Анонсировать в чат'}).click();
            await expect(row).toContainText('В очереди');
            if (retry) {
                chatFixture('disable');
                chatFixture('tick', 'disabled');
                await page.reload({waitUntil: 'domcontentloaded'});
                await expect(row).toContainText('Сбой');
                await expect(row).toContainText('Бот');
                chatFixture('enable');
                await row.getByRole('button', {name: 'Повторить'}).click();
                await expect(row).toContainText('В очереди');
            }
            expect(chatFixture('tick', 'article')).toContain('synthetic/main');
            await page.reload({waitUntil: 'domcontentloaded'});
            await expect(row).toContainText('Анонсировано');
            await expect(row.getByRole('button', {name: /Повторить|Анонсировать в чат/})).toHaveCount(0);
            await page.goto(base + '/chat_popup.php', {waitUntil: 'domcontentloaded'});
            await expect(page.locator(`.chat-message[data-user-id="${bot}"] .chat-text`)
                .filter({hasText: 'Нажми Панель и выбери Экран.'})).toBeVisible();
        });
    }

    test('Свободные обращения к Лире сохраняют обычный маршрут mention', async ({page}) => {
        await login(page, 'user');
        chatFixture('setup');
        await page.goto(base + '/chat_popup.php', {waitUntil: 'domcontentloaded'});
        // «Рисунок» входит в название опубликованной статьи, но не является её названием или синонимом.
        for (const message of ['Лира, расскажи о себе', 'Лира, что за дела?', 'Лира, рисунок', 'Лира, расскажи о погоде']) {
            await sendChat(page, message, 'mention');
        }
    });

    test('Адресный вопрос по словоформе открывает справку, одно слово из названия сохраняет mention', async ({page}) => {
        await login(page, 'user');
        chatFixture('setup');
        await page.goto(base + '/chat_popup.php', {waitUntil: 'domcontentloaded'});
        await sendChat(page, 'Лира, расскажи о телевизоре', 'whats_new:detail');
        await sendChat(page, 'Лира, что за рисунок?', 'mention');
    });

    const choices = [
        ['Выбрать справку коротким номером после списка', entry => String(entry)],
        ['Выбрать справку цитатой списка', entry => `расскажи о ${entry}`, true],
        ['Выбрать справку по фразе «расскажи о номере» в личном окне', entry => `расскажи о ${entry}`],
        ['Найти справку по части строки в цитате списка', () => 'расскажи о плеере с клавиатуры', true],
        ['Найти справку по синониму в личном окне', () => 'что за телевизор'],
    ];
    for (const [name, question, quoted = false] of choices) {
        test(name, async ({page}) => {
            await login(page, 'user');
            const {entry, bot} = chatFixture('setup');
            await page.goto(base + '/chat_popup.php', {waitUntil: 'domcontentloaded'});
            await sendChat(page, '/чтонового', 'whats_new:list');
            chatFixture('tick', 'list');
            await page.reload({waitUntil: 'domcontentloaded'});
            const list = page.locator(`.chat-message[data-user-id="${bot}"]`).filter({hasText: `№${entry} — Новый экран в плеере`});
            await expect(list).toBeVisible();
            const text = list.locator('.chat-text');
            await expect(text).toContainText(/номер/iu);
            await expect(text).toContainText(/(?:5|пять|пяти)\s+минут/iu);
            await expect(text).toContainText(/позже|позднее|потом|после (?:этого|пяти|5)|когда верн[её]шься/iu);
            await expect(text).toContainText(/цитир|цитат/iu);
            if (quoted) {
                await list.hover();
                await list.locator('.quote-btn').click();
                await expect(page.locator('#quote-preview-area')).toBeVisible();
            }
            const query = question(entry);
            await sendChat(page, query, 'whats_new:detail', quoted);
            expect(chatFixture('tick', 'article')).toContain('synthetic/main');
            await page.reload({waitUntil: 'domcontentloaded'});
            const replies = page.locator(`.chat-message[data-user-id="${bot}"] .chat-text`).filter({hasText: 'Нажми Панель и выбери Экран.'});
            await expect(replies).toHaveCount(1);
            await expect(replies).toBeVisible();
            if (quoted) expect(chatFixture('selection-counts', query)).toEqual({sources: 1, mentions: 0});
        });
    }
});
