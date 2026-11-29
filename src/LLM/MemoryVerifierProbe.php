<?php
namespace LLM;

/** One explicitly authorized public synthetic probe; development never uses these two-form rules. */
final class MemoryVerifierProbe
{
    private const QUESTION='Did the synthetic participant choose a blue lamp?';
    private const DRAFT='The synthetic participant chose a blue lamp.';
    public static function isInput(MemoryVerificationInput $input):bool
    {
        $expected=MemoryVerificationInput::build(self::QUESTION,self::DRAFT,new MemoryEvidenceBundle([],'complete','',''),[],MemoryVerificationInput::PROMPT_V3);
        return $input->messages===$expected->messages;
    }
    public static function identity(MemoryVerifierProfile $p,array $body):array
    {
        $model=MemoryVerifierIdentity::value($body['model']??null);$provider=MemoryVerifierIdentity::value($body['provider']??null);
        $matched=$p->value['model']==='openai/gpt-4.1-mini'&&$p->value['endpoint']==='openai'&&$p->value['response_provider']==='OpenAI'&&$provider==='OpenAI'&&in_array($model,['openai/gpt-4.1-mini','gpt-4.1-mini'],true);
        return ['matched'=>$matched,'actual_model'=>$model,'actual_provider'=>$provider,'resolved_endpoint'=>$matched?'openai':'','identity_status'=>$matched?'matched':'mismatch'];
    }
    public static function run(?MemoryVerifierProvider $provider=null,?MemoryVerifierDatabase $database=null):array
    {
        if(PHP_SAPI!=='cli')throw new \RuntimeException('probe_cli_only');
        $turn=new MemoryVerificationTurn(['path'=>'worker','task'=>'mention','question'=>self::QUESTION],'observe');
        $turn->bundle=new MemoryEvidenceBundle([],'complete','','');$turn->draftReadyAt=RequestDeadline::now();$turn->eligibilityReason='candidate_memory_claim';
        return (new MemoryReplyVerifier())->verify($turn,self::DRAFT,'probe_v3',$provider,$database,static fn()=>[]);
    }
}
