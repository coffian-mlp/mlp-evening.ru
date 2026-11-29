const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const root = path.resolve(__dirname, '../..');
const origin = 'http://127.0.0.1:8477';
const escapeHtml = fs.readFileSync(path.join(root, 'assets/js/main.js'), 'utf8').match(/function escapeHtml\(text\) \{[\s\S]*?^\}/m)[0];
const texts = [':\\', ':-\\', '¯\\_(ツ)_/¯', '\\o/', '\\*', '\\`',
  '<script>alert(1)</script> :\\', '<img src=x onerror="alert(1)"> \\o/'];
const rows = JSON.parse(execFileSync('docker', ['compose', '-p', 'mlp477', '-f',
  path.join(root, 'docs/tests/MLP-477/compose.yml'), 'exec', '-T', 'php', 'php',
  'tests/helpers/emoticon_render.php'], { input: JSON.stringify(texts) }).toString());
test.use({ serviceWorkers: 'block', viewport: { width: 1000, height: 850 } });

for (const driver of ['sse', 'centrifugo']) {
  test(`MLP-477: literal backslashes in history and ${driver} delivery`, async ({ page }, testInfo) => {
    const errors = [], dialogs = [];
    page.on('pageerror', e => errors.push(e.message));
    page.on('console', m => { if (m.type() === 'error') errors.push(m.text()); });
    page.on('dialog', async d => { dialogs.push(d.message()); await d.dismiss(); });
    await page.route('**/*', async route => {
      const url = new URL(route.request().url());
      expect(url.origin).toBe(origin);
      if (url.pathname === '/api.php') {
        const action = new URLSearchParams(route.request().postData()).get('action');
        if (action === 'get_messages') return route.fulfill({ json: { success: true, data: { messages: rows } } });
        if (action === 'get_pinned') return route.fulfill({ json: { success: true, data: { pinned: null } } });
        return route.fulfill({ json: { success: true, data: [] } });
      }
      if (url.pathname === '/') return route.fulfill({ contentType: 'text/html', body: `<!doctype html>
        <meta charset="utf-8"><link rel="icon" href="data:,">
        <div id="chat"><div id="chat-messages" style="height:700px;overflow:auto"></div>
        <form id="chat-form"><textarea id="chat-input"></textarea></form></div>
        <script>${escapeHtml}
        window.currentUserId=21;window.currentUserRole='user';window.currentUsername='Synthetic477';
        window.chatConfig={driver:${JSON.stringify(driver)},centrifugo:{url:'ws://127.0.0.1:8477',token:''}};
        window.EventSource=class { constructor(){window.testSse=this} addEventListener(){} close(){} };
        window.Centrifuge=class { on(){} newSubscription(){return {on:(name,cb)=>window.testPublication=cb,subscribe(){}}} connect(){} disconnect(){} };
        </script><script src="/assets/js/jquery.min.js"></script>
        <script src="/src/Components/Chat/assets/chat-core.js"></script>` });
      const files = ['/assets/js/jquery.min.js', '/src/Components/Chat/assets/chat-core.js'];
      if (files.includes(url.pathname)) return route.fulfill({ contentType: 'text/javascript', body: fs.readFileSync(path.join(root, url.pathname), 'utf8') });
      if (url.pathname === '/assets/img/default-avatar.png') return route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>' });
      throw new Error('Unexpected local request: ' + url.pathname);
    });
    await page.goto(origin);
    for (let i = 0; i < texts.length; i++) {
      const row = page.locator(`.chat-message[data-id="${i + 1}"] .chat-text`);
      await expect(row, JSON.stringify(errors)).toBeVisible();
      await expect(row).toHaveText(texts[i]);
    }
    // Inject JSON at the actual transport callback and use the unchanged chat-core renderer.
    await page.evaluate(({ rows, driver }) => {
      for (const row of rows) {
        const payload = JSON.parse(JSON.stringify({ ...row, id: row.id + 100 }));
        if (driver === 'sse') window.testSse.onmessage({ data: JSON.stringify(payload) });
        else window.testPublication({ data: payload });
      }
    }, { rows, driver });
    for (let i = 0; i < texts.length; i++) {
      const row = page.locator(`.chat-message[data-id="${i + 101}"] .chat-text`);
      await expect(row, JSON.stringify(errors)).toBeVisible();
      await expect(row).toHaveText(texts[i]);
    }
    await page.evaluate(() => window.reloadChatMessages());
    await expect(page.locator('.chat-message')).toHaveCount(texts.length);
    expect(await page.locator('.chat-text script, .chat-text img').count()).toBe(0);
    expect(dialogs).toEqual([]);
    expect(errors).toEqual([]);
    await page.screenshot({ path: path.join(root, 'docs/tests/MLP-477', `${testInfo.project.name}-${driver}.png`), fullPage: true });
  });
}
