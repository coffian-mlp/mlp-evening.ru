const {test, expect} = require('@playwright/test');
const path = require('node:path');

const base = process.env.MLP_BASE_URL;
const shots = path.resolve(__dirname, '../../docs/tests/MLP-507/deploy');
test.use({serviceWorkers: 'block'});

for (const [theme, colorScheme] of [['luna', 'dark'], ['celestia', 'light']]) {
    for (const [width, height] of [[1920, 945], [390, 844]]) {
        test(`MLP-507: ${theme} background on the home page at ${width}×${height}`, async ({page, browserName}) => {
            if (!base || !['127.0.0.1', 'localhost'].includes(new URL(base).hostname)) {
                throw new Error('Set MLP_BASE_URL to the local test site');
            }
            const url = new URL(`/assets/img/themes/${theme}-background.webp?v=20261209`, base).href;
            await page.setViewportSize({width, height});
            await page.emulateMedia({colorScheme});
            await page.routeWebSocket('**/*', () => {});
            await page.route('**/*', route => {
                const request = new URL(route.request().url());
                if (request.origin !== new URL(base).origin || request.pathname === '/chat_stream.php') {
                    return route.abort();
                }
                if (request.pathname.startsWith('/live/')) return route.fulfill({status: 404});
                return route.continue();
            });

            const [background] = await Promise.all([
                page.waitForResponse(url),
                page.goto(base, {waitUntil: 'domcontentloaded'}),
            ]);
            expect(background.status()).toBe(200);
            await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
            await expect(page.locator('html')).toHaveCSS('background-image', `url("${url}")`);
            const size = await page.evaluate(async src => {
                const image = new Image();
                image.src = src;
                await image.decode();
                return [image.naturalWidth, image.naturalHeight];
            }, url);
            expect(size).toEqual([1672, 941]);
            if (await page.locator('#privacy-panel').isVisible()) {
                await page.locator('[data-privacy-necessary]').click();
                await expect(page.locator('#privacy-panel')).toBeHidden();
            }
            const player = page.locator('[data-self-hosted-url^="/live/"]');
            if (await player.count()) await expect(player).toHaveClass(/self-hosted-offline/);
            await page.screenshot({path: path.join(shots, `${browserName}-${theme}-${width}x${height}.png`)});
        });
    }
}
