const {test,expect}=require('@playwright/test');
const {execFileSync}=require('child_process');
const fs=require('fs');
const path=require('path');
const root=path.resolve(__dirname,'../..');
const origin='http://127.0.0.1:8479';
const artifact=process.env.MLP_STREAM_STATUS_ARTIFACT||path.join(root,'docs/tests/MLP-479');
const labels={live:'В эфире',degraded:'Сбой эфира',offline:'Эфира сейчас нет'};
const html=(page,viewer)=>execFileSync('php',[path.join(__dirname,'mlp-479-stream-status-fixture.php'),page,viewer],{encoding:'utf8'});
async function fixture(page,kind,viewer,state,options={}) {
  let calls=0;const errors=[],pageErrors=[];
  page.on('pageerror',e=>{errors.push(e.message);pageErrors.push(e.message);});
  await page.addInitScript(()=>{window.fixtureUnhandled=[];window.addEventListener('unhandledrejection',event=>window.fixtureUnhandled.push(String(event.reason)));});
  page.on('console',m=>{if(m.type()==='error') errors.push(m.text());});
  await page.route('**/*',async route=>{
    const url=new URL(route.request().url());expect(url.origin).toBe(origin);
    if(url.pathname==='/api.php') {
      calls++;
      if(options.unavailable)return route.fulfill({status:200,contentType:'application/json',body:'invalid JSON'});
      const now=Math.floor(Date.now()/1000);
      return route.fulfill({json:{success:true,data:{source:'self_hosted',state,observed_at:now,expires_at:now+(options.ttl??35),revision:calls,live_since:now-120}}});
    }
    if(url.pathname==='/'||url.pathname==='/schedule.php')return route.fulfill({contentType:'text/html',body:html(kind,viewer)});
    const file=path.join(root,url.pathname);
    if(fs.existsSync(file)&&fs.statSync(file).isFile())return route.fulfill({path:file});
    return route.fulfill({status:200,body:''});
  });
  await page.goto(origin+(kind==='main'?'/':'/schedule.php'));
  await expect.poll(()=>calls).toBeGreaterThan(0);
  return {errors,pageErrors,calls:()=>calls};
}
test.use({serviceWorkers:'block'});
for(const kind of ['main','internal'])for(const viewer of ['guest','user'])for(const theme of ['luna','celestia'])for(const width of [1280,375]) {
  test(`MLP-479 ${kind} ${viewer} ${theme} ${width}: stream states and layout`,async({page},info)=>{
    await page.setViewportSize({width,height:900});
    const {errors}=await fixture(page,kind,viewer,'live');
    await page.evaluate(theme=>document.documentElement.dataset.theme=theme,theme);
    const badge=page.locator('[data-stream-status-header]');
    await expect(badge).toBeVisible();await expect(badge).toHaveAttribute('aria-label',/В эфире с/);
    await expect(badge).toHaveAttribute('href','/');
    const box=await badge.boundingBox();expect(Math.round(box.height)).toBe(32);
    const navFirst=page.locator('.site-nav > :first-child');await expect(navFirst).toHaveAttribute('data-stream-status-header','');
    if(kind==='main') {
      const row=page.locator('[data-stream-status-player]');await expect(row)[width<=768?'toBeHidden':'toBeVisible']();
      await expect(row).toContainText(/поток идёт с \d\d:\d\d МСК/);
      if(width>768){const bounds=await row.boundingBox();const video=await page.locator('.video-stage').boundingBox();expect(bounds.y+bounds.height).toBeLessThanOrEqual(video.y+1);}
    }
    fs.mkdirSync(artifact,{recursive:true});
    await page.screenshot({path:path.join(artifact,`${info.project.name}-${kind}-${viewer}-${theme}-${width}-live.png`),fullPage:true});
    for(const state of ['degraded','offline','unknown']) {
      // Replace transport response, then use the real visibility refresh path.
      await page.route('**/api.php?action=stream_status',route=>{
        const now=Math.floor(Date.now()/1000);
        return route.fulfill({json:{success:true,data:{source:'self_hosted',state,observed_at:now,expires_at:now+35,revision:100,live_since:now-120}}});
      });
      await page.evaluate(()=>document.dispatchEvent(new Event('visibilitychange')));
      await expect(badge).toBeVisible();await expect(badge).toHaveAttribute('data-stream-status-state',state);
      if(state==='degraded')await expect(badge).toHaveAttribute('aria-label',/Сбой эфира/);
      if(kind==='main') {
        if(state==='unknown'||width<=768)await expect(page.locator('[data-stream-status-player]')).toBeHidden();
        else await expect(page.locator('[data-stream-status-player]')).toContainText(labels[state]);
      }
      await page.screenshot({path:path.join(artifact,`${info.project.name}-${kind}-${viewer}-${theme}-${width}-${state}.png`),fullPage:true});
      if(width===375 && state==='degraded') {
        const logo=await page.locator(kind==='main'?'.header > a':'.logo-area').boundingBox();
        const b=await badge.boundingBox();expect(Math.abs((b.y+b.height/2)-(logo.y+logo.height/2))).toBeLessThan(18);
      }
      const overflow=await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth);expect(overflow).toBe(false);
    }
    expect(errors).toEqual([]);
  });
}
test('MLP-479: stale, malformed endpoint, hidden tab, reduced motion and local pause',async({page})=>{
  const {errors,calls}=await fixture(page,'main','guest','live',{ttl:1});
  const badge=page.locator('[data-stream-status-header]');await expect(badge).toBeVisible();
  await page.locator('video').evaluate(video=>video.dispatchEvent(new Event('pause')));
  await expect(badge).toBeVisible();
  await page.emulateMedia({reducedMotion:'reduce'});
  expect(await badge.locator('.stream-status-dot').evaluate(el=>getComputedStyle(el).animationName)).toBe('none');
  await expect(badge).toHaveAttribute('data-stream-status-state','unknown',{timeout:4000});
  await page.route('**/api.php?action=stream_status',route=>route.fulfill({status:200,body:'invalid JSON'}));
  await page.evaluate(()=>document.dispatchEvent(new Event('visibilitychange')));
  await expect.poll(()=>calls()).toBeGreaterThanOrEqual(1);
  await expect(badge).toHaveAttribute('data-stream-status-state','unknown');
  await page.evaluate(()=>{Object.defineProperty(document,'hidden',{configurable:true,value:true});document.dispatchEvent(new Event('visibilitychange'));});
  const n=calls();await page.waitForTimeout(100);expect(calls()).toBe(n);
  expect(errors).toEqual([]);
});

test('MLP-479: unavailable endpoint, hidden polling and external source',async({page})=>{
  await page.clock.install();
  const {errors,calls}=await fixture(page,'internal','guest','live');
  const badge=page.locator('[data-stream-status-header]');await expect(badge).toBeVisible();
  await page.evaluate(()=>{Object.defineProperty(document,'hidden',{configurable:true,value:true});document.dispatchEvent(new Event('visibilitychange'));});
  const n=calls();await page.clock.runFor(30000);expect(calls()).toBe(n);
  await page.route('**/api.php?action=stream_status',route=>route.fulfill({json:{success:false,data:[]}}));
  await page.evaluate(()=>{Object.defineProperty(document,'hidden',{configurable:true,value:false});document.dispatchEvent(new Event('visibilitychange'));});
  await expect(badge).toHaveAttribute('data-stream-status-state','unknown');
  await page.route('**/api.php?action=stream_status',route=>{const now=Math.floor(Date.now()/1000);return route.fulfill({json:{success:true,data:{source:'external',state:'live',observed_at:now,expires_at:now+60,revision:0,live_since:now}}});});
  await page.evaluate(()=>document.dispatchEvent(new Event('visibilitychange')));await expect(badge).toHaveAttribute('data-stream-status-state','unknown');
  expect(errors).toEqual([]);
});

for(const skew of [-300000,300000]) test(`MLP-479: device clock skew ${skew} preserves server TTL`,async({page})=>{
  await page.addInitScript(skew=>{const actual=Date.now;Date.now=()=>actual()+skew;},skew);
  const {errors}=await fixture(page,'main','guest','live',{ttl:2});
  const badge=page.locator('[data-stream-status-header]');
  await expect(badge).toBeVisible();
  await expect(page.locator('[data-stream-status-player]')).toContainText(/поток идёт с \d\d:\d\d МСК/);
  await expect(badge).toHaveAttribute('data-stream-status-state','unknown',{timeout:4000});
  expect(errors).toEqual([]);
});

test('MLP-479: real transport failure clears current status',async({page},info)=>{
  const {errors,pageErrors}=await fixture(page,'main','guest','live');
  const badge=page.locator('[data-stream-status-header]');await expect(badge).toBeVisible();
  const failures=[];page.on('requestfailed',request=>{if(request.url().includes('action=stream_status'))failures.push(request.failure().errorText);});
  await page.route('**/api.php?action=stream_status',route=>route.abort('failed'));
  await page.evaluate(()=>document.dispatchEvent(new Event('visibilitychange')));
  await expect(badge).toHaveAttribute('data-stream-status-state','unknown');
  await expect(page.locator('[data-stream-status-player]')).toBeHidden();
  await expect.poll(()=>failures.length).toBe(1);
  const native=errors.filter(message=>/Failed to load resource: net::ERR_FAILED|NS_ERROR_FAILURE|NetworkError when attempting to fetch resource/.test(message));
  expect(errors.filter(message=>!native.includes(message))).toEqual([]);
  expect(native.length).toBe(info.project.name==='chromium-ui'?1:0);
  expect(pageErrors).toEqual([]);
  expect(await page.evaluate(()=>window.fixtureUnhandled)).toEqual([]);
  info.annotations.push({type:'injected-native-resource-diagnostics',description:JSON.stringify({count:native.length,messages:native,requestFailures:failures})});
  console.log(info.project.name+' injected transport diagnostics: '+JSON.stringify({nativeConsole:native.length,unexpectedConsole:errors.length-native.length,requestFailures:failures}));
});

test('MLP-479: hung request times out and clears live status',async({page})=>{
  await page.clock.install();
  const {errors}=await fixture(page,'main','guest','live');
  const badge=page.locator('[data-stream-status-header]');await expect(badge).toBeVisible();
  let pending=0;const failures=[];page.on('requestfailed',request=>{if(request.url().includes('action=stream_status'))failures.push(request.failure().errorText);});
  await page.route('**/api.php?action=stream_status',()=>{pending++;});
  await page.evaluate(()=>document.dispatchEvent(new Event('visibilitychange')));
  await expect.poll(()=>pending).toBe(1);
  await page.clock.runFor(5001);
  await expect(badge).toHaveAttribute('data-stream-status-state','unknown');await expect(page.locator('[data-stream-status-player]')).toBeHidden();
  await expect.poll(()=>failures.length).toBe(1);
  expect(errors).toEqual([]);
});
