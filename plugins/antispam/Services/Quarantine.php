<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Antispam\Services;

/**
 * Quarantine log for discarded contact submissions.
 *
 * Every submission that passes the protocol gates but is then discarded by a
 * content decision — the honeypot or the scoring threshold — is logged here
 * with its full content and the reason codes behind the decision. Silent
 * discarding is not acceptable: a false positive is a real customer lost,
 * and the only way to catch and tune that is an audit trail the site owner
 * can actually review.
 *
 * Storage is one JSONL file (one JSON object per line), appended under an
 * exclusive lock and capped so a spam flood cannot grow it without bound.
 * The read API exists so a future admin interface can review and release
 * quarantined messages without parsing the file itself.
 */

final class Quarantine
{
    // Beyond the cap the oldest half is dropped on write. Review is a
    // recent-history tool, not an archive — old spam has no value.
    public const CAP = 500;

    /**
     * @param callable|null $clock Injectable clock for tests; returns a unix timestamp.
     */
    public function __construct(
        private string $appRoot,
        private array $config,
        private $clock = null,
    ) {}

    /**
     * Log one discarded submission. Failures are silent by design: the
     * quarantine is an audit trail, and losing an audit line must never break
     * the contact flow itself.
     */
    public function add(array $submission, array $reasons, int $score, string $ip): bool
    {
        // The submission is stored as a generic field map: the quarantine is
        // form-agnostic, and whatever the integrating form collected is what
        // a reviewer needs to see.
        $fields = [];
        foreach ($submission as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $fields[$key] = $value;
            }
        }
        $entry = [
            'time' => $this->now(),
            'reasons' => array_values($reasons),
            'score' => $score,
            'ip' => $ip,
            'fields' => $fields,
        ];
        $file = $this->storePath();
        if (Paths::isPublicPath($this->appRoot, $file)) {
            return false;
        }
        $directory = dirname($file);
        // Quarantined messages are private data: the group-writable runtime
        // umask keeps them off other accounts on shared hosting, matching the
        // spool's permission discipline.
        $oldUmask = umask(0007);
        try {
            if (!is_dir($directory) && !@mkdir($directory, 0770, true)) {
                return false;
            }
            $handle = @fopen($file, 'c+');
            if ($handle === false) {
                return false;
            }
            try {
                if (!flock($handle, LOCK_EX)) {
                    return false;
                }
                $lines = $this->readLines($handle);
                // Bot payloads regularly contain invalid UTF-8. Without the
                // substitute flag json_encode returns false and the audit entry
                // would vanish silently — exactly the submissions that matter.
                $lines[] = (string)json_encode($entry, JSON_INVALID_UTF8_SUBSTITUTE);
                if (count($lines) > self::CAP) {
                    $lines = array_slice($lines, -(int)(self::CAP / 2));
                }
                rewind($handle);
                ftruncate($handle, 0);
                fwrite($handle, implode("\n", array_filter($lines, static fn($l): bool => $l !== '')) . "\n");
                fflush($handle);
                flock($handle, LOCK_UN);
                return true;
            } finally {
                fclose($handle);
            }
        } finally {
            umask($oldUmask);
        }
    }

    /** Newest entries first, decoded and bounded, for review interfaces. */
    public function entries(int $limit = 50): array
    {
        $lines = $this->readFile();
        $entries = [];
        foreach (array_reverse($lines) as $line) {
            $entry = json_decode($line, true);
            if (is_array($entry)) {
                $entries[] = $entry;
            }
            if (count($entries) >= $limit) {
                break;
            }
        }
        return $entries;
    }

    public function count(): int
    {
        return count($this->readFile());
    }

    public function storePath(): string
    {
        $path = trim((string)($this->config['quarantine_store'] ?? ''));
        if ($path === '') {
            $path = 'data/antispam-quarantine.log';
        }
        if (!str_starts_with($path, '/')) {
            $path = $this->appRoot . '/' . $path;
        }
        return $path;
    }

    /** @return array<int, string> Non-empty lines in file order. */
    private function readFile(): array
    {
        $file = $this->storePath();
        if (!is_file($file) || !is_readable($file)) {
            return [];
        }
        $raw = (string)file_get_contents($file);
        if ($raw === '') {
            return [];
        }
        return array_values(array_filter(explode("\n", $raw), static fn($l): bool => trim($l) !== ''));
    }

    /** @return array<int, string> */
    private function readLines($handle): array
    {
        rewind($handle);
        $raw = stream_get_contents($handle);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        return array_values(array_filter(explode("\n", $raw), static fn($l): bool => trim($l) !== ''));
    }

    private function now(): int
    {
        if ($this->clock !== null) {
            return (int)($this->clock)();
        }
        return time();
    }
}
