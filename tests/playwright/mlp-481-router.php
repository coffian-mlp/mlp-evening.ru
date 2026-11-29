<?php
require_once dirname(__DIR__).'/integration_helpers.php';
if(!is_file('/.dockerenv')||Infra\Env::get('DB_HOST')!=='db'||!is_file(dirname(__DIR__,2).'/.mlp481-owned')){http_response_code(404);exit;}
require dirname(__DIR__).'/helpers/addressed_reply_transport.php';
require dirname(__DIR__).'/helpers/addressed_reply_fixture.php';
function memory481Cleanup(array $state): void {
    $db=Infra\Database::getInstance()->getConnection();
    $db->query('DELETE FROM llm_memory_verification_events WHERE id>'.(int)$state['event_base']);
    $db->query('DELETE FROM chat_reactions WHERE message_id>'.(int)$state['chat_messages']);
    addressedCleanup($state);
}
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);$stateFile=dirname(__DIR__,2).'/cache/mlp481-browser.json';
if($path==='/_fixture'){
    header('Content-Type: application/json');$action=$_GET['action']??'';
    if($action==='setup'){
        if(is_file($stateFile)){memory481Cleanup(json_decode(file_get_contents($stateFile),true));unlink($stateFile);}
        $state=addressedSetup();
        $db=Infra\Database::getInstance()->getConnection();
        $state['event_base']=(int)$db->query('SELECT COALESCE(MAX(id),0) FROM llm_memory_verification_events')->fetch_row()[0];
        Infra\ConfigManager::getInstance()->setOption('ai_memory_verifier_mode',($_GET['mode']??'off')==='observe'?'observe':'off');
        Infra\ConfigManager::getInstance()->setOption('ai_reactions','1');
        $state['anchor']=addressedMessage($state['bot'],'Синтетическая реплика для цитаты.');
        foreach([$state['owner'],$state['bot']]as$id)Domain\Privacy::setAccountConsent($id,true,false);
        file_put_contents($stateFile,json_encode($state,JSON_THROW_ON_ERROR));
        echo json_encode(['login'=>$state['login'],'password'=>$state['password'],'anchor'=>$state['anchor']]);
    }elseif($action==='cleanup'){
        if(is_file($stateFile)){memory481Cleanup(json_decode(file_get_contents($stateFile),true));unlink($stateFile);}echo '{"ok":true}';
    }elseif($action==='tick'){
        ini_set('session.use_cookies','0');$_COOKIE=[];session_id('mlp481-worker-'.bin2hex(random_bytes(10)));
        $failed=!empty($_GET['fail']);
        Tests\AddressedTransport::reset([['seconds'=>40,'error'=>true],['seconds'=>$failed?15:2,'error'=>$failed,'text'=>'Вчера ты рассказывал про синий фонарь. [РЕАКЦИЯ: like]']]);
        addressedTick();echo json_encode(['models'=>array_column(Tests\AddressedTransport::$calls,'model'),'seconds'=>Tests\AddressedTransport::$now-1000]);
    }elseif($action==='proactive'){
        Infra\ConfigManager::getInstance()->setOption('bot_last_proactive','0');Tests\AddressedTransport::reset([]);addressedTick();echo json_encode(['calls'=>count(Tests\AddressedTransport::$calls)]);
    }elseif($action==='inspect'){
        $state=json_decode(file_get_contents($stateFile),true);$db=Infra\Database::getInstance()->getConnection();
        echo json_encode(['messages'=>$db->query('SELECT id,user_id,message,quoted_msg_ids FROM chat_messages WHERE id>'.$state['chat_messages'].' ORDER BY id')->fetch_all(MYSQLI_ASSOC),
            'jobs'=>$db->query('SELECT id,type,status,payload FROM llm_jobs WHERE id>'.$state['llm_jobs'].' ORDER BY id')->fetch_all(MYSQLI_ASSOC),'events'=>$db->query('SELECT * FROM llm_memory_verification_events WHERE id>'.$state['event_base'])->fetch_all(MYSQLI_ASSOC),
            'reactions'=>$db->query('SELECT message_id,reaction FROM chat_reactions WHERE message_id>'.$state['chat_messages'])->fetch_all(MYSQLI_ASSOC),
            'bot'=>$state['bot']],JSON_THROW_ON_ERROR);
    }else{http_response_code(400);echo '{}';}return true;
}
if(str_contains($path,'..')||preg_match('~^/(?:tests|docs|cache|logs|\.)~',$path)||
    (str_starts_with($path,'/src/')&&!preg_match('~^/src/Components/[A-Za-z0-9_./-]+\.(?:js|css|png|svg|webp|woff2?)$~D',$path))){http_response_code(404);return true;}
$file=dirname(__DIR__,2).($path==='/'?'/index.php':$path);
if(str_ends_with($file,'.php')&&is_file($file)){require $file;return true;}return false;
