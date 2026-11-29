<?php
namespace Domain;

/** Public stream observations are independent of calendar runs and incident escalation. */
final class PublicStreamStatusPolicy
{
    public static function observe(array $previous, array $sample, int $now, string $identity): array
    {
        $continuous=($previous['identity']??'')===$identity && isset($previous['observed_at'])
            && $previous['observed_at']<$now && $now-$previous['observed_at']<=35;
        $old=$continuous?$previous:[];
        $r=['identity'=>$identity,'source'=>str_starts_with($identity,'self_hosted:')?'self_hosted':'external',
            'state'=>'unknown','observed_at'=>$now,'expires_at'=>$now+35,
            'revision'=>max((int)($previous['revision']??0)+1,$now*1000),'live_since'=>null];
        if($r['source']!=='self_hosted')return $r;
        if(($sample['state']??'unknown')==='live' && is_string($sample['progress']??null) && $sample['progress']!==''){
            $r['progress']=$sample['progress'];
            $r['progress_at']=($old['progress']??null)===$r['progress']?($old['progress_at']??$now):$now;
            $advanced=isset($old['progress']) && $old['progress']!==$r['progress'];
            if($now-$r['progress_at']>=30)$r['state']='degraded';
            elseif($advanced || in_array($old['state']??'', ['live','degraded'],true))$r['state']=$advanced?'live':$old['state'];
            if($r['state']==='live'){
                $start=$sample['started_at']??null;
                $r['live_since']=is_int($start)&&$start>0&&$start<=$now?$start:($old['live_since']??$now);
            }
        }elseif(($sample['state']??'')==='down' && ($sample['reason']??'')==='no_source'){
            $r['absent_since']=$old['absent_since']??$now;
            if($now-$r['absent_since']>=20)$r['state']='offline';
        }elseif(($sample['state']??'')==='degraded')$r['state']='degraded';
        return $r;
    }
}
