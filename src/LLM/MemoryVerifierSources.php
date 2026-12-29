<?php
namespace LLM;

/** Rechecks only sources already present in this turn, without retrieval, locks or expanded scope. */
final class MemoryVerifierSources
{
    public function __construct(private MemoryVerifierDatabase $db){}

    public function current(MemoryEvidenceBundle $bundle,array $actors=[]):?array
    {
        $aliases=[];$ids=array_fill_keys(array_filter(array_map('intval',$actors)),true);
        foreach(array_slice($bundle->fragments,0,6)as$f){
            $type=$f['type']??'';$id=(int)($f['id']??0);
            if(!in_array($type,['chat','memory'],true)||$id<1||!preg_match('/^[a-f0-9]{64}$/D',$f['signature']??''))return null;
            $row=$this->source($type,$id);
            if(!$row||($row['is_deleted']??0)||!hash_equals($f['signature'],MemoryEpisodeBuilder::signature($row,$type)))return null;
            if(isset($f['revision'])&&$type==='chat'&&(int)$f['revision']!==(int)$row['conversation_revision'])return null;
            foreach(['user_id','created_by']as$key)if(!empty($row[$key]))$ids[(int)$row[$key]]=true;
            if($type==='chat'){
                if(empty($row['user_id']))return null;
                $aliases[(int)$row['user_id']][]=$row['username'];
            }
        }
        foreach(array_keys($ids)as$id){
            $row=$this->db->run('SELECT u.id,u.login,u.nickname,p.state FROM users u LEFT JOIN account_privacy p ON p.user_id=u.id WHERE u.id=?',[(int)$id])[0]??null;
            if(!$row||in_array($row['state']??'',['withdrawn','deleted'],true))return null;
            $aliases[$id]=array_values(array_unique(array_merge($aliases[$id]??[],[$row['login'],$row['nickname']])));
        }
        return $this->aliases($aliases);
    }

    /** Alias directory contains identities only, not dossiers or additional evidence. */
    public function aliases(array $aliases=[]):?array
    {
        $directory=$this->db->run('SELECT id,login,nickname FROM users ORDER BY id LIMIT 1001');
        if(count($directory)>1000)return null;
        foreach($directory as$u)$aliases[(int)$u['id']]=array_values(array_unique(array_merge($aliases[(int)$u['id']]??[],[$u['login'],$u['nickname']])));
        return $aliases;
    }

    /** Mutations with historical dependencies retain live deletion, revision and consent checks. */
    public function syntheticConsent(array $case,?array $parent=null):?array
    {
        $users=[];$aliases=[];$real=false;
        foreach(array_filter([$case,$parent])as$c){
            foreach(['question_id','answer_id']as$key)if($c[$key]!==null){
                $r=$this->source('chat',(int)$c[$key]);
                if(!$r||$r['is_deleted']||!$r['user_id'])return null;
                $real=true;$users[(int)$r['user_id']]=true;$aliases[(int)$r['user_id']][]=$r['username'];
            }
            foreach($c['sources']as$s){
                if(!str_starts_with($s['ref'],'synthetic:')){
                    $kind=$s['type']==='bot'?'chat':$s['type'];if(!in_array($kind,['chat','memory'],true))return null;
                    $r=$this->source($kind,(int)$s['id']);if(!$r||($r['is_deleted']??0))return null;
                    if($kind==='chat'&&(int)$r['conversation_revision']!==$s['revision'])return null;
                    $real=true;
                    foreach(['user_id','created_by']as$key)if(!empty($r[$key]))$users[(int)$r[$key]]=true;
                    if($kind==='chat')$aliases[(int)$r['user_id']][]=$r['username'];
                }
                if((int)$s['author_id']>0&&(int)$s['author_id']<800000){$users[(int)$s['author_id']]=true;$real=true;}
            }
        }
        if(!$real)return null;
        foreach(array_keys($users)as$id){
            $u=$this->db->run('SELECT u.id,u.login,u.nickname,p.state FROM users u LEFT JOIN account_privacy p ON p.user_id=u.id WHERE u.id=?',[$id])[0]??null;
            if(!$u||in_array($u['state']??'',['withdrawn','deleted'],true))return null;
            $aliases[$id]=array_merge($aliases[$id]??[],[$u['login'],$u['nickname']]);
        }
        return $this->aliases($aliases);
    }

    private function source(string $type,int $id):?array
    {
        return ($type==='chat'
            ?$this->db->run('SELECT id,user_id,username,'.\Domain\SnowballMarker::visibleSql().' AS message,created_at,edited_at,is_deleted,quoted_msg_ids,conversation_revision FROM chat_messages WHERE id=?',[$id])
            :$this->db->run('SELECT id,user_id,created_by,text,kind,source,created_at,updated_at FROM bot_memory WHERE id=?',[$id]))[0]??null;
    }

    /** Reconstructed replay exports use excerpt hashes, so compare excerpt plus live version and attribution. */
    public function replay(array $case):?MemoryEvidenceBundle
    {
        $fragments=[];
        foreach($case['sources']as$s){
            if($s['usage']!=='evidence')continue;
            if(!in_array($s['type'],['chat','memory','bot'],true))return null;
            $kind=$s['type']==='bot'?'chat':$s['type'];$row=$this->source($kind,(int)$s['id']);
            if(!$row||($row['is_deleted']??0)||(int)($row['user_id']??0)!==(int)$s['author_id']
                ||($kind==='chat'&&(int)$row['conversation_revision']!==$s['revision'])
                ||strtotime($row['created_at'].' UTC')!==strtotime($s['utc'])
                ||!hash_equals((string)$s['signature'],MemoryReplayBundle::signature((string)$row[$kind==='chat'?'message':'text'])))return null;
            $fragments[]=['type'=>$kind,'id'=>$s['id'],'author_id'=>$s['author_id'],'utc'=>$s['utc'],'text'=>$s['text'],
                'revision'=>$s['revision'],'signature'=>MemoryEpisodeBuilder::signature($row,$kind),'independent'=>$s['type']==='chat'];
        }
        // Deleted/withdrawn question and answer identities also disallow a new replay export.
        foreach(['question_id','answer_id']as$key)if($case[$key]!==null){
            $row=$this->source('chat',(int)$case[$key]);if(!$row||$row['is_deleted']||!$row['user_id'])return null;
            $u=$this->db->run('SELECT u.id,p.state FROM users u LEFT JOIN account_privacy p ON p.user_id=u.id WHERE u.id=?',[(int)$row['user_id']])[0]??null;
            if(!$u||in_array($u['state']??'',['withdrawn','deleted'],true))return null;
        }
        return new MemoryEvidenceBundle($fragments,$case['evidence_completeness'],'','');
    }
}
