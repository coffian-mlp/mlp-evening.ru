<?php
require_once __DIR__.'/integration_helpers.php';

use Domain\AnnouncementDashboard;
use Domain\AnnouncementStore;
use Domain\ManualAnnouncement;
use LLM\AnnouncementContent;
use LLM\AnnouncementWorker;

if ((it_config()['db']['host']??'')!=='db') it_skip('isolated Docker database required');
it_require_db()->close();
$db=Infra\Database::getInstance()->getConnection();
if ($db->query('SELECT id FROM telegram_announcement_campaigns LIMIT 1')->num_rows) it_skip('requires an empty announcement fixture');
$store=new AnnouncementStore($db);
$now=(int)(ceil(time()/60)*60);
$due=$now+7200;
$moscow=static fn(int $ts)=>(new DateTimeImmutable('@'.$ts))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('Y-m-d\TH:i');
$form=['due_at'=>$moscow($due),'text_mode'=>'manual','caption'=>"  Первая строка\nВторая 📝  ",'image_mode'=>'none'];
$dir=dirname(__DIR__).'/upload/lyra';
$madeDir=!is_dir($dir);
if ($madeDir) mkdir($dir,0755,true);
$image='/upload/lyra/manual_'.bin2hex(random_bytes(8)).'.jpg';
file_put_contents(dirname(__DIR__).$image,'fixture');
$log=sys_get_temp_dir().'/manual_'.bin2hex(random_bytes(8)).'.log';
$journal=new Infra\AnnouncementLog($log);
$content=new class extends AnnouncementContent {
    public int $calls=0;
    public function facts(array $occurrence,int $now): ?array { throw new LogicException('Unexpected calendar access'); }
    public function editorText(string $fallback): string { return $fallback; }
    public function generateText(array $facts,string $kind,int $number,string $feedback='',?string $previous=null): ?string {
        $this->calls++;
        return $facts['text_prompt']==='fail'?null:'Текст '.$feedback;
    }
    public function generateImage(array $facts,string $kind,string $caption,string $feedback=''): ?string {
        $this->calls++;
        return null;
    }
};
$owner=123456;
$channel='@manual_fixture';
$calls=[];
$timeout=null;
$telegram=new Social\TelegramBotClient('123456:'.str_repeat('a',35),static function($method,$params) use (&$calls,&$timeout) {
    $calls[]=[$method,$params];
    if ($params['chat_id']===$timeout && ($timeout!==123456 || isset($params['reply_markup']))) return ['errno'=>28,'request_started'=>true];
    return ['status'=>200,'body'=>json_encode(['ok'=>true,'result'=>['message_id'=>count($calls)]])];
});
$worker=new AnnouncementWorker($store,$telegram,$content,$owner,$channel,0,187,null,$journal);
$sent=static function() use (&$calls,$channel) {return array_values(array_filter($calls,static fn($call)=>$call[1]['chat_id']===$channel));};
$message=['from'=>['id'=>$owner],'chat'=>['type'=>'private','id'=>$owner]];
$reject=static function(callable $work,string $label) {
    try {$work();check(false,$label);} catch (InvalidArgumentException|RuntimeException $e) {check(true,$label);}
};
$db->begin_transaction();
try {
    $store->setOption('lyra_bot_polling_external','1');
    $store->setOption('announcements_next_number','187');
    foreach (['none'=>4096,'upload'=>1024,'generate'=>1024] as $mode=>$limit) {
        $end=str_repeat('а',$limit-2).'🌟';
        check(ManualAnnouncement::validCaption($end,$mode) && !ManualAnnouncement::validCaption($end.'а',$mode),$mode.' UTF-16 boundary');
    }
    foreach ([['caption'=>" \n "],['caption'=>"\xff"],['due_at'=>'2027-02-29T20:00'],['expires_at'=>$form['due_at']],['image_mode'=>'upload'],['text_mode'=>'generate'],['text_mode'=>[]]] as $bad) {
        $reject(fn()=>ManualAnnouncement::parse($bad+$form,42),'invalid input rejected');
    }
    $reject(fn()=>$store->saveManual(ManualAnnouncement::parse(['text_mode'=>'generate','text_prompt'=>'topic']+$form,42),true),'incomplete draft cannot be scheduled');
    check(!$store->listing(),'failed scheduling leaves no rows');
    foreach (['none'=>'sendMessage','upload'=>'sendPhoto'] as $mode=>$method) {
        $parsed=ManualAnnouncement::parse(['image_mode'=>$mode]+$form,42,null,$mode==='upload'?$image:null);
        $id=$store->saveManual($parsed);
        $r=$store->revision($id);
        check($r['kind']==='manual' && $r['stream_number']===null && preg_match('/^manual:[a-f0-9]{16}$/D',$r['run_id']),'independent manual identity');
        check($r['due_at']===gmdate('Y-m-d H:i:s',$due) && $r['expires_at']===gmdate('Y-m-d H:i:s',$due+86400),'Moscow to UTC and 24h default');
        check($r['caption']===$form['caption'] && $r['state']==='preview_pending' && !$r['approved_at'],'verbatim draft');
        check($store->action($id,$r['nonce'],'approve')==='unavailable','Telegram approval requires delivered preview');
        $before=count($sent());
        $worker->tick($now);
        $r=$store->revision($id);
        [$used,$preview]=$calls[$r['preview_photo_id']-1];
        check($used===$method && $preview['chat_id']===$owner && ($preview['caption']??$preview['text'])===$form['caption'],'private preview matches post');
        check(!str_contains(json_encode($preview['reply_markup']),'ask_'),'no regeneration for manual content');
        $status=$worker->handleIncoming(['message'=>['text'=>'/status']+$message],$now);
        check(str_contains($status,'Первая строка') && !str_contains($status,'Вторая'),'status uses first line');
        $worker->handleIncoming(['message'=>['text'=>'заново','reply_to_message'=>['message_id'=>$r['preview_photo_id']]]+$message],$now);
        check($store->action($id,$r['nonce'],'both','',null,true)==='unavailable','forged regeneration refused');
        $worker->tick($due);
        check(count($sent())===$before && $store->revision($id)['state']==='pending','no publication before consent');
        $callback=['callback_query'=>['from'=>$message['from'],'message'=>['message_id'=>$r['preview_photo_id']]+$message,'data'=>'ann:'.$id.':'.$r['nonce'].':approve']];
        $worker->handleIncoming($callback,$due);
        $worker->tick($due);
        $worker->tick($due+60);
        [$used,$post]=$sent()[$before];
        check(count($sent())===$before+1 && $used===$method && !isset($post['reply_markup']) && ($post['caption']??$post['text'])===$form['caption'],'approved publication exactly once');
        check($store->revision($id)['state']==='published','published revision terminal');
        $reject(fn()=>$store->saveManual($parsed,false,$id,$r['nonce']),'published revision cannot be changed');

        $id=$store->saveManual($parsed,true);
        $worker->tick($now);
        check($store->revision($id)['state']==='approved' && $store->revision($id)['preview_photo_id'],'scheduled in dashboard still previewed');
        $before=count($sent());
        $timeout=$channel;
        $worker->tick($due);
        $timeout=null;
        $worker->handleIncoming(['message'=>['text'=>'/retry '.$id]+$message],$due+30);
        $worker->tick($due+600);
        check(count($sent())===$before+1 && $store->revision($id)['state']==='uncertain',$method.' ambiguous publication never retried');
        $reject(fn()=>$store->saveManual($parsed,false,$id,$store->revision($id)['nonce']),'uncertain publication frozen');
        $id=$store->saveManual($parsed);
        $timeout=$owner;
        $worker->tick($now);
        $timeout=null;
        $count=count($calls);
        $worker->tick($now+601);
        check($store->revision($id)['state']==='uncertain' && count($calls)===$count,$method.' ambiguous preview never retried');
    }
    $crash=$store->saveManual(ManualAnnouncement::parse($form,42),true);
    $store->change($crash,'approved','preview_sending');
    $store->recover();
    $worker->handleIncoming(['message'=>['text'=>'/sent '.$crash.' 123']+$message],$now);
    check($store->revision($crash)['state']==='uncertain' && !$store->revision($crash)['approved_at'],'interrupted private send cannot be confirmed as channel delivery');
    $worker->handleIncoming(['message'=>['text'=>'/retry '.$crash]+$message],$now);
    $retried=$store->revision((int)$store->revision($crash)['current_revision']);
    check($retried['state']==='preview_pending' && $retried['caption']===$form['caption'] && !$retried['approved_at'],'explicit retry reuses author text but not approval');
    $store->action((int)$retried['id'],$retried['nonce'],'cancel','',null,true);
    check(!$content->calls,'manual posts never generated');
    check((new ReflectionMethod(AnnouncementContent::class,'firstPublication'))->invoke(new AnnouncementContent()),'ordinary debut still pending');
    $rows=$journal->recent(100,false);
    check($rows[0]['kind']==='manual' && !isset($rows[0]['stream_number']) && !str_contains(json_encode($rows,JSON_UNESCAPED_UNICODE),'Первая строка'),'journal has kind but no text or number');
    $id=$store->saveManual(ManualAnnouncement::parse($form,42),true);
    $baseline=$store->revision($id);
    $db->query("INSERT INTO events(title,description,start_time,duration_minutes,is_recurring,recurrence_rule,use_playlist,generate_new_playlist) VALUES('it_manual535','fixture',DATE_ADD(UTC_TIMESTAMP(),INTERVAL 6 DAY),240,1,'weekly',1,0)");
    $event=(int)$db->insert_id;
    Domain\AnnouncementSettings::save(['announcements_enabled'=>'0','announcements_event_id'=>(string)$event]);
    $reject(fn()=>Domain\AnnouncementSettings::save(['announcements_channel'=>'@other535']),'active manual drafts lock Telegram destination');
    $db->query("UPDATE events SET title='modified',use_playlist=0 WHERE id=$event");
    $db->query("DELETE FROM events WHERE id=$event");
    Domain\AnnouncementSettings::save(['announcements_enabled'=>'0','announcements_event_id'=>'0','announcements_main_days'=>'1']);
    $store->eraseChatEvidence([42]);
    check($baseline===$store->revision($id) && $store->nextNumber()===187,'event changes, deletion, rescheduling and chat erasure leave manual posts and number alone');
    foreach ([['caption'=>'0'],['due_at'=>$moscow($due+120)],['image_mode'=>'upload']] as $delta) {
        $r=$store->revision($id);
        $parsed=ManualAnnouncement::parse($delta+$form,42,$r,isset($delta['image_mode'])?$image:null);
        $reject(fn()=>$store->saveManual($parsed,false,$id,str_repeat('f',16)),'nonce required');
        $next=$store->saveManual($parsed,false,$id,$r['nonce']);
        $new=$store->revision($next);
        check(!$new['approved_at'] && $new['state']==='preview_pending' && $new['version']===$r['version']+1,'edit revokes approval and advances version');
        $reject(fn()=>$store->saveManual($parsed,false,$id,$r['nonce']),'stale concurrent edit rejected');
        check($store->action($id,$r['nonce'],'approve','',null,true)==='stale','old buttons invalid');
        $id=$next;
        check($store->action($id,$new['nonce'],'approve','',null,true)==='approved','new approval accepted');
    }
    $before=count($sent());
    $worker->tick($due+86400);
    check($store->revision($id)['state']==='expired' && count($sent())===$before,'expired post not published');

    foreach ([['text_mode'=>'generate','text_prompt'=>'fail'],['image_mode'=>'generate']] as $generation) {
        $id=$store->saveManual(ManualAnnouncement::parse($generation+$form,42));
        foreach ([0,600,1200] as $step) $worker->tick($now+$step);
        $r=$store->revision($id);
        check($r['state']==='failed' && $r['attempts']===3 && !$r['approved_at'],'generation failure bounded');
        check($store->action($id,$r['nonce'],'approve','',null,true)==='unavailable','missing generated content cannot be approved');
    }
    $id=$store->saveManual(ManualAnnouncement::parse(['text_mode'=>'generate','text_prompt'=>'topic']+$form,42));
    $worker->tick($now);
    $worker->tick($now+60);
    $r=$store->revision($id);
    $buttons=json_encode(AnnouncementWorker::keyboard($r));
    check($r['state']==='pending' && str_contains($buttons,'ask_text') && !str_contains($buttons,'ask_image'),'generated text without photo has text feedback only');
    $worker->handleIncoming(['message'=>['text'=>'правка','reply_to_message'=>['message_id'=>$r['preview_photo_id']]]+$message],$now+120);
    $worker->tick($now+120);
    $latest=$store->revision((int)$store->revision($id)['current_revision']);
    check($latest['caption']==='Текст правка' && !$latest['approved_at'],'feedback creates new draft');
    AnnouncementDashboard::execute(['operation'=>'cancel','revision_id'=>(string)$latest['id'],'nonce'=>$latest['nonce']]);
    check($store->revision((int)$latest['id'])['state']==='cancelled','dashboard cancellation independent of schedule');
    // A change to the weekly event makes the main deadline later than the reminder.
    $start=gmdate('Y-m-d H:i:s',$due+86400);
    $db->execute_query("INSERT INTO events(title,description,start_time,duration_minutes,is_recurring,recurrence_rule,use_playlist,generate_new_playlist) VALUES('it535_invalid','fixture',?,240,1,'weekly',1,0)",[$start]);
    $invalidEvent=(int)$db->insert_id;
    $store->setOption('announcements_main_days','0');
    $store->setOption('announcements_main_time','23:59');
    Infra\ConfigManager::getInstance()->flushCache();
    $independent=$store->saveManual(ManualAnnouncement::parse($form,42),true);
    $mixed=new AnnouncementWorker($store,$telegram,$content,$owner,$channel,$invalidEvent,187,null,$journal);
    $mixed->tick($due);
    check($store->revision($independent)['state']==='published','invalid ordinary schedule cannot block approved manual post');
    check(in_array('worker_failed',array_column($journal->recent(),'event'),true),'invalid ordinary schedule is logged');
    $occurrence=['run_id'=>'it535:1','real_start_time'=>$due+604800,'use_playlist'=>1,'is_recurring'=>1,'recurrence_rule'=>'weekly'];
    $facts=['occurrence'=>$occurrence,'snapshot'=>['id'=>1,'stories'=>[]]];
    $schedule=Domain\AnnouncementSchedule::calculate($occurrence);
    $campaign=$store->ensure($facts,hash('sha256','first'),$schedule,1);
    $facts['snapshot']['id']=2;
    $store->ensure($facts,hash('sha256','second'),$schedule,1);
    check((int)$db->query("SELECT stream_number FROM telegram_announcement_campaigns WHERE id=$campaign")->fetch_row()[0]===187 && $store->nextNumber()===188,'first ordinary campaign consumes 187 after manual drafts');
    check($store->revision($id)['current_revision']===$latest['id'],'playlist replacement does not revise manual post');
    $first=$store->saveManual(ManualAnnouncement::parse($form,42));
    for ($i=1;$i<=60;$i++) $store->saveManual(ManualAnnouncement::parse(['due_at'=>$moscow($due+60*$i)]+$form,42));
    $listing=$store->listing();
    check(in_array($first,array_column($listing,'id')),'large imports keep earlier active posts accessible');
} finally {
    $db->rollback();
    Infra\ConfigManager::getInstance()->flushCache();
    foreach ([dirname(__DIR__).$image,$log,$log.'.lock'] as $file) if (is_file($file)) unlink($file);
    if ($madeDir) rmdir($dir);
}
it_done();
