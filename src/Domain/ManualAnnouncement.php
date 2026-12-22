<?php
namespace Domain;

use LLM\AnnouncementContent;

/** Plain Telegram posts. Only the server can supply the author and stored image path. */
final class ManualAnnouncement
{
    public static function prefix(string $kind, int $number): string
    {
        return ($kind==='main'?'#'.$number:'Notificatio '.AnnouncementContent::roman($number))."\n\n";
    }

    public static function settings(array $r): array
    {
        $facts=json_decode($r['facts_json']??'{}',true,512,JSON_THROW_ON_ERROR);
        return ($r['kind']??'')==='manual' ? $facts : ($facts['manual_roles'][$r['kind']??'']??[]);
    }

    public static function isManual(array $r): bool
    {
        return ($r['kind']??'')==='manual' || self::settings($r)!==[];
    }

    public static function error(array $r, string $code): string
    {
        return AnnouncementError::describe($code,self::settings($r) ?: json_decode($r['facts_json'],true,512,JSON_THROW_ON_ERROR));
    }

    public static function body(array $r): string
    {
        $text=$r['caption']??'';
        if ($r['kind']==='manual') return $text;
        $prefix=self::prefix($r['kind'],(int)$r['stream_number']);
        return str_starts_with($text,$prefix)?substr($text,strlen($prefix)):$text;
    }

    public static function limit(string $imageMode): int
    {
        return $imageMode==='none' ? 4096 : 1024;
    }

    public static function validCaption(string $caption, string $imageMode): bool
    {
        return mb_check_encoding($caption,'UTF-8') && !str_contains($caption,"\0")
            && preg_match('/\S/u',$caption) && AnnouncementContent::captionUnits($caption)<=self::limit($imageMode);
    }

    private static function moscow(string $local): int
    {
        $format='Y-m-d\TH:i';
        $date=\DateTimeImmutable::createFromFormat('!'.$format,$local,new \DateTimeZone('Europe/Moscow'));
        if (!$date || $date->format($format)!==$local || $date->format('Y')<'1001') {
            throw new \InvalidArgumentException('Укажи корректную дату и время по Москве.');
        }
        return $date->getTimestamp();
    }

    public static function parse(array $input, int $authorId, ?array $currentRevision=null, ?string $uploadedPath=null): array
    {
        foreach (['due_at','expires_at','caption','text_mode','image_mode','text_prompt','image_prompt'] as $key) {
            if (isset($input[$key]) && (!is_string($input[$key]) || !mb_check_encoding($input[$key],'UTF-8') || str_contains($input[$key],"\0"))) {
                throw new \InvalidArgumentException('Некорректный формат данных анонса.');
            }
        }
        $due=self::moscow($input['due_at']??'');
        $expires=($input['expires_at']??'')==='' ? $due+86400 : self::moscow($input['expires_at']);
        if ($expires<=max($due,time()) || $expires>253402300799) {
            throw new \InvalidArgumentException('Укажи срок позже времени публикации и текущего времени.');
        }
        $text=$input['text_mode']??'';
        $image=$input['image_mode']??'';
        if (!in_array($text,['manual','generate'],true) || !in_array($image,['none','upload','generate'],true)) {
            throw new \InvalidArgumentException('Выбери способ подготовки текста и картинки.');
        }
        $assignment=$text==='generate'?trim($input['text_prompt']??''):'';
        $description=$image==='generate'?trim($input['image_prompt']??''):'';
        if ($text==='generate' && !preg_match('/\S/u',$assignment)) throw new \InvalidArgumentException('Напиши задание для текста.');
        if (max(AnnouncementContent::captionUnits($assignment),AnnouncementContent::captionUnits($description))>2000) {
            throw new \InvalidArgumentException('Сократи каждое задание до 2000 единиц UTF-16.');
        }
        $old=$currentRevision ? self::settings($currentRevision) : [];
        if ($currentRevision && !$old && $currentRevision['image_path']) $old['image_mode']='upload';
        $facts=['manual'=>true,'text_mode'=>$text,'text_prompt'=>$assignment,'image_mode'=>$image,
            'image_prompt'=>$description,'author_id'=>$old['author_id']??$authorId,'editor_id'=>$authorId];
        // Reuse only the server-side result of an unchanged assignment.
        $caption=$input['caption']??'';
        if ($text==='generate') {
            $caption=($old['text_mode']??'')===$text && $old['text_prompt']===$assignment && $currentRevision['caption']!==null ? self::body($currentRevision) : null;
        }
        if ($caption!==null && !self::validCaption($caption,$image)) {
            throw new \InvalidArgumentException('Заполни текст поста. Лимит Telegram — '.self::limit($image).' единиц UTF-16.');
        }
        $path=null;
        if ($image==='upload') {
            $path=$uploadedPath??(($old['image_mode']??'')==='upload'?$currentRevision['image_path']:null);
            if (!$path) throw new \InvalidArgumentException('Выбери файл изображения.');
        } elseif ($image==='generate' && ($old['image_mode']??'')===$image && $old['image_prompt']===$description) {
            $path=$currentRevision['image_path'];
        }
        return ['facts'=>$facts,'due_at'=>gmdate('Y-m-d H:i:s',$due),'expires_at'=>gmdate('Y-m-d H:i:s',$expires),
            'caption'=>$caption,'image_path'=>$path];
    }

    public static function ready(array $r): bool
    {
        if (!self::isManual($r)) return !empty($r['caption']) && !empty($r['image_path']);
        $facts=self::settings($r);
        if ($r['kind']!=='manual' && (self::body($r)===$r['caption'] || !preg_match('/\S/u',self::body($r)))) return false;
        $mode=$facts['image_mode']??'';
        return ($facts['manual']??false)===true && self::validCaption($r['caption']??'',$mode)
            && match ($mode) {
                'none'=>$r['image_path']===null,
                'upload','generate'=>!empty($r['image_path']),
                default=>false,
            };
    }

    public static function title(array $r): string
    {
        $line=preg_split('/\R/u',trim($r['caption']??''),2)[0];
        return $line==='' ? 'Текст готовится' : mb_strimwidth($line,0,90,'…','UTF-8');
    }

    public static function canRegenerate(array $r, string $part): bool
    {
        if (!self::isManual($r)) return true;
        $facts=self::settings($r);
        $text=$facts['text_mode']==='generate';
        $image=$facts['image_mode']==='generate';
        return match ($part) {
            'text'=>$text, 'image'=>$image && $r['caption']!==null, 'both'=>$text && $image,
            default=>false,
        };
    }
}
