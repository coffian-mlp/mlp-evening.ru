// Получатель приходит отдельно от текста. Источник состояния — последние 20 строк ленты.
window.ChatSnowball = function (list) {
    'use strict';
    // При переходе к цитате DOM заменяется архивным окном. Храним только ID и адресатов хвоста.
    const recent = new Map();
    let levels = new Map();
    const flying = new Map();
    let recovering = false;

    function overlay(parent, name) {
        const span = document.createElement('span');
        span.className = name;
        span.setAttribute('aria-hidden', 'true');
        parent.append(span);
        return span;
    }

    function cover(row, level) {
        if (!level) {
            if (!row.dataset.snowLevel) return;
            row.dataset.snowLevel = '0';
            setTimeout(() => {
                if (row.dataset.snowLevel !== '0') return;
                delete row.dataset.snowLevel;
                row.querySelectorAll('.snow-cap').forEach(cap => cap.remove());
            }, 360);
            return;
        }
        if (!row.dataset.snowLevel) {
            row.querySelectorAll('.chat-avatar-wrapper, .chat-header .username').forEach(host => overlay(host, 'snow-cap'));
        }
        row.dataset.snowLevel = level;
    }

    function update(records = []) {
        const next = new Map();
        const ids = [...recent.keys()].sort((a, b) => b - a);
        ids.forEach((id, age) => {
            const target = recent.get(id);
            if (target && !next.has(target) && !flying.has(String(id))) next.set(target, 4 - Math.floor(age / 5));
        });
        // Обход старых строк нужен только при смене степени конкретного адресата.
        for (const user of new Set([...levels.keys(), ...next.keys()])) {
            if (levels.get(user) === next.get(user)) continue;
            list.querySelectorAll(`.chat-message[data-user-id="${user}"]`).forEach(row => cover(row, next.get(user)));
        }
        for (const record of records) {
            for (const row of record.addedNodes) {
                const user = row.dataset?.userId;
                if (next.has(user) && !row.dataset.snowLevel) cover(row, next.get(user));
            }
        }
        levels = next;
    }

    new MutationObserver(update).observe(list, {childList: true});
    list.addEventListener('mlp:chat-delete', ({detail}) => {
        for (const id of detail.ids) {
            if (recent.has(Number(id))) recent.set(Number(id), null);
        }
        queueMicrotask(update);
    });

    function motion() {
        if (document.hidden || document.querySelector('.video-stage.tv-active') ||
            matchMedia('(prefers-reduced-motion: reduce)').matches) return false;
        try { return localStorage.getItem('mlp.snow') !== 'off'; } catch { return true; }
    }

    function hit(target, x, y) {
        if (target.matches('.chat-avatar')) {
            target.animate(['0', '-3px', '3px', '-1px', '0'].map(dx => ({transform: `translateX(${dx})`})), 210);
        }
        for (let i = 0; i < 10; i++) {
            const a = i * Math.PI / 5;
            const d = 20 + i % 3 * 8;
            const drop = overlay(document.body, 'snowball-splash');
            drop.animate([
                {transform: `translate(${x}px,${y}px)`},
                {transform: `translate(${x + d * Math.cos(a)}px,${y + d * Math.sin(a)}px) scale(.4)`, opacity: 0}
            ], {duration: 360, easing: 'ease-out'}).onfinish = () => drop.remove();
        }
    }

    function launch(row, data) {
        const {snowTarget, id} = row.dataset;
        if (!snowTarget || recovering || data.backlog || flying.size >= 3 || !motion()) return;
        const area = list.getBoundingClientRect();
        function visible(node) {
            const r = node.getBoundingClientRect();
            return r.width && r.height && r.bottom > Math.max(0, area.top) && r.top < Math.min(innerHeight, area.bottom)
                && r.right > Math.max(0, area.left) && r.left < Math.min(innerWidth, area.right);
        }
        const source = row.querySelector('.chat-avatar');
        if (!visible(source)) return;
        let target;
        for (let prev = row.previousElementSibling; prev; prev = prev.previousElementSibling) {
            if (prev.getBoundingClientRect().bottom <= Math.max(0, area.top)) break;
            if (prev.dataset.userId !== snowTarget) continue;
            const avatar = prev.querySelector('.chat-avatar');
            if (avatar && visible(avatar)) {
                target = avatar;
                break;
            }
        }
        target ??= row.querySelector(`.chat-text .md-mention[data-mention-user-id="${snowTarget}"]`);
        if (!target || !visible(target)) return;

        const from = source.getBoundingClientRect();
        const to = target.getBoundingClientRect();
        const x = from.left + from.width / 2, y = from.top + from.height / 2;
        const dx = to.left + to.width / 2 - x, dy = to.top + to.height / 2 - y;
        // Шар перемещается вместе с лентой без обработчиков прокрутки.
        const origin = source.parentElement.getBoundingClientRect();
        const ball = overlay(source.parentElement, 'snowball-flight');
        ball.dataset.hit = target.matches('.chat-avatar') ? 'avatar' : 'mention';
        const frames = Array.from({length: 31}, (_, i) => {
            const t = i / 30, arc = 4 * t * (1 - t);
            const bend = ball.dataset.hit === 'avatar' ? 65 : 0;
            return {transform: `translate(${x - origin.left + dx * t + bend * arc}px,${y - origin.top + dy * t - 50 * arc}px) scale(${.7 + arc * .55})`};
        });
        const flight = ball.animate(frames, 900);
        flying.set(id, flight);
        flight.onfinish = flight.oncancel = event => {
            ball.remove();
            flying.delete(id);
            update();
            if (event.type === 'finish' && row.isConnected && !row.classList.contains('deleted') && visible(target) && motion()) {
                const r = target.getBoundingClientRect();
                hit(target, r.left + r.width / 2, r.top + r.height / 2);
            }
        };
    }

    function cancelFlights() {
        flying.forEach(flight => flight.cancel());
    }
    list.addEventListener('mlp:chat-reset', () => {
        recent.clear();
        cancelFlights();
    });
    document.addEventListener('mlp:tv-mode', cancelFlights);
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) cancelFlights();
    });
    return {
        mark(row, data) {
            const id = data.snowball?.target;
            if (!data.deleted && Number.isSafeInteger(id) && id > 0) row.dataset.snowTarget = id;
            const key = Number(data.id);
            if (!Number.isSafeInteger(key)) return;
            recent.set(key, row.dataset.snowTarget);
            if (recent.size > 20) recent.delete(Math.min(...recent.keys()));
        },
        launch,
        watchRecovery(sub) {
            // Centrifuge 5 выдаёт накопленные публикации синхронно после subscribed.
            sub.on('subscribed', ctx => {
                recovering = ctx.recovered;
                queueMicrotask(() => { recovering = false; });
            });
        }
    };
};
