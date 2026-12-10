<?php
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Dependency-free bootstrap and PSR-4-style class autoloader.
 *
 * PageKitchen deliberately does not require Composer. Class files under
 * `PageKitchen\` map directly to paths below `app/`, which keeps deployment
 * possible with plain PHP file copies.
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'PageKitchen\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = __DIR__ . '/' . $relative . '.php';
    if (is_file($file)) {
        require $file;
        return;
    }

    // Plugin classes use `PageKitchen\Plugins\Example\...` and map to
    // `plugins/example/...`. Loading a class does not enable the plugin;
    // plugin bootstrap files still run only through PluginManager.
    if (!str_starts_with($relative, 'Plugins/')) {
        return;
    }
    $parts = explode('/', substr($relative, strlen('Plugins/')));
    $namespacePlugin = array_shift($parts);
    if ($namespacePlugin === null || !preg_match('/^[A-Za-z0-9]+$/', $namespacePlugin)) {
        return;
    }
    $plugin = strtolower((string)preg_replace('/(?<!^)[A-Z]/', '-$0', $namespacePlugin));
    $file = dirname(__DIR__) . '/plugins/' . $plugin . '/' . implode('/', $parts) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require_once __DIR__ . '/plugin-api.php';
