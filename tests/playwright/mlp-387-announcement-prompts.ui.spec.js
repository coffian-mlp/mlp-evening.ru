const {dashboard} = require('./dashboard-pages');
const {test,expect}=require('@playwright/test');
const fs=require('fs'),path=require('path');
const BASE=process.env.MLP_BASE_URL;
const received=new WeakMap();
test.beforeEach(async({page})=>{received.set(page,[]);await page.route('**/api.php',async route=>{const response=await route.fetch();const data=await response.json();received.get(page).push(data);await route.fulfill({response});});});

// Сценарий завершён: фоновые запросы страницы не должны ронять его при закрытии контекста.
test.afterEach(async ({page}) => page.unrouteAll({behavior:'ignoreErrors'}));
test.use({serviceWorkers:'block',launchOptions:{args:['--no-proxy-server'],firefoxUserPrefs:{'network.proxy.type':0}}});
test('MLP-387 administrator saves generation prompts and validates text limits',async({page,browserName})=>{
 const c=JSON.parse(fs.readFileSync(path.resolve(__dirname,'../../docs/private/daybreaker-test-account.json'),'utf8'));
 await page.goto(BASE+'/login.php');await page.fill('#ajax-login-form input[name="username"]',c.login||c.username);await page.fill('#ajax-login-form input[name="password"]',c.password);await page.click('#ajax-login-form button[type="submit"]');await page.waitForURL(u=>!u.pathname.includes('login.php'));
 await page.goto(BASE+dashboard('prompts'));const form=page.locator('#announcement-settings-form');await expect(form).toBeVisible();
 await form.locator('#announcement-generation-settings summary').click();
 const prompt=form.locator('#announcements_prompt_main'),length=form.locator('#announcements_main_chars');const old=await prompt.inputValue(),oldLength=await length.inputValue();
 const submit=async()=>{const before=received.get(page).length;await form.locator('button[type="submit"]').click();await expect.poll(()=>received.get(page).length).toBeGreaterThan(before);return received.get(page).at(-1);};
 try {
  await prompt.fill(old+' Проверочный стиль MLP-387.');await length.fill('720');expect((await submit()).success).toBe(true);
  await expect(page.locator('.flash-message')).toContainText('Промпты сохранены');await page.reload();await form.locator('#announcement-generation-settings summary').click();await expect(prompt).toHaveValue(old+' Проверочный стиль MLP-387.');await expect(length).toHaveValue('720');
  await page.goto(BASE+dashboard('announcement-settings'));
  await expect(form.locator('#announcements_token')).toHaveValue('');await expect(form.locator('#announcements_proxy_url')).toHaveValue('');
  await page.goto(BASE+dashboard('prompts'));await form.locator('#announcement-generation-settings summary').click();
  const csrf=await page.locator('meta[name="csrf-token"]').getAttribute('content');const bad=await page.request.post(BASE+'/api.php',{form:{action:'update_announcements',csrf_token:csrf,announcements_main_chars:'901'}});expect((await bad.json()).success).toBe(false);
  await page.setViewportSize({width:390,height:844});await prompt.scrollIntoViewIfNeeded();await expect(prompt).toBeVisible();expect(await form.evaluate(el=>el.getBoundingClientRect().right-innerWidth)).toBeLessThanOrEqual(1);
  fs.mkdirSync(path.resolve(__dirname,'../../docs/tests/MLP-387'),{recursive:true});await page.screenshot({path:path.resolve(__dirname,'../../docs/tests/MLP-387/'+browserName+'.png')});
 } finally {if(!(await prompt.isVisible()))await form.locator('#announcement-generation-settings summary').click();await prompt.fill(old);await length.fill(oldLength);expect((await submit()).success).toBe(true);}
});
