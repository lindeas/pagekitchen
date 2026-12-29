<?php
declare(strict_types=1);

/**
 * Optional live MySQL/MariaDB integration checks for the database plugin.
 *
 * These checks are deliberately configuration-dependent because the portable
 * core suite must not require a database server. They activate automatically
 * when config/database-test.conf.php or the PK_TEST_MYSQL_* variables describe
 * a disposable test database. Without that configuration the file skips
 * cleanly and adds no passes.
 *
 * Run: php tests/plugins/database/DatabaseMysqlIntegrationTest.php
 */

require_once dirname(__DIR__, 3) . '/app/bootstrap.php';

use PageKitchen\Plugins\Database\Services\ConnectionFactory;

class DatabaseMysqlIntegrationPdo extends PDO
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

$root = dirname(__DIR__, 3);
require_once dirname(__DIR__, 2) . '/test-support.php';
$integrationConfig = pk_test_mysql_integration_config($root);
$mysqlConfig = $integrationConfig['config'];
$host = $mysqlConfig['host'];
$name = $mysqlConfig['name'];
$user = $mysqlConfig['user'];

if ($integrationConfig['error'] !== '') {
    echo 'FAIL  ' . $integrationConfig['error'] . "\n";
    echo "Results: 0 passed, 1 failed\n";
    exit(1);
}
if (!$integrationConfig['configured']) {
    echo "SKIP  live MySQL/MariaDB integration is not configured\n";
    echo "Results: 0 passed, 0 failed\n";
    exit(0);
}
if ($host === '' || $name === '' || $user === '') {
    echo "FAIL  configured MySQL test access is incomplete\n";
    echo "Results: 0 passed, 1 failed\n";
    exit(1);
}
if (stripos((string)$name, 'test') === false) {
    echo "FAIL  configured MySQL database name must identify a test database\n";
    echo "Results: 0 passed, 1 failed\n";
    exit(1);
}

foreach (['mysql', 'mariadb'] as $driver) {
    $pdo = null;
    try {
        $pdo = ConnectionFactory::create($root, [
            'driver' => $driver,
            'mysql' => $mysqlConfig,
        ]);
    } catch (Throwable $exception) {
        // The boolean check below carries the failure without printing server
        // details or credentials into test output.
    }
    ok($pdo instanceof PDO, $driver . ' live test connection opens');
    if (!$pdo instanceof PDO) {
        continue;
    }

    ok($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql', $driver . ' uses the PDO MySQL driver');
    ok($pdo->query('SELECT DATABASE()')->fetchColumn() === $name, $driver . ' connects to the configured test database');
    ok($pdo->getAttribute(PDO::ATTR_ERRMODE) === PDO::ERRMODE_EXCEPTION, $driver . ' live connection uses exception error mode');

    $writeRead = false;
    $temporaryTableCreated = false;
    try {
        $pdo->exec('CREATE TEMPORARY TABLE pk_mysql_integration_check (id INT PRIMARY KEY AUTO_INCREMENT, value VARCHAR(64) NOT NULL) ENGINE=InnoDB');
        $temporaryTableCreated = true;
        $statement = $pdo->prepare('INSERT INTO pk_mysql_integration_check (value) VALUES (?)');
        $statement->execute(['pagekitchen-integration']);
        $writeRead = $pdo->query('SELECT value FROM pk_mysql_integration_check')->fetchColumn() === 'pagekitchen-integration';
    } catch (Throwable $exception) {
        // The check below reports the failed write/read path.
    }
    if ($temporaryTableCreated) {
        try {
            $pdo->exec('DROP TEMPORARY TABLE pk_mysql_integration_check');
        } catch (Throwable $exception) {
            // Temporary tables also vanish with the connection at shutdown.
        }
    }
    ok($writeRead, $driver . ' live connection supports prepared write and read');
}

$subclassPdo = null;
try {
    $subclassPdo = ConnectionFactory::create($root, [
        'driver' => 'mysql',
        'mysql' => $mysqlConfig,
    ], DatabaseMysqlIntegrationPdo::class);
} catch (Throwable $exception) {
}
ok($subclassPdo instanceof DatabaseMysqlIntegrationPdo, 'PDO subclass is used for a live MySQL connection');

if ($mysqlConfig['collation'] !== '' && $subclassPdo instanceof PDO) {
    ok(
        $subclassPdo->query('SELECT @@collation_connection')->fetchColumn() === $mysqlConfig['collation'],
        'configured MySQL collation is applied'
    );
}

// Use an impossible wrong password as the marker, then inspect the whole
// exception chain without printing either the marker or server details.
$wrongPassword = 'pk-test-wrong-password-' . getmypid();
$wrongPasswordConfig = $mysqlConfig;
$wrongPasswordConfig['password'] = $wrongPassword;
$passwordFailure = null;
try {
    ConnectionFactory::create($root, [
        'driver' => 'mysql',
        'mysql' => $wrongPasswordConfig,
    ]);
} catch (Throwable $exception) {
    $passwordFailure = $exception;
}
$passwordMessages = [];
for ($exception = $passwordFailure; $exception instanceof Throwable; $exception = $exception->getPrevious()) {
    $passwordMessages[] = $exception->getMessage();
}
ok(
    $passwordFailure instanceof Throwable && !str_contains(implode("\n", $passwordMessages), $wrongPassword),
    'connection failure messages do not expose the password'
);

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
