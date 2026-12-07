const {expect} = require('@playwright/test');

// This suite only accepts a loopback synthetic lab, never a production account.
const origin = process.env.MLP487_URL || 'http://127.0.0.1:8507';
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(origin)) throw Error('Synthetic loopback URL required');

async function prepare(page, admin = false, scale = 100) {
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    page.on('console', m => { if (m.type() === 'error') errors.push(m.text()); });
    await page.addInitScript(() => localStorage.setItem('mlp.theme', 'luna'));
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.fulfill({contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg"/>'});
        if (url.pathname.startsWith('/live/')) return route.fulfill({body: 'synthetic idle media'});
        if (url.pathname === '/chat_stream.php') return route.fulfill({contentType: 'text/event-stream', body: ': synthetic idle\n\n'});
        if (url.pathname === '/api.php' && url.searchParams.get('action') === 'stream_status') {
            const now = Math.floor(Date.now() / 1000);
            return route.fulfill({json: {success: true, data: {source: 'self_hosted', state: 'live', observed_at: now, expires_at: now + 35, revision: now, live_since: now - 600, ended_at: null}}});
        }
        return route.continue();
    });
    const login = await page.request.get(origin + '/login.php');
    const csrf = (await login.text()).match(/meta name="csrf-token" content="([^"]+)"/)[1];
    const response = await page.request.post(origin + '/api.php', {form: {action: 'login', username: admin ? 'synthetic487admin' : 'synthetic487', password: 'Synthetic487!OnlyLocal', csrf_token: csrf}});
    expect((await response.json()).success).toBe(true);
    expect((await (await page.request.post(origin + '/api.php', {form: {action: 'privacy_choices', analytics: '0', external_media: '0', csrf_token: csrf}})).json()).success).toBe(true);
    await setScale(page, scale, csrf);
    return {errors, csrf};
}

async function setScale(page, scale, csrf) {
    const response = await page.request.post(origin + '/api.php', {form: {action: 'update_profile', font_scale: String(scale), csrf_token: csrf}});
    expect((await response.json()).success).toBe(true);
}

async function settleAnimations(page) {
    // Font-size and search entry transitions last at most 300ms. Hidden dashboard
    // tabs can retain suspended animations, so waiting for every finished promise
    // would include unrelated, non-rendering elements in Firefox.
    await page.waitForTimeout(400);
}

async function visit(page, url) {
    await page.goto(origin + url);
    await page.evaluate(() => document.fonts.ready);
    // Controls animate font-size through transition:all after applyFontScale().
    await settleAnimations(page);
}

module.exports = {prepare, setScale, visit, settleAnimations};
