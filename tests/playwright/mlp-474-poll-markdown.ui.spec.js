const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const root = path.resolve(__dirname, '../..');
const origin = 'http://127.0.0.1:8474';
const assets = '/src/Components/Poll/templates/default/';
const screenshotDir = path.join(root, 'docs/tests/MLP-474');
const formatted = '**жирный** *курсив* ~~старый~~ `код` ||секрет||';
const rules = [['b.md-bold', 'жирный'], ['i.md-italic', 'курсив'],
  ['s.md-strike', 'старый'], ['code.md-code', 'код'], ['span.md-spoiler', 'секрет']];

test.use({ serviceWorkers: 'block' });

// Real widget, jQuery and CSS; all HTTP is fulfilled in process with synthetic API data.
// No server, production credentials, database writes or external requests are used.
async function openWidget(page, { question = formatted, texts = [formatted, 'Другой'], chat = false } = {}) {
  const errors = [], dialogs = [], requests = [];
  page.on('pageerror', error => errors.push(error.message));
  page.on('console', message => { if (message.type() === 'error') errors.push(message.text()); });
  page.on('dialog', async dialog => { dialogs.push(dialog.message()); await dialog.dismiss(); });
  const options = texts.map((text, i) => ({ id: i + 1, text, image_url: '', votes: 0, percent: 0 }));
  const poll = { id: 474, question, options, status: 'open', created_by: 99, is_multi: 0, is_anonymous: 0 };
  const data = { poll, results: { total_voters: 0, options }, my_votes: [], voters: {} };
  const chatSource = fs.readFileSync(path.join(root, 'src/Components/Chat/assets/chat-core.js'), 'utf8');
  const spoilerHandler = chatSource.match(/\$\(document\)\.on\('click', '\.md-spoiler',[\s\S]*?\n    \}\);/)[0];
  await page.route('**/*', async route => {
    const url = new URL(route.request().url());
    if (url.origin !== origin) throw new Error('External request: ' + url.origin);
    if (url.pathname === '/api.php') {
      const form = new URLSearchParams(route.request().postData());
      if (form.get('action') === 'vote_poll') {
        expect(form.get('poll_id')).toBe('474');
        const ids = form.getAll('option_ids[]').map(Number);
        requests.push(ids);
        data.my_votes = ids;
        data.results = { total_voters: ids.length ? 1 : 0, options: options.map(option => ({
          ...option, votes: ids.includes(option.id) ? 1 : 0, percent: ids.includes(option.id) ? 100 : 0,
        })) };
      } else expect(form.get('action')).toBe('get_poll');
      return route.fulfill({ json: { success: true, data } });
    }
    if (url.pathname === '/') {
      return route.fulfill({ contentType: 'text/html', body: `<!doctype html><meta charset="utf-8">
        <meta name="viewport" content="width=device-width,initial-scale=1">
        <link rel="stylesheet" href="${assets}style.css">
        ${chat ? '<link rel="stylesheet" href="/src/Components/Chat/assets/chat-core.css">' : ''}
        <style>body{background:#211a30;color:#eee;font:16px sans-serif;margin:12px}button{background:#30273e}</style>
        <div id="chat"><div id="feed"><div class="poll-widget" data-poll-id="474"></div></div>
        <div id="chat-pinned-banner"><div class="poll-widget" data-poll-id="474"></div></div></div>
        <script src="/assets/js/jquery.min.js"></script>
        <script>window.currentUserId=21;window.currentUserRole='user';${chat ? spoilerHandler : ''}</script>
        <script src="${assets}script.js"></script>
        <script>document.querySelectorAll('.poll-widget').forEach(el=>PollWidget.mount(el));</script>` });
    }
    const allowed = [assets + 'script.js', assets + 'style.css', '/assets/js/jquery.min.js',
      '/src/Components/Chat/assets/chat-core.css'];
    if (!allowed.includes(url.pathname)) throw new Error('Unexpected request: ' + url.pathname);
    return route.fulfill({ contentType: url.pathname.endsWith('.css') ? 'text/css' : 'text/javascript',
      body: fs.readFileSync(path.join(root, url.pathname)) });
  });
  await page.goto(origin, { waitUntil: 'load' });
  await expect(page.locator('#feed .poll-card')).toBeVisible();
  return { errors, dialogs, requests };
}

async function assertRules(container) {
  for (const [selector, text] of rules) await expect(container.locator(selector)).toHaveText(text);
}

async function screenshot(page, info, name) {
  fs.mkdirSync(screenshotDir, { recursive: true });
  await page.screenshot({ path: path.join(screenshotDir, `${info.project.name}-${name}.png`), fullPage: true });
}

test('MLP-474 five inline rules in question, options, pin and realtime render on desktop/mobile', async ({ page }, info) => {
  const state = await openWidget(page, { question: 'Когда проводим ~~новогодний~~ вечерок ' + formatted });
  for (const host of ['#feed', '#chat-pinned-banner']) {
    const card = page.locator(host);
    await expect(card.locator('.poll-question s.md-strike').first()).toHaveText('новогодний');
    await expect(card.locator('.poll-question')).not.toContainText('~~');
    for (const [selector, text] of rules) await expect(card.locator('.poll-question ' + selector).last()).toHaveText(text);
    await assertRules(card.locator('.poll-option-text').first());
  }
  await page.evaluate(() => document.querySelectorAll('.poll-widget').forEach(el => {
    PollWidget.update(el, { type: 'poll_vote', results: { total_voters: 2,
      options: el._poll.results.options.map(opt => ({ ...opt, votes: 2, percent: 50 })) } });
  }));
  await expect(page.locator('#feed .poll-total')).toHaveText('Голосов: 2');
  await assertRules(page.locator('#chat-pinned-banner .poll-option-text').first());
  await screenshot(page, info, 'desktop');
  await page.setViewportSize({ width: 375, height: 812 });
  await expect(page.locator('#feed .poll-question')).toBeVisible();
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
  await screenshot(page, info, 'mobile');
  // Standalone component includes only its own CSS: code and spoilers must still be styled.
  expect(await page.locator('#feed .md-code').first().evaluate(el => getComputedStyle(el).fontFamily)).toContain('monospace');
  expect(await page.locator('#feed .md-spoiler').first().evaluate(el => {
    const css = getComputedStyle(el); return css.color === css.backgroundColor;
  })).toBe(true);
  expect(state.errors).toEqual([]); expect(state.dialogs).toEqual([]);
});

test('MLP-474 renderer escapes HTML/entities and preserves unsupported or incomplete syntax', async ({ page }) => {
  const state = await openWidget(page);
  const cases = [
    ['<img src=x onerror=alert(1)><script>alert(2)</script>', '<img src=x onerror=alert(1)><script>alert(2)</script>'],
    ['" \' &lt; &amp; &quot; &#39;', '" \' &lt; &amp; &quot; &#39;'],
    ['**<img src=x onerror=alert(3)>**', '<img src=x onerror=alert(3)>'],
    ['||<script>alert(4)</script>||', '<script>alert(4)</script>'],
    ['`<svg onload=alert(5)>`', '<svg onload=alert(5)>'],
    ['[ссылка](https://example.test) ![картинка](x) > цитата @user', '[ссылка](https://example.test) ![картинка](x) > цитата @user'],
    ['<https://example.test>', '<https://example.test>'],
    ['*одинокий', '*одинокий'], ['**жирный', '**жирный'], ['~~старый', '~~старый'],
    ['`код', '`код'], ['||секрет', '||секрет'], ['конец*', 'конец*'],
    ['~~**вложенный**~~', 'вложенный'], ['**жирный**', 'жирный'],
    ['*курсив*', 'курсив'], ['~~старый~~', 'старый'], ['`код`', 'код'], ['||секрет||', 'секрет'],
    ['**две\nстроки**', 'две\nстроки'], ['****', ''], ['||||', ''], ['``', ''], ['~~~~', ''],
  ];
  const rendered = await page.evaluate(cases => cases.map(([input]) => {
    const el = document.querySelector('#feed .poll-widget');
    el._poll.poll.question = input;
    PollWidget.update(el, { results: { total_voters: 0, options: [{ id: 1, text: input }, { id: 2, text: 'Другой' }] } });
    const question = el.querySelector('.poll-question'), option = el.querySelector('.poll-option-text');
    return { question: question.textContent, option: option.textContent,
      unsafe: el.querySelectorAll('img,script,svg,a,iframe,blockquote,.md-mention').length,
      html: question.innerHTML };
  }), cases);
  for (let i = 0; i < cases.length; i++) {
    expect(rendered[i].question, cases[i][0]).toBe(cases[i][1]);
    expect(rendered[i].option, cases[i][0]).toBe(cases[i][1]);
    expect(rendered[i].unsafe, cases[i][0]).toBe(0);
  }
  expect(rendered[13].html).toBe('<s class="md-strike"><b class="md-bold">вложенный</b></s>');
  expect(state.errors).toEqual([]); expect(state.dialogs).toEqual([]);
});

test('MLP-474 italic boundaries match the server parser without client lookbehind', async ({ page }) => {
  const state = await openWidget(page);
  const cases = ['**a *b*', '*a*b*c*', '*a**b*', '*', '5 * 3', '*a*', 'слово *a*',
    '*a*\n*b*', '*a* *b*'];
  // Invoke the real server parser without constructing its database-backed manager.
  // These inputs contain no mentions/URLs and cannot trigger database or network access.
  const expected = JSON.parse(execFileSync('php', ['-r', String.raw`
    require 'autoload.php';
    $class = new ReflectionClass(Domain\ChatManager::class);
    $parser = $class->getMethod('parseMarkdown');
    $manager = $class->newInstanceWithoutConstructor();
    echo json_encode(array_map(static fn($text) => $parser->invoke($manager,
      htmlspecialchars($text, ENT_QUOTES, 'UTF-8')), json_decode(stream_get_contents(STDIN), true)));
  `], { cwd: root, input: JSON.stringify(cases), encoding: 'utf8' }));
  const rendered = await page.evaluate(cases => cases.map(input => {
    const el = document.querySelector('#feed .poll-widget');
    el._poll.poll.question = input;
    PollWidget.update(el, { results: { total_voters: 0,
      options: [{ id: 1, text: input }, { id: 2, text: 'Другой' }] } });
    return [el.querySelector('.poll-question').innerHTML, el.querySelector('.poll-option-text').innerHTML];
  }), cases);
  for (let i = 0; i < cases.length; i++) {
    expect(rendered[i], cases[i]).toEqual([expected[i], expected[i]]);
  }
  expect(state.errors).toEqual([]); expect(state.dialogs).toEqual([]);
});

test('MLP-474 clicking formatted option text including spoiler still submits a vote', async ({ page }) => {
  const state = await openWidget(page, { chat: true });
  for (const [selector] of rules) {
    await page.locator('#feed .poll-option-text ' + selector).click();
    await expect.poll(() => state.requests.length).toBe(rules.findIndex(rule => rule[0] === selector) + 1);
    expect(state.requests.at(-1)).toEqual([1]);
    await expect(page.locator('#feed .poll-option').first()).toHaveClass(/poll-option-mine/);
    await expect(page.locator('#feed .poll-total')).toHaveText('Голосов: 1');
  }
  // Chat's existing spoiler delegate runs; the successful vote then rebuilds the card.
  await expect(page.locator('#feed .poll-option-text .md-spoiler')).not.toHaveClass(/revealed/);
  expect(state.errors).toEqual([]); expect(state.dialogs).toEqual([]);
});

test('MLP-474 attendance renders all inline rules and nested clicks toggle attendance', async ({ page }, info) => {
  const state = await openWidget(page, { texts: [formatted], chat: true });
  const button = page.locator('#feed .poll-attendance-button');
  await assertRules(button);
  await button.locator('b.md-bold').click();
  await expect(button).toHaveAttribute('aria-pressed', 'true');
  expect(state.requests).toEqual([[1]]);
  await button.locator('span.md-spoiler').click();
  await expect(button).toHaveAttribute('aria-pressed', 'false');
  expect(state.requests).toEqual([[1], []]);
  await page.setViewportSize({ width: 375, height: 812 });
  await screenshot(page, info, 'attendance-mobile');
  await page.evaluate(() => document.querySelectorAll('.poll-widget').forEach(el => PollWidget.update(el, { type: 'poll_closed' })));
  await expect(button).toBeDisabled();
  expect(state.errors).toEqual([]); expect(state.dialogs).toEqual([]);
});
