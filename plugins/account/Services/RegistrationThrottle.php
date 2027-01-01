<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Account\Services;

/**
 * File-backed attempt throttle for the public self-service flows.
 *
 * Registration and password reset each keep their own store file and
 * budget, but share this machinery. Public account endpoints need a cost
 * even where no antispam plugin listens.
 * Every attempt is recorded inside the same locked read-modify-write cycle
 * that judges it, so parallel requests cannot all pass a separate check
 * before any of them is counted. Two budgets apply: aggregate source address
 * and a global circuit breaker. There is deliberately no per-email budget:
 * the response never reveals whether an address exists, so a per-email key
 * would only let an attacker lock a victim out of re-registering. The store
 * keeps only opaque hashes inside the private data directory, prunes expired
 * entries whenever it is touched, and evicts the oldest active buckets at
 * the entry cap so rotating sources cannot grow it without bound.
 */
final class RegistrationThrottle
{
    private string $file;
    private int $maxIpAttempts;
    private int $maxGlobalAttempts;
    private int $window;
    private int $maxEntries;

    public function __construct(string $appRoot, array $registerConfig, private $clock = null)
    {
        $this->file = AccountPaths::dataFile($appRoot, (string)($registerConfig['throttle_file'] ?? 'data/account/register-attempts.json'));
        $this->maxIpAttempts = max(0, is_numeric($registerConfig['throttle_attempts'] ?? null) ? (int)$registerConfig['throttle_attempts'] : 5);
        $this->maxGlobalAttempts = max(0, is_numeric($registerConfig['throttle_global_attempts'] ?? null) ? (int)$registerConfig['throttle_global_attempts'] : 100);
        $this->window = max(1, is_numeric($registerConfig['throttle_window'] ?? null) ? (int)$registerConfig['throttle_window'] : 3600);
        // A hard floor keeps the bounded-store promise even when the cap is
        // mistyped as zero.
        $this->maxEntries = max(100, is_numeric($registerConfig['throttle_max_entries'] ?? null) ? (int)$registerConfig['throttle_max_entries'] : 1000);
    }

    /**
     * Record one new attempt first, then judge it including itself.
     *
     * The first N attempts in a window are allowed; attempt N+1 is throttled.
     * Even a throttled attempt stays recorded, so a flood keeps its own bucket
     * full instead of expiring into a fresh allowance.
     */
    public function checkAndRecord(string $ip): array
    {
        if ($this->maxIpAttempts === 0 && $this->maxGlobalAttempts === 0) {
            return ['limited' => false, 'retry_after' => 0];
        }
        return $this->mutate(function (array $state) use ($ip): array {
            $now = $this->now();
            $state = $this->pruneState($state);
            $limitedBy = [];
            $retryAfter = 0;

            if ($this->maxIpAttempts > 0) {
                $key = hash('sha256', 'ip:' . $ip);
                $state['ips'][$key] = $this->appendAttempt((array)($state['ips'][$key] ?? []), $now, $this->maxIpAttempts);
                $attempts = $state['ips'][$key];
                if (count($attempts) > $this->maxIpAttempts) {
                    $limitedBy[] = 'ip';
                    $retryAfter = max($retryAfter, $this->retryAfter($attempts));
                }
            }
            if ($this->maxGlobalAttempts > 0) {
                $state['global'] = $this->appendAttempt((array)($state['global'] ?? []), $now, $this->maxGlobalAttempts);
                if (count($state['global']) > $this->maxGlobalAttempts) {
                    $limitedBy[] = 'global';
                    $retryAfter = max($retryAfter, $this->retryAfter($state['global']));
                }
            }

            $state['ips'] = $this->evictOldest((array)($state['ips'] ?? []));
            return [
                'state' => $state,
                'result' => ['limited' => $limitedBy !== [], 'retry_after' => $retryAfter, 'buckets' => $limitedBy],
            ];
        });
    }

    /**
     * Append one attempt and bound the bucket: entries outside the sliding
     * window drop off, and the list never keeps more than the budget plus
     * one, which is all the judgment needs — a flood must not grow storage
     * in proportion to its own volume.
     */
    private function appendAttempt(array $attempts, int $now, int $cap): array
    {
        $attempts[] = $now;
        $window = $this->window;
        $attempts = array_values(array_filter($attempts, static fn(int $ts): bool => $ts > $now - $window));
        return array_slice($attempts, -($cap + 1));
    }

    /** Seconds until the oldest attempt in the bucket ages out of the window. */
    private function retryAfter(array $attempts): int
    {
        $oldest = min($attempts);
        return max(1, $this->window - ($this->now() - $oldest));
    }

    /** Drop expired attempts and empty buckets. */
    private function pruneState(array $state): array
    {
        $now = $this->now();
        $cutoff = $now - $this->window;
        foreach ((array)($state['ips'] ?? []) as $key => $attempts) {
            $attempts = array_values(array_filter((array)$attempts, static fn(int $ts): bool => $ts > $cutoff));
            if ($attempts === []) {
                unset($state['ips'][$key]);
            } else {
                $state['ips'][$key] = $attempts;
            }
        }
        $state['global'] = array_values(array_filter((array)($state['global'] ?? []), static fn(int $ts): bool => $ts > $cutoff));
        return $state;
    }

    /** Evict the oldest active buckets when the store exceeds its entry cap. */
    private function evictOldest(array $buckets): array
    {
        if (count($buckets) <= $this->maxEntries) {
            return $buckets;
        }
        $freshness = [];
        foreach ($buckets as $key => $attempts) {
            $freshness[$key] = max((array)$attempts);
        }
        asort($freshness);
        $excess = count($buckets) - $this->maxEntries;
        foreach (array_keys($freshness) as $key) {
            if ($excess <= 0) {
                break;
            }
            unset($buckets[$key]);
            $excess--;
        }
        return $buckets;
    }

    /** Locked read-modify-write cycle shared by every mutation. */
    private function mutate(callable $operation): array
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new AccountException('Registration throttle storage directory cannot be created');
        }
        $handle = fopen($this->file, 'c+');
        if ($handle === false) {
            throw new AccountException('Registration throttle storage cannot be opened');
        }
        try {
            flock($handle, LOCK_EX);
            $raw = stream_get_contents($handle);
            $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
            $state = is_array($state) ? $state : [];
            $outcome = $operation($state);
            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, json_encode($outcome['state']));
            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
        @chmod($this->file, 0660);
        return $outcome['result'];
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
