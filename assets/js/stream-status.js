(function () {
    'use strict';
    var headers = Array.from(document.querySelectorAll('[data-stream-status-header]'));
    var rows = Array.from(document.querySelectorAll('[data-stream-status-player]'));
    if (!headers.length && !rows.length) return;
    var labels = {live: 'В эфире', offline: 'Эфира сейчас нет', degraded: 'Сбой эфира'};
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
        var label = 'Статус эфира уточняется', detail = '';
        function moscowTime(stamp) {
            return new Intl.DateTimeFormat('ru-RU', {timeZone: 'Europe/Moscow', hour: '2-digit', minute: '2-digit', hourCycle: 'h23'}).format(new Date(stamp * 1000)) + ' МСК';
        }
        if (state === 'live' && Number.isInteger(data.live_since) && data.live_since > 0 && data.live_since <= now + 5) {
            label = 'В эфире с ' + moscowTime(data.live_since);
            detail = 'В эфире · поток идёт с ' + moscowTime(data.live_since);
        } else if (state === 'offline') {
            label = Number.isInteger(data.ended_at) && data.ended_at > 0 && data.ended_at <= now && now - data.ended_at < 7200
                ? 'Эфир закончился в ' + moscowTime(data.ended_at) : 'Эфира сейчас нет';
            detail = label;
        } else if (state === 'degraded') label = detail = 'Сбой эфира: поток прерывается';
        var key = state + '|' + label;
        if (stateKey !== key) {
            stateKey = key;
            headers.forEach(function (node) {
                node.dataset.streamStatusState = state;
                node.setAttribute('aria-label', label);
            });
            rows.forEach(function (node) {
                node.hidden = state === 'unknown';
                node.querySelector('.stream-status-pill').dataset.streamStatusState = state;
                node.querySelector('[data-stream-status-label]').textContent = detail;
            });
            if (tooltipOwner) showTooltip(tooltipOwner);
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
    var tooltip = document.createElement('div'), tooltipOwner = null, tooltipDelay = null;
    tooltip.id = 'stream-status-tooltip';
    tooltip.className = 'stream-status-tooltip';
    tooltip.dataset.streamStatusTooltip = '';
    tooltip.setAttribute('role', 'tooltip');
    tooltip.hidden = true;
    document.body.appendChild(tooltip);
    function hideTooltip() {
        clearTimeout(tooltipDelay);
        if (tooltipOwner) tooltipOwner.removeAttribute('aria-describedby');
        tooltipOwner = null;
        tooltip.hidden = true;
    }
    function showTooltip(node) {
        clearTimeout(tooltipDelay);
        tooltipOwner = node;
        tooltip.textContent = node.getAttribute('aria-label');
        node.setAttribute('aria-describedby', tooltip.id);
        tooltip.hidden = false;
        var bounds = node.getBoundingClientRect();
        tooltip.style.left = Math.max(8, Math.min(innerWidth - tooltip.offsetWidth - 8, bounds.left + bounds.width / 2 - tooltip.offsetWidth / 2)) + 'px';
        tooltip.style.top = Math.max(8, Math.min(innerHeight - tooltip.offsetHeight - 8, bounds.bottom + 8)) + 'px';
    }
    headers.forEach(function (node) {
        var touch = false;
        node.addEventListener('pointerdown', function (event) { touch = event.pointerType === 'touch' || event.pointerType === 'pen'; });
        node.addEventListener('mouseenter', function () { if (!touch) showTooltip(node); });
        node.addEventListener('mouseleave', function () { if (!touch && document.activeElement !== node) tooltipDelay = setTimeout(hideTooltip, 150); });
        node.addEventListener('focus', function () { showTooltip(node); });
        node.addEventListener('blur', hideTooltip);
        node.addEventListener('click', function (event) { if (touch && event.detail !== 0) { event.preventDefault(); showTooltip(node); } });
    });
    tooltip.addEventListener('mouseenter', function () { clearTimeout(tooltipDelay); });
    tooltip.addEventListener('mouseleave', hideTooltip);
    document.addEventListener('pointerdown', function (event) {
        if (tooltipOwner && !tooltipOwner.contains(event.target) && !tooltip.contains(event.target)) hideTooltip();
    });
    document.addEventListener('keydown', function (event) { if (event.key === 'Escape') hideTooltip(); });
    window.addEventListener('resize', hideTooltip);
    window.addEventListener('scroll', hideTooltip, true);
    var initial = (headers[0] || rows[0]).dataset.streamStatusInitial;
    try { render(JSON.parse(initial)); } catch (ignored) { render(null); }
    document.addEventListener('visibilitychange', function () {
        cancel();
        if (!document.hidden) poll();
    });
    window.addEventListener('pagehide', function () { hideTooltip(); stopped = true; cancel(); clearTimeout(expiry); render(null); });
    window.addEventListener('pageshow', function (event) { if (event.persisted) { stopped = false; poll(); } });
    poll();
}());
