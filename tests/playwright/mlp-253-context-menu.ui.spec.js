// MLP-253 (v4.8.1): контекстное меню чата.
// Баг: на index.php меню (ПКМ / кнопка ⚡) не открывалось (Firefox как минимум) —
// absolute-меню с page-координатами внутри positioned/overflow-предков; там, где
// открывалось, высокое меню уезжало за нижнюю границу экрана.
// Фикс: меню в body, position:fixed, clamp во вьюпорт. Закреп — кнопкой 📌 на
// сообщении (вынесен из меню).
//
// Env: MLP_BASE_URL, MLP_LOGIN, MLP_PASS (тестовый юзер Claude).
const { test, expect } = require('@playwright/test');
const { randomUUID } = require('node:crypto');

const BASE = process.env.MLP_BASE_URL || 'https://mlp-evening.ru';
const LOGIN = process.env.MLP_LOGIN || 'Claude';
const PASS = process.env.MLP_PASS || '';

test.describe('MLP-253: контекстное меню чата', () => {
  test.skip(!PASS, 'MLP_PASS не задан');

  let context, page;

  test.beforeEach(async ({ browser }) => {
    context = await browser.newContext({ baseURL: BASE, viewport: { width: 1280, height: 800 } });
    // Логин через request — cookie-jar общий с браузерным контекстом.
    const res = await (await context.request.post('/api.php', {
      form: { action: 'login', username: LOGIN, password: PASS },
    })).json();
    expect(res.success, 'логин тестовым юзером').toBeTruthy();
    page = await context.newPage();
  });

  test.afterEach(async () => { await context.close(); });

  async function openChat(path) {
    await page.goto(path, { waitUntil: 'domcontentloaded' });
    if (await page.locator('#privacy-panel').isVisible()) {
      await page.locator('[data-privacy-necessary]').click();
    }
  }

  for (const path of ['/', '/chat_popup.php']) {
    test(`меню по ПКМ открывается во вьюпорте: ${path}`, async () => {
      await openChat(path);
      const messages = page.locator('.chat-message');
      await expect(messages.last()).toBeVisible({ timeout: 15000 });

      // ПКМ по НИЖНЕМУ сообщению — раньше меню уезжало за нижнюю границу.
      await messages.last().click({ button: 'right' });

      const menu = page.locator('#chat-context-menu');
      await expect(menu, 'меню видимо').toBeVisible();

      const box = await menu.boundingBox();
      const vp = page.viewportSize();
      expect(box, 'у меню есть геометрия').toBeTruthy();
      expect(box.x, 'левый край в экране').toBeGreaterThanOrEqual(0);
      expect(box.y, 'верхний край в экране').toBeGreaterThanOrEqual(0);
      expect(box.x + box.width, 'правый край в экране').toBeLessThanOrEqual(vp.width + 1);
      expect(box.y + box.height, 'нижний край в экране (раньше уезжал)').toBeLessThanOrEqual(vp.height + 1);

      // Координаты углов проверяем также во встроенном чате, где ширина
      // колонки ограничивает доступные позиции реального указателя.
      const viewportWidth = await page.evaluate(() => document.documentElement.clientWidth);
      for (const clientY of [0, vp.height - 1]) {
        await messages.last().evaluate((element, point) => {
          element.dispatchEvent(new MouseEvent('contextmenu', {
            bubbles: true, cancelable: true, button: 2, ...point,
          }));
        }, { clientX: viewportWidth - 1, clientY });
        const edge = await menu.boundingBox();
        expect(edge.x + edge.width).toBeCloseTo(viewportWidth - 8, 0);
        if (clientY === 0) {
          expect(edge.y).toBeCloseTo(8, 0);
        } else {
          expect(edge.y + edge.height).toBeCloseTo(vp.height - 8, 0);
        }
      }

      // Пункты закрепа из меню вынесены (MLP-253).
      await expect(menu.locator('[data-action="pin"], [data-action="unpin"]')).toHaveCount(0);

      // Клик мимо меню закрывает его.
      await page.mouse.click(10, 10);
      await expect(menu).toBeHidden();
    });

    test(`ответ, правка и удаление своего сообщения через меню: ${path}`, async () => {
      test.skip(!['127.0.0.1', 'localhost'].includes(new URL(BASE).hostname), 'Требуется локальный стенд');
      await openChat(path);
      const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
      const text = 'Проверка меню ' + randomUUID();
      const sent = await context.request.post('/api.php', {
        form: { action: 'send_message', message: text, csrf_token: csrf },
      });
      expect((await sent.json()).success).toBe(true);
      await openChat(path);
      const created = page.locator('.chat-message').filter({ hasText: text });
      await expect(created).toHaveCount(1);
      const id = await created.getAttribute('data-id');
      const message = page.locator(`.chat-message[data-id="${id}"]`);
      const author = await message.locator('.username').innerText();
      const input = page.locator('#chat-input');
      const menu = page.locator('#chat-context-menu');

      await message.click({ button: 'right' });
      await menu.locator('[data-action="reply"]').click();
      await expect(input).toHaveValue('@' + author + ' ');

      await message.click({ button: 'right' });
      await menu.locator('[data-action="edit"]').click();
      await expect(input).toHaveValue(text);
      await expect(input).toHaveAttribute('data-editing-id', id);
      const edited = text + ' (изменено)';
      await input.fill(edited);
      await page.locator('#chat-form button[type="submit"]').click();
      await expect(input).toHaveValue('');
      await openChat(path);
      await expect(message).toContainText(edited);

      await message.click({ button: 'right' });
      await menu.locator('[data-action="delete"]').click();
      await expect(page.locator('#chat-confirm-text')).toHaveText('Удалить сообщение?');
      const deleted = page.waitForResponse(response => {
        const body = new URLSearchParams(response.request().postData() || '');
        return body.get('action') === 'delete_message' && body.get('message_id') === id;
      });
      await page.locator('#chat-confirm-yes').click();
      expect((await (await deleted).json()).success).toBe(true);
    });
  }

  test('меню в body, position fixed (страховка от клипа предками)', async () => {
    await page.goto('/', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('.chat-message').last()).toBeVisible({ timeout: 15000 });
    const info = await page.evaluate(() => {
      const m = document.getElementById('chat-context-menu');
      return { parent: m.parentElement.tagName, position: getComputedStyle(m).position };
    });
    expect(info.parent).toBe('BODY');
    expect(info.position).toBe('fixed');
  });
});
