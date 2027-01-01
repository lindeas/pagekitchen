<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Account\Services;

use PDO;

/**
 * Single-use email verification tokens for the registration flow.
 *
 * Tokens are random 256-bit values; the database stores only their SHA-256
 * hash, so a database leak does not hand an attacker usable verification
 * links. Consumption is an atomic compare-and-swap — the row updates only
 * while it is still unused — so two simultaneous clicks of the same link
 * cannot both succeed, and expiry is judged at consumption time rather
 * than by cleanup timing. Rows are permanent records, never pruned: the
 * table is the only durable record of whether an account was ever
 * self-registered and whether its address was ever proven, and the
 * suspension guard depends on both distinctions surviving indefinitely.
 * Garbage collection of accounts that never verify belongs to the account
 * lifecycle, not to the token store.
 *
 * The table is plugin-owned and created by the plugin's migrations; when it
 * is missing the flow degrades to "verification impossible" rather than
 * leaking database errors into the visitor response.
 */
final class VerificationTokens
{
    public function __construct(
        private PDO $db,
        private int $ttl = 86400,
        private $clock = null,
    ) {}

    /**
     * Issue a new token for one account and return the plaintext value for
     * the verification link. Any earlier unused tokens for the account are
     * invalidated first: a re-registration or resend must not leave two live
     * links that both work. Rows are never pruned away entirely — the
     * presence of at least one row is what distinguishes a self-registered
     * account from an operator-provisioned one, and the suspension guard
     * reads exactly that distinction.
     */
    public function issue(string $accountId, string $email): string
    {
        $token = bin2hex(random_bytes(32));
        $now = $this->now();
        $this->db->prepare('DELETE FROM account_email_verifications WHERE account_id = ? AND used = 0')
            ->execute([(int)$accountId]);
        $this->db->prepare(
            'INSERT INTO account_email_verifications (account_id, token_hash, email, created_at, expires_at, used)'
            . ' VALUES (?, ?, ?, ?, ?, 0)'
        )->execute([(int)$accountId, hash('sha256', $token), $email, $now, $now + max(60, $this->ttl)]);
        return $token;
    }

    /**
     * Consume one token atomically. Returns the verification context
     * (account id and email) exactly once across the token's lifetime; every
     * other use — replay, expiry, or a wrong value — returns null.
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
            'UPDATE account_email_verifications SET used = 1 WHERE token_hash = ? AND used = 0 AND expires_at >= ?'
        );
        $stmt->execute([$hash, $now]);
        if ($stmt->rowCount() < 1) {
            return null;
        }
        $lookup = $this->db->prepare('SELECT account_id, email FROM account_email_verifications WHERE token_hash = ?');
        $lookup->execute([$hash]);
        $row = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return ['account_id' => (string)$row['account_id'], 'email' => (string)$row['email']];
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
