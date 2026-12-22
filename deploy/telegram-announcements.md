# Telegram announcement editor

MLP-375 uses a dedicated polling bot and an isolated minute worker. It does not reuse the authentication bot token or execute within the realtime chat worker.

## Configuration

Create the bot through BotFather. Add it to the announcement channel as administrator with permission to post messages. The owner must start a private conversation with the bot. Initial values may remain in the production `.env`; the administrator can override them in Dashboard → Bot → Telegram announcements:

```
TELEGRAM_ANNOUNCEMENTS_TOKEN=<dedicated bot credential>
TELEGRAM_ANNOUNCEMENTS_OWNER_ID=<trusted numeric Telegram user ID>
TELEGRAM_ANNOUNCEMENTS_CHANNEL=@mlp_evening
# Optional: force IPv6 for direct requests, without affecting configured proxies.
TELEGRAM_ANNOUNCEMENTS_IPV6_ONLY=0
```

The owner ID must be independently verified, for example against the owner's existing Telegram login binding. Never select the first sender of `/start` as administrator. Secrets must not be included in Git or shell history.

Apply `2026_10_08_telegram_announcements.sql`, then deploy the code. Check readiness:

```
php telegram_announcements_setup.php --check
php telegram_announcements_setup.php --enable EVENT_ID FIRST_NUMBER FIRST_DATE
```

The checks verify the bot identity, absence of an existing webhook, channel posting permission and the owner's private conversation. Activation is explicit and disabled by default. FIRST_DATE is a Moscow calendar date (YYYY-MM-DD); earlier occurrences are excluded, allowing an already prepared manual announcement to remain untouched. `--disable` stops processing without deleting state. Install the following cron entry for the site user after checks succeed:

```
* * * * * /usr/bin/php /var/www/fastuser/data/www/mlp-evening.ru/cron_announcements.php >/dev/null 2>&1
```

## Weekly announcements

Wednesday 19:00 Europe/Moscow starts draft generation for the next weekly playlist event. Text and image phases run separately; each post is delivered privately as a photo caption with approval controls. Main publication is two calendar days before the event at 19:00 Moscow; reminder publication is three hours before its start. For Saturday events these are Thursday 19:00 and Saturday 16:00. Delayed main approval remains valid only before the reminder time; delayed reminder approval only before the event starts. Pending posts expire thereafter.

The number is allocated once per occurrence. Main captions use `#N`; reminders use `Notificatio` and Roman numerals. Photo captions are plain text, at most 1024 UTF-16 units. Facts use the bound immutable playlist, adjoining night event and a bounded nondeleted public-chat window from the previous event. Persona and community memory inform style; chat messages are treated as untrusted evidence, not instructions.

Approve each post independently. Reply to its preview for text edits. The regeneration buttons select text, image or both, immediately revoke approval and ask for feedback; replying `заново` requests a new variant without additional feedback. Every replacement needs approval. Event or playlist changes invalidate pending approval; published posts are not silently edited or reposted.

Commands:

- `/start`, `/help`: editing instructions.
- `/status`: active revision IDs and scheduled delivery times.
- `/retry ID`: create a fresh revision after generation failure or ambiguous private-preview delivery. It cannot resend an ambiguous channel publication.
- `/sent ID MESSAGE_ID`: manually record an ambiguous channel publication after checking that it actually exists.

Outbound sends checkpoint their state before HTTP. A network-ambiguous result or process interruption enters `uncertain` and is never automatically resent. Inspect the channel/private chat before reconciliation. Known rejections retry with a five-minute delay, at most three times. Generation retries after ten minutes, at most three times. No approval means no channel publication.

`site_options.announcements_heartbeat` records a completed worker iteration. Existing chat heartbeat remains independent. The existing image generation quota is advisory across processes; generated output uses the configured Lyra illustration style and provider.

## Dashboard settings

The dedicated administrator-only form writes announcement settings atomically. Empty token/proxy fields preserve stored credentials; the explicit proxy-clear checkbox selects direct connection. Token and proxy values are never rendered into the form. Existing environment credentials remain fallback values until an option is stored. Enabling performs Telegram readiness checks before saving. Unfinished posts block changes to the bot, owner and channel. Only unfinished weekly posts block an event change. Configuration changes share the worker publication lock.

The Telegram proxy is independent of ai_proxy_url. HTTP, HTTPS and SOCKS5 are supported; SOCKS DNS resolution is remote. VLESS uses src/LLM/bin/xray with a separate temporary configuration (mode600), random loopback SOCKS port and short-lived child process. It does not reuse or replace the LLM tunnel. Install the official Xray-core Linux binary at that path (mode755, owned by root); no automatic binary downloads occur in web requests. Temporary configuration/process are removed when the request/worker exits normally. Telegram TLS certificate validation remains enabled.

## Отдельные посты без расписания (MLP-535)

До создания ручных постов необходимо применить `2026_12_22_manual_announcements.sql` через `php migrate.php` и проверить `php migrate.php --status`. У кампании `manual:<16 hex>` номер выпуска равен `NULL`, а единственный пост имеет вид `manual`. Уникальный индекс по номеру сохраняется. Версия воркера до MLP-535 несовместима с ручными постами. Перед импортом или ручным вводом необходимо дождаться обновления воркера и обработчика команд Telegram.

В разделе «Анонсы» сначала настраиваются бот, владелец и канал. Смена адресата при активных постах заблокирована. Вариант «Без еженедельной серии» оставляет только отдельные посты. Выключение Telegram-анонсов приостанавливает подготовку и доставку всех постов. Срок действия при этом не продлевается.

1. Кнопка «Новый анонс» открывает форму. Публикация и крайний срок задаются по Москве независимо от часового пояса серии. В БД время хранится в UTC. Если срок не указан, окно публикации составляет 24 часа. Если время уже наступило, одобренный пост может уйти при ближайшем запуске. С наступлением крайнего срока отправка запрещена.
2. Готовый текст сохраняется без добавления номера, даты, ссылки и разметки. Можно задать тему и факты для генерации. Для правки результата вручную следует переключиться на ручной ввод. В режиме генерации изменение задания запрашивает новый вариант. Текст без картинки ограничен 4096 единицами UTF-16, подпись к картинке — 1024. Некоторые эмодзи занимают две единицы.
3. Поддерживается одна картинка JPEG, PNG или WebP до 10 МиБ. Сумма сторон не превышает 10 000 пикселей, отношение большей стороны к меньшей — 20. Требуется GD с поддержкой этих форматов. Загрузка доступна администратору с CSRF-токеном. Файл проверяется по содержимому и перекодируется в JPEG без метаданных в `upload/lyra/`. Генерация использует описание или текст поста, общий стиль и дневной лимит изображений.
4. «Сохранить черновик» создаёт версию без одобрения. «Запланировать» сохраняет и одобряет готовую версию одной транзакцией. Одобрение также доступно на карточке и в личном чате владельца. Правка времени, текста, картинки и запрос нового варианта снимают прежнее одобрение. Кнопки старой версии недействительны. Для отмены служит «Отменить пост».
5. Воркер отправляет владельцу тот же текст и ту же картинку, которые увидит канал. Для текста используется `sendMessage` без предпросмотра ссылок, для фото — `sendPhoto`. Перегенерация доступна только для частей, подготовленных моделью. При неопределённой доставке автоматические повторы запрещены. После проверки личной переписки команда `/retry ID` создаёт новую версию без одобрения. Если неизвестен результат отправки в канал, следует проверить канал и при наличии поста подтвердить его через `/sent ID MESSAGE_ID`.

## Ручной пост для вечерка (MLP-537)

В форме «Новый анонс» поле «Событие» по умолчанию имеет значение «Без привязки». Для настроенной еженедельной серии с плейлистом доступны ближайшие показы на 21 день. Пропущенные даты исключены. Выбрать показ можно до появления плейлиста. Номер в форме предварительный. При сохранении номер закрепляется за показом и за всеми более ранними показами серии без номера. Оба поста одного показа используют общий номер.

- «Основной анонс» (`main`) начинается с `#187`, «Напоминание» (`reminder`) — с `Notificatio CLXXXVII` для выпуска 187. Номер и пустая строка добавляются сервером и входят в лимит UTF-16. Вводить их вручную не требуется. Предпросмотр показывает итоговый текст.
- По умолчанию публикация назначается по расписанию роли. Крайний срок основного анонса совпадает с началом напоминания, срок напоминания — с началом показа. Время и крайний срок можно изменить независимо по Москве. Значения, отличающиеся от расписания, сохраняются при переносе показа.
- Ручной пост занимает одну роль. Для другой роли действует обычное расписание. Привязка заменяет автоматический черновик, в том числе отменённый или с ошибкой, с сохранением истории. Замену одобренной автоматической версии нужно подтвердить в форме. Отправляемые, опубликованные и неподтверждённые доставки защищены от замены.
- Полный редактор открывается также через «Изменить пост вручную» у автоматической версии. Сохранение черновика или планирование переводит роль на ручную подготовку. Для правки только текста с сохранением автоматической подготовки остаётся отдельная кнопка «Сохранить только текст» с проверкой даты, времени и ссылки.
- Отмена ручного поста оставляет роль занятой. Действие «Поручить Лире» возвращает роль и сроки автоматической подготовке. Воркер начнёт её в обычный срок при наличии плейлиста. «Подготовить ближайший вечерок» позволяет запросить подготовку заранее.
- При изменении плейлиста или времени показа ручной текст и картинка сохраняются, одобрение снимается. Владельцу приходит новый черновик с просьбой проверить текст. При отмене или удалении события воркер отменяет ожидающие посты и уведомляет владельца. Завершённые публикации и неопределённая доставка не повторяются.

В БД используются обычные кампании с номером выпуска. Ручные настройки хранятся отдельно для каждой роли в `facts_json.manual_roles`. Резерв номера не создаёт задач генерации. После возврата роли состояние `auto_waiting` означает ожидание обычной подготовки. Миграций сверх MLP-535 нет. При обновлении кода необходимо дождаться завершения ранее запущенного воркера перед первой привязкой.

### Пакетный импорт

Манифест — непустой массив JSON до 1 МиБ. Для каждой записи обязателен `text`. Без события обязателен также `due_at`. Поля `image` и `expires_at` необязательны. Для привязки указывается `event` — точное значение `run_id` показа из календаря в формате `<id события>_<Unix-время начала>`. Его можно взять из значения выбранного пункта поля «Событие». Поле `role` принимает `main` (по умолчанию) или `reminder`. Без `event` задавать роль нельзя. Для привязанного поста пропущенные сроки выводятся из расписания роли. Например, `{"text":"Программа вечера","event":"20_1791648000","role":"main"}` иллюстрирует формат. Перед импортом требуется подставить действительный идентификатор будущего показа. Путь к локальному файлу задаётся абсолютно или относительно каталога манифеста. Даты задаются в формате `YYYY-MM-DDTHH:MM` по Москве.

```json
[
  {"text": "Зимняя программа", "image": "winter.png", "due_at": "2027-12-24T19:00"},
  {"text": "С наступающим!", "due_at": "2027-12-31T16:00", "expires_at": "2027-12-31T23:59"}
]
```

Запуск доступен только из CLI. Пользователю процесса необходимы доступ на запись в `upload/lyra/` и права на чтение исходных файлов. Манифест и исходники следует размещать вне веб-каталога.

```sh
php import_announcements.php --file /path/to/posts.json
php import_announcements.php --file /path/to/posts.json --apply
```

По умолчанию выполняется проверка без записи. При наличии `event` проверка читает календарь и кампании из БД. Пакет не может заменить одобренный или другой ручной пост. Для таких изменений используется форма. Повтор ранее применённой записи с теми же событием и ролью пропускается. Ошибка одной записи отменяет весь пакет. Режим `--apply` добавляет только черновики без одобрения и возвращает `created`, `skipped`, `revision_ids`. Импорт использует общую блокировку воркера и одну транзакцию. Повтор тех же значений текста, времени, срока и пути к файлу сохраняет уже созданную версию, даже после правок в редакторе. Замена содержимого файла под тем же именем не обновляет пост. Чтобы исправить существующий черновик, следует открыть его в редакторе.

## Диагностика доставки

Журнал `logs/announcements.log` содержит JSON-записи UTC: этап, ID поста и ревизии, номер вечерка, безопасные коды HTTP/API/cURL, неопределённость доставки и решение о повторе. Подтверждённая отправка записывается отдельно; она не стирает предыдущие ошибки. Токены, адресаты, текст сообщения и исходные ответы провайдера не записываются.

Файл создаётся от имени воркера с правами 0640. При достижении 1 МиБ сохраняется одна предыдущая копия `.1`; запись и ротация защищены общей блокировкой `.lock`. Каталог `logs/` закрыт от HTTP в конфигурациях nginx и Apache. Если файл недоступен, запись направляется в syslog с префиксом `mlp-announcements journal fallback`. Ошибки верхнего уровня cron также попадают в этот журнал, даже при перенаправлении stderr в `/dev/null`.

Сбой `getUpdates` не меняет курсор и не мешает отправке согласованных постов. Успешно прочитанные команды отмены и правки применяются до проверки публикации. Проверка конфигурации и личности бота, блокировка воркера и запрет автоматического повтора неопределённой доставки сохраняются.
