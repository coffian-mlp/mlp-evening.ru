// Публичные адреса вкладок. Ключ совпадает с id панели без префикса tab-.
const routes = {
    events: 'stream/calendar', playlist: 'stream/playlist', announcements: 'announcements/posts',
    episodes: 'episodes/catalogue', history: 'episodes/history', tools: 'episodes/tools',
    bot: 'bot/persona', 'bot-commands': 'bot/commands', stickers: 'chat/stickers',
    behavior: 'bot/behavior', models: 'bot/models', artist: 'bot/artist', memory: 'bot/memory',
    diagnostics: 'bot/diagnostics', control: 'stream/control', backlog: 'chat/backlog',
    users: 'users/list', moderation: 'users/punished', settings: 'site/appearance',
    menu: 'site/menu', 'whats-new': 'site/news', statistics: 'system/stats', database: 'system/database',
};

function dashboard(panel, params = {}) {
    const [section, tab] = routes[panel].split('/');
    const query = new URLSearchParams({section, tab});
    for (const [key, value] of new URLSearchParams(params)) query.append(key, value);
    return '/dashboard/?' + query;
}

module.exports = {dashboard, panels: Object.keys(routes)};
