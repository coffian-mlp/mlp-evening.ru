<?php
namespace LLM;

use Domain\AnnouncementStore;
use Domain\AnnouncementEvents;
use Domain\ManualAnnouncement;
use Infra\Database;
use Infra\AnnouncementLog;
use Social\TelegramBotClient;
use Social\TelegramBotException;

/** Isolated polling editor; never runs in the realtime chat worker. */
final class AnnouncementWorker
{
    private ?int $explicitNow = null;
    private array $scheduleSettings = [];
    public function __construct(private AnnouncementStore $store, private TelegramBotClient $telegram,
        private AnnouncementContent $content, private int $owner, private string $channel,
        private int $eventId, private int $initialNumber, private ?string $configurationFingerprint = null,
        private AnnouncementLog $journal = new AnnouncementLog()) {}

    public static function ownerUpdate(array $update, int $owner): bool
    {
        $callback = $update['callback_query'] ?? null;
        $msg = $callback['message'] ?? $update['message'] ?? [];
        $sender = $callback['from']['id'] ?? $msg['from']['id'] ?? 0;
        return $owner > 0 && (string)$sender === (string)$owner
            && ($msg['chat']['type'] ?? '') === 'private'
            && (string)($msg['chat']['id'] ?? '') === (string)$owner;
    }

    public static function keyboard(array $r): array
    {
        $button = static fn($text,$action)=>['text'=>$text,'callback_data'=>'ann:'.$r['id'].':'.$r['nonce'].':'.$action];
        $rows=[[$button('Одобрить','approve')]];
        $parts=[];
        if (ManualAnnouncement::canRegenerate($r,'text')) $parts[]=$button('Переделать текст','ask_text');
        if (ManualAnnouncement::canRegenerate($r,'image')) $parts[]=$button('Переделать картинку','ask_image');
        if ($parts) $rows[]=$parts;
        $last=[];
        if (ManualAnnouncement::canRegenerate($r,'both')) $last[]=$button('Переделать оба','ask_both');
        $last[]=$button('Отменить пост','cancel');
        $rows[]=$last;
        return ['inline_keyboard'=>$rows];
    }

    private static function needsPreview(array $r): bool
    {
        return ManualAnnouncement::isManual($r) && $r['state']==='approved' && !$r['preview_photo_id'];
    }

    private function sendPost(array $r, int|string $recipient, ?array $keyboard=null): array
    {
        if ($r['image_path']) return $this->telegram->sendPhoto($recipient,$r['caption'],$r['image_path'],$keyboard);
        $params=['chat_id'=>$recipient,'text'=>$r['caption'],'link_preview_options'=>['is_disabled'=>true]];
        if ($keyboard!==null) $params['reply_markup']=$keyboard;
        return $this->telegram->request('sendMessage',$params);
    }

    public function tick(?int $now = null): void
    {
        $explicitNow = $now;
        $this->explicitNow = $now;
        $now ??= time();
        $db = Database::getInstance()->getConnection();
        if (!(int)$db->query("SELECT GET_LOCK('telegram_announcements',0) AS n")->fetch_assoc()['n']) return;
        try {
            if ($this->configurationFingerprint !== null) {
                \Infra\ConfigManager::getInstance()->flushCache();
                $settings = \Domain\AnnouncementSettings::values();
                if ($settings['announcements_enabled'] !== '1' || !hash_equals($this->configurationFingerprint, \Domain\AnnouncementSettings::fingerprint($settings))) return;
            }
            $this->scheduleSettings=\Domain\AnnouncementSettings::values();
            $this->store->recover();
            $weeklyReady=$this->discoverWeekly($now);
            if ((string)$this->store->option('lyra_bot_polling_external','0') !== '1') {
                try { (new LyraBotPoller($this->store,$this->telegram,$this))->tick($now); }
                catch (\Social\TelegramBotException $error) { $this->journal->record('poll_failed',[],$error); }
            }
            $now = $explicitNow ?? time();
            // Delivery is checked before potentially slow content generation.
            foreach ($this->store->active() as $row) {
                $r = $this->store->revision((int)$row['id']);
                if (!$r || $r['state']==='uncertain') continue;
                if ($now >= strtotime($r['expires_at'].' UTC')) {
                    $this->store->change((int)$r['id'],$r['state'],'expired');
                    continue;
                }
                if (!$weeklyReady && $r['kind']!=='manual') continue;
                if ($r['retry_at'] && strtotime($r['retry_at'].' UTC')>$now) continue;
                if ($r['state']==='approved' && $now >= strtotime($r['due_at'].' UTC')) {
                    if (self::needsPreview($r)) {
                        $this->prepare($r,$explicitNow ?? time());
                        $r=$this->store->revision((int)$r['id']);
                        if (!$r['preview_photo_id'] || $r['state']!=='approved') continue;
                    }
                    $this->publish($r,$explicitNow ?? time());
                }
            }
            // One expensive phase per minute; text and images cannot delay chat replies.
            foreach ($this->store->active() as $row) {
                $r = $this->store->revision((int)$row['id']);
                if (!$r || ($r['retry_at'] && strtotime($r['retry_at'].' UTC')>$now)) continue;
                if (!$weeklyReady && $r['kind']!=='manual') continue;
                if (self::needsPreview($r) || in_array($r['state'],['text_pending','image_pending','preview_pending','controls_pending'],true)) {
                    if ($this->prepare($r,$explicitNow ?? time())) break;
                }
            }
            $this->store->setOption('announcements_heartbeat',gmdate('Y-m-d H:i:s'));
        } finally {
            $db->query("SELECT RELEASE_LOCK('telegram_announcements')");
        }
    }

    /** A broken weekly binding must not stop independent drafts or owner commands. */
    private function discoverWeekly(int $now): bool
    {
        try {
            if ($this->eventId<=0) return true;
            $settings=['announcements_event_id'=>$this->eventId]+$this->scheduleSettings;
            $missing=$this->store->eventCampaigns($this->eventId,$now);
            $entries=AnnouncementEvents::upcoming($this->store,$settings,$now,22,$missing);
            foreach ($entries as $run=>$entry) {
                $old=$entry['old'];
                $due=$now>=$entry['schedule']['prepare_at'];
                $linked=!empty($old['facts']['manual_roles']);
                $moved=$old && $old['run_id']!==$run;
                if (!$due && !$linked && !$moved) {
                    unset($missing[$run]);
                    continue;
                }
                $event=$entry['event'];
                $facts=($linked || $moved) ? AnnouncementEvents::source($this->content,$event,$now) : $this->content->facts($event,$now);
                if (!$facts) continue;
                $this->store->ensure($facts,AnnouncementContent::fingerprint($facts),$entry['schedule'],$this->initialNumber,
                    $due,$old['run_id']??null);
                unset($missing[$old['run_id']??$run]);
            }
            // Including pending previews and already approved posts, well before their send window.
            foreach ($missing as $campaign) {
                if (empty($campaign['facts']['manual_roles']) || strtotime($campaign['start_at'].' UTC')<=$now) continue;
                foreach ($campaign['posts'] as $post) {
                    if (AnnouncementEvents::blockedReason($post['state']) || $post['state']==='cancelled') continue;
                    if ($this->store->change((int)$post['id'],$post['state'],'cancelled',['last_error'=>'source_unavailable'])) {
                        $this->notify('Пост #'.$campaign['stream_number'].' ('.$post['kind'].') отменён. Событие больше недоступно.');
                    }
                }
            }
            return true;
        } catch (\InvalidArgumentException|\RuntimeException|\JsonException $error) {
            if ($error instanceof \mysqli_sql_exception) throw $error;
            $this->journal->record('worker_failed',[],$error);
            return false;
        }
    }

    private function handle(array $update, int $now): string
    {
        $callback = $update['callback_query'] ?? null;
        if ($callback) {
            if (!preg_match('/^ann:(\d+):([a-f0-9]{16}):(approve|ask_text|ask_image|ask_both|cancel)$/D',(string)($callback['data'] ?? ''),$m)) return 'Неизвестная кнопка.';
            $r = $this->store->revision((int)$m[1]);
            $messageId = (int)($callback['message']['message_id'] ?? 0);
            if (!$r || $messageId<=0 || !in_array($messageId,[(int)$r['preview_photo_id'],(int)$r['preview_controls_id']],true)) return 'Эта кнопка не относится к текущему черновику.';
            $status = $this->store->action((int)$m[1],$m[2],$m[3],'',$now);
            return $this->statusText($status,$r);
        }
        $msg = $update['message'];
        $text = trim((string)($msg['text'] ?? ''));
        if ($text==='/start' || $text==='/help') return 'Здесь согласуем анонсы Лиры. Одобри каждый пост кнопкой под черновиком. Авторский текст и загруженные картинки меняются в админке. Кнопки «Переделать» выбирают текст, картинку или оба; затем ответь замечаниями либо словом «заново». /status — состояние постов. /retry ID — новая версия после сбоя. /sent ID НОМЕР_СООБЩЕНИЯ — вручную подтвердить неопределённую публикацию.';
        if ($text==='/status') {
            $lines = [];
            foreach ($this->store->active() as $row) {
                $r = $this->store->revision((int)$row['id']);
                $label=$r['kind']==='manual'?'Вручную · '.ManualAnnouncement::title($r):'#'.$r['stream_number'].' '.$r['kind'];
                $lines[] = $label.' v'.$r['version'].' — '.$r['state'].'; '.(new \DateTimeImmutable($r['due_at'],new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('d.m H:i').' МСК; ID '.$r['id'];
                if ($r['last_error']) $lines[]=ManualAnnouncement::error($r,$r['last_error']);
            }
            return $lines ? implode("\n",$lines) : 'Активных черновиков нет. Они появятся в среду после 19:00 МСК, когда готов плейлист.';
        }
        // Explicit reconciliation is an owner action; no blind automatic retransmission.
        if (preg_match('/^\/sent\s+(\d+)\s+(\d+)$/D',$text,$m)) {
            $r = $this->store->revision((int)$m[1]);
            if ($r && $r['state']==='uncertain' && $r['approved_at'] && (int)$m[2]>0) {
                $this->store->change((int)$r['id'],'uncertain','published',['channel_message_id'=>(int)$m[2]]);
                return 'Публикация отмечена вручную. Повторной отправки не будет.';
            }
            return 'Нет неопределённой публикации с таким ID.';
        }
        if (preg_match('/^\/retry\s+(\d+)$/D',$text,$m)) {
            $r = $this->store->revision((int)$m[1]);
            if ($r && ($r['state']==='failed' || ($r['state']==='uncertain' && !$r['approved_at']))) {
                $this->store->change((int)$r['id'],$r['state'],'failed');
                $status = $this->store->action((int)$r['id'],$r['nonce'],ManualAnnouncement::isManual($r)?'retry':'both','Повтор после сбоя подготовки или доставки черновика.',$now);
                return $this->statusText($status,$r);
            }
            return 'Повторная публикация в канал после неопределённого ответа запрещена. Проверь канал; если пост появился, используй /sent ID НОМЕР_СООБЩЕНИЯ.';
        }
        $reply = (int)($msg['reply_to_message']['message_id'] ?? 0);
        $preview = $reply ? $this->store->findPreview($reply) : null;
        if (!$preview || $text==='') return 'Ответь текстом на нужный черновик, чтобы я поняла, какой пост править. /help — подсказка.';
        $r = $this->store->revision((int)$preview['id']);
        $action = str_starts_with($r['state'],'feedback_') ? substr($r['state'],9) : 'text';
        if (ManualAnnouncement::isManual($r) && !ManualAnnouncement::canRegenerate($r,$action)) {
            if (!ManualAnnouncement::canRegenerate($r,'image')) return 'Для правки авторского поста открой редактор в админке.';
            $action='image';
        }
        $status = $this->store->action((int)$r['id'],$r['nonce'],$action,$text==='заново'?'':$text,$now);
        return $this->statusText($status,$r);
    }

    public function handleIncoming(array $update,int $now): ?string
    {
        if(!self::ownerUpdate($update,$this->owner))return null;
        $db=Database::getInstance()->getConnection();
        if(!(int)$db->query("SELECT GET_LOCK('telegram_announcements',0) AS ok")->fetch_assoc()['ok'])throw new BotPollBusy();
        try {
            $this->explicitNow=$now;
            $this->scheduleSettings=\Domain\AnnouncementSettings::values();
            return $this->handle($update,$now);
        }finally{$db->query("DO RELEASE_LOCK('telegram_announcements')");}
    }

    public function respondIncoming(array $update,string $text): void { $this->respond($update,$text); }

    private function statusText(string $status, array $r): string
    {
        return match ($status) {
            'approved'=>$r['kind']==='manual'?'Одобрено. Пост запланирован.':'Одобрено. Пост будет опубликован по расписанию; при изменении программы потребуется новое согласование.',
            'awaiting_feedback'=>'Ответь на этот черновик с замечаниями или напиши «заново». Предыдущее одобрение снято.',
            'regenerating'=>'Готовлю новую версию. Она потребует отдельного одобрения.',
            'cancelled'=>'Публикация этого поста отменена.',
            'expired'=>'Время публикации этого анонса уже прошло.',
            default=>'Этот черновик уже изменён или недоступен. Используй кнопки последней версии.',
        };
    }

    private function respond(array $update, string $text): void
    {
        // Status rows include private, verbatim post titles. Keep them out of model prompts.
        $status=trim($update['message']['text']??'')==='/status';
        if (!$status) {
            $text = (new LLMManager())->withAddressedMessages(isset($update['callback_query']) ? [] : [(string)($update['message']['text'] ?? '')],
                fn() => $this->content->editorText($text));
        }
        try {
            if (isset($update['callback_query'])) {
                $this->telegram->request('answerCallbackQuery',['callback_query_id'=>$update['callback_query']['id'],'text'=>mb_substr($text,0,190),'show_alert'=>true]);
            } else {
                foreach (mb_str_split($text,2048,'UTF-8') as $chunk) {
                    $this->telegram->request('sendMessage',['chat_id'=>$this->owner,'text'=>$chunk,'link_preview_options'=>['is_disabled'=>true]]);
                }
            }
        } catch (TelegramBotException $e) {
            $this->journal->record('editor_notification_failed',[],$e);
            error_log('Announcement editor notification unavailable');
        }
    }

    private function fresh(array $r, int $now): ?array
    {
        try {
            $old = json_decode($r['facts_json'],true,512,JSON_THROW_ON_ERROR);
            if ($r['kind']==='manual') return ($old['manual']??false)===true ? $old : null;
            return $this->freshWeekly($r,$old,$now);
        } catch (\InvalidArgumentException|\RuntimeException|\JsonException $error) {
            if ($error instanceof \mysqli_sql_exception) throw $error;
            $this->journal->record('worker_failed',$r,$error);
            return null;
        }
    }

    private function freshWeekly(array $r, array $old, int $now): ?array
    {
        $manual=$old['manual_roles'][$r['kind']]??null;
        if ($manual) {
            $settings=['announcements_event_id'=>$this->eventId]+$this->scheduleSettings;
            $entry=AnnouncementEvents::upcoming($this->store,$settings,$now,22)[$r['run_id']]??null;
            if (!$entry) return null;
            $fresh=AnnouncementEvents::source($this->content,$entry['event'],$now);
        } else {
            $fresh=$this->content->facts($old['occurrence'],$now);
        }
        if (!$fresh) {
            if ($this->store->change((int)$r['id'],$r['state'],'cancelled',['last_error'=>'source_unavailable'])) $this->notify('Пост ID '.$r['id'].' отменён: событие или закреплённый плейлист больше недоступны.');
            return null;
        }
        $fingerprint = AnnouncementContent::fingerprint($fresh);
        $schedule=AnnouncementContent::schedule($fresh['occurrence'],$this->scheduleSettings);
        if ($manual) {
            if (!hash_equals($r['fingerprint'],$fingerprint) || ($old['playlist_revision']??null)!==($fresh['playlist_revision']??null)) {
                $this->store->ensure($fresh,$fingerprint,$schedule,$this->initialNumber,false);
                return null;
            }
            return $manual+['prefix'=>ManualAnnouncement::prefix($r['kind'],(int)$r['stream_number'])];
        }
        $due=gmdate('Y-m-d H:i:s',$schedule[$r['kind'].'_at']);
        $expires=gmdate('Y-m-d H:i:s',$r['kind']==='main'?$schedule['reminder_at']:(int)$fresh['occurrence']['real_start_time']);
        if (!hash_equals($r['fingerprint'],$fingerprint) || $r['due_at']!==$due || $r['expires_at']!==$expires) {
            $this->store->ensure($fresh,$fingerprint,$schedule,$this->initialNumber);
            return null;
        }
        return $fresh;
    }

    private function prepare(array $r, int $now): bool
    {
        if ($now>=strtotime($r['expires_at'].' UTC')) return false;
        $facts = $this->fresh($r,$now);
        if (!$facts) return false;
        $id = (int)$r['id'];
        $kind=ManualAnnouncement::isManual($r)?'manual':$r['kind'];
        if ($r['state']==='text_pending') {
            if (!$this->store->change($id,'text_pending','text_generating')) return true;
            $error='text_unavailable';
            try {
                $previous=$r['previous_caption'];
                if (isset($facts['prefix']) && $previous!==null) $previous=ManualAnnouncement::body(['caption'=>$previous]+$r);
                $caption=$this->content->generateText($facts,$kind,(int)$r['stream_number'],$r['feedback'],$previous);
                if (isset($facts['prefix']) && $caption!==null) {
                    $caption=trim($caption)===''?null:$facts['prefix'].$caption;
                    if (!ManualAnnouncement::validCaption($caption??'',$facts['image_mode'])) $caption=null;
                }
            }
            catch (\Throwable $e) { $caption=null; $error='text_exception'; error_log('Announcement text generation failed: '.get_class($e)); }
            if ($caption===null || $caption==='') { $this->generationFailure($r,'text_generating','text_pending',$error==='text_exception'?$error:($this->content->lastError()??$error)); return true; }
            $this->store->change($id,'text_generating',($r['image_path'] || ($kind==='manual' && $facts['image_mode']==='none'))?'preview_pending':'image_pending',['caption'=>$caption,'attempts'=>0,'retry_at'=>null,'last_error'=>null]);
        } elseif ($r['state']==='image_pending') {
            if (!$this->store->change($id,'image_pending','image_generating')) return true;
            $error='image_unavailable';
            try { $image = $this->content->generateImage($facts,$kind,$r['caption'],$r['feedback']); }
            catch (\Throwable $e) { $image=null; $error='image_exception'; error_log('Announcement image generation failed: '.get_class($e)); }
            if (!$image) { $this->generationFailure($r,'image_generating','image_pending',$error==='image_exception'?$error:($this->content->lastError()??$error)); return true; }
            $this->store->change($id,'image_generating','preview_pending',['image_path'=>$image,'attempts'=>0,'retry_at'=>null,'last_error'=>null]);
        } elseif ($r['state']==='preview_pending' || self::needsPreview($r)) {
            if (!ManualAnnouncement::ready($r) || !$this->store->change($id,$r['state'],'preview_sending')) return true;
            try {
                $result = $this->sendPost($r,$this->owner,self::keyboard($r));
                $this->journal->record('preview_sent',$r,null,['message_id'=>$result['message_id']]);
                $this->store->change($id,'preview_sending',$r['approved_at']?'approved':'pending',['preview_photo_id'=>$result['message_id'],'last_error'=>null,'retry_at'=>null,'attempts'=>0]);
                $due = (new \DateTimeImmutable($r['due_at'],new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i');
                if ($r['kind']==='manual') {
                    $this->notify('Версия '.$r['version'].'. Публикация '.$due.' МСК. '.($r['approved_at']?'Пост уже одобрен.':'Требуется одобрение.'),
                        'Черновик · '.ManualAnnouncement::title($r));
                    return true;
                }
                if ($kind==='manual') {
                    $reason=str_starts_with($r['feedback'],'Расписание или плейлист изменились') ? ' Расписание или плейлист изменились. Проверь текст.' : '';
                    $this->notify('Версия '.$r['version'].'. Публикация '.$due.' МСК.'.($r['approved_at']?' Пост уже одобрен.':' Требуется одобрение.'),
                        'Черновик #'.$r['stream_number'].' ('.$r['kind'].')'.$reason);
                    return true;
                }
                $reason = (str_starts_with($r['feedback'],'Расписание или плейлист изменились') || str_starts_with($r['feedback'],'Сроки публикации изменились')) ? ' Расписание или плейлист изменились; прежнее одобрение снято.' : '';
                $this->notify('Черновик #'.$r['stream_number'].' ('.$r['kind'].'), версия '.$r['version'].'. Публикация: '.$due.' МСК.' . $reason . ' Для правок ответь на картинку.');
            } catch (TelegramBotException $e) { $this->deliveryFailure($r,'preview_sending',$r['state'],$e); }
        } elseif ($r['state']==='controls_pending') {
            if (!$this->store->change($id,'controls_pending','controls_sending')) return true;
            try {
                $due = (new \DateTimeImmutable($r['due_at'],new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i');
                $result = $this->telegram->request('sendMessage',['chat_id'=>$this->owner,'text'=>'Черновик #'.$r['stream_number'].' ('.$r['kind'].'), версия '.$r['version'].'. Публикация: '.$due.' МСК. Одобри пост или ответь на картинку с замечаниями.','reply_parameters'=>['message_id'=>(int)$r['preview_photo_id']]]);
                $this->journal->record('controls_sent',$r,null,['message_id'=>$result['message_id']]);
                $this->store->change($id,'controls_sending','pending',['preview_controls_id'=>$result['message_id'],'last_error'=>null,'retry_at'=>null,'attempts'=>0]);
            } catch (TelegramBotException $e) { $this->deliveryFailure($r,'controls_sending','controls_pending',$e); }
        }
        return true;
    }

    private function publish(array $r, int $now): void
    {
        if (!$this->fresh($r,$now)) return;
        if ($now >= strtotime($r['expires_at'].' UTC') || !$r['approved_at'] || !ManualAnnouncement::ready($r)) return;
        if (!$this->store->change((int)$r['id'],'approved','sending')) return;
        try {
            $result = $this->sendPost($r,$this->channel);
            $this->journal->record('channel_sent',$r,null,['message_id'=>$result['message_id']]);
            $this->store->change((int)$r['id'],'sending','published',['channel_message_id'=>$result['message_id'],'last_error'=>null,'retry_at'=>null,'attempts'=>0]);
        } catch (TelegramBotException $e) { $this->deliveryFailure($r,'sending','approved',$e); }
    }

    private function generationFailure(array $r, string $expected, string $retry, string $error): void
    {
        $attempts = (int)$r['attempts']+1;
        $this->store->change((int)$r['id'],$expected,$attempts>=3?'failed':$retry,['attempts'=>$attempts,'retry_at'=>$attempts>=3?null:gmdate('Y-m-d H:i:s',($this->explicitNow ?? time())+600),'last_error'=>$error]);
        $label=$r['kind']==='manual'?'вручную':'#'.$r['stream_number'].' ('.$r['kind'].')';
        if ($attempts>=3) $this->notify('Не удалось подготовить пост '.$label.', ID '.$r['id'].'. '.ManualAnnouncement::error($r,$error).' Автоматические попытки закончились. Повтори подготовку в дашборде или через /retry '.$r['id'].'.');
    }

    private function deliveryFailure(array $r, string $expected, string $retry, TelegramBotException $e): void
    {
        $attempts = (int)$r['attempts']+1;
        $state = $e->uncertain ? 'uncertain' : ($attempts>=3?'failed':$retry);
        $retryAt = gmdate('Y-m-d H:i:s',($this->explicitNow ?? time())+300);
        $this->journal->record('delivery_failed',$r,$e,['stage'=>$expected,'next_state'=>$state,'attempts'=>$attempts,'retry_at'=>$retryAt]);
        $this->store->change((int)$r['id'],$expected,$state,['attempts'=>$attempts,'retry_at'=>$retryAt,'last_error'=>$e->uncertain?'delivery_uncertain':'delivery_rejected']);
        $this->notify($e->uncertain ? 'Telegram не подтвердил доставку поста ID '.$r['id'].'. Автоматического повтора не будет. Проверь канал и черновики; /help — подсказка.' : 'Telegram отклонил отправку поста ID '.$r['id'].'. Проверь права бота; /status — состояние.');
    }

    private function notify(string $text, string $title=''): void
    {
        $text = (new LLMManager())->withAddressedMessages([], fn() => $this->content->editorText($text));
        if ($title!=='') $text=$title."\n".$text;
        try { $this->telegram->request('sendMessage',['chat_id'=>$this->owner,'text'=>$text]); }
        catch (TelegramBotException $e) {
            $this->journal->record('owner_notification_failed',[],$e);
            error_log('Announcement owner notification unavailable');
        }
    }
}
