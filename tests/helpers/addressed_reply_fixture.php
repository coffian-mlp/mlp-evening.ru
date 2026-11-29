<?php
require_once dirname(__DIR__).'/integration_helpers.php';

/** Synthetic DB fixture shared by CLI integration and the loopback browser driver. */
function addressedSetup(): array {
    $probe=it_require_db();$probe->close();$db=\Infra\Database::getInstance()->getConnection();
    $state=['options'=>$db->query('SELECT key_name,value FROM site_options')->fetch_all(MYSQLI_ASSOC)];
    foreach(['llm_jobs','chat_messages','llm_debug_log','llm_usage']as$table)$state[$table]=(int)$db->query("SELECT COALESCE(MAX(id),0) FROM $table")->fetch_row()[0];
    $users=new \Domain\UserManager();$state['login']='it473_'.bin2hex(random_bytes(6));$state['password']=bin2hex(random_bytes(20));
    $state['owner']=$users->createUser($state['login'],$state['password'],'user','Synthetic Owner');
    $state['bot']=$users->createUser('it473_bot_'.bin2hex(random_bytes(6)),bin2hex(random_bytes(20)),'user','Synthetic Bot');
    $cfg=\Infra\ConfigManager::getInstance();
    foreach(['ai_enabled'=>1,'ai_bot_user_id'=>$state['bot'],'ai_owner_user_id'=>$state['owner'],'ai_primary_provider'=>'routerai','ai_routerai_key'=>'synthetic-473',
        'ai_routerai_model'=>'synthetic/main','ai_fast_model'=>'synthetic/fast','ai_openai_key'=>'','ai_openrouter_key'=>'','ai_yandex_key'=>'','ai_gigachat_key'=>'','ai_proxy_url'=>'',
        'ai_system_prompt'=>'Отвечай по-русски.','ai_additional_instructions'=>'','ai_routerai_reasoning_effort'=>'low','ai_main_is_vision'=>0,'ai_fast_is_vision'=>0,
        'ai_context_messages'=>4,'ai_reactions'=>0,'ai_memory_enabled'=>0,'ai_memory_recall_enabled'=>0,'ai_memory_auto'=>0,'ai_evening_summary_enabled'=>0,'ai_return_memory_enabled'=>0,
        'ai_debug_log'=>1,'ai_image_auto_interval'=>0,'ai_use_queue'=>1,'ai_worker_mode'=>'cron','ai_delay_min'=>0,'ai_delay_max'=>0,'ai_reply_min_gap'=>0,
        'ai_greeting_cooldown'=>0,'ai_proactive_interval'=>240,'bot_last_proactive'=>time(),'bot_worker_heartbeat'=>time()]as$key=>$value)$cfg->setOption($key,(string)$value);
    return $state;
}
function addressedCleanup(array $state): void {
    if(it_env_guard()!==null)throw new \RuntimeException('Synthetic Docker cleanup only');
    $db=\Infra\Database::getInstance()->getConnection();
    foreach(['llm_jobs','chat_messages','llm_debug_log','llm_usage']as$table)$db->query("DELETE FROM $table WHERE id>".(int)$state[$table]);
    foreach([$state['owner'],$state['bot']]as$id){foreach(['privacy_consent_events','account_privacy']as$table)$db->query("DELETE FROM $table WHERE user_id=".(int)$id);$db->query('DELETE FROM users WHERE id='.(int)$id);}
    $cfg=\Infra\ConfigManager::getInstance();$keys=array_column($state['options'],'key_name');
    foreach($db->query('SELECT key_name FROM site_options')->fetch_all(MYSQLI_ASSOC)as$row)if(!in_array($row['key_name'],$keys,true)){$q=$db->prepare('DELETE FROM site_options WHERE key_name=?');$q->bind_param('s',$row['key_name']);$q->execute();}
    foreach($state['options']as$row)$cfg->setOption($row['key_name'],$row['value']);$cfg->flushCache();
}
function addressedMessage(int $uid,string $text,array $quotes=[]): int {
    $db=\Infra\Database::getInstance()->getConnection();$q=$db->prepare("INSERT INTO chat_messages(user_id,username,message,quoted_msg_ids) VALUES(?,'Synthetic',?,?)");
    $json=json_encode($quotes);$q->bind_param('iss',$uid,$text,$json);$q->execute();return (int)$db->insert_id;
}
function addressedPayload(array $state,int $source): array {
    return ['user_id'=>$state['owner'],'username'=>'Synthetic Owner','message'=>'Синтетический вопрос','message_id'=>$source,'quoted_msg_ids'=>[]];
}
function addressedTick(): void { \Tests\AddressedTransport::run(static fn()=>(new \LLM\BotWorker())->tick()); }
