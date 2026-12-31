<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Email\Services;

use RuntimeException;

/** Email plugin operational failure: unsafe paths, unwritable spool, bad configuration. */
final class EmailException extends RuntimeException {}
