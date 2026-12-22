<?php
namespace LLM;

use Domain\AnnouncementSettings;
use Domain\AnnouncementStore;
use Domain\LyraNotifications;
use Domain\StreamMonitor;
use Infra\Database;
use Infra\ConfigManager;
use Infra\AnnouncementLog;
use Social\TelegramBotClient;
use Core\UserError;

/** The only getUpdates consumer for this bot, shared by links, incidents and announcement editing. */
final class LyraBotPoller
{
    public function __construct(private AnnouncementStore $store,private TelegramBotClient $client,private ?AnnouncementWorker $editor=null,private $writer=null,private int $pollTimeout=0,private ?TelegramPollMonitor $monitor=null,private ?string $configurationFingerprint=null) {}

    public function tick(?int $now=null): void
    {
        $now??=time();$db=Database::getInstance()->getConnection();
        if(!(int)$db->query("SELECT GET_LOCK('lyra_telegram_poll',0) AS ok")->fetch_assoc()['ok'])return;
        try {
            $hash=$this->client->credentialFingerprint();$bot=$this->store->pollingBotId($hash);
            if($bot===null){
                $me=$this->client->request('getMe');
                if(empty($me['is_bot'])||!is_int($me['id']??null)||$me['id']<=0)throw new \RuntimeException('Invalid bot identity');
                $bot=$me['id'];$this->store->activatePollingBot($bot,$hash);
                if(preg_match('/^[A-Za-z0-9_]{5,32}$/D',$me['username']??'')){
                    $this->store->setOption('lyra_bot_verified_username',$me['username']);
                    $this->store->setOption('lyra_bot_verified_username_hash',$hash);
                }
            }
            $offset=$this->store->pollingOffset($bot);
            try {
                $updates=$this->client->request('getUpdates',['offset'=>$offset,'timeout'=>$this->pollTimeout]);
            } catch(\Social\TelegramBotException $error) {
                $this->monitor?->failure($error);
                throw $error;
            }
            $this->monitor?->success($this->client->lastMetrics());
            foreach($updates as $update){
                if(!is_array($update)||!is_int($update['update_id']??null))continue;
                $notification=self::notificationAction($update);
                // Inline polling already holds this lock. External polling must take it
                // before checking the sender or starting the receipt transaction.
                $guard=$notification===null && $this->configurationFingerprint!==null;
                if($guard && !(int)$db->query("SELECT GET_LOCK('telegram_announcements',0) AS ok")->fetch_assoc()['ok'])throw new BotPollBusy();
                try {
                    if($guard){
                        ConfigManager::getInstance()->flushCache();
                        $current=AnnouncementSettings::fingerprint(AnnouncementSettings::values());
                        // Leave this update and the rest of the batch for a fresh poller.
                        if(!hash_equals($this->configurationFingerprint,$current))throw new BotPollBusy();
                    }
                    $reply=null;
                    $accepted=$this->store->consume($update['update_id'],function()use($update,$now,$hash,$notification,&$reply){
                        $reply=$notification!==null ? $this->route($notification,$hash,$now) : $this->editor?->handleIncoming($update,$now);
                    },$bot);
                    if(!$accepted || $reply===null)continue;
                    if($notification!==null)$this->respond($update,$reply);
                    else $this->editor->respondIncoming($update,$reply);
                } finally {
                    if($guard)$db->query("DO RELEASE_LOCK('telegram_announcements')");
                }
            }
        } finally { $db->query("DO RELEASE_LOCK('lyra_telegram_poll')"); }
    }

    /** Notifications use their own authorization and must not wait for announcement generation. */
    private static function notificationAction(array $update): ?array
    {
        $callback=$update['callback_query']??null;$message=$callback['message']??$update['message']??[];
        $sender=(string)($callback['from']['id']??$message['from']['id']??'');$chat=(string)($message['chat']['id']??'');
        if(($message['chat']['type']??'')!=='private'||$sender===''||$sender!==$chat)return null;
        if(!$callback&&preg_match('/^\/start notify_([a-f0-9]{48})$/D',(string)($message['text']??''),$m))return ['sender'=>$sender,'chat'=>$chat,'token'=>$m[1]];
        if($callback&&str_starts_with((string)($callback['data']??''),'stream:'))return ['sender'=>$sender,'chat'=>$chat,'action'=>$callback['data']];
        return null;
    }

    private function route(array $notification,string $hash,int $now): string
    {
        ['sender'=>$sender,'chat'=>$chat]=$notification;
        $notifications=new LyraNotifications();
        if(isset($notification['token'])){
            return $notifications->accept($notification['token'],$sender,$chat,$hash,$now)
                ?'Уведомления подключены. Теперь я смогу писать тебе о сбоях эфира, если ты назначен стримером события. Вернись в профиль — там появится подтверждение.'
                :'Не удалось подключить уведомления. Открой новую ссылку из профиля и используй тот же Telegram, который привязан на сайте.';
        }
        $actor=$notifications->actor($sender,$chat,$hash);
        if(!$actor)return 'Подключение к профилю недоступно. Проверь уведомления Лиры в профиле сайта.';
        try{
            $outcome=(new StreamMonitor())->telegramAction($notification['action'],$actor,$now,['sender'=>$sender,'chat'=>$chat,'fingerprint'=>$hash]);
            return $outcome['code']==='intentional'?'Принято: эфир остановлен намеренно. Дальнейшие тревоги отключены.':'Принято: ты видишь проблему и занимаешься восстановлением. Зрителям сообщу, напоминание в канал отменено.';
        }catch(UserError $e){return $e->getMessage();}
    }

    private function respond(array $update,string $fallback): void
    {
        try {
            $instruction='Коротко подтверди результат служебного действия от своего лица. Сохрани все факты и смысл, без новых обещаний: '.$fallback;
            try {
                $text=$this->writer?($this->writer)($instruction):(new LLMManager())->liveTextBounded($instruction,null,time()+8,6,null,
                    ['actor_id'=>0,'include_pinned'=>false,'data'=>['original_query'=>'Подключение личных уведомлений и ответ стримера']]);
            }catch(\Throwable $ignored){$text=null;}
            if(!is_string($text)||trim($text)===''||mb_strlen($text)>700)$text=$fallback;
            $callback=$update['callback_query']??null;
            if($callback)$this->client->request('answerCallbackQuery',['callback_query_id'=>$callback['id'],'text'=>mb_substr($text,0,190),'show_alert'=>true]);
            else $this->client->request('sendMessage',['chat_id'=>$update['message']['chat']['id'],'text'=>$text]);
        }catch(\Throwable $e){(new AnnouncementLog())->record('notification_reply_failed',[],$e);}
    }
}
