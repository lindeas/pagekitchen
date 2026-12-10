<?php
// SPDX-License-Identifier: GPL-2.0-or-later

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
