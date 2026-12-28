const {dashboard, panels} = require('./dashboard-pages');
// MLP-256 — каркас дашборда (8 разделов, полная ширина, компактное меню) + /login.
// Браузерные сценарии: гейт неавторизованного, вход админа со страницы /login.php,
// обход всех вкладок (с ожиданием lazy-данных), legacy-хеши, полная ширина,
// вход не-админа → главная.
//
// Env: MLP_BASE_URL, MLP_LOGIN, MLP_PASS (тестовый юзер Claude).
//   MLP_ADMIN=1 — роль Claude=admin (админ-сценарии); без него — сценарий не-админа.

const { test, expect } = require('@playwright/test');

const BASE = process.env.MLP_BASE_URL;
const LOGIN = process.env.MLP_LOGIN;
const PASS = process.env.MLP_PASS;
const IS_ADMIN = process.env.MLP_ADMIN === '1';

test.use({ ignoreHTTPSErrors: true, viewport: { width: 1600, height: 900 } });

async function uiLogin(page) {
  await page.goto(BASE + '/login.php', { waitUntil: 'domcontentloaded' });
  await page.fill('#ajax-login-form input[name="username"]', LOGIN);
  await page.fill('#ajax-login-form input[name="password"]', PASS);
  await page.click('#ajax-login-form button[type="submit"]');
  await page.waitForURL((url) => !url.pathname.includes('login.php'), { timeout: 15000, waitUntil: 'domcontentloaded' });
}

test('гость: /dashboard/ редиректит на /login.php с redirect (MLP-256)', async ({ page }) => {
  expect(BASE, 'MLP_BASE_URL must be set').toBeTruthy();
  await page.goto(BASE + '/dashboard/', { waitUntil: 'domcontentloaded' });
  await expect(page).toHaveURL(/login\.php\?redirect=/);
  await expect(page.locator('#ajax-login-form')).toBeVisible();
  // Регистрации на странице нет
  await expect(page.locator('#register-form-wrapper')).toHaveCount(0);
});

test('админ: вход с /login.php → дашборд, активен календарь, 8 разделов (MLP-256/259)', async ({ page }) => {
  test.skip(!IS_ADMIN, 'нужен MLP_ADMIN=1');
  await page.goto(BASE + '/dashboard/', { waitUntil: 'domcontentloaded' }); // гость → login.php?redirect=/dashboard/
  await page.fill('#ajax-login-form input[name="username"]', LOGIN);
  await page.fill('#ajax-login-form input[name="password"]', PASS);
  await page.click('#ajax-login-form button[type="submit"]');

  await page.waitForURL(/\/dashboard\//, { timeout: 15000, waitUntil: 'domcontentloaded' });
  await expect(page.locator('nav[aria-label=Разделы] .nav-tile')).toHaveCount(8);
  await expect(page.locator('.dashboard-tabs .active .label')).toHaveText('Календарь');
  await expect(page.locator('#tab-events')).toBeVisible();
});

test('админ: обход вкладок, lazy-данные подгружаются (MLP-256/259)', async ({ page }) => {
  test.skip(!IS_ADMIN, 'нужен MLP_ADMIN=1');
  await uiLogin(page);
  await page.goto(BASE + '/dashboard/', { waitUntil: 'domcontentloaded' });

  // Вкладка «Пользователи»: ждём get_users при клике
  const usersResp = page.waitForResponse((r) =>
    r.url().includes('/api.php') && (r.request().postData() || '').includes('action=get_users'));
  await page.locator('nav[aria-label=Разделы] a[href="' + dashboard('users') + '"]').click();
  await usersResp;
  await expect(page.locator('#tab-users')).toBeVisible();

  // Вкладка «Стикеры»: ждём get_stickers
  const stickersResp = page.waitForResponse((r) =>
    r.url().includes('/api.php') && (r.request().postData() || '').includes('action=get_stickers'));
  await page.locator('nav[aria-label=Разделы] a[href="' + dashboard('stickers') + '"]').click();
  await stickersResp;
  await expect(page.locator('#tab-stickers')).toBeVisible();

  for (const panel of panels) {
    await page.goto(BASE + dashboard(panel));
    await expect(page.locator('#tab-' + panel)).toBeVisible();
    await expect(page).toHaveURL(BASE + dashboard(panel));
  }
  await page.goto(BASE + dashboard('bot-commands'));
  await expect(page.locator('#tab-bot-commands #bot-command-form')).toBeAttached();
  await page.goto(BASE + dashboard('history'));
  await expect(page.locator('#tab-history #watch-history-table')).toBeAttached();
  await page.goto(BASE + dashboard('tools'));
  await expect(page.locator('#tab-tools .card.danger-zone')).toBeAttached();
});

test('legacy-хеши открывают новые вкладки (MLP-256)', async ({ page }) => {
  test.skip(!IS_ADMIN, 'нужен MLP_ADMIN=1');
  await uiLogin(page);

  const cases = [
    ['#tab-controls', '#tab-settings'],
    ['#tab-bot-commands', '#tab-bot-commands'],
    ['#tab-history', '#tab-history'],
    ['#tab-moderation', '#tab-moderation'],
  ];
  for (const [legacy, target] of cases) {
    await page.goto(BASE + '/dashboard/' + legacy, { waitUntil: 'domcontentloaded' });
    await expect(page.locator(target), `${legacy} → ${target}`).toBeVisible();
  }
});

test('полная ширина: контейнер ≥ 90% окна на 1600px (MLP-256)', async ({ page }) => {
  test.skip(!IS_ADMIN, 'нужен MLP_ADMIN=1');
  await uiLogin(page);
  await page.goto(BASE + '/dashboard/', { waitUntil: 'domcontentloaded' });

  const width = await page.evaluate(() =>
    document.querySelector('.dashboard-layout .container').getBoundingClientRect().width);
  expect(width, 'контент должен занимать почти всю ширину').toBeGreaterThan(1600 * 0.9);

  // Нет горизонтального скролла страницы
  const overflow = await page.evaluate(() =>
    document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(overflow, 'страница не должна скроллиться горизонтально').toBeLessThanOrEqual(0);

  // Меню в одну строку: все 8 разделов на одной высоте
  const tops = await page.$$eval('nav[aria-label=Разделы] .nav-tile', (els) => els.map((e) => e.getBoundingClientRect().top));
  expect(new Set(tops.map((t) => Math.round(t))).size, 'все табы в одной строке').toBe(1);
});

test('не-админ: после входа с /login.php уводит на главную (MLP-256)', async ({ page }) => {
  test.skip(IS_ADMIN, 'сценарий для роли user (запусти без MLP_ADMIN)');
  await page.goto(BASE + '/login.php', { waitUntil: 'domcontentloaded' });
  await page.fill('#ajax-login-form input[name="username"]', LOGIN);
  await page.fill('#ajax-login-form input[name="password"]', PASS);
  await page.click('#ajax-login-form button[type="submit"]');
  await page.waitForURL((url) => !url.pathname.includes('login.php'), { timeout: 15000, waitUntil: 'domcontentloaded' });
  expect(new URL(page.url()).pathname, 'не-админ должен оказаться на главной').toBe('/');
});
