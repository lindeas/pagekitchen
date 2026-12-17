<?php
declare(strict_types=1);

/**
 * Database plugin tests.
 *
 * Covers the detached default, lazy connection creation, dependency loading,
 * SQLite file and memory connections, path safety, and explicit configuration
 * failures. Hook registration is process-global inside this one test process,
 * so the checks also prove that a once-registered provider does not leak into
 * later kernels where the plugin is not loaded.
 *
 * Run: php tests/plugins/database/DatabasePluginTest.php
 */

require_once dirname(__DIR__, 3) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/test-support.php';

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Request;
use PageKitchen\Plugins\Database\Services\ConnectionFactory;
use PageKitchen\Plugins\Database\Services\DatabaseException;

class DatabasePluginTestPdo extends PDO
{
}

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

function tempRoot(string $prefix): string
{
    $root = sys_get_temp_dir() . '/' . $prefix . '-' . getmypid() . '-' . uniqid();
    pk_test_register_cleanup($root);
    mkdir($root, 0777, true);
    return $root;
}

function makeDatabaseApp(bool $databaseEnabled, array $enabledPlugins, ?array $databasePluginConfig): string
{
    $root = tempRoot('pk-database-test');
    mkdir($root . '/config/plugins', 0777, true);
    mkdir($root . '/content/pages', 0777, true);
    mkdir($root . '/app/Views/layouts', 0777, true);
    mkdir($root . '/app/Views/pages', 0777, true);
    mkdir($root . '/app/Views/errors', 0777, true);
    mkdir($root . '/plugins', 0777, true);
    mkdir($root . '/data', 0777, true);
    symlink(dirname(__DIR__, 3) . '/plugins/database', $root . '/plugins/database');

    $enabled = '[' . implode(', ', array_map(static fn(string $plugin): string => "'" . $plugin . "'", $enabledPlugins)) . ']';
    $databaseEnabledPhp = $databaseEnabled ? 'true' : 'false';
    file_put_contents($root . '/config/pagekitchen.defaults.php', <<<PHP
<?php
return [
    'site' => ['name' => 'Fixture', 'slogan' => '', 'base_url' => 'http://localhost', 'language' => 'en'],
    'theme' => 'base',
    'routing' => ['mode' => 'query'],
    'database' => ['enabled' => {$databaseEnabledPhp}],
    'auth' => ['enabled' => false],
    'plugins' => ['enabled' => {$enabled}],
];
PHP);

    if ($databasePluginConfig !== null) {
        file_put_contents(
            $root . '/config/plugins/database.conf.php',
            "<?php\nreturn " . var_export($databasePluginConfig, true) . ";\n"
        );
    }

    file_put_contents($root . '/config/routes.php', <<<'PHP'
<?php
use PageKitchen\Controllers\PageController;
return [
    '/' => [PageController::class, 'home'],
    '/{slug}' => [PageController::class, 'show'],
];
PHP);
    file_put_contents($root . '/app/Views/layouts/base.php', 'layout[<?= $content ?>]');
    file_put_contents($root . '/app/Views/pages/page.php', 'page:<?= $page["html"] ?? "" ?>');
    file_put_contents($root . '/app/Views/errors/404.php', 'missing');
    file_put_contents($root . '/content/pages/home.md', "---\ntitle: Home\n---\n\nHome body.\n");
    return $root;
}

function databaseExceptionFor(callable $callback): ?DatabaseException
{
    try {
        $callback();
    } catch (DatabaseException $exception) {
        return $exception;
    }
    return null;
}

// --- Disabled capability: no provider, no connection, static output intact ---

$disabledRoot = makeDatabaseApp(false, ['database'], [
    'connection' => ['driver' => 'sqlite', 'sqlite' => ['file' => 'data/disabled.sqlite']],
]);
touch($disabledRoot . '/data/disabled.sqlite');
$disabledKernel = Kernel::boot($disabledRoot);
$disabledResponse = $disabledKernel->handle(new Request('GET', '/', [], [], []));
ok($disabledResponse->status() === 200, 'disabled database leaves static page rendering intact');
ok(str_contains($disabledResponse->body(), 'Home body.'), 'disabled database still renders page content');
ok(!in_array('database', array_keys($disabledKernel->plugins()->loaded()), true), 'database provider does not load while the capability is disabled');
ok(pk_apply_filter('database.connection', null, ['kernel' => $disabledKernel]) === null, 'disabled database leaves the connection filter null');

$blockedRoot = makeDatabaseApp(false, ['dbuser'], [
    'connection' => ['driver' => 'sqlite', 'sqlite' => ['file' => 'data/blocked.sqlite']],
]);
touch($blockedRoot . '/data/blocked.sqlite');
mkdir($blockedRoot . '/plugins/dbuser', 0777, true);
file_put_contents($blockedRoot . '/plugins/dbuser/plugin.json', json_encode([
    'name' => 'dbuser',
    'requires' => ['plugins' => ['database']],
]));
file_put_contents($blockedRoot . '/plugins/dbuser/bootstrap.php', "<?php\n// no-op fixture consumer\n");
$blockedKernel = Kernel::boot($blockedRoot);
$blockedResponse = $blockedKernel->handle(new Request('GET', '/', [], [], []));
$blockedLoaded = array_keys($blockedKernel->plugins()->loaded());
ok($blockedResponse->status() === 200, 'disabled database dependency chain leaves static rendering intact');
ok(!in_array('database', $blockedLoaded, true), 'disabled capability blocks the database dependency');
ok(!in_array('dbuser', $blockedLoaded, true), 'disabled capability skips the dependent plugin');

// --- Enabled but unused: bootstrap and static rendering stay lazy ------------

$unconfiguredRoot = makeDatabaseApp(true, ['database'], null);
$unconfiguredKernel = Kernel::boot($unconfiguredRoot);
$unconfiguredResponse = $unconfiguredKernel->handle(new Request('GET', '/', [], [], []));
ok($unconfiguredResponse->status() === 200, 'enabled database without plugin configuration leaves static rendering intact');
$unconfiguredException = databaseExceptionFor(static function () use ($unconfiguredKernel): void {
    pk_apply_filter('database.connection', null, ['kernel' => $unconfiguredKernel]);
});
ok($unconfiguredException instanceof DatabaseException, 'missing plugin configuration means not configured at the point of use');

$missingRoot = makeDatabaseApp(true, ['database'], [
    'connection' => ['driver' => 'sqlite', 'sqlite' => ['file' => 'data/missing.sqlite']],
]);
$missingKernel = Kernel::boot($missingRoot);
$missingResponse = $missingKernel->handle(new Request('GET', '/', [], [], []));
ok($missingResponse->status() === 200, 'enabled database does not connect during static rendering');
ok(in_array('database', array_keys($missingKernel->plugins()->loaded()), true), 'enabled database plugin loads when explicitly enabled');
$missingException = databaseExceptionFor(static function () use ($missingKernel): void {
    pk_apply_filter('database.connection', null, ['kernel' => $missingKernel]);
});
ok($missingException instanceof DatabaseException, 'missing SQLite file fails loudly at the point of use');
ok(!is_file($missingRoot . '/data/missing.sqlite'), 'failed SQLite connection never creates the missing file');

// --- Dependency loading and a real SQLite file connection --------------------

$dependentRoot = makeDatabaseApp(true, ['dbuser'], [
    'connection' => ['driver' => 'sqlite', 'sqlite' => ['file' => 'data/app.sqlite']],
]);
touch($dependentRoot . '/data/app.sqlite');
mkdir($dependentRoot . '/plugins/dbuser', 0777, true);
file_put_contents($dependentRoot . '/plugins/dbuser/plugin.json', json_encode([
    'name' => 'dbuser',
    'requires' => ['plugins' => ['database']],
]));
file_put_contents($dependentRoot . '/plugins/dbuser/bootstrap.php', "<?php\n// no-op fixture consumer\n");
$dependentKernel = Kernel::boot($dependentRoot);
$dependentKernel->handle(new Request('GET', '/', [], [], []));
$loaded = array_keys($dependentKernel->plugins()->loaded());
ok(in_array('dbuser', $loaded, true), 'database-consuming fixture plugin loads');
ok(in_array('database', $loaded, true), 'database provider loads automatically as a hard dependency');
$databasePosition = array_search('database', $loaded, true);
$dbuserPosition = array_search('dbuser', $loaded, true);
ok($databasePosition !== false && $dbuserPosition !== false && $databasePosition < $dbuserPosition, 'database provider loads before the dependent plugin');
$pdo = pk_apply_filter('database.connection', null, ['kernel' => $dependentKernel]);
ok($pdo instanceof PDO, 'configured SQLite connection returns a PDO instance');
ok($pdo instanceof PDO && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite', 'configured connection uses the SQLite driver');
ok($pdo instanceof PDO && (int)$pdo->query('SELECT 1')->fetchColumn() === 1, 'SQLite connection can execute a query');
$fileWriteRead = false;
if ($pdo instanceof PDO) {
    $pdo->exec('CREATE TABLE file_write_check (value TEXT)');
    $pdo->exec("INSERT INTO file_write_check (value) VALUES ('file-kept')");
    $fileWriteRead = $pdo->query('SELECT value FROM file_write_check')->fetchColumn() === 'file-kept';
}
ok($fileWriteRead, 'SQLite file connection supports write and read');
$again = pk_apply_filter('database.connection', null, ['kernel' => $dependentKernel]);
ok($pdo instanceof PDO && $again === $pdo, 'connection filter reuses the same PDO per kernel');
ok($pdo instanceof PDO && $pdo->getAttribute(PDO::ATTR_ERRMODE) === PDO::ERRMODE_EXCEPTION, 'connection uses exception error mode');
ok(pk_apply_filter('database.connection', null) === null, 'connection filter without a kernel stays null');

$isolatedRoot = makeDatabaseApp(true, ['database'], [
    'connection' => ['driver' => 'sqlite', 'sqlite' => ['file' => 'data/isolated.sqlite']],
]);
touch($isolatedRoot . '/data/isolated.sqlite');
$isolatedKernel = Kernel::boot($isolatedRoot);
$isolatedKernel->handle(new Request('GET', '/', [], [], []));
$isolatedPdo = pk_apply_filter('database.connection', null, ['kernel' => $isolatedKernel]);
ok($pdo instanceof PDO && $isolatedPdo instanceof PDO && $isolatedPdo !== $pdo, 'different kernels receive separate connections');

$lateDisabledRoot = makeDatabaseApp(false, ['database'], [
    'connection' => ['driver' => 'sqlite', 'sqlite' => ['file' => ':memory:']],
]);
$lateDisabledKernel = Kernel::boot($lateDisabledRoot);
$lateDisabledKernel->handle(new Request('GET', '/', [], [], []));
ok(!in_array('database', array_keys($lateDisabledKernel->plugins()->loaded()), true), 'later disabled kernel does not load the database provider');
ok(pk_apply_filter('database.connection', null, ['kernel' => $lateDisabledKernel]) === null, 'once-registered provider does not leak into a disabled kernel');

// --- CLI tooling access: no web request, explicit plugin loading --------------

$cliRoot = makeDatabaseApp(true, ['database'], [
    'connection' => ['driver' => 'sqlite', 'sqlite' => ['file' => ':memory:']],
]);
$cliKernel = Kernel::boot($cliRoot);
ok($cliKernel->plugins() === null, 'kernel without a request has no plugins loaded yet');
ok(pk_apply_filter('database.connection', null, ['kernel' => $cliKernel]) === null, 'connection filter stays null before CLI plugin loading');
$cliManager = $cliKernel->loadPlugins();
ok(in_array('database', array_keys($cliManager->loaded()), true), 'explicit plugin loading boots the database provider without a request');
ok($cliKernel->loadPlugins() === $cliManager, 'plugin loading is memoized per kernel');
$cliPdo = pk_apply_filter('database.connection', null, ['kernel' => $cliKernel]);
ok($cliPdo instanceof PDO && (int)$cliPdo->query('SELECT 1')->fetchColumn() === 1, 'CLI tooling receives a working connection after explicit plugin loading');

// --- Construction-time PDO implementation seam --------------------------------

$instrumentedRoot = makeDatabaseApp(true, ['database'], [
    'connection' => ['driver' => 'sqlite', 'sqlite' => ['file' => 'data/instrumented.sqlite']],
]);
touch($instrumentedRoot . '/data/instrumented.sqlite');
$instrumentedKernel = Kernel::boot($instrumentedRoot);
$instrumentedKernel->handle(new Request('GET', '/', [], [], []));
// Registering after the provider has booted proves that lazy construction —
// not bootstrap order — decides which PDO implementation is used.
pk_register_filter(
    'database.connection.pdo_class',
    static fn(string $class, array $context): string => ($context['kernel'] ?? null) === $instrumentedKernel
        ? DatabasePluginTestPdo::class
        : $class
);
$instrumentedPdo = pk_apply_filter('database.connection', null, ['kernel' => $instrumentedKernel]);
ok($instrumentedPdo instanceof DatabasePluginTestPdo, 'PDO implementation filter is honored after plugin bootstrap');
ok($instrumentedPdo instanceof PDO && (int)$instrumentedPdo->query('SELECT 1')->fetchColumn() === 1, 'PDO subclass connection can execute a query');

// --- Factory validation and SQLite path safety --------------------------------

$factoryRoot = tempRoot('pk-database-factory-test');
mkdir($factoryRoot . '/data', 0777, true);
mkdir($factoryRoot . '/public_html', 0777, true);
touch($factoryRoot . '/data/ok.sqlite');
touch($factoryRoot . '/public_html/unsafe.sqlite');

$absolutePathPdo = ConnectionFactory::create($factoryRoot, [
    'driver' => 'sqlite',
    'sqlite' => ['file' => $factoryRoot . '/data/ok.sqlite'],
]);
ok($absolutePathPdo instanceof PDO && $absolutePathPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite', 'absolute SQLite file path is accepted');

// A file named Array makes this check strict: simply casting the malformed
// value would otherwise connect successfully instead of rejecting the type.
touch($factoryRoot . '/Array');
$invalidSqliteFileType = databaseExceptionFor(static function () use ($factoryRoot): void {
    ConnectionFactory::create($factoryRoot, [
        'driver' => 'sqlite',
        'sqlite' => ['file' => ['data/ok.sqlite']],
    ]);
});
ok($invalidSqliteFileType instanceof DatabaseException, 'structured SQLite file configuration is refused');

$memory = ConnectionFactory::create($factoryRoot, [
    'driver' => 'sqlite',
    'sqlite' => ['file' => ':memory:'],
]);
$memory->exec('CREATE TABLE memory_check (value TEXT)');
$memory->exec("INSERT INTO memory_check (value) VALUES ('kept')");
ok($memory->query('SELECT value FROM memory_check')->fetchColumn() === 'kept', 'SQLite memory connection supports write and read');
ok((int)$memory->query('SELECT COUNT(*) FROM memory_check')->fetchColumn() === 1, 'SQLite memory connection keeps state on the shared PDO');

$memory->exec('CREATE TABLE fk_parent (id INTEGER PRIMARY KEY)');
$memory->exec('CREATE TABLE fk_child (parent_id INTEGER NOT NULL REFERENCES fk_parent(id))');
$foreignKeyRejected = false;
try {
    $memory->exec('INSERT INTO fk_child (parent_id) VALUES (999)');
} catch (PDOException $exception) {
    $foreignKeyRejected = true;
}
ok($foreignKeyRejected, 'SQLite connection enforces foreign keys');

$invalidPdoClass = databaseExceptionFor(static function () use ($factoryRoot): void {
    ConnectionFactory::create($factoryRoot, [
        'driver' => 'sqlite',
        'sqlite' => ['file' => ':memory:'],
    ], 'Missing\\DatabasePluginTestPdo');
});
ok($invalidPdoClass instanceof DatabaseException, 'invalid PDO implementation class is refused before connecting');

$publicException = databaseExceptionFor(static function () use ($factoryRoot): void {
    ConnectionFactory::create($factoryRoot, [
        'driver' => 'sqlite',
        'sqlite' => ['file' => 'public_html/unsafe.sqlite'],
    ]);
});
ok($publicException instanceof DatabaseException, 'SQLite file inside public document root is refused');

symlink($factoryRoot . '/public_html/unsafe.sqlite', $factoryRoot . '/data/linked.sqlite');
$linkedPublicException = databaseExceptionFor(static function () use ($factoryRoot): void {
    ConnectionFactory::create($factoryRoot, [
        'driver' => 'sqlite',
        'sqlite' => ['file' => 'data/linked.sqlite'],
    ]);
});
ok($linkedPublicException instanceof DatabaseException, 'SQLite symlink resolving inside public document root is refused');

$unconfigured = databaseExceptionFor(static function () use ($factoryRoot): void {
    ConnectionFactory::create($factoryRoot, []);
});
ok($unconfigured instanceof DatabaseException, 'empty connection configuration fails as not configured');

$unsupported = databaseExceptionFor(static function () use ($factoryRoot): void {
    ConnectionFactory::create($factoryRoot, ['driver' => 'oracle']);
});
ok($unsupported instanceof DatabaseException, 'unsupported connection driver is refused');

$incompleteMysql = databaseExceptionFor(static function () use ($factoryRoot): void {
    ConnectionFactory::create($factoryRoot, [
        'driver' => 'mysql',
        'mysql' => ['host' => 'localhost', 'name' => '', 'user' => ''],
    ]);
});
ok($incompleteMysql instanceof DatabaseException, 'incomplete MySQL configuration is refused before connecting');

$invalidPort = databaseExceptionFor(static function () use ($factoryRoot): void {
    ConnectionFactory::create($factoryRoot, [
        'driver' => 'mysql',
        'mysql' => ['host' => 'localhost', 'port' => 70000, 'name' => 'app', 'user' => 'app'],
    ]);
});
ok($invalidPort instanceof DatabaseException, 'invalid MySQL port is refused before connecting');

$invalidCollation = databaseExceptionFor(static function () use ($factoryRoot): void {
    ConnectionFactory::create($factoryRoot, [
        'driver' => 'mysql',
        'mysql' => [
            'host' => 'localhost',
            'name' => 'app',
            'user' => 'app',
            'collation' => 'utf8mb4_unicode_ci;SET sql_log_bin=0',
        ],
    ]);
});
ok($invalidCollation instanceof DatabaseException, 'invalid MySQL collation is refused before connecting');

$dsnInjection = databaseExceptionFor(static function () use ($factoryRoot): void {
    ConnectionFactory::create($factoryRoot, [
        'driver' => 'mysql',
        'mysql' => ['host' => 'localhost;port=1234', 'name' => 'app', 'user' => 'app'],
    ]);
});
ok($dsnInjection instanceof DatabaseException, 'MySQL host cannot inject extra DSN options');

$databaseNameInjection = databaseExceptionFor(static function () use ($factoryRoot): void {
    ConnectionFactory::create($factoryRoot, [
        'driver' => 'mysql',
        'mysql' => ['host' => 'localhost', 'name' => 'app;charset=latin1', 'user' => 'app'],
    ]);
});
ok($databaseNameInjection instanceof DatabaseException, 'MySQL database name cannot inject extra DSN options');

$invalidCharset = databaseExceptionFor(static function () use ($factoryRoot): void {
    ConnectionFactory::create($factoryRoot, [
        'driver' => 'mysql',
        'mysql' => [
            'host' => 'localhost',
            'name' => 'app',
            'user' => 'app',
            'charset' => 'utf8mb4;collation=utf8mb4_unicode_ci',
        ],
    ]);
});
ok($invalidCharset instanceof DatabaseException, 'invalid MySQL charset is refused before connecting');

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
