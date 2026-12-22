<?php
/** Synthetic one-tick daemon harness; no application configuration or transport is loaded. */
namespace Infra {
    final class ConfigManager {
        public static int $heartbeats=0;
        public static function getInstance(): self {return new self();}
        public function flushCache(): void {}
        public function setOption(string $key,string $value): void {if($key==='lyra_bot_heartbeat')++self::$heartbeats;}
    }
    final class Database {
        public static function connectionLost(\Throwable $e): bool {return $e instanceof \mysqli_sql_exception&&$e->getCode()===2006;}
    }
    final class AnnouncementLog {
        public static array $events=[];
        public function record(string $event,array $revision=[],?\Throwable $error=null,array $data=[]): bool {self::$events[]=$event;return true;}
    }
}
namespace Domain {
    final class AnnouncementStore {}
    final class AnnouncementSettings {
        public static function fingerprint(array $settings): string {return 'synthetic';}
        public static function values(): array {return ['announcements_token'=>'synthetic','announcements_enabled'=>'0'];}
        public static function client(array $settings): \stdClass {return new \stdClass();}
    }
}
namespace LLM {
    final class LyraBotPoller {
        public function __construct($store,$client,$editor,$writer,$timeout,private TelegramPollMonitor $monitor) {}
        public function tick(): void {
            $mode=getenv('MLP488_PROBE');
            if($mode==='logic')throw new \RuntimeException('synthetic');
            if($mode==='database')throw new \mysqli_sql_exception('synthetic',2006);
            if($mode==='busy')throw new BotPollBusy();
            if($mode==='success'){$this->monitor->success(['connect_time'=>.1,'total_time'=>20.2]);return;}
            $e=new \Social\TelegramBotException('synthetic',false,['method'=>$mode==='send'?'sendMessage':'getUpdates','reason'=>$mode==='http'?'rate_limit':'network','http_status'=>$mode==='http'?429:0,'curl_errno'=>$mode==='http'?0:28,'stage'=>'connection']);
            if($mode!=='send')$this->monitor->failure($e);
            throw $e;
        }
    }
}
namespace {
    register_shutdown_function(static function(){echo json_encode(['heartbeats'=>\Infra\ConfigManager::$heartbeats,'events'=>\Infra\AnnouncementLog::$events])."\n";});
    require __DIR__.'/../../lyra_bot_worker.php';
}
