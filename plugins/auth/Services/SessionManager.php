<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Auth\Services;

use PageKitchen\Core\Session;

/**
 * Authentication state inside the shared feature session.
 *
 * The static core does not start sessions. This service starts the neutral
 * shared session only when authentication is actually used, rotates the id on
 * login and periodically, and keeps all authentication state below one
 * session key so logout does not erase unrelated feature state such as form
 * nonces or flashes.
 */
final class SessionManager
{
    private const AUTH_KEY = 'pagekitchen_auth';
    private const CSRF_KEY = 'pagekitchen_auth_csrf';

    public function __construct(
        private array $config,
        private Session $session,
    ) {}

    /** Start or resume the shared feature session with enough server-side lifetime. */
    public function start(): void
    {
        // Garbage collection must outlive the longest remember-me cookie;
        // otherwise the server can delete a session file the browser still
        // legitimately presents.
        $requiredLifetime = max(
            $this->positiveInt($this->config['lifetime'] ?? null, 7200),
            $this->positiveInt($this->config['remember_me_lifetime'] ?? null, 2592000),
        );
        $this->session->start($requiredLifetime);
    }

    /** Create a fresh authenticated session payload after credential verification. */
    public function createAuthenticated(array $user, string $fingerprint, bool $rememberMe): void
    {
        $this->start();
        if (!headers_sent() && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        // The pre-login CSRF token may have been issued in an attacker-fixed
        // anonymous session. Rotating only the session id would copy that known
        // token into the authenticated session, so privilege change rotates both.
        $this->rotateCsrf();
        $now = time();
        $_SESSION[self::AUTH_KEY] = [
            'user' => $user,
            'fingerprint' => $fingerprint,
            'remember' => $rememberMe,
            'created' => $now,
            'rotated' => $now,
            'last_activity' => $now,
            'last_check' => $now,
        ];
        $this->refreshCookie($rememberMe);
    }

    /** Read the current authentication payload only when its shape is trustworthy. */
    public function authPayload(): ?array
    {
        $this->start();
        $payload = $_SESSION[self::AUTH_KEY] ?? null;
        if (!is_array($payload)
            || !is_array($payload['user'] ?? null)
            || !is_string($payload['fingerprint'] ?? null)
            || !is_numeric($payload['last_activity'] ?? null)
            || !is_numeric($payload['last_check'] ?? null)) {
            return null;
        }
        return $payload;
    }

    public function writeAuthPayload(array $payload): void
    {
        $this->start();
        $_SESSION[self::AUTH_KEY] = $payload;
    }

    /** Clear only authentication state; unrelated feature session data survives logout. */
    public function clearAuthentication(): void
    {
        $this->start();
        unset($_SESSION[self::AUTH_KEY]);
        if (!headers_sent() && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $this->rotateCsrf();
        $this->refreshCookie(false);
    }

    /** Rotate the session id after the configured interval and report whether it did. */
    public function rotateIfDue(array $payload, int $interval): array
    {
        $rotated = is_numeric($payload['rotated'] ?? null) ? (int)$payload['rotated'] : (int)($payload['created'] ?? time());
        if ($interval > 0 && time() - $rotated >= $interval && !headers_sent() && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
            $payload['rotated'] = time();
            // Rotation otherwise reissues the cookie with the boot-time lifetime
            // of zero, silently downgrading a remembered login to a browser-session
            // cookie.
            $this->refreshCookie((bool)($payload['remember'] ?? false));
        } elseif (!is_numeric($payload['rotated'] ?? null)) {
            $payload['rotated'] = $rotated;
        }
        return $payload;
    }

    /** Return the current login CSRF token, creating it on first use. */
    public function csrfToken(): string
    {
        $this->start();
        $token = $_SESSION[self::CSRF_KEY] ?? '';
        if (!is_string($token) || strlen($token) < 32) {
            $token = bin2hex(random_bytes(32));
            $_SESSION[self::CSRF_KEY] = $token;
        }
        return $token;
    }

    public function validateCsrf(mixed $token): bool
    {
        if (!is_string($token) || $token === '') {
            return false;
        }
        return hash_equals($this->csrfToken(), $token);
    }

    /** Replace the login/logout CSRF token at privilege boundaries. */
    public function rotateCsrf(): void
    {
        $this->start();
        $_SESSION[self::CSRF_KEY] = bin2hex(random_bytes(32));
    }

    /** Re-issue the session cookie with the lifetime matching remember-me. */
    private function refreshCookie(bool $rememberMe): void
    {
        $expires = $rememberMe
            ? time() + $this->positiveInt($this->config['remember_me_lifetime'] ?? null, 2592000)
            : 0;
        $this->session->refreshCookie($expires);
    }

    private function positiveInt(mixed $value, int $default): int
    {
        $value = is_numeric($value) ? (int)$value : $default;
        return max(1, $value);
    }
}
