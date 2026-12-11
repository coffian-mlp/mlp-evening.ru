/* Полноэкранный чат: оболочка и геометрия пользовательского окна. */
(function () {
    'use strict';

    const storageKey = 'mlp.tv-chat.window';
    const clamp = (value, min, max) => Math.min(max, Math.max(min, value));

    function loadGeometry() {
        try {
            const saved = JSON.parse(localStorage.getItem(storageKey));
            if (saved && ['x', 'y', 'w', 'h'].every(key => Number.isFinite(saved[key]))) return saved;
        } catch { /* Хранилище может быть недоступно. */ }
        return null;
    }

    function saveGeometry(geometry) {
        try {
            if (geometry) localStorage.setItem(storageKey, JSON.stringify(geometry));
            else localStorage.removeItem(storageKey);
        } catch { /* Управление окном сохраняется до перезагрузки. */ }
    }

    function setupGeometry(stage, drawer, header) {
        let fractions = loadGeometry();
        let rect;
        let gesture;
        const controls = stage.querySelector('.self-hosted-controls');
        const video = stage.querySelector('.video-content');

        function isRotated() {
            return stage.classList.contains('tv-pseudo') && matchMedia('(orientation: portrait)').matches;
        }

        function limits() {
            const w = stage.clientWidth;
            const h = stage.clientHeight;
            const margin = Math.min(16, w / 4, h / 4);
            return {w, h, margin, right: w - margin, bottom: h - margin,
                minW: Math.min(320, w - 2 * margin), minH: Math.min(280, h - 2 * margin)};
        }

        function draw(next) {
            rect = next;
            Object.assign(drawer.style, {
                left: next.x + 'px', top: next.y + 'px', width: next.w + 'px', height: next.h + 'px'
            });
        }

        function layout() {
            if (gesture || !stage.classList.contains('tv-active')) return;
            const {w, h, margin, right, bottom, minW, minH} = limits();
            if (!w || !h) return;
            const inset = clamp(w * 0.02, 16, 38);
            // На широком или высоком экране панель может находиться внутри полос вокруг видео.
            const letterbox = controls && video ? Math.max(0, (h - video.offsetHeight) / 2) : 0;
            const barHeight = letterbox + (controls ? controls.offsetHeight : 50) + 20;
            const compact = matchMedia('(pointer: coarse)').matches && h <= 500 && (w > h || isRotated());
            stage.classList.toggle('tv-compact', compact);
            stage.style.setProperty('--tv-bottom', (compact ? barHeight - 14 : barHeight) + 'px');
            if (compact) {
                const width = Math.min(w, Math.max(260, w * 0.4));
                stage.style.setProperty('--tv-panel-width', width + 'px');
                draw({x: stage.classList.contains('tv-side-right') ? w - width : 0, y: 0, w: width, h});
                return;
            }
            const width = clamp(fractions ? fractions.w * w : clamp(w * 0.28, 320, 560), minW, right - margin);
            const height = clamp(fractions ? fractions.h * h : h - inset - barHeight, minH, bottom - margin);
            draw({
                x: clamp(fractions ? fractions.x * w : w - inset - width, margin, right - width),
                y: clamp(fractions ? fractions.y * h : inset, margin, bottom - height),
                w: width, h: height
            });
        }

        function begin(event) {
            if (gesture || !event.isPrimary || event.button !== 0 || event.target.closest('button')) return;
            layout();
            if (!rect) return;
            const handle = event.currentTarget;
            gesture = {id: event.pointerId, edge: handle.dataset.edge, start: rect, x: event.clientX, y: event.clientY};
            handle.setPointerCapture(event.pointerId);
            stage.classList.add('tv-dragging');
        }

        function move(event) {
            if (!gesture || gesture.id !== event.pointerId) return;
            const {edge, start} = gesture;
            const rotated = isRotated();
            const dx = rotated ? event.clientY - gesture.y : event.clientX - gesture.x;
            const dy = rotated ? gesture.x - event.clientX : event.clientY - gesture.y;
            if (stage.classList.contains('tv-compact')) {
                draw({...start, x: clamp(start.x + dx, 0, stage.clientWidth - start.w)});
                return;
            }
            const {margin, right, bottom, minW, minH} = limits();
            if (!edge) {
                draw({...start, x: clamp(start.x + dx, margin, right - start.w),
                    y: clamp(start.y + dy, margin, bottom - start.h)});
                return;
            }
            const farX = start.x + start.w;
            const farY = start.y + start.h;
            const x = edge.includes('w') ? clamp(start.x + dx, margin, farX - minW) : start.x;
            const y = edge.includes('n') ? clamp(start.y + dy, margin, farY - minH) : start.y;
            const endX = edge.includes('e') ? clamp(farX + dx, x + minW, right) : farX;
            const endY = edge.includes('s') ? clamp(farY + dy, y + minH, bottom) : farY;
            draw({x, y, w: endX - x, h: endY - y});
        }

        function finish(event) {
            if (!gesture || gesture.id !== event.pointerId) return;
            if (event.type === 'pointerup') {
                move(event);
                if (Object.keys(rect).some(key => rect[key] !== gesture.start[key])) {
                    const {w, h} = limits();
                    if (stage.classList.contains('tv-compact')) {
                        const side = rect.x + rect.w / 2 > w / 2 ? 'right' : 'left';
                        drawer.querySelector('input[name=side][value=' + side + ']').click();
                    } else {
                        fractions = {x: rect.x / w, y: rect.y / h, w: rect.w / w, h: rect.h / h};
                        saveGeometry(fractions);
                    }
                }
            }
            gesture = null;
            stage.classList.remove('tv-dragging');
            layout();
        }

        function bind(handle) {
            handle.addEventListener('pointerdown', begin);
            handle.addEventListener('pointermove', move);
            for (const type of ['pointerup', 'pointercancel', 'lostpointercapture']) handle.addEventListener(type, finish);
        }

        bind(header);
        for (const edge of ['n', 's', 'w', 'e', 'nw', 'ne', 'sw', 'se']) {
            const handle = document.createElement('div');
            handle.className = 'tv-edge';
            handle.dataset.edge = edge;
            handle.setAttribute('aria-hidden', 'true');
            drawer.append(handle);
            bind(handle);
        }
        header.addEventListener('dblclick', event => {
            if (event.target.closest('button') || stage.classList.contains('tv-compact')) return;
            fractions = null;
            saveGeometry(null);
            layout();
        });
        const observer = new ResizeObserver(layout);
        observer.observe(stage);
        if (controls) observer.observe(controls);
        return layout;
    }

    function create(stage) {
        const drawer = document.createElement('aside');
        drawer.id = 'tv-chat-drawer';
        drawer.className = 'tv-drawer';
        drawer.hidden = true;
        drawer.setAttribute('aria-labelledby', 'tv-chat-title');
        drawer.innerHTML = `
            <header class="tv-header" title="Перетащите окно. Двойной щелчок вернёт его на место">
                <h2 id="tv-chat-title">Чат эфира</h2>
                <button type="button" class="tv-settings-toggle" aria-label="Настройки чата" title="Настройки чата"
                        aria-controls="tv-chat-settings" aria-expanded="false">⚙</button>
                <button type="button" class="tv-close" aria-label="Закрыть чат" title="Закрыть чат">×</button>
            </header>
            <section class="tv-settings" id="tv-chat-settings" aria-label="Настройки чата" hidden>
                <h3>Настройки чата</h3>
                <label><input type="checkbox" name="largeText"> Крупный текст</label>
                <label><input type="checkbox" name="ticker" checked> Бегущие сообщения</label>
                <fieldset><legend>Угол экрана</legend>
                    <label><input type="radio" name="side" value="left" checked> Слева</label>
                    <label><input type="radio" name="side" value="right"> Справа</label>
                </fieldset>
                <label><input type="checkbox" name="quick" checked> Ввод при свёрнутом чате</label>
            </section>
            <div class="tv-host"></div>`;
        const corner = document.createElement('div');
        corner.className = 'tv-corner';
        corner.hidden = true;
        corner.innerHTML = '<div class="tv-ticker" role="log" aria-label="Новые сообщения"></div><div class="tv-quick" hidden></div>';
        stage.append(drawer, corner);

        const settings = drawer.querySelector('.tv-settings');
        const toggle = drawer.querySelector('.tv-settings-toggle');
        function setSettings(open) {
            settings.hidden = !open;
            toggle.setAttribute('aria-expanded', String(open));
        }
        toggle.addEventListener('click', () => setSettings(settings.hidden));
        stage.addEventListener('pointerdown', event => {
            if (!settings.hidden && !settings.contains(event.target) && !toggle.contains(event.target)) setSettings(false);
        });
        const layout = setupGeometry(stage, drawer, drawer.querySelector('.tv-header'));
        layout();
        return {
            drawer, host: drawer.querySelector('.tv-host'), corner, ticker: corner.querySelector('.tv-ticker'),
            quick: corner.querySelector('.tv-quick'), close: drawer.querySelector('.tv-close'), settings, layout,
            closeSettings: () => setSettings(false)
        };
    }

    window.MlpTvWindow = {create};
})();
