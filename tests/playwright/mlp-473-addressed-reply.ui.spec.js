const {test,expect}=require('@playwright/test');
const path=require('path'),fs=require('fs');
const base=process.env.MLP_BASE_URL;
test.use({serviceWorkers:'block',viewport:{width:420,height:900},launchOptions:{args:['--no-proxy-server'],firefoxUserPrefs:{'network.proxy.type':0}}});
async function fixture(page,action){
  if(!base||!['localhost','127.0.0.1'].includes(new URL(base).hostname))throw Error('Owned loopback fixture required');
  const r=await page.request.post(base+'/_fixture?action='+action);expect(r.ok()).toBe(true);return r.json();
}
async function quotedQuestion(page){
  if(!base||!['localhost','127.0.0.1'].includes(new URL(base).hostname))throw Error('Owned loopback fixture required');
  const state=await fixture(page,'setup');
  await page.route('**/*',r=>r.request().url().startsWith(base)&&!r.request().url().includes('chat_stream.php')?r.continue():r.abort());
  expect((await(await page.request.post(base+'/api.php',{form:{action:'login',username:state.login,password:state.password}})).json()).success).toBe(true);
  await page.goto(base+'/chat_popup.php',{waitUntil:'domcontentloaded'});
  const necessary=page.getByRole('button',{name:'Только необходимые',exact:true});
  if(await necessary.isVisible())await necessary.click();
  const anchor=page.locator(`.chat-message[data-id="${state.anchor}"]`);await anchor.hover();
  await anchor.locator('.quote-btn').click();
  await expect(page.locator('#quote-preview-area')).toBeVisible();
  await page.locator('#chat-input').fill('Синтетический вопрос с цитатой');
  const sent=page.waitForResponse(r=>r.url().endsWith('/api.php')&&r.request().postData()?.includes('action=send_message'));
  await page.locator('#chat-form').evaluate(f=>f.requestSubmit());expect((await(await sent).json()).success).toBe(true);
  await expect(page.locator('#chat-input')).toHaveValue('');
  return state;
}
test.afterEach(async({page})=>{if(base)await fixture(page,'cleanup');});
test('MLP-473: fast fallback replies to the original quoted message',async({page},info)=>{
  await quotedQuestion(page);const tick=await fixture(page,'tick');expect(tick.models).toEqual(['synthetic/main','synthetic/fast']);expect(tick.seconds).toBeLessThanOrEqual(55);
  const state=await fixture(page,'inspect');const job=state.jobs.find(j=>j.type==='mention');expect(job.status).toBe('done');
  const source=JSON.parse(job.payload).message_id;const replies=state.messages.filter(m=>Number(m.user_id)===state.bot&&Number(m.id)>Number(source));expect(replies).toHaveLength(1);
  expect(JSON.parse(replies[0].quoted_msg_ids)).toEqual([Number(source)]);
  await page.reload({waitUntil:'domcontentloaded'});const reply=page.locator(`.chat-message[data-id="${replies[0].id}"]`);
  await expect(reply).toBeVisible();await expect(reply).toContainText('Ответ быстрой модели на цитату.');await expect(reply).toContainText('Синтетический вопрос с цитатой');
  const dir=path.resolve(__dirname,'../../docs/tests/MLP-473');fs.mkdirSync(dir,{recursive:true});await page.screenshot({path:path.join(dir,info.project.name+'-quoted-fallback.png')});
});
test('MLP-473: failed addressed reply is visible as failed and not replaced by a timer message',async({page})=>{
  await quotedQuestion(page);await fixture(page,'tick&fail=1');const state=await fixture(page,'inspect');const job=state.jobs.find(j=>j.type==='mention');
  expect(job.status).toBe('failed');expect(JSON.parse(job.payload).reply_failure.reason).toBe('addressed_models_failed');
  expect((await fixture(page,'proactive')).calls).toBe(0);const after=await fixture(page,'inspect');expect(after.jobs.filter(j=>j.type==='cron_spontaneous')).toHaveLength(0);
  expect(after.messages.filter(m=>Number(m.user_id)===state.bot)).toHaveLength(1);
});
