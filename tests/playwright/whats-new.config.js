const path = require('node:path');

const origin = 'http://127.0.0.1:8516';
if (process.env.MLP_BASE_URL && process.env.MLP_BASE_URL !== origin) {
    throw new Error('Для проверки каталога нужен локальный стенд mlp516.');
}
process.env.MLP_BASE_URL = origin;

module.exports = {
    testDir: process.env.MLP516_BASELINE === '1'
        ? path.resolve(__dirname, '../../docs/tests/MLP-516/workspace/tests/playwright')
        : __dirname,
    testMatch: /mlp-(256-dashboard-shell|374-release-cache|516-whats-new)\.ui\.spec\.js$/,
    workers: 1,
    timeout: 30000,
    reporter: 'list',
    use: {proxy: {server: 'http://127.0.0.1:1', bypass: 'localhost,127.0.0.1'}},
    projects: ['chromium', 'firefox', 'webkit'].map(browserName => ({
        name: browserName + '-ui',
        use: {browserName},
    })),
};
