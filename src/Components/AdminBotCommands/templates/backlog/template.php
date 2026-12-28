<!-- MLP-270: беклог фидбека из чата (команда /todo) -->
<div class="card" style="margin-top: 20px;">
    <h3 class="dashboard-title">📝 Беклог от пользователей (/todo)</h3>
    <!-- MLP-291: селект БЕЗ inline display — иначе он перебивает display:none
         из .custom-select-wrapper и рядом с кастомным виджетом виден второй,
         нативный селект. Компактность — шириной обёртки. -->
    <div style="margin-bottom: 10px; display: flex; align-items: center; gap: 10px;">
        <div style="width: 220px;">
            <select id="fb-status-filter" class="form-input" onchange="loadFeedback()">
                <option value="new">Новые</option>
                <option value="">Все</option>
                <option value="done">Сделано</option>
                <option value="dismissed">Отклонено</option>
            </select>
        </div>
        <span id="fb-count" style="color: #888;"></span>
    </div>
    <div class="dashboard-table-scroll" role="region" aria-label="Беклог пользователей" tabindex="0">
        <table class="admin-table" style="width: 100%;">
            <thead><tr><th>№</th><th>Когда</th><th>Кто</th><th>Текст</th><th>Статус</th><th></th></tr></thead>
            <tbody id="fb-rows"><tr><td colspan="6" style="color:#888;">Загрузка…</td></tr></tbody>
        </table>
        </div>
</div>
