<?php
namespace LLM;

use Social\TelegramBotException;
use Social\TelegramRequestMetrics;
use Infra\AnnouncementLog;

/** Process-local polling health; successful empty polls count as connectivity. */
final class TelegramPollMonitor
{
    private const SAMPLE_LIMIT=4096;
    private $clock;
    private $sink;
    private int $windowStart;
    private int $lastSuccess;
    private bool $warned=false;
    private int $outageFailures=0;
    private string $lastStage='other';
    private int $successes=0;
    private array $failures;
    private array $connect=[];
    private array $total=[];
    private float $connectMax=0;
    private float $totalMax=0;
    private int $longestOutage=0;

    public function __construct(?callable $clock=null,?callable $sink=null)
    {
        $this->clock=$clock??static fn()=>time();
        $this->sink=$sink??static function(string $event,array $data): void {
            (new AnnouncementLog())->record($event,[],null,$data);
            // systemd's SyslogLevelPrefix reads the priority from stderr.
            fwrite(STDERR,($event==='poll_outage'?'<4>':'<6>').'Lyra private bot '.$event.' '.json_encode($data,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
        };
        $this->lastSuccess=(int)($this->clock)();
        $this->windowStart=intdiv($this->lastSuccess,3600)*3600;
        $this->failures=array_fill_keys(TelegramRequestMetrics::STAGES,0);
    }

    public function isTransient(\Throwable $error): bool
    {
        return $error instanceof TelegramBotException
            && ($error->diagnostics['method']??null)==='getUpdates'
            && ($error->diagnostics['reason']??null)==='network'
            && ($error->diagnostics['http_status']??null)===0
            && in_array($error->diagnostics['curl_errno']??null,[5,6,7,16,18,28,35,52,55,56,92],true);
    }

    public function failure(TelegramBotException $error): void
    {
        $now=(int)($this->clock)();$this->rollHour($now);
        $stage=$error->diagnostics['stage']??'other';
        $this->lastStage=in_array($stage,TelegramRequestMetrics::STAGES,true)?$stage:'other';
        ++$this->failures[$this->lastStage];++$this->outageFailures;
        $this->checkOutage($now);
    }

    public function success(array $metrics): void
    {
        $now=(int)($this->clock)();$this->rollHour($now);$this->checkOutage($now);
        if($this->warned)$this->emit('poll_recovered',['duration_seconds'=>max(0,$now-$this->lastSuccess),'failure_count'=>$this->outageFailures,'last_stage'=>$this->lastStage]);
        ++$this->successes;
        $connect=TelegramRequestMetrics::seconds($metrics['connect_time']??0);
        $total=TelegramRequestMetrics::seconds($metrics['total_time']??0);
        if(count($this->connect)<self::SAMPLE_LIMIT){$this->connect[]=$connect;$this->total[]=$total;}
        $this->connectMax=max($this->connectMax,$connect);$this->totalMax=max($this->totalMax,$total);
        $this->lastSuccess=$now;$this->outageFailures=0;$this->warned=false;$this->lastStage='other';
    }

    /** Also called after non-network exceptions, without changing heartbeat or tick frequency. */
    public function check(): void
    {
        $now=(int)($this->clock)();$this->rollHour($now);$this->checkOutage($now);
    }

    private function checkOutage(int $now): void
    {
        $duration=max(0,$now-$this->lastSuccess);
        if($this->outageFailures>0 || $duration>=300)$this->longestOutage=max($this->longestOutage,$duration);
        if(!$this->warned && $duration>=300){
            $this->warned=true;
            $this->emit('poll_outage',['duration_seconds'=>$duration,'failure_count'=>$this->outageFailures,'last_stage'=>$this->lastStage]);
        }
    }

    private function rollHour(int $now): void
    {
        $hour=intdiv($now,3600)*3600;
        if($hour<=$this->windowStart)return;
        $end=$this->windowStart+3600;
        if($this->outageFailures>0 || $end-$this->lastSuccess>=300)$this->longestOutage=max($this->longestOutage,$end-$this->lastSuccess);
        $this->emit('poll_summary',['window_start'=>$this->windowStart,'window_end'=>$end,
            'successful_polls'=>$this->successes,'failures'=>$this->failures,'sample_count'=>count($this->connect),
            'connect_seconds'=>$this->stats($this->connect,$this->connectMax),'total_seconds'=>$this->stats($this->total,$this->totalMax),
            'longest_outage_seconds'=>$this->longestOutage]);
        // A suspended daemon emits one retained window, not an unbounded series of empty windows.
        $this->windowStart=$hour;$this->successes=0;$this->failures=array_fill_keys(TelegramRequestMetrics::STAGES,0);
        $this->connect=[];$this->total=[];$this->connectMax=0;$this->totalMax=0;$this->longestOutage=0;
    }

    private function stats(array $samples,float $max): array
    {
        if(!$samples)return ['median'=>0.0,'p95'=>0.0,'max'=>$max];
        sort($samples,SORT_NUMERIC);$n=count($samples);
        $median=$n%2?$samples[intdiv($n,2)]:($samples[$n/2-1]+$samples[$n/2])/2;
        return ['median'=>$median,'p95'=>$samples[(int)ceil($n*.95)-1],'max'=>$max];
    }

    private function emit(string $event,array $data): void
    {
        try{($this->sink)($event,$data);}catch(\Throwable $ignored){
            // Observability must never turn a completed request into a polling failure.
        }
    }
}
