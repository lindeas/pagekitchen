<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Antispam\Services;

/**
 * File-based submission throttling for protected forms.
 *
 * Interaction proof forces a bot to fetch the form once per message, but a
 * patient bot can still do exactly that. Throttling caps what any single
 * source can achieve no matter how correctly it plays the protocol: a sliding
 * hourly window per IP address, plus a global circuit-breaker for distributed
 * attacks. Every POST attempt is recorded — including rejected ones — so a
 * bot burns its own budget instead of probing for free.
 *
 * Storage is one JSON file mutated under an exclusive lock: no database, no
 * external service, self-cleaning (timestamps outside the window are dropped
 * on every write). This fits the static-first core and is deliberately
 * simple. The read API (`stats`) exists so a future admin interface can show
 * throttle state without parsing the file itself.
 *
 * Failure philosophy: a broken store (unwritable path, disabled functions)
 * fails OPEN — the form stays available and the other protection layers
 * still stand. Rate limiting is a volume control, not a correctness gate;
 * making a protected form depend on one writable file would be the worse
 * trade. Misconfiguration is visible through `stats` instead.
 */

final class Throttle
{
    private const WINDOW_SECONDS = 3600;

    // Distinct source addresses tracked at once. Without a bound, a botnet
    // rotating through thousands of addresses grows the store — and every
    // locked read-modify-write of it — linearly with attack volume for the
    // whole window. The cap is a resource bound, not a security boundary:
    // sources beyond it still cost against the global circuit-breaker, they
    // simply no longer earn their own key.
    private const MAX_TRACKED_IPS = 4096;

    /**
     * Caps come from the antispam configuration (`rate_limit_per_ip`,
     * `rate_limit_global`) with secure defaults; a zero cap disables that check.
     *
     * @param callable|null $clock Injectable clock for tests; returns a unix timestamp.
     */
    public function __construct(
        private string $appRoot,
        private array $config,
        private $clock = null,
    ) {}

    /**
     * Check whether one more POST attempt is allowed and record it.
     *
     * The attempt is counted whatever the verdict: rejected submissions must
     * cost the attacker budget, or throttling would only limit honest users.
     * Reason values are `ok`, `ip_cap`, and `global_cap`.
     */
    public function checkAndRecord(string $ip): array
    {
        $ip = $ip !== '' ? $ip : 'unknown';
        $now = $this->now();
        return $this->mutate(function (array $state) use ($ip, $now): array {
            $cutoff = $now - self::WINDOW_SECONDS;
            $state = $this->prune($state, $cutoff);

            $ipCount = count($state['ips'][$ip] ?? []);
            $globalCount = count($state['global']);
            $reason = 'ok';
            if ($this->perIpCap() > 0 && $ipCount >= $this->perIpCap()) {
                $reason = 'ip_cap';
            } elseif ($this->globalCap() > 0 && $globalCount >= $this->globalCap()) {
                $reason = 'global_cap';
            }

            $known = isset($state['ips'][$ip]);
            if ($known || count($state['ips']) < self::MAX_TRACKED_IPS) {
                $state['ips'][$ip][] = $now;
            }
            $state['global'][] = $now;
            return ['state' => $state, 'result' => ['ok' => $reason === 'ok', 'reason' => $reason]];
        });
    }

    /**
     * Read-only view of throttle state for diagnostics and future admin UI.
     * Reports the store as broken instead of failing when it cannot be read.
     */
    public function stats(): array
    {
        $stats = [
            'window_seconds' => self::WINDOW_SECONDS,
            'per_ip_cap' => $this->perIpCap(),
            'global_cap' => $this->globalCap(),
            'store' => $this->storePath(),
            'store_usable' => false,
            'global_count' => 0,
            'per_ip' => [],
        ];
        $file = $this->storePath();
        if (!is_file($file) || !is_readable($file)) {
            // A missing store is not broken: nothing has been recorded yet.
            $stats['store_usable'] = !$this->storeRefused();
            return $stats;
        }
        $state = $this->read($file);
        if ($state === null) {
            return $stats;
        }
        $stats['store_usable'] = true;
        $cutoff = $this->now() - self::WINDOW_SECONDS;
        $state = $this->prune($state, $cutoff);
        $stats['global_count'] = count($state['global']);
        foreach ($state['ips'] as $ip => $timestamps) {
            $stats['per_ip'][$ip] = count($timestamps);
        }
        return $stats;
    }

    private function perIpCap(): int
    {
        return max(0, (int)($this->config['rate_limit_per_ip'] ?? 5));
    }

    private function globalCap(): int
    {
        return max(0, (int)($this->config['rate_limit_global'] ?? 30));
    }

    /** Read-modify-write the store under one exclusive lock. */
    private function mutate(callable $fn): mixed
    {
        $file = $this->storePath();
        // Every failure path fails OPEN: the form stays available and the
        // other protection layers still stand. `stats` surfaces the breakage.
        $failOpen = ['ok' => true, 'reason' => 'ok'];
        if ($this->storeRefused()) {
            return $failOpen;
        }
        $directory = dirname($file);
        // The store carries IP addresses, which are personal data: use the
        // same group-writable runtime umask as the other plugin data files.
        $oldUmask = umask(0007);
        try {
            if (!is_dir($directory) && !@mkdir($directory, 0770, true)) {
                return $failOpen;
            }
            $handle = @fopen($file, 'c+');
            if ($handle === false) {
                return $failOpen;
            }
            try {
                if (!flock($handle, LOCK_EX)) {
                    return $failOpen;
                }
                $raw = stream_get_contents($handle);
                $state = $this->decode(is_string($raw) ? $raw : '');
                $outcome = $fn($state);
                $newState = $outcome['state'] ?? $state;
                // The window slides forward constantly, so old entries fall out on
                // every write; an idle form's file never grows.
                rewind($handle);
                ftruncate($handle, 0);
                fwrite($handle, (string)json_encode($newState));
                fflush($handle);
                flock($handle, LOCK_UN);
                return $outcome['result'] ?? null;
            } finally {
                fclose($handle);
            }
        } finally {
            umask($oldUmask);
        }
    }

    private function read(string $file): ?array
    {
        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') {
            return ['ips' => [], 'global' => []];
        }
        return $this->decode($raw);
    }

    /** Corrupted stores degrade to empty state rather than fatal errors. */
    private function decode(string $raw): array
    {
        $state = ['ips' => [], 'global' => []];
        if ($raw === '') {
            return $state;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return $state;
        }
        if (isset($data['ips']) && is_array($data['ips'])) {
            foreach ($data['ips'] as $ip => $timestamps) {
                if (!is_string($ip) || !is_array($timestamps)) {
                    continue;
                }
                $state['ips'][$ip] = array_values(array_filter($timestamps, 'is_numeric'));
            }
        }
        if (isset($data['global']) && is_array($data['global'])) {
            $state['global'] = array_values(array_filter($data['global'], 'is_numeric'));
        }
        return $state;
    }

    /** Drop timestamps outside the window and IPs left with none. */
    private function prune(array $state, int $cutoff): array
    {
        foreach ($state['ips'] as $ip => $timestamps) {
            $timestamps = array_values(array_filter($timestamps, static fn($ts): bool => (int)$ts >= $cutoff));
            if ($timestamps === []) {
                unset($state['ips'][$ip]);
            } else {
                $state['ips'][$ip] = $timestamps;
            }
        }
        $state['global'] = array_values(array_filter($state['global'], static fn($ts): bool => (int)$ts >= $cutoff));
        return $state;
    }

    private function storePath(): string
    {
        $path = trim((string)($this->config['throttle_store'] ?? ''));
        if ($path === '') {
            $path = 'data/antispam-throttle.json';
        }
        if (!str_starts_with($path, '/')) {
            $path = $this->appRoot . '/' . $path;
        }
        return $path;
    }

    /** The store is private operational data and must never be web-accessible. */
    private function storeRefused(): bool
    {
        return Paths::isPublicPath($this->appRoot, $this->storePath());
    }

    private function now(): int
    {
        if ($this->clock !== null) {
            return (int)($this->clock)();
        }
        return time();
    }
}
