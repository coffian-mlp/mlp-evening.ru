<?php
require_once __DIR__ . '/integration_helpers.php';
it_require_db()->close();
require_once dirname(__DIR__) . '/bootstrap.php';

$root = dirname(__DIR__);
$migration = $root . '/migrations/2026_12_11_whats_new.sql';
$admin = new mysqli('db', 'root', Infra\Env::get('DB_ROOT_PASS'));
$name = 'it_whats_new_' . bin2hex(random_bytes(6));
$legacy = "enum('text','schedule','poll','todo','image','image_chat','memory_add','memory_show','memory_forget','reminder','recap','oc_set','ban','mute','unban','playlist','attendance')";
$current = substr($legacy, 0, -1) . ",'whats_new')";
$command = "SELECT * FROM bot_commands WHERE handler_type='whats_new'";

function whatsNewMigrationRejected(mysqli $db, string $migration, string $constraint): bool
{
    try {
        migrate_apply_file($db, $migration);
    } catch (Throwable $error) {
        return str_contains($error->getMessage(), $constraint);
    }
    return false;
}

// Verify the historical ENUM before applying the next extension.
$historical = sys_get_temp_dir() . '/' . $name;
mkdir($historical, 0700);
$snowball = $root . '/migrations/2026_12_29_snowball.sql';
try {
    foreach (migrate_all_files($root . '/migrations') as $file) {
        if ($file >= basename($snowball)) break;
        copy($root . '/migrations/' . $file, $historical . '/' . $file);
    }
    foreach (['STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION', ''] as $mode) {
        foreach (['fresh', 'upgrade'] as $scenario) {
            $admin->query("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
            $db = new mysqli('db', 'root', Infra\Env::get('DB_ROOT_PASS'), $name);
            $db->set_charset('utf8mb4');
            $db->query("SET SESSION sql_mode='$mode'");
            if ($scenario === 'fresh') {
                check(bootstrap_install($db) === 'installed', 'fresh install passes the pinned schema and seed contracts');
                $seed = $db->query($command)->fetch_all(MYSQLI_ASSOC);
                check(count($seed) === 1 && (int)$seed[0]['is_active'] === 0, 'bootstrap includes the disabled command');
            } else {
                // Optional exact input from git archive e7d6c5f. The default reconstructs its two affected objects.
                if (isset($argv[1])) {
                    migrate_apply_file($db, $argv[1] . '/database.sample.sql');
                    migrate_apply_file($db, $argv[1] . '/database.seed.sql');
                } else {
                    bootstrap_install($db);
                    $db->query('DROP TABLE whats_new_entries');
                    $db->query("DELETE FROM bot_commands WHERE handler_type='whats_new'");
                    $db->query("ALTER TABLE bot_commands MODIFY handler_type $legacy COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'text'");
                }
                check($db->query("SHOW COLUMNS FROM bot_commands LIKE 'handler_type'")->fetch_assoc()['Type'] === $legacy,
                    'upgrade starts with the verified historical ENUM');
                $db->query("INSERT INTO bot_commands(command_prefix,description,handler_type) VALUES('/чтонового','existing','text')");
                check(whatsNewMigrationRejected($db, $migration, 'whats_new_prefix_available'), 'occupied prefix stops migration with a diagnostic');
                check($db->query("SHOW TABLES LIKE 'whats_new_entries'")->num_rows === 0, 'prefix conflict stops before persistent DDL');
                $db->query("DELETE FROM bot_commands WHERE command_prefix='/чтонового'");
                $db->query("SET SESSION sql_mode=''");
                $db->query("INSERT INTO bot_commands(command_prefix,description,handler_type) VALUES('/invalid','sentinel','invalid')");
                $db->query("SET SESSION sql_mode='$mode'");
                check(whatsNewMigrationRejected($db, $migration, 'whats_new_valid_handlers'), 'legacy zero ordinal diagnosed before DDL');
                $db->query("DELETE FROM bot_commands WHERE command_prefix='/invalid'");
                $db->query("UPDATE bot_commands SET description='custom' WHERE handler_type='attendance'");
                preg_match_all("/'([a-z_]+)'/", $legacy, $matches);
                foreach ($matches[1] as $handler) {
                    $db->execute_query("INSERT INTO bot_commands(command_prefix,description,handler_type)
                        VALUES(?,'ordinal sentinel',?)", ['/ordinal_' . $handler, $handler]);
                }
                migrate_ensure_table($db);
                $files = migrate_all_files($root . '/migrations');
                foreach (migration_pending($files, migrate_applied($db)) as $file) {
                    if ($file === basename($migration)) break;
                    if (!in_array($file, bootstrap_manifest()['migrations'], true)) {
                        migrate_apply_file($db, $root . '/migrations/' . $file);
                    }
                    migrate_record($db, $file);
                }
            }
            $db->query("INSERT INTO chat_messages(user_id,username,message) VALUES(2,'Synthetic','Migration sentinel')");
            $chat = $db->query('SELECT * FROM chat_messages ORDER BY id')->fetch_all(MYSQLI_ASSOC);
            $history = 'SELECT * FROM schema_migrations ORDER BY id';
            $journal = $db->query($history)->fetch_all(MYSQLI_ASSOC);
            $oldRows = "SELECT *,handler_type+0 AS ordinal FROM bot_commands WHERE handler_type<>'whats_new' ORDER BY id";
            $before = $db->query($oldRows)->fetch_all(MYSQLI_ASSOC);
            migrate_database($db, $historical);
            check($journal === array_slice($db->query($history)->fetch_all(MYSQLI_ASSOC), 0, count($journal)),
                'runner preserves existing migration journal');
            check($chat === $db->query('SELECT * FROM chat_messages ORDER BY id')->fetch_all(MYSQLI_ASSOC),
                'migration preserves existing chat history');
            $shape = bootstrap_schema_hash($db);
            $expectedShape ??= $shape;
            check($shape === $expectedShape, 'fresh and upgraded schemas match in both SQL modes');
            $completedJournal = $db->query($history)->fetch_all(MYSQLI_ASSOC);
            migrate_database($db, $historical);
            check($completedJournal === $db->query($history)->fetch_all(MYSQLI_ASSOC), 'second runner invocation preserves exact journal');
            $type = $db->query("SHOW FULL COLUMNS FROM bot_commands LIKE 'handler_type'")->fetch_assoc();
            check($type['Type'] === $current && $type['Default'] === 'text' && $type['Collation'] === 'utf8mb4_unicode_ci',
                'ENUM appends one value and retains column attributes');
            check($before === $db->query($oldRows)->fetch_all(MYSQLI_ASSOC), 'full existing command rows and ordinal values preserved');
            $seed = $db->query($command)->fetch_all(MYSQLI_ASSOC);
            check(count($seed) === 1 && $seed[0]['command_prefix'] === '/чтонового' && (int)$seed[0]['is_active'] === 0,
                'exactly one disabled canonical command');
            $db->query("UPDATE bot_commands SET command_prefix='/другое',description='edited',is_active=1 WHERE handler_type='whats_new'");
            $edited = $db->query($command)->fetch_all(MYSQLI_ASSOC);
            migrate_apply_file($db, $migration);
            check($edited === $db->query($command)->fetch_all(MYSQLI_ASSOC), 'repeat preserves rename, activation and description');
            $db->query("DELETE FROM bot_commands WHERE handler_type='whats_new'");
            migrate_apply_file($db, $migration);
            check($db->query($command)->num_rows === 1, 'retry after DDL before seed completes the installation');

            $active = "SELECT * FROM bot_commands WHERE is_active=1";
            $commands = $db->query($active)->fetch_all(MYSQLI_ASSOC);
            check(!Domain\BotCommandManager::matchCommand($commands, '/снежок')
                && Domain\BotCommandManager::matchCommand($commands, '/перерыв'), 'command lookup before snowball migration');
            $db->query("INSERT INTO bot_commands(command_prefix,description,handler_type) VALUES('/снежок','existing','text')");
            check(whatsNewMigrationRejected($db, $snowball, 'snowball_prefix_available'), 'occupied snowball prefix rejected');
            $db->query("DELETE FROM bot_commands WHERE command_prefix='/снежок'");
            $existing = "SELECT *,handler_type+0 AS ordinal FROM bot_commands WHERE handler_type<>'snowball' ORDER BY id";
            $before = $db->query($existing)->fetch_all(MYSQLI_ASSOC);
            migrate_database($db, $root . '/migrations');
            $type = $db->query("SHOW FULL COLUMNS FROM bot_commands LIKE 'handler_type'")->fetch_assoc();
            check($type['Type'] === substr($current, 0, -1) . ",'snowball')" && $type['Default'] === 'text'
                && $type['Collation'] === 'utf8mb4_unicode_ci', 'snowball appended without attribute changes');
            check($db->query($existing)->fetch_all(MYSQLI_ASSOC) === $before, 'all previous handler ordinals and commands retained');
            $registered = "SELECT * FROM bot_commands WHERE handler_type='snowball'";
            $seed = $db->query($registered)->fetch_all(MYSQLI_ASSOC);
            check(count($seed) === 1 && $seed[0]['command_prefix'] === '/снежок' && (int)$seed[0]['is_active'] === 1
                && $seed[0]['system_prompt'] !== '' && $seed[0]['description'] !== '', 'snowball enabled with instructions');
            $db->query("UPDATE bot_commands SET command_prefix='/другой',is_active=0,system_prompt='custom' WHERE handler_type='snowball'");
            $edited = $db->query($registered)->fetch_all(MYSQLI_ASSOC);
            migrate_apply_file($db, $snowball);
            check($db->query($registered)->fetch_all(MYSQLI_ASSOC) === $edited, 'repeat preserves edited snowball registration');
            check($chat === $db->query('SELECT * FROM chat_messages ORDER BY id')->fetch_all(MYSQLI_ASSOC), 'snowball preserves chat');
            $db->close();
            $admin->query("DROP DATABASE `$name`");
        }
    }
} finally {
    foreach (glob($historical . '/*.sql') as $file) unlink($file);
    rmdir($historical);
    $admin->query("DROP DATABASE IF EXISTS `$name`");
    $admin->close();
}
it_done();
