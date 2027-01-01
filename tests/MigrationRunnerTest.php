<?php
declare(strict_types=1);

/**
 * Migration runner and schema verifier tests.
 *
 * Covers the ledger lifecycle (pending, running, applied, failed), apply
 * ordering and idempotency, driver-variant file selection, the lint standard,
 * structural verification against a canonical schema, resolve, baseline
 * marking, owner scoping, and the interrupted-migration refusal. SQLite in
 * memory is the verification driver; MySQL behavior shares the same code
 * paths with driver-specific files excluded by the variant filter.
 *
 * Run: php tests/MigrationRunnerTest.php
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once __DIR__ . '/test-support.php';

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

function migTempDir(string $suffix): string
{
    $dir = sys_get_temp_dir() . '/pk-migrate-test-' . $suffix . '-' . getmypid() . '-' . uniqid();
    pk_test_register_cleanup($dir);
    mkdir($dir, 0777, true);
    return $dir;
}

function migDb(): PDO
{
    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $db;
}

// --- Ledger lifecycle: apply, idempotency, ordering ----------------------------

$dir = migTempDir('basic');
file_put_contents($dir . '/2026-01-01-0000_create_alpha.sql', "-- alpha\nCREATE TABLE IF NOT EXISTS alpha (id INTEGER PRIMARY KEY, name VARCHAR(20) NOT NULL);\n");
file_put_contents($dir . '/2026-01-02-0000_seed_alpha.sql', "-- seed\nINSERT INTO alpha (id, name) VALUES (1, 'one');\n");
$db = migDb();
$runner = new MigrationRunner($db, [['owner' => 'core', 'dir' => $dir]]);

ok(!$runner->hasLedger(), 'ledger absent before the first write path');
$statusBefore = $runner->status();
ok($statusBefore['ledger'] === false, 'read-only status does not create the ledger');
ok(count($statusBefore['owners']['core']['files']) === 2, 'status lists both files');
ok($statusBefore['owners']['core']['files'][0]['state'] === 'pending', 'files start pending');

$result = $runner->apply(static function (): void {
});
ok($result['applied'] === 2, 'both files applied in one run');
ok((int)$db->query('SELECT COUNT(*) FROM alpha')->fetchColumn() === 1, 'migration content reached the database');
ok($runner->hasLedger(), 'ledger exists after applying');

$rows = $db->query('SELECT filename, state, checksum FROM schema_migrations ORDER BY filename')->fetchAll(PDO::FETCH_ASSOC);
ok(count($rows) === 2 && $rows[0]['state'] === 'applied' && $rows[1]['state'] === 'applied', 'ledger rows record applied state');
ok(strlen((string)$rows[0]['checksum']) === 64, 'ledger records sha256 checksums');
ok((string)$rows[0]['filename'] === '2026-01-01-0000_create_alpha.sql', 'filename ordering is chronological');

$second = $runner->apply(static function (): void {
});
ok($second['applied'] === 0, 'second apply is a no-op');

$statusAfter = $runner->status();
ok($statusAfter['owners']['core']['files'][0]['state'] === 'applied', 'status reports applied state');
ok($statusAfter['owners']['core']['files'][0]['checksum_ok'] === true, 'unchanged files have matching checksums');

// Checksum drift detection: modifying an applied file flips checksum_ok.
file_put_contents($dir . '/2026-01-01-0000_create_alpha.sql', "-- alpha changed\nCREATE TABLE IF NOT EXISTS alpha (id INTEGER PRIMARY KEY, name VARCHAR(20) NOT NULL);\n");
$statusDrift = $runner->status();
ok($statusDrift['owners']['core']['files'][0]['checksum_ok'] === false, 'editing an applied file surfaces checksum drift');

// --- Failure handling: failed state, refusal ordering, resolve ------------------

$dir = migTempDir('failure');
file_put_contents($dir . '/2026-01-01-0000_good.sql', "-- good\nCREATE TABLE IF NOT EXISTS goodone (id INTEGER PRIMARY KEY);\n");
file_put_contents($dir . '/2026-01-02-0000_broken.sql', "-- broken\nINSERT INTO missing_table VALUES (1);\n");
file_put_contents($dir . '/2026-01-03-0000_later.sql', "-- later\nCREATE TABLE IF NOT EXISTS laterone (id INTEGER PRIMARY KEY);\n");
$db = migDb();
$runner = new MigrationRunner($db, [['owner' => 'core', 'dir' => $dir]]);

$failureException = null;
try {
    $runner->apply(static function (): void {
    });
} catch (RuntimeException $e) {
    $failureException = $e;
}
ok($failureException instanceof RuntimeException, 'a broken migration stops the run loudly');
ok(str_contains((string)$failureException?->getMessage(), 'broken'), 'failure message names the file');
ok(!in_array('laterone', array_map('strval', $db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN) ?: []), true), 'later files never apply on top of a failure');
$states = [];
foreach ($runner->status()['owners']['core']['files'] as $file) {
    $states[$file['file']] = $file['state'];
}
ok($states['2026-01-01-0000_good.sql'] === 'applied', 'good file applied before the failure');
ok($states['2026-01-02-0000_broken.sql'] === 'failed', 'broken file recorded as failed');
ok($states['2026-01-03-0000_later.sql'] === 'pending', 'later file stays pending');
$errorRow = $db->query("SELECT error FROM schema_migrations WHERE filename = '2026-01-02-0000_broken.sql'")->fetchColumn();
ok(is_string($errorRow) && $errorRow !== '', 'failure rows carry the error message');

$rerun = null;
try {
    $runner->apply(static function (): void {
    });
} catch (RuntimeException $e) {
    $rerun = $e;
}
ok($rerun instanceof RuntimeException, 'a failed file retries loudly instead of skipping silently');

$runner->resolve('core', '2026-01-02-0000_broken.sql', 'applied');
$statesAfterResolve = [];
foreach ($runner->status()['owners']['core']['files'] as $file) {
    $statesAfterResolve[$file['file']] = $file['state'];
}
ok($statesAfterResolve['2026-01-02-0000_broken.sql'] === 'applied', 'operator can resolve a file as applied');
$afterResolve = $runner->apply(static function (): void {
});
ok($afterResolve['applied'] === 1, 'resolving unblocks the remaining files');

$runner->resolve('core', '2026-01-03-0000_later.sql', 'pending');
ok($runner->status()['owners']['core']['files'][2]['state'] === 'pending', 'operator can reset a file to pending');

// Interrupted migrations: a running row must refuse every retry.
$db->exec("INSERT INTO schema_migrations (owner, filename, checksum, state) VALUES ('core', '2026-01-03-0000_later.sql', 'x', 'running')");
$interrupted = null;
try {
    $runner->apply(static function (): void {
    });
} catch (RuntimeException $e) {
    $interrupted = $e;
}
ok($interrupted instanceof RuntimeException && str_contains($interrupted->getMessage(), 'interrupted'), 'interrupted migrations refuse blind retry');

// --- Driver variants -------------------------------------------------------------

$dir = migTempDir('drivers');
file_put_contents($dir . '/2026-01-01-0000_portable.sql', "-- portable\nCREATE TABLE IF NOT EXISTS portableone (id INTEGER PRIMARY KEY);\n");
file_put_contents($dir . '/2026-01-02-0000_mysql_bit.mysql.sql', "-- mysql only\nCREATE TABLE mysqlonly (id INTEGER PRIMARY KEY);\n");
file_put_contents($dir . '/2026-01-03-0000_sqlite_bit.sqlite.sql', "-- sqlite only\nCREATE TABLE IF NOT EXISTS sqliteonly (id INTEGER PRIMARY KEY);\n");
$db = migDb();
$runner = new MigrationRunner($db, [['owner' => 'core', 'dir' => $dir]]);
$files = array_map(static fn(array $f): string => $f['file'], $runner->files('core'));
ok(!in_array('2026-01-02-0000_mysql_bit.mysql.sql', $files, true), 'mysql variants are invisible on sqlite');
ok(in_array('2026-01-03-0000_sqlite_bit.sqlite.sql', $files, true), 'sqlite variants apply on sqlite');
ok(in_array('2026-01-01-0000_portable.sql', $files, true), 'portable files apply everywhere');
$runner->apply(static function (): void {
});
$tables = array_map('strval', $db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN) ?: []);
ok(in_array('portableone', $tables, true) && in_array('sqliteonly', $tables, true), 'applicable variant files apply');
ok(!in_array('mysqlonly', $tables, true), 'foreign driver content never reaches the database');

// --- Owner scoping -----------------------------------------------------------------

$dirA = migTempDir('owner-a');
$dirB = migTempDir('owner-b');
file_put_contents($dirA . '/2026-01-01-0000_table_a.sql', "-- a\nCREATE TABLE IF NOT EXISTS table_a (id INTEGER PRIMARY KEY);\n");
file_put_contents($dirB . '/2026-01-01-0000_table_b.sql', "-- b\nCREATE TABLE IF NOT EXISTS table_b (id INTEGER PRIMARY KEY);\n");
$db = migDb();
$runner = new MigrationRunner($db, [
    ['owner' => 'core', 'dir' => $dirA],
    ['owner' => 'shop', 'dir' => $dirB],
]);
$runner->apply(static function (): void {
}, 'shop');
$tables = array_map('strval', $db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN) ?: []);
ok(in_array('table_b', $tables, true) && !in_array('table_a', $tables, true), 'owner-scoped apply touches only that owner');
$runner->apply(static function (): void {
});
$ownersInLedger = array_map('strval', $db->query('SELECT DISTINCT owner FROM schema_migrations ORDER BY owner')->fetchAll(PDO::FETCH_COLUMN) ?: []);
ok($ownersInLedger === ['core', 'shop'], 'one ledger separates rows by owner');
// Identical filenames across owners must not collide: both rows survive.
$db2 = migDb();
$runner2 = new MigrationRunner($db2, [
    ['owner' => 'alpha', 'dir' => $dirA],
    ['owner' => 'beta', 'dir' => $dirA],
]);
$runner2->apply(static function (): void {
});
ok((int)$db2->query("SELECT COUNT(*) FROM schema_migrations WHERE filename = '2026-01-01-0000_table_a.sql'")->fetchColumn() === 2, 'identical filenames in different owners do not collide');

// --- Baseline -----------------------------------------------------------------------

$dir = migTempDir('baseline');
file_put_contents($dir . '/2026-01-01-0000_existing.sql', "-- existing\nCREATE TABLE IF NOT EXISTS existingone (id INTEGER PRIMARY KEY);\n");
$db = migDb();
$runner = new MigrationRunner($db, [['owner' => 'core', 'dir' => $dir]]);
$marked = $runner->markAllApplied();
ok($marked['marked'] === 1, 'baseline marks files without running them');
ok(!in_array('existingone', array_map('strval', $db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN) ?: []), true), 'baseline does not execute the SQL');
ok($runner->status()['owners']['core']['files'][0]['state'] === 'applied', 'baselined files read as applied');

// --- Lint standard --------------------------------------------------------------------

$dir = migTempDir('lint');
file_put_contents($dir . '/2026-01-01-0000_unguarded.sql', "-- x\nCREATE TABLE u1 (id INTEGER);\nCREATE TABLE u2 (id INTEGER);\n");
file_put_contents($dir . '/2026-01-02-0000_guarded.sql', "-- x\nCREATE TABLE IF NOT EXISTS g1 (id INTEGER);\nCREATE TABLE IF NOT EXISTS g2 (id INTEGER);\n");
file_put_contents($dir . '/2026-01-03-0000_unterminated.sql', "-- x\nCREATE TABLE IF NOT EXISTS t1 (id INTEGER)");
file_put_contents($dir . '/2026-01-04-0000_no_header.sql', "CREATE TABLE IF NOT EXISTS h1 (id INTEGER);\n");
file_put_contents($dir . '/2026-01-05-0000_empty.sql', "-- only a comment\n");
file_put_contents($dir . '/2026-01-06-0000_badstart.sql', "-- x\nFROBNICATE the table;\n");
$db = migDb();
$runner = new MigrationRunner($db, [['owner' => 'core', 'dir' => $dir]]);

$lint = $runner->lintFile($dir . '/2026-01-01-0000_unguarded.sql');
ok($lint['errors'] !== [] && str_contains(implode(' ', $lint['errors']), 'IF [NOT] EXISTS'), 'lint flags unguarded DDL in multi-statement files');
$lint = $runner->lintFile($dir . '/2026-01-02-0000_guarded.sql');
ok($lint['errors'] === [], 'guarded multi-statement files pass lint');
$lint = $runner->lintFile($dir . '/2026-01-03-0000_unterminated.sql');
ok(str_contains(implode(' ', $lint['errors']), 'terminated'), 'lint flags unterminated statements');
$lint = $runner->lintFile($dir . '/2026-01-04-0000_no_header.sql');
ok(str_contains(implode(' ', $lint['errors']), 'header'), 'lint requires the comment header');
$lint = $runner->lintFile($dir . '/2026-01-05-0000_empty.sql');
ok(str_contains(implode(' ', $lint['errors']), 'no statements'), 'lint flags empty files');
$lint = $runner->lintFile($dir . '/2026-01-06-0000_badstart.sql');
ok(str_contains(implode(' ', $lint['errors']), 'unrecognized'), 'lint flags unknown statement starters');

// Semicolons inside strings must not split statements.
$split = MigrationRunner::splitStatements("INSERT INTO t VALUES ('a;b');\nSELECT 2;", $terminated);
ok(count($split) === 2 && $terminated === true, 'statement splitter honors strings');
$split = MigrationRunner::splitStatements("-- comment ;\nSELECT 1;", $terminated);
ok(count($split) === 1, 'statement splitter ignores comment semicolons');

// --- Schema verifier -------------------------------------------------------------------

$db = migDb();
$db->exec('CREATE TABLE present (id INTEGER PRIMARY KEY, name VARCHAR(20) NOT NULL, extra TEXT)');
$schemaDir = migTempDir('schema');
file_put_contents($schemaDir . '/schema.sql', "-- canonical\nCREATE TABLE IF NOT EXISTS present (id INTEGER PRIMARY KEY, name VARCHAR(20) NOT NULL);\nCREATE TABLE IF NOT EXISTS absent (id INTEGER PRIMARY KEY);\n");
$verifier = new SchemaVerifier($db);
$result = $verifier->verify($schemaDir . '/schema.sql');
ok(in_array('missing table absent', $result['errors'], true), 'verify reports missing tables');
ok(in_array('unexpected column present.extra not in the canonical schema', $result['warnings'], true), 'verify warns about unexpected columns');
ok(!in_array('missing column present.id', $result['errors'], true), 'present columns pass');

// MySQL-style table options after the closing paren must still parse.
$parsed = SchemaVerifier::parseSchema("CREATE TABLE IF NOT EXISTS opts (\n    id INT UNSIGNED NOT NULL AUTO_INCREMENT,\n    name VARCHAR(64) NOT NULL,\n    PRIMARY KEY (id),\n    UNIQUE KEY opts_name (name)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
ok(isset($parsed['opts']) && $parsed['opts'] === ['id', 'name'], 'verifier parses MySQL table options and skips constraint lines');

// Commas inside string defaults must not split column definitions.
$parsed = SchemaVerifier::parseSchema("CREATE TABLE t (id INTEGER, label VARCHAR(10) DEFAULT 'a,b', note TEXT);");
ok(($parsed['t'] ?? null) === ['id', 'label', 'note'], 'verifier keeps commas inside string defaults together');

// --- Canonical schema bootstrap: install versus upgrade -----------------------------

// A fresh database — no ledger rows, no canonical tables — installs from the
// canonical schema rather than replaying migration history, and the files
// are baselined because the canonical shape already includes their effects.
$dir = migTempDir('bootstrap');
file_put_contents($dir . '/2026-01-01-0000_create_beta.sql', "-- beta\nCREATE TABLE IF NOT EXISTS beta (id INTEGER PRIMARY KEY, label VARCHAR(20) NOT NULL);\n");
file_put_contents($dir . '/2026-01-02-0000_extend_beta.sql', "-- beta extra\nALTER TABLE beta ADD COLUMN note TEXT;\n");
file_put_contents($dir . '/schema.sql', "-- canonical beta\nCREATE TABLE IF NOT EXISTS beta (id INTEGER PRIMARY KEY, label VARCHAR(20) NOT NULL, note TEXT);\n");
$db = migDb();
$runner = new MigrationRunner($db, [['owner' => 'core', 'dir' => $dir, 'schema' => $dir . '/schema.sql']]);
$lines = [];
$result = $runner->apply(static function (string $line) use (&$lines): void {
    $lines[] = $line;
});
ok(in_array('core', $result['bootstrapped'], true), 'a fresh database bootstraps from the canonical schema');
ok($result['applied'] === 0, 'no migration file runs on the bootstrap path');
ok((int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='beta'")->fetchColumn() === 1, 'the canonical table exists after bootstrap');
ok(in_array('note', array_map('strval', $db->query("SELECT name FROM pragma_table_info('beta')")->fetchAll(PDO::FETCH_COLUMN) ?: []), true), 'the canonical shape includes the latest migration effects');
$rows = $db->query("SELECT state, COUNT(*) AS n FROM schema_migrations WHERE owner = 'core' GROUP BY state")->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
ok((int)($rows['applied'] ?? 0) === 2, 'bootstrap baselines every migration file applied');
ok(implode("\n", array_map('strval', $lines)) !== '' && str_contains(implode("\n", array_map('strval', $lines)), 'canonical schema'), 'the run output reports the bootstrap');
$second = $runner->apply(static function (): void {
});
ok($second['applied'] === 0 && $second['bootstrapped'] === [], 'a second apply after bootstrap is a full no-op');

// Structural equivalence: a database built by replaying the files and one
// installed from the canonical schema must end up the same shape. This is
// the invariant that makes pruning safe.
$migDb = migDb();
$migRunner = new MigrationRunner($migDb, [['owner' => 'core', 'dir' => $dir]]);
$migRunner->apply(static function (): void {
});
$shapeOf = static function (PDO $conn): array {
    $shape = [];
    foreach ($conn->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name") ?: [] as $row) {
        $table = (string)$row['name'];
        if ($table === 'schema_migrations') {
            continue;
        }
        $cols = $conn->query("SELECT name FROM pragma_table_info('" . $table . "')")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        sort($cols);
        $shape[$table] = array_map('strval', $cols);
    }
    return $shape;
};
ok($shapeOf($db) === $shapeOf($migDb), 'schema-installed and migration-built databases are the same shape');

// Upgrade continues normally after a bootstrap: a migration authored later
// applies through the file path because the ledger rows exist.
file_put_contents($dir . '/2026-01-03-0000_beta_gamma.sql', "-- gamma\nCREATE TABLE IF NOT EXISTS gamma (id INTEGER PRIMARY KEY);\n");
$third = $runner->apply(static function (): void {
});
ok($third['bootstrapped'] === [] && $third['applied'] === 1, 'post-bootstrap migrations apply through the file path');
ok((int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='gamma'")->fetchColumn() === 1, 'the post-bootstrap migration reached the database');

// A partial footprint — some canonical tables, no ledger rows — is not a
// fresh install: the bootstrap must not paper over it, the files answer.
$dir = migTempDir('partial');
file_put_contents($dir . '/2026-01-01-0000_create_delta.sql', "-- delta\nCREATE TABLE IF NOT EXISTS delta (id INTEGER PRIMARY KEY);\n");
file_put_contents($dir . '/schema.sql', "-- canonical delta\nCREATE TABLE IF NOT EXISTS delta (id INTEGER PRIMARY KEY);\nCREATE TABLE IF NOT EXISTS epsilon (id INTEGER PRIMARY KEY);\n");
$db = migDb();
$db->exec('CREATE TABLE delta (id INTEGER PRIMARY KEY)');
$runner = new MigrationRunner($db, [['owner' => 'core', 'dir' => $dir, 'schema' => $dir . '/schema.sql']]);
$result = $runner->apply(static function (): void {
});
ok($result['bootstrapped'] === [], 'a partial footprint never bootstraps');
ok($result['applied'] === 1, 'the file path answers for a partial footprint');

// A broken canonical schema fails loudly, creates no ledger rows, and —
// on a transactional-DDL driver — leaves no partial tables behind, so the
// retry after a fix bootstraps cleanly instead of falling into the
// half-state file path.
$dir = migTempDir('brokenschema');
file_put_contents($dir . '/2026-01-01-0000_create_theta.sql', "-- theta\nCREATE TABLE IF NOT EXISTS theta (id INTEGER PRIMARY KEY);\n");
file_put_contents($dir . '/schema.sql', "-- broken canonical\nCREATE TABLE IF NOT EXISTS theta (id INTEGER PRIMARY KEY);\nINSERT INTO no_such_table VALUES (1);\n");
$db = migDb();
$runner = new MigrationRunner($db, [['owner' => 'core', 'dir' => $dir, 'schema' => $dir . '/schema.sql']]);
$broken = null;
try {
    $runner->apply(static function (): void {
    });
} catch (RuntimeException $e) {
    $broken = $e;
}
ok($broken instanceof RuntimeException && str_contains($broken->getMessage(), 'canonical schema install'), 'a broken canonical schema fails loudly');
ok((int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='theta'")->fetchColumn() === 0, 'the failed bootstrap leaves no partial tables');
ok((int)$db->query("SELECT COUNT(*) FROM schema_migrations WHERE owner = 'core'")->fetchColumn() === 0, 'the failed bootstrap leaves no ledger rows');
file_put_contents($dir . '/schema.sql', "-- fixed canonical\nCREATE TABLE IF NOT EXISTS theta (id INTEGER PRIMARY KEY);\n");
$retry = $runner->apply(static function (): void {
});
ok(in_array('core', $retry['bootstrapped'], true), 'the retry after a fix bootstraps cleanly');

// An owner whose migration files were all pruned ships only its canonical
// schema — the migrations directory may not even exist. Fresh databases
// still install it, and there is nothing to baseline.
$dir = migTempDir('pruned');
file_put_contents($dir . '/schema.sql', "-- canonical iota\nCREATE TABLE IF NOT EXISTS iota (id INTEGER PRIMARY KEY);\n");
$db = migDb();
$runner = new MigrationRunner($db, [['owner' => 'core', 'dir' => $dir . '/migrations-does-not-exist', 'schema' => $dir . '/schema.sql']]);
ok(isset($runner->sources()['core']), 'a schema-only owner registers without a migrations directory');
ok($runner->files('core') === [], 'a schema-only owner lists no files');
$result = $runner->apply(static function (): void {
});
ok(in_array('core', $result['bootstrapped'], true), 'a schema-only owner bootstraps fresh databases');
ok((int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='iota'")->fetchColumn() === 1, 'the schema-only install reached the database');
ok((int)$db->query("SELECT COUNT(*) FROM schema_migrations WHERE owner = 'core'")->fetchColumn() === 0, 'nothing is baselined when no files exist');

// An owner without a canonical schema keeps the pure migration path.
$dir = migTempDir('noschema');
file_put_contents($dir . '/2026-01-01-0000_create_zeta.sql', "-- zeta\nCREATE TABLE IF NOT EXISTS zeta (id INTEGER PRIMARY KEY);\n");
$db = migDb();
$runner = new MigrationRunner($db, [['owner' => 'core', 'dir' => $dir]]);
$result = $runner->apply(static function (): void {
});
ok($result['bootstrapped'] === [] && $result['applied'] === 1, 'schema-less owners stay on the migration path');

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
