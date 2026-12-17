<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Database\Services;

use PageKitchen\Core\Kernel;
use PDO;
use WeakMap;

/**
 * Lazy per-kernel connection holder.
 *
 * Plugin bootstrap files run before routing and must not open sockets or
 * touch database files. This service creates the PDO object only when a real
 * database consumer asks for it, then reuses that one connection for the rest
 * of the request. A small object-keyed registry keeps fixture kernels and
 * long-running workers from leaking one kernel's configuration into another.
 */
final class DatabaseService
{
    private static ?WeakMap $instances = null;

    private ?PDO $pdo = null;

    private function __construct(private string $root, private array $config) {}

    public static function forKernel(Kernel $kernel): self
    {
        self::$instances ??= new WeakMap();
        if (!isset(self::$instances[$kernel])) {
            $config = $kernel->config()->get('database.connection', []);
            self::$instances[$kernel] = new self(
                $kernel->root(),
                is_array($config) ? $config : []
            );
        }
        return self::$instances[$kernel];
    }

    public function pdo(string $pdoClass = PDO::class): PDO
    {
        if ($this->pdo === null) {
            $this->pdo = ConnectionFactory::create($this->root, $this->config, $pdoClass);
        }
        return $this->pdo;
    }
}
