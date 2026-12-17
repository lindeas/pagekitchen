<?php
// SPDX-License-Identifier: GPL-2.0-or-later

use PageKitchen\Core\Kernel;
use PageKitchen\Plugins\Database\Services\DatabaseService;

/**
 * Database plugin bootstrap.
 *
 * The plugin only registers the connection filter. It deliberately does not
 * open a connection here: bootstrap runs for every request that loads the
 * plugin, while only database-backed features should pay connection costs or
 * expose connection failures.
 *
 *   database.connection — filter: supplies the shared PDO connection.
 *       value: PDO instance or null, initially null
 *       context: kernel
 *
 *   database.connection.pdo_class — filter: selects the PDO implementation
 *       used when the lazy connection is first constructed.
 *       value: class name, initially PDO::class
 *       context: kernel
 */

pk_register_filter('database.connection', static function (mixed $connection, array $context): mixed {
    if ($connection instanceof PDO) {
        return $connection;
    }
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel) {
        return $connection;
    }
    // Hook registration is process-global, while plugin loading is per kernel.
    // A long-running process must not let a connection leak into a kernel where
    // this provider was disabled or skipped.
    $plugins = $kernel->plugins();
    if ($plugins === null || !$plugins->isLoaded('database')) {
        return $connection;
    }
    $pdoClass = pk_apply_filter('database.connection.pdo_class', PDO::class, ['kernel' => $kernel]);
    return DatabaseService::forKernel($kernel)->pdo(is_string($pdoClass) ? $pdoClass : '');
});
