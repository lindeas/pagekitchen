<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Account\Services;

use PageKitchen\Core\Session;

/**
 * Session flash messages for the self-service account flows.
 *
 * A successful POST redirects back to the form, and the flash carries the
 * outcome across that redirect so a browser refresh neither resubmits nor
 * loses the confirmation. Uses the shared feature session, started only when
 * the feature is actually used. The key is flow-scoped because the flash copy
 * is flow-specific: a registration confirmation surfacing on the reset form —
 * two tabs, one interrupted redirect — would read as nonsense.
 */
final class RegisterFlash
{
    private const FLASH_KEY = 'pagekitchen_account_flash';

    public static function set(Session $session, string $flow, string $type, string $message): void
    {
        $session->start();
        $_SESSION[self::FLASH_KEY][$flow] = ['type' => $type, 'message' => $message];
    }

    /** Return the pending flash for one flow once, so it is not shown again on later pages. */
    public static function consume(Session $session, string $flow): array
    {
        $session->start();
        $flash = $_SESSION[self::FLASH_KEY][$flow] ?? null;
        unset($_SESSION[self::FLASH_KEY][$flow]);
        if (!is_array($flash)) {
            return ['type' => '', 'message' => ''];
        }
        return [
            'type' => (string)($flash['type'] ?? ''),
            'message' => (string)($flash['message'] ?? ''),
        ];
    }
}
