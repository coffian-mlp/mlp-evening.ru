const {test,expect}=require('@playwright/test');
const fs=require('fs'),path=require('path');
const origin=process.env.MLP485_URL||'http://127.0.0.1:8487';
const output=path.resolve(__dirname,'../../docs/tests/MLP-485');
const shotDir=process.env.MLP485_SHOTS||output;
const sizes=[[1920,1080,1],[1536,864,1.25],[1440,900,1],[1366,768,1],[1280,800,1],[1390,831,2],[1152,720,2.5],[1024,768,1],[1024,1366,2],[820,1180,2],[390,844,3],[360,800,3]];
async function setup(page,state='live',endedAge=300,statusTimestamp=null){
 await page.addInitScript(()=>localStorage.setItem('mlp.theme','luna'));
 const errors=[];page.on('pageerror',e=>errors.push(e.message));page.on('console',m=>{if(m.type()==='error')errors.push(m.text());});
 await page.route('**/*',async route=>{
  const url=new URL(route.request().url());
  if(url.origin!==origin)return route.fulfill({status:200,contentType:'image/svg+xml',body:'<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>'});
  if(url.pathname.startsWith('/live/'))return route.fulfill({status:200,contentType:'text/plain',body:'synthetic offline media'});
  if(url.pathname==='/chat_stream.php')return route.fulfill({status:200,contentType:'text/event-stream',body:': synthetic idle stream\n\n'});
  if(url.pathname==='/api.php'&&url.searchParams.get('action')==='stream_status'){
   const now=statusTimestamp??Math.floor(Date.now()/1000);
   return route.fulfill({json:{success:true,data:{source:'self_hosted',state,observed_at:now,expires_at:now+35,revision:now,live_since:state==='live'?now-600:null,ended_at:state==='offline'&&endedAge!==null?now-endedAge:null}}});
  }
  return route.continue();
 });
 await page.goto(origin);await page.evaluate(()=>document.fonts.ready);
 // Initial history and image loading scroll the chat. Complete that setup before
 // hovering the header: the tooltip intentionally closes on captured scroll events.
 await page.locator('#load-more-btn').waitFor({state:'attached'});
 await page.evaluate(()=>document.fonts.ready);
 await page.waitForFunction(()=>[...document.querySelectorAll('#chat-messages img')].every(img=>img.complete));
 await page.waitForTimeout(200);
 await expect(page.locator('[data-stream-status-header]')).toHaveAttribute('data-stream-status-state',state);
 return errors;
}
async function geometry(page,width,height){
 const result=await page.evaluate(()=>{
  const box=s=>document.querySelector(s).getBoundingClientRect().toJSON();
  const visible=e=>!!e&&e.getBoundingClientRect().height>0&&getComputedStyle(e).display!=='none';
  const nav=document.querySelector('.site-nav');
  return {logo:box('.video-container .header > a'),nav:box('.site-nav'),indicatorClear:(()=>{const e=document.querySelector('[data-stream-status-header]'),r=e.getBoundingClientRect(),hit=document.elementFromPoint(r.x+r.width/2,r.y+r.height/2);return e.contains(hit);})(),overflow:document.documentElement.scrollWidth>innerWidth+1,header:box('.video-container .header'),video:box('.video-container'),stage:box('.video-stage'),chat:box('.chat-container'),panel:box('#privacy-panel'),input:box('.chat-input-area'),panelPosition:getComputedStyle(document.querySelector('#privacy-panel')).position,
   navRows:[...nav.children].filter(visible).map(e=>Math.round(e.getBoundingClientRect().y+e.getBoundingClientRect().height/2)),panelInChat:document.querySelector('.chat-container').contains(document.querySelector('#privacy-panel'))};
 });
 expect(result.overflow).toBe(false);expect(result.indicatorClear).toBe(true);
 expect(result.nav.x>=result.logo.right-1||result.nav.y>=result.logo.bottom-1).toBe(true);
 expect(Math.max(...result.navRows)-Math.min(...result.navRows)).toBeLessThan(3);
 expect(result.header.y).toBeLessThan(30);
 expect(Math.abs(result.stage.width - result.stage.height * 16 / 9)).toBeLessThan(1);
 if(width<=768||(width<=1024&&height>width))expect(result.chat.y).toBeGreaterThanOrEqual(result.stage.bottom-1);
 else expect(result.chat.x).toBeGreaterThanOrEqual(result.video.right);
 expect(result.panelInChat).toBe(true);expect(result.panelPosition).toBe('static');
 if(result.panel.height){expect(result.panel.y).toBeGreaterThanOrEqual(result.chat.y);expect(result.panel.bottom).toBeLessThanOrEqual(result.input.y);}
}
test.use({serviceWorkers:'block'});
for (const [width, height, dpr, scale] of [
 [1920, 1080, 1, 100],
 [1920, 920, 1, 100],
 [1920, 830, 1, 150],
 [1536, 720, 1.25, 150],
 [2560, 960, 1, 100],
]) {
 test(`MLP-490 16:9 player fits below the header at ${width}x${height} (${scale}%)`, async ({browser}, info) => {
  const context = await browser.newContext({viewport: {width, height}, deviceScaleFactor: dpr, serviceWorkers: 'block'});
  try {
   const page = await context.newPage();
   await setup(page, 'offline');
   await page.evaluate(fontScale => window.applyFontScale(fontScale), scale);
   await page.evaluate(() => document.fonts.ready);
   const bounds = await page.evaluate(() => {
    const rect = selector => document.querySelector(selector).getBoundingClientRect();
    const headerElement = document.querySelector('.video-container .header');
    const header = headerElement.getBoundingClientRect();
    const stage = rect('.video-stage');
    const player = rect('.video-stage > .video-content');
    const column = rect('.video-container');
    return {
     headerBottom: header.bottom,
     headerMargin: parseFloat(getComputedStyle(headerElement).marginBottom),
     logoBottom: rect('.video-container .header .site-logo').bottom,
     menuBottom: rect('.video-container .site-nav').bottom,
     stageTop: stage.top,
     stageBottom: stage.bottom,
     stageWidth: stage.width,
     stageLeft: stage.left,
     stageRight: stage.right,
     chat: rect('.chat-container').toJSON(),
     playerTop: player.top,
     playerBottom: player.bottom,
     playerWidth: player.width,
     columnBottom: column.bottom,
     columnWidth: column.width,
     columnLeft: column.left,
     columnRight: column.right,
    };
   });
   await page.screenshot({path: info.outputPath('homepage.png'), animations: 'disabled'});
   expect(bounds.stageTop, JSON.stringify(bounds)).toBeGreaterThanOrEqual(Math.max(bounds.headerBottom, bounds.logoBottom, bounds.menuBottom) - 1);
   expect(Math.abs(bounds.stageBottom - bounds.columnBottom)).toBeLessThan(1);
   expect(Math.abs(bounds.playerTop - bounds.stageTop)).toBeLessThan(1);
   expect(Math.abs(bounds.playerBottom - bounds.stageBottom)).toBeLessThan(1);
   const playerHeight = bounds.playerBottom - bounds.playerTop;
   const availableHeight = bounds.columnBottom - bounds.headerBottom - bounds.headerMargin;
   expect(Math.abs(bounds.playerWidth - playerHeight * 16 / 9), JSON.stringify(bounds)).toBeLessThan(1);
   expect(Math.abs(bounds.stageWidth - Math.min(bounds.columnWidth, availableHeight * 16 / 9))).toBeLessThan(1);
   const leftField = bounds.stageLeft - bounds.columnLeft;
   const rightField = bounds.columnRight - bounds.stageRight;
   expect(Math.abs(leftField - rightField)).toBeLessThan(1);
   expect(Math.abs(bounds.chat.left - bounds.columnRight - 12)).toBeLessThan(1);
   expect(bounds.chat.width).toBeLessThanOrEqual(641);
   if (width === 1920 && scale === 100) expect(leftField).toBeLessThan(1);
   await geometry(page, width, height);
   await expect(page.locator('.site-nav [data-stream-status-header]')).toHaveCount(1);
   await expect(page.locator('[data-stream-status-player]')).toHaveCount(0);
  } finally {
   await context.close();
  }
 });
}
test('MLP-490 fullscreen video area stays 16:9 on a wide display', async ({page}) => {
 await page.setViewportSize({width: 1536, height: 720});
 await setup(page, 'offline');
 const stage = page.locator('.video-stage');
 await stage.getByRole('button', {name: 'На весь экран с эмоциями'}).click();
 await expect.poll(() => stage.evaluate(node => node === document.fullscreenElement)).toBe(true);
 const player = await stage.locator('.video-content').boundingBox();
 expect(Math.abs(player.width - player.height * 16 / 9)).toBeLessThan(1);
 await page.evaluate(() => document.exitFullscreen());
 await expect.poll(() => stage.evaluate(node => node === document.fullscreenElement)).toBe(false);
});
for(const state of ['live','degraded','offline','unknown'])for(const kind of ['main','internal'])test(`MLP-485 ${kind}: ${state} accessible indicator`,async({page})=>{
 const errors=await setup(page,state);
 if(kind==='internal')await page.goto(origin+'/privacy.php');
 const dot=page.locator('[data-stream-status-header]');await expect(dot).toBeVisible();await expect(dot).toHaveText('');
 const text=state==='live'?/В эфире с \d\d:\d\d МСК/:state==='degraded'?'Сбой эфира: поток прерывается':state==='offline'?/Эфир закончился в \d\d:\d\d МСК/:'Статус эфира уточняется';
 await expect(dot).toHaveAttribute('aria-label',text);
 expect(await dot.locator('.stream-status-dot').evaluate(e=>getComputedStyle(e).backgroundColor)).toBe(state==='live'?'rgb(226, 75, 74)':state==='degraded'?'rgb(239, 159, 39)':'rgb(136, 135, 128)');
 await dot.hover();await expect(page.locator('[data-stream-status-tooltip]')).toBeVisible();
 await expect(page.locator('[data-stream-status-tooltip]')).toHaveText(text);
 await page.mouse.move(0,0);await dot.focus();await expect(page.locator('[data-stream-status-tooltip]')).toBeVisible();
 await page.keyboard.press('Escape');await expect(page.locator('[data-stream-status-tooltip]')).toBeHidden();
 if(state==='live'){
  expect(await dot.locator('.stream-status-dot').evaluate(e=>getComputedStyle(e).animationName)).toBe('stream-status-pulse');
  await page.emulateMedia({reducedMotion:'reduce'});
  expect(await dot.locator('.stream-status-dot').evaluate(e=>getComputedStyle(e).animationName)).toBe('none');
  expect(await dot.locator('.stream-status-dot').evaluate(e=>getComputedStyle(e).boxShadow)).not.toBe('none');
 }
 await dot.click();await expect(page).toHaveURL(origin+'/');expect(errors).toEqual([]);
});
for(const age of [7200,7201,null])test(`MLP-485 offline boundary ${age}`,async({page})=>{
 // Match the snapshot's timestamp to the page clock even if the request crosses a second boundary.
 const statusTimestamp = Math.floor(Date.now() / 1000);
 await page.addInitScript(timestamp => {
  Object.defineProperty(window, 'serverTime', {get: () => timestamp, set() {}});
 }, statusTimestamp);
 await setup(page, 'offline', age, statusTimestamp);
 await expect(page.locator('[data-stream-status-header]')).toHaveAttribute('aria-label','Эфира сейчас нет');
});
test('MLP-485 touch tooltip remains until outside tap',async({browser})=>{
 const context=await browser.newContext({viewport:{width:390,height:844},hasTouch:true,serviceWorkers:'block'});const page=await context.newPage();
 const errors=await setup(page);const dot=page.locator('[data-stream-status-header]');
 await dot.tap();await expect(page.locator('[data-stream-status-tooltip]')).toBeVisible();await expect(page).toHaveURL(origin+'/');
 await expect(page.locator('[data-stream-status-player]')).toHaveCount(0);
 await page.locator('.video-stage').tap();await expect(page.locator('[data-stream-status-tooltip]')).toBeHidden();
 await page.goto(origin+'/privacy.php');await page.locator('[data-stream-status-header]').tap();
 await expect(page.locator('[data-stream-status-tooltip]')).toBeVisible();await expect(page).toHaveURL(origin+'/privacy.php');
 expect(errors).toEqual([]);await context.close();
});
for(const [index,[width,height,dpr]]of sizes.entries())test(`MLP-485 layout and screenshots ${width}x${height}`,async({browser},info)=>{
 test.setTimeout(90000);
 const context=await browser.newContext({viewport:{width,height},deviceScaleFactor:dpr,hasTouch:width<=1024&&height>width,serviceWorkers:'block'});
 for(const [stateIndex,state]of ['live','degraded','offline'].entries()){
  const page=await context.newPage();const errors=await setup(page,state);
  for(const panel of [true,false]){
   if(!panel)await page.locator('[data-privacy-necessary]').click();
   await expect(page.locator('#privacy-panel'))[panel?'toBeVisible':'toBeHidden']();
   await geometry(page,width,height);
   await expect(page.locator('[data-stream-status-player]')).toHaveCount(0);
   const number=101+index*6+stateIndex*2+(panel?0:1);
   fs.mkdirSync(shotDir,{recursive:true});
   await page.screenshot({path:path.join(shotDir,`${info.project.name}-${number}-${width}x${height}-${state}-${panel?'privacy':'clear'}.png`),animations:'disabled'});
   if(height>width)await page.screenshot({path:path.join(shotDir,`${info.project.name}-${number}-${width}x${height}-${state}-${panel?'privacy':'clear'}-full.png`),fullPage:true,animations:'disabled'});
   if(!panel)await context.clearCookies();
  }
  expect(errors).toEqual([]);await page.close();
 }
 await context.close();
});
test('MLP-485 Celestia and internal header do not wrap menu items',async({page})=>{
 const errors=await setup(page);await page.goto(origin+'/privacy.php');
 await page.evaluate(()=>document.documentElement.dataset.theme='celestia');
 for(const width of [1920,1280,1152,1024,820,390,360]){
  await page.setViewportSize({width,height:900});
  const centers=await page.locator('.site-nav > *').evaluateAll(nodes=>nodes.filter(n=>n.getBoundingClientRect().height).map(n=>{const r=n.getBoundingClientRect();return r.y+r.height/2;}));
  expect(Math.max(...centers)-Math.min(...centers)).toBeLessThan(3);
  expect(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth+1)).toBe(false);
 }
 expect(errors).toEqual([]);
});
