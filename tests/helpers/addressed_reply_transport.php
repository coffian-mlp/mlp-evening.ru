<?php
namespace Tests {
    /** Deterministic transport and clock; no network or real provider credentials. */
    final class AddressedTransport {
        public static float $now = 1000;
        public static array $steps = [];
        public static array $calls = [];
        public static function reset(array $steps): void {
            self::$now = 1000; self::$steps = $steps; self::$calls = [];
        }
        public static function run(callable $work): mixed {
            return \LLM\RequestDeadline::within(1000000, $work, static fn() => self::$now);
        }
    }
}
namespace LLM {
    function curl_init($url) { return (object)['url'=>$url,'options'=>[],'code'=>200,'errno'=>0,'error'=>'','seconds'=>0]; }
    function curl_setopt($ch,$key,$value) { $ch->options[$key]=$value; return true; }
    function curl_setopt_array($ch,$options) { $ch->options=$options+$ch->options; return true; }
    function curl_getinfo($ch,$key) { return $key===CURLINFO_HTTP_CODE ? $ch->code : $ch->seconds; }
    function curl_errno($ch) { return $ch->errno; }
    function curl_error($ch) { return $ch->error; }
    function curl_close($ch) {}
    function usleep($microseconds) { \Tests\AddressedTransport::$now += $microseconds / 1000000; }
    function sleep($seconds) { \Tests\AddressedTransport::$now += $seconds; return 0; }
    function curl_exec($ch) {
        $step=array_shift(\Tests\AddressedTransport::$steps);
        $payload=json_decode($ch->options[CURLOPT_POSTFIELDS],true,512,JSON_THROW_ON_ERROR);
        $timeout=(float)(($ch->options[CURLOPT_TIMEOUT_MS]??($ch->options[CURLOPT_TIMEOUT]*1000))/1000);
        \Tests\AddressedTransport::$calls[]=['model'=>$payload['model']??$payload['modelUri'],'payload'=>$payload,'messages'=>$payload['messages'],'timeout'=>$timeout,'start'=>\Tests\AddressedTransport::$now];
        if($step===null)throw new \LogicException('Unexpected synthetic model request');
        $seconds=min($step['seconds']??1,$timeout);
        $ch->seconds=$seconds;
        if (isset($step['during'])) {
            \Tests\AddressedTransport::$now += $seconds / 2;
            ($step['during'])();
            $progress = $ch->options[CURLOPT_XFERINFOFUNCTION] ?? null;
            if ($progress && !($ch->options[CURLOPT_NOPROGRESS] ?? true) && $progress($ch, 0, 0, 0, 0)) {
                $ch->seconds = $seconds / 2;
                $ch->errno = CURLE_ABORTED_BY_CALLBACK;
                $ch->error = 'Transfer aborted by progress callback';
                return false;
            }
            \Tests\AddressedTransport::$now += $seconds / 2;
        }
        else \Tests\AddressedTransport::$now+=$seconds;
        if (isset($step['transport_error'])) {
            $ch->errno = 6;
            $ch->error = $step['transport_error'];
            return false;
        }
        if(!empty($step['error'])||($step['seconds']??1)>$timeout){
            $ch->errno=28;
            $ch->error='Operation timed out after '.(int)round($seconds*1000).' milliseconds with 154 bytes received PRIVATE_PROVIDER_SENTINEL';
            return false;
        }
        if (isset($step['raw'])) return $step['raw'];
        if (isset($step['body'])) return json_encode($step['body']);
        return json_encode(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>$step['text']??'Синтетический ответ.']]],'usage'=>['prompt_tokens'=>100,'completion_tokens'=>20,'total_tokens'=>120]]);
    }
}
