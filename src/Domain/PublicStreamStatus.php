<?php
namespace Domain;

use Infra\StreamHealthProbe;

/** One worker writes an atomic private snapshot; public reads never contact MediaMTX. */
final class PublicStreamStatus
{
    private const PREFIX="<?php http_response_code(404); exit; ?>\n";
    private string $path;
    private $probe;
    private $settings;

    public function __construct(?string $path=null, ?callable $probe=null, ?callable $settings=null)
    {
        $this->path=$path??dirname(__DIR__,2).'/cache/public-stream-status.php';
        $this->probe=$probe??static fn($path)=>(new StreamHealthProbe())->sample($path,true);
        $this->settings=$settings??static function(){
            // Long-running workers must see changes both before and after probing.
            \Infra\ConfigManager::getInstance()->flushCache();
            return SelfHostedStream::settings();
        };
    }

    public static function current(): array { return (new self())->read(time()); }

    /** Serialize invalidation with the observer so rapid source toggles cannot revive a snapshot. */
    public static function invalidate(): void
    {
        $cache=new self();
        $lock=fopen($cache->path.'.lock','c');
        if(!$lock)throw new \RuntimeException('Stream status lock unavailable');
        try{
            if(!flock($lock,LOCK_EX))throw new \RuntimeException('Stream status lock unavailable');
            if(is_file($cache->path)&&!unlink($cache->path))throw new \RuntimeException('Stream status invalidation failed');
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }

    private function identity(array $settings): string { return $settings['source'].':'.$settings['url']; }

    private function load(): array
    {
        if(!is_file($this->path)||filesize($this->path)>16384)return [];
        $raw=@file_get_contents($this->path);
        $data=is_string($raw)&&str_starts_with($raw,self::PREFIX)?json_decode(substr($raw,strlen(self::PREFIX)),true):null;
        return is_array($data)?$data:[];
    }

    public function observe(?int $now=null): void
    {
        $now??=time();
        $lock=fopen($this->path.'.lock','c');
        if(!$lock)throw new \RuntimeException('Stream status lock unavailable');
        $temp=null;
        try{
            if(!flock($lock,LOCK_EX|LOCK_NB))return;
            $settings=($this->settings)();$sample=['state'=>'unknown'];
            if($settings['source']==='self_hosted')$sample=($this->probe)(explode('/',$settings['url'])[2]);
            // Re-read after network I/O: a source switch must never publish old observations.
            $current=($this->settings)();
            if($this->identity($current)!==$this->identity($settings)){$settings=$current;$sample=['state'=>'unknown'];}
            $next=PublicStreamStatusPolicy::observe($this->load(),$sample,$now,$this->identity($settings));
            $temp=tempnam(dirname($this->path),'.stream-status-');
            if($temp===false || !chmod($temp,0640) || file_put_contents($temp,self::PREFIX.json_encode($next,JSON_THROW_ON_ERROR))===false || !rename($temp,$this->path))throw new \RuntimeException('Stream status cache write failed');
            $temp=null;
        }finally{if($temp!==null&&is_file($temp))unlink($temp);flock($lock,LOCK_UN);fclose($lock);}
    }

    public function read(?int $now=null, bool $includeHistory=false): array
    {
        $now??=time();$settings=($this->settings)();$r=$this->load();
        $unknown=['source'=>$settings['source'],'state'=>'unknown','observed_at'=>$now,'expires_at'=>$now,'revision'=>0,'live_since'=>null,'ended_at'=>null];
        if(($r['identity']??'')!==$this->identity($settings) || !in_array($r['state']??'', ['live','offline','degraded','unknown'],true)
            || !is_int($r['observed_at']??null) || !is_int($r['expires_at']??null) || !is_int($r['revision']??null)
            || $r['observed_at']>$now || $r['expires_at']!==$r['observed_at']+35 || $r['expires_at']<=$now
            || ($r['state']==='live' && (!is_int($r['live_since']??null)||$r['live_since']<=0||$r['live_since']>$r['observed_at'])))return $unknown;
        $result=['source'=>$settings['source'],'state'=>$settings['source']==='self_hosted'?$r['state']:'unknown',
            'observed_at'=>$r['observed_at'],'expires_at'=>$r['expires_at'],'revision'=>$r['revision'],'live_since'=>$r['state']==='live'?$r['live_since']:null,
            'ended_at'=>$settings['source']==='self_hosted'&&$r['state']==='offline'&&is_int($r['ended_at']??null)&&$r['ended_at']>0&&$r['ended_at']<=$r['observed_at']?$r['ended_at']:null];
        $start=$r['last_started_at']??null;
        if($includeHistory && $result['ended_at']!==null && is_int($start) && $start>0 && $start<=$result['ended_at']){
            $result['last_started_at']=$start;
        }
        return $result;
    }
}
