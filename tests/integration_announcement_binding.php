<?php
require_once __DIR__.'/integration_helpers.php';

use Domain\AnnouncementSettings;
use Domain\AnnouncementStore;
use Domain\ManualAnnouncement;
use Infra\ConfigManager;
use LLM\AnnouncementWorker;
use LLM\BotPollBusy;
use LLM\LyraBotPoller;

if ((it_config()['db']['host'] ?? '') !== 'db') it_skip('Requires isolated DB_HOST=db');
it_require_db()->close();
$db = Infra\Database::getInstance()->getConnection();
$store = new AnnouncementStore($db);
$content = new class extends LLM\AnnouncementContent {
    public function editorText(string $fallback): string { return $fallback; }
};
$now = time();
$due = (new DateTimeImmutable('@'.($now+7200)))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('Y-m-d\TH:i');
$owner = 12345;
$next = 67890;
$bot = random_int(200000000,300000000);
$token = '234567:'.bin2hex(random_bytes(20));
foreach ([
    'status'=>['owner_id'=>(string)$next],
    'button'=>['owner_id'=>(string)$next],
    'reply'=>['owner_id'=>(string)$next],
    'new owner first'=>['owner_id'=>(string)$next],
    'channel'=>['channel'=>'@another_channel'],
    'token'=>['token'=>'123456:'.bin2hex(random_bytes(20))],
    'disable'=>['enabled'=>'0'],
    'enable'=>['enabled'=>'1'],
] as $case=>$changes) {
    $db->begin_transaction();
    try {
        $store->setOption('announcements_enabled',$case==='enable'?'0':'1');
        $store->setOption('announcements_owner_id',(string)$owner);
        $store->setOption('announcements_channel','@fixture_channel');
        $store->setOption('announcements_token',$token);
        $store->activatePollingBot($bot,hash('sha256',$token));
        $id=$store->saveManual(ManualAnnouncement::parse(['due_at'=>$due,'text_mode'=>'generate','text_prompt'=>'topic','image_mode'=>'none'],42));
        $store->change($id,'text_pending','text_generating');
        $store->change($id,'text_generating','preview_pending',['caption'=>'Private title']);
        $store->change($id,'preview_pending','preview_sending');
        $store->change($id,'preview_sending','pending',['preview_photo_id'=>123]);
        $r=$store->revision($id);
        $message=static fn(int $user)=>['from'=>['id'=>$user],'chat'=>['type'=>'private','id'=>$user],'message_id'=>123];
        $old=match($case) {
            'button'=>['callback_query'=>['id'=>'cb','from'=>['id'=>$owner],'message'=>$message($owner),'data'=>'ann:'.$id.':'.$r['nonce'].':approve']],
            'reply'=>['message'=>$message($owner)+['text'=>'rewrite','reply_to_message'=>['message_id'=>123]]],
            default=>['message'=>$message($owner)+['text'=>'/status']],
        };
        $fresh=['message'=>$message($next)+['text'=>'/status']];
        $updates=[['update_id'=>41]+($case==='new owner first'?$fresh:$old),['update_id'=>42]+($case==='new owner first'?$old:$fresh)];
        $sent=[];
        $client=new Social\TelegramBotClient($token,static function($method,$params) use (&$sent,&$changes,$store,$updates) {
            if ($method==='getUpdates') {
                // A separate settings request would not invalidate the daemon's in-memory cache.
                foreach ($changes as $key=>$value) $store->setOption('announcements_'.$key,$value);
                $changes=[];
                $result=array_values(array_filter($updates,static fn($u)=>$u['update_id'] >= $params['offset']));
            } else {
                $sent[]=[$method,$params];
                $result=$method==='sendMessage'?['message_id'=>1]:true;
            }
            return ['status'=>200,'body'=>json_encode(['ok'=>true,'result'=>$result])];
        });
        $poll=static function() use ($store,$client,$content,$now) {
            ConfigManager::getInstance()->flushCache();
            $settings=AnnouncementSettings::values();
            $editor=$settings['announcements_enabled']==='1'
                ?new AnnouncementWorker($store,$client,$content,(int)$settings['announcements_owner_id'],$settings['announcements_channel'],0,187):null;
            (new LyraBotPoller($store,$client,$editor,null,20,null,AnnouncementSettings::fingerprint($settings)))->tick($now);
        };
        $busy=false;
        try { $poll(); } catch (BotPollBusy $e) { $busy=true; }
        check($busy && !$sent && $store->pollingOffset($bot)===0,"$case: stale batch withheld without acknowledging updates");
        check($store->revision($id)===$r,"$case: no approval or revision change");
        check((int)$db->query("SELECT IS_FREE_LOCK('telegram_announcements')")->fetch_row()[0]===1,"$case: released editor lock");
        if (in_array($case,['status','button','reply','new owner first','enable'],true)) {
            $poll();
            $poll();
            $recipient=$case==='enable'?$owner:$next;
            check(count($sent)===1 && $sent[0][0]==='sendMessage' && $sent[0][1]['chat_id']===$recipient
                && str_contains($sent[0][1]['text'],'Private title'),"$case: only current owner receives status once after refresh");
            check($store->pollingOffset($bot)===43 && $store->revision($id)===$r,"$case: both updates consumed, former owner ignored");
        }
    } finally {
        $db->rollback();
        ConfigManager::getInstance()->flushCache();
    }
}
it_done();
