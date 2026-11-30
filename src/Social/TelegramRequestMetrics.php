<?php
namespace Social;

/** Whitelist-only request diagnostics; never retain curl URLs, addresses or messages. */
final class TelegramRequestMetrics
{
    public const STAGES = ['connection','tls','response','body','other'];
    public const TIMES = ['namelookup_time','connect_time','appconnect_time','starttransfer_time','total_time'];
    private const METHODS = ['getMe','getChat','getChatMember','getWebhookInfo','getUpdates','sendPhoto','sendMessage','answerCallbackQuery'];

    public static function capture(string $method,array $response): array
    {
        $metrics=['method'=>in_array($method,self::METHODS,true)?$method:'unknown',
            'curl_errno'=>max(0,min(9999,(int)($response['errno']??0))),
            'http_status'=>max(0,min(9999,(int)($response['status']??0)))];
        foreach(self::TIMES as $key)$metrics[$key]=self::seconds($response['timings'][$key]??0);
        $metrics['stage']='other';
        if($metrics['curl_errno']!==0 && isset($response['timings']) && is_array($response['timings'])){
            $metrics['stage']=$metrics['connect_time']<=0?'connection':($metrics['appconnect_time']<=0?'tls':($metrics['starttransfer_time']<=0?'response':'body'));
        }
        return $metrics;
    }

    public static function seconds(mixed $value): float
    {
        return (is_int($value)||is_float($value)) && is_finite((float)$value)?round(max(0,min(86400,(float)$value)),6):0.0;
    }
}
