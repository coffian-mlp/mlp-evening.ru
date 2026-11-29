<?php
namespace LLM;

/** Explicit pilot preflight is required; no guessed endpoint, price or supported cap. */
final readonly class MemoryVerifierProfile
{
    public const RESERVATION = 500000;
    public const INPUT_CAP = 8192;
    public const OUTPUT_CAP = 256;
    private function __construct(public array $value, public string $hash, public int $limit, public string $identityHash) {}

    public static function fromJson(string $json): ?self
    {
        try{$p=json_decode($json,true,16,JSON_THROW_ON_ERROR);}catch(\Throwable $e){return null;}
        if(!is_array($p)||($p['provider']??'')!=='routerai'||($p['currency']??'')!=='RUB'
            ||($p['cap_confirmed']??false)!==true||($p['price_confirmed']??false)!==true
            ||($p['api_url']??'')!=='https://routerai.ru/api/v1/chat/completions')return null;
        foreach(['model','endpoint','price_revision']as$key)if(!is_string($p[$key]??null)||!preg_match('~^[A-Za-z0-9_./:@-]{1,120}$~D',$p[$key]))return null;
        foreach(['response_model','response_provider']as$key)if(MemoryVerifierIdentity::value($p[$key]??null)==='')return null;
        // Rates: integer micro-RUB per token (equivalent to integer RUB per million).
        foreach(['input_rate','output_rate']as$key)if(!is_int($p[$key]??null)||$p[$key]<1||$p[$key]>1000000)return null;
        $limit=$p['monthly_limit_microrub']??500000000;
        if(!is_int($limit)||$limit<0||$limit>500000000)return null;
        $worst=self::INPUT_CAP*$p['input_rate']+self::OUTPUT_CAP*$p['output_rate'];
        if($worst*130>self::RESERVATION*100)return null;
        $identity=array_intersect_key($p,array_flip(['provider','api_url','model','endpoint','currency','price_revision','input_rate','output_rate']));
        ksort($identity);
        return new self($p,hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR)),$limit,hash('sha256',json_encode([$p['model'],$p['endpoint'],$p['response_model'],$p['response_provider']],JSON_THROW_ON_ERROR)));
    }

    public function cost(int $input,int $output):int
    {
        return $input*$this->value['input_rate']+$output*$this->value['output_rate'];
    }
}
