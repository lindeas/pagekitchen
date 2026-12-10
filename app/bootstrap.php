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
    }
});

require_once __DIR__ . '/plugin-api.php';
