<?php
// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/bootstrap.php';

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Request;

Kernel::boot($root)->handle(Request::capture())->send();
