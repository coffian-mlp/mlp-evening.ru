<?php
namespace LLM;

/** Shadow diagnostics only: no reference to publication, reactions, search or answer mutation. */
final class MemoryReplyVerifier
{
    public const REASONS=[...MemoryVerificationPolicy::REASONS,'verifier_unhealthy','ok','invalid_result','timeout','transport_error','http_error','configuration','price_unknown',
        'budget_unavailable','budget_exhausted','duplicate_attempt','input_too_large','sources_changed','reactive_backlog',
        'identity_mismatch','deadline','mode_off','cap_exceeded','pilot_limit'];

    public function verify(MemoryVerificationTurn $turn,string $draft,string $purpose='shadow',?MemoryVerifierProvider $provider=null,
        ?MemoryVerifierDatabase $database=null,?\Closure $sourceCheck=null):array
    {
        $ready=$turn->draftReadyAt??RequestDeadline::now();
        $deadline=min($ready+5,$turn->generationDeadline??INF,RequestDeadline::at()??INF);
        $turn->verificationDeadline=$deadline;
        $out=['reason'=>'configuration','attempt_id'=>null,'prompt_revision'=>MemoryVerificationInput::PROMPT,'schema_revision'=>MemoryVerificationResult::VERSION,
            'provider'=>'routerai','model'=>'','endpoint'=>'','usage_id'=>null,'input_tokens'=>null,'output_tokens'=>null,'reservation_microrub'=>0,
            'cost_microrub'=>null,'financial_state'=>'none','month'=>'','result'=>null,'invalid_code'=>'','input_completeness'=>'none','verifier_sources'=>[],'identity_revision'=>MemoryVerifierIdentity::VERSION,'identity_status'=>'not_checked','actual_model'=>'','actual_provider'=>'','resolved_endpoint'=>'','expected_response_model'=>'','expected_response_provider'=>'','total_ms'=>0,'http_ms'=>0,'prepare_ms'=>0,'reserve_ms'=>0,'settle_ms'=>0];
        RequestDeadline::within($deadline,function()use($turn,$draft,$purpose,$provider,$database,$sourceCheck,$ready,&$out){
            $db=$database;$ledger=null;$reserved=false;$started=false;
            try{
                if(RequestDeadline::at()-RequestDeadline::now()<1.3){$out['reason']='deadline';return $out;}
                $db??=new MemoryVerifierDatabase();
                if(!str_starts_with($turn->eligibilityReason,'candidate_')){$out['reason']=$turn->eligibilityReason;return $out;}
                if(JobQueue::hasReactiveDueBounded($db)){$out['reason']='reactive_backlog';return $out;}
                $settings=$this->settings($db);
                if($purpose==='shadow'&&$settings['mode']!=='shadow'){$out['reason']='mode_off';return $out;}
                $profile=MemoryVerifierProfile::fromJson($settings['profile']);
                if(!$profile){$out['reason']='price_unknown';return $out;}
                if(!$provider&&$settings['key']==='')return $out;
                $out['prompt_revision']=$profile->promptRevision;
                $out['model']=$profile->value['model'];$out['endpoint']=$profile->value['endpoint'];
                $out['expected_response_model']=$profile->value['response_model'];$out['expected_response_provider']=$profile->value['response_provider'];
                $bundle=$turn->bundle??new MemoryEvidenceBundle([],'none','','');
                $aliases=$sourceCheck?($sourceCheck)($bundle):(new MemoryVerifierSources($db))->current($bundle,$turn->scope['actor_ids']??[]);
                if($aliases===null){$out['reason']='sources_changed';return $out;}
                $input=MemoryVerificationInput::build((string)($turn->scope['question']??''),$draft,$bundle,$aliases,$profile->promptRevision);
                if(!$input||strlen(json_encode(MemoryVerifierProvider::payload($profile,$input),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))>8192){$out['reason']='input_too_large';return $out;}
                if($purpose==='probe_v3'&&!MemoryVerifierProbe::isInput($input))return $out;
                $out['input_completeness']=$input->completeness;
                foreach(array_slice($bundle->fragments,0,6)as$i=>$fragment)$out['verifier_sources'][]=['ref'=>'S'.($i+1),
                    'type'=>$fragment['type'],'id'=>(int)$fragment['id'],'revision'=>(int)($fragment['revision']??0),'signature'=>$fragment['signature']??''];
                $out['prepare_ms']=(int)ceil((RequestDeadline::now()-$ready)*1000);$reserveStart=RequestDeadline::now();
                $attempt=bin2hex(random_bytes(16));$out['attempt_id']=$attempt;$out['month']=gmdate('Y-m-01');
                $ledger=new MemoryVerifierLedger($db);$reason=$ledger->reserve($attempt,$purpose,$profile,$out['month']);
                if($reason!=='reserved'){$out['reason']=$reason;return $out;}
                $reserved=true;$out['reservation_microrub']=$profile->reservation;$out['financial_state']='reserved';
                // Fresh mode and price directly from DB; cached worker config never authorizes a new HTTP.
                $fresh=$this->settings($db);$freshProfile=MemoryVerifierProfile::fromJson($fresh['profile']);
                if($purpose==='shadow'&&$fresh['mode']!=='shadow'){$out['reason']='mode_off';return $out;}
                if(!$provider&&$fresh['key']===''){$out['reason']='configuration';return $out;}
                if(!$freshProfile||$freshProfile->hash!==$profile->hash||$freshProfile->approvalHash!==$profile->approvalHash){$out['reason']='price_unknown';return $out;}
                if(JobQueue::hasReactiveDueBounded($db)){$out['reason']='reactive_backlog';return $out;}
                if(RequestDeadline::at()-RequestDeadline::now()<1.4){$out['reason']='deadline';return $out;}
                $currentAliases=$sourceCheck?($sourceCheck)($bundle):(new MemoryVerifierSources($db))->current($bundle,$turn->scope['actor_ids']??[]);
                if($currentAliases===null){$out['reason']='sources_changed';return $out;}
                $receipt=$ledger->start($attempt,$freshProfile);
                if($receipt===null){$out['reason']='budget_unavailable';return $out;}
                $started=true;$out['usage_id']=$receipt;$out['financial_state']='inflight';
                $out['reserve_ms']=(int)ceil((RequestDeadline::now()-$reserveStart)*1000);
                $t=RequestDeadline::now();
                $httpDeadline=min($t+4.2,RequestDeadline::at()-1.2);
                $response=($provider??new MemoryVerifierProvider($profile,$fresh['key']))->request($input,$httpDeadline);
                $out['http_ms']=(int)ceil((RequestDeadline::now()-$t)*1000);
                $settleStart=RequestDeadline::now();
                $body=$response['body'];
                $measurement=UsageMeter::memoryVerification($body,(int)$response['code'],(bool)$response['error'],$out['http_ms'],$profile->value['model']);
                $out['input_tokens']=$measurement['input_tokens'];$out['output_tokens']=$measurement['output_tokens'];
                $reasoning=$body['usage']['completion_tokens_details']['reasoning_tokens']??0;
                $rawUsage=$body['usage']??[];
                $rawOver=(is_numeric($rawUsage['prompt_tokens']??null)&&(float)$rawUsage['prompt_tokens']>8192)
                    ||(is_numeric($rawUsage['completion_tokens']??null)&&(float)$rawUsage['completion_tokens']>$profile->outputCap);
                $inconsistent=$measurement['total_tokens']!==null&&$measurement['input_tokens']!==null&&$measurement['output_tokens']!==null
                    &&$measurement['total_tokens']!==$measurement['input_tokens']+$measurement['output_tokens'];
                $forceBlock=$rawOver||!empty($body['choices'][0]['message']['reasoning_content'])||(is_numeric($reasoning)&&$reasoning>0);
                $completion=!$response['error']&&(in_array($measurement['status'],['ok','truncated'],true)||isset($body['model'])||isset($body['provider'])||isset($body['choices'])||isset($body['usage']));
                $identity=$completion?($purpose==='probe_v3'?MemoryVerifierProbe::identity($profile,$body):MemoryVerifierIdentity::inspect($profile,$body)):null;
                if($identity!==null)foreach(['identity_status','actual_model','actual_provider','resolved_endpoint']as$key)$out[$key]=$identity[$key];
                $mismatch=$inconsistent||($identity!==null&&!$identity['matched']);
                $settlement=$ledger->settle($attempt,$measurement,$mismatch,$forceBlock);$out['financial_state']=$settlement['state'];$out['cost_microrub']=$settlement['cost_microrub'];
                $out['settle_ms']=(int)ceil((RequestDeadline::now()-$settleStart)*1000);
                if($settlement['state']==='cap_exceeded'){$out['reason']=$identity!==null&&!$identity['matched']?'identity_mismatch':'cap_exceeded';return $out;}
                if(!empty($response['error'])){if(($response['reason']??'')==='invalid_result')$out['invalid_code']='response_envelope';$out['reason']=in_array($response['reason'],self::REASONS,true)?$response['reason']:'transport_error';return $out;}
                if(array_key_exists('error',$body)||$identity===null||!$identity['matched']){$out['reason']='invalid_result';$out['invalid_code']='response_envelope';return $out;}
                if($purpose==='shadow'&&$this->settings($db)['mode']!=='shadow'){$out['reason']='mode_off';return $out;}
                if(!empty($body['choices'][0]['message']['tool_calls'])||!empty($body['choices'][0]['message']['function_call'])){$out['reason']='invalid_result';$out['invalid_code']='tools';return $out;}
                $validation=MemoryVerificationResult::validate((string)($body['choices'][0]['message']['content']??''),(string)($body['choices'][0]['finish_reason']??''),$input->draft,$input->sources,$input->completeness);
                $out['result']=$validation['result'];$out['invalid_code']=$validation['invalid_code'];$out['reason']=$validation['result']?'ok':'invalid_result';return $out;
            }catch(\Throwable $e){$out['reason']='budget_unavailable';return $out;}
            finally{
                if($reserved&&!$started&&$ledger&&$ledger->cancel($out['attempt_id']))$out['financial_state']='cancelled';
                $out['total_ms']=(int)ceil((RequestDeadline::now()-$ready)*1000);
                if($db){try{(new \Domain\MemoryVerificationStore())->recordVerifier($db,$turn,$out);}catch(\Throwable $e){}}
                $out['total_ms']=(int)ceil((RequestDeadline::now()-$ready)*1000);
                if($database===null&&$db)$db->close();
            }
        });
        return $out;
    }

    private function settings(MemoryVerifierDatabase $db):array
    {
        $values=array_column($db->run("SELECT key_name,value FROM site_options WHERE key_name IN ('ai_memory_verifier_mode','ai_memory_verifier_profile','ai_routerai_key')"),'value','key_name');
        return ['mode'=>$values['ai_memory_verifier_mode']??'off','profile'=>$values['ai_memory_verifier_profile']??'','key'=>$values['ai_routerai_key']??''];
    }
}
