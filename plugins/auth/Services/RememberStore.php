<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Auth\Services;

/**
 * File-backed persistent remember-me token store.
 *
 * This is the static-first default storage for remember-me chains: one small
 * JSON document inside the private data directory, serialized through the
 * same locked read-modify-write discipline as the login throttle. Products
 * with a database replace the whole store through the documented
 * `auth.remember.store` filter; the replacement must honor this exact
 * contract because the consumption policy depends on its atomicity:
 *
 *   find(string $selector): ?array
 *       The chain row for one selector, or null. Row shape: selector,
 *       account_id, validator_hash, previous_validator_hash, rotated_at,
 *       fingerprint, created_at, expires_at, last_used_at.
 *
 *   create(array $chain): void
 *       Persist one new chain row. The selector is unique; a duplicate is an
 *       AuthException because reusing a selector would merge two devices.
 *
 *   rotate(string $selector, string $expectedHash, array $updates): bool
 *       Compare-and-swap rotation: apply the updates only when the stored
 *       validator_hash still equals $expectedHash, atomically, and report
 *       whether the write happened. Concurrent consumers race here, and the
 *       loser must observe the winner's rotation instead of overwriting it;
 *       a blind update would revoke legitimate browsers as false thefts.
 *       Only the operational rotation fields are updatable — validator_hash,
 *       previous_validator_hash, rotated_at, expires_at, last_used_at —
 *       because selector, owner, and issuance fingerprint are immutable:
 *       passive revocation depends on the fingerprint never moving.
 *
 *   delete(string $selector): void
 *       Remove one chain — logout, expiry, and theft revocation.
 *
 *   listForAccount(string $accountId): array
 *       Every chain one account holds, oldest first — the security
 *       overview. This method is an additive extension of the original
 *       contract: consumers probe for it and degrade honestly when an
 *       older custom store does not implement it, because a missing
 *       overview must never silently read as "no sessions".
 *
 *   deleteForAccount(string $accountId): void
 *       Remove every chain of one account — administrative revocation.
 *
 *   prune(int $now): void
 *       Drop rows whose expires_at lies in the past. Called on writes, so a
 *       store that is never written may grow until the next write; that is
 *       acceptable because rows self-limit through the expiry check on read.
 *
 * Storage failures raise AuthException. The consumption policy treats them as
 * "temporarily unavailable" and refuses authentication without deleting
 * anything, because a storage hiccup must never become a mass token loss.
 */
final class RememberStore
{
    private string $file;

    public function __construct(string $appRoot, array $config)
    {
        $remember = is_array($config['remember'] ?? null) ? $config['remember'] : [];
        $this->file = AuthPaths::dataFile($appRoot, (string)($remember['store_file'] ?? 'data/auth/remember-tokens.json'));
    }

    public function find(string $selector): ?array
    {
        $state = $this->readState();
        $row = $state['chains'][$selector] ?? null;
        return is_array($row) ? $this->normalizeRow($row) : null;
    }

    public function create(array $chain): void
    {
        $this->mutate(function (array $state) use ($chain): array {
            $state = $this->pruneState($state, time());
            $selector = (string)($chain['selector'] ?? '');
            if ($selector === '' || isset($state['chains'][$selector])) {
                throw new AuthException('Remember-me chain selector collision');
            }
            $state['chains'][$selector] = $this->normalizeRow($chain);
            return [$state, null];
        });
    }

    /** Compare-and-swap rotation; see the class contract for why it must be atomic. */
    public function rotate(string $selector, string $expectedHash, array $updates): bool
    {
        return (bool)$this->mutate(function (array $state) use ($selector, $expectedHash, $updates): array {
            $row = $state['chains'][$selector] ?? null;
            if (!is_array($row) || !hash_equals((string)($row['validator_hash'] ?? ''), $expectedHash)) {
                return [$state, false];
            }
            // Only the operational rotation fields may ever change — never
            // the selector, the owner, or the issuance fingerprint, because
            // passive revocation depends on the fingerprint staying frozen.
            $row = $this->normalizeRow($row);
            foreach (['validator_hash', 'previous_validator_hash', 'rotated_at', 'expires_at', 'last_used_at'] as $field) {
                if (array_key_exists($field, $updates)) {
                    $row[$field] = $field === 'validator_hash' || $field === 'previous_validator_hash'
                        ? (string)$updates[$field]
                        : (int)$updates[$field];
                }
            }
            $state['chains'][$selector] = $row;
            return [$state, true];
        });
    }

    public function delete(string $selector): void
    {
        if (!is_file($this->file)) {
            return;
        }
        $this->mutate(function (array $state) use ($selector): array {
            unset($state['chains'][$selector]);
            return [$state, null];
        });
    }

    /**
     * Every chain one account holds, oldest first. Powers the security
     * overview: rows stay in the internal shape here because this store
     * contract is internal — stripping secrets for presentation is the
     * consumer's job, not storage's.
     */
    public function listForAccount(string $accountId): array
    {
        $state = $this->readState();
        $rows = [];
        foreach ($state['chains'] as $row) {
            if ((string)($row['account_id'] ?? '') === $accountId) {
                $rows[] = $this->normalizeRow($row);
            }
        }
        usort($rows, static fn(array $a, array $b): int => $a['created_at'] <=> $b['created_at']);
        return $rows;
    }

    public function deleteForAccount(string $accountId): void
    {
        if (!is_file($this->file)) {
            return;
        }
        $this->mutate(function (array $state) use ($accountId): array {
            foreach ($state['chains'] as $selector => $row) {
                if ((string)($row['account_id'] ?? '') === $accountId) {
                    unset($state['chains'][$selector]);
                }
            }
            return [$state, null];
        });
    }

    public function prune(int $now): void
    {
        if (!is_file($this->file)) {
            return;
        }
        $this->mutate(function (array $state) use ($now): array {
            return [$this->pruneState($state, $now), null];
        });
    }

    /**
     * Serialize one locked read-modify-write cycle for the small JSON store.
     *
     * The lock serializes writers through a dedicated lock file whose inode
     * never changes, while the data file itself is only ever replaced by an
     * atomic rename: the new state is written to a sibling temporary file
     * first, so a concurrent reader always sees either the old complete
     * document or the new complete one. In-place truncate-and-write would
     * expose both a partial-content window and a zero-length window to
     * lockless readers, and a zero-length read is indistinguishable from a
     * legitimately empty store — the race would silently log users out.
     */
    private function mutate(callable $callback): mixed
    {
        $directory = dirname($this->file);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new AuthException('Remember-me token directory is not writable');
        }
        $lock = fopen($this->file . '.lock', 'c');
        if ($lock === false) {
            throw new AuthException('Remember-me token store cannot be locked');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new AuthException('Remember-me token store cannot be locked');
            }
            $contents = is_file($this->file) ? file_get_contents($this->file) : '';
            $state = $this->decodeState(is_string($contents) ? $contents : '');
            [$state, $result] = $callback($state);
            $temporary = tempnam($directory, 'tokens-');
            if ($temporary === false) {
                throw new AuthException('Remember-me token store is not writable');
            }
            if (file_put_contents($temporary, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false) {
                @unlink($temporary);
                throw new AuthException('Remember-me token store is not writable');
            }
            @chmod($temporary, 0660);
            if (!rename($temporary, $this->file)) {
                @unlink($temporary);
                throw new AuthException('Remember-me token store is not writable');
            }
            flock($lock, LOCK_UN);
        } finally {
            fclose($lock);
        }
        return $result;
    }

    private function readState(): array
    {
        if (!is_file($this->file)) {
            return ['chains' => []];
        }
        $contents = file_get_contents($this->file);
        return $this->decodeState(is_string($contents) ? $contents : '');
    }

    private function decodeState(string $contents): array
    {
        // Atomic rename keeps reads race-free, so undecodable content here
        // means genuine corruption — disk damage or outside interference.
        // Treating it as an empty store would misread every valid chain as
        // unknown and log users out spuriously, so corruption fails loudly
        // instead: the consumption policy reads that as temporary
        // unavailability — no authentication, but no deletion either.
        if ($contents === '') {
            return ['chains' => []];
        }
        $decoded = json_decode($contents, true);
        if (!is_array($decoded) || !is_array($decoded['chains'] ?? null)) {
            throw new AuthException('Remember-me token store is undecodable');
        }
        return ['chains' => $decoded['chains']];
    }

    private function pruneState(array $state, int $now): array
    {
        foreach ($state['chains'] as $selector => $row) {
            if ((int)($row['expires_at'] ?? 0) <= $now) {
                unset($state['chains'][$selector]);
            }
        }
        return $state;
    }

    /** Force one row into the documented shape so storage never invents fields. */
    private function normalizeRow(array $row): array
    {
        return [
            'selector' => (string)($row['selector'] ?? ''),
            'account_id' => (string)($row['account_id'] ?? ''),
            'validator_hash' => (string)($row['validator_hash'] ?? ''),
            'previous_validator_hash' => (string)($row['previous_validator_hash'] ?? ''),
            'rotated_at' => (int)($row['rotated_at'] ?? 0),
            'fingerprint' => (string)($row['fingerprint'] ?? ''),
            'created_at' => (int)($row['created_at'] ?? 0),
            'expires_at' => (int)($row['expires_at'] ?? 0),
            'last_used_at' => (int)($row['last_used_at'] ?? 0),
        ];
    }
}
