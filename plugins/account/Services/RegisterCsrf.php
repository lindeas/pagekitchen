<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Account\Services;

use PageKitchen\Core\Session;

/**
 * Registration form CSRF tokens in the shared feature session.
 *
 * The token lives under the plugin's own session key so the plugin has no
 * dependency on any sibling's machinery. It rotates only with the session
 * itself; replay of one submission is the antispam layer's concern, not
 * this token's.
 */
final class RegisterCsrf
{
    private const CSRF_KEY = 'pagekitchen_account_csrf';

    public static function token(Session $session): string
    {
        $session->start();
        $token = $_SESSION[self::CSRF_KEY] ?? '';
        if (!is_string($token) || strlen($token) < 32) {
            $token = bin2hex(random_bytes(32));
            $_SESSION[self::CSRF_KEY] = $token;
        }
        return $token;
    }

    public static function validate(Session $session, mixed $token): bool
    {
        if (!is_string($token) || $token === '') {
            return false;
        }
        return hash_equals(self::token($session), $token);
    }
}
