// Конфиг Playwright: API-тесты (request-контекст) + браузерные UI-тесты (*.ui.spec.js).
// API-тесты браузеров не требуют; для UI: npx playwright install chromium firefox.
// UI-баги вида MLP-253 (контекстное меню) ловятся только в реальных движках,
// причём поведение различается (Gecko vs Blink) — поэтому два браузерных проекта.
module.exports = {
  testDir: __dirname,
  timeout: 30000,
  reporter: [['list']],
  // По одному воркеру: тесты ходят на живой прод и зависят от роли тестового юзера.
  workers: 1,
  projects: [
    { name: 'api', testIgnore: /\.ui\.spec\.js$/ },
    { name: 'chromium-ui', testMatch: /\.ui\.spec\.js$/, use: { browserName: 'chromium' } },
    { name: 'webkit-ui', testMatch: /mlp-(550-admin-pages|551-lyra-pages|552-admin-sections|554-logout-header|555-snowball)\.ui\.spec\.js$/, use: { browserName: 'webkit' } },
    { name: 'firefox-ui', testMatch: /\.ui\.spec\.js$/, use: {
      browserName: 'firefox',
      // Локальная песочница выставляет системный прокси — Gecko его подхватывает
      // (NS_ERROR_PROXY_CONNECTION_REFUSED), Chromium нет. Ходим напрямую.
      launchOptions: { firefoxUserPrefs: { 'network.proxy.type': 0 } },
    } },
  ],
};
