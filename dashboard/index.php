<?php
use Core\DashboardPages as Pages;
use Domain\Auth;

require_once __DIR__ . '/../init.php';

// 🔒 ЗАЩИТА: Только для авторизованных
Auth::requireAdmin();

// DB-операции (get_row/update_row/export) — через api.php (MLP-255: Api\DbAdminController).

$app->setTitle('Dashboard - MLP Evening');
$app->addCss('/assets/css/dashboard.css');
$app->addJs('/assets/js/dashboard.js');

$bodyClass = 'dashboard-layout';
$showChatBro = false; 
$showPageHeader = true; // Включаем общий хедер

[$section, $tab] = Pages::resolve($_GET);
$tabs = Pages::SECTIONS[$section]['tabs'];
$current = $tabs[$tab];
require_once __DIR__ . '/../src/templates/header.php';
?>

<div class="container">
    <nav class="nav-grid" aria-label="Разделы">
        <?php foreach (Pages::SECTIONS as $key=>$menu): ?>
            <a class="nav-tile<?= $key === $section ? ' active' : '' ?>"
               href="<?= htmlspecialchars(Pages::url($key, array_key_first($menu['tabs']))) ?>"
               <?= $key === $section ? 'aria-current="true"' : '' ?>>
                <span class="icon" aria-hidden="true"><?= $menu['icon'] ?></span>
                <span class="label"><?= htmlspecialchars($menu['label']) ?></span>
            </a>
        <?php endforeach ?>
    </nav>
    <nav class="nav-grid dashboard-tabs" aria-label="Вкладки">
        <?php foreach ($tabs as $key=>$page): ?>
            <a class="nav-tile<?= $key === $tab ? ' active' : '' ?>"
               href="<?= htmlspecialchars(Pages::url($section, $key)) ?>"
               <?= $key === $tab ? 'aria-current="page"' : '' ?>>
                <span class="label"><?= htmlspecialchars($page['label']) ?></span>
            </a>
        <?php endforeach ?>
    </nav>
    <div id="tab-<?= $current['panel'] ?>" class="tab-content active" data-url="<?= htmlspecialchars(Pages::url($section, $tab)) ?>">
        <?php foreach ($current['components'] as $args) $app->includeComponent(...$args); ?>
    </div>
</div>
<script>
(() => {
    const legacy = <?= json_encode(Pages::legacyUrls(), JSON_HEX_TAG) ?>;
    function redirect() {
        let target = legacy[location.hash];
        if (!target) return;
        const params = new URLSearchParams(location.search);
        // Старые ссылки на снимки использовали общий хеш раздела эпизодов.
        if (location.hash === '#tab-episodes' && (params.has('snapshot_id') || params.has('completion_key'))) {
            target = legacy['#tab-playlist'];
        }
        params.delete('section');
        params.delete('tab');
        location.replace(target + (params.size ? '&' + params : ''));
    }
    window.addEventListener('hashchange', redirect);
    redirect();
})();
</script>
<?php require_once __DIR__ . '/../src/templates/footer.php'; ?>
