<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Contact\Services;

use PageKitchen\Core\Session;

/**
 * Session flash messages for the contact form.
 *
 * A successful POST redirects back to the form, and the flash carries the
 * outcome across that redirect so a browser refresh neither resubmits the
 * message nor loses the confirmation. The static core does not start PHP
 * sessions; this service starts one only when the contact feature is
 * actually used, and tolerates a session another feature already started.
 */

final class ContactFlash
{
    private const FLASH_KEY = 'pagekitchen_contact_flash';

    public static function set(Session $session, string $type, string $message): void
    {
        $session->start();
        $_SESSION[self::FLASH_KEY] = ['type' => $type, 'message' => $message];
    }

    /** Return the pending flash once, so it is not shown again on later pages. */
    public static function consume(Session $session): array
    {
        $session->start();
        $flash = $_SESSION[self::FLASH_KEY] ?? null;
        unset($_SESSION[self::FLASH_KEY]);
        if (!is_array($flash)) {
            return ['type' => '', 'message' => ''];
        }
        return [
            'type' => (string)($flash['type'] ?? ''),
            'message' => (string)($flash['message'] ?? ''),
        ];
    }
}
