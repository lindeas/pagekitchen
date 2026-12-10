#!/usr/bin/env php
<?php
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Convenience wrapper for local development.
 * Arguments are shell-escaped before being passed to the PHP server command.
 */

$host = $argv[1] ?? '127.0.0.1:8000';
$root = dirname(__DIR__);
passthru('php -S ' . escapeshellarg($host) . ' -t ' . escapeshellarg($root . '/public_html') . ' ' . escapeshellarg($root . '/scripts/router.php'));
