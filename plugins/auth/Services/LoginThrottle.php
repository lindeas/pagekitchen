<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Auth\Services;

/**
 * File-backed login attempt throttle.
 *
 * Password authentication needs a cost even where no database exists. Every
 * attempt is appended inside the same locked read-modify-write cycle that
 * judges it, so parallel requests cannot all pass a separate check before any
 * of them records a failure. Three budgets apply: username+IP, aggregate IP,
 * and a global circuit breaker. The store keeps only opaque hashes inside the
 * private data directory, prunes expired entries whenever it is touched, and
 * evicts the oldest active buckets when the configured entry cap is reached so
 * attacker-chosen usernames and addresses cannot grow it without bound.
 * Setting an individual attempt limit to zero disables only that budget.
 */
final class LoginThrottle
{
    private string $file;
    private int $maxAttempts;
    private int $maxIpAttempts;
    private int $maxGlobalAttempts;
    private int $window;
    private int $maxEntries;
    private int $captchaThreshold;

    public function __construct(string $appRoot, array $config, private $clock = null)
    {
        $login = is_array($config['login'] ?? null) ? $config['login'] : [];
        $this->file = AuthPaths::dataFile($appRoot, (string)($login['throttle_file'] ?? 'data/auth/login-attempts.json'));
        $this->maxAttempts = max(0, is_numeric($login['throttle_attempts'] ?? null) ? (int)$login['throttle_attempts'] : 5);
        $this->maxIpAttempts = max(0, is_numeric($login['throttle_ip_attempts'] ?? null) ? (int)$login['throttle_ip_attempts'] : 10);
        $this->maxGlobalAttempts = max(0, is_numeric($login['throttle_global_attempts'] ?? null) ? (int)$login['throttle_global_attempts'] : 100);
        $this->window = max(1, is_numeric($login['throttle_window'] ?? null) ? (int)$login['throttle_window'] : 900);
        // A hard floor keeps the bounded-store promise even when the cap is
        // mistyped as zero. One hundred buckets is enough for a small site and
        // still tiny on disk because every key is a fixed-length hash.
        $this->maxEntries = max(100, is_numeric($login['throttle_max_entries'] ?? null) ? (int)$login['throttle_max_entries'] : 1000);
        // The captcha-after-failures policy reads the same per-address failure
        // count, so counting must run even when the operator zeroed the ip
        // budget itself. Zero still means no limiting, exactly as documented;
        // counting is infrastructure, not judgment.
        $this->captchaThreshold = max(0, is_numeric($login['captcha_after_failures'] ?? null) ? (int)$login['captcha_after_failures'] : 0);
    }

    /**
     * Record one new attempt first, then judge it including itself.
     *
     * The first N attempts in a window are allowed; attempt N+1 is throttled.
     * Even a throttled attempt stays recorded, so a flood keeps its own bucket
     * full instead of expiring into a fresh allowance.
     */
    public function checkAndRecord(string $username, string $ip): array
    {
        // The captcha threshold is a counting consumer even when every
        // limiting budget is zero, so it must defeat the fully-disabled
        // shortcut or the requirement could never engage.
        if ($this->maxAttempts === 0 && $this->maxIpAttempts === 0 && $this->maxGlobalAttempts === 0 && $this->captchaThreshold === 0) {
            return ['limited' => false, 'retry_after' => 0, 'buckets' => [], 'counts' => ['pair' => 0, 'ip' => 0, 'global' => 0]];
        }
        return $this->mutate(function (array $state) use ($username, $ip): array {
            $now = $this->now();
            $state = $this->pruneState($state);
            $limitedBy = [];
            $retryAfter = 0;
            $counts = ['pair' => 0, 'ip' => 0, 'global' => 0];

            if ($this->maxAttempts > 0) {
                $key = $this->pairKey($username, $ip);
                $state['pairs'][$key] = $this->appendAttempt((array)($state['pairs'][$key] ?? []), $now, $this->maxAttempts);
                $attempts = $state['pairs'][$key];
                $counts['pair'] = count($attempts);
                if (count($attempts) > $this->maxAttempts) {
                    $limitedBy[] = 'pair';
                    $retryAfter = max($retryAfter, $this->retryAfter($attempts));
                }
            }
            if ($this->maxIpAttempts > 0 || $this->captchaThreshold > 0) {
                $key = $this->ipKey($ip);
                // The kept history must reach past the captcha threshold too:
                // appendAttempt bounds depth by the limit it is given, and a
                // threshold deeper than the budget would otherwise never be
                // countable.
                $state['ips'][$key] = $this->appendAttempt((array)($state['ips'][$key] ?? []), $now, max(1, $this->maxIpAttempts, $this->captchaThreshold));
                $attempts = $state['ips'][$key];
                $counts['ip'] = count($attempts);
                if ($this->maxIpAttempts > 0 && count($attempts) > $this->maxIpAttempts) {
                    $limitedBy[] = 'ip';
                    $retryAfter = max($retryAfter, $this->retryAfter($attempts));
                }
            }
            if ($this->maxGlobalAttempts > 0) {
                $state['global'] = $this->appendAttempt((array)($state['global'] ?? []), $now, $this->maxGlobalAttempts);
                $counts['global'] = count($state['global']);
                if (count($state['global']) > $this->maxGlobalAttempts) {
                    $limitedBy[] = 'global';
                    $retryAfter = max($retryAfter, $this->retryAfter($state['global']));
                }
            }

            $state = $this->capEntries($state);
            return [$state, [
                'limited' => $limitedBy !== [],
                'retry_after' => max(0, $retryAfter),
                'buckets' => $limitedBy,
                'counts' => $counts,
            ]];
        });
    }

    /**
     * Freshly proven authentication clears only the username+IP budget —
     * callers skip this entirely for remember-me resumptions, which prove a
     * derivative token rather than the credential. Aggregate IP and global
     * entries remain because they also measure cost
     * and password spraying across many usernames.
     */
    public function recordSuccess(string $username, string $ip): void
    {
        if (!is_file($this->file)) {
            return;
        }
        $this->mutate(function (array $state) use ($username, $ip): array {
            unset($state['pairs'][$this->pairKey($username, $ip)]);
            return [$state, null];
        });
    }

    /**
     * Current per-address failure count in the active window, for policies
     * that key on it — the login captcha requirement reads this when
     * rendering the form, before any username exists to pair with.
     */
    public function ipFailures(string $ip): int
    {
        if (!is_file($this->file)) {
            return 0;
        }
        $state = $this->pruneState($this->readState());
        return count((array)($state['ips'][$this->ipKey($ip)] ?? []));
    }

    /**
     * Operational read API for a future admin interface.
     * Keys remain opaque hashes because the store deliberately does not keep
     * raw usernames or IP addresses.
     */
    public function attempts(): array
    {
        if (!is_file($this->file)) {
            return ['pairs' => [], 'ips' => [], 'global' => ['attempts' => 0]];
        }
        $state = $this->pruneState($this->readState());
        return [
            'pairs' => $this->entries($state['pairs']),
            'ips' => $this->entries($state['ips']),
            'global' => $this->entry($state['global']),
        ];
    }

    /** Serialize one locked read-modify-write cycle for the small JSON store. */
    /**
     * Mutations serialize through a lock, but the lock lives in a sibling
     * `.lock` file whose inode never changes, and the data file itself is
     * only ever replaced by atomic rename. Lockless readers — the captcha
     * render decision is one — always see either the old complete document
     * or the new complete one. In-place truncate-and-write would expose
     * both a partial-content window and a zero-length window, and a
     * zero-length read is indistinguishable from a legitimately empty
     * store: the captcha widget would vanish exactly while a hammering
     * attacker keeps the store hot.
     */
    private function mutate(callable $callback): mixed
    {
        $directory = dirname($this->file);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new AuthException('Authentication throttle directory is not writable');
        }
        $lock = fopen($this->file . '.lock', 'c');
        if ($lock === false) {
            throw new AuthException('Authentication throttle store cannot be locked');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new AuthException('Authentication throttle store cannot be locked');
            }
            $contents = is_file($this->file) ? file_get_contents($this->file) : '';
            $state = $this->decodeState(is_string($contents) ? $contents : '');
            [$state, $result] = $callback($state);
            $temporary = tempnam($directory, 'throttle-');
            if ($temporary === false) {
                throw new AuthException('Authentication throttle store is not writable');
            }
            if (file_put_contents($temporary, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false) {
                @unlink($temporary);
                throw new AuthException('Authentication throttle store is not writable');
            }
            @chmod($temporary, 0660);
            if (!rename($temporary, $this->file)) {
                @unlink($temporary);
                throw new AuthException('Authentication throttle store is not writable');
            }
            flock($lock, LOCK_UN);
        } finally {
            fclose($lock);
        }
        return $result;
    }

    private function readState(): array
    {
        $contents = file_get_contents($this->file);
        return $this->decodeState(is_string($contents) ? $contents : '');
    }

    private function decodeState(string $contents): array
    {
        $decoded = $contents === '' ? null : json_decode($contents, true);
        return [
            'pairs' => is_array($decoded['pairs'] ?? null) ? $decoded['pairs'] : [],
            'ips' => is_array($decoded['ips'] ?? null) ? $decoded['ips'] : [],
            'global' => is_array($decoded['global'] ?? null) ? $decoded['global'] : [],
        ];
    }

    /** Drop expired timestamps from every bucket. */
    private function pruneState(array $state): array
    {
        $cutoff = $this->now() - $this->window;
        foreach (['pairs', 'ips'] as $bucket) {
            foreach ((array)($state[$bucket] ?? []) as $key => $timestamps) {
                $timestamps = $this->liveTimestamps($timestamps, $cutoff);
                if ($timestamps === []) {
                    unset($state[$bucket][$key]);
                } else {
                    $state[$bucket][$key] = $timestamps;
                }
            }
        }
        $state['global'] = $this->liveTimestamps($state['global'] ?? [], $cutoff);
        return [
            'pairs' => is_array($state['pairs'] ?? null) ? $state['pairs'] : [],
            'ips' => is_array($state['ips'] ?? null) ? $state['ips'] : [],
            'global' => $state['global'],
        ];
    }

    private function liveTimestamps(mixed $timestamps, int $cutoff): array
    {
        if (!is_array($timestamps)) {
            return [];
        }
        return array_values(array_filter(array_map('intval', $timestamps), static fn(int $at): bool => $at >= $cutoff));
    }

    /**
     * Append one attempt while keeping only the newest limit+1 timestamps.
     * That is enough to enforce the budget exactly, while a continuing flood
     * keeps the bucket full without turning the JSON file into an unbounded
     * request log.
     */
    private function appendAttempt(array $timestamps, int $now, int $limit): array
    {
        $timestamps[] = $now;
        $keep = max(1, $limit + 1);
        while (count($timestamps) > $keep) {
            array_shift($timestamps);
        }
        return array_values($timestamps);
    }

    /** Evict the oldest active buckets when attacker-chosen keys reach the cap. */
    private function capEntries(array $state): array
    {
        while (count($state['pairs']) + count($state['ips']) > $this->maxEntries) {
            $oldest = null;
            foreach (['pairs', 'ips'] as $bucket) {
                foreach ($state[$bucket] as $key => $timestamps) {
                    $newest = max(array_map('intval', (array)$timestamps));
                    if ($oldest === null || $newest < $oldest['newest']) {
                        $oldest = ['bucket' => $bucket, 'key' => $key, 'newest' => $newest];
                    }
                }
            }
            if ($oldest === null) {
                break;
            }
            unset($state[$oldest['bucket']][$oldest['key']]);
        }
        return $state;
    }

    private function entries(array $buckets): array
    {
        $entries = [];
        foreach ($buckets as $key => $timestamps) {
            $timestamps = array_map('intval', (array)$timestamps);
            if ($timestamps !== []) {
                $entries[$key] = $this->entry($timestamps);
            }
        }
        return $entries;
    }

    private function entry(array $timestamps): array
    {
        if ($timestamps === []) {
            return ['attempts' => 0];
        }
        return [
            'attempts' => count($timestamps),
            'oldest' => min($timestamps),
            'newest' => max($timestamps),
            'expires' => min($timestamps) + $this->window,
        ];
    }

    private function retryAfter(array $attempts): int
    {
        return max(1, $this->window - ($this->now() - min($attempts)));
    }

    /** Raw usernames and addresses never touch the disk. */
    private function pairKey(string $username, string $ip): string
    {
        $user = function_exists('mb_strtolower') ? mb_strtolower(trim($username)) : strtolower(trim($username));
        return substr(hash('sha256', $user . "\0" . strtolower(trim($ip))), 0, 32);
    }

    private function ipKey(string $ip): string
    {
        return substr(hash('sha256', 'ip' . "\0" . strtolower(trim($ip))), 0, 32);
    }

    private function now(): int
    {
        return $this->clock !== null ? (int)($this->clock)() : time();
    }
}
