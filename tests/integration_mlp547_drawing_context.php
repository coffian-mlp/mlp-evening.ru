<?php
require_once __DIR__.'/helpers/addressed_reply_fixture.php';

use LLM\LLMManager;
use Infra\Database;

it_require_db()->close();
$db = Database::getInstance()->getConnection();
$db->begin_transaction();
try {
    $users = new Domain\UserManager();
    $actor = $users->createUser(uniqid('it547'),bin2hex(random_bytes(12)),'user','Пшеница');
    $bot = $users->createUser(uniqid('it547'),bin2hex(random_bytes(12)),'user','Тест547');
    $cfg = Infra\ConfigManager::getInstance();
    foreach (['ai_enabled'=>1,'ai_reply_min_gap'=>0,'ai_evening_summary_enabled'=>0,'ai_bot_user_id'=>$bot,'ai_online_in_context'=>1,'ai_memory_enabled'=>0,
        'ai_memory_recall_enabled'=>0,'ai_debug_log'=>0,'ai_reactions'=>0,'ai_return_memory_enabled'=>0] as $k=>$v) {
        $cfg->setOption($k,(string)$v);
    }
    $llm = new class extends LLMManager {
        public function botSay(string $text,array $quotedIds=[]) { return true; }
        public function publishConversationReply(string $text,array $quotes=[]): int|bool { return true; }
    };
    (new Domain\OnlineManager())->beat(uniqid('it547'),$actor);
    check($llm->addressActionReply('Передаю @Пшенице.', $actor)==='Передаю @Пшенице.', 'Declined recipient is preserved');
    check($llm->addressActionReply('@Пшенице и @Тест547', $actor)===null, 'Different recipient rejected');
    $mention = ['user_id'=>$actor,'message'=>'Где кнопка?'];
    $other = ['user_id'=>$bot,'message'=>'Черновик готов?'];
    $line = static fn($m)=>$llm->withDrawingContext([],[$m])[0]['content'] ?? '';
    $none = $line($mention);
    check(str_contains($none,'черновика и кнопки нет') && str_contains($none,'рисование не запущено') && str_contains($none,'/нарисуй'), 'No promises without state');
    check($line(['user_id'=>$actor,'message'=>'Привет'])==='', 'Unrelated conversation');
    $image = addressedMessage($bot,'![рисунок](/upload/lyra/example.png)');
    $quote = ['user_id'=>$actor,'message'=>'Как тебе?', 'quoted_msg_ids'=>[$image]];
    check($line($quote)===$none && $none!=='', 'Quote alone');
    $claim = 'Черновик правки готов… Кнопка запуска под сообщением';
    $edit = ['user_id'=>$actor,'message'=>'оставь топор, убери лишнюю конечность'];
    $quotedLine = static fn($id)=>$line($edit + ['quoted_msg_ids'=>[$id]]);
    $claimed = addressedMessage($bot,$claim);
    check($quotedLine($claimed)===$none && $none!=='', '41181 quotes the unsubstantiated draft claim in 41178');
    check($quotedLine(addressedMessage($bot,'Уже рисую!'))===$none, 'Quoted drawing claim');
    check($quotedLine(addressedMessage($bot,'Кнопка запуска здесь'))===$none, 'Quoted launch button');
    check($quotedLine(addressedMessage($bot,'Хорошего вечера!'))==='', 'Ordinary bot reply');
    check($quotedLine(addressedMessage($actor,$claim))==='', 'Foreign draft claim');
    $db->query("UPDATE chat_messages SET is_deleted=1 WHERE id=$claimed");
    check($quotedLine($claimed)==='', 'Deleted bot claim');
    $foreign = addressedMessage($actor,'![рисунок](/upload/lyra/example.png)');
    check($line(array_replace($quote,['quoted_msg_ids'=>[$foreign]]))==='', 'Foreign image is not a bot drawing');
    check($line(['message'=>'Ты рисуешь?', 'user_id'=>$actor])===$none, 'Drawing topic without quote');
    $source = addressedMessage($actor,'Как тебе?',[$image]);
    $version = Domain\ChatManager::interactionSourceVersion(['message'=>'Как тебе?']);
    $db->query("INSERT INTO command_interactions(type,owner_id,source_message_id,source_version,bot_message_id,bot_user_id,options_json,context_json,expires_at)
        VALUES('drawing',$actor,$source,'$version',NULL,$bot,'[]',JSON_OBJECT('staged',false),UTC_TIMESTAMP()+INTERVAL 5 MINUTE)");
    $id = (int)$db->insert_id;
    check($line($mention)===$none, 'Unpublished draft has no button');
    $reply = addressedMessage($bot,"Черновик [[command:$id]]");
    $db->query("UPDATE command_interactions SET bot_message_id=$reply WHERE id=$id");
    check(str_contains($line($mention),'есть черновик и кнопка'), 'Active draft');
    check($line($other)===$none && $llm->withDrawingContext([],[$mention,$other])===[], 'No foreign or mixed audience disclosure');
    $db->query("UPDATE chat_messages SET message='Изменено' WHERE id=$source");
    check($line($mention)===$none, 'Changed source invalidates draft');
    $db->query("UPDATE chat_messages SET message='Как тебе?' WHERE id=$source");
    $db->query("UPDATE command_interactions SET state='clarifying' WHERE id=$id");
    check(str_contains($line($mention),'уточнен'), 'Clarification without launch button');
    $db->query("UPDATE command_interactions SET expires_at=UTC_TIMESTAMP() WHERE id=$id");
    check($line($mention)===$none, 'Expired draft');
    $job = (new LLM\JobQueue())->enqueue('dynamic_command',['user_id'=>$actor,'command'=>['handler_type'=>'image'],'drawing_request'=>['operation'=>'edit']],0);
    check(str_contains($line($mention),'в очереди'), 'Queued request');
    $db->query("UPDATE llm_jobs SET status='processing',payload=JSON_SET(payload,'$.drawing_v1',JSON_OBJECT('phase','image')) WHERE id=$job");
    check(str_contains($line($mention),'рисование идёт') && $line($other)===$none, 'Drawing belongs to recipient');
    $db->query("UPDATE llm_jobs SET payload=JSON_SET(payload,'$.drawing_v1.phase','terminal') WHERE id=$job");
    check($line($mention)===$none, 'Terminal job is not drawing');
    $provider = new class implements LLM\LLMProviderInterface {
        public array $calls = [];
        public function withTimeout(int $seconds): self { return $this; }
        public function askChat(array $messagesContext,string $systemPrompt): ?string {
            $this->calls[]=[$messagesContext,$systemPrompt];
            return 'Проверяю.';
        }
    };
    foreach (['providers','fastProviders'] as $key) (new ReflectionProperty(LLMManager::class,$key))->setValue($llm,[$provider]);
    $quote['message_id'] = $source;
    $llm->processTrigger('mention',$quote);
    $worker = new LLM\BotWorker();
    (new ReflectionProperty($worker,'llm'))->setValue($worker,$llm);
    $quote['id'] = (new LLM\JobQueue())->enqueue('mention',$quote,0);
    (new ReflectionMethod($worker,'handleMentions'))->invoke($worker,[$quote]);
    check(count($provider->calls)===2, 'Inline and worker both reached the capture provider');
    foreach ($provider->calls as $i=>[$messages,$system]) {
        $content = implode("\n",array_column($messages,'content'));
        foreach (['[Кто сейчас в чате]','[Эфир]:','[Рисунок]:'] as $marker) {
            check(str_contains($content,$marker) && !str_contains($system,$marker), "Request $i $marker only in model context");
        }
    }
    $context = [['role'=>'user','content'=>'Где кнопка?']];
    $broken = new Domain\ChatManager();
    (new ReflectionProperty($broken,'db'))->setValue($broken,new mysqli());
    (new ReflectionProperty(LLMManager::class,'chatManager'))->setValue($llm,$broken);
    check($llm->withDrawingContext($context,[$mention])===$context, 'DB failure keeps original context');
} finally { $db->rollback(); }
it_done();
