<?php
require_once __DIR__.'/integration_helpers.php';

use Domain\PublicStreamStatus;
use Domain\PublicStreamStatusPolicy;
use LLM\StreamContext;

date_default_timezone_set('America/New_York');
$start = strtotime('2026-12-18 23:00:00 +0300');
$now = $start + 226 * 60;
$events = [['real_start_time'=>$start, 'duration_minutes'=>240]];
$live = ['source'=>'self_hosted','state'=>'live','live_since'=>$start];
$line = StreamContext::line($live, $events, $now);
check(str_starts_with($line, '[Эфир]: идёт с 23:00 МСК (3 ч 46 мин). По расписанию закончится в 03:00 МСК, осталось 14 мин.'), 'Midnight crossing in Moscow');
check(str_contains($line, 'не объявляй'), 'Use only when relevant');
check(str_contains(StreamContext::line($live, $events, $start+14400), 'эфир продолжается'), 'Overrun at scheduled end');
check(!str_contains(StreamContext::line($live, [], $now), 'закончится'), 'No invented end');
foreach (['unknown','degraded','external'] as $case) {
    $status = $case === 'external' ? ['source'=>'external','state'=>'offline'] : ['source'=>'self_hosted','state'=>$case];
    $line = StreamContext::line($status, $events, $now);
    check(str_contains($line, 'неизвестно') && !str_contains($line, 'законч'), $case);
}
$offline = ['source'=>'self_hosted','state'=>'offline','ended_at'=>$now,'last_started_at'=>$start];
$event = ['real_start_time'=>$now+86400,'duration_minutes'=>60];
$line = StreamContext::line($offline, [$event], $now);
check(str_contains($line, '18.12 в 23:00 МСК') && str_contains($line, '19.12 в 02:46 МСК'), 'Actual previous interval');
check(str_contains($line, 'завтра в 02:46 МСК'), 'Next within 24h inclusive');
$event['real_start_time']++;
check(!str_contains(StreamContext::line($offline, [$event], $now), 'завтра'), 'Beyond 24h');
$path = tempnam(sys_get_temp_dir(), 'mlp547');
try {
    $service = new PublicStreamStatus($path, static fn()=>throw new Exception('unexpected probe'),
        static fn()=>['source'=>'self_hosted','url'=>'/live/test']);
    $r = [];
    foreach (['a','b','degraded','down','down'] as $i=>$step) {
        $sample = match ($step) {
            'down'=>['state'=>'down','reason'=>'no_source'],
            'degraded'=>['state'=>'degraded'],
            default=>['state'=>'live','progress'=>$step,'started_at'=>$start],
        };
        $r = PublicStreamStatusPolicy::observe($r, $sample, $now+$i*20, 'self_hosted:/live/test');
    }
    $save = static fn($row)=>file_put_contents($path, "<?php http_response_code(404); exit; ?>\n".json_encode($row));
    $save($r);
    $public = $service->read($now+80);
    check($public['state']==='offline' && $public['live_since']===null && !array_key_exists('last_started_at',$public), 'Public DTO unchanged');
    check($service->read($now+80,true)['last_started_at']===$start, 'Start survives degradation and absence');
    unset($r['last_started_at']);
    $save($r);
    check($public===$service->read($now+80) && !isset($service->read($now+80,true)['last_started_at']), 'Legacy cache');
} finally { unlink($path); }
it_done();
