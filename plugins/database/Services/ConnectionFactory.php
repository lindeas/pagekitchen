<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Database\Services;

use PDO;
use PDOException;

/**
 * Creates PDO connections from the database plugin's explicit configuration.
 *
 * The factory performs validation before opening anything. In particular,
 * SQLite files must already exist: connecting through PDO would otherwise
 * create a missing file as a side effect, which is never acceptable during a
 * web request.
 */
final class ConnectionFactory
{
    public static function create(string $root, array $config, string $pdoClass = PDO::class): PDO
    {
        if (!extension_loaded('pdo')) {
            throw new DatabaseException('The PDO extension is not available.');
        }
        self::validatePdoClass($pdoClass);

        $driver = strtolower(trim(self::stringOption($config, 'driver')));
        if ($driver === '') {
            throw new DatabaseException('Database connection driver is not configured.');
        }

        return match ($driver) {
            'sqlite' => self::sqlite($root, is_array($config['sqlite'] ?? null) ? $config['sqlite'] : [], $pdoClass),
            'mysql', 'mariadb' => self::mysql(is_array($config['mysql'] ?? null) ? $config['mysql'] : [], $pdoClass),
            default => throw new DatabaseException('Unsupported database connection driver.'),
        };
    }

    private static function sqlite(string $root, array $config, string $pdoClass): PDO
    {
        $file = trim(self::stringOption($config, 'file'));
        if ($file === '') {
            throw new DatabaseException('SQLite database file is not configured.');
        }
        if (!extension_loaded('pdo_sqlite')) {
            throw new DatabaseException('The PDO SQLite extension is not available.');
        }

        if ($file === ':memory:') {
            return self::sqliteConnect('sqlite::memory:', $pdoClass);
        }

        $path = self::resolvePath($root, $file);
        if (self::isPublicPath($root, $path)) {
            throw new DatabaseException('SQLite database files must not be inside the public document root.');
        }
        if (!is_file($path)) {
            throw new DatabaseException('The configured SQLite database file does not exist.');
        }
        $realPath = realpath($path);
        if ($realPath === false) {
            throw new DatabaseException('The configured SQLite database file cannot be resolved.');
        }
        $realPath = str_replace('\\', '/', $realPath);
        if (self::isPublicPath($root, $realPath)) {
            throw new DatabaseException('SQLite database files must not resolve inside the public document root.');
        }

        return self::sqliteConnect('sqlite:' . $realPath, $pdoClass);
    }

    private static function sqliteConnect(string $dsn, string $pdoClass): PDO
    {
        $pdo = self::connect($dsn, $pdoClass);
        try {
            // Foreign keys are off by default in SQLite, unlike the schema
            // behavior callers expect from MySQL/MariaDB. Enable enforcement
            // immediately so runtime connections share one relational contract.
            $pdo->exec('PRAGMA foreign_keys = ON');
        } catch (PDOException $exception) {
            throw new DatabaseException('SQLite connection settings could not be applied.', 0, $exception);
        }
        return $pdo;
    }

    private static function mysql(array $config, string $pdoClass): PDO
    {
        $host = trim(self::stringOption($config, 'host'));
        $name = trim(self::stringOption($config, 'name'));
        $user = trim(self::stringOption($config, 'user'));
        $password = self::stringOption($config, 'password');
        $charset = trim(self::stringOption($config, 'charset', 'utf8mb4'));
        $collation = trim(self::stringOption($config, 'collation'));
        $port = $config['port'] ?? 3306;

        if ($host === '' || $name === '' || $user === '') {
            throw new DatabaseException('MySQL connection configuration is incomplete.');
        }
        if (!self::safeDsnPart($host) || !self::safeDsnPart($name) || !preg_match('/^[A-Za-z0-9_-]+$/', $charset)) {
            throw new DatabaseException('MySQL connection configuration contains an invalid value.');
        }
        if ($collation !== '' && !preg_match('/^[A-Za-z0-9_]+$/', $collation)) {
            throw new DatabaseException('MySQL connection configuration contains an invalid value.');
        }
        if (!is_int($port) && !(is_string($port) && ctype_digit($port))) {
            throw new DatabaseException('MySQL connection port is invalid.');
        }
        $port = (int)$port;
        if ($port < 1 || $port > 65535) {
            throw new DatabaseException('MySQL connection port is invalid.');
        }
        if (!extension_loaded('pdo_mysql')) {
            throw new DatabaseException('The PDO MySQL extension is not available.');
        }

        $dsn = 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $name . ';charset=' . $charset;
        try {
            $pdo = new $pdoClass($dsn, $user, $password);
        } catch (PDOException $exception) {
            throw new DatabaseException('MySQL connection failed.', 0, $exception);
        }
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        if ($collation !== '') {
            try {
                $pdo->exec('SET NAMES ' . $charset . ' COLLATE ' . $collation);
            } catch (PDOException $exception) {
                throw new DatabaseException('MySQL connection collation could not be applied.', 0, $exception);
            }
        }
        return $pdo;
    }

    private static function connect(string $dsn, string $pdoClass, ?string $username = null, ?string $password = null): PDO
    {
        try {
            $pdo = new $pdoClass($dsn, $username, $password);
        } catch (PDOException $exception) {
            throw new DatabaseException('Database connection failed.', 0, $exception);
        }
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    private static function validatePdoClass(string $pdoClass): void
    {
        if (strcasecmp($pdoClass, PDO::class) === 0) {
            return;
        }
        if (!class_exists($pdoClass) || !is_subclass_of($pdoClass, PDO::class)) {
            throw new DatabaseException('Database PDO implementation is invalid.');
        }
    }

    /**
     * Read a scalar string option without emitting PHP warnings for malformed
     * configuration arrays. Null means unset; structured values are invalid.
     */
    private static function stringOption(array $config, string $key, string $default = ''): string
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return $default;
        }
        $value = $config[$key];
        if (!is_scalar($value) && !$value instanceof \Stringable) {
            throw new DatabaseException('Database connection configuration contains an invalid value.');
        }
        return (string)$value;
    }

    /** DSN parts must not be able to inject additional DSN options. */
    private static function safeDsnPart(string $value): bool
    {
        return $value !== '' && !str_contains($value, ';') && !preg_match('/[\x00-\x1F\x7F]/', $value);
    }

    private static function resolvePath(string $root, string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if (!str_starts_with($path, '/') && !preg_match('/^[A-Za-z]:\//', $path)) {
            $path = rtrim(str_replace('\\', '/', $root), '/') . '/' . $path;
        }
        return self::normalizePath($path);
    }

    /** Lexically normalize a path enough for a document-root boundary check. */
    private static function normalizePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $prefix = '';
        if (preg_match('/^[A-Za-z]:\//', $path)) {
            $prefix = substr($path, 0, 3);
            $path = substr($path, 3);
        } elseif (str_starts_with($path, '/')) {
            $prefix = '/';
            $path = substr($path, 1);
        }

        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        return $prefix . implode('/', $parts);
    }

    private static function isPublicPath(string $root, string $path): bool
    {
        $realRoot = realpath($root);
        $baseRoot = $realRoot !== false ? $realRoot : $root;
        $publicRoot = str_replace('\\', '/', $baseRoot . '/public_html');
        $realPublicRoot = realpath($publicRoot);
        if ($realPublicRoot !== false) {
            $publicRoot = str_replace('\\', '/', $realPublicRoot);
        }
        $publicRoot = self::normalizePath($publicRoot);
        $path = self::normalizePath(str_replace('\\', '/', $path));
        return $path === $publicRoot || str_starts_with($path, $publicRoot . '/');
    }
}
