<?php
// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

/**
 * Web entry point.
 *
 * This file stays intentionally tiny so Apache, nginx, and the PHP built-in
 * server can all use the same boot path. Runtime decisions belong in Kernel.
 */

$root = dirname(__DIR__);
require $root . '/app/bootstrap.php';

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Request;

Kernel::boot($root)->handle(Request::capture())->send();
