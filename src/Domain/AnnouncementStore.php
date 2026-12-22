<?php
namespace Domain;

use Infra\Database;
use Infra\Transaction;

/** Durable revisions and delivery checkpoints for the Telegram editor. */
final class AnnouncementStore
{
    private \mysqli $db;

    public function __construct(?\mysqli $db = null)
    {
        $this->db = $db ?? Database::getInstance()->getConnection();
    }

    private function sql(string $sql, array $args = []): \mysqli_stmt
    {
        $stmt = $this->db->prepare($sql);
        if ($args) $stmt->bind_param(str_repeat('s', count($args)), ...$args);
        $stmt->execute();
        return $stmt;
    }

    private function rows(string $sql, array $args = []): array
    {
        return $this->sql($sql, $args)->get_result()->fetch_all(MYSQLI_ASSOC);
    }

    public function option(string $name, string $default = ''): string
    {
        return $this->rows('SELECT value FROM site_options WHERE key_name=?', [$name])[0]['value'] ?? $default;
    }

    public function setOption(string $name, string $value): void
    {
        $this->sql('INSERT INTO site_options(key_name,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)', [$name,$value]);
    }

    public function numberFloor(): int
    {
        return max(1,1+(int)($this->rows('SELECT MAX(stream_number) n FROM telegram_announcement_campaigns')[0]['n']??0),1+(int)$this->option('announcements_counter','0'));
    }

    public function nextNumber(): int
    {
        return max($this->numberFloor(),(int)$this->option('announcements_next_number',$this->option('announcements_first_number','1')));
    }

    /** Latest revision per post; history remains stored and immutable. */
    public function listing(): array
    {
        // Limit the history only. A batch of later drafts must not hide an imminent publication.
        return $this->rows('SELECT r.*,p.kind,p.current_revision,p.due_at,p.expires_at,c.run_id,c.stream_number,c.start_at,c.fingerprint,c.facts_json
            FROM telegram_announcement_posts p
            JOIN telegram_announcement_revisions r ON r.id=p.current_revision
            JOIN telegram_announcement_campaigns c ON c.id=p.campaign_id
            LEFT JOIN (
                SELECT h.id FROM telegram_announcement_posts h
                JOIN telegram_announcement_revisions v ON v.id=h.current_revision
                WHERE v.state IN ("published","expired","cancelled") ORDER BY h.due_at DESC,h.id DESC LIMIT 60
            ) history ON history.id=p.id
            WHERE r.state NOT IN ("published","expired","cancelled") OR history.id IS NOT NULL
            ORDER BY p.due_at DESC,p.id DESC');
    }

    /** Called under the shared worker lock and settings transaction. */
    public function reschedule(array $settings): void
    {
        foreach ($this->rows('SELECT * FROM telegram_announcement_campaigns WHERE stream_number IS NOT NULL AND start_at>UTC_TIMESTAMP()') as $campaign) {
            $facts=json_decode($campaign['facts_json'],true,512,JSON_THROW_ON_ERROR);
            $schedule=AnnouncementSchedule::calculate($facts['occurrence'],$settings);
            if ($schedule) $this->updateTimes((int)$campaign['id'],$schedule,$facts);
        }
    }

    public function eventCampaigns(int $eventId, int $now): array
    {
        $campaigns=[];
        foreach ($this->rows('SELECT id,run_id,stream_number,start_at,fingerprint,facts_json FROM telegram_announcement_campaigns
            WHERE stream_number IS NOT NULL AND SUBSTRING_INDEX(run_id,"_",1)=? AND start_at>=?',
            [$eventId,gmdate('Y-m-d H:i:s',$now-86400)]) as $row) {
            $row['facts']=json_decode($row['facts_json'],true,512,JSON_THROW_ON_ERROR);
            unset($row['facts_json']);
            $row['posts']=array_column($this->rows('SELECT p.kind,r.id,r.nonce,r.state FROM telegram_announcement_posts p
                JOIN telegram_announcement_revisions r ON p.current_revision=r.id WHERE p.campaign_id=?',[$row['id']]),null,'kind');
            $campaigns[$row['run_id']]=$row;
        }
        return $campaigns;
    }

    private function updateTimes(int $campaignId, array $schedule, array $facts, bool $changed=false,
        bool $playlistEdited=false, ?string $replacing=null, bool $refreshLinked=false): void
    {
        foreach ($this->rows('SELECT p.*,r.state,r.caption,r.image_path,r.preview_photo_id,r.preview_controls_id FROM telegram_announcement_posts p JOIN telegram_announcement_revisions r ON r.id=p.current_revision WHERE p.campaign_id=? AND p.kind IN ("main","reminder") FOR UPDATE',[$campaignId]) as $post) {
            $kind=$post['kind'];
            if ($kind===$replacing || in_array($post['state'],['published','expired','cancelled'],true)) continue;
            $manual=$facts['manual_roles'][$kind]??null;
            $times=AnnouncementEvents::times(['schedule'=>$schedule,'event'=>$facts['occurrence']],$kind);
            foreach ($times as $key=>$ts) $times[$key]=isset($manual['overrides'][$key])?$post[$key]:gmdate('Y-m-d H:i:s',$ts);
            $moved=$post['due_at']!==$times['due_at'] || $post['expires_at']!==$times['expires_at'];
            if (!$moved && !$changed && !($manual && $playlistEdited)) continue;
            if (in_array($post['state'],['uncertain','sending','preview_sending','controls_sending'],true)) {
                if ($moved && !$refreshLinked) throw new \RuntimeException('Сначала проверь неопределённую доставку в Telegram; сроки такого поста пока менять нельзя.');
                continue;
            }
            $id=(int)$post['id'];
            if ($moved) $this->sql('UPDATE telegram_announcement_posts SET due_at=?,expires_at=? WHERE id=?',[$times['due_at'],$times['expires_at'],$id]);
            if ($post['state']==='auto_waiting') continue;
            if ($manual) {
                $this->newRevision($id,'Расписание или плейлист изменились. Проверь текст и одобри пост заново.',
                    $post['caption'],$post['image_path'],$manual['image_mode']==='none');
            } elseif ($changed) {
                $next=$this->newRevision($id,'Расписание или плейлист изменились. Требуется новый черновик и повторное согласование.',null,null);
                if (!empty($facts['reserved'])) $this->change($next,'text_pending','auto_waiting');
            } elseif ($post['caption'] || $post['image_path'] || $post['preview_photo_id'] || $post['preview_controls_id']) {
                $this->newRevision($id,'Сроки публикации изменились. Требуется повторное согласование.',$post['caption'],$post['image_path']);
            }
        }
    }

    /** The CLI supplies a stable run id. A duplicate import never replaces an edited draft. */
    public function saveManual(array $parsed, bool $approve=false, ?int $revisionId=null, string $nonce='', ?string $runId=null): int
    {
        $facts=json_encode($parsed['facts'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $fingerprint=hash('sha256',$facts);
        if ($approve && !ManualAnnouncement::ready(['kind'=>'manual','facts_json'=>$facts]+$parsed)) {
            throw new \InvalidArgumentException('Сначала подготовь текст и выбранную картинку.');
        }
        return Transaction::run($this->db,function () use ($parsed,$approve,$revisionId,$nonce,$runId,$facts,$fingerprint) {
            $due=$parsed['due_at'];
            $expires=$parsed['expires_at'];
            if ($revisionId===null) {
                $run=$runId??'manual:'.bin2hex(random_bytes(8));
                if (!preg_match('/\Amanual:[0-9a-f]{16}\z/D',$run)) throw new \InvalidArgumentException('Некорректный ID ручного анонса.');
                try {
                    $this->sql('INSERT INTO telegram_announcement_campaigns(run_id,stream_number,start_at,fingerprint,facts_json) VALUES(?,NULL,?,?,?)',[$run,$due,$fingerprint,$facts]);
                } catch (\mysqli_sql_exception $e) {
                    if ($runId!==null && $e->getCode()===1062) return 0;
                    throw $e;
                }
                $campaign=(int)$this->db->insert_id;
                $this->sql('INSERT INTO telegram_announcement_posts(campaign_id,kind,due_at,expires_at) VALUES(?,"manual",?,?)',[$campaign,$due,$expires]);
                $postId=(int)$this->db->insert_id;
            } else {
                $current=$this->revision($revisionId,true);
                if (!$current || $current['kind']!=='manual' || (int)$current['current_revision']!==$revisionId || !hash_equals($current['nonce'],$nonce)) {
                    throw new \RuntimeException('Пост уже изменился. Обнови страницу.');
                }
                if (!in_array($current['state'],['text_pending','image_pending','preview_pending','pending','approved','failed','feedback_text','feedback_image','feedback_both'],true)
                    || time()>=strtotime($current['expires_at'].' UTC')) {
                    throw new \RuntimeException('Эту версию поста уже нельзя изменить.');
                }
                $postId=(int)$current['post_id'];
                $this->sql('UPDATE telegram_announcement_campaigns SET start_at=?,fingerprint=?,facts_json=? WHERE run_id=?',[$due,$fingerprint,$facts,$current['run_id']]);
                $this->sql('UPDATE telegram_announcement_posts SET due_at=?,expires_at=? WHERE id=?',[$due,$expires,$postId]);
            }
            $id=$this->newRevision($postId,'',$parsed['caption'],$parsed['image_path'],$parsed['facts']['image_mode']==='none');
            if ($approve) $this->sql('UPDATE telegram_announcement_revisions SET state="approved",approved_at=UTC_TIMESTAMP() WHERE id=?',[$id]);
            return $id;
        });
    }

    /** Human caption edits produce a revision, invalidating prior approval and buttons. */
    public function edit(int $id,string $nonce,string $caption,?int $now=null): string
    {
        $now??=time();
        return Transaction::run($this->db,function () use ($id,$nonce,$caption,$now) {
            $this->sql('SELECT id FROM telegram_announcement_revisions WHERE id=? FOR UPDATE',[$id]);
            $r=$this->revision($id);
            if (!$r || (int)$r['current_revision']!==$id || !hash_equals($r['nonce'],$nonce)) return 'stale';
            if ($now>=strtotime($r['expires_at'].' UTC')) return 'expired';
            if (!in_array($r['state'],['pending','approved','preview_pending','failed','feedback_text','feedback_image','feedback_both'],true)) return 'unavailable';
            if ($r['kind']!=='manual' && ManualAnnouncement::isManual($r)) return 'unavailable';
            if ($r['kind']==='manual') {
                $facts=json_decode($r['facts_json'],true,512,JSON_THROW_ON_ERROR);
                if (!ManualAnnouncement::validCaption($caption,$facts['image_mode'])) throw new \InvalidArgumentException('Проверь текст и его длину.');
                $facts['text_mode']='manual';
                $facts['text_prompt']='';
                $this->saveManual(['facts'=>$facts,'caption'=>$caption]+$r,false,$id,$nonce);
                return 'edited';
            }
            $prefix=$r['kind']==='main'?'#'.$r['stream_number']:'Notificatio '.\LLM\AnnouncementContent::roman((int)$r['stream_number']);
            $body=trim(str_replace(["\r\n","\r"],"\n",$caption));
            if (str_starts_with($body,$prefix."\n")) $body=trim(substr($body,strlen($prefix)));
            $facts=json_decode($r['facts_json'],true,512,JSON_THROW_ON_ERROR);
            $valid=\LLM\AnnouncementContent::caption($body,$r['kind'],(int)$r['stream_number'],(int)$facts['occurrence']['real_start_time']);
            if ($valid===null) throw new \InvalidArgumentException('Сохрани дату и время события по Москве, ссылку на сайт и лимит подписи Telegram. Номер добавляется автоматически.');
            $this->newRevision((int)$r['post_id'],'Текст отредактирован в дашборде.',$valid,$r['image_path']);
            return 'edited';
        });
    }

    public function pollingBotId(string $credentialHash): ?int {
        $hash = $this->option('announcements_verified_token_hash', '');
        $id = (int)$this->option('announcements_verified_bot_id', '0');
        return $id > 0 && hash_equals($hash, $credentialHash) ? $id : null;
    }

    /** Bind getMe identity to its own cursor; unscoped historical state is never imported. */
    public function activatePollingBot(int $botId, string $credentialHash): void {
        if ($botId <= 0 || !preg_match('/^[a-f0-9]{64}$/D', $credentialHash)) throw new \InvalidArgumentException('Invalid polling identity');
        Transaction::run($this->db, function () use ($botId, $credentialHash): void {
            $this->sql('INSERT IGNORE INTO telegram_announcement_bot_cursors(bot_id,update_offset) VALUES(?,0)', [$botId]);
            $this->setOption('announcements_verified_token_hash',$credentialHash);
            $this->setOption('announcements_verified_bot_id',(string)$botId);
        });
    }

    public function pollingOffset(int $botId): int {
        return (int)($this->rows('SELECT update_offset FROM telegram_announcement_bot_cursors WHERE bot_id=?',[$botId])[0]['update_offset'] ?? 0);
    }

    /** Exactly one durable action per Telegram update, including its offset. */
    public function consume(int $id, callable $action, ?int $botId = null): bool
    {
        return Transaction::run($this->db, function () use ($id,$action,$botId) {
            if ($botId !== null) {
                if ($botId <= 0) throw new \InvalidArgumentException('Invalid polling bot');
                $this->sql('INSERT IGNORE INTO telegram_announcement_bot_cursors(bot_id,update_offset) VALUES(?,0)',[$botId]);
                $this->rows('SELECT bot_id FROM telegram_announcement_bot_cursors WHERE bot_id=? FOR UPDATE',[$botId]);
                if (!$this->sql('INSERT IGNORE INTO telegram_announcement_bot_updates(bot_id,update_id,processed_at) VALUES(?,?,UTC_TIMESTAMP())',[$botId,$id])->affected_rows) return false;
                $action();
                $this->sql('UPDATE telegram_announcement_bot_cursors SET update_offset=GREATEST(update_offset,?) WHERE bot_id=?',[$id+1,$botId]);
                return true;
            }
            if (!$this->sql('INSERT IGNORE INTO telegram_announcement_updates VALUES(?,UTC_TIMESTAMP())', [$id])->affected_rows) return false;
            $action();
            $this->setOption('announcements_update_offset', (string)($id+1));
            return true;
        });
    }

    /** Reserve earlier shows and replace exactly one role in the same transaction. */
    public function saveLinked(array $entries, string $run, string $role, array $facts, array $parsed, bool $approve,
        ?array $current, ?string $importKey): int
    {
        return Transaction::run($this->db,function () use ($entries,$run,$role,$facts,$parsed,$approve,$current,$importKey) {
            foreach ($entries as $key=>$entry) {
                if ($key===$run) break;
                if ($entry['old']) continue;
                $reserve=AnnouncementEvents::reservation($entry['event']);
                $this->ensure($reserve,\LLM\AnnouncementContent::fingerprint($reserve),$entry['schedule'],$entry['number'],false);
            }
            $entry=$entries[$run];
            $campaign=$this->ensure($facts,\LLM\AnnouncementContent::fingerprint($facts),$entry['schedule'],$entry['number'],false,null,$role);
            $row=$this->rows('SELECT stream_number,facts_json FROM telegram_announcement_campaigns WHERE id=? FOR UPDATE',[$campaign])[0];
            $data=json_decode($row['facts_json'],true,512,JSON_THROW_ON_ERROR);
            $post=$this->rows('SELECT id,current_revision FROM telegram_announcement_posts WHERE campaign_id=? AND kind=? FOR UPDATE',[$campaign,$role])[0]??null;
            $expected=$entry['old']['posts'][$role]??null;
            $actual=$post?$this->revision((int)$post['current_revision'],true):null;
            if ((int)$row['stream_number']!==$entry['number'] || ($actual['id']??null)!==($expected['id']??null)
                || ($actual['state']??null)!==($expected['state']??null)
                || ($current && (!$actual || $actual['id']!==$current['id'] || !hash_equals($actual['nonce'],$current['nonce'])))) {
                throw new \RuntimeException('Пост или номер уже изменился. Обнови страницу.');
            }
            if ($actual && AnnouncementEvents::blockedReason($actual['state'])) throw new \RuntimeException('Замена этой версии недоступна.');
            if ($approve && !ManualAnnouncement::ready(['kind'=>'manual','facts_json'=>json_encode($parsed['facts'],JSON_THROW_ON_ERROR)]+$parsed)) {
                throw new \InvalidArgumentException('Сначала подготовь текст и выбранную картинку.');
            }
            $data['manual_roles'][$role]=$parsed['facts'];
            if ($importKey) $data['imports'][$importKey]=true;
            $this->sql('UPDATE telegram_announcement_campaigns SET facts_json=? WHERE id=?',[json_encode($data,JSON_THROW_ON_ERROR),$campaign]);
            if ($post) {
                $postId=(int)$post['id'];
                $this->sql('UPDATE telegram_announcement_posts SET due_at=?,expires_at=? WHERE id=?',[$parsed['due_at'],$parsed['expires_at'],$postId]);
            } else {
                $this->sql('INSERT INTO telegram_announcement_posts(campaign_id,kind,due_at,expires_at) VALUES(?,?,?,?)',
                    [$campaign,$role,$parsed['due_at'],$parsed['expires_at']]);
                $postId=(int)$this->db->insert_id;
            }
            $id=$this->newRevision($postId,'',$parsed['caption'],$parsed['image_path'],$parsed['facts']['image_mode']==='none');
            if ($approve) $this->sql('UPDATE telegram_announcement_revisions SET state="approved",approved_at=UTC_TIMESTAMP() WHERE id=?',[$id]);
            return $id;
        });
    }

    public function ensure(array $facts, string $fingerprint, array $schedule, int $initialNumber,
        bool $prepare=true, ?string $previousRun=null, ?string $replacing=null): int
    {
        return Transaction::run($this->db, function () use ($facts,$fingerprint,$schedule,$initialNumber,$prepare,$previousRun,$replacing) {
            $this->sql('INSERT IGNORE INTO site_options(key_name,value) VALUES("announcements_counter","0")');
            $counter=(int)$this->rows('SELECT value FROM site_options WHERE key_name="announcements_counter" FOR UPDATE')[0]['value'];
            $run=(string)$facts['occurrence']['run_id'];
            $start=gmdate('Y-m-d H:i:s',(int)$facts['occurrence']['real_start_time']);
            $old=$this->rows('SELECT * FROM telegram_announcement_campaigns WHERE run_id=? FOR UPDATE',[$previousRun??$run])[0]??null;
            if ($old) {
                if ($old['stream_number']===null) throw new \InvalidArgumentException('Ручной пост не относится к событию.');
                $id=(int)$old['id'];
                $saved=json_decode($old['facts_json'],true,512,JSON_THROW_ON_ERROR);
                foreach (['manual_roles','imports'] as $key) if (isset($saved[$key])) $facts[$key]=$saved[$key];
                $changed=!hash_equals($old['fingerprint'],$fingerprint);
                $edited=($saved['playlist_revision']??null)!==($facts['playlist_revision']??null);
                if ($changed || ($edited && ($replacing || !empty($facts['manual_roles'])))) {
                    $this->sql('UPDATE telegram_announcement_campaigns SET run_id=?,fingerprint=?,facts_json=?,start_at=? WHERE id=?',
                        [$run,$fingerprint,json_encode($facts,JSON_THROW_ON_ERROR),$start,$id]);
                }
                $this->updateTimes($id,$schedule,$facts,$changed,$edited,$replacing,!empty($facts['manual_roles']));
            } else {
                $last=(int)$this->rows('SELECT MAX(stream_number) AS n FROM telegram_announcement_campaigns')[0]['n'];
                $number=max($initialNumber,$last+1,$counter+1,(int)$this->option('announcements_next_number','0'));
                if ($number<1 || $number>3999) throw new \RuntimeException('Stream number outside supported range');
                $this->sql('INSERT INTO telegram_announcement_campaigns(run_id,stream_number,start_at,fingerprint,facts_json) VALUES(?,?,?,?,?)',
                    [$run,$number,$start,$fingerprint,json_encode($facts,JSON_THROW_ON_ERROR)]);
                $id=(int)$this->db->insert_id;
                $this->setOption('announcements_counter',(string)$number);
                $this->setOption('announcements_next_number',(string)($number+1));
            }
            if (!$prepare || !empty($facts['reserved'])) return $id;
            $posts=array_column($this->rows('SELECT kind,current_revision FROM telegram_announcement_posts WHERE campaign_id=? FOR UPDATE',[$id]),'current_revision','kind');
            foreach (['main','reminder'] as $kind) {
                if (isset($posts[$kind])) {
                    $this->change((int)$posts[$kind],'auto_waiting','text_pending');
                    continue;
                }
                $times=AnnouncementEvents::times(['event'=>$facts['occurrence'],'schedule'=>$schedule],$kind);
                $this->sql('INSERT INTO telegram_announcement_posts(campaign_id,kind,due_at,expires_at) VALUES(?,?,?,?)',
                    [$id,$kind,gmdate('Y-m-d H:i:s',$times['due_at']),gmdate('Y-m-d H:i:s',$times['expires_at'])]);
                $this->newRevision((int)$this->db->insert_id,'',null,null);
            }
            return $id;
        });
    }

    private function newRevision(int $postId, string $feedback, ?string $caption, ?string $image, bool $noImage=false): int
    {
        $post = $this->rows('SELECT * FROM telegram_announcement_posts WHERE id=? FOR UPDATE',[$postId])[0];
        $old = $post['current_revision'] ? $this->revision((int)$post['current_revision']) : null;
        if ($old) $this->sql('UPDATE telegram_announcement_revisions SET state="superseded" WHERE id=?',[$old['id']]);
        $version = $old ? (int)$old['version']+1 : 1;
        $state = $caption === null ? 'text_pending' : ($image === null && !$noImage ? 'image_pending' : 'preview_pending');
        $this->sql('INSERT INTO telegram_announcement_revisions(post_id,version,nonce,state,caption,previous_caption,image_path,feedback,created_at) VALUES(?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',[$postId,$version,bin2hex(random_bytes(8)),$state,$caption,$old['caption'] ?? $old['previous_caption'] ?? null,$image,$feedback]);
        $id = (int)$this->db->insert_id;
        $this->sql('UPDATE telegram_announcement_posts SET current_revision=? WHERE id=?',[$id,$postId]);
        return $id;
    }

    public function revision(int $id, bool $lock=false): ?array
    {
        return $this->rows('SELECT r.*,p.kind,p.current_revision,p.due_at,p.expires_at,c.run_id,c.stream_number,c.fingerprint,c.facts_json FROM telegram_announcement_revisions r JOIN telegram_announcement_posts p ON p.id=r.post_id JOIN telegram_announcement_campaigns c ON c.id=p.campaign_id WHERE r.id=?'.($lock?' FOR UPDATE':''),[$id])[0] ?? null;
    }

    public function active(): array
    {
        return $this->rows('SELECT r.id FROM telegram_announcement_revisions r JOIN telegram_announcement_posts p ON p.current_revision=r.id WHERE r.state NOT IN ("superseded","published","expired","cancelled") ORDER BY p.due_at,r.id');
    }

    /** Approval and regeneration reject old, forged and already delivered revisions. */
    public function action(int $id, string $nonce, string $action, string $feedback = '', ?int $now = null, bool $dashboard = false): string
    {
        $now ??= time();
        return Transaction::run($this->db, function () use ($id,$nonce,$action,$feedback,$now,$dashboard) {
            $this->sql('SELECT id FROM telegram_announcement_revisions WHERE id=? FOR UPDATE',[$id]);
            $r = $this->revision($id);
            if (!$r || (int)$r['current_revision']!==$id || !hash_equals($r['nonce'],$nonce)) return 'stale';
            if ($now >= strtotime($r['expires_at'].' UTC')) return 'expired';
            $manual=ManualAnnouncement::isManual($r);
            if ($dashboard && $action==='delegate' && $manual && $r['kind']!=='manual') {
                if (AnnouncementEvents::blockedReason($r['state'])) return 'unavailable';
                $data=json_decode($r['facts_json'],true,512,JSON_THROW_ON_ERROR);
                unset($data['manual_roles'][$r['kind']]);
                $schedule=AnnouncementSchedule::calculate($data['occurrence'],AnnouncementSettings::values());
                $times=AnnouncementEvents::times(['event'=>$data['occurrence'],'schedule'=>$schedule],$r['kind']);
                if ($now>=$times['expires_at']) return 'expired';
                $this->sql('UPDATE telegram_announcement_campaigns SET facts_json=? WHERE run_id=?',[json_encode($data,JSON_THROW_ON_ERROR),$r['run_id']]);
                $this->sql('UPDATE telegram_announcement_posts SET due_at=?,expires_at=? WHERE id=?',
                    [gmdate('Y-m-d H:i:s',$times['due_at']),gmdate('Y-m-d H:i:s',$times['expires_at']),$r['post_id']]);
                $next=$this->newRevision((int)$r['post_id'],'',null,null);
                $this->change($next,'text_pending','auto_waiting');
                return 'delegated';
            }
            $states=['pending','approved','failed','feedback_text','feedback_image','feedback_both'];
            if ($dashboard) {
                $states[]='preview_pending';
                if ($action==='cancel') $states=array_merge($states,['text_pending','image_pending','controls_pending','auto_waiting']);
                if (!$manual && in_array($action,['text','image','both'],true)) $states[]='cancelled';
            }
            if (!in_array($r['state'],$states,true)) return 'unavailable';
            if ($manual && $action==='retry' && $r['state']==='failed') {
                $facts=ManualAnnouncement::settings($r);
                $this->newRevision((int)$r['post_id'],$r['feedback'],$r['caption'],$r['image_path'],$facts['image_mode']==='none');
                return 'regenerating';
            }
            if (in_array($action,['ask_text','ask_image','ask_both','text','image','both'],true)
                && !ManualAnnouncement::canRegenerate($r,str_replace('ask_','',$action))) return 'unavailable';
            if ($action==='approve') {
                if ($r['state']==='approved') return 'approved';
                if (!in_array($r['state'],$dashboard?['pending','preview_pending','failed']:['pending'],true) || !ManualAnnouncement::ready($r) || (!$dashboard && !$r['preview_photo_id'])) return 'unavailable';
                $this->sql('UPDATE telegram_announcement_revisions SET state="approved",approved_at=? WHERE id=?',[gmdate('Y-m-d H:i:s',$now),$id]);
                return 'approved';
            }
            if (in_array($action,['ask_text','ask_image','ask_both'],true)) {
                $this->sql('UPDATE telegram_announcement_revisions SET state=?,approved_at=NULL WHERE id=?',['feedback_'.substr($action,4),$id]);
                return 'awaiting_feedback';
            }
            if ($action==='cancel') {
                $this->sql('UPDATE telegram_announcement_revisions SET state="cancelled",approved_at=NULL WHERE id=?',[$id]);
                return 'cancelled';
            }
            if (in_array($action,['text','image','both'],true)) {
                $this->newRevision((int)$r['post_id'],mb_substr($feedback,0,2000),$action==='image'?$r['caption']:null,$action==='text'?$r['image_path']:null,
                    $manual && ManualAnnouncement::settings($r)['image_mode']==='none');
                return 'regenerating';
            }
            return 'unavailable';
        });
    }

    public function findPreview(int $messageId): ?array
    {
        return $this->rows('SELECT id,nonce FROM telegram_announcement_revisions WHERE preview_photo_id=? OR preview_controls_id=? ORDER BY id DESC LIMIT 1',[$messageId,$messageId])[0] ?? null;
    }

    public function change(int $id, string $expected, string $state, array $values = []): bool
    {
        if (array_key_exists('caption',$values) && $expected !== 'text_generating') throw new \LogicException('Caption is immutable outside generation');
        if (array_key_exists('image_path',$values) && $expected !== 'image_generating') throw new \LogicException('Image is immutable outside generation');
        $allowed = ['caption','image_path','preview_photo_id','preview_controls_id','channel_message_id','last_error','retry_at','attempts'];
        $set = ['state=?']; $args = [$state];
        foreach ($values as $key=>$value) {
            if (!in_array($key,$allowed,true)) throw new \InvalidArgumentException('Unknown revision field');
            $set[] = "$key=?"; $args[]=$value;
        }
        // /sent may reconcile only a channel send, never an interrupted private preview.
        if ($expected==='preview_sending' && $state==='uncertain') $set[]='approved_at=NULL';
        $args[]=$id; $args[]=$expected;
        return $this->sql('UPDATE telegram_announcement_revisions SET '.implode(',',$set).' WHERE id=? AND state=?',$args)->affected_rows===1;
    }

    /** Crash after an HTTP send started must never trigger a blind resend. */
    public function recover(): void
    {
        $this->sql('UPDATE telegram_announcement_revisions SET approved_at=IF(state="sending",approved_at,NULL),state="uncertain",last_error="delivery_interrupted" WHERE state IN ("sending","preview_sending","controls_sending")');
        $this->sql('UPDATE telegram_announcement_revisions SET state="text_pending" WHERE state="text_generating"');
        $this->sql('UPDATE telegram_announcement_revisions SET state="image_pending" WHERE state="image_generating"');
    }

    public function eraseChatEvidence(array $messageIds): void {
        if(!$messageIds)return;
        $ids=array_fill_keys(array_map('intval',$messageIds),true);
        foreach($this->rows('SELECT id,facts_json FROM telegram_announcement_campaigns WHERE stream_number IS NOT NULL FOR UPDATE') as $row){
            $facts=json_decode($row['facts_json'],true,512,JSON_THROW_ON_ERROR);$chat=$facts['chat']??[];
            $kept=array_values(array_filter($chat,static fn($entry)=>!isset($ids[(int)($entry['id']??0)])));
            if(count($kept)!==count($chat)){$facts['chat']=$kept;$this->sql('UPDATE telegram_announcement_campaigns SET facts_json=? WHERE id=?',[json_encode($facts,JSON_THROW_ON_ERROR),$row['id']]);}
        }
    }
}
