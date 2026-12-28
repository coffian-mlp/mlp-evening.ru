const {dashboard} = require('./dashboard-pages');
const { test, expect } = require('@playwright/test');

const base = 'http://127.0.0.1:8516'; // tests/helpers/whats_new_environment.sh up + seed
test.use({ serviceWorkers: 'block' });

test('Настройки бота объясняют назначение быстрой модели', async ({ page }) => {
    await page.route('**/*', route => new URL(route.request().url()).origin === base
        ? route.continue() : route.abort());

    const loginPage = await page.request.get(base + '/login.php');
    const csrf = (await loginPage.text()).match(/name="csrf-token" content="([^"]+)"/)[1];
    const login = await page.request.post(base + '/api.php', { form: {
        action: 'login', username: 'synthetic516admin', password: 'Local516Fixture', csrf_token: csrf,
    } });
    expect((await login.json()).success).toBe(true);

    const response = await page.goto(base + dashboard('models'));
    expect(response.status()).toBe(200);
    const model = page.getByRole('textbox', { name: 'Быстрая модель у основного провайдера' });
    await expect(model).toBeVisible();
    await expect(model).toHaveAttribute('name', 'ai_fast_model');
    await expect(model).toHaveAttribute('placeholder', 'Пусто — только основная модель');
    await expect(model).toHaveAccessibleDescription(/не успела ответить на обращение.*поиска.*ассоциации памяти.*конспект.*анонсов.*Спонтанные реплики пишет основная модель/);
    await expect(page.locator('#ai_fast_model_hint')).toBeVisible();
});
