<?php
use Domain\AnnouncementDashboard;
use Domain\AnnouncementEvents;
use Domain\AnnouncementSchedule;
use Domain\AnnouncementSettings;
use Domain\AnnouncementStore;
use Domain\ManualAnnouncement;
use Infra\ConfigManager;
use LLM\AnnouncementContent;

require_once __DIR__.'/integration_helpers.php';
if ((it_config()['db']['host']??'')!=='db') it_skip('isolated Docker required');
it_require_db()->close();
$db=Infra\Database::getInstance()->getConnection();
$store=new AnnouncementStore($db);
if ($store->active()) it_skip('requires isolated announcement queue');
$db->begin_transaction();
$log=sys_get_temp_dir().'/linked_'.bin2hex(random_bytes(8)).'.log';
try {
    $now=time();
    $start=strtotime('+5 days 16:00 UTC');
    $date=gmdate('Y-m-d H:i:s',$start);
    $db->execute_query('INSERT INTO events(title,start_time,duration_minutes,is_recurring,recurrence_rule,use_playlist)
        VALUES("Linked fixture",?,120,1,"weekly",1)',[$date]);
    $eventId=(int)$db->insert_id;
    $run=$eventId.'_'.$start;
    $later=$eventId.'_'.($start+14*86400);
    $config=ConfigManager::getInstance();
    foreach (AnnouncementSchedule::defaults()+['announcements_next_number'=>'187','announcements_event_id'=>(string)$eventId,
        'lyra_bot_polling_external'=>'1'] as $key=>$value) $config->setOption($key,$value);
    $number=$store->nextNumber();
    $input=['operation'=>'manual_save','event'=>$run,'role'=>'main','caption'=>'Смотрим вместе!','text_mode'=>'manual','image_mode'=>'none'];
    $save=static fn(array $fields=[])=>AnnouncementDashboard::execute($fields+$input,null,21);
    $find=static function(string $key,string $kind='main') use ($store) {
        foreach ($store->listing() as $r) if ($r['run_id']===$key && $r['kind']===$kind) return $r;
        return null;
    };
    $reject=static function(array $fields, string $message) use ($save) {
        try { $save($fields); check(false,$message); }
        catch (InvalidArgumentException|RuntimeException $e) { if ($e instanceof mysqli_sql_exception) throw $e; check(true,$message); }
    };
    $options=static fn()=>AnnouncementEvents::upcoming($store,AnnouncementSettings::values(),time());
    check(array_column($options(),'number')===[$number,$number+1,$number+2] && $store->nextNumber()===$number,'preview does not allocate numbers');
    $reject(['event'=>'other'],'reject foreign occurrence');
    $reject(['role'=>'manual'],'reject unknown role');
    $reject(['image_mode'=>'generate','caption'=>str_repeat('x',1017).'🌙'],'UTF-16 limit includes prefix and blank line');
    $reject(['caption'=>str_repeat('x',4091)],'4096 includes prefix');
    $save(['event'=>$later,'role'=>'reminder']);
    $last=$find($later,'reminder');
    check((int)$last['stream_number']===$number+2 && $last['caption']==="Notificatio CLXXXIX\n\nСмотрим вместе!",'binding two weeks ahead reserves earlier numbers in order');
    check(!$find($run) && !$find($later) && $store->nextNumber()===$number+3,'reservations have no premature automatic posts');
    $save(['operation'=>'manual_schedule']);
    $r=$find($run);
    check((int)$r['stream_number']===$number && $r['state']==='approved' && $r['caption']==="#187\n\nСмотрим вместе!",'early scheduled text without playlist uses reserved number');
    check(strtotime($r['due_at'].' UTC')===$start-172800 && strtotime($r['expires_at'].' UTC')===$start-10800,'default window of main role');
    $calls=[];
    $telegram=new Social\TelegramBotClient('123456:'.str_repeat('x',35),static function($method,$params) use (&$calls) {
        $calls[]=$params;
        return ['status'=>200,'body'=>json_encode(['ok'=>true,'result'=>['message_id'=>count($calls)]])];
    });
    $content=new class extends AnnouncementContent {
        public array $generated=[];
        public function editorText(string $fallback): string {return $fallback;}
        public function generateText(array $facts,string $kind,int $number,string $feedback='',?string $previous=null): ?string {
            $this->generated[]=$kind;
            return 'Вариант';
        }
        public function generateImage(array $facts,string $kind,string $caption,string $feedback=''): ?string {return null;}
    };
    $worker=new LLM\AnnouncementWorker($store,$telegram,$content,42,'@fixture537',$eventId,$number,null,new Infra\AnnouncementLog($log));
    $worker->tick($now);
    check($calls[0]['text']===$r['caption'] && str_contains($calls[1]['text'],'#187 (main)') && !$content->generated,'numbered owner preview before automatic preparation');
    $status=$worker->handleIncoming(['message'=>['from'=>['id'=>42],'chat'=>['id'=>42,'type'=>'private'],'text'=>'/status']],$now);
    check(str_contains($status,'#187 main') && str_contains($status,'#189 reminder'),'status reports both role and number');
    $bind=static function(int $time) use ($db,$eventId) {
        $db->execute_query('INSERT INTO playlist_snapshots(created_at,payload_json,origin) VALUES(UTC_TIMESTAMP(),?,"admin")',
            [json_encode([['ids'=>[1],'titles'=>['Fixture episode'],'length'=>1]])]);
        $sid=(int)$db->insert_id;
        $db->execute_query('INSERT INTO playlist_occurrences(run_id,event_id,start_at,end_at,snapshot_id,state,metadata_json) VALUES(?,?,?,?,?,"pending","{}")',
            [$eventId.'_'.$time,$eventId,gmdate('Y-m-d H:i:s',$time),gmdate('Y-m-d H:i:s',$time+7200),$sid]);
        return $sid;
    };
    $sid=$bind($start);
    $worker->tick($now+1);
    $updated=$find($run);
    check(!$updated['approved_at'] && $updated['caption']===$r['caption'] && !$find($run,'reminder'),'playlist arrival revokes approval without early automatic generation');
    check(str_contains(implode(' ',array_column($calls,'text')),'Проверь текст'),'owner prompted to check manual text');
    $worker->tick($start-259200);
    check($find($run,'reminder')['state']==='image_pending' && $content->generated===['reminder'] && $find($run)['id']===$updated['id'],'only missing automatic role generated in time');
    $other=$find($run,'reminder');
    $save(['role'=>'reminder','operation'=>'manual_schedule','due_at'=>gmdate('Y-m-d\TH:i',$start-3600+10800)]);
    $manual=$find($run,'reminder');
    check($store->revision($other['id'])['state']==='superseded' && $manual['stream_number']===$r['stream_number'],'replace automatic draft and retain history');
    check($store->action($manual['id'],$manual['nonce'],'both','',null,true)==='unavailable','ordinary regeneration cannot replace author content');
    $store->action($manual['id'],$manual['nonce'],'cancel','',null,true);
    $worker->tick($start-259190);
    check($find($run,'reminder')['state']==='cancelled','cancellation alone does not restore automation');
    $action=static fn($row,$op)=>AnnouncementDashboard::execute(['operation'=>$op,'revision_id'=>(string)$row['id'],'nonce'=>$row['nonce']],null,21);
    $action($manual,'delegate');
    $worker->tick($start-259180);
    $auto=$find($run,'reminder');
    check(!ManualAnnouncement::isManual($auto) && $auto['state']==='image_pending' && strtotime($auto['due_at'].' UTC')===$start-10800,'delegate restores original schedule and generation');
    $store->change($auto['id'],'image_pending','image_generating');
    $store->change($auto['id'],'image_generating','preview_pending',['image_path'=>'/upload/lyra/fixture.jpg']);
    $action($find($run,'reminder'),'approve');
    $reject(['role'=>'reminder'],'approved replacement needs explicit confirmation');
    $reject(['role'=>'reminder','confirm_replace'=>'old'],'stale confirmation refused');
    $save(['role'=>'reminder','confirm_replace'=>$auto['nonce'],'operation'=>'manual_schedule']);
    $new=$find($run,'reminder');
    check(ManualAnnouncement::isManual($new) && $store->revision($auto['id'])['state']==='superseded' && $new['state']==='approved','confirmed replacement');
    foreach (['sending','uncertain','published','preview_sending','controls_sending'] as $state) {
        $store->change($new['id'],'approved',$state);
        $reject(['role'=>'reminder','revision_id'=>(string)$new['id'],'nonce'=>$new['nonce'],'confirm_replace'=>$new['nonce']],$state.' cannot be overwritten');
        $store->change($new['id'],$state,'approved');
    }
    $middle=$eventId.'_'.($start+604800);
    $save(['event'=>$middle,'text_mode'=>'generate','text_prompt'=>'Текст от автора','due_at'=>AnnouncementEvents::local($now)]);
    $worker->tick($now+10);
    $generated=$find($middle);
    check($generated['caption']==="#188\n\nВариант" && $generated['state']==='preview_pending' && end($content->generated)==='manual',
        'explicit writing assignment receives a single server prefix, without weekly constraints');
    $save(['event'=>$middle,'revision_id'=>(string)$generated['id'],'nonce'=>$generated['nonce'],'text_mode'=>'generate',
        'text_prompt'=>'Текст от автора','due_at'=>AnnouncementEvents::local($now),'operation'=>'manual_schedule']);
    $worker->tick($now+11);
    $worker->tick($now+12);
    $sent=array_values(array_filter($calls,static fn($c)=>$c['chat_id']==='@fixture537'));
    check(count($sent)===1 && $sent[0]['text']===$generated['caption'] && $find($middle)['state']==='published',
        'approved text-only linked post sends once with the same preview and custom time');
    $main=$find($run);
    $custom=gmdate('Y-m-d\TH:i',$start-86400+10800);
    $image='/upload/lyra/linked_'.bin2hex(random_bytes(6)).'.jpg';
    if (!is_dir(dirname(__DIR__).'/upload/lyra')) mkdir(dirname(__DIR__).'/upload/lyra',0755,true);
    copy(dirname(__DIR__).'/assets/img/bg.jpg',dirname(__DIR__).$image);
    AnnouncementEvents::save($store,['image_mode'=>'upload','due_at'=>$custom]+$input,21,$main,$image,true);
    $main=$find($run);
    check($main['state']==='approved' && $main['image_path']===$image,'linked image is ready for scheduling');
    $db->execute_query('UPDATE playlist_snapshots SET payload_json=? WHERE id=?',[json_encode([['ids'=>[2],'titles'=>['Changed'],'length'=>1]]),$sid]);
    $reject(['revision_id'=>(string)$main['id'],'nonce'=>$main['nonce'],'operation'=>'manual_schedule','due_at'=>$custom],
        'stale form cannot reapprove after playlist changes before worker tick');
    $worker->tick($now+2);
    $main2=$find($run);
    check(!$main2['approved_at'] && $main2['caption']===$main['caption'] && $main2['image_path']===$image && ManualAnnouncement::ready($main2),'playlist change retains text and image, revokes approval');
    $action($main2,'approve');
    $snapshot=(new Domain\EpisodeManager())->getSnapshot($sid);
    $db->execute_query('UPDATE playlist_occurrences SET metadata_json=? WHERE run_id=?',
        [json_encode(['playlist_edited_snapshot_id'=>$sid,'announcement_playlist_snapshot'=>$snapshot]),$run]);
    $db->execute_query('UPDATE playlist_snapshots SET payload_json=? WHERE id=?',[json_encode([['ids'=>[3],'titles'=>['Edited'],'length'=>1]]),$sid]);
    $worker->tick($now+3);
    check(!$find($run)['approved_at'] && $find($run)['image_path']===$image && $find($run)['id']!==$main2['id'],
        'playlist editor freeze for ordinary copy does not hide a real change from linked posts');
    $action($find($run,'reminder'),'approve');
    $held=$find($later,'reminder');
    $store->change($held['id'],$held['state'],'uncertain');
    $moved=$eventId.'_'.($start+3600);
    $db->execute_query('UPDATE events SET start_time=DATE_ADD(start_time,INTERVAL 1 HOUR) WHERE id=?',[$eventId]);
    $bind($start+3600);
    $worker->tick($now+3);
    check(!$find($run) && $find($moved)['due_at']===$main['due_at'] && $find($moved)['stream_number']===$r['stream_number'],'moved occurrence keeps number and custom time');
    check(strtotime($find($moved,'reminder')['due_at'].' UTC')===$start+3600-10800 && !$find($moved,'reminder')['approved_at'],'default due time follows move and approval revoked');
    $heldAfter=$find($eventId.'_'.($start+14*86400+3600),'reminder');
    check($heldAfter['id']===$held['id'] && $heldAfter['state']==='uncertain' && $heldAfter['due_at']===$held['due_at'],
        'uncertain delivery remains frozen when other linked roles follow the changed clock');
    $store->change($held['id'],'uncertain','pending');
    $db->execute_query('UPDATE events SET recurrence_skip_dates=? WHERE id=?',[json_encode([Domain\EventManager::recurrenceDate($start)]),$eventId]);
    $worker->tick($now+4);
    check($find($moved)['state']==='cancelled' && $find($moved,'reminder')['state']==='cancelled','skipped occurrence cancels both roles');
    $db->execute_query('DELETE FROM events WHERE id=?',[$eventId]);
    $worker->tick($now+5);
    check($find($eventId.'_'.($start+14*86400+3600),'reminder')['state']==='cancelled','deleted event cancels future post');
} finally {
    if (isset($image) && is_file(dirname(__DIR__).$image)) unlink(dirname(__DIR__).$image);
    $db->rollback();
    ConfigManager::getInstance()->flushCache();
    foreach ([$log,$log.'.lock'] as $file) if (is_file($file)) unlink($file);
}
it_done();
