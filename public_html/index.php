<?php
// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

/**
 * Web entry point.
 *
 * This file stays intentionally tiny so Apache, nginx, and the PHP built-in
 * server can all use the same boot path. Runtime decisions belong in Kernel.
 */

// Resolve through the filesystem, not string arithmetic: dirname() would
// cut away a trailing symlink component before the kernel could follow it,
// breaking deployments where the webroot is a symlink straight at
// public_html. realpath() always lands inside the actual deployment.
$root = realpath(__DIR__ . '/..');
require $root . '/app/bootstrap.php';

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Request;

Kernel::boot($root)->handle(Request::capture())->send();
