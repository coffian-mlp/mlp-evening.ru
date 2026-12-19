<?php
/** CLI-only atomic catalogue import. --replace reads removed/added lists of entries with id.
 * An explicit observation: null marks an unrated special. To attach its first observation
 * later, pass removed: [] and the same id/title/runtime_minutes in added with the observation.
 * Replacement apply requires --expected-catalog, --expected-batch and --expected-next
 * from dry-run fields catalog_fingerprint, expected_batch and batch_hash respectively.
 * Extension apply uses expected_catalog and expected_batch as before.
 */
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/autoload.php';

try {
    $args=[];$remaining=array_slice($argv,1);
    while ($remaining) {
        $arg=array_shift($remaining);
        if (!preg_match('/^--(file|expected-catalog|expected-batch|expected-next|replace|apply|dry-run)$/D',$arg,$match) || isset($args[$match[1]])) throw new Core\UserError('invalid_cli_argument');
        $key=$match[1];
        if (in_array($key,['apply','dry-run','replace'],true)) {$args[$key]=true;continue;}
        $value=array_shift($remaining);
        if (!is_string($value) || $value==='' || str_starts_with($value,'--')) throw new Core\UserError('missing_cli_value');
        $args[$key]=$value;
    }
    if (empty($args['file']) || (isset($args['apply'])&&isset($args['dry-run']))) throw new Core\UserError('invalid_cli_arguments');
    $path=$args['file'];
    if (!is_file($path)||!is_readable($path)||filesize($path)>1048576) throw new Core\UserError('invalid_or_large_file');
    $raw=file_get_contents($path,false,null,0,1048577);
    if ($raw===false||strlen($raw)>1048576) throw new Core\UserError('invalid_or_large_file');
    $input=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    if (!is_array($input)||($input['schema_version']??null)!==1) throw new Core\UserError('invalid_catalogue_file');
    if (isset($args['replace'])) {
        if (array_diff(array_keys($input),['schema_version','removed','added']) || !is_array($input['removed']??null) || !is_array($input['added']??null)) throw new Core\UserError('invalid_replacement_file');
        $report=(new Domain\EpisodeRatingManager())->replaceCatalogue($input['removed'],$input['added'],isset($args['apply']),
            $args['expected-catalog']??null,$args['expected-batch']??null,$args['expected-next']??null);
    } else {
        if (isset($args['expected-next']) || array_diff(array_keys($input),['schema_version','entries']) || !is_array($input['entries']??null)) throw new Core\UserError('invalid_catalogue_file');
        $report=(new Domain\EpisodeRatingManager())->extendCatalogue($input['entries'],isset($args['apply']),$args['expected-catalog']??null,$args['expected-batch']??null);
    }
    echo json_encode($report,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $error) {
    echo json_encode(['status'=>'error','reason'=>$error instanceof Core\UserError?$error->getMessage():'catalogue_import_failed'],JSON_THROW_ON_ERROR)."\n";
    exit(1);
}
