const { test, expect } = require('@playwright/test');
const path = require('node:path');

const component = path.resolve(__dirname, '../../src/Components/AdminUsage/templates/default');
const origin = 'http://127.0.0.1:8501';

test.use({ serviceWorkers: 'block' });

test('MLP-501: дашборд различает генерацию и перерисовку', async ({ page }) => {
  const rows = ['image', 'image_redraw'].map(task => ({
    provider: 'routerai', model: 'test/drawing', task, attempts: 1, errors: 0, truncated: 0,
    input_tokens: null, output_tokens: null, total_tokens: null, unknown_usage: 1,
    unknown_cost: 0, estimated_cost: 4, currency: 'RUB',
  }));
  await page.route('**/*', async route => {
    const url = route.request().url();
    if (url === origin + '/') {
      return route.fulfill({ path: path.join(component, 'template.php'), contentType: 'text/html; charset=utf-8' });
    }
    if (url === origin + '/api.php') {
      expect(new URLSearchParams(route.request().postData()).get('action')).toBe('get_llm_usage');
      return route.fulfill({ json: { success: true, data: { rows, days: 30, rates: [] } } });
    }
    return route.abort();
  });
  await page.goto(origin);
  await page.addScriptTag({ path: path.join(component, 'script.js') });
  const expenses = page.getByRole('region', { name: 'Расходы по моделям' });
  await expect(expenses.getByRole('cell', { name: 'Изображения', exact: true })).toBeVisible();
  await expect(expenses.getByRole('cell', { name: 'Перерисовка рисунка', exact: true })).toBeVisible();
});
