<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Email\Services;

/**
 * File-backed retry queue for failed deliveries.
 *
 * A failed send is written as one self-contained JSON envelope — the fully
 * rendered message, not a template reference, so retrying never re-renders
 * and a template edit never alters mail already in flight. Retries use
 * exponential backoff and dead-letter after the attempt cap: the entry
 * moves into `dead/` and stays there, because silent deletion is how
 * operators lose password resets without ever knowing.
 *
 * Concurrency discipline follows the engine's established atomic-write
 * pattern: entries appear by atomic rename so readers never see a partial
 * document, and a worker claims an entry by renaming it aside — a second
 * worker's rename simply fails, so web opportunistic draining and a cron
 * worker can never deliver the same message twice. Static-first means no
 * database and no daemon; the queue is plain files below `data/`.
 */
final class Spool
{
    private string $dir;

    public function __construct(
        string $appRoot,
        array $config,
        private $clock = null,
    ) {
        $this->dir = EmailPaths::dataDir($appRoot, (string)($config['spool_dir'] ?? 'data/email-spool'));
        $this->maxAttempts = max(1, is_numeric($config['retry_attempts'] ?? null) ? (int)$config['retry_attempts'] : 8);
        $this->baseSeconds = max(10, is_numeric($config['retry_base_seconds'] ?? null) ? (int)$config['retry_base_seconds'] : 60);
    }

    private int $maxAttempts;
    private int $baseSeconds;

    /**
     * Enqueue one fully rendered message. The envelope carries everything
     * the transport needs; the template variables are deliberately absent.
     */
    public function enqueue(array $envelope): string
    {
        $this->ensureDir();
        $id = gmdate('Ymd-His-') . bin2hex(random_bytes(6));
        $entry = [
            'id' => $id,
            'to' => (string)($envelope['to'] ?? ''),
            'subject' => (string)($envelope['subject'] ?? ''),
            'headers' => array_values(array_map('strval', (array)($envelope['headers'] ?? []))),
            'body' => (string)($envelope['body'] ?? ''),
            'envelope_sender' => (string)($envelope['envelope_sender'] ?? ''),
            'template' => (string)($envelope['template'] ?? ''),
            'source' => (string)($envelope['source'] ?? ''),
            'attempts' => 0,
            'first_failure' => $this->now(),
            // The first retry waits one backoff interval: an immediate retry
            // almost always hits the same transport failure the initial send
            // just did.
            'next_retry' => $this->now() + $this->backoff(1),
            'last_error' => (string)($envelope['error'] ?? ''),
        ];
        $this->writeEntry($this->dir . '/' . $id . '.json', $entry);
        return $id;
    }

    /**
     * Deliver due entries through the transport callable, bounded per pass.
     * The callable receives one envelope and returns true on delivery.
     * Returns counts for observability: ['sent' => n, 'deferred' => n,
     * 'dead' => n, 'remaining' => n].
     */
    public function drain(callable $transport, int $budget = 25): array
    {
        $this->ensureDir();
        $this->reclaimStaleClaims();
        $result = ['sent' => 0, 'deferred' => 0, 'dead' => 0, 'remaining' => 0];
        foreach (glob($this->dir . '/*.json') ?: [] as $file) {
            if ($result['sent'] + $result['deferred'] + $result['dead'] >= $budget) {
                break;
            }
            $entry = $this->readEntry($file);
            if ($entry === null) {
                // A file that still exists but cannot parse is corrupt and
                // will never become deliverable, so it dead-letters at once:
                // left in the queue it would be re-read by every drain
                // forever while remaining invisible in the stats. Moving it
                // preserves the evidence where the operator actually looks.
                if (is_file($file)) {
                    $deadDir = $this->dir . '/dead';
                    if (!is_dir($deadDir) && !mkdir($deadDir, 0770, true) && !is_dir($deadDir)) {
                        throw new EmailException('Email spool dead-letter directory is not writable');
                    }
                    @rename($file, $deadDir . '/corrupt-' . basename($file));
                    $result['dead']++;
                }
                continue;
            }
            if ((int)$entry['next_retry'] > $this->now()) {
                continue;
            }

            // Claim by rename: only the worker that moves the entry aside
            // may process it, so overlapping drains never double-deliver.
            $claim = $file . '.claim';
            if (!@rename($file, $claim)) {
                continue;
            }
            $entry = $this->readEntry($claim);
            if ($entry === null) {
                @unlink($claim);
                continue;
            }

            if ($transport($entry)) {
                @unlink($claim);
                $result['sent']++;
                continue;
            }

            $entry['attempts'] = (int)$entry['attempts'] + 1;
            if ($entry['attempts'] >= $this->maxAttempts) {
                $deadDir = $this->dir . '/dead';
                if (!is_dir($deadDir) && !mkdir($deadDir, 0770, true) && !is_dir($deadDir)) {
                    throw new EmailException('Email spool dead-letter directory is not writable');
                }
                $entry['dead_since'] = $this->now();
                $this->writeEntry($deadDir . '/' . $entry['id'] . '.json', $entry);
                @unlink($claim);
                $result['dead']++;
                continue;
            }

            $entry['next_retry'] = $this->now() + $this->backoff((int)$entry['attempts']);
            $this->writeEntry($file, $entry);
            @unlink($claim);
            $result['deferred']++;
        }
        $result['remaining'] = count(glob($this->dir . '/*.json') ?: []);
        return $result;
    }

    /**
     * Operational read API: counts and per-entry summaries for a future
     * admin interface. Dead letters are operator-visible state, never noise.
     */
    public function stats(): array
    {
        $pending = [];
        foreach (glob($this->dir . '/*.json') ?: [] as $file) {
            $entry = $this->readEntry($file);
            if ($entry !== null) {
                $pending[] = [
                    'id' => $entry['id'],
                    'to' => $entry['to'],
                    'subject' => $entry['subject'],
                    'template' => $entry['template'],
                    'attempts' => $entry['attempts'],
                    'next_retry' => $entry['next_retry'],
                    'last_error' => $entry['last_error'],
                ];
            }
        }
        $dead = [];
        foreach (glob($this->dir . '/dead/*.json') ?: [] as $file) {
            $entry = $this->readEntry($file);
            if ($entry === null && is_file($file)) {
                $dead[] = ['id' => basename($file), 'corrupt' => true];
                continue;
            }
            if ($entry !== null) {
                $dead[] = [
                    'id' => $entry['id'],
                    'to' => $entry['to'],
                    'subject' => $entry['subject'],
                    'template' => $entry['template'],
                    'attempts' => $entry['attempts'],
                    'dead_since' => $entry['dead_since'] ?? 0,
                    'last_error' => $entry['last_error'],
                ];
            }
        }
        return ['pending' => $pending, 'pending_count' => count($pending), 'dead' => $dead, 'dead_count' => count($dead)];
    }

    /**
     * Return abandoned claims to the queue. A worker that dies between
     * claiming and processing leaves the entry renamed aside, invisible to
     * every later drain — mail in silent limbo, the exact failure the spool
     * exists to prevent. Processing takes seconds, so a claim untouched for
     * ten minutes means the worker is dead and the entry is safe to reclaim.
     * Reclaiming a live worker's claim would at worst duplicate one delivery,
     * the same harm the claim exists to prevent — which is why the threshold
     * is generous rather than clever.
     */
    private function reclaimStaleClaims(): void
    {
        $threshold = $this->now() - 600;
        foreach (glob($this->dir . '/*.json.claim') ?: [] as $claim) {
            $mtime = @filemtime($claim);
            if ($mtime !== false && $mtime < $threshold) {
                @rename($claim, substr($claim, 0, -6));
            }
        }
    }

    /** Exponential backoff in seconds, capped at one hour. */
    private function backoff(int $attempts): int
    {
        return min(3600, $this->baseSeconds * (2 ** max(0, $attempts - 1)));
    }

    private function ensureDir(): void
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0770, true) && !is_dir($this->dir)) {
            throw new EmailException('Email spool directory is not writable');
        }
    }

    /** Atomic write: temp file plus rename, so readers never see a torn entry. */
    private function writeEntry(string $file, array $entry): void
    {
        $temporary = tempnam(dirname($file), 'spool-');
        if ($temporary === false || file_put_contents($temporary, json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false) {
            if ($temporary !== false) {
                @unlink($temporary);
            }
            throw new EmailException('Email spool is not writable');
        }
        @chmod($temporary, 0660);
        if (!rename($temporary, $file)) {
            @unlink($temporary);
            throw new EmailException('Email spool is not writable');
        }
    }

    private function readEntry(string $file): ?array
    {
        // Concurrent drains race here: the glob snapshot names files a
        // sibling worker may already have claimed or consumed. The outcome
        // — skip — is identical either way, but the warning is noise in
        // production logs, so the read itself stays quiet.
        $contents = is_file($file) ? @file_get_contents($file) : '';
        $decoded = is_string($contents) && $contents !== '' ? json_decode($contents, true) : null;
        // An undecodable entry is corrupt, never legitimate: skip it for
        // draining but leave it on disk for the operator. The atomic-write
        // discipline means corruption points at outside interference.
        if (!is_array($decoded) || !is_string($decoded['id'] ?? null) || !is_string($decoded['to'] ?? null)) {
            return null;
        }
        $decoded['attempts'] = (int)($decoded['attempts'] ?? 0);
        $decoded['next_retry'] = (int)($decoded['next_retry'] ?? 0);
        $decoded['headers'] = array_values(array_map('strval', (array)($decoded['headers'] ?? [])));
        $decoded['body'] = (string)($decoded['body'] ?? '');
        $decoded['subject'] = (string)($decoded['subject'] ?? '');
        $decoded['envelope_sender'] = (string)($decoded['envelope_sender'] ?? '');
        $decoded['last_error'] = (string)($decoded['last_error'] ?? '');
        return $decoded;
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
