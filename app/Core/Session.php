<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Core;

/**
 * Neutral feature-session contract.
 *
 * The static core never starts a session by itself. When an optional feature
 * needs one, this object gives every feature the same installation-specific
 * cookie name, base-path scope, transport flag, and cookie attributes. One
 * shared session prevents form nonces, flashes, and authentication state from
 * fragmenting across independently configured PHP session cookies.
 */
final class Session
{
    public function __construct(
        private string $name,
        private string $basePath = '/',
        private bool $secure = false,
    ) {}

    /**
     * Start or resume the shared feature session.
     *
     * PHP refuses name, cookie, and ini changes while a session is active. If
     * legacy or downstream code already opened a differently named session,
     * it is briefly closed and resumed under the shared contract with the same
     * session id, preserving unrelated feature state. Authentication rotates
     * that id after credential verification, so adoption never fixes a
     * pre-login id as the authenticated id.
     */
    public function start(int $gcLifetime = 7200): void
    {
        $gcLifetime = max(1, $gcLifetime);
        if (session_status() !== PHP_SESSION_NONE) {
            $needsHardening = session_name() !== $this->name
                || (int)ini_get('session.gc_maxlifetime') < $gcLifetime;
            if ($needsHardening && !headers_sent()) {
                $sessionId = session_id();
                session_write_close();
                $this->prepare($gcLifetime);
                if (is_string($sessionId) && $sessionId !== '') {
                    session_id($sessionId);
                }
                session_start();
            }
            return;
        }
        $this->prepare($gcLifetime);
        session_start();
    }

    /** Re-issue the session cookie after a rotation or privilege change. */
    public function refreshCookie(int $expires = 0): void
    {
        if (headers_sent() || session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        setcookie(session_name(), session_id(), $this->cookieParams($expires));
    }

    /**
     * Emit a companion cookie under the same installation contract.
     *
     * Persistent feature cookies — a remember-me token is the reference use —
     * must live under the exact same base-path scope, transport flag, and
     * attribute policy as the session cookie, or a copy deployed beside
     * another one reads its neighbor's tokens. Emitting them anywhere else
     * would duplicate that security-sensitive derivation and drift from it.
     * Passing an expiry in the past clears the cookie.
     */
    public function companionCookie(string $name, string $value, int $expires): void
    {
        if ($name === '' || headers_sent()) {
            return;
        }
        setcookie($name, $value, $this->cookieParams($expires));
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * Whether the current request carries the shared session cookie. This is
     * the cheap probe features must use before resolving session-dependent
     * state for page furniture: a cookieless visitor can never have session
     * state, so starting a session for them would be pure garbage-file cost.
     */
    public function hasRequestCookie(): bool
    {
        return ($_COOKIE[$this->name] ?? '') !== '';
    }

    private function prepare(int $gcLifetime): void
    {
        ini_set('session.gc_maxlifetime', (string)max(1, $gcLifetime));
        if (headers_sent()) {
            return;
        }
        session_name($this->name);
        $params = $this->cookieParams(0);
        $params['lifetime'] = $params['expires'];
        unset($params['expires']);
        session_set_cookie_params($params);
    }

    private function cookieParams(int $expires): array
    {
        return [
            'expires' => $expires,
            'path' => $this->cookiePath(),
            'secure' => $this->secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }

    /** Narrow the cookie to the deployment base path without producing an invalid empty path. */
    private function cookiePath(): string
    {
        $path = '/' . trim($this->basePath, '/');
        return $path === '/' ? '/' : rtrim($path, '/');
    }
}
