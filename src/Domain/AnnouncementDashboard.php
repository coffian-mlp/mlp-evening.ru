<?php
namespace Domain;

use Infra\Database;
use Infra\AnnouncementImage;
use Infra\ConfigManager;
use LLM\AnnouncementContent;

/** Administrator commands share the same lock and revision checks as Telegram. */
final class AnnouncementDashboard
{
    public static function execute(array $post, ?array $image=null, int $authorId=0): string
    {
        $op=$post['operation']??'';
        if (!is_string($op) || !in_array($op,['prepare','delegate','approve','cancel','text','image','both','edit','manual_save','manual_schedule'],true)) throw new \InvalidArgumentException('Неизвестное действие с анонсом.');
        foreach (['revision_id','nonce','feedback','caption','event','role','number','confirm_replace'] as $key) if (isset($post[$key]) && !is_string($post[$key])) throw new \InvalidArgumentException('Некорректный формат запроса.');
        $db=Database::getInstance()->getConnection();
        if (!(int)$db->query("SELECT GET_LOCK('telegram_announcements',5) n")->fetch_assoc()['n']) throw new \RuntimeException('Воркер сейчас обрабатывает анонс. Повтори действие чуть позже.');
        try {
            ConfigManager::getInstance()->flushCache();
            $store=new AnnouncementStore($db);
            if ($op==='prepare') {
                $v=AnnouncementSettings::values();
                if ($v['announcements_enabled']!=='1') throw new \InvalidArgumentException('Сначала включи и настрой анонсы.');
                foreach (AnnouncementEvents::upcoming($store,$v,time()) as $entry) {
                    $event=$entry['event'];
                    $schedule=$entry['schedule'];
                    $facts=(new AnnouncementContent())->facts($event,time());
                    if (!$schedule || !$facts) throw new \RuntimeException('У ближайшего события нет закреплённого плейлиста. Подготовь его в календаре.');
                    $store->ensure($facts,AnnouncementContent::fingerprint($facts),$schedule,(int)$v['announcements_next_number'],true,$entry['old']['run_id']??null);
                    return 'Черновики ближайшего события поставлены в очередь. Готовые посты не перегенерируются повторно.';
                }
                throw new \RuntimeException('Ближайшее событие не найдено. Проверь календарь.');
            }
            $id=$post['revision_id']??''; $nonce=$post['nonce']??'';
            $manual=in_array($op,['manual_save','manual_schedule'],true);
            if ($manual && !isset($post['revision_id']) && !isset($post['nonce'])) {
                return self::saveManual($store,$post,$image,$authorId,null);
            }
            if (!preg_match('/\A[1-9][0-9]{0,17}\z/D',$id) || !preg_match('/\A[a-f0-9]{16}\z/D',$nonce)) throw new \InvalidArgumentException('Некорректная версия поста.');
            $r=$store->revision((int)$id);
            if ($manual) {
                if (!$r || (int)$r['current_revision']!==(int)$id || !hash_equals($r['nonce'],$nonce)) {
                    throw new \RuntimeException('Пост уже изменился. Обнови страницу.');
                }
                return self::saveManual($store,$post,$image,$authorId,$r);
            }
            if ($op!=='cancel' && $r && $r['kind']!=='manual' && (int)$r['current_revision']===(int)$id && hash_equals($r['nonce'],$nonce)) {
                $old=json_decode($r['facts_json'],true,512,JSON_THROW_ON_ERROR);
                $content=new AnnouncementContent();
                if (ManualAnnouncement::isManual($r)) {
                    $events=AnnouncementEvents::upcoming($store,AnnouncementSettings::values(),time());
                    $fresh=isset($events[$r['run_id']]) ? AnnouncementEvents::source($content,$events[$r['run_id']]['event'],time()) : null;
                    if (($old['playlist_revision']??null)!==($fresh['playlist_revision']??null)) $fresh=null;
                } else {
                    $fresh=$content->facts($old['occurrence'],time());
                }
                if (!$fresh || !hash_equals($r['fingerprint'],AnnouncementContent::fingerprint($fresh))) throw new \RuntimeException('Событие или плейлист изменились. Обнови черновики через «Подготовить ближайший вечерок».');
            }
            $status=$op==='edit'?$store->edit((int)$id,$nonce,$post['caption']??''):$store->action((int)$id,$nonce,$op,mb_substr($post['feedback']??'',0,2000),null,true);
            $messages=['delegated'=>'Роль возвращена Лире. Черновик будет подготовлен по расписанию.','approved'=>'Пост одобрен и будет опубликован по расписанию.','cancelled'=>'Пост отменён.','regenerating'=>'Создана новая версия. Предыдущее одобрение снято.','edited'=>'Текст сохранён в новой версии. Для публикации нужно повторное одобрение.'];
            if (!isset($messages[$status])) throw new \RuntimeException(match($status) {'stale'=>'Пост уже изменился. Обнови страницу.','expired'=>'Срок публикации поста истёк.',default=>'Действие недоступно в текущем состоянии поста. Обнови страницу.'});
            return $messages[$status];
        } finally {ConfigManager::getInstance()->flushCache();$db->query("SELECT RELEASE_LOCK('telegram_announcements')");}
    }

    private static function saveManual(AnnouncementStore $store, array $post, ?array $image, int $authorId, ?array $current): string
    {
        if ($authorId<=0) throw new \InvalidArgumentException('Не удалось определить автора.');
        // Multipart form fields use CRLF, while the editor counts LF.
        foreach (['caption','text_prompt','image_prompt'] as $key) {
            if (is_string($post[$key]??null)) $post[$key]=str_replace(["\r\n","\r"],"\n",$post[$key]);
        }
        $approve=$post['operation']==='manual_schedule';
        $path=null;
        if (($post['image_mode']??'')==='upload' && $image!==null && ($image['error']??null)!==UPLOAD_ERR_NO_FILE) {
            $path=AnnouncementImage::upload($image);
        }
        try {
            if (($post['event']??'')!=='') {
                AnnouncementEvents::save($store,$post,$authorId,$current,$path,$approve);
            } else {
                if (($current && $current['kind']!=='manual') || !empty($post['role'])) throw new \InvalidArgumentException('Укажи событие.');
                $parsed=ManualAnnouncement::parse($post,$authorId,$current,$path);
                $store->saveManual($parsed,$approve,$current?(int)$current['id']:null,$post['nonce']??'');
            }
        } catch (\Throwable $error) {
            if ($path!==null) AnnouncementImage::discard($path);
            throw $error;
        }
        return $approve?'Пост одобрен и запланирован.':'Черновик сохранён. Для публикации требуется одобрение.';
    }
}
