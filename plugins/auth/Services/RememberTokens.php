<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Auth\Services;

use PageKitchen\Core\Kernel;
use WeakMap;

/**
 * Persistent remember-me token policy.
 *
 * Remember-me must not rely on long-lived PHP session files: a session id is
 * an unrevocable bearer token for its whole lifetime, and garbage collection
 * was never designed as a credential store. Persistence instead lives in
 * rotating selector/validator chains. The cookie carries both parts; storage
 * keeps only the validator hash, so a leaked token table does not leak usable
 * credentials. Every consumption rotates the validator through an atomic
 * compare-and-swap, which gives cloned-cookie detection: when a presented
 * validator matches neither the current hash nor the freshly rotated previous
 * one, either the real browser or a thief already consumed the rotation, so
 * the chain is revoked for both. The short grace window on the previous
 * validator exists because browsers restore many tabs at once — concurrent
 * consumers of one cookie jar must not read as theft.
 *
 * Chains carry the account revocation fingerprint at issuance time. Password
 * changes, deactivation, and role changes alter that fingerprint, so every
 * chain dies passively at the next presentation without any write-time
 * wiring — the same revocation model sessions already use.
 *
 * The service never authenticates by itself: it validates and rotates chains
 * and reports outcomes, while AuthService decides what a successful
 * consumption means for the session.
 */
final class RememberTokens
{
    private const SELECTOR_BYTES = 12;
    private const VALIDATOR_BYTES = 32;
    private const COOKIE_SUFFIX = '_rm';

    private static ?WeakMap $instances = null;

    private ?object $store = null;
    private bool $enabled;
    private int $lifetime;
    private int $grace;
    private array $emissions = [];

    private function __construct(private Kernel $kernel, private array $config)
    {
        $remember = is_array($config['remember'] ?? null) ? $config['remember'] : [];
        $this->enabled = (bool)($remember['enabled'] ?? true);
        $this->lifetime = max(60, is_numeric($remember['lifetime'] ?? null) ? (int)$remember['lifetime'] : 2592000);
        $this->grace = max(0, is_numeric($remember['rotation_grace'] ?? null) ? (int)$remember['rotation_grace'] : 30);
    }

    /**
     * Resolve storage on first use, never at construction. The swap filter
     * can pull a database connection into existence, and the engagement probe
     * constructs this service for every anonymous page render — resolving
     * eagerly would tax static-first traffic with a connection it never uses.
     *
     * Database-backed products replace storage wholesale. The swapped object
     * is accepted only when it honors the full documented contract; a partial
     * implementation is a broken security control, so the feature falls back
     * to the file store rather than rotating tokens half-way.
     */
    private function store(): object
    {
        if ($this->store !== null) {
            return $this->store;
        }
        $store = new RememberStore($this->kernel->root(), $this->config);
        $provided = pk_apply_filter('auth.remember.store', $store, ['kernel' => $this->kernel]);
        if (is_object($provided)) {
            $complete = true;
            foreach (['find', 'create', 'rotate', 'delete', 'deleteForAccount', 'prune'] as $method) {
                if (!method_exists($provided, $method)) {
                    $complete = false;
                    break;
                }
            }
            if ($complete) {
                $store = $provided;
            }
        }
        return $this->store = $store;
    }

    public static function forKernel(Kernel $kernel): self
    {
        self::$instances ??= new WeakMap();
        if (!isset(self::$instances[$kernel])) {
            $config = $kernel->config()->get('auth', []);
            self::$instances[$kernel] = new self($kernel, is_array($config) ? $config : []);
        }
        return self::$instances[$kernel];
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    /**
     * The installation-scoped cookie name. Deriving it from the shared
     * session name keeps neighboring deployments on one host from reading
     * each other's chains without any configuration.
     */
    public function cookieName(): string
    {
        return $this->kernel->session()->name() . self::COOKIE_SUFFIX;
    }

    /** Whether the current request carries a remember-me cookie at all. */
    public function hasRequestCookie(): bool
    {
        return ($_COOKIE[$this->cookieName()] ?? '') !== '';
    }

    /**
     * Issue a fresh chain for one account and emit its cookie.
     *
     * A presented older chain is deleted first: re-login on one device must
     * not orphan rows the overwritten cookie can never use again. The issued
     * cookie value is the only place the plaintext validator ever exists
     * server-side; storage keeps hashes only.
     */
    public function issue(array $account): void
    {
        if (!$this->enabled) {
            return;
        }
        $this->deletePresented();
        $selector = bin2hex(random_bytes(self::SELECTOR_BYTES));
        $validator = bin2hex(random_bytes(self::VALIDATOR_BYTES));
        $now = time();
        $this->store()->create([
            'selector' => $selector,
            'account_id' => (string)$account['id'],
            'validator_hash' => $this->validatorHash($validator),
            'previous_validator_hash' => '',
            'rotated_at' => $now,
            'fingerprint' => (string)$account['fingerprint'],
            'created_at' => $now,
            'expires_at' => $now + $this->lifetime,
            'last_used_at' => $now,
        ]);
        $this->emit($selector . ':' . $validator, $now + $this->lifetime);
    }

    /**
     * Validate the presented cookie, rotating the chain on success.
     *
     * Returns the chain row when the cookie authenticates, null otherwise.
     * Side effects by outcome: success rotates and re-emits the cookie;
     * a grace-window match authenticates without touching anything because
     * the winning concurrent rotation already delivered the current validator
     * to this browser's cookie jar; expiry, unknown selectors, and theft
     * clear the cookie; theft additionally revokes the chain and fires the
     * security event. Storage failures fail safe: no authentication, but no
     * deletion either — a database hiccup must not become mass token loss.
     */
    public function consume(): ?array
    {
        if (!$this->enabled) {
            return null;
        }
        $parsed = $this->parseCookie($_COOKIE[$this->cookieName()] ?? '');
        if ($parsed === null) {
            if ($this->hasRequestCookie()) {
                $this->expire();
            }
            return null;
        }
        [$selector, $validator] = $parsed;
        $hash = $this->validatorHash($validator);

        // Concurrent consumers race between read and rotation. The compare-
        // and-swap loser re-reads and re-evaluates once or twice; three rounds
        // bound the loop because a hotter race means the chain is burning.
        for ($round = 0; $round < 3; $round++) {
            try {
                $chain = $this->store()->find($selector);
            } catch (\Throwable) {
                return null;
            }
            if ($chain === null) {
                $this->expire();
                return null;
            }
            $now = time();
            if ((int)$chain['expires_at'] <= $now) {
                try {
                    $this->store()->delete($selector);
                } catch (\Throwable) {
                    // The row expires logically either way; deletion is hygiene.
                }
                $this->expire();
                return null;
            }

            if (hash_equals((string)$chain['validator_hash'], $hash)) {
                $newValidator = bin2hex(random_bytes(self::VALIDATOR_BYTES));
                try {
                    $rotated = (bool)$this->store()->rotate($selector, (string)$chain['validator_hash'], [
                        'validator_hash' => $this->validatorHash($newValidator),
                        'previous_validator_hash' => (string)$chain['validator_hash'],
                        'rotated_at' => $now,
                        'expires_at' => $now + $this->lifetime,
                        'last_used_at' => $now,
                    ]);
                } catch (\Throwable) {
                    return null;
                }
                if (!$rotated) {
                    continue;
                }
                $this->emit($selector . ':' . $newValidator, $now + $this->lifetime);
                return $chain;
            }

            // A zero grace window disables the race allowance entirely; the
            // boundary comparison must never let "rotated this very second"
            // match it.
            $graceMatch = $this->grace > 0
                && (string)$chain['previous_validator_hash'] !== ''
                && hash_equals((string)$chain['previous_validator_hash'], $hash)
                && $now - (int)$chain['rotated_at'] <= $this->grace;
            if ($graceMatch) {
                return $chain;
            }

            // Neither current nor freshly rotated: the cookie is cloned. The
            // chain dies for thief and victim alike — the victim re-authenticates
            // once, the thief loses everything they captured.
            try {
                $this->store()->delete($selector);
            } catch (\Throwable) {
                // A theft we cannot revoke is still not an authentication.
            }
            $this->expire();
            pk_do_hook('auth.remember.theft', [
                'kernel' => $this->kernel,
                'selector' => $selector,
                'account_id' => (string)$chain['account_id'],
                'ip' => $this->kernel->clientIp(),
                'time' => time(),
            ]);
            return null;
        }
        return null;
    }

    /**
     * Revoke the chain the current request presents, if any, and expire its
     * cookie. Logout and explicit non-remembered re-login both use it.
     */
    public function revokePresented(): void
    {
        $this->deletePresented();
        if ($this->hasRequestCookie()) {
            $this->expire();
        }
    }

    /** Administrative revocation of every chain one account holds. */
    public function revokeAccount(string $accountId): void
    {
        if (!$this->enabled) {
            return;
        }
        try {
            $this->store()->deleteForAccount($accountId);
        } catch (\Throwable) {
            // Revocation failure is safe by accident: chains still die at
            // presentation because their fingerprint no longer matches.
        }
    }

    /**
     * Cookie emissions this service performed during the request, as a list of
     * name/value/expires rows. Operational introspection and the test harness
     * both need this because PHP's CLI header layer swallows setcookie().
     */
    public function emittedCookies(): array
    {
        return $this->emissions;
    }

    /** Delete the presented chain server-side without touching the cookie. */
    private function deletePresented(): void
    {
        $parsed = $this->parseCookie($_COOKIE[$this->cookieName()] ?? '');
        if ($parsed === null) {
            return;
        }
        try {
            $this->store()->delete($parsed[0]);
        } catch (\Throwable) {
            // Hygiene failure must never block the login flow it serves.
        }
    }

    /** Split and validate the selector:validator cookie shape strictly. */
    private function parseCookie(string $value): ?array
    {
        $parts = explode(':', trim($value));
        if (count($parts) !== 2) {
            return null;
        }
        [$selector, $validator] = $parts;
        if (!preg_match('/^[0-9a-f]{24}$/', $selector) || !preg_match('/^[0-9a-f]{64}$/', $validator)) {
            return null;
        }
        return [$selector, $validator];
    }

    /**
     * Validators are high-entropy random bytes, so a plain fast hash is the
     * correct storage transform — brute force is impossible by construction,
     * and a slower password hash would only tax every consumption.
     */
    private function validatorHash(string $validator): string
    {
        return hash('sha256', $validator);
    }

    private function emit(string $value, int $expires): void
    {
        $name = $this->cookieName();
        $this->kernel->session()->companionCookie($name, $value, $expires);
        $this->emissions[] = ['name' => $name, 'value' => $value, 'expires' => $expires];
    }

    private function expire(): void
    {
        $name = $this->cookieName();
        $this->kernel->session()->companionCookie($name, '', time() - 3600);
        $this->emissions[] = ['name' => $name, 'value' => '', 'expires' => time() - 3600];
    }
}
