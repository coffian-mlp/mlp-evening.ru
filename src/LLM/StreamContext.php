<?php
namespace LLM;

use Domain\EventManager;
use Domain\PublicStreamStatus;

final class StreamContext
{
    public static function current(): string
    {
        $now = time();
        $status = ['state'=>'unknown'];
        $events = [];
        try {
            $status = (new PublicStreamStatus())->read($now, includeHistory: true);
            if (in_array($status['state'], ['live','offline'], true)) {
                $events = EventManager::expandOccurrences((new EventManager())->getAllRaw(), 2, $now);
            }
        } catch (\Throwable $e) {
            error_log('Stream context unavailable: '.get_class($e));
        }
        return self::line($status, $events, $now);
    }

    public static function line(array $status, array $events, int $now): string
    {
        $state = ($status['source'] ?? '') === 'self_hosted' ? $status['state'] : 'unknown';
        $text = 'состояние неизвестно, не делай выводов о начале или конце эфира.';
        if ($state === 'live') {
            $start = $status['live_since'];
            $text = 'идёт с '.MskClock::format($start,'H:i').' МСК ('.MskClock::delta($now-$start).').';
            $event = ScheduleData::snapshot($events, $now)['current'];
            // A finished slot is relevant only if it overlapped this broadcast.
            if (!$event) {
                foreach ($events as $slot) {
                    if ($slot['real_start_time'] <= $now && ScheduleData::endOf($slot) > $start) $event = $slot;
                }
            }
            if ($event) {
                $end = ScheduleData::endOf($event);
                $at = MskClock::format($end,'H:i').' МСК';
                $text .= $end > $now
                    ? " По расписанию закончится в $at, осталось ".MskClock::delta($end-$now).'.'
                    : " Время окончания по расписанию ($at) прошло, эфир продолжается.";
            }
        } elseif ($state === 'offline') {
            $text = 'сейчас эфира нет.';
            if (isset($status['ended_at'])) {
                $text .= ' Последний эфир ';
                if (isset($status['last_started_at'])) $text .= 'начался '.MskClock::format($status['last_started_at'],'d.m в H:i').' МСК и ';
                $text .= 'закончился '.MskClock::format($status['ended_at'],'d.m в H:i').' МСК.';
            }
            $next = ScheduleData::snapshot($events, $now)['next'];
            if ($next && $next['real_start_time'] <= $now+86400) {
                $at = $next['real_start_time'];
                $text .= ' Ближайший по расписанию '.MskClock::dayLabel($at,$now).' в '.MskClock::format($at,'H:i').' МСК.';
            }
        }
        return '[Эфир]: '.$text.' Используй, когда спрашивают или к месту, не объявляй время в каждом ответе.';
    }
}
