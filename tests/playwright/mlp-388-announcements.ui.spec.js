const {dashboard} = require('./dashboard-pages');
const {test,expect}=require('@playwright/test');
const fs=require('fs'),path=require('path');
const BASE=process.env.MLP_BASE_URL;
const received=new WeakMap();
test.beforeEach(async({page})=>{received.set(page,[]);await page.route('**/api.php',async route=>{const response=await route.fetch();const data=await response.json();received.get(page).push([route.request().postData(),data]);await route.fulfill({response});});});
// Сценарий завершён: фоновые запросы страницы не должны ронять его при закрытии контекста.
test.afterEach(async ({page}) => page.unrouteAll({behavior:'ignoreErrors'}));
test.use({serviceWorkers:'block',launchOptions:{args:['--no-proxy-server'],firefoxUserPrefs:{'network.proxy.type':0}},viewport:{width:1280,height:900}});
test.setTimeout(60000);
async function login(page){const c=JSON.parse(fs.readFileSync(path.resolve(__dirname,'../../docs/private/daybreaker-test-account.json'),'utf8'));await page.goto(BASE+'/login.php',{waitUntil:'domcontentloaded'});await page.fill('#ajax-login-form input[name="username"]',c.login||c.username);await page.fill('#ajax-login-form input[name="password"]',c.password);await page.click('#ajax-login-form button[type="submit"]');await page.waitForURL(u=>!u.pathname.includes('login.php'),{waitUntil:'domcontentloaded'});}
async function clickAction(page,button){const start=received.get(page).length;await button.click();await expect.poll(()=>received.get(page).length).toBeGreaterThan(start);return received.get(page).at(-1)[1];}
test('MLP-388 separate workspace saves relative schedule and explains generation context',async({page,browserName})=>{
 test.skip(process.env.MLP_ADMIN==='0','ordinary-account run');await login(page);await page.goto(BASE+dashboard('announcements'),{waitUntil:'domcontentloaded'});await expect(page.locator('#tab-announcements')).toHaveClass(/active/);await expect(page.locator('#announcement-posts')).toBeVisible();
 await expect.poll(()=>page.locator('#tab-announcements').evaluate(el=>getComputedStyle(el).opacity)).toBe('1');const screenshots=path.resolve(__dirname,'../../docs/tests/MLP-388');fs.mkdirSync(screenshots,{recursive:true});await page.screenshot({path:path.join(screenshots,browserName+'-workspace.png')});
 await page.goto(BASE+dashboard('announcement-settings'));
 const form=page.locator('#announcement-settings-form');await expect(form.locator('[name="announcements_first_date"]')).toHaveCount(0);await expect(form.locator('[name="announcements_first_number"]')).toHaveCount(0);await expect(form.locator('[name="announcements_prompt_debut"]')).toHaveCount(0);
 await page.goto(BASE+dashboard('prompts'));
 await form.locator('#announcement-generation-settings summary').click();await expect(form.locator('#announcements_prompt_synopsis').locator('..')).toContainText('память и чат сюда не передаются');await expect(form.locator('#announcements_prompt_common').locator('..')).toContainText('чат');
 await page.goto(BASE+dashboard('announcement-settings'));
 const minutes=form.locator('[name="announcements_reminder_minutes"]');const old=await minutes.inputValue();
 await minutes.fill('120');const receivedBefore=received.get(page).length;await form.locator('button[type="submit"]').click();await expect.poll(()=>received.get(page).length).toBeGreaterThan(receivedBefore);expect(received.get(page).at(-1)[1].success).toBe(true);await expect(page.locator('.flash-message')).toContainText('Расписание обновлено');await expect(minutes).toHaveValue('120');
 const noCsrf=await page.request.post(BASE+'/api.php',{form:{action:'announcement_post_action',operation:'prepare'}});expect((await noCsrf.json()).success).toBe(false);const csrf=await page.locator('meta[name="csrf-token"]').getAttribute('content');const bad=await page.request.post(BASE+'/api.php',{form:{action:'update_announcements',csrf_token:csrf,announcements_main_days:'0',announcements_main_time:'23:00'}});expect((await bad.json()).success).toBe(false);
 await page.setViewportSize({width:390,height:844});await page.goto(BASE+dashboard('prompts'));await page.locator('#announcement-generation-settings summary').click();await form.locator('#announcements_prompt_common').scrollIntoViewIfNeeded();expect(await form.evaluate(el=>el.getBoundingClientRect().right-innerWidth)).toBeLessThanOrEqual(1);const dir=path.resolve(__dirname,'../../docs/tests/MLP-388');fs.mkdirSync(dir,{recursive:true});await page.locator('.flash-message').waitFor({state:'hidden'});await page.screenshot({path:path.join(dir,browserName+'-settings.png')});
});
test('MLP-388 dashboard revision editing, approval and regeneration share one state',async({page})=>{
 test.skip(process.env.MLP_ADMIN==='0','ordinary-account run');await login(page);await page.goto(BASE+dashboard('announcements'),{waitUntil:'domcontentloaded'});page.on('dialog',d=>d.accept());
 let card=page.locator('.announcement-post').filter({hasText:'Основной анонс'}).first();const oldId=await card.getAttribute('data-revision');await card.locator('.announcement-manual-edit > summary').click();const caption=card.locator('[name="caption"]');await caption.fill((await caption.inputValue())+'\nРучная редактура.');expect((await clickAction(page,card.locator('[value="edit"]'))).success).toBe(true);await expect(page.locator('.announcement-post[data-revision="'+oldId+'"]')).toHaveCount(0);
 card=page.locator('.announcement-post').filter({hasText:'Основной анонс'}).first();await expect(card).toContainText('Ручная редактура.');expect((await clickAction(page,card.locator('[value="approve"]'))).success).toBe(true);await expect(card).toContainText('Одобрен, запланирован');
 await card.locator('.announcement-regenerate > summary').click();await card.locator('[name="feedback"]').fill('Проверка генерации из дашборда');expect((await clickAction(page,card.locator('[value="text"]'))).success).toBe(true);await expect(page.locator('.announcement-post').filter({hasText:'Основной анонс'}).first()).toContainText('В очереди: текст');
 card=page.locator('.announcement-post').filter({hasText:'Основной анонс'}).first();expect((await clickAction(page,card.locator('[value="cancel"]'))).success).toBe(true);await expect(card).toContainText('Отменён');expect((await clickAction(page,card.locator('[value="both"]'))).success).toBe(true);await expect(page.locator('.announcement-post').filter({hasText:'Основной анонс'}).first()).toContainText('В очереди: текст');
 const csrf=await page.locator('meta[name="csrf-token"]').getAttribute('content');const stale=await page.request.post(BASE+'/api.php',{form:{action:'announcement_post_action',csrf_token:csrf,operation:'approve',revision_id:oldId,nonce:'0000000000000000'}});expect((await stale.json()).success).toBe(false);
});

test('MLP-388 ordinary account cannot control announcement posts',async({page})=>{
 test.skip(process.env.MLP_ADMIN!=='0','ordinary-account run only');await login(page);await page.goto(BASE+'/',{waitUntil:'domcontentloaded'});const csrf=await page.locator('meta[name="csrf-token"]').getAttribute('content');
 const r=await page.request.post(BASE+'/api.php',{form:{action:'announcement_post_action',csrf_token:csrf,operation:'prepare'}});const result=await r.json();expect(result.success).toBe(false);expect(result.message).toBe('Access Denied');
});
