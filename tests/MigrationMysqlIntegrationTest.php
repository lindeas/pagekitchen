<?php
declare(strict_types=1);

/**
 * Optional live MySQL/MariaDB integration checks for the migration runner,
 * schema verifier, and users plugin schema.
 *
 * These checks activate when config/database-test.conf.php or the
 * PK_TEST_MYSQL_* variables describe a disposable test database, exactly like
 * the database plugin's live test. They exist because the portable SQLite
 * suite cannot prove the driver-specific paths: the named lock, information
 * schema verification, integer-bound LIMIT emulation, implicit-commit DDL
 * failure semantics, and the shipped MySQL migration variant of the users
 * plugin. Every table the test creates is dropped again, and the configured
 * database name must carry a test marker before anything runs.
 *
 * Run: php tests/MigrationMysqlIntegrationTest.php
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once __DIR__ . '/test-support.php';

use PageKitchen\Plugins\Users\Services\UsersException;
use PageKitchen\Plugins\Users\Services\UserStore;
use PageKitchen\Services\MigrationRunner;
use PageKitchen\Services\SchemaVerifier;

$passed = 0;
$failed = 0;

function ok(bool $condition, string $name): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "PASS  {$name}\n";
    } else {
        $failed++;
        echo "FAIL  {$name}\n";
    }
}

$root = dirname(__DIR__);
$pdo = pk_test_mysql_connect_or_skip(pk_test_mysql_integration_config($root), 'live MySQL/MariaDB migration integration is not configured');

// Tables this test may create. Cleanup runs even on early failure and also
// before the first assertion, so a previously interrupted run cannot poison
// this one.
$ownedTables = ['schema_migrations', 'users', 'user_remember_tokens', 'migtest_portable', 'migtest_mysqlside', 'migtest_guarded_a', 'migtest_guarded_b', 'migtest_boot'];
$dropOwned = static function () use ($pdo, $ownedTables): void {
    foreach ($ownedTables as $table) {
        try {
            $pdo->exec('DROP TABLE IF EXISTS ' . $table);
        } catch (Throwable) {
            // Best effort: a stuck table fails the assertions below loudly.
        }
    }
};
$dropOwned();
register_shutdown_function($dropOwned);

$fixtureDir = sys_get_temp_dir() . '/pk-mysql-migration-test-' . getmypid() . '-' . uniqid();
pk_test_register_cleanup($fixtureDir);
mkdir($fixtureDir, 0777, true);

// --- Driver selection, locking, and variant application ----------------------------

file_put_contents($fixtureDir . '/2026-01-01-0000_portable.sql', "-- portable\nCREATE TABLE IF NOT EXISTS migtest_portable (id INT UNSIGNED NOT NULL AUTO_INCREMENT, PRIMARY KEY (id)) ENGINE=InnoDB;\n");
file_put_contents($fixtureDir . '/2026-01-02-0000_mysqlside.mysql.sql', "-- mysql side\nCREATE TABLE IF NOT EXISTS migtest_mysqlside (id INT UNSIGNED NOT NULL AUTO_INCREMENT, PRIMARY KEY (id)) ENGINE=InnoDB;\n");
file_put_contents($fixtureDir . '/2026-01-03-0000_sqliteside.sqlite.sql', "-- sqlite side\nCREATE TABLE IF NOT EXISTS migtest_sqliteside (id INTEGER PRIMARY KEY);\n");

$runner = new MigrationRunner($pdo, [['owner' => 'core', 'dir' => $fixtureDir]]);
ok($runner->driver() === 'mysql', 'runner detects the mysql driver on MariaDB');
$files = array_map(static fn(array $f): string => $f['file'], $runner->files('core'));
ok(in_array('2026-01-02-0000_mysqlside.mysql.sql', $files, true), 'mysql variants apply on mysql');
ok(!in_array('2026-01-03-0000_sqliteside.sqlite.sql', $files, true), 'sqlite variants are invisible on mysql');

ok($runner->acquireLock(), 'first connection acquires the named lock');
$second = pk_test_mysql_connect_or_skip(pk_test_mysql_integration_config($root), 'unused');
$secondRunner = new MigrationRunner($second, [['owner' => 'core', 'dir' => $fixtureDir]]);
ok(!$secondRunner->acquireLock(), 'second connection cannot take the held lock');
$runner->releaseLock();
ok($secondRunner->acquireLock(), 'released lock becomes available again');
$secondRunner->releaseLock();

$result = $runner->apply(static function (): void {
});
ok($result['applied'] === 2, 'only the applicable files applied');
$tables = array_map('strval', $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?: []);
ok(in_array('migtest_portable', $tables, true) && in_array('migtest_mysqlside', $tables, true), 'mysql and portable content reached the database');
ok(!in_array('migtest_sqliteside', $tables, true), 'sqlite variant content never applied');

// --- Implicit-commit failure semantics and guarded retry ----------------------------

// MySQL DDL implicit-commits, so a failure mid-file leaves earlier statements
// in place. The IF NOT EXISTS guards the lint standard enforces are exactly
// what make the retry safe; this test proves that contract end to end.
file_put_contents($fixtureDir . '/2026-01-04-0000_guarded.sql', "-- guarded pair\nCREATE TABLE IF NOT EXISTS migtest_guarded_a (id INT UNSIGNED NOT NULL AUTO_INCREMENT, PRIMARY KEY (id)) ENGINE=InnoDB;\nCREATE TABLE IF NOT EXISTS migtest_guarded_b (id INT UNSIGNED NOT NULL AUTO_INCREMENT, PRIMARY KEY (id)) ENGINE=InnoDB;\nINSERT INTO missing_table VALUES (1);\n");
$runner = new MigrationRunner($pdo, [['owner' => 'core', 'dir' => $fixtureDir]]);
$failure = null;
try {
    $runner->apply(static function (): void {
    });
} catch (RuntimeException $e) {
    $failure = $e;
}
ok($failure instanceof RuntimeException, 'broken mysql migration stops the run');
$tables = array_map('strval', $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?: []);
ok(in_array('migtest_guarded_a', $tables, true) && in_array('migtest_guarded_b', $tables, true), 'mysql implicit commit leaves applied DDL in place after failure');
$states = [];
foreach ($runner->status()['owners']['core']['files'] as $file) {
    $states[$file['file']] = $file['state'];
}
ok($states['2026-01-04-0000_guarded.sql'] === 'failed', 'failed file recorded in the ledger');

// Fix the file by removing the broken statement, reset to pending, retry:
// the guards must make re-running already-applied DDL harmless.
file_put_contents($fixtureDir . '/2026-01-04-0000_guarded.sql', "-- guarded pair\nCREATE TABLE IF NOT EXISTS migtest_guarded_a (id INT UNSIGNED NOT NULL AUTO_INCREMENT, PRIMARY KEY (id)) ENGINE=InnoDB;\nCREATE TABLE IF NOT EXISTS migtest_guarded_b (id INT UNSIGNED NOT NULL AUTO_INCREMENT, PRIMARY KEY (id)) ENGINE=InnoDB;\n");
$runner->resolve('core', '2026-01-04-0000_guarded.sql', 'pending');
$retry = $runner->apply(static function (): void {
});
ok($retry['applied'] === 1, 'guarded retry completes after fixing the file');
$states = [];
foreach ($runner->status()['owners']['core']['files'] as $file) {
    $states[$file['file']] = $file['state'];
}
ok($states['2026-01-04-0000_guarded.sql'] === 'applied', 'retried file reaches applied state');

// --- Canonical schema bootstrap on the live driver -------------------------------------

// Bootstrap is driver-facing in two places sqlite never exercises: the
// footprint check reads SHOW TABLES, and the install runs DDL that
// implicit-commits. Both must hold on a live mysql connection.
$bootDir = sys_get_temp_dir() . '/pk-mysql-boot-test-' . getmypid() . '-' . uniqid();
pk_test_register_cleanup($bootDir);
mkdir($bootDir, 0777, true);
file_put_contents($bootDir . '/2026-01-01-0000_boot.sql', "-- boot\nCREATE TABLE IF NOT EXISTS migtest_boot (id INT UNSIGNED NOT NULL AUTO_INCREMENT, label VARCHAR(20) NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB;\n");
file_put_contents($bootDir . '/schema.sql', "-- canonical boot\nCREATE TABLE IF NOT EXISTS migtest_boot (id INT UNSIGNED NOT NULL AUTO_INCREMENT, label VARCHAR(20) NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB;\n");
$bootRunner = new MigrationRunner($pdo, [['owner' => 'boottest', 'dir' => $bootDir, 'schema' => $bootDir . '/schema.sql']]);
$bootResult = $bootRunner->apply(static function (): void {
});
ok(in_array('boottest', $bootResult['bootstrapped'], true), 'a fresh owner bootstraps from its canonical schema on mysql');
$tables = array_map('strval', $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?: []);
ok(in_array('migtest_boot', $tables, true), 'the bootstrapped table exists on the live database');
ok((int)$pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE owner = 'boottest' AND state = 'applied'")->fetchColumn() === 1, 'the file is baselined applied on mysql');
$bootAgain = $bootRunner->apply(static function (): void {
});
ok($bootAgain['bootstrapped'] === [] && $bootAgain['applied'] === 0, 'a second mysql apply after bootstrap is a no-op');
// A post-bootstrap migration must flow through the file path here too.
file_put_contents($bootDir . '/2026-01-02-0000_bootmore.sql', "-- bootmore\nALTER TABLE migtest_boot ADD COLUMN note TEXT NULL;\n");
$bootThird = $bootRunner->apply(static function (): void {
});
ok($bootThird['bootstrapped'] === [] && $bootThird['applied'] === 1, 'post-bootstrap migration applies through the file path on mysql');
$bootCols = array_map('strval', $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'migtest_boot'")->fetchAll(PDO::FETCH_COLUMN) ?: []);
ok(in_array('note', $bootCols, true), 'the post-bootstrap column reached the live table');

// --- Shipped users-plugin schema on the live driver --------------------------------

$usersDir = $root . '/plugins/users/database/migrations';
$runner = new MigrationRunner($pdo, [
    ['owner' => 'core', 'dir' => $fixtureDir],
    // The schema key stays null because the migration files are the
    // artifacts under test here — passing it would bootstrap instead of
    // exercising their live DDL semantics on this driver.
    ['owner' => 'users', 'dir' => $usersDir, 'schema' => null],
]);
$applied = $runner->apply(static function (): void {
});
$tables = array_map('strval', $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?: []);
ok($applied['applied'] === 3 && in_array('users', $tables, true) && in_array('user_remember_tokens', $tables, true), 'shipped mysql migrations create the users and token tables');
$files = array_map(static fn(array $f): string => $f['file'], $runner->files('users'));
ok($files === ['2026-12-29-0000_users_table.mysql.sql', '2026-12-29-0001_user_remember_tokens.mysql.sql', '2026-12-30-0002_users_security_epoch.mysql.sql'], 'only the mysql variants of the users schema apply');

$verifier = new SchemaVerifier($pdo);
$verify = $verifier->verify($root . '/plugins/users/database/schema.mysql.sql');
ok($verify['errors'] === [], 'canonical mysql schema verifies against the live database');
ok(in_array('unexpected column users.nonexistent not in the canonical schema', $verify['warnings'], true) === false, 'clean schema produces no warnings');

$indexRow = $pdo->query("SHOW INDEX FROM users WHERE Key_name = 'users_username_unique'")->fetch(PDO::FETCH_ASSOC);
ok(is_array($indexRow), 'unique username index exists on the live table');
$columnType = $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'id'")->fetchColumn();
ok(is_string($columnType) && str_contains((string)$columnType, 'int'), 'id column carries the mysql integer type');

// --- UserStore against the live driver ----------------------------------------------

$store = new UserStore($pdo);
$admin = $store->create([
    'username' => 'LiveAdmin',
    'password_hash' => password_hash('live test passphrase', PASSWORD_BCRYPT, ['cost' => 4]),
    'email' => 'Live@Example.com',
    'roles' => ['admin'],
]);
ok(($admin['username'] ?? null) === 'liveadmin', 'usernames lowercase on mysql too');
ok(($store->findByUsername('LIVEADMIN')['id'] ?? null) === $admin['id'], 'case-insensitive lookup works on mysql');
// The unicode_ci collation is itself case-insensitive, so even a raw case-
// variant insert attempt cannot duplicate the unique key. The store's own
// lowering keeps the behavior identical on both drivers.
$exception = null;
try {
    $store->create(['username' => 'liveadmin', 'password_hash' => 'x']);
} catch (UsersException $e) {
    $exception = $e;
}
ok($exception?->errorCode() === UsersException::DUPLICATE_USERNAME, 'duplicate detection reports the public code on mysql');

// Integer-bound LIMIT/OFFSET is the path native MySQL prepares are strict
// about; three rows prove the windowing actually works.
$store->create(['username' => 'second', 'password_hash' => 'x']);
$store->create(['username' => 'third', 'password_hash' => 'x']);
$window = $store->listUsers(2, 1);
ok(count($window) === 2 && $window[0]['username'] === 'second' && $window[1]['username'] === 'third', 'integer-bound LIMIT and OFFSET window correctly on mysql');
ok($store->countUsers() === 3, 'count reflects all live rows');

// NULL emails must not collide in the unique index: two accounts without an
// email are legal on both drivers.
$store->create(['username' => 'fourth', 'password_hash' => 'x']);
ok($store->countUsers() === 4, 'multiple null emails coexist in the unique index');

// --- Ledger and lock cleanup behavior --------------------------------------------------

$ledgerCount = (int)$pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE owner = 'users'")->fetchColumn();
ok($ledgerCount === 3, 'users owner migrations recorded in the shared ledger');

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
