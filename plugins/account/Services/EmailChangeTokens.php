<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Account\Services;

use PDO;

/**
 * Single-use email-change tokens.
 *
 * Same storage discipline as the reset tokens: random 256-bit values in the
 * link, SHA-256 hashes in the database, atomic compare-and-swap consumption,
 * expiry judged at use time, and a fresh issue invalidating earlier unused
 * tokens for the account so at most one live link exists. The row carries
 * the new address in plaintext because completion must apply it and the
 * pending change renders to its owner on the security overview.
 *
 * Unlike the verification table, nothing infers account state from these
 * rows, so expired ones prune freely. What must not prune is the retirement
 * cascade: a password change or completed reset retires every pending
 * change for the account, because a link issued before the credential
 * regained control must never outlive it — otherwise a session thief who
 * requested an address change keeps a live account-takeover path after the
 * owner recovers.
 */
final class EmailChangeTokens
{
    public function __construct(
        private PDO $db,
        private int $ttl = 86400,
        private $clock = null,
    ) {}

    /**
     * Issue a new token for one pending address change and return the
     * plaintext value for the verification link. Earlier unused changes for
     * the account are invalidated first: only the newest address may ever
     * complete.
     */
    public function issue(string $accountId, string $newEmail): string
    {
        $token = bin2hex(random_bytes(32));
        $now = $this->now();
        $this->db->prepare('DELETE FROM account_email_changes WHERE account_id = ? AND used = 0')
            ->execute([(int)$accountId]);
        $this->db->prepare('DELETE FROM account_email_changes WHERE expires_at < ?')
            ->execute([$now]);
        $this->db->prepare(
            'INSERT INTO account_email_changes (account_id, token_hash, new_email, created_at, expires_at, used)'
            . ' VALUES (?, ?, ?, ?, ?, 0)'
        )->execute([(int)$accountId, hash('sha256', $token), $newEmail, $now, $now + max(60, $this->ttl)]);
        return $token;
    }

    /**
     * The account's pending unused change, for the overview display.
     * At most one exists because issuing invalidates the earlier ones.
     */
    public function pendingForAccount(string $accountId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT new_email, created_at, expires_at FROM account_email_changes WHERE account_id = ? AND used = 0 AND expires_at >= ? ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([(int)$accountId, $this->now()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return [
            'new_email' => (string)$row['new_email'],
            'created_at' => (int)$row['created_at'],
            'expires_at' => (int)$row['expires_at'],
        ];
    }

    /** Validate a token without consuming it — the scanner-safe form render. */
    public function peek(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $stmt = $this->db->prepare(
            'SELECT account_id, new_email FROM account_email_changes WHERE token_hash = ? AND used = 0 AND expires_at >= ?'
        );
        $stmt->execute([hash('sha256', $token), $this->now()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return ['account_id' => (string)$row['account_id'], 'new_email' => (string)$row['new_email']];
    }

    /**
     * Consume one token atomically. Returns the change context exactly once
     * across the token's lifetime; replay, expiry, and wrong values all
     * return null indistinguishably.
     */
    public function consume(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $hash = hash('sha256', $token);
        $now = $this->now();
        // The compare-and-swap is the single-use guarantee: only the first
        // concurrent consumer flips the row, and it alone reads the context.
        $stmt = $this->db->prepare(
            'UPDATE account_email_changes SET used = 1 WHERE token_hash = ? AND used = 0 AND expires_at >= ?'
        );
        $stmt->execute([$hash, $now]);
        if ($stmt->rowCount() < 1) {
            return null;
        }
        $lookup = $this->db->prepare('SELECT account_id, new_email FROM account_email_changes WHERE token_hash = ?');
        $lookup->execute([$hash]);
        $row = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return ['account_id' => (string)$row['account_id'], 'new_email' => (string)$row['new_email']];
    }

    /**
     * Retire every remaining unused change for one account. Runs when the
     * credential changes — password change or completed reset — because no
     * link issued under the old credential may outlive it, and after one
     * change completes, because parallel requests must not both apply.
     */
    public function retireAllForAccount(string $accountId): void
    {
        $this->db->prepare('UPDATE account_email_changes SET used = 1 WHERE account_id = ? AND used = 0')
            ->execute([(int)$accountId]);
    }

    /** The token lifetime in seconds, for display in the verification mail. */
    public function ttl(): int
    {
        return max(60, $this->ttl);
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
