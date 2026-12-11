<?php
use Domain\BotCommandManager;
use Domain\ChatManager;
use Domain\UserManager;
use Domain\WhatsNewManager;
use Infra\ConfigManager;
use Infra\Database;
use LLM\WhatsNewContinuation;

require __DIR__ . '/integration_helpers.php';
it_require_db()->close();
$db = Database::getInstance()->getConnection();
// Stable numbers from the dialogue examples without changing the shared catalogue.
$schema = $db->query('SHOW CREATE TABLE whats_new_entries')->fetch_row()[1];
$db->query(str_replace('CREATE TABLE ', 'CREATE TEMPORARY TABLE ', $schema));
$db->query('ALTER TABLE whats_new_entries AUTO_INCREMENT=8');
$db->begin_transaction();
try {
    $addUser = static fn(string $role): int => (new UserManager())->createUser(
        uniqid('wn_' . $role), bin2hex(random_bytes(20)), 'user'
    );
    $owner = $addUser('owner');
    $viewer = $addUser('viewer');
    $bot = $addUser('bot');
    ConfigManager::getInstance()->setOption('ai_bot_user_id', $bot);
    ConfigManager::getInstance()->setOption('ai_aliases', 'Лира, Тестовая Лира');
    $db->query("UPDATE bot_commands SET is_active=1 WHERE handler_type='whats_new'");
    $commands = (new BotCommandManager())->getActive();
    $manager = new WhatsNewManager();
    $entry = function (string $title, array $aliases, string $date, bool $published = true, string $audience = 'viewer') use ($manager): int {
        $id = $manager->save(['audience'=>$audience,'title'=>$title,'aliases'=>$aliases,'released_at'=>$date,
            'list_line'=>'Описание','body'=>'Содержимое']);
        if ($published) $manager->setPublished($id, 1, true);
        return $id;
    };
    $now = gmdate('Y-m-d H:i:s');
    $first = $entry('Настройка тестового телевизора', ['экранный режим','тестовый дубль'], $now);
    $second = $entry('Тестовое оформление', ['тестовый дубль'], $now);
    $archive = $entry('Архивная инструкция', ['архивный плеер'], gmdate('Y-m-d H:i:s', time()-45*86400));
    $draft = static function (string $file) use ($entry,$now): int {
        $card = json_decode(file_get_contents(dirname(__DIR__).'/src/Domain/WhatsNewDrafts/'.$file.'.json'), true, 512, JSON_THROW_ON_ERROR);
        return $entry($card['title'], $card['aliases'], $now);
    };
    $draft('chat-drawing');
    $width = $draft('chat-width');
    $tv = $draft('fullscreen-chat');
    $draft('touch-reactions');
    $formatting = $draft('poll-formatting');
    $otherScreen = $entry('Установка внешнего экрана', ['внешний монитор плеера'], $now);
    $entry('Настройка внешнего экрана', ['настольный плеер'], $now);
    $long = 'альфа бета гамма дельта омега монитор яркость экран рамка граница панель кнопка';
    $longEntry = $entry($long.' плеер', [], $now);
    check($first === 8 && $width === 12, 'постоянные номера из примеров диалога');
    $hidden = $entry('Закрытая тестовая справка', [], $now, false);
    $admin = $entry('Частная тестовая справка', [], $now, false, 'admin');
    $future = $entry('Будущая тестовая справка', [], gmdate('Y-m-d H:i:s', time()+86400));
    $message = function (int $user, string $text, array $quotes = []) use ($db): int {
        $db->execute_query("INSERT INTO chat_messages(user_id,username,message,quoted_msg_ids,created_at)
            VALUES (?,'test',?,?,UTC_TIMESTAMP())", [$user,htmlspecialchars($text, ENT_QUOTES, 'UTF-8'),json_encode($quotes)]);
        return (int)$db->insert_id;
    };
    $route = function (int $user, string $text, array $quotes = []) use ($commands,$message): ?array {
        return WhatsNewContinuation::match($message($user, $text, $quotes), $user, $commands);
    };
    $ids = static fn(?array $result): ?array => $result['entry_ids'] ?? null;
    $bind = function (int $source, array $numbers, int $part) use ($bot,$owner): void {
        $version = ChatManager::interactionSourceVersion((new ChatManager())->getMessageById($source));
        WhatsNewContinuation::bindListPart($owner,$source,$version,$numbers,$bot,$part);
    };
    $source = $message($owner,'/чтонового');
    $part = $message($bot,'Первая часть',[$source]);
    $lastPart = $message($bot,'Следующая часть',[$source]);
    $bind($source,[$first],$part);
    check($route($owner,(string)$second) === null, 'номер из ещё не отправленной части недоступен');
    $bind($source,[$first,$second,$width],$lastPart);
    $bind($source,[$first,$second,$width],$lastPart);
    $bind($source,[$first],$part);
    check($ids($route($owner,(string)$second)) === [$second], 'повтор старой части не укорачивает снимок');
    check($ids($route($viewer,'Лира, справка про опросы астероидов')) === [$tv, $formatting],
        'явная справка вне личного окна допускает частичное совпадение');
    $space = $entry('Орбита и космос', [], $now);
    check($ids($route($viewer, 'режим режиме орбита космос', [$part])) === [$space],
        'две словоформы одной основы не перевешивают две разные совпавшие основы');
    $entry('Режим', ['в режиме'], $now);
    check($ids($route($viewer, 'режиме орбита космос', [$part])) === [$space],
        'совпадение в названии и в синониме даёт один балл за основу запроса');
    $ties = [];
    for ($i = 1; $i <= 6; ++$i) $ties[] = $entry('Телескоп '.$i, [], $now);
    check($ids($route($viewer,'телескоп спутника',[$part])) === array_slice($ties, 0, 5),
        'при равенстве максимального пересечения показаны первые пять разных номеров');
    $selection = $route($owner,(string)$first);
    check($ids($selection) === [$first] && WhatsNewContinuation::validContext($selection), 'автор выбирает номер из доставленного списка');
    check($route($viewer,(string)$first) === null && $route($owner,(string)$archive) === null, 'чужой и отсутствующий номера остаются в чате');
    foreach (['8'=>$first, '№12'=>$width, 'расскажи о 8'=>$first, 'что за телевизор'=>$tv,
              'справка про ширину чата'=>$width, 'расскажи об архивном плеере'=>$archive] as $query=>$expected) {
        check($ids($route($owner,(string)$query)) === [$expected], 'личное окно принимает запрос «'.$query.'»');
        check($route($viewer,(string)$query) === null, 'чужой запрос без обращения сохраняет маршрут «'.$query.'»');
    }
    foreach (['расскажи о '.$archive, '№'.$archive, 'что за неизвестный прибор', 'справка про погоду'] as $query) {
        check($ids($route($owner,$query)) === [], 'явный промах в личном окне вызывает подсказку «'.$query.'»');
    }
    foreach (['телевизор','рисунок','мы купили телевизор','А 8?','А 999?','пожалуйста, 8','пожалуйста, 999','8?'] as $query) {
        check($route($owner,$query) === null, 'личное окно пропускает свободную фразу «'.$query.'»');
    }
    check($ids($route($viewer,'№'.$second,[$part])) === [$second], 'другой зритель цитирует первую часть');
    check($ids($route($viewer,'расскажи о '.$second,[$lastPart])) === [$second], 'другой зритель цитирует последующую часть');
    check($ids($route($owner,(string)$archive,[$part])) === [], 'номер вне процитированного списка вызывает подсказку');
    check($ids($route($viewer,'что за экранный режим?',[$part])) === [$first], 'синоним в цитате');
    check($ids($route($viewer,'расскажи о режиме телевизора',[$part])) === [$tv], 'словоформа синонима при цитате списка');
    check($ids($route($viewer,'Лира, покажи справку об архивном плеере')) === [$archive], 'явное слово «справку» разрешает поиск по основам в архиве');
    foreach (['Лира, расскажи о себе', 'Лира, что за дела?', 'Лира, рисунок', 'Лира, расскажи о погоде',
              'Лира, что за чат?', 'Лира, что там про опросы?', 'Лира, что за опрос?', 'Лира, расскажи о реакциях',
              'Лира, телевизоре', 'Лира, режиме телевизора', 'Лира, что за чат чата?', 'Лира, что за внешний экран?',
              'Лира, расскажи об установке монитора', 'Лира, что за '.$long.' таймер?'] as $query) {
        check($route($viewer,$query) === null, 'свободный вопрос сохраняет mention «'.$query.'»');
    }
    foreach (['Лира, что за телевизор?'=>$tv, 'Лира, расскажи о режиме телевизора'=>$tv,
              'Лира, расскажи о телевизоре'=>$tv, 'Лира, что за ширина чата?'=>$width, 'Лира, справка о режиме телевизора'=>$tv,
              'Лира, расскажи об архивном плеере'=>$archive, 'Лира, что за монитор внешний?'=>$otherScreen,
              'Лира, что за '.$long.' плеера?'=>$longEntry, 'Лира, телевизор'=>$tv, 'Лира, расскажи про полный экран'=>$tv,
              'Лира, справка про ширину чата'=>$width, 'Лира, расскажи о 8'=>$first, 'Лира, №12'=>$width] as $query=>$expected) {
        check($ids($route($viewer,$query)) === [$expected], 'адресная справка «'.$query.'»');
    }
    check($ids($route($viewer,'Лира, справка про погоду')) === [], 'явная просьба о неизвестной справке даёт подсказку');
    check($ids($route($viewer,'Тестовая Лира, расскажи о '.$archive)) === [$archive], 'настроенный алиас и архивный номер');
    $ambiguous = $ids($route($viewer,'Лира, что за тестовый дубль?')) ?? [];
    sort($ambiguous);
    check($ambiguous === [$first,$second], 'одинаковые синонимы требуют уточнения');
    foreach ([$hidden,$future,$admin] as $id) check($ids($route($viewer,'Лира, расскажи о '.$id)) === [], 'недоступная справка исключена');
    check($route($viewer,'Лира, как у тебя сегодня дела?') === null, 'свободный разговор сохраняет маршрут MLP-473');
    check($route($viewer,'Лира, расскажи сказку про луну') === null, 'свободная просьба рассказать историю сохраняет обычный диалог');
    check($route($viewer,'/чтоновогослово',[$part]) === null && $route($viewer,'/хочу '.$first,[$part]) === null, 'явные команды и неизвестный слеш имеют приоритет');
    $db->execute_query("INSERT INTO command_interactions(type,owner_id,source_message_id,source_version,bot_message_id,bot_user_id,options_json,expires_at)
                        VALUES ('episode_wish',?,?,'version',?,?,'[]',UTC_TIMESTAMP()+INTERVAL 1 MINUTE)",
                        [$owner,$message($owner,'/хочу'),$message($bot,'Выбери серию'),$bot]);
    foreach (['8', '№12', 'расскажи о 8', 'что за телевизор'] as $query) {
        check($route($owner,$query) === null, 'активный выбор плейлиста сохраняет приоритет «'.$query.'»');
    }
    $db->execute_query("UPDATE command_interactions SET state='consumed' WHERE type='episode_wish' AND owner_id=?",[$owner]);
    $db->execute_query('UPDATE chat_messages SET created_at=UTC_TIMESTAMP()-INTERVAL 7 MINUTE WHERE id=?', [$source]);
    $db->execute_query('UPDATE chat_messages SET created_at=UTC_TIMESTAMP()-INTERVAL 6 MINUTE WHERE id IN (?,?)', [$part,$lastPart]);
    $db->execute_query("UPDATE command_interactions i JOIN chat_messages b ON b.id=i.bot_message_id
                        SET i.expires_at=b.created_at+INTERVAL 5 MINUTE WHERE i.source_message_id=?",[$source]);
    foreach ([-1,0,1] as $seconds) {
        $delayed = $message($owner, 'расскажи о 8');
        $db->execute_query('UPDATE chat_messages m JOIN command_interactions i ON i.source_message_id=?
                            SET m.created_at=TIMESTAMPADD(SECOND,?,i.expires_at) WHERE m.id=?', [$source,$seconds,$delayed]);
        $result = WhatsNewContinuation::match($delayed,$owner,$commands);
        check($ids($result) === ($seconds<=0 ? [$first] : null), 'отложенная маршрутизация учитывает время поступления с отклонением '.$seconds.' сек');
    }
    check($route($owner,(string)$first) === null && WhatsNewContinuation::validContext($selection), 'окно закрыто для новых ответов, ранее принятый выбор сохраняется');
    foreach (['№12', 'расскажи о 8', 'что за телевизор', 'справка про ширину чата'] as $query) {
        check($route($owner,$query) === null, 'после окна запрос без обращения не принят «'.$query.'»');
    }
    check($ids($route($viewer,'№'.$first,[$lastPart])) === [$first], 'цитата действительна после закрытия окна');
    $another = $message($owner,'/чтонового');
    $newPart = $message($bot,'Новый список',[$another]);
    $bind($another,[$archive],$newPart);
    $db->execute_query("UPDATE command_interactions SET expires_at=UTC_TIMESTAMP()+INTERVAL 4 MINUTE WHERE source_message_id=?",[$source]);
    check($route($owner,(string)$first) === null && $ids($route($owner,(string)$archive)) === [$archive], 'новый список заменяет прежнее открытое окно');
    $conflict = $route($viewer,(string)$first,[$newPart,$part]);
    check(!empty($conflict['whats_new_multiple_lists']) && $ids($conflict) === [], 'противоречивые цитаты требуют одного списка');
    check($ids($route($viewer,(string)$first,[$part,$lastPart])) === [$first], 'две части одного списка не конфликтуют');
    check($ids($route($viewer,'тестовый дубль',[$part])) === [$first,$second], 'неоднозначный синоним в цитате возвращает варианты');
    $oldSelection = $route($viewer,(string)$first,[$lastPart]);
    $db->execute_query('UPDATE chat_messages SET is_deleted=1 WHERE id=?',[$lastPart]);
    check($route($viewer,(string)$first,[$lastPart]) === null && !WhatsNewContinuation::validContext($oldSelection), 'удалённую цитату нельзя использовать, в том числе после постановки');
    $validQuote = $route($viewer,(string)$first,[$part]);
    $db->execute_query('UPDATE chat_messages SET message=?,edited_at=UTC_TIMESTAMP() WHERE id=?',['Изменено',$source]);
    check(!WhatsNewContinuation::validContext($validQuote) && $route($viewer,(string)$first,[$part]) === null,'редактирование исходной команды отзывает снимок');
    $beforeWithdrawal = $route($viewer,(string)$archive,[$newPart]);
    (new \Domain\CommandInteractionManager([]))->cancelPrivacy($owner);
    check(!WhatsNewContinuation::validContext($beforeWithdrawal) && $route($viewer,(string)$archive,[$newPart]) === null,
        'отзыв согласия владельца закрывает чужой выбор из его выдачи');
    $unauthorized = $message($viewer,'Лира, расскажи о '.$first);
    check(WhatsNewContinuation::match($unauthorized,$owner,$commands) === null, 'актора нельзя подменить');
    $db->query("UPDATE bot_commands SET is_active=0 WHERE handler_type='whats_new'");
    check(WhatsNewContinuation::match($unauthorized,$viewer,(new BotCommandManager())->getActive()) === null, 'выключенная команда отключает продолжения');
} finally {
    $db->rollback();
}
it_done();
