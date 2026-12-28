const {dashboard} = require('./dashboard-pages');
const {test, expect} = require('@playwright/test');
const {execFileSync} = require('child_process');
const fs = require('fs');
const path = require('path');
const {BASE, login} = require('./mlp-360-helpers');
const root = path.resolve(__dirname, '../..');
const output = path.join(root, 'docs/tests/MLP-537');
const accounts = path.join(root, 'docs/private/mlp425-local.json');
const fixture = (mode, name='mlp-537-announcements') => execFileSync('docker', [
    'compose','-p','mlp537','exec','-T','php','php','tests/playwright/'+name+'-fixture.php',mode,
], {cwd:root,encoding:'utf8'});
const initialized = new WeakSet();
const main = page => page.locator('article.announcement-post').filter({hasText:'Основной анонс'}).first();
test.use({serviceWorkers:'block',launchOptions:{args:['--no-proxy-server'],firefoxUserPrefs:{'network.proxy.type':0}}});
test.beforeEach(async ({page}) => {
    if (!BASE || !['127.0.0.1','localhost'].includes(new URL(BASE).hostname) || fs.existsSync(accounts)) throw Error('Isolated localhost required');
    fixture('setup','mlp-425-reasoning');
    initialized.add(page);
    fixture('setup');
    fs.mkdirSync(output,{recursive:true});
    await page.route(/^https?:/, route => new URL(route.request().url()).origin===new URL(BASE).origin ? route.continue() : route.abort());
    await login(page.request,JSON.parse(fs.readFileSync(accounts,'utf8')).users.admin);
    page.on('dialog',dialog => dialog.accept());
});
test.afterEach(({page}) => {
    if (!initialized.has(page)) return;
    try { fixture('cleanup'); } finally { fixture('cleanup','mlp-425-reasoning'); }
});
async function open(page, state) {
    if (state) fixture(state);
    await page.goto(BASE+dashboard('announcements'),{waitUntil:'domcontentloaded'});
    if (await page.locator('#privacy-panel').isVisible()) await page.locator('[data-privacy-necessary]').click();
    await page.getByRole('button',{name:'Новый анонс',exact:true}).click();
    const form = page.locator('#announcement-new-editor');
    await expect(form.locator('[name=event]')).toHaveValue('');
    await expect(form.locator('.custom-select-wrapper')).toHaveCount(0);
    await form.locator('[name=event]').selectOption({index:1});
    await form.locator('[name=caption]').fill('Встречаемся в субботу!\nНачало в 19:00 по Москве.');
    return form;
}
async function submit(page, form, op) {
    await Promise.all([page.waitForEvent('domcontentloaded'),form.locator('[value='+op+']').click()]);
}
async function checkPreview(preview) {
    await expect(preview).toBeVisible();
    const colors=await preview.evaluate(el=>({
        background:getComputedStyle(el).backgroundColor,
        text:getComputedStyle(el).color,
        label:getComputedStyle(el,'::before').color,
        title:getComputedStyle(el,'::before').content,
    }));
    expect(colors.title).toContain('Предпросмотр');
    const luminance = color => {
        // Require an opaque panel so contrast is independent of the page background.
        expect(color).toMatch(/^rgb\(\d+, \d+, \d+\)$/);
        const [r,g,b]=color.match(/\d+/g).map(value=>{
            const c=Number(value)/255;
            return c<=0.04045 ? c/12.92 : ((c+0.055)/1.055)**2.4;
        });
        return 0.2126*r+0.7152*g+0.0722*b;
    };
    const bg=luminance(colors.background);
    expect(bg).toBeGreaterThan(0.8);
    for (const foreground of [colors.text,colors.label]) {
        expect((bg+0.05)/(luminance(foreground)+0.05)).toBeGreaterThanOrEqual(4.5);
    }
    expect(await preview.evaluate(el=>el.scrollWidth<=el.clientWidth)).toBe(true);
}
async function narrow(page, area, browserName) {
    await page.setViewportSize({width:360,height:840});
    for (const scale of [150,100]) {
        await page.evaluate(n=>window.applyFontScale(n),scale);
        await expect(page.locator('html')).toHaveCSS('font-size',scale===150?'24px':'16px');
        expect(await area.evaluate(el => [el,...el.querySelectorAll('button,input,textarea,select,fieldset,pre,h4,.announcement-number-preview')]
            .filter(n => n.getClientRects().length && (n.getBoundingClientRect().left < -1 || n.getBoundingClientRect().right > innerWidth+1))
            .map(n=>n.name||n.tagName))).toEqual([]);
        if (browserName) {
            await checkPreview(area.locator('.announcement-number-preview'));
            // Capture the whole editor above the fixed privacy link after testing the phone viewport.
            const height=Math.ceil((await area.boundingBox()).height)+120;
            await page.setViewportSize({width:360,height});
            await area.evaluate(el=>el.scrollIntoView({block:'center',behavior:'instant'}));
            const suffix=scale===150?'-150':'';
            await area.screenshot({path:path.join(output,browserName+'-form-360'+suffix+'.png'),animations:'disabled'});
            await page.setViewportSize({width:360,height:840});
        }
    }
}
test('MLP-537 ранняя привязка, предпросмотр, сроки и 360 px',async ({page,browserName})=>{
    const form=await open(page);
    const preview=form.locator('.announcement-number-preview');
    await expect(preview).toContainText('#187');
    await checkPreview(preview);
    await expect(form.getByText('Номер добавится первой строкой. Автоматический пост этой роли Лира готовить не будет.',{exact:true})).toBeVisible();
    await expect(form.locator('[name=due_time]')).toHaveValue('19:00');
    await form.locator('[name=role]').selectOption('reminder');
    await expect(preview).toContainText('Notificatio CLXXXVII');
    await expect(form.locator('[name=due_time]')).toHaveValue('16:00');
    await expect(form.locator('[name=expires_time]')).toHaveValue('19:00');
    await form.locator('[name=role]').selectOption('main');
    await form.locator('[name=caption]').fill('x'.repeat(4091));
    await expect(form.locator('[value=manual_save]')).toBeDisabled();
    await form.locator('[name=caption]').fill('Вечерний показ\nНачало в 19:00 по Москве.');
    await form.screenshot({path:path.join(output,browserName+'-form.png'),animations:'disabled'});
    await narrow(page,form,browserName);
    await expect(form.locator('.announcement-selected-event')).toBeVisible();
    await expect(form.locator('.announcement-selected-event')).toContainText('19:00 МСК');
    await submit(page,form,'manual_schedule');
    const list=page.locator('#announcement-posts');
    await expect(main(page)).toContainText('Одобрен, запланирован');
    await expect(main(page).locator('.announcement-caption')).toHaveText('#187\n\nВечерний показ\nНачало в 19:00 по Москве.');
    await narrow(page,list);
    await list.screenshot({path:path.join(output,browserName+'-list-360.png'),animations:'disabled'});
    await page.setViewportSize({width:1280,height:900});
    await list.screenshot({path:path.join(output,browserName+'-list.png'),animations:'disabled'});
    await submit(page,main(page),'cancel');
    await submit(page,main(page),'delegate');
    await expect(main(page)).toContainText('Ожидает автоматической подготовки');
});
test('MLP-537 замена автоматического черновика',async ({page})=>{
    const form=await open(page,'pending');
    await submit(page,form,'manual_save');
    await expect(main(page)).toContainText('Вручную');
    await expect(main(page).locator('.announcement-caption')).toContainText('Встречаемся');
    await expect(main(page)).toContainText('версия 2');
});
test('MLP-537 одобренную версию заменяет только явное подтверждение',async ({page})=>{
    const form=await open(page,'approved');
    await expect(form.locator('[value=manual_save]')).toBeDisabled();
    await form.locator('[name=confirm_replace]').check();
    await submit(page,form,'manual_save');
    await expect(main(page)).toContainText('Готов, ожидает отправки');
    await expect(main(page)).toContainText('версия 2');
});
test('MLP-537 отказ для опубликованной роли',async ({page})=>{
    const form=await open(page,'published');
    await expect(form).toContainText('уже опубликован');
    await expect(form.locator('[value=manual_schedule]')).toBeDisabled();
    await expect(form.locator('[value=manual_save]')).toBeDisabled();
});
test('MLP-537 обычный пост открывается в полном редакторе',async ({page})=>{
    await open(page,'pending');
    await main(page).locator('.announcement-manual-edit > summary').click();
    const edit=main(page).locator('.announcement-editor');
    await expect(edit.locator('[name=caption]')).toHaveValue('Исходный текст');
    await edit.locator('[name=caption]').fill('Свободный текст');
    await edit.locator('[name=due_time]').fill('18:15');
    await edit.locator('[name=image_mode][value=generate]').check();
    await submit(page,edit,'manual_save');
    await expect(main(page)).toContainText('В очереди: изображение');
    await expect(main(page)).toContainText('18:15');
    await expect(main(page).locator('.announcement-caption')).toHaveText('#187\n\nСвободный текст');
});
