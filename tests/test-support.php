<?php
declare(strict_types=1);

/**
 * Shared support for the standalone test scripts.
 *
 * This file is not a test — the runner discovers only *Test.php. Its one job
 * is the cleanup contract: tests create fixture trees and spool directories
 * below the system temp dir, and every one of them must be gone when the
 * test process ends. Because each test runs in its own process, registering
 * removals with the shutdown handler covers even tests that exit early on a
 * failure; the results line is already printed by then.
 *
 * Usage in a test: require this file once, then call
 * `pk_test_register_cleanup($path)` for every temporary file or directory
 * the moment it is created.
 */

/**
 * Remove a file, symlink, or directory tree without ever following symlinks.
 * Fixture roots contain symlinks into the real plugin sources; recursing
 * through one would delete tracked project files, so link nodes are unlinked
 * directly and never descended into. Cleanup is best-effort by design: a
 * removal problem must never fail or mask the test's own results.
 */
function pk_test_remove_tree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    $entries = scandir($path);
    if ($entries === false) {
        return;
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        pk_test_remove_tree($path . '/' . $entry);
    }
    @rmdir($path);
}

/**
 * Schedule a path for removal when the test process ends. Register every
 * temporary artifact immediately after creating it; duplicates and missing
 * paths are harmless.
 */
function pk_test_register_cleanup(string $path): void
{
    $GLOBALS['pk_test_cleanup_paths'][] = $path;
}

register_shutdown_function(static function (): void {
    foreach ($GLOBALS['pk_test_cleanup_paths'] ?? [] as $path) {
        pk_test_remove_tree($path);
    }
});

/**
 * Live MySQL/MariaDB integration test access, shared by every live test.
 *
 * The machine-local config/database-test.conf.php file (ignored by git) or
 * the PK_TEST_MYSQL_* environment variables describe a disposable test
 * database. The file's existence means the integration is expected to run;
 * malformed or incomplete access must fail loudly rather than quietly
 * shelving the live checks again. Environment variables override file values
 * key by key, which is useful in CI and one-off verification.
 *
 * @return array{config: array, configured: bool, error: string}
 */
function pk_test_mysql_integration_config(string $root): array
{
    $config = [
        'host' => '',
        'port' => 3306,
        'name' => '',
        'user' => '',
        'password' => '',
        'charset' => 'utf8mb4',
        'collation' => '',
    ];
    $keys = array_keys($config);
    $configured = false;
    $error = '';

    $file = $root . '/config/database-test.conf.php';
    if (is_file($file)) {
        $configured = true;
        $fileConfig = require $file;
        if (!is_array($fileConfig)) {
            $error = 'database test configuration must return an array';
        } else {
            foreach ($fileConfig as $key => $value) {
                if (!in_array((string)$key, $keys, true) || !is_scalar($value)) {
                    $error = 'database test configuration contains an unknown or non-scalar value';
                    break;
                }
                $value = (string)$value;
                $config[$key] = $key === 'password' ? $value : trim($value);
            }
        }
    }

    foreach ($keys as $key) {
        $value = getenv('PK_TEST_MYSQL_' . strtoupper($key));
        if (is_string($value)) {
            if ($key !== 'password' && trim($value) !== '') {
                $configured = true;
            }
            $config[$key] = $key === 'password' ? $value : trim($value);
        }
    }
    return ['config' => $config, 'configured' => $configured, 'error' => $error];
}

/**
 * Shared guard for live MySQL tests: validates the loader result, enforces
 * the test-database naming rule, and either connects or exits the process
 * with the correct skip/fail results line.
 */
function pk_test_mysql_connect_or_skip(array $integration, string $skipLabel): PDO
{
    if ($integration['error'] !== '') {
        echo 'FAIL  ' . $integration['error'] . "\n";
        echo "Results: 0 passed, 1 failed\n";
        exit(1);
    }
    if (!$integration['configured']) {
        echo "SKIP  {$skipLabel}\n";
        echo "Results: 0 passed, 0 failed\n";
        exit(0);
    }
    $config = $integration['config'];
    if (trim((string)$config['host']) === '' || trim((string)$config['name']) === '' || trim((string)$config['user']) === '') {
        echo "FAIL  configured MySQL test access is incomplete\n";
        echo "Results: 0 passed, 1 failed\n";
        exit(1);
    }
    // Live tests write and drop real tables, so the database name must carry
    // an explicit test marker; a production-looking name refuses to run.
    if (stripos((string)$config['name'], 'test') === false) {
        echo "FAIL  configured MySQL database name must identify a test database\n";
        echo "Results: 0 passed, 1 failed\n";
        exit(1);
    }
    $dsn = 'mysql:host=' . $config['host'] . ';port=' . (int)$config['port'] . ';dbname=' . $config['name'] . ';charset=' . $config['charset'];
    $pdo = new PDO($dsn, (string)$config['user'], (string)$config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if (($config['collation'] ?? '') !== '') {
        $pdo->exec("SET NAMES " . preg_replace('/[^a-z0-9_]/i', '', (string)$config['charset']) . ' COLLATE ' . preg_replace('/[^a-z0-9_]/i', '', (string)$config['collation']));
    }
    return $pdo;
}
