<?php
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Router for PHP's built-in development server.
 * Existing public files are served directly; every other request enters the
 * kernel. Production Apache/nginx deployments do not need this file.
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$file = __DIR__ . '/../public_html' . $path;
if ($path !== '/' && is_file($file)) {
    return false;
}
require __DIR__ . '/../public_html/index.php';
