<?php
use Core\DashboardPages as Pages;

require __DIR__ . '/integration_helpers.php';

check(array_keys(Pages::SECTIONS) === ['stream','announcements','episodes','bot','chat','users','site','system'], 'Разделы и порядок');
foreach ([
    'stream'=>'calendar playlist player control',
    'announcements'=>'posts settings prompts log',
    'chat'=>'settings stickers backlog',
    'users'=>'list punished audit',
    'site'=>'appearance menu news auth privacy',
    'system'=>'stats database debug',
] as $section=>$tabs) {
    check(array_keys(Pages::SECTIONS[$section]['tabs']) === explode(' ', $tabs), "Порядок вкладок $section");
}
$components = [];
foreach (Pages::SECTIONS as $section => $menu) {
    foreach ($menu['tabs'] as $tab => $page) {
        parse_str(parse_url(Pages::url($section, $tab, ['page'=>3, 'tab'=>'invalid']), PHP_URL_QUERY), $query);
        check(Pages::resolve($query) === [$section, $tab] && $query['page'] === '3', "$section/$tab");
        foreach ($page['components'] as $args) {
            $components[] = implode('/', $args);
        }
    }
}
$expected = [
    'AdminSettings/player','AdminSettings/chat','AdminSettings/auth','AdminSettings/privacy',
    'AdminSettings/debug','AdminSettings/appearance','AdminSettings/announcements','AdminSettings/prompts',
    'AdminEvents/control','AdminModeration/audit','AdminAnnouncements/log',
    'AdminSettings/persona','AdminSettings/models','AdminSettings/behavior',
    'AdminSettings/control','AdminSettings/artist','AdminSettings/memory','AdminUsage',
    'AdminBotCommands/diagnostics','AdminBotCommands/backlog','AdminBotCommands/memory','AdminSettings/episode-tools','AdminBotCommands',
    'AdminAnnouncements','AdminWhatsNew','AdminPlaylist','AdminLibrary','AdminHistory','AdminUsers',
    'AdminModeration','AdminEvents','AdminStickers','AdminMenu','DbAdmin','AdminStatistics',
];
sort($components);
sort($expected);
check($components === $expected, 'Все исходные компоненты и шаблоны ровно один раз');
foreach ([
    [[], 'stream/calendar'],
    [['section'=>'bad','tab'=>'playlist'], 'stream/calendar'],
    [['section'=>[], 'tab'=>[]], 'stream/calendar'],
    [['section'=>'users','tab'=>[]], 'users/list'],
    [['section'=>'site','tab'=>'missing'], 'site/appearance'],
    [['section'=>'bot','table'=>'users'], 'bot/persona'],
    [['table'=>'users'], 'system/database'], [['db_action'=>'view'], 'system/database'],
    [['wn_entry'=>3], 'site/news'], [['wn_audience'=>'admin'], 'site/news'],
    [['snapshot_id'=>1], 'stream/playlist'], [['completion_key'=>'key'], 'stream/playlist'],
    [['stats_days'=>30], 'system/stats'],
] as [$query, $target]) {
    check(implode('/', Pages::resolve($query)) === $target, json_encode($query));
}
$legacy = Pages::legacyUrls();
foreach (['settings','bot','announcements','whats-new','episodes','users','events','stickers','menu',
          'database','statistics','playlist','library','history','moderation','controls','bot-commands'] as $hash) {
    check(isset($legacy['#tab-' . $hash]), "Закладка #tab-$hash");
}
it_done();
