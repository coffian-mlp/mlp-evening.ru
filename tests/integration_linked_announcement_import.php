<?php
use Domain\AnnouncementStore;
use Domain\AnnouncementSchedule;
use LLM\AnnouncementContent;
require_once __DIR__.'/integration_helpers.php';
if ((it_config()['db']['host']??'')!=='db') it_skip('isolated Docker required');
$db=it_require_db();
$store=new AnnouncementStore($db);
if (($argv[1]??'')==='worker') {
    $content=new class extends AnnouncementContent {
        public function facts(array $occurrence,int $now): ?array {
            static $first=true;
            if ($first) {
                $first=false;
                echo "locked\n";
                if (trim(fgets(STDIN))!=='resume') throw new RuntimeException('test barrier');
            }
            return parent::facts($occurrence,$now);
        }
        public function generateText(array $facts,string $kind,int $number,string $feedback='',?string $previous=null): ?string {return 'Generated';}
        public function generateImage(array $facts,string $kind,string $caption,string $feedback=''): ?string {throw new LogicException('Unexpected generation');}
        public function editorText(string $fallback): string {return $fallback;}
    };
    $telegram=new Social\TelegramBotClient('123456:'.str_repeat('x',35),static function(){throw new LogicException('Unexpected transport');});
    (new LLM\AnnouncementWorker($store,$telegram,$content,42,'@fixture537',(int)$argv[2],187))->tick((int)$argv[3]);
    exit;
}
if ($store->listing()) it_skip('isolated empty announcement queue required');
$manifest=tempnam(sys_get_temp_dir(),'mlp537');
$settings=AnnouncementSchedule::defaults()+['announcements_next_number'=>'187','announcements_counter'=>'186','lyra_bot_polling_external'=>'1'];
$before=[];
$process=static function(array $args) {
    $p=proc_open([PHP_BINARY,...$args],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    return [$p,$pipes];
};
$finish=static function(array $child): array {
    [$p,$pipes]=$child;
    fclose($pipes[0]);
    $out=stream_get_contents($pipes[1]);
    $err=stream_get_contents($pipes[2]);
    foreach ([1,2] as $i) fclose($pipes[$i]);
    check($err==='','child process without diagnostics');
    return [proc_close($p),$out];
};
$import=static function(array $rows,bool $apply=false) use ($manifest,$process) {
    file_put_contents($manifest,json_encode($rows,JSON_THROW_ON_ERROR));
    return $process([dirname(__DIR__).'/import_announcements.php','--file',$manifest,$apply?'--apply':'--dry-run']);
};
try {
    $start=strtotime('+4 days 16:00 UTC');
    $skipped=Domain\EventManager::recurrenceDate($start+604800);
    $db->execute_query('INSERT INTO events(title,start_time,duration_minutes,is_recurring,recurrence_rule,use_playlist,recurrence_skip_dates)
        VALUES("Linked import",?,120,1,"weekly",1,?)',[gmdate('Y-m-d H:i:s',$start),json_encode([$skipped])]);
    $event=(int)$db->insert_id;
    $run=$event.'_'.$start;
    $settings['announcements_event_id']=(string)$event;
    foreach ($settings+['announcements_heartbeat'=>''] as $key=>$value) {
        $before[$key]=$db->execute_query('SELECT value FROM site_options WHERE key_name=?',[$key])->fetch_row()[0]??null;
        if (isset($settings[$key])) $store->setOption($key,$value);
    }
    $db->execute_query('INSERT INTO playlist_snapshots(created_at,payload_json,origin) VALUES(UTC_TIMESTAMP(),?,"admin")',
        [json_encode([['ids'=>[1],'titles'=>['Test'],'length'=>1]])]);
    $sid=(int)$db->insert_id;
    $db->execute_query('INSERT INTO playlist_occurrences(run_id,event_id,start_at,end_at,snapshot_id,state,metadata_json) VALUES(?,?,?,?,?,"pending","{}")',
        [$run,$event,gmdate('Y-m-d H:i:s',$start),gmdate('Y-m-d H:i:s',$start+7200),$sid]);
    $batch=[['text'=>'Программа','event'=>$run]];
    [$code,$out]=$finish($import($batch));
    check($code===0 && json_decode($out,true)['status']==='dry-run' && !$store->listing() && $store->nextNumber()===187,'read-only linked import');
    $worker=$process([__FILE__,'worker',$event,$start-259200]);
    if (trim(fgets($worker[1][1]))!=='locked') throw new RuntimeException('Worker did not acquire lock');
    $child=$import($batch,true);
    usleep(150000);
    check(proc_get_status($child[0])['running'] && !$store->listing(),'concurrent importer waits for preparation under worker lock');
    fwrite($worker[1][0],"resume\n");
    check($finish($worker)[0]===0,'worker finished automatic preparation');
    [$code,$out]=$finish($child);
    $posts=array_column($store->listing(),null,'kind');
    check($code===0 && json_decode($out,true)['created']===1 && count($posts)===2 && $store->nextNumber()===188,'one campaign, one number, both roles');
    check($posts['main']['caption']==="#187\n\nПрограмма" && !$posts['main']['approved_at'] && $posts['main']['version']==2
        && $db->query('SELECT COUNT(*) FROM telegram_announcement_revisions WHERE state<>"superseded"')->fetch_row()[0]==2,
        'only one current revision per role, old automatic draft superseded');
    [$code,$out]=$finish($import($batch,true));
    check($code===0 && json_decode($out,true)['skipped']===1,'idempotent linked import');
    $later=['text'=>'Скоро','event'=>$event.'_'.($start+2*604800),'role'=>'reminder'];
    [$code]=$finish($import([$later,['text'=>'Пропуск','event'=>$event.'_'.($start+604800)]],true));
    check($code!==0 && $store->nextNumber()===188 && count($store->listing())===2,'invalid skipped date rolls back entire batch including counter');
    [$code]=$finish($import([$later],true));
    check($code===0 && $store->nextNumber()===189 && $store->listing()[0]['caption']==="Notificatio CLXXXVIII\n\nСкоро",'skip date does not consume a number');
} finally {
    if (isset($event)) {
        $db->execute_query('DELETE r,p,c FROM telegram_announcement_campaigns c LEFT JOIN telegram_announcement_posts p ON p.campaign_id=c.id
            LEFT JOIN telegram_announcement_revisions r ON r.post_id=p.id WHERE SUBSTRING_INDEX(c.run_id,"_",1)=?',[(string)$event]);
        $db->execute_query('DELETE FROM playlist_occurrences WHERE event_id=?',[$event]);
        if (isset($sid)) $db->execute_query('DELETE FROM playlist_snapshots WHERE id=?',[$sid]);
        $db->execute_query('DELETE FROM events WHERE id=?',[$event]);
    }
    foreach ($before as $key=>$value) {
        if ($value===null) $db->execute_query('DELETE FROM site_options WHERE key_name=?',[$key]);
        else $store->setOption($key,$value);
    }
    unlink($manifest);
}
it_done();
