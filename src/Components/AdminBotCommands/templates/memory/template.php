<!-- MLP-314: память Лиры (досье + сундук мемов) -->
<div class="card" style="margin-top: 20px;">
    <h3 class="dashboard-title">🧠 Память Лиры</h3>
    <div style="margin-bottom: 10px; display: flex; align-items: center; gap: 10px;">
        <div style="width: 220px;">
            <select id="mem-kind-filter" class="form-input" onchange="loadMemory()">
                <option value="">Все записи</option>
                <option value="dossier">Досье</option>
                <option value="meme">Мемы</option>
            </select>
        </div>
        <span id="mem-count" style="color: #888;"></span>
    </div>
    <div class="dashboard-table-scroll" role="region" aria-label="Память Лиры" tabindex="0">
        <table class="admin-table" style="width: 100%;">
            <thead><tr><th>№</th><th>Вид</th><th>О ком</th><th>Текст</th><th>Источник</th><th>Когда</th><th></th></tr></thead>
            <tbody id="mem-rows"><tr><td colspan="7" style="color:#888;">Загрузка…</td></tr></tbody>
        </table>
        </div>
</div>
