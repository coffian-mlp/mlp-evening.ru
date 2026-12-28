const {dashboard} = require('./dashboard-pages');
const {test, expect} = require('@playwright/test');
const {execFileSync} = require('child_process');
const fs = require('fs');
const path = require('path');
const {BASE, login} = require('./mlp-360-helpers');

const root = path.resolve(__dirname, '../..');
const accounts = path.join(root, 'docs/private/mlp425-local.json');
const initialized = new WeakSet();
const output = path.join(root, 'docs/tests/MLP-535');
const users = () => JSON.parse(fs.readFileSync(accounts, 'utf8')).users;
const due = (new Date().getUTCFullYear() + 2) + '-12-24T19:00';
const editor = page => page.locator('#announcement-new-editor');
const card = page => page.locator('article.announcement-manual-post').first();
const fixture = (name, mode) => execFileSync('docker', [
    'compose', '-p', 'mlp535', 'exec', '-T', 'php', 'php', 'tests/playwright/' + name + '-fixture.php', mode,
], {cwd:root, encoding:'utf8'});

test.use({serviceWorkers:'block', launchOptions:{args:['--no-proxy-server'], firefoxUserPrefs:{'network.proxy.type':0}}});
test.beforeEach(async ({page}) => {
    if (!BASE || !['localhost', '127.0.0.1'].includes(new URL(BASE).hostname)) throw Error('Isolated localhost required');
    if (fs.existsSync(accounts)) throw Error('Existing fixture detected');
    fixture('mlp-425-reasoning', 'setup');
    initialized.add(page);
    fs.mkdirSync(output, {recursive:true});
    await page.route(/^https?:/, route => new URL(route.request().url()).origin === new URL(BASE).origin ? route.continue() : route.abort());
    await login(page.request, users().admin);
    await page.goto(BASE + dashboard('announcements'), {waitUntil:'domcontentloaded'});
    if (await page.locator('#privacy-panel').isVisible()) await page.locator('[data-privacy-necessary]').click();
    await expect(page.locator('#announcement-posts')).toBeVisible();
    page.on('dialog', dialog => dialog.accept());
});
test.afterEach(({page}) => {
    if (!initialized.has(page)) return;
    fixture('mlp-535-announcements', 'cleanup');
    fixture('mlp-425-reasoning', 'cleanup');
});

async function compose(page, caption) {
    await page.getByRole('button', {name:'Новый анонс', exact:true}).click();
    const form = editor(page);
    await expect(form).toBeVisible();
    await form.locator('[name=due_date]').fill(due.slice(0,10));
    await form.locator('[name=due_time]').fill('19:00');
    if (caption) await form.locator('[name=caption]').fill(caption);
    return form;
}

async function submit(page, form, operation) {
    const updated = page.waitForEvent('domcontentloaded');
    await form.locator('button[value=' + operation + ']').click();
    await updated;
}

// Synthesize a small fixture in the browser. No external images or model calls.
async function upload(page, width = 420, height = 220) {
    const data = await page.evaluate(([w,h]) => {
        const canvas = document.createElement('canvas');
        canvas.width = w;
        canvas.height = h;
        const ctx = canvas.getContext('2d');
        const sky = ctx.createLinearGradient(0, 0, 0, h);
        sky.addColorStop(0, '#553a94');
        sky.addColorStop(1, '#ffb883');
        ctx.fillStyle = sky;
        ctx.fillRect(0, 0, w, h);
        ctx.fillStyle = '#fff0bf';
        ctx.beginPath();
        ctx.arc(285, 110, 48, 0, 2*Math.PI);
        ctx.fill();
        ctx.fillStyle = '#382f65';
        ctx.beginPath();
        ctx.moveTo(0, 100);
        ctx.quadraticCurveTo(250, 200, 420, 115);
        ctx.lineTo(420, h);
        ctx.lineTo(0, h);
        ctx.fill();
        return canvas.toDataURL().split(',')[1];
    }, [width,height]);
    return {name:'sunset.png', mimeType:'image/png', buffer:Buffer.from(data, 'base64')};
}

async function checkWidth(page, region) {
    await page.setViewportSize({width:360, height:840});
    for (const scale of [100, 150]) {
        await page.evaluate(n => window.applyFontScale(n), scale);
        const overflow = await region.evaluate(el => [el, ...el.querySelectorAll('button, input, textarea, img, h4, output')]
            .filter(node => node.getClientRects().length && (node.getBoundingClientRect().left < -1 || node.getBoundingClientRect().right > innerWidth + 1))
            .map(node => node.name || node.className));
        expect(overflow).toEqual([]);
        await expect(region.locator('button:visible').first()).toHaveCSS('font-size', scale === 150 ? '21px' : '14px');
    }
}

test('MLP-535 полностью ручной пост с загруженной картинкой, предпросмотр и 360 px', async ({page, browserName}) => {
    const form = await compose(page, 'Зимний вечер\nПриглашаем встретить праздник вместе!');
    await form.locator('[name=image_mode][value=upload]').check();
    const schedule = form.locator('button[value=manual_schedule]');
    await expect(schedule).toBeDisabled();
    await form.locator('input[type=file]').setInputFiles(await upload(page));
    const preview = form.locator('img');
    await expect(preview).toBeVisible();
    await expect.poll(() => preview.evaluate(el => el.naturalWidth)).toBe(420);
    await expect(schedule).toBeEnabled();
    await form.screenshot({path:path.join(output, browserName + '-form.png'), animations:'disabled'});
    await checkWidth(page, form);
    await form.screenshot({path:path.join(output, browserName + '-form-360.png'), animations:'disabled'});
    await submit(page, form, 'manual_save');
    const post = card(page);
    await expect(post.locator('h4')).toContainText('Вручную');
    await expect(post.locator('h4')).toContainText('Зимний вечер');
    await expect(post.locator('h4')).not.toContainText('Приглашаем');
    await expect(post).toContainText('Готов, ожидает отправки в личку');
    await expect(post.locator('.announcement-regenerate')).toHaveCount(0);
    const image = post.locator('.announcement-preview img');
    await expect(image).toHaveAttribute('src', /^\/upload\/lyra\/[\w-]+\.jpg$/);
    const url = await image.getAttribute('src');
    const response = await page.request.get(BASE + url);
    expect((await response.body()).subarray(0, 3).toString('hex')).toBe('ffd8ff');
    await checkWidth(page, post);
    await page.locator('#announcement-posts').screenshot({path:path.join(output, browserName + '-list-360.png'), animations:'disabled'});
    await page.setViewportSize({width:1200, height:900});
    await page.evaluate(() => window.applyFontScale(100));
    await submit(page, post, 'approve');
    await expect(post).toContainText('Одобрен, запланирован');
    await page.locator('#announcement-posts').screenshot({path:path.join(output, browserName + '-list.png'), animations:'disabled'});
    await post.locator('.announcement-edit-post').click();
    const edit = post.locator('.announcement-editor');
    await edit.locator('[name=due_time]').fill('19:30');
    await submit(page, edit, 'manual_save');
    await expect(post).toContainText('Готов, ожидает отправки в личку');
    await expect(post).toContainText('19:30');
    await expect(image).toHaveAttribute('src', url);
});

test('MLP-535 текст без картинки, планирование и отмена', async ({page}) => {
    const form = await compose(page, '<b>Обычный текст</b> 🌙');
    await form.locator('[name=expires_date]').fill(due.slice(0,10));
    await form.locator('[name=expires_time]').fill('20:45');
    await submit(page, form, 'manual_schedule');
    const post = card(page);
    await expect(post).toContainText('Одобрен, запланирован');
    await expect(post.locator('.announcement-caption')).toHaveText('<b>Обычный текст</b> 🌙');
    await expect(post.locator('.announcement-preview img, .announcement-regenerate')).toHaveCount(0);
    await expect(post).toContainText('20:45');
    await submit(page, post, 'cancel');
    await expect(post).toContainText('Отменён');
    await expect(post.locator('button')).toHaveCount(0);
});

test('MLP-535 текст по заданию, правка вручную и одобрение новой версии', async ({page}) => {
    const form = await compose(page);
    await form.locator('[name=text_mode][value=generate]').check();
    await form.locator('[name=text_prompt]').fill('Поздравить читателей с праздником');
    await expect(form.locator('button[value=manual_schedule]')).toBeDisabled();
    await submit(page, form, 'manual_save');
    const post = card(page);
    await expect(post).toContainText('В очереди: текст');
    fixture('mlp-535-announcements', 'generate');
    await page.reload({waitUntil:'domcontentloaded'});
    await expect(post.locator('.announcement-caption')).toHaveText('С праздником!');
    await expect(post.locator('button[value=text]')).toHaveCount(1);
    await expect(post.locator('button[value=image], button[value=both]')).toHaveCount(0);
    await post.locator('.announcement-edit-post').click();
    const edit = post.locator('.announcement-editor');
    await edit.locator('[name=text_mode][value=manual]').check();
    await expect(edit.locator('[name=caption]')).toHaveValue('С праздником!');
    await edit.locator('[name=caption]').fill('С наступающим Новым годом!');
    await submit(page, edit, 'manual_schedule');
    await expect(post).toContainText('Одобрен, запланирован');
    await expect(post.locator('.announcement-caption')).toHaveText('С наступающим Новым годом!');
    await expect(post.locator('.announcement-regenerate')).toHaveCount(0);
});

test('MLP-535 счётчик UTF-16 и запрос картинки по тексту', async ({page}) => {
    const form = await compose(page, 'x'.repeat(4094) + '🌙');
    const count = form.locator('output');
    await expect(count).toContainText('0 из 4096');
    await expect(form.locator('button[value=manual_schedule]')).toBeEnabled();
    await form.locator('[name=image_mode][value=generate]').check();
    await expect(count).toContainText('3072');
    await expect(form.locator('button[value=manual_save]')).toBeDisabled();
    await form.locator('[name=caption]').fill('x'.repeat(1022) + '🌙');
    await expect(count).toContainText('0 из 1024');
    await expect(form.locator('button[value=manual_schedule]')).toBeDisabled();
    await submit(page, form, 'manual_save');
    await expect(card(page)).toContainText('В очереди: изображение');
    await expect(card(page).locator('button[value=approve]')).toHaveCount(0);
});

test('MLP-535 загрузка требует администратора и CSRF, проверяет содержимое, размер и стороны', async ({page,browser}) => {
    const file = await upload(page);
    const send = async (ctx, csrf, image) => (await ctx.post(BASE + '/api.php', {
        multipart:{action:'announcement_post_action', operation:'manual_save', due_at:due, text_mode:'manual',
            caption:'Тест загрузки', image_mode:'upload', image, csrf_token:csrf},
    })).json();
    expect((await send(page.request, '', file)).message).toContain('безопасности');
    const other = await browser.newContext();
    try {
        const csrf = await login(other.request, users().user);
        expect((await send(other.request, csrf, file)).message).toBe('Access Denied');
    } finally {
        await other.close();
    }
    const csrf = await page.locator('meta[name=csrf-token]').getAttribute('content');
    for (const bad of [
        {...file, buffer:Buffer.from('plain text')},
        {...file, buffer:Buffer.concat([file.buffer, Buffer.alloc(10*1024*1024)])},
        await upload(page, 9500, 501),
        await upload(page, 421, 20),
    ]) {
        const result = await send(page.request, csrf, bad);
        expect(result.success).toBe(false);
    }
    await page.reload({waitUntil:'domcontentloaded'});
    await expect(card(page)).toHaveCount(0);
});
