<?php

namespace Api;

use Infra\ConfigManager;

/**
 * Обработчики API-действий для глобальных настроек (MLP-255) — перенос из
 * legacy-switch api.php в тонкий роутер. Ответы — Api\Response (MLP-262);
 * роль (admin) проверяет роутер ДО вызова.
 *
 * MLP-285 (AR7-6): вместо ~50 одинаковых if-блоков — декларативная карта
 * KEYS «ключ → правило». Контракт сохранён: частичное обновление (ключ
 * пишется только при наличии в POST), невалидный enum молча пропускается,
 * невалидный URL — ошибка запроса (как в исходной ветке).
 *
 * Типы правил:
 *   'int'    — (int)-каст (флаги 0/1 и числа со знаком)
 *   'uint'   — max(0, (int)) (интервалы/лимиты)
 *   'string' — trim() (ключи, модели, промпты)
 *   'url'    — trim() + FILTER_VALIDATE_URL, при провале — fail-ответ
 *   ['enum', [...]] — значение строго из списка, иначе пропуск
 */
class SettingsController {

    private const KEYS = [
        'privacy_operator' => 'string',
        'privacy_contact_email' => 'string',
        // --- Система ---
        'debug_mode'         => 'int',
        'stream_url'         => 'url',
        'chat_mode'          => ['enum', ['local', 'none']],
        'chat_rate_limit'    => 'uint',
        'polls_create_role'  => ['enum', ['admin', 'moderator', 'all']], // MLP-238
        // --- Telegram (hidden input в форме — ключ приходит только со своей формой) ---
        'telegram_auth_enabled' => 'int',
        'telegram_bot_token'    => 'string',
        'telegram_bot_username' => 'string',
        // --- ИИ: общее ---
        'ai_bot_user_id'     => 'int',
        'ai_enabled'         => 'int',
        'ai_system_prompt'   => 'string',
        'ai_additional_instructions' => 'string',
        'ai_aliases'         => 'string',
        'ai_proxy_url'       => 'string',
        'ai_primary_provider' => 'string',
        // --- ИИ: провайдеры ---
        'ai_openai_key'      => 'string',
        'ai_openai_base_url' => 'string',
        'ai_openai_model'    => 'string',
        'ai_openrouter_key'  => 'string',
        'ai_openrouter_model' => 'string',
        'ai_routerai_key'    => 'string',
        'ai_routerai_model'  => 'string',
        'ai_fast_model'      => 'string', // MLP-332: быстрая модель того же провайдера для спонтанных реплик (пусто = основная)
        'ai_yandex_key'      => 'string',
        'ai_yandex_folder_id' => 'string',
        'ai_gigachat_key'    => 'string',
        // --- Очередь и поведение бота (BOT-QUEUE, MLP-254/260) ---
        'ai_use_queue'       => 'int',
        'ai_worker_mode'     => ['enum', ['auto', 'cron', 'daemon', 'inline']],
        'ai_debounce_window' => 'uint',
        'ai_delay_min'       => 'uint',
        'ai_delay_max'       => 'uint',
        'ai_spam_threshold'  => 'uint',
        'ai_reply_min_gap'   => 'uint',
        'ai_worker_poll'     => 'uint',
        'ai_proactive_interval' => 'uint',
        'ai_greeting_cooldown'  => 'uint',
        'ai_context_messages'   => 'uint',
        'ai_send_images'     => 'int',
        'ai_public_base_url' => 'string',
        'ai_reactions'       => 'int',
        'ai_live_confirm'    => 'int', // MLP-317: живые подтверждения команд (todo/запомни/забудь), fallback — фикс-фразы
        // --- ИИ: vision-помощник (MLP-268) и художница (MLP-274/275/276) ---
        'ai_main_is_vision'  => 'int',
        'ai_fast_is_vision'  => 'int',
        'ai_vision_provider' => ['enum', ['routerai', 'openrouter', 'openai']],
        'ai_vision_model'    => 'string',
        'ai_vision_prompt'   => 'string',
        'ai_image_provider'  => ['enum', ['routerai', 'openai']], // MLP-296
        'ai_image_model'     => 'string',
        'ai_image_daily_limit' => 'uint',
        'ai_image_chat_context' => 'uint', // MLP-295: окно режиссёра /нарисуйчат
        'ai_image_style_prompt' => 'string',
        'ai_image_techniques'   => 'string', // MLP-309: список техник через «|»
        'ai_image_auto_interval' => 'uint',  // MLP-316: авто-/нарисуйчат, сек (0 = выкл; кламп ≥900 у воркера)
        'ai_image_llm_caption'  => 'int',
        // --- ИИ: команды стрима (MLP-307) ---
        'stream_command_enabled'  => 'int',
        'stream_command_owner_id' => 'uint',
        'stream_command_cooldown' => 'uint',
        'ai_debug_log'          => 'int', // debug-журнал обращений к нейронкам (llm_debug_log, TTL 7 дней)
        // --- ИИ: память Лиры (MLP-314) ---
        'ai_memory_recall_enabled' => 'int',
        'ai_memory_recall_expand' => 'int',
        'ai_memory_enabled'     => 'int',  // выключатель подсистемы (0 = поведение до фичи, AC-8)
        'ai_memory_auto'        => 'int',  // фаза 2: автопись (включает владелец после ревизии)
        'ai_memory_interval'    => 'uint', // период автописи, сек (кламп ≥300 у потребителя)
        'ai_memory_view_role'   => ['enum', ['all', 'moderator', 'admin']],
        'ai_memory_teach_role'  => ['enum', ['moderator', 'admin']],
        'ai_memory_block_limit' => 'uint', // общий кап блока в промпте, симв. (0 = блока нет)
        'ai_memory_user_limit'  => 'uint', // бюджет досье пользователя, симв.
        'ai_memory_meme_limit'  => 'uint', // бюджет мемов в блоке, симв.
        'ai_oc_auto'            => 'int',  // MLP-335: Лира сама придумывает пони-облики участникам для рисунков
        // --- SMTP ---
        'smtp_enabled'       => 'int',
        'smtp_host'          => 'string',
        'smtp_port'          => 'int',
        'smtp_user'          => 'string',
        'smtp_pass'          => 'string',
        'smtp_from_name'     => 'string',
        // --- ИИ: кто в чате (MLP-323) ---
        'ai_online_in_context' => 'int', // строка присутствия + досье молчунов в контексте бота
        'ai_command_dedup_window' => 'uint', // MLP-326: окно дедупа одинаковых команд, сек (0 = выкл)
        'ai_greeting_absence_hours' => 'uint', // MLP-319: приветствие по появлению в онлайне после N часов (0 = выкл)
        'ai_max_tokens' => 'uint', // MLP-348: потолок токенов ответа RouterAI/OpenRouter/OpenAI (0 = 5000, кламп 1000..32000)
        'ai_chat_rules' => 'string', // MLP-349: правила чата — в промпт персоны и в /правила ({rules})
        'ai_owner_user_id' => 'uint', // MLP-349: владелец сайта для строки ролей (0 = не задан)
        'theme_luna_background' => 'image',
        'theme_luna_logo' => 'image',
        'theme_celestia_background' => 'image',
        'theme_celestia_logo' => 'image',
        'ai_routerai_reasoning_effort' => ['enum', \LLM\RouterAIProvider::REASONING_EFFORTS],
    ];

    /** Сохранить глобальные настройки (admin). Бывший action update_settings. */
    public static function update(): void {
        $config = ConfigManager::getInstance();
        foreach (['privacy_operator','privacy_contact_email'] as $key) if (isset($_POST[$key])) {
            if (!is_string($_POST[$key]) || mb_strlen(trim($_POST[$key])) > 200) Response::fail('Проверь сведения об операторе данных.');
        }
        if (isset($_POST['privacy_operator']) && trim($_POST['privacy_operator']) === '') Response::fail('Укажи оператора персональных данных.');
        if (!empty($_POST['privacy_contact_email']) && !filter_var(trim($_POST['privacy_contact_email']), FILTER_VALIDATE_EMAIL)) Response::fail('Укажи корректный контактный email.');

        // Validate all appearance fields before saving any of them.
        $images = [];
        try {
            foreach (\Domain\SiteAppearance::DEFAULTS as $key => $default) {
                if (isset($_POST[$key])) $images[$key] = \Domain\SiteAppearance::normalizeImageUrl($_POST[$key]);
            }
        } catch (\InvalidArgumentException $e) {
            Response::json(false, $e->getMessage(), 'error');
        }

        foreach (self::KEYS as $key => $rule) {
            if (in_array($key, ConfigManager::SECRET_KEYS, true)) {
                $value = $_POST[$key] ?? '';
                if (($_POST['clear_' . $key] ?? '') === '1') {
                    $config->setOption($key, '');
                } elseif (is_string($value) && trim($value) !== '') {
                    $config->setOption($key, trim($value));
                }
                continue;
            }
            if (!isset($_POST[$key])) {
                continue; // частичное обновление: трогаем только присланное
            }
            $raw = $_POST[$key];

            if (is_array($rule) && $rule[0] === 'enum') {
                if (in_array($raw, $rule[1], true)) {
                    $config->setOption($key, $raw);
                }
                continue; // не из списка — молча пропускаем (как раньше)
            }

            switch ($rule) {
                case 'image':
                    $config->setOption($key, $images[$key]);
                    break;
                case 'int':
                    $config->setOption($key, (int)$raw);
                    break;
                case 'uint':
                    $value = in_array($key, ['ai_memory_block_limit','ai_memory_user_limit','ai_memory_meme_limit'], true) ? \LLM\MemoryLimits::setting($key, $raw) : max(0, (int)$raw);
                    $config->setOption($key, $value);
                    break;
                case 'string':
                    $config->setOption($key, trim((string)$raw));
                    break;
                case 'url':
                    $url = trim((string)$raw);
                    if (!filter_var($url, FILTER_VALIDATE_URL)) {
                        Response::json(false, "❌ Некорректный формат ссылки.", 'error');
                    }
                    $config->setOption($key, $url);
                    break;
            }
        }

        Response::json(true, "✅ Настройки обновлены!");
    }

    public static function updateAnnouncements(): void {
        try {
            \Domain\AnnouncementSettings::save($_POST);
        } catch (\Social\TelegramBotException $e) {
            Response::json(false, 'Не удалось проверить подключение к Telegram. Проверь прокси, токен и доступ бота к каналу. Настройки не изменены.', 'error');
        } catch (\mysqli_sql_exception $e) {
            Response::json(false, 'Не удалось сохранить настройки анонсов. Попробуй ещё раз.', 'error');
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            Response::json(false, $e->getMessage(), 'error');
        }
        Response::json(true, 'Настройки Telegram-анонсов сохранены.');
    }
}
