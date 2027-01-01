<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Account\Services;

use PDO;

/**
 * Single-use password reset tokens.
 *
 * Same storage discipline as the verification tokens: random 256-bit values
 * in the link, SHA-256 hashes in the database, atomic compare-and-swap
 * consumption, expiry judged at use time. Two differences shape the reset
 * flow. First, rendering the completion form validates the token without
 * consuming it — mail scanners and preview fetchers follow links, and a
 * token spent by a scanner would lock out the owner it was meant for.
 * Second, a completed reset retires every outstanding token for the
 * account, not just the one presented: after the credential changes, no
 * earlier link may still work.
 */
final class ResetTokens
{
    public function __construct(
        private PDO $db,
        private int $ttl = 3600,
        private $clock = null,
    ) {}

    /**
     * Issue a new token for one account and return the plaintext value for
     * the reset link. Earlier unused tokens for the account are invalidated
     * first: a repeated request must not leave two live links that both work.
     */
    public function issue(string $accountId, string $email): string
    {
        $token = bin2hex(random_bytes(32));
        $now = $this->now();
        $this->db->prepare('DELETE FROM account_password_resets WHERE account_id = ? AND used = 0')
            ->execute([(int)$accountId]);
        $this->db->prepare('DELETE FROM account_password_resets WHERE expires_at < ?')
            ->execute([$now]);
        $this->db->prepare(
            'INSERT INTO account_password_resets (account_id, token_hash, email, created_at, expires_at, used)'
            . ' VALUES (?, ?, ?, ?, ?, 0)'
        )->execute([(int)$accountId, hash('sha256', $token), $email, $now, $now + max(60, $this->ttl)]);
        return $token;
    }

    /**
     * Validate a token without consuming it. The completion form needs this
     * on GET: consuming there would let a mail scanner burn the link before
     * the owner ever sees it.
     */
    public function peek(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $stmt = $this->db->prepare(
            'SELECT account_id, email FROM account_password_resets WHERE token_hash = ? AND used = 0 AND expires_at >= ?'
        );
        $stmt->execute([hash('sha256', $token), $this->now()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return ['account_id' => (string)$row['account_id'], 'email' => (string)$row['email']];
    }

    /**
     * Consume one token atomically. Returns the reset context exactly once
     * across the token's lifetime; every other use — replay, expiry, or a
     * wrong value — returns null.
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
            'UPDATE account_password_resets SET used = 1 WHERE token_hash = ? AND used = 0 AND expires_at >= ?'
        );
        $stmt->execute([$hash, $now]);
        if ($stmt->rowCount() < 1) {
            return null;
        }
        $lookup = $this->db->prepare('SELECT account_id, email FROM account_password_resets WHERE token_hash = ?');
        $lookup->execute([$hash]);
        $row = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return ['account_id' => (string)$row['account_id'], 'email' => (string)$row['email']];
    }

    /**
     * Retire every remaining unused token for one account. Runs after a
     * completed reset: the credential has changed, so no earlier link may
     * still work — including links issued to a parallel request the owner
     * does not know about.
     */
    public function retireAllForAccount(string $accountId): void
    {
        $this->db->prepare('UPDATE account_password_resets SET used = 1 WHERE account_id = ? AND used = 0')
            ->execute([(int)$accountId]);
    }

    /** The token lifetime in seconds, for display in the reset mail. */
    public function ttl(): int
    {
        return max(60, $this->ttl);
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
