<?php
namespace Infra {
    class ConfigManager {
        private static ?self $instance = null;
        private array $cache = [];
        public static function getInstance(): self { return self::$instance ??= new self(); }
        public function getOption($key, $default = null) { return $this->cache[$key] ?? $default; }
    }
}
namespace Domain {
    class AnnouncementStore {
        public function nextNumber(): int { return 1; }
    }
}
namespace {
require_once __DIR__.'/../autoload.php';
use LLM\AnnouncementContent;
use LLM\AnnouncementSynopsis;
$fail=0;
function check386($c,$s){global $fail;echo ($c?'[OK] ':'[FAIL] ').$s."\n";if(!$c)$fail++;}
class Writer386 extends LLM\LLMManager {
 public array $calls=[];
 public array $drafts=[];
 public function __construct(){}
 public function forAnnouncements(): LLM\LLMManager { return $this; }
 public function liveTextBounded(string $instruction,?string $mustContain,int $deadlineSec,int $timeoutSec=10,?string $trustedTask=null,?array $actionContext=null):?string {
  $this->calls[]=[$instruction,$deadlineSec,$trustedTask];return array_shift($this->drafts);
 }
}
class Content386 extends AnnouncementContent {
 public bool $debut=true;
 public int $summaryCalls=0;
 public int $memoryCalls=0;
 public function imageInstruction(array $f,string $kind,string $caption):string{return $this->imagePrompt($f,$kind,$caption);}
 protected function communityMemory():string{$this->memoryCalls++;return 'COMMUNITY_CANARY';}
 protected function firstPublication():bool{return $this->debut;}
 protected function episodeSummaries(array $stories):?array{$this->summaryCalls++;return [['episode_id'=>1,'title'=>'Stare Master','summary'=>'Флаттершай присматривает за Меткоискателями.','source'=>'https://example.org/stare']];}
}
$start=strtotime('2026-10-17 16:00:00 UTC');
$body="Я освоила Telegram и зову вас смотреть вместе!\n\nПосмотрим, как Флаттершай присматривает за Меткоискателями.\n\nЖду вас 17.10.2026 в 19:00 МСК на https://mlp-evening.ru/.";
check386(AnnouncementContent::caption($body,'main',179,$start)!==null,'natural date connector is accepted');
check386(AnnouncementContent::textErrors(str_replace('присматривает','discovers',$body),'main',179,$start)!==[],'foreign word in Russian narration triggers repair');
check386(AnnouncementContent::textErrors(str_replace('Меткоискателями','Меткоискателями в Stare Master',$body),'main',179,$start,['Stare Master'])===[],'canonical English episode title is allowed');
$w=new Writer386();$w->drafts=['Я объясню рандом. 17.10.2026 19:00 МСК https://mlp-evening.ru/',$body];$c=new Content386($w);
$f=['occurrence'=>['real_start_time'=>$start],'snapshot'=>['stories'=>[]],'chat'=>[['name'=>'User','text'=>'PUBLIC_CHAT_CANARY']]];
$r=$c->generateText($f,'main',179);
check386($r==="#179\n\n".$body && count($w->calls)===2,'invalid mechanism explanation is reformulated, not posted');
check386($c->summaryCalls===1,'reformulation reuses synopsis result');
check386($w->calls[0][1]===$w->calls[1][1],'writer retries retain absolute deadline');
check386(str_contains($w->calls[1][0],'validation_errors') && str_contains($w->calls[1][0],'Удали объяснения'),'writer receives concrete validation feedback');
check386(str_contains($w->calls[0][0],'COMMUNITY_CANARY') && str_contains($w->calls[0][0],'PUBLIC_CHAT_CANARY'),'persona writer retains memory and actual chat evidence');
check386(str_contains($w->calls[0][0],LLM\MemoryReplyPrompt::RULE),'MLP-483: announcement memory has factual uncertainty rule');
check386(mb_stripos($w->calls[0][0],'перед сюжетами явно поясни') !== false && str_contains($w->calls[0][0],'первого лица'),'writer instructed to connect invitation and viewing programme');
$w->drafts=[$body];$c->debut=false;$c->generateText($f,'reminder',179);
check386(str_contains(end($w->calls)[0],'"is_first_publication":false') && str_contains(end($w->calls)[0],'reminder_minutes'),'later reminder does not repeat Telegram debut');
$w->calls=[];$w->drafts=array_fill(0,4,'Общий анонс без даты.');check386($c->generateText($f,'main',179)===null && count($w->calls)===3,'writer stops after two repairs without canned public text');
check386($c->lastError()==='text_invalid','exhausted validation has a specific cause');
$w->drafts=[null];check386($c->generateText($f,'main',179)===null && $c->lastError()==='text_unavailable','model outage distinguished from invalid text');
$w->drafts=[$body];check386($c->generateText($f,'main',179)!==null && $c->lastError()===null,'successful text clears previous error');
$config=Infra\ConfigManager::getInstance();$config->getOption('announcements_prompt_main');
$cache=new ReflectionProperty(Infra\ConfigManager::class,'cache');$initial=$cache->getValue($config);$edited=$initial;
$edited['announcements_prompt_main']='CUSTOM_MAIN_CANARY';$edited['announcements_main_chars']='700';$cache->setValue($config,$edited);
try {$w->drafts=[$body];$c->generateText($f,'main',179);check386(str_contains(end($w->calls)[0],'CUSTOM_MAIN_CANARY') && str_contains(end($w->calls)[0],'700 символов'),'dashboard prompt and target length reach persona writer');} finally {$cache->setValue($config,$initial);}
$edited=$initial;
foreach (Domain\AnnouncementContext::sources('reminder') as $source=>$label)$edited['announcements_reminder_use_'.$source]='0';
$edited['announcements_prompt_image']='LEGACY_IMAGE_CANARY';
foreach (Domain\AnnouncementContext::sources('image_reminder') as $source=>$label)$edited['announcements_image_reminder_use_'.$source]='0';
$edited['announcements_prompt_image_main']='MAIN_IMAGE_CANARY';$edited['announcements_prompt_image_reminder']='REMINDER_IMAGE_CANARY';
$cache->setValue($config,$edited);
try {
 $w->drafts=['Я жду вас 17.10.2026 19:00 МСК на https://mlp-evening.ru/'];$summaryBefore=$c->summaryCalls;$memoryBefore=$c->memoryCalls;
 $f['occurrence']['description']='EVENT_CANARY';$f['night']=['title'=>'NIGHT_CANARY'];$f['snapshot']['stories']=[['titles'=>['EPISODE_CANARY']]];
 $c->generateText($f,'reminder',179,'','OLD_DRAFT_CANARY');$instruction=end($w->calls)[0];
 check386(!str_contains($instruction,LLM\MemoryReplyPrompt::RULE),'MLP-483: disabled announcement memory has no uncertainty rule');
 check386($c->summaryCalls===$summaryBefore && $c->memoryCalls===$memoryBefore,'simple reminder skips neutral synopsis and memory calls');
 foreach (['COMMUNITY_CANARY','PUBLIC_CHAT_CANARY','EVENT_CANARY','NIGHT_CANARY','OLD_DRAFT_CANARY'] as $marker)check386(!str_contains($instruction,$marker),'disabled source absent from writer request: '.$marker);
 check386(str_contains($instruction,'Плейлист отключён') && str_contains($instruction,'17.10.2026 19:00') && str_contains($instruction,'https://mlp-evening.ru/'),'simple reminder retains mandatory schedule/link and explicit no-episode task');
 $image=$c->imageInstruction($f,'reminder','CAPTION_CANARY');
 check386(str_contains($image,'REMINDER_IMAGE_CANARY') && !str_contains($image,'MAIN_IMAGE_CANARY') && !str_contains($image,'crayon'),'reminder image uses its own prompt without disabled global style');
 foreach (['EPISODE_CANARY','EVENT_CANARY','NIGHT_CANARY','COMMUNITY_CANARY','PUBLIC_CHAT_CANARY','CAPTION_CANARY'] as $marker)check386(!str_contains($image,$marker),'disabled source absent from image request: '.$marker);
 $edited['announcements_image_reminder_use_chat']='1';$edited['announcements_image_reminder_use_memory']='1';$edited['announcements_image_reminder_use_caption']='1';$cache->setValue($config,$edited);
 $image=$c->imageInstruction($f,'reminder','CAPTION_CANARY');check386(str_contains($image,'PUBLIC_CHAT_CANARY') && str_contains($image,'COMMUNITY_CANARY') && str_contains($image,'CAPTION_CANARY'),'image context switches actually include selected data');
 $edited['announcements_image_reminder_use_style']='1';
 $edited['ai_image_style_prompt']='';$edited['ai_image_techniques']='SYNTHETIC_TECHNIQUE';$cache->setValue($config,$edited);
 $image=$c->imageInstruction($f,'reminder','CAPTION_CANARY');
 check386(str_starts_with($image,'SYNTHETIC_TECHNIQUE. Hand-made amateur artwork:'),'announcement fallback uses the shared approved style and configured technique');
 check386(str_contains($image,'Subject: REMINDER_IMAGE_CANARY') && substr_count($image,'Subject:')===1,'announcement instructions follow one correctly separated Subject marker');
 check386(!str_contains($image,'{technique}') && str_contains($image,'CAPTION_CANARY'),'announcement fallback resolves technique and preserves subject context');
 $edited['ai_image_style_prompt']='CUSTOM_STYLE {technique}. Subject:';$cache->setValue($config,$edited);
 $image=$c->imageInstruction($f,'reminder','CAPTION_CANARY');
 check386(str_starts_with($image,'CUSTOM_STYLE SYNTHETIC_TECHNIQUE. Subject:'),'configured announcement style still overrides fallback');
 unset($edited['announcements_prompt_image_main'],$edited['announcements_prompt_image_reminder']);$cache->setValue($config,$edited);$settings=Domain\AnnouncementSettings::values();
 check386($settings['announcements_prompt_image_main']==='LEGACY_IMAGE_CANARY' && $settings['announcements_prompt_image_reminder']==='LEGACY_IMAGE_CANARY','existing custom shared image prompt preserved in both new fields');
} finally {$cache->setValue($config,$initial);}
$catalogue=[['episode_id'=>1,'title'=>'Stare Master'],['episode_id'=>2,'title'=>'Part Two']];
$rows=[['episode_id'=>1,'title'=>'Stare Master','summary'=>'Summary one','source'=>'https://example.org/a'],['episode_id'=>2,'title'=>'Part Two','summary'=>'Summary two','source'=>'https://example.org/b']];
check386(AnnouncementSynopsis::decode(json_encode($rows),$catalogue,array_column($rows,'source'))!==null,'complete ordered summaries accepted');
check386(AnnouncementSynopsis::decode(json_encode(array_reverse($rows)),$catalogue,array_column($rows,'source'))===null,'summary order or identity mismatch rejected');
check386(AnnouncementSynopsis::decode(json_encode([$rows[0]]),$catalogue,array_column($rows,'source'))===null,'missing episode rejected');
check386(AnnouncementSynopsis::decode(json_encode($rows),$catalogue,['https://example.org/a'])===null,'invented citation absent from evidence rejected');
check386(count(AnnouncementSynopsis::catalogue([['ids'=>[1,2],'titles'=>['Part One','Part Two']]]))===2,'paired story has a synopsis for each part');
check386(AnnouncementSynopsis::catalogue([['ids'=>[1,2],'titles'=>['Part One']]])===[],'malformed snapshot rejected');
echo $fail?"FAIL: $fail\n":"ALL PASS\n";exit($fail?1:0);
}
