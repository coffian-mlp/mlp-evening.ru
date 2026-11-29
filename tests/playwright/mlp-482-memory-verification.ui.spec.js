const {test,expect}=require('@playwright/test');
const base=process.env.MLP_BASE_URL;
test.use({serviceWorkers:'block',viewport:{width:420,height:900},launchOptions:{args:['--no-proxy-server'],firefoxUserPrefs:{'network.proxy.type':0}}});
async function fixture(page,action){
  if(!base||!['localhost','127.0.0.1'].includes(new URL(base).hostname))throw Error('Owned loopback fixture required');
  const r=await page.request.post(base+'/_fixture?action='+action);expect(r.ok()).toBe(true);return r.json();
}
test.afterEach(async({page})=>{if(base)await fixture(page,'cleanup');});
for(const [mode,scenario] of [['off','ok'],['observe','ok'],['shadow','ok'],['shadow','identity'],['shadow','timeout'],['shadow','budget']]) test(`MLP-482: ${mode}/${scenario} preserves addressed reply and single reaction`,async({page})=>{
  const state=await fixture(page,'setup&mode='+mode+'&scenario='+scenario);
  await page.route('**/*',r=>r.request().url().startsWith(base)&&!r.request().url().includes('chat_stream.php')?r.continue():r.abort());
  expect((await(await page.request.post(base+'/api.php',{form:{action:'login',username:state.login,password:state.password}})).json()).success).toBe(true);
  await page.goto(base+'/chat_popup.php',{waitUntil:'domcontentloaded'});
  const necessary=page.getByRole('button',{name:'Только необходимые',exact:true});if(await necessary.isVisible())await necessary.click();
  const anchor=page.locator(`.chat-message[data-id="${state.anchor}"]`);await anchor.hover();await anchor.locator('.quote-btn').click();
  await page.locator('#chat-input').fill('Помнишь, что было вчера?');
  const sent=page.waitForResponse(r=>r.url().endsWith('/api.php')&&r.request().postData()?.includes('action=send_message'));
  await page.locator('#chat-form').evaluate(f=>f.requestSubmit());expect((await(await sent).json()).success).toBe(true);
  const tick=await fixture(page,'tick');expect(tick.models).toEqual(mode==='shadow'&&scenario!=='budget'?['synthetic/main','synthetic/fast','synthetic/verifier']:['synthetic/main','synthetic/fast']);
  expect(tick.seconds).toBeLessThanOrEqual(mode==='shadow'?47:42);
  const after=await fixture(page,'inspect');const job=after.jobs.find(j=>j.type==='mention');expect(job.status).toBe('done');
  const source=Number(JSON.parse(job.payload).message_id);
  const replies=after.messages.filter(m=>Number(m.user_id)===after.bot&&Number(m.id)>source);expect(replies).toHaveLength(1);
  expect(JSON.parse(replies[0].quoted_msg_ids)).toEqual([source]);
  expect(after.reactions.filter(r=>Number(r.message_id)===source)).toHaveLength(1);
  expect(after.events).toHaveLength(mode==='off'?0:1);
  expect(replies[0].message).toBe('Вчера ты рассказывал про синий фонарь.');
  if(mode==='shadow'){expect(after.verifier).toHaveLength(1);expect(after.verifier[0].reason).toBe(scenario==='identity'?'identity_mismatch':scenario==='timeout'?'timeout':scenario==='budget'?'budget_exhausted':'ok');if(scenario==='ok'){const audit=JSON.parse(after.verifier[0].metadata);expect(audit.actual_model).toBe('synthetic/verifier');expect(audit.actual_provider).toBe('synthetic-endpoint');expect(audit.identity_status).toBe('matched');}if(scenario==='identity'){const audit=JSON.parse(after.verifier[0].metadata);expect(audit.identity_status).toBe('mismatch');expect(audit.cost_microrub).toBeNull();}const meta=JSON.stringify(after.verifier);expect(meta).not.toContain('фонарь');expect(meta).not.toContain('Помнишь');}
  if(mode==='observe'){
    expect(after.events[0].reason).toBe('candidate_past_recall');
    const event=JSON.stringify(after.events);expect(event).not.toContain('Помнишь');expect(event).not.toContain('фонарь');expect(event).not.toContain('Synthetic');
  }
  await page.reload({waitUntil:'domcontentloaded'});
  const reply=page.locator(`.chat-message[data-id="${replies[0].id}"]`);
  await expect(reply).toBeVisible();
  await expect(reply).toContainText('Вчера ты рассказывал про синий фонарь.');
});
