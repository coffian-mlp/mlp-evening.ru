const {test,expect}=require('@playwright/test');
const fs=require('fs'),path=require('path');
const {post}=require('./mlp-360-helpers');
const BASE=process.env.MLP_BASE_URL;
function fixture(){if(!['localhost','127.0.0.1'].includes(new URL(BASE).hostname))throw Error('isolated localhost required');return JSON.parse(fs.readFileSync(path.resolve(__dirname,'../../docs/private/mlp391-local.json'),'utf8'));}
test.use({hasTouch:true,serviceWorkers:'block',launchOptions:{args:['--no-proxy-server'],firefoxUserPrefs:{'network.proxy.type':0}}});
for(const width of [1280,390])test(`MLP-391 worker batch renders ten reactions and clean reply at ${width}px`,async({page},info)=>{
 const s=fixture();await page.setViewportSize({width,height:900});
 const login=await page.request.post(BASE+'/api.php',{form:{action:'login',username:s.login,password:s.password}});expect((await login.json()).success).toBe(true);
 await page.goto(BASE+'/chat_popup.php',{waitUntil:'domcontentloaded'});
 if (await page.locator('#privacy-panel').isVisible()) await page.locator('[data-privacy-necessary]').click();
 for(const id of s.messages.slice(0,10)){
  const message=page.locator(`.chat-message[data-id="${id}"]`);
  await expect(message).toHaveCount(1);
  const reaction=message.locator('.reaction-item[data-reaction="poop"]');await expect(reaction).toHaveCount(1);await expect(reaction).toContainText('💩');await expect(reaction.locator('.reaction-count')).toHaveText('1');
 }
 const reply=page.locator(`.chat-message[data-id="${s.replyId}"]`);await expect(reply).toContainText('готово!');await expect(reply).not.toContainText('[№34213]');await expect(reply).not.toContainText('РЕАКЦИЯ:');
 const messageId = s.messages[0];
 const reaction = page.locator(`.chat-message[data-id="${messageId}"] button.reaction-item[data-reaction="poop"]`);
 const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
 let sent = 0;
 page.on('request', request => {
  if (new URLSearchParams(request.postData()).get('action') === 'toggle_reaction') sent++;
 });
 await expect(reaction).toHaveAttribute('type','button');
 await expect(reaction).toHaveAttribute('aria-pressed','false');
 await expect(reaction).toHaveAccessibleName(/💩\s*1/);
 const toggle = () => width === 390 ? reaction.tap() : reaction.click();
 try {
  await toggle();
  await expect(reaction).toHaveAttribute('aria-pressed','true');
  await expect(reaction).toHaveAccessibleName(/💩\s*2/);
  await expect(reaction.locator('.reaction-count')).toHaveText('2');
  expect(sent).toBe(1);
  await toggle();
  await expect(reaction).toHaveAttribute('aria-pressed','false');
  await expect(reaction).toHaveAccessibleName(/💩\s*1/);
  await expect(reaction).toHaveAttribute('data-users',/Batch Bot/);
  await expect(reaction.locator('.reaction-count')).toHaveText('1');
  expect(sent).toBe(2);
 } finally {
  const history = await post(page.request,csrf,{action:'get_messages',limit:100});
  expect(history.success).toBe(true);
  const message = history.data.messages.find(item => Number(item.id) === messageId);
  expect(message).toBeDefined();
  if (message.my_reactions.includes('poop')) {
   const undo = await post(page.request,csrf,{action:'toggle_reaction',message_id:messageId,reaction:'poop'});
   expect(undo.data.action).toBe('removed');
  }
 }
 await page.reload({waitUntil:'domcontentloaded'});
 for(const id of s.messages.slice(0,10))await expect(page.locator(`.chat-message[data-id="${id}"] .reaction-item[data-reaction="poop"] .reaction-count`)).toHaveText('1');
 const dir=path.resolve(__dirname,'../../docs/tests/MLP-391');fs.mkdirSync(dir,{recursive:true});await reply.scrollIntoViewIfNeeded();await page.screenshot({path:path.join(dir,info.project.name+'-'+width+'.png')});
});
