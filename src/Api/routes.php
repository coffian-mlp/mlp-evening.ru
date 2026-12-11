<?php

/**
 * Карта тонкого роутера api.php (MLP-229/245/255): action → роль → хендлер.
 * Роли: public | user | moderator | admin (линейная иерархия, гейтит api.php).
 * Отдельный файл — чтобы карту читали тесты (tests/integration_api_routes.php)
 * без исполнения api.php. Подключается: $apiRoutes = require __DIR__ . '/src/Api/routes.php';
 */

return [
    'edit_upcoming_playlist' => ['role'=>'admin', 'denial_status'=>403, 'handler'=>[\Api\PlaylistController::class,'editUpcoming']],
    'search_playlist_stories' => ['role'=>'admin', 'denial_status'=>403, 'handler'=>[\Api\PlaylistController::class,'searchStories']],
    'save_stream_monitor_settings'=>['role'=>'admin','handler'=>[\Api\EventController::class,'saveMonitoring']],
    'lyra_notifications_status'=>['role'=>'user','handler'=>[\Api\LyraNotificationsController::class,'status']],
    'lyra_notifications_connect'=>['role'=>'user','handler'=>[\Api\LyraNotificationsController::class,'connect']],
    'lyra_notifications_disconnect'=>['role'=>'user','handler'=>[\Api\LyraNotificationsController::class,'disconnect']],
    'save_stream_settings' => ['role'=>'admin','denial_status'=>403,'handler'=>[\Api\SelfHostedStreamController::class,'save']],
    'self_hosted_stream_status' => ['role'=>'admin','denial_status'=>403,'handler'=>[\Api\SelfHostedStreamController::class,'status']],
    'self_hosted_stream_credentials' => ['role'=>'admin','denial_status'=>403,'handler'=>[\Api\SelfHostedStreamController::class,'credentials']],
    'send_stream_reaction' => ['role'=>'user','handler'=>[\Api\StreamReactionController::class,'send']],
    'get_llm_usage' => ['role'=>'admin','handler'=>[\Api\UsageController::class,'summary']],
    'save_llm_usage_rates' => ['role'=>'admin','handler'=>[\Api\UsageController::class,'saveRates']],
    'privacy_choices' => ['role'=>'public','handler'=>[\Api\PrivacyController::class,'choices']],
    'privacy_status' => ['role'=>'public','handler'=>[\Api\PrivacyController::class,'status']],
    'privacy_exit' => ['role'=>'public','handler'=>[\Api\PrivacyController::class,'leave']],
    'privacy_file_review' => ['role'=>'admin','handler'=>[\Api\PrivacyController::class,'fileReview']],
    'privacy_account' => ['role'=>'user','handler'=>[\Api\PrivacyController::class,'account']],
    'ux_measure' => ['role'=>'public','handler'=>[\Api\StatisticsController::class,'record']],
    'catalogue_wish' => ['role' => 'user', 'handler' => [\Api\EpisodeCatalogueController::class, 'wish']],
    'catalogue_cancel_wish' => ['role' => 'user', 'handler' => [\Api\EpisodeCatalogueController::class, 'cancelWish']],
    'get_command_interaction' => ['role' => 'public', 'handler' => [\Api\CommandInteractionController::class, 'get']],
    'act_command_interaction' => ['role' => 'user', 'handler' => [\Api\CommandInteractionController::class, 'act']],
    'correct_playlist_completion' => ['role' => 'admin', 'handler' => [\Api\PlaylistController::class, 'correct']],
    'get_public_events' => ['role' => 'public', 'handler' => [\Api\EventController::class, 'getPublic']],
    'save_event'        => ['role' => 'admin',  'handler' => [\Api\EventController::class, 'save']],
    'delete_event'      => ['role' => 'admin',  'handler' => [\Api\EventController::class, 'delete']],
    // Опросы (MLP-238): create_poll тонко гейтит сам контроллер (конфиг polls_create_role).
    'get_poll'          => ['role' => 'public', 'handler' => [\Api\PollController::class, 'get']],
    'create_poll'       => ['role' => 'user',   'handler' => [\Api\PollController::class, 'create']],
    'vote_poll'         => ['role' => 'user',   'handler' => [\Api\PollController::class, 'vote']],
    'close_poll'        => ['role' => 'user',   'handler' => [\Api\PollController::class, 'close']],
    // Закреплённые сообщения (MLP-242): право модератора проверяет сам контроллер.
    'get_pinned'        => ['role' => 'public', 'handler' => [\Api\PinController::class, 'get']],
    'pin_message'       => ['role' => 'user',   'handler' => [\Api\PinController::class, 'pin']],
    'unpin_message'     => ['role' => 'user',   'handler' => [\Api\PinController::class, 'unpin']],
    // Капча и онлайн-присутствие (MLP-245): публичные, CSRF-гейт выше как раньше.
    // Чат (MLP-265, финал среза AR5-6)
    'get_chat_input'     => ['role' => 'public', 'handler' => [\Api\ChatController::class, 'getInput']],
    'get_messages'       => ['role' => 'public', 'handler' => [\Api\ChatController::class, 'getMessages']],
    'search_messages'    => ['role' => 'user',   'handler' => [\Api\ChatController::class, 'search']],
    'get_message_context'=> ['role' => 'user',   'handler' => [\Api\ChatController::class, 'getContext']],
    'toggle_reaction'    => ['role' => 'user',   'handler' => [\Api\ChatController::class, 'toggleReaction']],
    'send_message'       => ['role' => 'user',   'handler' => [\Api\ChatController::class, 'send']],
    'edit_message'       => ['role' => 'user',   'handler' => [\Api\ChatController::class, 'edit']],
    'delete_message'     => ['role' => 'user',   'handler' => [\Api\ChatController::class, 'delete']],
    'restore_message'    => ['role' => 'user',   'handler' => [\Api\ChatController::class, 'restore']],
    'upload_file'        => ['role' => 'user',   'handler' => [\Api\ChatController::class, 'uploadFile']],
    // Метрики Лиры (MLP-280)
    'get_lyra_metrics'    => ['role' => 'admin', 'handler' => [\Api\BotMetricsController::class, 'get']],
    // События демона стрима (MLP-308): public по маршруту, доступ гейтит общий
    // секрет stream_command_token внутри контроллера (демон не авторизован).
    'stream_event'        => ['role' => 'public', 'handler' => [\Api\StreamEventController::class, 'receive']],
    // Беклог фидбека /todo (MLP-270)
    'get_feedback'        => ['role' => 'admin', 'handler' => [\Api\FeedbackController::class, 'list']],
    'set_feedback_status' => ['role' => 'admin', 'handler' => [\Api\FeedbackController::class, 'setStatus']],
    // Память Лиры (MLP-314): карточка в дашборде
    'get_memory'          => ['role' => 'admin', 'handler' => [\Api\MemoryController::class, 'list']],
    'save_memory'         => ['role' => 'admin', 'handler' => [\Api\MemoryController::class, 'save']],
    'delete_memory'       => ['role' => 'admin', 'handler' => [\Api\MemoryController::class, 'remove']],
    // Auth и профиль (MLP-264, срез AR5-6)
    'login'                => ['role' => 'public', 'handler' => [\Api\AuthController::class, 'login']],
    'register'             => ['role' => 'public', 'handler' => [\Api\AuthController::class, 'register']],
    'forgot_password'      => ['role' => 'public', 'handler' => [\Api\AuthController::class, 'forgotPassword']],
    'reset_password_submit'=> ['role' => 'public', 'handler' => [\Api\AuthController::class, 'resetPasswordSubmit']],
    'social_login'         => ['role' => 'public', 'handler' => [\Api\AuthController::class, 'socialLogin']],
    'logout'               => ['role' => 'user',   'handler' => [\Api\AuthController::class, 'logout']],
    'bind_social'          => ['role' => 'user',   'handler' => [\Api\AuthController::class, 'bindSocial']],
    'update_profile'       => ['role' => 'user',   'handler' => [\Api\ProfileController::class, 'update']],
    'save_user_option'     => ['role' => 'user',   'handler' => [\Api\ProfileController::class, 'saveOption']],
    'get_user_socials'     => ['role' => 'user',   'handler' => [\Api\ProfileController::class, 'getSocials']],
    'unlink_social'        => ['role' => 'user',   'handler' => [\Api\ProfileController::class, 'unlinkSocial']],
    'captcha_start'     => ['role' => 'public', 'handler' => [\Api\CaptchaController::class, 'start']],
    'captcha_check'     => ['role' => 'public', 'handler' => [\Api\CaptchaController::class, 'check']],
    'heartbeat'         => ['role' => 'public', 'handler' => [\Api\OnlineController::class, 'beat']],
    'leave'             => ['role' => 'public', 'handler' => [\Api\OnlineController::class, 'leave']],
    // Настройки и плейлист (MLP-255): админский пласт переезжает из switch.
    'update_settings'    => ['role' => 'admin', 'handler' => [\Api\SettingsController::class, 'update']],
    'announcement_post_action' => ['role' => 'admin', 'handler' => [\Api\AnnouncementController::class, 'action']],
    'get_announcement_log' => ['role' => 'admin', 'handler' => [\Api\AnnouncementController::class, 'journal']],
    'save_whats_new' => ['role' => 'admin', 'denial_status' => 403, 'handler' => [\Api\WhatsNewController::class, 'save']],
    'publish_whats_new' => ['role' => 'admin', 'denial_status' => 403, 'handler' => [\Api\WhatsNewController::class, 'publish']],
    'announce_whats_new' => ['role' => 'admin', 'denial_status' => 403, 'handler' => [\Api\WhatsNewController::class, 'announce']],
    'import_whats_new' => ['role' => 'admin', 'denial_status' => 403, 'handler' => [\Api\WhatsNewController::class, 'import']],
    'update_announcements' => ['role' => 'admin', 'handler' => [\Api\SettingsController::class, 'updateAnnouncements']],
    'regenerate_playlist'=> ['role' => 'admin', 'handler' => [\Api\PlaylistController::class, 'regenerate']],
    'vote'               => ['role' => 'admin', 'handler' => [\Api\PlaylistController::class, 'vote']],
    'mark_watched'       => ['role' => 'admin', 'handler' => [\Api\PlaylistController::class, 'markWatched']],
    'clear_votes'        => ['role' => 'admin', 'handler' => [\Api\PlaylistController::class, 'clearVotes']],
    'reset_times_watched'=> ['role' => 'admin', 'handler' => [\Api\PlaylistController::class, 'resetTimesWatched']],
    'clear_watching_log' => ['role' => 'admin', 'handler' => [\Api\PlaylistController::class, 'clearWatchingLog']],
    // Администрирование пользователей (MLP-255).
    'get_users'          => ['role' => 'admin', 'handler' => [\Api\UserAdminController::class, 'getUsers']],
    'get_user_options'   => ['role' => 'admin', 'handler' => [\Api\UserAdminController::class, 'getUserOptions']],
    'get_audit_logs'     => ['role' => 'admin', 'handler' => [\Api\UserAdminController::class, 'getAuditLogs']],
    'save_user'          => ['role' => 'admin', 'handler' => [\Api\UserAdminController::class, 'save']],
    'delete_user'        => ['role' => 'admin', 'handler' => [\Api\UserAdminController::class, 'delete']],
    // Соц-привязки из карточки пользователя (MLP-258; профильные get_user_socials/unlink_social — про СВОЕГО юзера)
    'get_user_socials_admin' => ['role' => 'admin', 'handler' => [\Api\UserAdminController::class, 'getUserSocials']],
    'unlink_social_admin'    => ['role' => 'admin', 'handler' => [\Api\UserAdminController::class, 'unlinkSocial']],
    // Модерация (MLP-255): иерархия ролей — внутри контроллера.
    'ban_user'           => ['role' => 'moderator', 'handler' => [\Api\ModerationController::class, 'ban']],
    'unban_user'         => ['role' => 'moderator', 'handler' => [\Api\ModerationController::class, 'unban']],
    'mute_user'          => ['role' => 'moderator', 'handler' => [\Api\ModerationController::class, 'mute']],
    'unmute_user'        => ['role' => 'moderator', 'handler' => [\Api\ModerationController::class, 'unmute']],
    'purge_messages'     => ['role' => 'moderator', 'handler' => [\Api\ModerationController::class, 'purge']],
    // Стикеры и паки (MLP-255): чтение публичное (пикер чата, в т.ч. гости).
    'get_packs'          => ['role' => 'public', 'handler' => [\Api\StickerController::class, 'getPacks']],
    'get_stickers'       => ['role' => 'public', 'handler' => [\Api\StickerController::class, 'getStickers']],
    'create_pack'        => ['role' => 'admin',  'handler' => [\Api\StickerController::class, 'createPack']],
    'update_pack'        => ['role' => 'admin',  'handler' => [\Api\StickerController::class, 'updatePack']],
    'delete_pack'        => ['role' => 'admin',  'handler' => [\Api\StickerController::class, 'deletePack']],
    'add_sticker'        => ['role' => 'admin',  'handler' => [\Api\StickerController::class, 'add']],
    'import_zip_stickers'=> ['role' => 'admin',  'handler' => [\Api\StickerController::class, 'importZip']],
    'delete_sticker'     => ['role' => 'admin',  'handler' => [\Api\StickerController::class, 'delete']],
    // Команды бота (MLP-255): переезд с POST-обработчика dashboard/index.php.
    'save_bot_command'   => ['role' => 'admin', 'handler' => [\Api\BotCommandController::class, 'save']],
    'delete_bot_command' => ['role' => 'admin', 'handler' => [\Api\BotCommandController::class, 'delete']],
    // Меню сайта (MLP-259).
    'get_menu_items'     => ['role' => 'admin', 'handler' => [\Api\MenuController::class, 'getItems']],
    'save_menu_item'     => ['role' => 'admin', 'handler' => [\Api\MenuController::class, 'save']],
    'delete_menu_item'   => ['role' => 'admin', 'handler' => [\Api\MenuController::class, 'delete']],
    'move_menu_item'     => ['role' => 'admin', 'handler' => [\Api\MenuController::class, 'move']],
    // Панель БД (MLP-255): переезд с db_action-блока dashboard/index.php.
    // db_export отдаёт CSV (не JSON) — заголовки переопределяет контроллер.
    'db_get_row'         => ['role' => 'admin', 'handler' => [\Api\DbAdminController::class, 'getRow']],
    'db_update_row'      => ['role' => 'admin', 'handler' => [\Api\DbAdminController::class, 'updateRow']],
    'db_export'          => ['role' => 'admin', 'handler' => [\Api\DbAdminController::class, 'export']],
];
