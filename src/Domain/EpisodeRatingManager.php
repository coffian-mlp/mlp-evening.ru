<?php
namespace Domain;

use Core\UserError;
use Infra\ConfigManager;
use Infra\Database;
use Infra\Transaction;

/** Owner of the atomic operator snapshot and local ranking reads. */
class EpisodeRatingManager
{
    public const HEADER_KEY = 'episode_ratings_snapshot';
    private \mysqli $db;
    private ConfigManager $config;

    public function __construct()
    {
        $this->db=Database::getInstance()->getConnection();
        $this->config=ConfigManager::getInstance();
    }

    private function sql(string $query, array $args=[]): \mysqli_stmt
    {
        $stmt=$this->db->prepare($query);
        if ($args) $stmt->bind_param(str_repeat('s',count($args)),...$args);
        $stmt->execute(); return $stmt;
    }

    private function catalog(bool $lock=false): array
    {
        return $this->sql('SELECT ID,TITLE,TWOPART_ID,LENGTH FROM episode_list ORDER BY ID'.($lock?' FOR UPDATE':''))->get_result()->fetch_all(MYSQLI_ASSOC);
    }

    public function dryRun(array $input, array $approvedMapping, ?int $now=null): array
    {
        $slice=EpisodeRatingSnapshot::validate($input,$this->catalog(),$approvedMapping,$now??time());
        $header=$this->header();
        $report=$this->summary($slice,'validated',($header['batch_hash']??null)===$slice['batch_hash']?0:count($slice['records']));
        $report['expected_batch_hash']=$header['batch_hash']??null;
        return $report;
    }

    private function header(): ?array
    {
        $value=$this->config->getOptionDetails(self::HEADER_KEY)['value']??null;
        if ($value===null) return null;
        $header=json_decode($value,true);
        if (!is_array($header)||($header['schema_version']??null)!==1) throw new UserError('invalid_rating_header');
        if (is_array($header['scope']??null) && array_key_exists('unrated_ids',$header['scope'])) {
            $unrated=$header['scope']['unrated_ids'];
            $ids=$header['scope']['ids']??null;
            if (!is_array($ids) || !is_array($unrated) || !array_is_list($unrated) || count($unrated)>=count($ids))
                throw new UserError('invalid_rating_header');
            foreach ($unrated as $id) if (!is_int($id) || !in_array($id,$ids,true)) throw new UserError('invalid_rating_header');
            if (count(array_unique($unrated))!==count($unrated)) throw new UserError('invalid_rating_header');
        }
        return $header;
    }

    public function apply(array $input, array $approvedMapping, ?string $expectedBatchHash, ?int $now=null): array
    {
        $this->requireOwnedTransaction();
        $now??=time();
        $slice=EpisodeRatingSnapshot::validate($input,$this->catalog(),$approvedMapping,$now);
        if ((int)$this->sql("SELECT GET_LOCK('episode_ratings_import',5) acquired")->get_result()->fetch_assoc()['acquired']!==1) throw new UserError('rating_import_busy');
        try {
            return Transaction::run($this->db,function()use($slice,$expectedBatchHash,$now){
                $header=$this->header();
                if (($header['batch_hash']??null)!==$expectedBatchHash) throw new UserError('rating_batch_changed');
                if (EpisodeRatingSnapshot::catalogFingerprint($this->catalog(true))!==$slice['catalog_fingerprint']) throw new UserError('catalogue_changed');
                foreach ($slice['scope']['unrated_ids']??[] as $id) {
                    $this->requireUnrated($this->sql('SELECT * FROM episode_list WHERE ID=?',[$id])->get_result()->fetch_assoc());
                }
                if (($header['batch_hash']??null)===$slice['batch_hash']) return $this->summary($slice,'unchanged',0);
                foreach ($slice['records'] as $row) $this->writeRecord($row,$slice);
                $this->writeHeader($slice,$now);
                return $this->summary($slice,'applied',count($slice['records']));
            });
        } finally {
            $this->sql("SELECT RELEASE_LOCK('episode_ratings_import')");
            $this->config->flushCache();
        }
    }

    /** Atomically append standalone titles and rebind the previously validated observations. CLI only. */
    public function extendCatalogue(array $entries, bool $apply=false, ?string $expectedCatalog=null, ?string $expectedBatch=null, ?int $now=null): array
    {
        $this->requireOwnedTransaction();
        $now??=time();
        if (!array_is_list($entries) || !$entries || count($entries)>32) throw new UserError('invalid_catalogue_extension');
        $titles=[];$external=[];
        foreach ($entries as $entry) {
            if (!is_array($entry) || array_diff(array_keys($entry),['title','runtime_minutes','observation'])
                || !is_string($entry['title']??null) || trim($entry['title'])!==$entry['title'] || mb_strlen($entry['title'])<1 || mb_strlen($entry['title'])>500
                || !is_int($entry['runtime_minutes']??null) || $entry['runtime_minutes']<1 || $entry['runtime_minutes']>600
                || !$this->validCatalogueObservation($entry)) throw new UserError('invalid_catalogue_extension');
            $title=mb_strtolower($entry['title']);$imdb=$entry['observation']['imdb_id']??null;
            if (isset($titles[$title]) || isset($external[$imdb])) throw new UserError('duplicate_catalogue_extension');
            $titles[$title]=true;if ($imdb!==null) $external[$imdb]=true;
        }
        if ($apply && (!is_string($expectedCatalog)||!preg_match('/^[a-f0-9]{64}$/D',$expectedCatalog)||!is_string($expectedBatch)||!preg_match('/^[a-f0-9]{64}$/D',$expectedBatch))) throw new UserError('extension_expectations_required');
        if ((int)$this->sql("SELECT GET_LOCK('episode_ratings_import',5) acquired")->get_result()->fetch_assoc()['acquired']!==1) throw new UserError('rating_import_busy');
        try {
            return Transaction::run($this->db,function()use($entries,$apply,$expectedCatalog,$expectedBatch,$now){
                $header=$this->header();
                $rows=$this->sql('SELECT * FROM episode_list ORDER BY ID FOR UPDATE')->get_result()->fetch_all(MYSQLI_ASSOC);
                if (!$header) throw new UserError('rating_snapshot_required');
                [$input,$mapping]=$this->storedSnapshot($rows,$header);
                $previous=EpisodeRatingSnapshot::validate($input,$rows,$mapping,$now);
                if ($previous['batch_hash']!==$header['batch_hash']) throw new UserError('existing_rating_snapshot_changed');
                $existing=[];
                foreach ($entries as $entry) {
                    // Use the database collation when detecting a conflicting title.
                    $matches=$this->sql('SELECT ID,TITLE,IMDB_ID,LENGTH FROM episode_list WHERE TITLE=? OR IMDB_ID=?',[$entry['title'],$entry['observation']['imdb_id']??null])->get_result()->fetch_all(MYSQLI_ASSOC);
                    if (count($matches)>1) throw new UserError('catalogue_entry_conflict');
                    if ($matches) {
                        $row=$matches[0];
                        if ($row['TITLE']!==$entry['title'] || ($entry['observation']!==null && $row['IMDB_ID']!==$entry['observation']['imdb_id']) || (int)$row['LENGTH']!==EpisodeCatalog::durationSlots($entry['runtime_minutes'])) throw new UserError('catalogue_entry_conflict');
                        $existing[]=(int)$row['ID'];
                    }
                }
                if ($existing && count($existing)!==count($entries)) throw new UserError('partial_catalogue_extension');
                if ($existing) {
                    $check=$input;$check['scope']=['kind'=>'explicit_ids','coverage'=>'complete','ids'=>$existing];$check['records']=[];
                    // An unrated resource must never erase a subsequently attached observation.
                    foreach ($entries as $i=>$entry) {
                        if ($entry['observation']===null) {unset($check['scope']['ids'][$i]);continue;}
                        $check['records'][]=['episode_id'=>$existing[$i]]+$entry['observation'];
                    }
                    if ($check['records']) {
                        $check['scope']['ids']=array_values($check['scope']['ids']);
                        $verified=EpisodeRatingSnapshot::validate($check,$rows,$mapping,$now);
                        $old=array_column($previous['records'],null,'episode_id');
                        foreach ($verified['records'] as $row) if ($row!==$old[$row['episode_id']]) throw new UserError('catalogue_entry_conflict');
                    }
                    return $this->summary($previous,'unchanged',0)+['added'=>0,'expected_catalog'=>$previous['catalog_fingerprint'],'expected_batch'=>$header['batch_hash']];
                }
                if ($apply && ($expectedCatalog!==$previous['catalog_fingerprint'] || $expectedBatch!==$header['batch_hash'])) throw new UserError('catalogue_extension_changed');
                $prepare=function(array $ids)use($entries,$rows,$input,$mapping,$now){
                    $catalog=$rows;$next=$input;$approved=$mapping;
                    foreach ($entries as $i=>$entry) {
                        $id=$ids[$i];$imdb=$entry['observation']['imdb_id']??null;
                        $catalog[]=['ID'=>$id,'TITLE'=>$entry['title'],'TWOPART_ID'=>null,'LENGTH'=>EpisodeCatalog::durationSlots($entry['runtime_minutes'])];
                        $next['scope']['ids'][]=$id;
                        if ($entry['observation']===null) {$next['scope']['unrated_ids'][]=$id;continue;}
                        $next['records'][]=['episode_id'=>$id]+$entry['observation'];
                        $approved['records'][]=['episode_id'=>$id,'imdb_id'=>$imdb,'kind'=>'special','season'=>null,'episode'=>null,'identity_url'=>'https://www.imdb.com/title/'.$imdb.'/'];
                    }
                    $next['catalog_fingerprint']=$approved['catalog_fingerprint']=EpisodeRatingSnapshot::catalogFingerprint($catalog);
                    return EpisodeRatingSnapshot::validate($next,$catalog,$approved,$now);
                };
                $nextId=max(array_map(static fn($r)=>(int)$r['ID'],$rows))+1;
                $slice=$prepare(range($nextId,$nextId+count($entries)-1));
                if (!$apply) return $this->summary($slice,'validated',0)+['added'=>count($entries),'expected_catalog'=>$previous['catalog_fingerprint'],'expected_batch'=>$header['batch_hash']];
                $ids=[];
                foreach ($entries as $entry) {
                    $this->sql('INSERT INTO episode_list(TITLE,LENGTH) VALUES(?,?)',[$entry['title'],EpisodeCatalog::durationSlots($entry['runtime_minutes'])]);
                    $ids[]=(int)$this->db->insert_id;
                }
                $slice=$prepare($ids);
                foreach ($slice['records'] as $row) $this->writeRecord($row,$slice);
                $this->writeHeader($slice,$now);
                return $this->summary($slice,'applied',count($slice['records']))+['added'=>count($entries)];
            });
        } finally {
            $this->sql("SELECT RELEASE_LOCK('episode_ratings_import')");
            $this->config->flushCache();
        }
    }

    private function validCatalogueObservation(array $entry): bool
    {
        if (!array_key_exists('observation',$entry)) return false;
        $observation=$entry['observation'];
        return $observation===null || (is_array($observation) && !array_key_exists('episode_id',$observation)
            && is_string($observation['imdb_id']??null));
    }

    private function requireUnrated(array $row): void
    {
        foreach ($row as $key=>$value) {
            if (str_starts_with($key,'IMDB_') && $value!==null) throw new UserError('unrated_identity_conflict');
        }
    }

    /** Rebind ratings after an external replacement of standalone specials. Never edit catalogue identities. */
    public function replaceCatalogue(array $removed, array $added, bool $apply=false, ?string $expectedCatalog=null,
        ?string $expectedBatch=null, ?string $expectedNext=null): array
    {
        if (PHP_SAPI!=='cli') throw new UserError('cli_only');
        $this->requireOwnedTransaction();
        $old=$removed ? $this->replacementEntries($removed) : [];
        $new=$this->replacementEntries($added);
        if (array_intersect_key($old,$new)) throw new UserError('overlapping_replacement_ids');
        if ($apply && (!$expectedCatalog || !$expectedBatch || !$expectedNext)) throw new UserError('replacement_expectations_required');
        if ((int)$this->sql("SELECT GET_LOCK('episode_ratings_import',5) acquired")->get_result()->fetch_assoc()['acquired']!==1) throw new UserError('rating_import_busy');
        try {
            return Transaction::run($this->db,function()use($old,$new,$apply,$expectedCatalog,$expectedBatch,$expectedNext){
                $now=time();
                $header=$this->header();
                if (!$header) throw new UserError('rating_snapshot_required');
                $rows=array_column($this->sql('SELECT * FROM episode_list ORDER BY ID FOR UPDATE')->get_result()->fetch_all(MYSQLI_ASSOC),null,'ID');
                $fingerprint=EpisodeRatingSnapshot::catalogFingerprint($rows);
                if ($old && ($header['catalog_fingerprint']??null)===$fingerprint) throw new UserError('catalogue_replacement_already_applied');
                if (array_intersect_key($rows,$old)) throw new UserError('removed_entry_still_present');
                foreach ($new as $id=>$entry) {
                    $row=$rows[$id]??null;
                    if (!$row || $row['TITLE']!==$entry['TITLE'] || (int)$row['LENGTH']!==$entry['LENGTH'] || $row['TWOPART_ID']!==null)
                        throw new UserError('replacement_identity_mismatch');
                    if (!$old && ($entry['observation']===null || !in_array($id,$header['scope']['unrated_ids']??[],true)))
                        throw new UserError('explicitly_unrated_entry_required');
                    $this->requireUnrated($row);
                }
                // With no removals the catalogue is unchanged. Only attach missing observations.
                $prior=$old ? array_diff_key($rows,$new)+$old : $rows;
                ksort($prior);
                $prior=array_values($prior);
                [$input,$mapping]=$this->storedSnapshot($prior,$header,$old);
                $previous=EpisodeRatingSnapshot::validate($input,$prior,$mapping,$now);
                if ($previous['batch_hash']!==($header['batch_hash']??null)) throw new UserError('existing_rating_snapshot_changed');

                $input['catalog_fingerprint']=$mapping['catalog_fingerprint']=$fingerprint;
                $input['scope']['ids']=array_keys($rows);
                $input['scope']['unrated_ids']=array_values(array_diff($input['scope']['unrated_ids']??[],array_keys($old+$new)));
                $keep=static fn(array $record)=>!isset($old[$record['episode_id']]);
                $input['records']=array_values(array_filter($input['records'],$keep));
                $mapping['records']=array_values(array_filter($mapping['records'],$keep));
                foreach ($new as $id=>$entry) {
                    if ($entry['observation']===null) {$input['scope']['unrated_ids'][]=$id;continue;}
                    $imdb=$entry['IMDB_ID'];
                    // MySQL JSON stores channel before capture_hash. The snapshot hashes key order.
                    $provenance=$entry['observation']['provenance']??null;
                    if (is_array($provenance) && array_key_first($provenance)==='capture_hash') throw new UserError('noncanonical_replacement_provenance');
                    if (!is_array($entry['observation']['histogram']??null)) throw new UserError('replacement_histogram_required');
                    $input['records'][]=['episode_id'=>$id]+$entry['observation'];
                    $mapping['records'][]=['episode_id'=>$id,'imdb_id'=>$imdb,'kind'=>'special','season'=>null,'episode'=>null,'identity_url'=>'https://www.imdb.com/title/'.$imdb.'/'];
                }
                $slice=EpisodeRatingSnapshot::validate($input,array_values($rows),$mapping,$now);
                $proof=['expected_batch'=>$previous['batch_hash'],'previous_catalog'=>$previous['catalog_fingerprint'],'removed'=>count($old),'added'=>count($new)];
                if (!$apply) return $this->summary($slice,'validated',0)+$proof;
                if ($expectedCatalog!==$fingerprint || $expectedBatch!==$previous['batch_hash'] || $expectedNext!==$slice['batch_hash'])
                    throw new UserError('catalogue_replacement_changed');
                foreach ($slice['records'] as $record) $this->writeRecord($record,$slice);
                $this->writeHeader($slice,$now);
                return $this->summary($slice,'applied',count($slice['records']))+$proof;
            });
        } finally {
            $this->sql("SELECT RELEASE_LOCK('episode_ratings_import')");
            $this->config->flushCache();
        }
    }

    private function replacementEntries(array $entries): array
    {
        if (!array_is_list($entries) || !$entries || count($entries)>32) throw new UserError('invalid_replacement_entries');
        $result=[];
        foreach ($entries as $entry) {
            if (!is_array($entry) || array_diff(array_keys($entry),['id','title','runtime_minutes','observation'])
                || !is_int($entry['id']??null) || $entry['id']<=0 || isset($result[$entry['id']])
                || !is_string($entry['title']??null) || trim($entry['title'])==='' || EpisodeCatalog::metadata($entry['title'])!==null
                || !is_int($entry['runtime_minutes']??null) || $entry['runtime_minutes']<1 || $entry['runtime_minutes']>600
                || !$this->validCatalogueObservation($entry)) throw new UserError('invalid_replacement_entry');
            $result[$entry['id']]=['ID'=>$entry['id'],'TITLE'=>$entry['title'],'LENGTH'=>EpisodeCatalog::durationSlots($entry['runtime_minutes']),
                'TWOPART_ID'=>null,'IMDB_ID'=>$entry['observation']['imdb_id']??null,'observation'=>$entry['observation']];
        }
        return $result;
    }

    private function storedSnapshot(array $rows,array $header,array $archived=[]): array
    {
        $fingerprint=EpisodeRatingSnapshot::catalogFingerprint($rows);
        $ids=array_map(static fn($r)=>(int)$r['ID'],$rows);
        if (($header['source']??null)!=='imdb' || ($header['catalog_fingerprint']??null)!==$fingerprint || ($header['scope']['kind']??null)!=='catalogue' || ($header['scope']['ids']??null)!==$ids) throw new UserError('complete_rating_snapshot_required');
        $input=['schema_version'=>1,'source'=>'imdb','parent_series'=>'tt1751105','catalog_fingerprint'=>$fingerprint,'scope'=>$header['scope'],'records'=>[]];
        $mapping=array_diff_key($input,['scope'=>true]);
        foreach ($rows as $row) {
            $p=json_decode($row['IMDB_PROVENANCE']??'',true);$id=(int)$row['ID'];$imdb=$row['IMDB_ID'];
            if (in_array($id,$header['scope']['unrated_ids']??[],true)) {
                $this->requireUnrated($row);
                continue;
            }
            if ($imdb===null) throw new UserError('invalid_existing_rating');
            $meta=EpisodeCatalog::metadata($row['TITLE']);
            $mapping['records'][]=['episode_id'=>$id,'imdb_id'=>$imdb,'kind'=>$meta?'episode':'special','season'=>$meta['season']??null,'episode'=>$meta['episode']??null,'identity_url'=>'https://www.imdb.com/title/'.$imdb.'/'];
            if (isset($archived[$id])) {
                $input['records'][]=['episode_id'=>$id]+$archived[$id]['observation'];
                continue;
            }
            if (!is_array($p) || ($p['batch_hash']??null)!==($header['batch_hash']??null) || ($p['vote_scope']??null)!=='all_countries' || ($p['source_url']??null)!=='https://www.imdb.com/title/'.$imdb.'/ratings/') throw new UserError('invalid_existing_rating');
            $hist=$row['IMDB_HISTOGRAM']===null?null:json_decode($row['IMDB_HISTOGRAM'],true,64,JSON_THROW_ON_ERROR);
            if ($hist!==null && ($row['IMDB_SD']===null || abs(EpisodeRatingSnapshot::statistics($hist)['sd']-(float)$row['IMDB_SD'])>0.0000000005)) throw new UserError('invalid_existing_distribution');
            $input['records'][]=['episode_id'=>$id,'imdb_id'=>$imdb,'rating'=>(float)$row['IMDB_RATING'],'votes'=>(int)$row['IMDB_VOTES'],'histogram'=>$hist,
                'retrieved_at'=>str_replace(' ','T',$row['IMDB_RETRIEVED_AT']??'').'Z','source_asof'=>$row['IMDB_SOURCE_ASOF']===null?null:str_replace(' ','T',$row['IMDB_SOURCE_ASOF']).'Z',
                'source_url'=>$p['source_url'],'vote_scope'=>'all_countries','provenance'=>array_intersect_key($p,['channel'=>true,'capture_hash'=>true])];
        }
        return [$input,$mapping];
    }

    private function requireOwnedTransaction(string $reason='rating_import_nested_transaction'): void
    {
        if (Transaction::depth($this->db)>0) throw new UserError($reason);
        $this->db->query('SAVEPOINT mlp366_import_probe');
        try { $this->db->query('RELEASE SAVEPOINT mlp366_import_probe'); }
        catch (\mysqli_sql_exception $error) {
            if ($error->getCode()===1305) return;
            throw $error;
        }
        throw new UserError($reason);
    }

    protected function writeRecord(array $row,array $slice): void
    {
        $old=$this->sql('SELECT IMDB_ID FROM episode_list WHERE ID=?',[$row['episode_id']])->get_result()->fetch_assoc();
        if ($old['IMDB_ID']!==null && $old['IMDB_ID']!==$row['imdb_id']) throw new UserError('rating_identity_remap');
        $provenance=$row['provenance']+['batch_hash'=>$slice['batch_hash'],'mapping_hash'=>$slice['mapping_hash'],'source_url'=>$row['source_url'],'vote_scope'=>$row['vote_scope']];
        $hist=$row['histogram']===null?null:json_encode($row['histogram'],JSON_THROW_ON_ERROR);
        $this->sql('UPDATE episode_list SET IMDB_ID=?,IMDB_RATING=?,IMDB_VOTES=?,IMDB_HISTOGRAM=?,IMDB_SD=?,IMDB_RETRIEVED_AT=?,IMDB_SOURCE_ASOF=?,IMDB_PROVENANCE=? WHERE ID=?',
            [$row['imdb_id'],$row['rating'],$row['votes'],$hist,$row['sd'],$row['retrieved_at'],$row['source_asof'],json_encode($provenance,JSON_THROW_ON_ERROR),$row['episode_id']]);
    }

    private function writeHeader(array $slice,int $now): void
    {
        $header=array_intersect_key($slice,array_flip(['schema_version','source','batch_hash','catalog_fingerprint','scope','coverage','observation_min','observation_max']));
        $header['activated_at']=gmdate('Y-m-d H:i:s',$now);
        $json=json_encode($header,JSON_THROW_ON_ERROR);
        if(strlen($json)>8192)throw new UserError('rating_header_too_large');
        if(!$this->config->setOption(self::HEADER_KEY,$json))throw new \RuntimeException('Rating header save failed');
    }

    private function summary(array $slice,string $status,int $changed): array
    {
        return ['status'=>$status,'batch_hash'=>$slice['batch_hash'],'catalog_fingerprint'=>$slice['catalog_fingerprint'],'coverage'=>$slice['coverage'],'changed'=>$changed];
    }

    /** Public allowlisted observations, independent of ranking eligibility. */
    public function getCatalogueProjection(?int $actorId=null, bool $includeAdmin=false, ?int $now=null): array
    {
        $now??=time();
        return $this->consistentRead(function()use($actorId,$includeAdmin,$now){
            $episodes=new EpisodeManager();
            $catalog=$episodes->getCatalogueRows($actorId);
            $header=$this->catalogueHeader($catalog);
            $observations=$this->catalogueObservations();
            $observations=array_column($observations,null,'ID');
            $map=array_column($catalog,null,'ID');$rows=[];
            foreach($catalog as $episode){
                $id=(int)$episode['ID'];$meta=EpisodeCatalog::metadata($episode['TITLE']);
                $row=['id'=>$id,'code'=>$meta?sprintf('S%02dE%02d',$meta['season'],$meta['episode']):null,
                    'title'=>$meta['name']??$episode['TITLE'],'season'=>$meta['season']??null,'episode'=>$meta['episode']??null,
                    'views'=>(int)$episode['TIMES_WATCHED'],'wishes'=>(int)$episode['WANNA_WATCH'],'own_active'=>(bool)$episode['own_active'],'own_votes'=>(int)$episode['own_votes'],
                    'own_next_allowed_at'=>$episode['own_next_allowed_at']===null?null:str_replace(' ','T',$episode['own_next_allowed_at']).'Z',
                    'related'=>$this->cataloguePartner($episode,$map),'rating'=>$this->catalogueRating($observations[$id],$header,$now)];
                if($includeAdmin)$row['admin']=['two_part_id'=>$episode['TWOPART_ID']===null?null:(int)$episode['TWOPART_ID'],'length'=>(int)$episode['LENGTH']];
                $rows[]=$row;
            }
            usort($rows,static fn($a,$b)=>[$a['season']===null,$a['season'],$a['episode'],$a['id']]<=>[$b['season']===null,$b['season'],$b['episode'],$b['id']]);
            return ['rows'=>$rows,'ratings'=>$this->catalogueSummary($rows),'viewer'=>['authenticated'=>$actorId!==null&&$actorId>0,'quota'=>$actorId!==null&&$actorId>0?$episodes->getWishQuota($actorId,$now):null],
                'limits'=>['daily'=>3,'cooldown_seconds'=>604800]];
        });
    }

    protected function catalogueObservations(): array
    {
        return $this->sql('SELECT ID,IMDB_ID,IMDB_RATING,IMDB_VOTES,IMDB_HISTOGRAM,IMDB_SD,IMDB_RETRIEVED_AT,IMDB_SOURCE_ASOF,IMDB_PROVENANCE FROM episode_list ORDER BY ID')->get_result()->fetch_all(MYSQLI_ASSOC);
    }

    private function catalogueHeader(array $catalog): ?array
    {
        try{$header=$this->header();}catch(UserError $error){return null;}
        if(($header['source']??null)!=='imdb'||($header['catalog_fingerprint']??null)!==EpisodeRatingSnapshot::catalogFingerprint($catalog))return null;
        if(!is_string($header['batch_hash']??null)||!preg_match('/^[a-f0-9]{64}$/D',$header['batch_hash']))return null;
        return $header;
    }

    private function cataloguePartner(array $row,array $map): ?array
    {
        $id=(int)($row['TWOPART_ID']??0);$other=$map[$id]??null;
        if(!$other||$id===(int)$row['ID']||(int)$other['TWOPART_ID']!==(int)$row['ID'])return null;
        $a=EpisodeCatalog::metadata($row['TITLE']);$b=EpisodeCatalog::metadata($other['TITLE']);
        if(!$a||!$b||$a['season']!==$b['season']||$a['episode']===$b['episode']||(int)$row['LENGTH']<=0||(int)$other['LENGTH']<=0)return null;
        return ['id'=>$id,'code'=>sprintf('S%02dE%02d',$b['season'],$b['episode']),'title'=>$b['name']];
    }

    private function unknownCatalogueRating(): array
    {
        return ['score'=>null,'sd'=>null,'votes'=>null,'observed_at'=>null,'status'=>'unknown','histogram'=>null,'imdb_url'=>null];
    }

    private function catalogueRating(array $row,?array $header,int $now): array
    {
        $unknown=$this->unknownCatalogueRating();
        if (in_array((int)$row['ID'],$header['scope']['unrated_ids']??[],true)) {
            $unknown['status']='unrated';
            return $unknown;
        }
        $p=json_decode($row['IMDB_PROVENANCE']??'',true);
        $p=is_array($p)?$p:null;
        if(!$header||!$this->validCatalogueIdentity($row,$p,$header))return $unknown;
        $score=$row['IMDB_RATING'];$votes=$row['IMDB_VOTES'];
        if(!$this->validCatalogueNumbers($score,$votes))return $unknown;
        $time=$this->catalogueDate($row['IMDB_RETRIEVED_AT'],$now);
        if($time===null)return $unknown;
        $asof=$row['IMDB_SOURCE_ASOF']===null?null:$this->catalogueDate($row['IMDB_SOURCE_ASOF'],$now);
        if($row['IMDB_SOURCE_ASOF']!==null&&$asof===null)return $unknown;
        [$hist,$sd]=$this->catalogueDistribution($row,(int)$votes);
        $stale=$time<$now-EpisodeRatingSnapshot::FRESH_SECONDS||($asof!==null&&$asof<$now-EpisodeRatingSnapshot::FRESH_SECONDS);
        return ['score'=>(float)$score,'sd'=>$sd,'votes'=>(int)$votes,'observed_at'=>$row['IMDB_RETRIEVED_AT'],
            'status'=>$stale?'stale':((int)$votes<EpisodeRatingSnapshot::MIN_VOTES?'low_votes':'available'),
            'histogram'=>$hist,'imdb_url'=>'https://www.imdb.com/title/'.$row['IMDB_ID'].'/ratings/'];
    }

    private function validCatalogueNumbers(mixed $score,mixed $votes): bool
    {
        if(!is_numeric($score)||(float)$score<1||(float)$score>10||round((float)$score,1)!==(float)$score)return false;
        return ctype_digit((string)$votes)&&(int)$votes>=1&&(int)$votes<=2147483647;
    }

    private function validCatalogueIdentity(array $row,?array $provenance,array $header): bool
    {
        if(!preg_match('/^tt[0-9]{7,10}$/D',$row['IMDB_ID']??''))return false;
        if(($provenance['batch_hash']??null)!==$header['batch_hash']||($provenance['vote_scope']??null)!=='all_countries')return false;
        return ($provenance['source_url']??null)==='https://www.imdb.com/title/'.$row['IMDB_ID'].'/ratings/';
    }

    private function catalogueDate(?string $date,int $now): ?int
    {
        if($date===null)return null;
        $value=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$date,new \DateTimeZone('UTC'));
        if(!$value||$value->format('Y-m-d H:i:s')!==$date||$value->getTimestamp()>$now+300)return null;
        return $value->getTimestamp();
    }

    private function catalogueDistribution(array $row,int $votes): array
    {
        $bins=json_decode($row['IMDB_HISTOGRAM']??'',true);
        if(!is_array($bins)||!array_is_list($bins)||count($bins)!==10)return [null,null];
        foreach($bins as $count)if(!is_int($count)||$count<0||$count>2147483647)return [null,null];
        if(array_sum($bins)!==$votes)return [null,null];
        $sd=EpisodeRatingSnapshot::statistics($bins)['sd'];
        $stored=$row['IMDB_SD'];
        return [$bins,is_numeric($stored)&&abs((float)$stored-$sd)<0.0000000005?(float)$stored:null];
    }

    private function catalogueSummary(array $rows): array
    {
        $dates=array_values(array_filter(array_column(array_column($rows,'rating'),'observed_at'),static fn($date)=>$date!==null));
        return ['source'=>'IMDb','observation_min'=>$dates?min($dates):null,'observation_max'=>$dates?max($dates):null,
            'status'=>!$dates?'unavailable':(count($dates)===count($rows)?'available':'partial')];
    }

    public function select(array $intent,array $scope,?int $now=null): array
    {
        $now??=time(); $metric=$intent['metric']??'';
        $expressions=['mean_score'=>'IMDB_RATING','standard_deviation'=>'IMDB_SD',
            'negative_share'=>'CAST((JSON_EXTRACT(IMDB_HISTOGRAM,"$[0]")+JSON_EXTRACT(IMDB_HISTOGRAM,"$[1]")+JSON_EXTRACT(IMDB_HISTOGRAM,"$[2]")) AS DECIMAL(65,30))/IMDB_VOTES',
            'polarization'=>'2*LEAST(CAST((JSON_EXTRACT(IMDB_HISTOGRAM,"$[0]")+JSON_EXTRACT(IMDB_HISTOGRAM,"$[1]")+JSON_EXTRACT(IMDB_HISTOGRAM,"$[2]")) AS DECIMAL(65,30))/IMDB_VOTES,CAST((JSON_EXTRACT(IMDB_HISTOGRAM,"$[7]")+JSON_EXTRACT(IMDB_HISTOGRAM,"$[8]")+JSON_EXTRACT(IMDB_HISTOGRAM,"$[9]")) AS DECIMAL(65,30))/IMDB_VOTES)'];
        if (!isset($expressions[$metric]) || !in_array($intent['selection']??'', ['extreme','leading_group','qualifying'],true)) throw new UserError('invalid_rating_intent');
        $directions=['mean_score'=>['best','worst'],'standard_deviation'=>['polarized'],'negative_share'=>['negative_reception'],'polarization'=>['polarized']];
        if (!in_array($intent['direction']??'', $directions[$metric],true)) throw new UserError('invalid_rating_direction');
        $source=$intent['source']??$intent['requested_source']??'imdb';
        if (!is_string($source) || strtolower($source)!=='imdb') return $this->unavailable('unsupported_source');
        return $this->consistentRead(function()use($scope,$intent,$metric,$expressions,$now){
            $header=$this->header();if(!$header)return $this->unavailable('missing_snapshot');
            $catalog=$this->catalog();
            if(EpisodeRatingSnapshot::catalogFingerprint($catalog)!==($header['catalog_fingerprint']??''))return $this->unavailable('catalogue_changed');
            $ids=$this->scopeIds($scope,$catalog,$header);
            if(!$ids)return $this->unavailable('empty_scope');
            $failure=$this->metricCoverage($ids,$header,$metric,$now);
            if ($failure!==null) return $this->unavailable($failure);
            $rows=$this->eligibleRows($ids,$header,$metric,$expressions[$metric],$now,$intent['direction']==='worst');
            return $this->ranked($rows,$intent,$scope,$header);
        });
    }

    private function consistentRead(callable $read): array
    {
        $this->requireOwnedTransaction('rating_selection_nested_transaction');
        $this->db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->begin_transaction();
        try {
            $result=$read();
            $this->db->commit();
            return $result;
        } catch (\Throwable $error) {
            $this->db->rollback();
            throw $error;
        }
    }

    private function scopeIds(array $scope,array $catalog,array $header): array
    {
        $kind=$scope['kind']??'';
        if(!in_array($kind,['catalogue','season','explicit_ids','verified_subset'],true))throw new UserError('invalid_selection_scope');
        $coverage=$kind==='verified_subset'?'verified_subset':'complete';
        if (isset($scope['coverage']) && $scope['coverage']!==$coverage) throw new UserError('invalid_scope_coverage');
        $all=array_map(static fn($r)=>(int)$r['ID'],$catalog);
        if($kind==='catalogue')$ids=$all;
        elseif($kind==='season'){
            $seasons=$scope['seasons']??[];
            if(!is_array($seasons)||!$seasons||array_filter($seasons,static fn($s)=>!is_int($s)||$s<1||$s>99))throw new UserError('invalid_season_scope');
            $ids=[];foreach($catalog as $row){$m=EpisodeCatalog::metadata($row['TITLE']);if($m&&in_array($m['season'],$seasons,true))$ids[]=(int)$row['ID'];}
        }else{
            $ids=$scope['ids']??[];
            if(!is_array($ids)||!array_is_list($ids)||count($ids)>256||array_filter($ids,static fn($id)=>!is_int($id)||!in_array($id,$all,true)))throw new UserError('invalid_selection_ids');
        }
        if(array_diff($ids,$header['scope']['ids']??[]))throw new UserError('incomplete_active_rating_scope');
        return array_values(array_unique($ids));
    }

    protected function metricCoverage(array $ids,array $header,string $metric,int $now): ?string
    {
        $rows=$this->sql('SELECT ID,IMDB_ID,IMDB_RATING,IMDB_VOTES,IMDB_HISTOGRAM,IMDB_SD,IMDB_RETRIEVED_AT,IMDB_SOURCE_ASOF,IMDB_PROVENANCE FROM episode_list WHERE ID IN ('.implode(',',array_fill(0,count($ids),'?')).')',$ids)->get_result()->fetch_all(MYSQLI_ASSOC);
        if (count($rows)!==count($ids)) return 'incomplete_metric_scope';
        foreach ($rows as $row) {
            $p=json_decode($row['IMDB_PROVENANCE']??'',true);
            if (in_array((int)$row['ID'],$header['scope']['unrated_ids']??[],true)) {
                $this->requireUnrated($row);
                continue;
            }
            if (($p['batch_hash']??null)!==$header['batch_hash'] || $row['IMDB_VOTES']===null) return 'incomplete_metric_scope';
            if ((int)$row['IMDB_VOTES']<EpisodeRatingSnapshot::MIN_VOTES) continue;
            if (!$this->readyMetric($row,$metric,$now)) return 'incomplete_metric_scope';
        }
        return null;
    }

    private function readyMetric(array $row,string $metric,int $now): bool
    {
        if ($row['IMDB_ID']===null || $row['IMDB_RATING']===null || $row['IMDB_RETRIEVED_AT']===null) return false;
        $dates=[$row['IMDB_RETRIEVED_AT']];
        if ($row['IMDB_SOURCE_ASOF']!==null) $dates[]=$row['IMDB_SOURCE_ASOF'];
        foreach ($dates as $value) {
            if ($this->catalogueDate($value,$now)===null) return false;
        }
        return $metric==='mean_score' || ($row['IMDB_HISTOGRAM']!==null && $row['IMDB_SD']!==null);
    }

    private function eligibleRows(array $ids,array $header,string $metric,string $expression,int $now,bool $ascending): array
    {
        $query='SELECT *,'.$expression.' AS metric_value FROM episode_list WHERE ID IN ('.implode(',',array_fill(0,count($ids),'?')).') AND IMDB_VOTES>=100 AND IMDB_RETRIEVED_AT<=? AND (IMDB_SOURCE_ASOF IS NULL OR IMDB_SOURCE_ASOF<=?) AND JSON_UNQUOTE(JSON_EXTRACT(IMDB_PROVENANCE,"$.batch_hash"))=?';
        $query.= $metric==='mean_score'?' AND IMDB_RATING IS NOT NULL':' AND IMDB_HISTOGRAM IS NOT NULL AND IMDB_SD IS NOT NULL';
        $query.=' ORDER BY metric_value '.($ascending?'ASC':'DESC').',ID';
        $rows=$this->sql($query,array_merge($ids,[gmdate('Y-m-d H:i:s',$now+300),gmdate('Y-m-d H:i:s',$now+300),$header['batch_hash']]))->get_result()->fetch_all(MYSQLI_ASSOC);
        if($metric==='polarization')$rows=array_values(array_filter($rows,static function($r){$s=EpisodeRatingSnapshot::statistics(json_decode($r['IMDB_HISTOGRAM'],true));return $s['low_count']>=20&&$s['high_count']>=20&&$s['low_count']*5>=$s['n']&&$s['high_count']*5>=$s['n'];}));
        return $rows;
    }

    private function ranked(array $rows,array $intent,array $scope,array $header): array
    {
        if(!$rows)return $this->unavailable('no_eligible_rows');
        $rank=0;$previous=null;$eligible=[];
        $ascending=$intent['direction']==='worst';
        usort($rows,function($a,$b)use($intent,$ascending){
            $c=$this->compareMetric($a,$b,$intent['metric']);
            return ($ascending?$c:-$c) ?: $this->canonicalOrder($a,$b);
        });
        foreach($rows as $index=>$row){
            $value=$row['metric_value'];
            if($previous===null||$this->compareMetric($row,$previous,$intent['metric'])!==0)$rank=$index+1;
            $previous=$row;
            if(($intent['selection']==='extreme'&&$rank>1)||($intent['selection']==='leading_group'&&$rank>10))continue;
            if($intent['selection']==='qualifying'&&$intent['metric']==='standard_deviation'&&($rank>10||(float)$value<=0))continue;
            $row['_rank']=$rank;
            $row['_tie_count']=count(array_filter($rows,fn($other)=>$this->compareMetric($row,$other,$intent['metric'])===0));
            $eligible[]=$row;
        }
        $candidates=[];$display=array_slice($eligible,0,3);
        foreach($display as $row){
            $shown=count(array_filter($display,fn($other)=>$this->compareMetric($row,$other,$intent['metric'])===0));
            $row['_non_exhaustive']=$shown<$row['_tie_count'];
            $candidates[]=$this->candidate($row,$intent,$scope,$header,count($rows));
        }
        return ['status'=>$candidates?'found':'unavailable','reason'=>$candidates?null:'no_eligible_rows','candidates'=>$candidates,
            'metadata'=>['source'=>'imdb','batch_hash'=>$header['batch_hash'],'scope'=>$scope,'population'=>count($rows),'matching'=>count($eligible),'truncated'=>count($eligible)>3,'coverage'=>$header['coverage']]];
    }

    private function canonicalOrder(array $a,array $b): int
    {
        $x=EpisodeCatalog::metadata($a['TITLE']);$y=EpisodeCatalog::metadata($b['TITLE']);
        return [$x['season']??PHP_INT_MAX,$x['episode']??PHP_INT_MAX,(int)$a['ID']] <=> [$y['season']??PHP_INT_MAX,$y['episode']??PHP_INT_MAX,(int)$b['ID']];
    }

    private function compareMetric(array $a,array $b,string $metric): int
    {
        if(in_array($metric,['mean_score','standard_deviation'],true))return (float)$a['metric_value']<=>(float)$b['metric_value'];
        $x=EpisodeRatingSnapshot::statistics(json_decode($a['IMDB_HISTOGRAM'],true));$y=EpisodeRatingSnapshot::statistics(json_decode($b['IMDB_HISTOGRAM'],true));
        $xn=$metric==='negative_share'?$x['low_count']:min($x['low_count'],$x['high_count']);
        $yn=$metric==='negative_share'?$y['low_count']:min($y['low_count'],$y['high_count']);
        return $xn*$y['n']<=>$yn*$x['n'];
    }

    private function candidate(array $row,array $intent,array $scope,array $header,int $population): array
    {
        $meta=EpisodeCatalog::metadata($row['TITLE']);$p=json_decode($row['IMDB_PROVENANCE'],true);
        return ['episode_id'=>(int)$row['ID'],'title'=>$meta['name']??$row['TITLE'],'season'=>$meta['season']??null,'episode'=>$meta['episode']??null,
            'episode_code'=>$meta?sprintf('S%02dE%02d',$meta['season'],$meta['episode']):null,'source_url'=>$p['source_url'],
            'rating'=>['version'=>2,'platform'=>'imdb','metric'=>$intent['metric'],'direction'=>$intent['direction'],'selection'=>$intent['selection'],
                'value'=>(float)$row['metric_value'],'votes'=>(int)$row['IMDB_VOTES'],'rank'=>$row['_rank'],'population'=>$population,
                'published_rating'=>(float)$row['IMDB_RATING'],'standard_deviation'=>$row['IMDB_SD']===null?null:(float)$row['IMDB_SD'],
                'tie_count'=>$row['_tie_count'],'non_exhaustive_ties'=>$row['_non_exhaustive'],
                'universe'=>['series'=>'My Little Pony: Friendship is Magic','constraints'=>$scope['constraints']??[],'coverage'=>$scope['coverage']??($scope['kind']==='verified_subset'?'verified_subset':'complete')],
                'retrieved_at'=>$row['IMDB_RETRIEVED_AT'],'source_asof'=>$row['IMDB_SOURCE_ASOF'],'scope'=>$scope,'batch_hash'=>$header['batch_hash']],
            'evidence'=>'Local validated IMDb observation; metric '.$intent['metric']];
    }

    private function unavailable(string $reason): array
    {
        return ['status'=>'unavailable','reason'=>$reason,'candidates'=>[],'metadata'=>[]];
    }
}
