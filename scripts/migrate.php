#!/usr/bin/env php
<?php
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Schema migration tool for the core and every enabled plugin.
 *
 * Migration sources are discovered, never configured: the core
 * `database/migrations` directory when it exists (owner `core`) and the
 * `database/migrations` directory of every plugin enabled in this deployment,
 * owned by that plugin's name. Only enabled plugins migrate, because an
 * enabled plugin is the operator's statement that the plugin is part of the
 * deployment; a plugin that is present but disabled must stay inert.
 *
 * The database connection comes from the database plugin's lazy service, so
 * this tool never duplicates connection configuration. When no database is
 * available the tool exits with a clear error instead of migrating nothing
 * silently.
 *
 * Usage:
 *   php scripts/migrate.php --status
 *   php scripts/migrate.php --apply [--owner=<name>]
 *   php scripts/migrate.php --lint
 *   php scripts/migrate.php --verify
 *   php scripts/migrate.php --baseline [--owner=<name>]
 *   php scripts/migrate.php --resolve <owner>/<file> --as applied|pending
 *
 * Apply is both install and upgrade: a database with no trace of an owner
 * bootstraps from that owner's canonical schema and baselines its files,
 * while anything with a footprint applies pending migration files in order.
 */

// PAGEKITCHEN_ROOT overrides the default root for non-standard deployments
// and tests; the script otherwise lives one level below the root.
$root = getenv('PAGEKITCHEN_ROOT') !== false ? rtrim((string)getenv('PAGEKITCHEN_ROOT'), '/') : dirname(__DIR__);
require $root . '/app/bootstrap.php';

use PageKitchen\Core\Kernel;
use PageKitchen\Services\MigrationRunner;
use PageKitchen\Services\SchemaVerifier;

$options = getopt('', ['status', 'apply', 'lint', 'verify', 'baseline', 'resolve:', 'as::', 'owner::', 'help']);
if (isset($options['help']) || $options === []) {
    echo "Usage:\n"
        . "  php scripts/migrate.php --status\n"
        . "  php scripts/migrate.php --apply [--owner=<name>]\n"
        . "  php scripts/migrate.php --lint\n"
        . "  php scripts/migrate.php --verify\n"
        . "  php scripts/migrate.php --baseline [--owner=<name>]\n"
        . "  php scripts/migrate.php --resolve <owner>/<file> --as applied|pending\n";
    exit(isset($options['help']) ? 0 : 1);
}

$kernel = Kernel::boot($root);
$kernel->loadPlugins();

// The connection filter is the database plugin's documented lazy service;
// without it there is simply nothing to migrate.
$connection = pk_apply_filter('database.connection', null, ['kernel' => $kernel]);
if (!$connection instanceof PDO) {
    fwrite(STDERR, "No database connection available. Enable the database capability and the database plugin first.\n");
    exit(1);
}
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Discover sources: core first, then every loaded plugin in load order.
$sources = [];
$coreMigrations = $root . '/database/migrations';
$coreSchema = migrationSchemaPath($root . '/database/schema.sql', $connection);
if (is_dir($coreMigrations) || $coreSchema !== null) {
    $sources[] = [
        'owner' => 'core',
        'dir' => $coreMigrations,
        'schema' => $coreSchema,
    ];
}
foreach ($kernel->plugins()->loaded() as $name => $info) {
    // Discovery keys on either artifact: the migrations directory or any
    // canonical schema variant. An owner whose migration files were all
    // pruned ships only its schema, and fresh databases still install it.
    $dir = $info['path'] . '/database/migrations';
    $schema = migrationSchemaPath($info['path'] . '/database/schema.sql', $connection);
    if (is_dir($dir) || $schema !== null) {
        $sources[] = [
            'owner' => (string)$name,
            'dir' => $dir,
            'schema' => $schema,
        ];
    }
}
if ($sources === []) {
    fwrite(STDERR, "No migration sources found: neither core nor any enabled plugin ships migrations or a canonical schema.\n");
    exit(1);
}

/**
 * Prefer the driver-specific canonical schema when the owner ships variants:
 * schema.mysql.sql / schema.sqlite.sql win over a portable schema.sql.
 */
function migrationSchemaPath(string $portablePath, PDO $connection): ?string
{
    $driver = ((string)$connection->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite' ? 'sqlite' : 'mysql';
    $variant = preg_replace('/\.sql$/', '.' . $driver . '.sql', $portablePath);
    if (is_string($variant) && is_file($variant)) {
        return $variant;
    }
    return is_file($portablePath) ? $portablePath : null;
}

$runner = new MigrationRunner($connection, $sources);
$emit = static function (string $line): void {
    echo $line . "\n";
};

if (isset($options['status'])) {
    $status = $runner->status();
    echo $status['ledger'] ? "ledger: present\n" : "ledger: absent (all files pending)\n";
    foreach ($status['owners'] as $owner => $ownerStatus) {
        echo "owner {$owner}:\n";
        if ($ownerStatus['files'] === []) {
            echo "  (no migration files)\n";
        }
        foreach ($ownerStatus['files'] as $file) {
            $line = sprintf('  %-60s %s', $file['file'], strtoupper($file['state']));
            if ($file['state'] !== 'pending' && !$file['checksum_ok']) {
                $line .= ' [checksum drift — file changed after applying]';
            }
            if ($file['error'] !== null && $file['error'] !== '') {
                $line .= ' [error: ' . $file['error'] . ']';
            }
            echo $line . "\n";
        }
    }
    exit(0);
}

if (isset($options['lint'])) {
    $problems = 0;
    foreach ($runner->sources() as $owner => $source) {
        foreach ($runner->files($owner) as $file) {
            $lint = $runner->lintFile($file['path']);
            foreach ($lint['errors'] as $error) {
                echo "ERROR   {$owner}/{$file['file']}: {$error}\n";
                $problems++;
            }
            foreach ($lint['warnings'] as $warning) {
                echo "WARNING {$owner}/{$file['file']}: {$warning}\n";
            }
        }
    }
    echo $problems === 0 ? "lint: clean\n" : "lint: {$problems} problem(s)\n";
    exit($problems === 0 ? 0 : 1);
}

if (isset($options['verify'])) {
    $exit = verifySchemas($connection, $runner, $emit);
    // Checksum drift on applied files is part of verification: the ledger
    // promising one file while the disk carries another is drift even when
    // the structure happens to match.
    foreach ($runner->status()['owners'] as $owner => $ownerStatus) {
        foreach ($ownerStatus['files'] as $file) {
            if ($file['state'] !== 'pending' && !$file['checksum_ok']) {
                echo "DRIFT   {$owner}/{$file['file']}: file changed after it was applied\n";
                $exit = 1;
            }
        }
    }
    exit($exit);
}

if (isset($options['baseline'])) {
    // Baseline rewrites history, so it is gated on structure: only a database
    // that already matches the canonical schema may have its files marked
    // applied without running them.
    $owner = isset($options['owner']) ? (string)$options['owner'] : null;
    $checked = 0;
    $verifiedOwners = [];
    if (verifySchemas($connection, $runner, $emit, $owner, $checked, $verifiedOwners) !== 0) {
        fwrite(STDERR, "baseline refused: verify the schema first and fix the mismatch\n");
        exit(1);
    }
    // Baseline rewrites history without running SQL, so a vacuous pass is no
    // pass at all: with nothing verified there is no evidence the database
    // already carries the schema, and the files must be applied instead. Only
    // owners whose structure actually verified may be marked; schema-less
    // owners keep pending files so a real apply still runs them.
    if ($checked === 0) {
        fwrite(STDERR, "baseline refused: no canonical schema exists to prove the database already matches\n");
        exit(1);
    }
    if (!$runner->acquireLock()) {
        fwrite(STDERR, "another migration run holds the lock\n");
        exit(1);
    }
    $marked = 0;
    try {
        foreach ($verifiedOwners as $verifiedOwner) {
            $result = $runner->markAllApplied($verifiedOwner);
            $marked += $result['marked'];
        }
    } finally {
        $runner->releaseLock();
    }
    echo "baseline: marked {$marked} file(s) applied\n";
    exit(0);
}

if (isset($options['resolve'])) {
    $target = (string)$options['resolve'];
    $as = isset($options['as']) ? (string)$options['as'] : '';
    if (!preg_match('#^([a-z0-9-]+)/(\S+\.sql)$#', $target, $m)) {
        fwrite(STDERR, "--resolve expects <owner>/<file.sql>\n");
        exit(1);
    }
    try {
        $runner->resolve($m[1], $m[2], $as);
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    echo "resolved {$target} as {$as}\n";
    exit(0);
}

if (isset($options['apply'])) {
    $owner = isset($options['owner']) ? (string)$options['owner'] : null;
    if (!$runner->acquireLock()) {
        fwrite(STDERR, "another migration run holds the lock\n");
        exit(1);
    }
    try {
        $result = $runner->apply($emit, $owner);
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    } finally {
        $runner->releaseLock();
    }
    echo "apply: {$result['applied']} file(s) applied\n";
    exit(0);
}

fwrite(STDERR, "Nothing to do — pass one of --status, --apply, --lint, --verify, --baseline, --resolve.\n");
exit(1);

/**
 * Run the structural verification for every owner with a canonical schema.
 * Owners with migrations but no schema file are reported because verification
 * cannot cover them. Returns the exit code and, through $checked, how many
 * owners were actually verified — baseline must never pass vacuously.
 *
 * @return int exit code: 0 when the structure matches
 */
function verifySchemas(PDO $connection, MigrationRunner $runner, callable $emit, ?string $onlyOwner = null, ?int &$checked = null, ?array &$verifiedOwners = null): int
{
    $verifier = new SchemaVerifier($connection);
    $exit = 0;
    $checked = 0;
    $verifiedOwners = [];
    foreach ($runner->sources() as $owner => $source) {
        if ($onlyOwner !== null && $owner !== $onlyOwner) {
            continue;
        }
        if ($source['schema'] === null || !is_file($source['schema'])) {
            echo "NOTE    {$owner}: no canonical schema file, structure cannot be verified\n";
            continue;
        }
        $checked++;
        $result = $verifier->verify($source['schema']);
        foreach ($result['errors'] as $error) {
            echo "ERROR   {$owner}: {$error}\n";
            $exit = 1;
        }
        foreach ($result['warnings'] as $warning) {
            echo "WARNING {$owner}: {$warning}\n";
        }
        if ($result['errors'] === []) {
            echo "verify  {$owner}: structure matches\n";
            $verifiedOwners[] = $owner;
        }
    }
    if ($checked === 0) {
        echo "verify: no owner ships a canonical schema file\n";
    }
    return $exit;
}
