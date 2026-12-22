<?php
require_once dirname(__DIR__).'/integration_helpers.php';
if (PHP_SAPI!=='cli' || !is_file('/.dockerenv') || (it_config()['db']['host']??'')!=='db') throw new RuntimeException('Isolated Docker required');
$db=it_require_db();
$store=new Domain\AnnouncementStore($db);
$mode=$argv[1]??'';
if ($mode==='setup') {
    if ($store->listing() || $db->query('SELECT id FROM events WHERE title="MLP-537 Вечерний показ"')->num_rows) throw new RuntimeException('Expected empty fixture');
    $start=strtotime('+5 days 16:00 UTC');
    $db->execute_query('INSERT INTO events(title,start_time,duration_minutes,is_recurring,recurrence_rule,use_playlist)
        VALUES("MLP-537 Вечерний показ",?,120,1,"weekly",1)',[gmdate('Y-m-d H:i:s',$start)]);
    $id=(int)$db->insert_id;
    foreach (Domain\AnnouncementSchedule::defaults()+['announcements_enabled'=>'0','announcements_counter'=>'186',
        'announcements_next_number'=>'187','announcements_event_id'=>(string)$id] as $key=>$value) $store->setOption($key,$value);
    exit;
}
$row=$db->query('SELECT id FROM events WHERE title="MLP-537 Вечерний показ"')->fetch_assoc();
if (!$row || $store->option('announcements_event_id')!==(string)$row['id']) throw new RuntimeException('Fixture missing');
$id=(int)$row['id'];
if ($mode==='cleanup') {
    $db->execute_query('DELETE r,p,c FROM telegram_announcement_campaigns c LEFT JOIN telegram_announcement_posts p ON p.campaign_id=c.id
        LEFT JOIN telegram_announcement_revisions r ON r.post_id=p.id WHERE SUBSTRING_INDEX(c.run_id,"_",1)=?',[(string)$id]);
    $db->execute_query('DELETE FROM events WHERE id=?',[$id]);
    exit;
}
if (!in_array($mode,['pending','approved','published'],true)) throw new RuntimeException('Invalid state');
$entries=Domain\AnnouncementEvents::upcoming($store,Domain\AnnouncementSettings::values(),time());
$entry=reset($entries);
$facts=['occurrence'=>$entry['event'],'snapshot'=>['id'=>1,'stories'=>[['titles'=>['Fixture']]]]];
$campaign=$store->ensure($facts,LLM\AnnouncementContent::fingerprint($facts),$entry['schedule'],187);
$db->execute_query('UPDATE telegram_announcement_revisions r JOIN telegram_announcement_posts p ON p.current_revision=r.id
    SET r.caption=?,r.state=?,r.approved_at=IF(?="approved",UTC_TIMESTAMP(),NULL) WHERE p.campaign_id=? AND p.kind="main"',
    ["#187\n\nИсходный текст",$mode,$mode,$campaign]);
