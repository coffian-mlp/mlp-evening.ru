<?php
use Domain\BotCommandManager;
use Domain\ChatManager;
use Domain\Snowball;
use Domain\UserManager;
use Infra\ConfigManager;
use Infra\Database;
use LLM\BotDispatch;
use LLM\CommandDedup;
use LLM\SnowballCommand;
use Tests\AddressedTransport;

require __DIR__.'/helpers/addressed_reply_fixture.php';
require __DIR__.'/helpers/addressed_reply_transport.php';
if (!is_file('/.dockerenv') || (it_config()['db']['host'] ?? '') !== 'db') it_skip('isolated Docker required');
it_require_db()->close();
$_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
$db = Database::getInstance()->getConnection();
$db->begin_transaction();
try {
    $fixture = addressedSetup();
    $bot = $fixture['bot'];
    $actor = $fixture['owner'];
    $other = (new UserManager())->createUser('it555_'.bin2hex(random_bytes(6)), bin2hex(random_bytes(20)), 'admin', 'Снежинка');
    $db->execute_query("UPDATE users SET role='admin',roles_json=NULL WHERE id=?", [$actor]);
    $cfg = ConfigManager::getInstance();
    foreach (['ai_live_confirm'=>1,'ai_delay_min'=>30,'ai_delay_max'=>30] as $key=>$value) $cfg->setOption($key,$value);
    $command = BotCommandManager::matchCommand((new BotCommandManager())->getActive(), '/снежок');
    check(($command['handler_type'] ?? '') === 'snowball' && CommandDedup::key($command,'/снежок') === null, 'команда активна и не дедуплицируется');
    $dir = (new UserManager())->mentionDirectory();
    $resolve = fn($text) => SnowballCommand::resolve($text,$actor,$bot,$dir);
    check($resolve('') === $actor && $resolve('@Synthetic Owner') === $actor, 'без имени и в себя');
    check($resolve('@Synthetic Bot') === $actor && SnowballCommand::resolve('@Лиру',$actor,$bot,[]) === $actor, 'возврат от бота');
    check($resolve('@Снежинку @Synthetic Owner') === $other, 'первое имя в падеже');
    check(!$resolve('@НетТакогоИмени @Снежинка'), 'не пропускает неизвестное первое имя');
    $dir[] = ['id'=>999999,'nickname'=>'Снежинка','login'=>'other'];
    check(!SnowballCommand::resolve('@Снежинка',$actor,$bot,$dir), 'неоднозначность');
    $send = function ($uid,$args) use ($command) {
        $text = trim('/снежок '.$args);
        $source = addressedMessage($uid,$text);
        BotDispatch::dispatch('dynamic_command',['message'=>$text,'message_id'=>$source,'user_id'=>$uid,'command'=>$command]);
        return $source;
    };
    $replies = fn($source) => $db->execute_query('SELECT id,message FROM chat_messages WHERE id>? AND user_id=? ORDER BY id',[$source,$bot])->fetch_all(MYSQLI_ASSOC);
    $reaction = fn($source) => $db->execute_query('SELECT 1 FROM chat_reactions WHERE message_id=? AND user_id=?',[$source,$bot])->num_rows;
    $expire = fn() => $db->execute_query("UPDATE llm_jobs SET created_at=NOW()-INTERVAL 30 SECOND WHERE id>?",[$fixture['llm_jobs']]);
    AddressedTransport::reset([['text'=>'Бросила снежок в @Снежинку! [[snowball:999]]']]);
    $first = $send($actor,'@Снежинка');
    $job = (int)$db->query('SELECT MAX(id) FROM llm_jobs')->fetch_row()[0];
    $early = $send($actor,'');
    addressedTick();
    $rows = $replies($first);
    check(count($rows) === 1 && count(AddressedTransport::$calls) === 1 && $reaction($early), 'без задержки, при немедленном повторе только реакция');
    check(array_column(AddressedTransport::$calls,'model') === ['synthetic/fast'], 'только быстрая модель');
    $reply = (new ChatManager())->getMessageById($rows[0]['id']);
    check(($reply['snowball']['target'] ?? 0) === $other && str_contains($reply['raw_message'],'в @Снежинку!')
        && !str_contains($rows[0]['message'],'999]]'), 'живая падежная реплика с очищенной меткой');
    $db->execute_query("UPDATE llm_jobs SET status='pending',run_after=NOW() WHERE id=?",[$job]);
    addressedTick();
    check(count($replies($first)) === 1 && count(AddressedTransport::$calls) === 1, 'повторная доставка без генерации и публикации');
    AddressedTransport::reset([['text'=>'Снежок для @Synthetic Owner!']]);
    $second = $send($other,'@Снежинка');
    addressedTick();
    $fallback = $replies($second)[0]['message'] ?? '';
    check(str_contains($fallback,'@Снежинка') && !str_contains($fallback,'Owner'), 'другой отправитель, тот же адресат, fallback при неверном упоминании');
    // Freeze the session clock so crossing a wall-clock second cannot change the boundary.
    $db->query('SET timestamp='.(int)$db->query('SELECT UNIX_TIMESTAMP()')->fetch_row()[0]);
    $db->execute_query('UPDATE llm_jobs SET created_at=NOW()-INTERVAL 29 SECOND WHERE id=?', [$job]);
    AddressedTransport::reset([]);
    $tooSoon = $send($actor,'@Synthetic Bot');
    addressedTick();
    check($reaction($tooSoon) && !$replies($tooSoon) && !AddressedTransport::$calls, 'через 29 секунд только реакция');
    $expire();
    AddressedTransport::reset([['seconds'=>20]]);
    $third = $send($actor,'@Synthetic Bot');
    $db->query('SET timestamp=DEFAULT');
    addressedTick();
    check(str_contains($replies($third)[0]['message'] ?? '', '@Synthetic Owner')
        && AddressedTransport::$now <= 1008 && array_column(AddressedTransport::$calls,'model') === ['synthetic/fast']
        && AddressedTransport::$calls[0]['timeout'] <= 8, 'ровно через 30 секунд доступен новый бросок, таймаут 8 секунд');
    $expire();
    AddressedTransport::reset([['text'=>'Не вижу такого пони.']]);
    $missing = $send($actor,'@НетТакогоИмени');
    addressedTick();
    check(($replies($missing)[0]['message'] ?? '') === 'Не вижу такого пони.', 'неизвестный адресат без метки');
    AddressedTransport::reset([['text'=>'Снежок для @Снежинки!', 'during'=>function () use ($db,$other,$actor) {
        $db->execute_query("UPDATE users SET nickname='Новое имя' WHERE id=?",[$other]);
        $db->execute_query("UPDATE users SET nickname='Снежинка' WHERE id=?",[$actor]);
    }]]);
    $renamed = $send($actor,'@Снежинка');
    addressedTick();
    $db->query("UPDATE llm_jobs SET status='pending',run_after=NOW() ORDER BY id DESC LIMIT 1");
    addressedTick();
    check(count(AddressedTransport::$calls) === 1 && !$replies($renamed), 'передача имени во время генерации и повтор не перенаправляют бросок');
    $db->execute_query("UPDATE users SET nickname='Synthetic Owner' WHERE id=?",[$actor]);
    $db->execute_query("UPDATE users SET nickname='Снежинка' WHERE id=?",[$other]);
    $expire();
    AddressedTransport::reset([['text'=>'Снежок для @Снежинки!', 'during'=>fn() => $db->execute_query(
        "INSERT INTO account_privacy(user_id,state,policy_version) VALUES (?,'withdrawn','test') ON DUPLICATE KEY UPDATE state='withdrawn'",[$other])]]);
    $private = $send($actor,'@Снежинка');
    addressedTick();
    $status = $db->query('SELECT status FROM llm_jobs ORDER BY id DESC LIMIT 1')->fetch_row()[0];
    check(count(AddressedTransport::$calls) === 1 && !$replies($private) && $status === 'done', 'отзыв согласия во время генерации блокирует доставку');
    $expire();
    AddressedTransport::reset([]);
    $db->execute_query("DELETE FROM account_privacy WHERE user_id=?",[$other]);
    $removed = $send($actor,'@Снежинка');
    $db->execute_query('DELETE FROM users WHERE id=?',[$other]);
    addressedTick();
    check(!AddressedTransport::$calls && !$replies($removed), 'удалённый получатель не передаётся модели');
    $expire();
    $deleted = $send($actor,'');
    $db->execute_query('UPDATE chat_messages SET is_deleted=1 WHERE id=?',[$deleted]);
    addressedTick();
    check(!AddressedTransport::$calls && !$replies($deleted), 'удалённая команда не исполняется');
    $expire();
    $off = $send($actor,'');
    $db->execute_query('UPDATE bot_commands SET is_active=0 WHERE id=?',[$command['id']]);
    addressedTick();
    check(!AddressedTransport::$calls && !$replies($off), 'отключение команды в очереди отменяет ответ');
    $db->execute_query('UPDATE bot_commands SET is_active=1 WHERE id=?',[$command['id']]);
    $expire();
    $cfg->setOption('ai_use_queue',0);
    $cfg->setOption('ai_live_confirm',0);
    $inline = $send($actor,'');
    check(!AddressedTransport::$calls && str_contains($replies($inline)[0]['message'] ?? '', '@Synthetic Owner'), 'inline с выключенным live-режимом');
    $cfg->setOption('ai_live_confirm',1);
    $expire();
    $data = ['snowball_target'=>$actor,'message_id'=>$inline,'command'=>$command];
    $llm = new LLM\LLMManager();
    $details = [];
    for ($i=0; $i<10; $i++) {
        AddressedTransport::reset([['text'=>'@Synthetic Owner, мой снежок попал в цель!']]);
        AddressedTransport::run(fn()=>SnowballCommand::prepare($llm,$data));
        $messages = AddressedTransport::$calls[0]['messages'] ?? [];
        $task = $messages ? end($messages)['content'] : '';
        if (str_contains($task,'@Synthetic Owner,') && preg_match('/Зимняя деталь: ([^\n]+)/u',$task,$match)
            && mb_stripos($task,'подков') === false) $details[] = $match[1];
    }
    check(count($details) === 10 && count(array_unique($details)) > 1, 'обращение без склонения и вариативная зимняя деталь');
    check(str_contains($task, 'бросила снежок и попала прямо в адресата. Снежок долетел точно в цель, без промахов и рикошетов.'),
        'задание требует прямого попадания');
    $phrases = (new ReflectionClass(SnowballCommand::class))->getConstant('FALLBACKS');
    check(count(array_unique($phrases)) === 8 && count($phrases) === 8
        && !preg_grep('/лови|в пути|по высокой дуге|береги нос/iu', $phrases)
        && count(preg_grep('/\b(?:попала?|угодила?|попадание|долетел)\b/iu', $phrases)) === 8,
        'все восемь запасных фраз сообщают о попадании');
    foreach (['','synthetic/main'] as $model) {
        $cfg->setOption('ai_fast_model',$model);
        AddressedTransport::reset([]);
        $fallback = SnowballCommand::prepare(new LLM\LLMManager(),$data);
        check(!AddressedTransport::$calls && str_starts_with($fallback['text'],'@Synthetic Owner,'),
            'без отдельной быстрой модели сразу запасная фраза');
    }
    $cfg->setOption('ai_fast_model','synthetic/fast');
    $cfg->setOption('ai_routerai_key','');
    $unavailable = $send($actor,'');
    check(!AddressedTransport::$calls && str_contains($replies($unavailable)[0]['message'] ?? '', '@Synthetic Owner'), 'нет провайдера, запасная реплика');
    if (!Snowball::available(false)) {
        $expire();
        $db->execute_query("UPDATE users SET role='user',roles_json=NULL WHERE id=?",[$actor]);
        $summer = $send($actor,'');
        addressedTick();
        check($reaction($summer) && !AddressedTransport::$calls && !$replies($summer), 'вне сезона только реакция');
    }
} finally { $db->rollback(); }
it_done();
