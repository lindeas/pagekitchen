<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Database\Services;

/**
 * Configuration or connection failure in the optional database provider.
 * Messages are deliberately free of credentials and server-supplied DSNs.
 */
final class DatabaseException extends \RuntimeException
{
}
