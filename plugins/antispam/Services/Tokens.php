<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Antispam\Services;

/**
 * Session-backed interaction proof for protected forms.
 *
 * The static core does not start PHP sessions. This service starts one only
 * when a protected form is actually rendered or submitted.
 *
 * Interaction proof: every rendered form carries a fresh single-use nonce
 * with an issue timestamp. Presenting a nonce consumes it, so a captured
 * token cannot be replayed, and the time between issue and submission must
 * sit inside configured bounds. A bot therefore pays a full GET-wait-POST
 * cycle for every single message instead of fetching one token and spamming
 * with it forever. The session keeps a small pool of recent nonces so
 * legitimate multi-tab use and validation-error retries keep working.
 */

final class Tokens
{
    private const NONCES_KEY = 'pagekitchen_antispam_nonces';
    private const FIRST_ISSUE_KEY = 'pagekitchen_antispam_first_issue';

    // The pool covers a handful of concurrently open forms (tabs, retries).
    // Larger pools weaken nothing but grow the session for no real benefit.
    private const POOL_SIZE = 8;

    /**
     * @param int $minFillSeconds Minimum age of a nonce at submission time.
     * @param int $maxTokenAgeSeconds Maximum age of a nonce at submission time.
     * @param callable|null $clock Injectable clock for tests; returns a unix timestamp.
     */
    public function __construct(
        private bool $secureCookies,
        private string $cookiePath = '/',
        private int $minFillSeconds = 4,
        private int $maxTokenAgeSeconds = 7200,
        private $clock = null,
    ) {}

    /** Issue a fresh nonce for one rendered form. */
    public function token(): string
    {
        $this->startSession();
        // The fill-time floor measures the session's first contact with the
        // form, not each individual nonce. Measuring per nonce would punish
        // legitimate retries: every error re-render carries a fresh nonce,
        // and a user correcting one field in two seconds is not a bot. The
        // floor's target is bots that never wait at all; anything patient is
        // the throttle's job either way.
        if (!is_numeric($_SESSION[self::FIRST_ISSUE_KEY] ?? null)) {
            $_SESSION[self::FIRST_ISSUE_KEY] = $this->now();
        }
        $nonce = bin2hex(random_bytes(32));
        $nonces = $this->nonces();
        $nonces[$nonce] = $this->now();
        $_SESSION[self::NONCES_KEY] = $this->prune($nonces);
        return $nonce;
    }

    /**
     * Verify and consume a submitted nonce.
     *
     * A nonce known to the session is removed no matter the verdict: it is
     * dead after its first use, whether the submission passes or not. The
     * reason values are `ok`, `invalid` (missing, unknown, or replayed — a
     * consumed nonce is indistinguishable from a forged one, deliberately),
     * `too_fast`, and `expired`.
     */
    public function consumeToken(mixed $token): array
    {
        $this->startSession();
        if (!is_string($token) || $token === '') {
            return ['ok' => false, 'reason' => 'invalid'];
        }
        $nonces = $this->nonces();
        if (!array_key_exists($token, $nonces)) {
            return ['ok' => false, 'reason' => 'invalid'];
        }
        $issued = (int)$nonces[$token];
        unset($nonces[$token]);
        $_SESSION[self::NONCES_KEY] = $nonces;

        $age = $this->now() - $issued;
        $firstIssue = is_numeric($_SESSION[self::FIRST_ISSUE_KEY] ?? null)
            ? min((int)$_SESSION[self::FIRST_ISSUE_KEY], $issued)
            : $issued;
        if ($this->now() - $firstIssue < $this->minFillSeconds) {
            return ['ok' => false, 'reason' => 'too_fast'];
        }
        if ($age > $this->maxTokenAgeSeconds) {
            return ['ok' => false, 'reason' => 'expired'];
        }
        return ['ok' => true, 'reason' => 'ok'];
    }

    /** Read the nonce pool, ignoring anything a corrupted session may carry. */
    private function nonces(): array
    {
        $raw = $_SESSION[self::NONCES_KEY] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        $nonces = [];
        foreach ($raw as $nonce => $issued) {
            if (is_string($nonce) && is_numeric($issued)) {
                $nonces[$nonce] = (int)$issued;
            }
        }
        return $nonces;
    }

    /** Drop expired entries and cap the pool at the newest POOL_SIZE nonces. */
    private function prune(array $nonces): array
    {
        $cutoff = $this->now() - $this->maxTokenAgeSeconds;
        $nonces = array_filter($nonces, static fn(int $issued): bool => $issued >= $cutoff);
        if (count($nonces) > self::POOL_SIZE) {
            // Keys are insertion-ordered, so the oldest nonces sit first.
            $nonces = array_slice($nonces, -self::POOL_SIZE, null, true);
        }
        return $nonces;
    }

    private function now(): int
    {
        if ($this->clock !== null) {
            return (int)($this->clock)();
        }
        return time();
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
