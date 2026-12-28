(() => {
    'use strict';
    const key = 'mlp.snow';
    const reduced = matchMedia('(prefers-reduced-motion: reduce)');
    const stage = document.querySelector('.video-stage');
    // Chat dialogs are inside the backdrop filter's stacking context.
    const dialogs = document.querySelectorAll('.chat-overlay');
    const buttons = document.querySelectorAll('[data-snow-choice]');
    let preference, mode, canvas, ctx, frame, last, width, height;
    const player = stage?.querySelector('.video-content');
    let flakes = [], sprites = [], spriteTheme, spriteScale;

    function hasVideo() {
        return player && (!player.classList.contains('self-hosted-offline') || player.querySelector('iframe'));
    }

    function prepareSprites() {
        const theme = document.documentElement.dataset.theme;
        const scale = Math.min(devicePixelRatio, 1.5);
        if (spriteTheme === theme && spriteScale === scale) return;
        spriteTheme = theme;
        spriteScale = scale;
        const color = theme === 'celestia' ? '#498cd4' : '#f1faff';
        sprites = [0, 1, 2, 3, 4].map(kind => {
            const image = document.createElement('canvas');
            const size = kind < 2 ? 8 : 18;
            image.width = image.height = Math.ceil(size * scale);
            const brush = image.getContext('2d');
            brush.scale(image.width / size, image.height / size);
            if (kind < 2) {
                const glow = brush.createRadialGradient(4, 4, 0, 4, 4, 4);
                glow.addColorStop(0, color);
                glow.addColorStop(kind ? 0.45 : 0.25, color + 'cc');
                glow.addColorStop(1, color + '00');
                brush.fillStyle = glow;
                brush.fillRect(0, 0, size, size);
            } else {
                brush.translate(9, 9);
                brush.strokeStyle = color;
                brush.lineWidth = 1.25;
                brush.lineCap = 'round';
                for (let arm = 0; arm < 6; arm++) {
                    brush.moveTo(0, 0);
                    brush.lineTo(0, -8);
                    for (const y of kind === 2 ? [4] : kind === 3 ? [3, 5.5] : [5]) {
                        const length = kind === 2 ? 2.6 : 1.7;
                        brush.moveTo(-length, -y - length);
                        brush.lineTo(0, -y);
                        brush.lineTo(length, -y - length);
                    }
                    brush.rotate(Math.PI / 3);
                }
                brush.stroke();
            }
            return image;
        });
    }

    function resize() {
        if (!canvas) return;
        width = canvas.clientWidth;
        height = canvas.clientHeight;
        const scale = Math.min(devicePixelRatio, 1.5);
        canvas.width = Math.floor(width * scale);
        canvas.height = Math.floor(height * scale);
        ctx.setTransform(scale, 0, 0, scale, 0, 0);
        const limit = Math.min(width, height) <= 600 ? 35 : 90;
        const count = Math.min(limit, Math.ceil(width * height / 14000));
        prepareSprites();
        flakes = Array.from({length: count}, (_, i) => {
            const depth = (i + 0.5) / count;
            const layer = depth < 0.65 ? 0 : depth < 0.9 ? 1 : 2;
            return {
                x: Math.random() * width, y: Math.random() * height,
                kind: layer === 2 ? 2 + i % 3 : layer,
                size: [2, 5, 10][layer] + Math.random() * [2, 3, 8][layer],
                speed: [10, 20, 32][layer] + Math.random() * 9,
                alpha: [0.48, 0.65, 0.62][layer],
                phase: Math.random() * Math.PI * 2
            };
        });
    }

    function exclude(element) {
        const rect = element.getBoundingClientRect();
        if (rect.width && rect.height) {
            ctx.clearRect(rect.left - 1, rect.top - 1, rect.width + 2, rect.height + 2);
        }
    }

    function draw(now) {
        frame = requestAnimationFrame(draw);
        if (now - last < 1000 / 30) return;
        const dt = Math.min((now - last) / 1000, 0.1);
        last = now;
        ctx.clearRect(0, 0, width, height);
        for (const flake of flakes) {
            const {size, kind, phase} = flake;
            flake.y += dt * flake.speed;
            flake.x += dt * (4 + 9 * Math.sin(now / 1700 + phase));
            if (flake.y > height + 9) flake.y = -9;
            if (flake.x > width + 9) flake.x = -9;
            if (flake.x < -9) flake.x = width + 9;
            ctx.globalAlpha = flake.alpha;
            if (kind < 2) {
                ctx.drawImage(sprites[kind], flake.x - size / 2, flake.y - size / 2, size, size);
            } else {
                ctx.save();
                ctx.translate(flake.x, flake.y);
                ctx.rotate(phase + now * (kind === 3 ? -0.0002 : 0.00016));
                ctx.drawImage(sprites[kind], -size / 2, -size / 2, size, size);
                ctx.restore();
            }
        }
        if (mode === 'outside' && hasVideo()) exclude(stage);
        if (canvas.parentNode === document.body) dialogs.forEach(exclude);
    }

    function apply() {
        mode = ['all', 'outside', 'off'].includes(preference) ? preference : reduced.matches ? 'off' : 'outside';
        buttons.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.snowChoice === mode)));
        const tv = stage && (document.fullscreenElement === stage || stage.classList.contains('tv-pseudo'));
        cancelAnimationFrame(frame);
        if (mode === 'off' || document.hidden || (tv && mode === 'outside' && hasVideo())) {
            canvas?.remove();
            canvas = ctx = null;
            flakes = [];
            return;
        }
        if (!canvas) {
            canvas = document.createElement('canvas');
            canvas.className = 'site-snow';
            canvas.setAttribute('aria-hidden', 'true');
            ctx = canvas.getContext('2d');
            if (!ctx) {
                canvas = null;
                return;
            }
        }
        (tv ? stage : document.body).append(canvas);
        resize();
        last = 0;
        frame = requestAnimationFrame(draw);
    }

    buttons.forEach(button => button.addEventListener('click', () => {
        preference = button.dataset.snowChoice;
        try { localStorage.setItem(key, preference); } catch { /* Page-only selection. */ }
        apply();
        const picker = button.closest('details');
        if (picker) {
            picker.open = false;
            picker.querySelector('summary').focus();
        } else {
            const toggle = document.getElementById('chat-menu-btn');
            toggle.click();
            toggle.focus();
        }
    }));
    window.addEventListener('storage', event => {
        if (event.key !== key && event.key !== null) return;
        preference = event.newValue;
        apply();
    });
    new MutationObserver(() => {
        if (canvas) prepareSprites();
    }).observe(document.documentElement, {attributes:true, attributeFilter:['data-theme']});
    if (player) {
        let active = Boolean(hasVideo());
        new MutationObserver(() => {
            const next = Boolean(hasVideo());
            if (next === active) return;
            active = next;
            if (mode === 'outside' && stage.classList.contains('tv-active')) apply();
        }).observe(player, {attributes:true, attributeFilter:['class'], childList:true});
    }
    reduced.addEventListener('change', apply);
    document.addEventListener('visibilitychange', apply);
    document.addEventListener('fullscreenchange', apply);
    stage?.addEventListener('mlp:tv-mode', apply);
    window.addEventListener('resize', resize);
    try { preference = localStorage.getItem(key); } catch { /* Use motion preference. */ }
    apply();
})();
