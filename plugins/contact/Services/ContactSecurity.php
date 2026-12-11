<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Contact\Services;

/**
 * Session-backed CSRF and flash-message helper for the contact form.
 *
 * The static core does not start PHP sessions. This service starts one only
 * when the contact feature is actually used. Flash messages let a successful
 * POST redirect back to the form without resubmitting it on refresh.
 */

final class ContactSecurity
{
    private const SESSION_KEY = 'pagekitchen_contact_csrf';
    private const FLASH_KEY = 'pagekitchen_contact_flash';

    public function __construct(private bool $secureCookies, private string $cookiePath = '/') {}

    public function token(): string
    {
        $this->startSession();
        if (empty($_SESSION[self::SESSION_KEY]) || !is_string($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }
        return $_SESSION[self::SESSION_KEY];
    }

    public function validToken(mixed $token): bool
    {
        $this->startSession();
        $expected = $_SESSION[self::SESSION_KEY] ?? '';
        return is_string($token)
            && is_string($expected)
            && $expected !== ''
            && hash_equals($expected, $token);
    }

    public function flash(string $type, string $message): void
    {
        $this->startSession();
        $_SESSION[self::FLASH_KEY] = ['type' => $type, 'message' => $message];
    }

    /** Return the pending flash once, so it is not shown again on later pages. */
    public function consumeFlash(): array
    {
        $this->startSession();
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

    private function startSession(): void
    {
        if (session_status() !== PHP_SESSION_NONE) {
            return;
        }
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $this->cookiePath === '' ? '/' : $this->cookiePath,
            'secure' => $this->secureCookies,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}
