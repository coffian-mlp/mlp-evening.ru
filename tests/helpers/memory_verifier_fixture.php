<?php
/** Synthetic configuration only. Never imports production config or credentials. */
function verifierProfile(array $changes=[]): LLM\MemoryVerifierProfile {
    return LLM\MemoryVerifierProfile::fromJson(verifierProfileJson($changes));
}
function verifierProfileJson(array $changes=[]):string {
    return json_encode(array_replace(['provider'=>'routerai','model'=>'synthetic/verifier','api_url'=>'https://routerai.ru/api/v1/chat/completions',
        'response_model'=>'synthetic/verifier','response_provider'=>'synthetic-endpoint','endpoint'=>'synthetic-endpoint','currency'=>'RUB','price_revision'=>'synthetic-v1','input_rate'=>32,'output_rate'=>267,
        'cap_confirmed'=>true,'price_confirmed'=>true,'monthly_limit_microrub'=>500000000],$changes),JSON_THROW_ON_ERROR);
}
function verifierSettings():void{
    Infra\ConfigManager::getInstance()->setOption('ai_memory_verifier_profile',verifierProfileJson());
}
function verifierBody(string $verdict='uncertain',?array $usage=null):array {
    return ['model'=>'synthetic/verifier','provider'=>'synthetic-endpoint','choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode(['verdict'=>$verdict,'coverage'=>'none','claims'=>[]])]]],
        'usage'=>$usage??['prompt_tokens'=>100,'completion_tokens'=>20,'total_tokens'=>120]];
}
