(() => {
    const panel = document.querySelector('#tab-whats-new');
    if (!panel) return;

    const editor = panel.querySelector('#whats-new-editor');
    const feedback = panel.querySelector('#whats-new-feedback');
    const publishButton = panel.querySelector('[form="whats-new-publication"]');
    let saving = false;
    let hasChanges = false;
    let pendingButtons = [];

    function enableActions() {
        saving = false;
        pendingButtons.forEach(button => { button.disabled = false; });
        pendingButtons = [];
        if (publishButton) publishButton.disabled = hasChanges;
    }

    window.addEventListener('pageshow', event => {
        if (event.persisted && saving) {
            enableActions();
            feedback.textContent = '';
        }
    });

    if (editor) {
        const body = editor.elements.body;
        body.addEventListener('input', () => {
            const terms = Array.from(body.value.matchAll(/«([^«»\r\n]+)»/gu), match => match[1].trim()).filter(Boolean);
            panel.querySelector('#whats-new-terms').textContent = Array.from(new Set(terms)).join(', ') || 'нет';
        });
        if (publishButton) {
            const savedValues = new URLSearchParams(new FormData(editor)).toString();
            editor.addEventListener('input', () => {
                hasChanges = new URLSearchParams(new FormData(editor)).toString() !== savedValues;
                publishButton.disabled = hasChanges || saving;
                panel.querySelector('#whats-new-unsaved').hidden = !hasChanges;
            });
        }
    }

    panel.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.matches('.whats-new-form')) return;
        event.preventDefault();
        if (saving || (form.id === 'whats-new-publication' && hasChanges)) return;

        const data = new FormData(form);
        pendingButtons = Array.from(panel.querySelectorAll('button[type="submit"]:not(:disabled)'));
        pendingButtons.forEach(button => { button.disabled = true; });
        saving = true;
        feedback.textContent = 'Сохранение…';
        try {
            const response = await fetch(form.getAttribute('action'), { method: 'POST', body: data });
            const result = await response.json();
            if (!result.success) {
                feedback.textContent = result.message;
                enableActions();
                return;
            }
            if (data.get('action') === 'save_whats_new') {
                const url = new URL('/dashboard/', location.origin);
                url.searchParams.set('wn_audience', data.get('audience'));
                url.searchParams.set('wn_entry', result.data.id);
                url.hash = 'tab-whats-new';
                // Navigating to the same URL with a hash would only scroll to the tab.
                if (url.href !== location.href) {
                    location.assign(url.href);
                    return;
                }
            }
            location.reload();
        } catch {
            feedback.textContent = 'Не удалось получить ответ. Обнови страницу и проверь справочник.';
            enableActions();
        }
    });
})();
