<?php
require_once __DIR__.'/integration_helpers.php';

use Domain\WhatsNewManager;

$db = it_require_db();
// На этом соединении временная копия перекрывает настоящую таблицу каталога.
$schema = $db->query('SHOW CREATE TABLE whats_new_entries')->fetch_row()[1];
$db->query(str_replace('CREATE TABLE ', 'CREATE TEMPORARY TABLE ', $schema));
$db->query("SET SESSION time_zone='+09:00'");
$db->query('SET SESSION timestamp=1800000000');
$now = gmdate('Y-m-d H:i:s', 1800000000);
$m = new WhatsNewManager($db);

function whatsNewRejects(callable $fn, string $class, string $label): void
{
    try {
        $fn();
        check(false, $label);
    } catch (Throwable $error) {
        check($error instanceof $class, $label.' ('.get_class($error).')');
    }
}

foreach (['', 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'] as $mode) {
    $db->execute_query('SET SESSION sql_mode=?', [$mode]);
    $db->query('DELETE FROM whats_new_entries');
    $base = ['audience'=>'viewer', 'title'=>'Тема', 'list_line'=>'В списке', 'body'=>'Нажми «<кнопку>».',
        'aliases'=>" экран, телевизор\nэкран ", 'ticket'=>'MLP-516', 'released_at'=>$now];
    $add = static function (array $changes = [], bool $publish = true) use ($m, $base): int {
        $id = $m->save(array_replace($base, $changes));
        if ($publish) $m->setPublished($id, 1, true);
        return $id;
    };
    $old = $add(['released_at'=>gmdate('Y-m-d H:i:s', 1800000000 - 30 * 86400 - 1)]);
    $lower = $add(['released_at'=>gmdate('Y-m-d H:i:s', 1800000000 - 30 * 86400)]);
    $upper = $add();
    $tie = $add();
    $future = $add(['released_at'=>gmdate('Y-m-d H:i:s', 1800000001)]);
    $draft = $add([], false);
    $admin = $add(['audience'=>'admin'], false);
    check(array_map('intval', array_column($m->recentPublic(), 'id')) === [$tie,$upper,$lower], 'границы UTC включительны, сортировка учитывает номер');
    check($m->publicById($old)['body'] === $base['body'] && $m->publicById($old)['aliases'] === ['экран','телевизор'], 'по номеру находится архивная справка, текст и синонимы сохранены');
    check($m->publicById($future) === null && $m->publicById($draft) === null && $m->publicById($admin) === null, 'скрытые, будущие и админские записи исключены');
    whatsNewRejects(fn() => $m->setPublished($admin, 1, true), InvalidArgumentException::class, 'публикация раздела администратора отклоняется');
    whatsNewRejects(fn() => $m->save(array_replace($base, ['audience'=>'viewer']), $admin, 1), InvalidArgumentException::class, 'смена аудитории отклоняется');
    check(count($m->adminEntries('admin')) === 1 && count($m->adminEntries('viewer')) === 6, 'раздельные списки администратора');
    $m->save(array_replace($base, ['title'=>'Правка']), $upper, 2);
    whatsNewRejects(fn() => $m->setPublished($upper, 2, false), DomainException::class, 'устаревшая публикация отклоняется');
    whatsNewRejects(fn() => $m->save($base, $upper, 2), DomainException::class, 'устаревшая запись отклоняется');
    check($m->publicById($upper)['title'] === 'Правка' && (int)$m->adminEntry($upper)['revision'] === 3, 'правка сохраняет публикацию, проигравшая версия ничего не меняет');
    whatsNewRejects(fn() => $m->save(array_replace($base, ['body'=>'']), $upper, 3), InvalidArgumentException::class, 'опубликованная карточка остаётся полной');
    $m->setPublished($upper, 3, false);
    check($m->publicById($upper) === null, 'снятие с публикации скрывает справку сразу');
    $partial = $m->save(['title'=>'Черновик', 'audience'=>'viewer']);
    whatsNewRejects(fn() => $m->setPublished($partial, 1, true), InvalidArgumentException::class, 'неполную справку нельзя опубликовать');
    foreach ([['released_at'=>'2025-02-29'],['released_at'=>'2026-11-30T24:00'],['title'=>str_repeat('ё',201)],['aliases'=>[['нет']]]] as $invalid) {
        whatsNewRejects(fn() => $m->save(array_replace($base, $invalid)), InvalidArgumentException::class, 'некорректное значение не записывается');
    }
    $expectedDrafts = [];
    foreach (glob(__DIR__.'/../src/Domain/WhatsNewDrafts/*.json') as $path) {
        $file = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $expectedDrafts[] = ['audience'=>$file['audience'], 'released_at'=>$file['released_at'],
            'draft_key'=>basename($path, '.json'), 'ticket'=>$file['ticket']];
    }
    usort($expectedDrafts, static fn(array $a, array $b): int =>
        [$a['audience'] === 'admin', $a['released_at'], $a['draft_key']] <=> [$b['audience'] === 'admin', $b['released_at'], $b['draft_key']]);
    $fromFiles = count($expectedDrafts);
    check($fromFiles >= 13 && $m->missingDraftCount() === $fromFiles && $m->importDrafts() === $fromFiles, 'загружены все поставочные справки');
    $imported = $db->query('SELECT * FROM whats_new_entries WHERE draft_key IS NOT NULL ORDER BY id')->fetch_all(MYSQLI_ASSOC);
    $stored = $db->query('SELECT audience,released_at,draft_key,ticket FROM whats_new_entries WHERE draft_key IS NOT NULL ORDER BY id')->fetch_all(MYSQLI_ASSOC);
    check($stored === $expectedDrafts, 'номера, время последней выкатки и полный перечень задач совпадают с файлами поставки');
    check(!array_sum(array_column($imported,'is_published')), 'поставка создаёт только черновики');
    $first = (int)$imported[0]['id'];
    $m->save(array_replace($m->adminEntry($first), ['title'=>'Изменено редактором']), $first, 1);
    $m->setPublished($first, 2, true);
    check($m->missingDraftCount() === 0 && $m->importDrafts() === 0 && $m->adminEntry($first)['title'] === 'Изменено редактором'
        && (int)$m->adminEntry($first)['revision'] === 3 && (int)$m->adminEntry($first)['is_published'] === 1,
        'повторная загрузка сохраняет правки, ревизию и публикацию');
}
it_done();
