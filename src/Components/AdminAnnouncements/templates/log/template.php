<section class="card">
    <div id="announcement-journal">
        <h3 class="dashboard-title">Журнал доставки и ошибок</h3>
        <p>Последние 100 записей из текущего и предыдущего файла журнала. История сохраняется после успешной отправки; назначенный тогда повтор не означает, что пост всё ещё ждёт отправки. Текущий статус смотри в карточке поста.</p>
        <div class="announcement-journal-controls">
            <label><input type="checkbox" id="announcement-errors-only" checked> Только ошибки</label>
            <button type="button" class="btn btn-secondary" id="announcement-journal-refresh">Обновить журнал</button>
        </div>
        <p id="announcement-journal-status" role="status" aria-live="polite">Загрузка журнала…</p>
        <ol id="announcement-journal-entries" aria-label="Записи журнала анонсов"></ol>
    </div>
</section>
