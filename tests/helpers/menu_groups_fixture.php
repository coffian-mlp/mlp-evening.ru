<?php
/** Seed the disposable MLP-485 header lab before the MLP-495 browser checks. */
require dirname(__DIR__, 2) . '/autoload.php';

use Domain\MenuManager;
use Infra\Env;

if (PHP_SAPI !== 'cli' || !is_file('/.dockerenv') || !is_file(dirname(__DIR__, 2) . '/.mlp485-owned')
    || Env::get('DB_HOST') !== 'db' || Env::get('DB_NAME') !== 'mlp_phase3') {
    exit(2);
}

$menu = new MenuManager();
function putItem(MenuManager $menu, string $title, ?string $url, bool $header, bool $burger,
                 int $parent = 0, string $visibility = 'all'): int {
    $items = $menu->getAllTree();
    if ($parent) {
        $items = array_column($items, 'children', 'id')[$parent];
    }
    $ids = array_column($items, 'id', 'title');
    if (!$menu->save([
        'id' => $ids[$title] ?? 0, 'title' => $title, 'url' => $url, 'parent_id' => $parent,
        'show_in_header' => $header, 'show_in_burger' => $burger, 'visibility' => $visibility, 'is_active' => 1,
    ])) {
        throw new RuntimeException("Cannot seed $title");
    }
    if ($parent) return 0;
    return (int)array_column($menu->getAllTree(), 'id', 'title')[$title];
}

$first = putItem($menu, 'Группа A', null, true, false);
putItem($menu, 'Ссылка панели', '/schedule.php', false, true, $first);
$second = putItem($menu, 'Группа B', null, false, true);
putItem($menu, 'Ссылка шапки', '/episodes.php', true, false, $second);
putItem($menu, 'Закрытая ссылка', '/dashboard/', false, true, $second, 'admins');
