<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Users\Services;

use PageKitchen\Core\Kernel;
use PDO;
use WeakMap;

/**
 * Database-backed remember-me token chain storage.
 *
 * Implements the remember-me store contract the authentication plugin
 * documents for its `auth.remember.store` filter: find, create, atomic
 * compare-and-swap rotation, deletion by selector or account, and expiry
 * pruning. The implementation deliberately shares no code with the
 * file-backed default store — plugins stay independent — but the row shape
 * and semantics match exactly, because the consumption policy's theft
 * detection depends on them. Storage failures raise UsersException; the
 * authentication side treats any storage error as temporary unavailability
 * and refuses authentication without deleting anything.
 *
 * Rows carry the account revocation fingerprint from issuance time, so
 * password, activation, and role mutations invalidate every chain passively
 * at its next presentation — the same model sessions already use. No
 * write-time cascade is needed here when accounts mutate.
 */
final class UserRememberStore
{
    private static ?WeakMap $instances = null;

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * The store for one kernel, resolved through the database plugin's lazy
     * connection service. Returns null when this kernel has no database;
     * the filter registration then leaves the file-backed default in place.
     */
    public static function forKernel(Kernel $kernel): ?self
    {
        self::$instances ??= new WeakMap();
        if (!isset(self::$instances[$kernel])) {
            $connection = pk_apply_filter('database.connection', null, ['kernel' => $kernel]);
            self::$instances[$kernel] = ['store' => $connection instanceof PDO ? new self($connection) : null];
        }
        return self::$instances[$kernel]['store'];
    }

    public function find(string $selector): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM user_remember_tokens WHERE selector = ?');
        $stmt->execute([$selector]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->normalizeRow($row) : null;
    }

    public function create(array $chain): void
    {
        $this->prune(time());
        $row = $this->normalizeRow($chain);
        if ($row['selector'] === '') {
            throw new UsersException(UsersException::INVALID_INPUT, 'Remember-me chain selector is empty');
        }
        // A duplicate selector fails loudly through the database constraint:
        // collision in randomness or retry, the create must never merge devices.
        $stmt = $this->db->prepare(
            'INSERT INTO user_remember_tokens
             (selector, account_id, validator_hash, previous_validator_hash, rotated_at, fingerprint, created_at, expires_at, last_used_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $row['selector'],
            (int)$row['account_id'],
            $row['validator_hash'],
            $row['previous_validator_hash'],
            $row['rotated_at'],
            $row['fingerprint'],
            $row['created_at'],
            $row['expires_at'],
            $row['last_used_at'],
        ]);
    }

    /**
     * Compare-and-swap rotation, atomic by construction: the update matches
     * only while the stored hash still equals the expectation, so concurrent
     * consumers cannot overwrite each other's rotation. The loser observes
     * the winner's state instead of destroying it.
     */
    public function rotate(string $selector, string $expectedHash, array $updates): bool
    {
        $assignments = [];
        $values = [];
        foreach (['validator_hash', 'previous_validator_hash', 'rotated_at', 'expires_at', 'last_used_at'] as $column) {
            if (array_key_exists($column, $updates)) {
                $assignments[] = $column . ' = ?';
                $values[] = $updates[$column];
            }
        }
        if ($assignments === []) {
            return false;
        }
        $values[] = $selector;
        $values[] = $expectedHash;
        $stmt = $this->db->prepare(
            'UPDATE user_remember_tokens SET ' . implode(', ', $assignments) . ' WHERE selector = ? AND validator_hash = ?'
        );
        $stmt->execute($values);
        return $stmt->rowCount() > 0;
    }

    public function delete(string $selector): void
    {
        $stmt = $this->db->prepare('DELETE FROM user_remember_tokens WHERE selector = ?');
        $stmt->execute([$selector]);
    }

    /**
     * Every chain one account holds, oldest first — the security-overview
     * half of the store contract. Rows keep the internal shape; stripping
     * secrets for presentation is the consumer's job.
     */
    public function listForAccount(string $accountId): array
    {
        if (!preg_match('/^\d+$/', $accountId)) {
            return [];
        }
        $stmt = $this->db->prepare('SELECT * FROM user_remember_tokens WHERE account_id = ? ORDER BY created_at ASC');
        $stmt->execute([(int)$accountId]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $rows[] = $this->normalizeRow($row);
        }
        return $rows;
    }

    public function deleteForAccount(string $accountId): void
    {
        if (!preg_match('/^\d+$/', $accountId)) {
            return;
        }
        $stmt = $this->db->prepare('DELETE FROM user_remember_tokens WHERE account_id = ?');
        $stmt->execute([(int)$accountId]);
    }

    public function prune(int $now): void
    {
        $stmt = $this->db->prepare('DELETE FROM user_remember_tokens WHERE expires_at <= ?');
        $stmt->execute([$now]);
    }

    /** Force one database row into the documented chain shape. */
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
