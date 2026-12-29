const { test: base, expect } = require('@playwright/test');
const http = require('node:http');
const BASE = process.env.MLP_BASE_URL;

// В WebKit setOffline прерывает fetch даже у страницы под управлением Service Worker.
// Отдельный loopback-шлюз позволяет отключить источник после заполнения кеша.
const test = base.extend({
    site: async ({ browserName, context }, use) => {
        base.skip(!BASE, 'MLP_BASE_URL required');
        if (browserName !== 'webkit') {
            try {
                await use({ origin: BASE, disconnect: () => context.setOffline(true) });
            } finally {
                await context.setOffline(false);
            }
            return;
        }

        const upstream = new URL(BASE).origin;
        const server = http.createServer();
        await new Promise((resolve, reject) => server.once('error', reject).listen(0, '127.0.0.1', resolve));
        const host = '127.0.0.1:' + server.address().port;
        const pages = new Set(['/episodes.php', '/sw.js', '/manifest.json', '/favicon.png']);
        const assetPath = /^\/(?:assets|src\/Components)\/[\w./-]+\.(?:css|js|png|webp|svg|woff2?)$/;
        server.on('request', async (req, res) => {
            try {
                const url = new URL(req.url, upstream);
                if (req.method !== 'GET' || req.headers.host !== host || url.origin !== upstream ||
                    !(pages.has(url.pathname) || assetPath.test(url.pathname))) {
                    res.writeHead(404).end();
                    return;
                }
                const response = await fetch(url, { redirect: 'error', signal: AbortSignal.timeout(10000) });
                const body = Buffer.from(await response.arrayBuffer());
                res.writeHead(response.status, {
                    'Content-Type': response.headers.get('content-type') || 'application/octet-stream',
                    'Cache-Control': 'no-store',
                }).end(body);
            } catch {
                res.writeHead(502).end();
            }
        });
        const disconnect = async () => {
            if (!server.listening) return;
            const closed = new Promise(resolve => server.close(resolve));
            server.closeAllConnections();
            await closed;
        };
        try {
            await use({ origin: 'http://' + host, disconnect });
        } finally {
            await disconnect();
        }
    },
});

test.use({launchOptions:{args:['--no-proxy-server'],firefoxUserPrefs:{'network.proxy.type':0}}});
test('MLP-545 service worker activates, retires the previous cache and serves cached assets offline', async ({ page, site }) => {
    await page.goto(site.origin + '/manifest.json');
    await page.evaluate(async () => { await caches.open('mlp-evening-v4.17.0-mlp545'); });
    await page.goto(site.origin + '/episodes.php');
    await page.evaluate(async () => { await navigator.serviceWorker.ready; });
    await expect.poll(() => page.evaluate(() => caches.keys())).toContain('mlp-evening-v4.17.0-mlp555');
    await expect.poll(() => page.evaluate(() => caches.keys())).not.toContain('mlp-evening-v4.17.0-mlp545');
    await page.reload();
    await expect.poll(() => page.evaluate(() => Boolean(navigator.serviceWorker.controller))).toBe(true);
    const probe = () => page.evaluate(() => fetch('/sw.js?offline-probe', { cache: 'no-store' }).then(r => r.status, () => null));
    expect(await probe()).toBe(200);
    const snow = ['/assets/css/snow.css?v=545', '/assets/js/snow.js?v=545'];
    for (const url of snow) {
        expect(await page.evaluate(async path => !!(await caches.match(path)), url)).toBe(false);
        expect(await page.evaluate(async path => (await fetch(path)).status, url)).toBe(200);
    }
    await site.disconnect();
    expect(await probe()).toBeNull();
    for (const url of snow) {
        expect(await page.evaluate(async path => (await fetch(path)).status, url)).toBe(200);
    }
    const asset = await page.evaluate(async () => {
        const response = await fetch('/assets/css/main.css');
        return { status: response.status, css: await response.text() };
    });
    expect(asset.status).toBe(200);
    expect(asset.css).toContain('max(450px, 22vw)');
    expect(asset.css).toContain('max(640px, 22vw)');
    expect(asset.css).toContain('flex: 0 0 var(--chat-column-width)');
    const dashboard = await page.evaluate(() => fetch('/assets/js/dashboard.js').then(r => r.text()));
    expect(dashboard).toContain('.whats-new-form');
    const catalogue = await page.evaluate(() => fetch('/src/Components/AdminWhatsNew/templates/default/script.js').then(r => r.text()));
    expect(catalogue).toContain('#whats-new-editor');
    const pinned = await page.evaluate(async () => (await fetch('/src/Components/Chat/assets/chat-core.css')).text());
    expect(pinned).toContain('@container pinned-poll');
    expect(pinned).toContain('.reaction-picker.opens-down');
    const chat = await page.evaluate(async () => (await fetch('/src/Components/Chat/assets/chat-core.js')).text());
    expect(chat).toContain('mlp:chat-message');
    expect(chat).toContain('mlp:close-reactions');
    const snowball = await page.evaluate(async () => (await fetch('/src/Components/Chat/assets/chat-snowball.js')).text());
    expect(snowball).toContain('snowball-flight');
    const keywords = await page.evaluate(async () => (await fetch('/src/Components/Chat/assets/keyword-alerts.js')).text());
    expect(keywords).toContain('function wordForms(word)');
    const reactions = await page.evaluate(async () => (await fetch('/src/Components/StreamReactions/templates/default/script.js')).text());
    expect(reactions).toContain('mlp:tv-mode');
    expect(reactions).toContain('KeyF');
    const reactionStyles = await page.evaluate(async () => (await fetch('/src/Components/StreamReactions/templates/default/style.css')).text());
    expect(reactionStyles).toContain('.stream-reaction-panel');
    const themes = await page.evaluate(async () => {
        const results = [];
        for (const url of ['/assets/css/themes.css', '/assets/js/theme.js', '/assets/img/themes/luna-background.webp?v=20261209', '/assets/img/themes/celestia-background.webp?v=20261209', '/assets/img/themes/luna-logo.webp', '/assets/img/themes/celestia-logo.webp']) {
            const response = await fetch(url);
            results.push({url, status:response.status, length:(await response.arrayBuffer()).byteLength});
        }
        return results;
    });
    for (const asset of themes) { expect(asset.status, asset.url).toBe(200); expect(asset.length, asset.url).toBeGreaterThan(100); }
});
