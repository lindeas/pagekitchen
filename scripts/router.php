<?php
// SPDX-License-Identifier: GPL-2.0-or-later

// Built-in-server router: static files win; everything else enters the kernel.
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$file = __DIR__ . '/../public_html' . $path;
if ($path !== '/' && is_file($file)) {
    return false;
}
require __DIR__ . '/../public_html/index.php';
