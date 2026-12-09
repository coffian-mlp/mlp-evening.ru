const {test, expect} = require('@playwright/test');
const {existsSync} = require('node:fs');
const path = require('node:path');

// Run against nginx with the production try_files fallback and no error_page 404.
const base = process.env.MLP_BASE_URL;
test.use({serviceWorkers: 'block'});
test.beforeAll(() => {
    if (!base || !/^http:\/\/(?:127\.0\.0\.1|localhost):\d+$/.test(base)) {
        throw new Error('Set MLP_BASE_URL to the local nginx lab');
    }
});

for (const pathname of ['/', '/?source=pwa', '/index.php', '/index.php?next=/not-found']) {
    test('Главная открывается по ' + pathname, async ({request}) => {
        const response = await request.get(base + pathname, {maxRedirects: 0});
        expect(response.status()).toBe(200);
        expect(await response.text()).toContain('class="player-container"');
    });
}

const missing = ['/missing-mlp511', '/missing-mlp511/nested/?from=/', '/assets/mlp511-missing.css', '/404.php'];
if (!existsSync(path.resolve(__dirname, '../../robots.txt'))) missing.push('/robots.txt');
for (const pathname of missing) {
    test('Страница ошибки по ' + pathname, async ({request}) => {
        const response = await request.get(base + pathname, {maxRedirects: 0});
        expect(response.status()).toBe(404);
        const html = await response.text();
        expect(html).toContain('Страница потерялась');
        expect(html).not.toContain('class="player-container"');
    });
}

test('Отсутствующий статический файл компонента возвращает 404', async ({request}) => {
    const response = await request.get(base + '/src/Components/mlp511-missing.css', {maxRedirects: 0});
    expect(response.status()).toBe(404);
    expect(await response.text()).not.toContain('class="player-container"');
});

test('Страница, API и ресурсы PWA обслуживаются своими обработчиками', async ({request}) => {
    const page = await request.get(base + '/episodes.php', {maxRedirects: 0});
    expect(page.status()).toBe(200);
    expect(await page.text()).toContain('Эпизоды');

    const api = await request.post(base + '/api.php', {form: {action: 'get_public_events'}});
    expect(api.status()).toBe(200);
    expect((await api.json()).success).toBe(true);

    const manifest = await request.get(base + '/manifest.json');
    expect((await manifest.json()).start_url).toBe('/');
    const worker = await request.get(base + '/sw.js');
    expect(worker.status()).toBe(200);
    expect(worker.headers()['content-type']).toContain('javascript');
});

test('Со страницы ошибки можно вернуться на главную', async ({page}) => {
    await page.route('**/*', route => {
        if (new URL(route.request().url()).origin !== base) return route.abort();
        return route.continue();
    });
    const response = await page.goto(base + '/missing-mlp511/browser');
    expect(response.status()).toBe(404);
    await expect(page.getByRole('heading', {name: /Страница потерялась/})).toBeVisible();
    await page.locator('.error-content a[href="/"]').click();
    await expect(page).toHaveURL(base + '/');
    await expect(page.locator('.player-container')).toBeVisible();
});
