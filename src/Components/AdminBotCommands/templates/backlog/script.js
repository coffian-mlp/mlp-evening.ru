function loadFeedback() {
    const status = document.getElementById('fb-status-filter').value;
    $.post('/api.php', { action: 'get_feedback', status: status, limit: 100, csrf_token: window.csrfToken }, function (res) {
        if (!res.success) return;
        document.getElementById('fb-count').innerText = 'новых: ' + res.data.new_count + ', в выборке: ' + res.data.total;
        const rows = res.data.items.map(function (it) {
            const st = { 'new': '🆕', 'done': '✅', 'dismissed': '🚫' }[it.status] || it.status;
            const btns = it.status === 'new'
                ? '<button class="btn-small" onclick="setFeedbackStatus(' + it.id + ', \'done\')">✅</button> ' +
                  '<button class="btn-small" onclick="setFeedbackStatus(' + it.id + ', \'dismissed\')">🚫</button>'
                : '<button class="btn-small" onclick="setFeedbackStatus(' + it.id + ', \'new\')">↺</button>';
            const div = document.createElement('div');
            div.innerText = it.text; // экранирование пользовательского текста
            return '<tr><td>' + it.id + '</td><td>' + it.created_at + '</td><td>' + $('<i>').text(it.username).html() +
                   '</td><td style="max-width:480px; word-break:break-word;">' + div.innerHTML + '</td><td>' + st + '</td><td>' + btns + '</td></tr>';
        });
        document.getElementById('fb-rows').innerHTML = rows.length ? rows.join('') : '<tr><td colspan="6" style="color:#888;">Пусто. Тишина и покой.</td></tr>';
    }, 'json');
}

function setFeedbackStatus(id, status) {
    $.post('/api.php', { action: 'set_feedback_status', id: id, status: status, csrf_token: window.csrfToken }, function (res) {
        if (res.success) loadFeedback();
        else if (window.showFlashMessage) window.showFlashMessage(res.message, 'error');
    }, 'json');
}

document.addEventListener('DOMContentLoaded', loadFeedback);
