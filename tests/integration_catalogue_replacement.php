<?php
use Domain\EpisodeRatingManager;
use Domain\EpisodeRatingSnapshot;

require_once __DIR__.'/integration_helpers.php';
require_once __DIR__.'/catalogue_extension_helpers.php';
if ((it_config()['db']['host']??'')!=='db') it_skip('isolated Docker required');
it_require_db()->close();
$db=Infra\Database::getInstance()->getConnection();
$manager=new EpisodeRatingManager();
$intent=['metric'=>'mean_score','direction'=>'best','selection'=>'extreme'];
$reject=static function(callable $action,string $reason): bool {
    try { $action(); return false; }
    catch (Core\UserError $error) { return $error->getMessage()===$reason; }
};
$entries=json_decode(file_get_contents(__DIR__.'/../resources/catalogue/equestria-girls.json'),true,64,JSON_THROW_ON_ERROR)['entries'];
$manifest=json_decode(file_get_contents(__DIR__.'/../resources/catalogue/equestria-girls-replacement.json'),true,64,JSON_THROW_ON_ERROR);
$unrated=array_replace($entries[4],['observation'=>null]);
check($manifest['added']===[['id'=>238]+$unrated] && array_column($manifest['removed'],'id')===[229,230,231],'manifest matches resource and original IDs');
$original=extensionBackup($db);
$baseIds=array_column($original['rows'],'ID');
foreach (['STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION',''] as $mode) {
    $db->query("SET SESSION sql_mode='$mode'");
    echo "sql_mode=[$mode]\n";
    $file=tempnam(sys_get_temp_dir(),'replacement534_');
    try {
        extensionSeed($db,$original);
        $old=array_map(static fn($row)=>array_diff_key($row,['id'=>true]),$manifest['removed']);
        $initial=$manager->extendCatalogue($old);
        $manager->extendCatalogue($old,true,$initial['expected_catalog'],$initial['expected_batch']);
        $inserted=array_values(array_diff(array_column(extensionBackup($db)['rows'],'ID'),$baseIds));
        $removed=[];
        foreach ($inserted as $i=>$id) {
            $removed[]=['id'=>(int)$id]+$old[$i];
            $db->query('DELETE FROM episode_list WHERE ID='.(int)$id);
        }
        $new=$entries[4];
        $q=$db->prepare('INSERT INTO episode_list(TITLE,LENGTH) VALUES(?,3)');
        $q->bind_param('s',$new['title']);
        $q->execute();
        $added=[['id'=>(int)$db->insert_id]+$new];
        $before=extensionBackup($db);
        check($manager->select($intent,['kind'=>'catalogue'])['reason']==='catalogue_changed','catalogue drift detected before repair');
        $wrong=$removed;
        $wrong[0]['title'].=' changed';
        check($reject(fn()=>$manager->replaceCatalogue($wrong,$added),'complete_rating_snapshot_required'),'previous fingerprint must match');
        $wrong=$removed;
        $wrong[0]['observation']['rating']=1.1;
        check($reject(fn()=>$manager->replaceCatalogue($wrong,$added),'existing_rating_snapshot_changed'),'valid but altered historical observation fails batch proof');
        $wrong=$added;
        $wrong[0]['observation']['rating']=null;
        check($reject(fn()=>$manager->replaceCatalogue($removed,$wrong),'invalid_published_rating'),'complete snapshot cannot carry an unknown score');
        $wrong=$added;
        $wrong[0]['observation']['provenance']=array_reverse($wrong[0]['observation']['provenance'],true);
        check($reject(fn()=>$manager->replaceCatalogue($removed,$wrong),'noncanonical_replacement_provenance'),'reject provenance order that would change after JSON storage');
        $wrong=$added;
        $wrong[0]['observation']['histogram']=null;
        check($reject(fn()=>$manager->replaceCatalogue($removed,$wrong),'replacement_histogram_required'),'new observation needs all ten bins');
        $wrong=$added;
        $wrong[0]['runtime_minutes']=22;
        check($reject(fn()=>$manager->replaceCatalogue($removed,$wrong),'replacement_identity_mismatch'),'current identity checked');
        $rated=$added;
        $added[0]['observation']=null;
        $wrong=$added;unset($wrong[0]['observation']);
        check($reject(fn()=>$manager->replaceCatalogue($removed,$wrong),'invalid_replacement_entry'),'implicit omission rejected');
        $dry=$manager->replaceCatalogue($removed,$added);
        check($dry['status']==='validated' && $dry['removed']===3 && $dry['added']===1 && !$dry['changed'],'dry run proves both snapshots');
        file_put_contents($file,json_encode(['schema_version'=>1,'removed'=>$removed,'added'=>$added],JSON_THROW_ON_ERROR));
        $cli=proc_open([PHP_BINARY,'import_episode_catalogue.php','--replace','--file',$file],[1=>['pipe','w']],$pipes,dirname(__DIR__));
        $output=stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        check(proc_close($cli)===0 && json_decode($output,true)===$dry,'CLI defaults to the same dry run');
        check($reject(fn()=>$manager->replaceCatalogue($removed,$added,true),'replacement_expectations_required'),'apply requires all tokens');
        $apply=[$removed,$added,true,$dry['catalog_fingerprint'],$dry['expected_batch'],$dry['batch_hash']];
        foreach ([3,4,5] as $position) {
            $bad=$apply;
            $bad[$position]=str_repeat('0',64);
            check($reject(fn()=>$manager->replaceCatalogue(...$bad),'catalogue_replacement_changed'),'stale token rejected at position '.$position);
        }
        check($before===extensionBackup($db),'all refusals and dry run preserve observations and header');
        $fault=new class extends EpisodeRatingManager {
            protected function writeRecord(array $row,array $slice): void {
                parent::writeRecord($row,$slice);
                throw new Core\UserError('fault_after_update');
            }
        };
        check($reject(fn()=>$fault->replaceCatalogue(...$apply),'fault_after_update') && $before===extensionBackup($db),'actual write rolls back');
        $result=$manager->replaceCatalogue(...$apply);
        $after=extensionBackup($db);
        check($result['status']==='applied' && $result['batch_hash']===$dry['batch_hash'] && $result['changed']===count($baseIds),'validated batch committed');
        check(array_column($before['rows'],'ID')===array_column($after['rows'],'ID') && !array_intersect($inserted,array_column($after['rows'],'ID')),'no catalogue rows recreated or removed');
        $rows=array_column($manager->getCatalogueProjection()['rows'],null,'id');
        check(count(array_filter($rows,fn($row)=>$row['rating']['score']!==null))===count($baseIds) && $rows[$added[0]['id']]['rating']['status']==='unrated','only explicitly unrated entry lacks score');
        check($manager->select($intent,['kind'=>'catalogue'])['status']==='found','fresh catalogue can be ranked');
        check($manager->select($intent,['kind'=>'catalogue'],time()+EpisodeRatingSnapshot::FRESH_SECONDS)['status']==='found','archived observations can be ranked');
        check($reject(fn()=>$manager->replaceCatalogue(...$apply),'catalogue_replacement_already_applied'),'replay rejected explicitly');
        check($manager->extendCatalogue([$unrated])['status']==='unchanged' && $after===extensionBackup($db),'updated import is a no-op');
        check($manager->select($intent,['kind'=>'explicit_ids','ids'=>[$added[0]['id']]])['reason']==='no_eligible_rows','unrated ID cannot win');
        $first=(int)$baseIds[0];
        $db->query('UPDATE episode_list SET IMDB_VOTES=NULL WHERE ID='.$first);
        check($manager->select($intent,['kind'=>'catalogue'])['reason']==='incomplete_metric_scope','implicit gap blocks ranking');
        $db->query('UPDATE episode_list SET IMDB_VOTES=120 WHERE ID='.$first);
        $attach=$manager->replaceCatalogue([],$rated);
        $manager->replaceCatalogue([],$rated,true,$attach['catalog_fingerprint'],$attach['expected_batch'],$attach['batch_hash']);
        $rows=array_column($manager->getCatalogueProjection()['rows'],null,'id');
        $rating=$rows[$added[0]['id']]['rating'];
        check($rating['score']===6.9 && $rating['votes']===895 && $rating['observed_at']==='2026-12-19 18:51:44','attach published score to explicitly unrated ID');
        $header=json_decode(extensionBackup($db)['header']['value'],true,64,JSON_THROW_ON_ERROR);
        check(empty($header['scope']['unrated_ids']) && $header['coverage']['records']===count($baseIds)+1,'attachment restores complete coverage');
        $selected=$manager->select($intent,['kind'=>'explicit_ids','ids'=>[$added[0]['id']]]);
        check($selected['status']==='found' && $selected['candidates'][0]['rating']['published_rating']===6.9,'attached rating is searchable');
        check($manager->extendCatalogue([$new])['status']==='unchanged','attachment can be reconstructed');
    } finally {
        if (is_file($file)) unlink($file);
        extensionRestore($db,$original,$manifest['removed']);
    }
}
it_done();
