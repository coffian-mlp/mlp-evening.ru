<?php
/**
 * @var array $arResult
 */
?>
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

<div class="card">
    <h3 class="dashboard-title">📜 Журнал действий (Audit Logs)</h3>
    <div class="dashboard-table-scroll" role="region" aria-label="Журнал действий" tabindex="0">
    <table class="dashboard-table" id="audit-logs-table">
        <thead>
            <tr>
                <th>ID</th>
                <th>Модератор</th>
                <th>Действие</th>
                <th>Цель (ID)</th>
                <th>Детали</th>
                <th>Время</th>
            </tr>
        </thead>
        <tbody>
            <tr><td colspan="6" style="text-align:center;">Загрузка...</td></tr>
        </tbody>
    </table>
    </div>
</div>

<?php include dirname(__DIR__, 3) . '/AdminUsers/templates/default/user-modal.php'; ?>
