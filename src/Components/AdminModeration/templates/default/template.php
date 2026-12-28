<div class="card">
    <h3 class="dashboard-title">🚫 Список нарушителей (Ban/Mute)</h3>
     <div class="dashboard-table-scroll" role="region" aria-label="Нарушители" tabindex="0">
     <table class="dashboard-table" id="punished-users-table">
        <thead>
            <tr>
                <th>Пользователь</th>
                <th>Наказание</th>
                <th>Причина</th>
                <th>Истекает</th>
                <th style="text-align: right;">Действия</th>
            </tr>
        </thead>
        <tbody>
            <tr><td colspan="5" style="text-align:center;">Загрузка...</td></tr>
        </tbody>
    </table>
    </div>
</div>

<?php include dirname(__DIR__, 3) . '/AdminUsers/templates/default/user-modal.php'; ?>
