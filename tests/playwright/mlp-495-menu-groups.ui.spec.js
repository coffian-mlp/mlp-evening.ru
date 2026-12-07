const { test, expect } = require('@playwright/test');

// tests/helpers/header_environment.sh and tests/helpers/menu_groups_fixture.php
const origin = 'http://127.0.0.1:8487';
test.use({ serviceWorkers: 'block' });

for (const [width, height] of [[1920, 920], [1440, 760], [1366, 630], [1470, 830], [390, 844], [360, 800]]) {
  test(`MLP-495: группы меню главной при ${width}×${height}`, async ({ page }) => {
    const errors = [];
    page.on('console', message => {
      if (message.type() === 'error') errors.push(message.text());
    });
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => {
      const url = new URL(route.request().url());
      if (url.origin !== origin || url.pathname.startsWith('/live/')) return route.fulfill({ status: 204 });
      if (url.pathname === '/chat_stream.php') {
        return route.fulfill({ contentType: 'text/event-stream', body: ': idle\n\n' });
      }
      return route.continue();
    });

    await page.setViewportSize({ width, height });
    await page.goto(origin);
    await page.evaluate(() => document.fonts.ready);
    const nav = page.locator('.site-nav-stream');
    await expect(nav.locator('[data-stream-status-header]')).toBeVisible();
    if (width > 768) {
      const centers = await nav.locator(':scope > :visible').evaluateAll(items => items.map(item => {
        const box = item.getBoundingClientRect();
        return box.y + box.height / 2;
      }));
      expect(centers.length).toBeGreaterThan(2);
      expect(Math.max(...centers) - Math.min(...centers)).toBeLessThan(3);
    } else {
      await expect(nav.locator('.site-nav-link:visible')).toHaveCount(0);
    }

    const logo = await page.locator('.video-container .header .site-logo').boundingBox();
    const stage = await page.locator('.video-stage').boundingBox();
    expect(stage.y).toBeGreaterThanOrEqual(logo.y + logo.height - 1);

    await page.getByRole('button', { name: 'Меню', exact: true }).click();
    const panel = page.locator('.site-burger-panel');
    await expect(panel.getByText('Закрытая ссылка')).toHaveCount(0);
    await panel.getByRole('button', { name: 'Группа A' }).click();
    await expect(panel.getByRole('link', { name: 'Ссылка панели' })).toBeVisible();

    const second = panel.locator('.site-burger-parent', { hasText: 'Группа B' });
    await expect(second).toHaveCount(1);
    if (width > 768) {
      await expect(second).toBeHidden();
    } else {
      await second.click();
      await expect(panel.getByRole('link', { name: 'Ссылка шапки' })).toBeVisible();
    }
    expect(errors).toEqual([]);
  });
}
