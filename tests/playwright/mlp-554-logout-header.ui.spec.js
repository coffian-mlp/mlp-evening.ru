const {test, expect} = require('@playwright/test');

const base = process.env.MLP_BASE_URL;
test.skip(!base || !/^http:\/\/127\.0\.0\.1:\d+$/.test(base), 'Только локальный Docker-стенд');
test.use({serviceWorkers: 'block'});

function isLogout(request) {
    if (new URL(request.url()).pathname !== '/api.php' || request.method() !== 'POST') return false;
    const body = request.postData() || '';
    // Старый обработчик админки отправлял FormData, профиль — URLSearchParams.
    return new URLSearchParams(body).get('action') === 'logout'
        || /name="action"\r?\n\r?\nlogout\r?\n/.test(body);
}

test.beforeEach(async ({page}) => {
    await page.route('**/*', route => new URL(route.request().url()).origin === base
        ? route.continue() : route.abort());
    const response = await page.request.post(base + '/api.php', {form: {
        action: 'login', username: process.env.MLP_LOGIN, password: process.env.MLP_PASS,
    }});
    expect((await response.json()).success).toBe(true);
});

const header = '.main-header .btn-logout';
const profile = '#logout-form button';
for (const path of ['/schedule.php', '/episodes.php', '/archive.php', '/privacy.php',
    '/stream-preview.php', '/403.php', '/dashboard/', '/profile.php', '/', '/chat_popup.php']) {
    const modal = path === '/' || path === '/chat_popup.php';
    const buttons = modal ? [profile] : path === '/profile.php' ? [header, profile] : [header];
    for (const button of buttons) {
        test('logout-header ' + path + (button === header ? ' шапка' : ' профиль'), async ({page}) => {
            if (modal) await page.route('**/chat_stream.php*', route => route.abort());
            await page.goto(base + path);
            if (modal) await page.locator('.profile-link').click();
            const requests = [];
            page.on('request', request => {
                if (isLogout(request)) requests.push(request.resourceType());
            });
            const [navigation] = await Promise.all([
                page.waitForNavigation({waitUntil: 'domcontentloaded'}),
                page.locator(button).click(),
            ]);
            const probe = await page.request.get(base + '/profile.php', {maxRedirects: 0});
            expect.soft(requests).toEqual(['xhr']);
            expect.soft(probe.status()).toBe(302);
            expect.soft(navigation.headers()['content-type']).toContain('text/html');
            const expected = ['/dashboard/', '/profile.php', '/stream-preview.php'].includes(path)
                ? '/login.php' : path;
            expect(new URL(page.url()).pathname).toBe(expected);
            await expect(page.locator(header)).toHaveCount(0);
        });
    }
}

test('logout-header ошибка сети сохраняет страницу и сессию', async ({page}) => {
    await page.goto(base + '/dashboard/');
    await page.route('**/api.php', route => isLogout(route.request()) ? route.abort() : route.fallback());
    await page.locator(header).click();
    await expect(page.locator('.flash-message')).toContainText('Ошибка сети при выходе');
    await expect(page.locator(header)).toBeEnabled();
    expect((await page.request.get(base + '/profile.php', {maxRedirects: 0})).status()).toBe(200);
});
