(function () {
    'use strict';
    var headers = Array.from(document.querySelectorAll('[data-stream-status-header]'));
    var rows = Array.from(document.querySelectorAll('[data-stream-status-player]'));
    if (!headers.length && !rows.length) return;
    var labels = {live: 'В эфире', offline: 'Эфир не идёт', degraded: 'Проблема с эфиром'};
    var timer = null, expiry = null, controller = null, generation = 0, stopped = false;
    var stateKey = '';
    // Header time avoids treating a viewer's inaccurate device clock as stale data.
    var clockOffset = Number.isFinite(window.serverTime) ? window.serverTime * 1000 - Date.now() : 0;
    function serverNow() { return Date.now() + clockOffset; }
    function render(data) {
        clearTimeout(expiry);
        var now = serverNow() / 1000;
        var valid = data && data.source === 'self_hosted' &&
            Number.isInteger(data.observed_at) && Number.isInteger(data.expires_at) &&
            data.observed_at <= now + 5 && data.expires_at > now && data.expires_at > data.observed_at &&
            Object.prototype.hasOwnProperty.call(labels, data.state);
        var state = valid ? data.state : 'unknown';
        var detail = '';
        if (state === 'live' && Number.isInteger(data.live_since) && data.live_since > 0 && data.live_since <= now + 5) {
            detail = 'поток идёт с ' + new Intl.DateTimeFormat('ru-RU', {timeZone: 'Europe/Moscow', hour: '2-digit', minute: '2-digit', hourCycle: 'h23'}).format(new Date(data.live_since * 1000)) + ' МСК';
        } else if (state === 'offline') detail = 'как только поток появится, метка загорится сама';
        else if (state === 'degraded') detail = 'поток прерывается, картинка может стоять';
        var key = state + '|' + detail;
        if (stateKey !== key) {
            stateKey = key;
            headers.forEach(function (node) {
                node.hidden = state !== 'live' && state !== 'degraded';
                node.dataset.streamStatusState = state;
                node.querySelector('[data-stream-status-label]').textContent = labels[state] || '';
            });
            rows.forEach(function (node) {
                node.hidden = state === 'unknown';
                node.querySelector('.stream-status-pill').dataset.streamStatusState = state;
                node.querySelector('[data-stream-status-label]').textContent = labels[state] || '';
                node.querySelector('[data-stream-status-detail]').textContent = detail;
            });
        }
        if (valid) expiry = setTimeout(function () { render(null); }, Math.min(2147483647, Math.max(1, data.expires_at * 1000 - serverNow())));
    }
    function cancel() {
        clearTimeout(timer);
        generation++;
        if (controller) controller.abort();
        controller = null;
    }
    async function poll() {
        if (stopped || document.hidden) return;
        cancel();
        var current = generation;
        var request = new AbortController();
        controller = request;
        var timeout = setTimeout(function () { request.abort(); }, 5000);
        try {
            var response = await fetch('/api.php?action=stream_status', {credentials: 'same-origin', cache: 'no-store', signal: request.signal});
            var body = response.ok ? await response.json() : null;
            if (current === generation) render(body && body.success === true ? body.data : null);
        } catch (ignored) {
            if (current === generation) render(null);
        } finally {
            clearTimeout(timeout);
            if (current === generation) {
                controller = null;
                if (!stopped && !document.hidden) timer = setTimeout(poll, 15000);
            }
        }
    }
    var initial = (headers[0] || rows[0]).dataset.streamStatusInitial;
    try { render(JSON.parse(initial)); } catch (ignored) { render(null); }
    document.addEventListener('visibilitychange', function () {
        cancel();
        if (!document.hidden) poll();
    });
    window.addEventListener('pagehide', function () { stopped = true; cancel(); clearTimeout(expiry); render(null); });
    window.addEventListener('pageshow', function (event) { if (event.persisted) { stopped = false; poll(); } });
    poll();
}());
