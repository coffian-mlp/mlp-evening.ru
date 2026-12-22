<?php
namespace Domain;

use LLM\AnnouncementContent;

/** The editor, import and worker use the same ordered calendar of weekly occurrences. */
final class AnnouncementEvents
{
    public static function upcoming(AnnouncementStore $store, array $settings, int $now, int $days=21, ?array $campaigns=null): array
    {
        $id=(int)$settings['announcements_event_id'];
        if (!$id) return [];
        $campaigns??=$store->eventCampaigns($id,$now);
        $next=$store->nextNumber();
        $result=[];
        $raw=array_filter((new EventManager())->getAllRaw(),static fn($e)=>(int)$e['id']===$id);
        foreach (EventManager::expandOccurrences($raw,$days,$now) as $event) {
            $start=(int)$event['real_start_time'];
            if ($start<=$now || $start>=$now+$days*86400) continue;
            $schedule=AnnouncementSchedule::calculate($event,$settings);
            if (!$schedule) continue;
            // The run key includes the hour. Match clock changes before allocating another number.
            // A skipped weekly slot must never be transferred to the following week.
            $run=$event['run_id'];
            $old=$campaigns[$run]??null;
            if (!$old) {
                foreach ($campaigns as $candidate) {
                    $before=strtotime($candidate['start_at'].' UTC');
                    $anchor=strtotime(($candidate['facts']['occurrence']['start_time']??$candidate['start_at']).' UTC');
                    $shift=strtotime($event['start_time'].' UTC')-$anchor;
                    if (EventManager::recurrenceDate($before)===EventManager::recurrenceDate($start)
                        || (abs($shift)<86400 && $start===$before+$shift)) {
                        $old=$candidate;
                        break;
                    }
                }
            }
            $number=$old?(int)$old['stream_number']:$next++;
            $result[$run]=compact('event','schedule','number','old');
        }
        return $result;
    }

    /** A future occurrence may not have a playlist yet. Never feed this placeholder to automatic writing. */
    public static function source(AnnouncementContent $content, array $event, int $now): ?array
    {
        $facts=$content->facts($event,$now);
        if ($facts) return $facts;
        foreach ((new EpisodeManager())->getOccurrences() as $row) {
            if ($row['run_id']===$event['run_id'] && $row['state']==='cancelled') return null;
        }
        return self::reservation($event);
    }

    public static function reservation(array $event): array
    {
        return ['occurrence'=>$event,'snapshot'=>['id'=>0,'stories'=>[]],'reserved'=>true];
    }

    public static function times(array $entry, string $role): array
    {
        $schedule=$entry['schedule'];
        return ['due_at'=>$schedule[$role.'_at'],
            'expires_at'=>$role==='main'?$schedule['reminder_at']:$entry['event']['real_start_time']];
    }

    public static function local(int $time): string
    {
        return (new \DateTimeImmutable('@'.$time))->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('Y-m-d\TH:i');
    }

    /** Called under telegram_announcements. A dry run only reads the same calendar and revision. */
    public static function save(AnnouncementStore $store, array $input, int $author, ?array $current, ?string $path,
        bool $approve=false, ?string $importKey=null, bool $dryRun=false): int
    {
        $run=$input['event']??'';
        $role=$input['role']??'main';
        if (!is_string($run) || !in_array($role,['main','reminder'],true)
            || ($current && ($current['run_id']!==$run || $current['kind']!==$role))) {
            throw new \InvalidArgumentException('Проверь событие и роль поста.');
        }
        $now=time();
        $entries=self::upcoming($store,AnnouncementSettings::values(),$now);
        $entry=$entries[$run]??null;
        if (!$entry || $entry['number']>3999 || ($entry['old'] && $entry['old']['run_id']!==$run)
            || (isset($input['number']) && (string)$entry['number']!==$input['number'])) {
            throw new \InvalidArgumentException('Событие или номер изменились. Обнови список вечерков.');
        }
        $old=$entry['old'];
        if ($importKey && isset($old['facts']['imports'][$importKey])) return 0;
        $previous=$old['posts'][$role]??null;
        if ($previous) {
            $reason=self::blockedReason($previous['state']);
            if ($reason) throw new \InvalidArgumentException($reason);
            if (!$current && isset($old['facts']['manual_roles'][$role])) {
                throw new \InvalidArgumentException('Уже есть ручной пост этой роли. Открой его в списке.');
            }
            if ($previous['state']==='approved' && (!$current || !ManualAnnouncement::isManual($current))
                && ($input['confirm_replace']??null)!==$previous['nonce']) {
                throw new \InvalidArgumentException('Подтверди замену одобренного поста этой версии.');
            }
        }
        $facts=self::source(new AnnouncementContent(),$entry['event'],$now);
        if (!$facts) throw new \InvalidArgumentException('Показ отменён.');
        if ($approve && $previous && (!hash_equals($old['fingerprint'],AnnouncementContent::fingerprint($facts))
            || ($old['facts']['playlist_revision']??null)!==($facts['playlist_revision']??null))) {
            throw new \InvalidArgumentException('Программа изменилась. Сохрани черновик и проверь текст перед одобрением.');
        }
        $overrides=[];
        foreach (self::times($entry,$role) as $key=>$time) {
            $local=self::local($time);
            if (($input[$key]??'')==='') $input[$key]=$local;
            if ($input[$key]!==$local) $overrides[$key]=true;
        }
        $parsed=ManualAnnouncement::parse($input,$author,$current,$path);
        $parsed['facts']['overrides']=$overrides;
        $prefix=ManualAnnouncement::prefix($role,$entry['number']);
        if ($parsed['caption']!==null) {
            $parsed['caption']=$prefix.$parsed['caption'];
            if (!ManualAnnouncement::validCaption($parsed['caption'],$parsed['facts']['image_mode'])) {
                throw new \InvalidArgumentException('Сократи текст. Номер и пустая строка входят в лимит Telegram.');
            }
        }
        if ($dryRun) return 0;
        return $store->saveLinked($entries,$run,$role,$facts,$parsed,$approve,$current,$importKey);
    }

    public static function blockedReason(string $state): string
    {
        return match ($state) {
            'published'=>'Пост уже опубликован. Заменить его нельзя.',
            'sending','preview_sending','controls_sending'=>'Пост уже отправляется. Дождись результата.',
            'uncertain'=>'Доставка не подтверждена. Проверь Telegram.',
            'expired'=>'Срок публикации истёк.',
            default=>'',
        };
    }
}
