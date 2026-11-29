<?php
namespace LLM;

/** Request IDs and response display identities are separate, exact metadata fields. */
final class MemoryVerifierIdentity
{
    public const VERSION = 'routerai-identity-v2';

    public static function value(mixed $value):string
    {
        return is_string($value)&&preg_match('~^[A-Za-z0-9 _./:@|()+-]{1,190}$~D',$value)?$value:'';
    }

    public static function inspect(MemoryVerifierProfile $profile,array $body):array
    {
        $model=self::value($body['model']??null);$provider=self::value($body['provider']??null);
        $matched=$model!==''&&$provider!==''&&hash_equals($profile->value['response_model'],$model)
            &&hash_equals($profile->value['response_provider'],$provider);
        return ['matched'=>$matched,'actual_model'=>$model,'actual_provider'=>$provider,
            'resolved_endpoint'=>$matched?$profile->value['endpoint']:'',
            'identity_status'=>$matched?'matched':'mismatch','identity_revision'=>self::VERSION];
    }
}
