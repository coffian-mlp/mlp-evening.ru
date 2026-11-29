<?php
namespace LLM;

/** Separate utility profile: no common fallback/debug/retry/vision/tool path. */
final class MemoryVerifierProvider
{
    public function __construct(private MemoryVerifierProfile $profile,private string $key,private ?\Closure $transport=null){}

    public function request(MemoryVerificationInput $input,float $deadline):array
    {
        return RequestDeadline::within($deadline,function()use($input,$deadline){
            if(RequestDeadline::expired())return ['body'=>[],'code'=>0,'error'=>true,'reason'=>'timeout'];
            $p=$this->profile->value;
            $payload=self::payload($this->profile,$input);
            if($this->transport!==null)return ($this->transport)($payload,$deadline);
            if($this->key==='')return ['body'=>[],'code'=>0,'error'=>true,'reason'=>'configuration'];
            $ch=null;$raw='';
            try{
                $ch=curl_init($p['api_url']);
                curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
                    CURLOPT_POSTFIELDS=>json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
                    CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$this->key,'Content-Type: application/json'],
                    CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                    CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$raw):int{
                        if(strlen($raw)+strlen($chunk)>65536)return 0;$raw.=$chunk;return strlen($chunk);
                    }]);
                RequestDeadline::applyCurl($ch,5);
                $response=curl_exec($ch);
                // Namespaced test transports return a string; native cURL uses the bounded writer above.
                if(is_string($response)&&$response!=='')$raw=$response;
                $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$errno=curl_errno($ch);
                if($errno||$response===false||RequestDeadline::expired())return ['body'=>[],'code'=>$code,'error'=>true,'reason'=>$errno===28||RequestDeadline::expired()?'timeout':'transport_error'];
                if(strlen($raw)>65536)return ['body'=>[],'code'=>$code,'error'=>true,'reason'=>'invalid_result'];
                try{$body=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(\Throwable $e){$body=[];}
                return ['body'=>is_array($body)?$body:[],'code'=>$code,'error'=>$code<200||$code>=300,'reason'=>$code>=200&&$code<300?'ok':'http_error'];
            }catch(\Throwable $e){return ['body'=>[],'code'=>0,'error'=>true,'reason'=>'transport_error'];}
            finally{if($ch!==null)curl_close($ch);}
        });
    }
    public static function payload(MemoryVerifierProfile $profile,MemoryVerificationInput $input):array {
        $p=$profile->value;
        return ['model'=>$p['model'],'messages'=>$input->messages,'temperature'=>0,'max_tokens'=>$profile->outputCap,
            'reasoning'=>['enabled'=>false,'exclude'=>true],'response_format'=>($p['response_format']??'json_object')==='json_schema'
                ?['type'=>'json_schema','json_schema'=>['name'=>'memory_verdict_v2','strict'=>true,'schema'=>MemoryVerificationResult::schema()]]:['type'=>'json_object'],
            'provider'=>['order'=>[$p['endpoint']],'only'=>[$p['endpoint']],'allow_fallbacks'=>false]];
    }

}
