<?php
namespace LLM;

use Infra\Env;

/** Dedicated bounded connection: never joins a publication transaction or keeps locks across HTTP. */
final class MemoryVerifierDatabase
{
    private ?\mysqli $db=null;
    private bool $locked=false;

    public function __construct()
    {
        $this->guard();
        $db=\mysqli_init();
        $db->options(MYSQLI_OPT_CONNECT_TIMEOUT,1);
        $db->options(MYSQLI_OPT_READ_TIMEOUT,1);
        try{
            $db->real_connect(Env::get('DB_HOST'),Env::get('DB_USER'),Env::get('DB_PASS'),Env::get('DB_NAME'));
            $this->db=$db;$this->guard();$db->set_charset('utf8mb4');
            $this->run('SET SESSION innodb_lock_wait_timeout=1, lock_wait_timeout=1, max_execution_time=100');
        }catch(\Throwable $e){$this->close();throw new \RuntimeException('budget_unavailable');}
    }

    /** A one-second socket operation starts only with a full second left in the outer scope. */
    public function guard():void
    {
        if(RequestDeadline::at()!==null&&RequestDeadline::at()-RequestDeadline::now()<1.05)throw new \RuntimeException('deadline');
    }

    public function run(string $sql,array $values=[]):array
    {
        $this->guard();if($this->db===null)throw new \RuntimeException('budget_unavailable');
        $stmt=null;
        try{
            if (!$values) {
                $result=$this->db->query($sql);
                return $result instanceof \mysqli_result ? $result->fetch_all(MYSQLI_ASSOC) : [];
            }
            $stmt=$this->db->prepare($sql);$this->guard();
            if($values){$types='';foreach($values as$v)$types.=is_int($v)?'i':'s';$stmt->bind_param($types,...$values);}
            $stmt->execute();$this->guard();$result=$stmt->get_result();
            return $result?$result->fetch_all(MYSQLI_ASSOC):[];
        }catch(\Throwable $e){$this->close();throw new \RuntimeException('budget_unavailable');}
        finally{if($stmt!==null)try{$stmt->close();}catch(\Throwable $e){}}
    }

    public function insertId():int{return $this->db?(int)$this->db->insert_id:0;}

    public function transaction(callable $work):mixed
    {
        // All compliant processes use this zero-wait mutex; row locks also reject foreign writers NOWAIT.
        $rows=$this->run("SELECT GET_LOCK(CONCAT('mv:',SHA1(DATABASE())),0) AS acquired");
        if((int)($rows[0]['acquired']??0)!==1)throw new \RuntimeException('budget_unavailable');
        $this->locked=true;
        try{$this->run('START TRANSACTION');$result=$work();$this->run('COMMIT');return $result;}
        catch(\Throwable $e){$this->close();throw $e;}
        finally{
            if($this->locked&&$this->db!==null){
                try{$this->run("SELECT RELEASE_LOCK(CONCAT('mv:',SHA1(DATABASE())))");}catch(\Throwable $e){$this->close();}
            }
            $this->locked=false;
        }
    }

    public function close():void
    {
        if($this->db!==null){try{$this->db->close();}catch(\Throwable $e){}$this->db=null;}$this->locked=false;
    }
    public function __destruct(){$this->close();}
}
