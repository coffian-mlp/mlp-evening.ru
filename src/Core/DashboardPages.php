<?php
namespace Core;

final class DashboardPages {
    // panel сохраняет идентификатор контейнера для стилей, скриптов и старых закладок.
    public const SECTIONS = [
        'stream' => ['label'=>'Эфир', 'icon'=>'📺', 'tabs'=>[
            'calendar' => ['label'=>'Календарь', 'panel'=>'events', 'components'=>[['AdminEvents']]],
            'playlist' => ['label'=>'Плейлист', 'panel'=>'playlist', 'components'=>[['AdminPlaylist']]],
            'player' => ['label'=>'Плеер и OBS', 'panel'=>'player', 'components'=>[['AdminSettings','player']]],
            'control' => ['label'=>'Контроль', 'panel'=>'control', 'components'=>[['AdminEvents','control'],['AdminSettings','control']]],
        ]],
        'announcements' => ['label'=>'Анонсы', 'icon'=>'📣', 'tabs'=>[
            'posts' => ['label'=>'Посты', 'panel'=>'announcements', 'components'=>[['AdminAnnouncements']]],
            'settings' => ['label'=>'Канал и расписание', 'panel'=>'announcement-settings', 'components'=>[['AdminSettings','announcements']]],
            'prompts' => ['label'=>'Промпты', 'panel'=>'prompts', 'components'=>[['AdminSettings','prompts']]],
            'log' => ['label'=>'Журнал', 'panel'=>'announcement-log', 'components'=>[['AdminAnnouncements','log']]],
        ]],
        'episodes' => ['label'=>'Эпизоды', 'icon'=>'🎬', 'tabs'=>[
            'catalogue' => ['label'=>'Каталог', 'panel'=>'episodes', 'components'=>[['AdminLibrary']]],
            'history' => ['label'=>'История', 'panel'=>'history', 'components'=>[['AdminHistory']]],
            'tools' => ['label'=>'Инструменты', 'panel'=>'tools', 'components'=>[['AdminSettings','episode-tools']]],
        ]],
        'bot' => ['label'=>'Лира', 'icon'=>'🤖', 'tabs'=>[
            'persona' => ['label'=>'Характер', 'panel'=>'bot', 'components'=>[['AdminSettings','persona']]],
            'behavior' => ['label'=>'Поведение', 'panel'=>'behavior', 'components'=>[['AdminSettings','behavior']]],
            'models' => ['label'=>'Модели и ключи', 'panel'=>'models', 'components'=>[['AdminSettings','models']]],
            'artist' => ['label'=>'Художница', 'panel'=>'artist', 'components'=>[['AdminSettings','artist']]],
            'memory' => ['label'=>'Память', 'panel'=>'memory', 'components'=>[['AdminSettings','memory'],['AdminBotCommands','memory']]],
            'commands' => ['label'=>'Команды', 'panel'=>'bot-commands', 'components'=>[['AdminBotCommands']]],
            'diagnostics' => ['label'=>'Диагностика', 'panel'=>'diagnostics', 'components'=>[['AdminUsage'],['AdminBotCommands','diagnostics']]],
        ]],
        'chat' => ['label'=>'Чат', 'icon'=>'💬', 'tabs'=>[
            'settings' => ['label'=>'Настройки', 'panel'=>'chat-settings', 'components'=>[['AdminSettings','chat']]],
            'stickers' => ['label'=>'Стикеры', 'panel'=>'stickers', 'components'=>[['AdminStickers']]],
            'backlog' => ['label'=>'Беклог', 'panel'=>'backlog', 'components'=>[['AdminBotCommands','backlog']]],
        ]],
        'users' => ['label'=>'Люди', 'icon'=>'👥', 'tabs'=>[
            'list' => ['label'=>'Пользователи', 'panel'=>'users', 'components'=>[['AdminUsers']]],
            'punished' => ['label'=>'Нарушители', 'panel'=>'moderation', 'components'=>[['AdminModeration']]],
            'audit' => ['label'=>'Журнал действий', 'panel'=>'audit', 'components'=>[['AdminModeration','audit']]],
        ]],
        'site' => ['label'=>'Сайт', 'icon'=>'⚙️', 'tabs'=>[
            'appearance' => ['label'=>'Оформление', 'panel'=>'settings', 'components'=>[['AdminSettings','appearance']]],
            'menu' => ['label'=>'Меню', 'panel'=>'menu', 'components'=>[['AdminMenu']]],
            'news' => ['label'=>'Что нового', 'panel'=>'whats-new', 'components'=>[['AdminWhatsNew']]],
            'auth' => ['label'=>'Вход и почта', 'panel'=>'auth', 'components'=>[['AdminSettings','auth']]],
            'privacy' => ['label'=>'Приватность', 'panel'=>'privacy', 'components'=>[['AdminSettings','privacy']]],
        ]],
        'system' => ['label'=>'Система', 'icon'=>'💾', 'tabs'=>[
            'stats' => ['label'=>'Статистика', 'panel'=>'statistics', 'components'=>[['AdminStatistics']]],
            'database' => ['label'=>'База данных', 'panel'=>'database', 'components'=>[['DbAdmin']]],
            'debug' => ['label'=>'Отладка', 'panel'=>'debug', 'components'=>[['AdminSettings','debug']]],
        ]],
    ];

    public static function resolve(array $query): array {
        if (!array_key_exists('section', $query)) {
            foreach ([
                'db_action'=>'system/database', 'table'=>'system/database',
                'wn_audience'=>'site/news', 'wn_entry'=>'site/news',
                'snapshot_id'=>'stream/playlist', 'completion_key'=>'stream/playlist',
                'stats_days'=>'system/stats',
            ] as $param=>$route) {
                if (isset($query[$param])) return explode('/', $route);
            }
        }
        $section = $query['section'] ?? null;
        if (!is_string($section) || !isset(self::SECTIONS[$section])) return ['stream','calendar'];
        $tabs = self::SECTIONS[$section]['tabs'];
        $tab = $query['tab'] ?? null;
        return [$section, is_string($tab) && isset($tabs[$tab]) ? $tab : array_key_first($tabs)];
    }

    public static function url(string $section, string $tab, array $params = []): string {
        return '/dashboard/?' . http_build_query(compact('section','tab') + $params);
    }

    public static function legacyUrls(): array {
        $urls = [];
        foreach (self::SECTIONS as $section=>$menu) {
            foreach ($menu['tabs'] as $tab=>$page) {
                $urls['#tab-' . $page['panel']] = self::url($section, $tab);
            }
        }
        $urls['#tab-controls'] = $urls['#tab-settings'];
        $urls['#tab-library'] = $urls['#tab-episodes'];
        return $urls;
    }
}
