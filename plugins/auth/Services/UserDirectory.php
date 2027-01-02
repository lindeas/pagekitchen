<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Auth\Services;

/**
 * Configuration-backed account directory.
 *
 * The neutral authentication plugin deliberately does not require a database.
 * Owner-managed accounts can live in the plugin configuration as password
 * hashes, while larger products replace lookup through the documented account
 * filters. This class also normalizes those external accounts into the one
 * shape sessions and authorization checks may rely on.
 */
final class UserDirectory
{
    private ?array $normalizedUsers = null;

    public function __construct(private array $users) {}

    /** Find a configured account by username, using case-insensitive comparison. */
    public function find(string $username): ?array
    {
        foreach ($this->normalizedUsers() as $account) {
            if (self::lower($account['username']) === self::lower($username)) {
                return $account;
            }
        }
        return null;
    }

    /** Find a configured account by its stable opaque id. */
    public function findById(string $id): ?array
    {
        foreach ($this->normalizedUsers() as $account) {
            if ($account['id'] === $id) {
                return $account;
            }
        }
        return null;
    }

    /** Normalize every usable configured entry once per directory instance. */
    private function normalizedUsers(): array
    {
        if ($this->normalizedUsers !== null) {
            return $this->normalizedUsers;
        }
        $accounts = [];
        $seen = [];
        foreach ($this->users as $key => $entry) {
            $account = self::normalizeAccount($entry, is_string($key) ? $key : null);
            if ($account === null || isset($seen[$account['id']])) {
                continue;
            }
            $seen[$account['id']] = true;
            $accounts[] = $account;
        }
        return $this->normalizedUsers = $accounts;
    }

    /**
     * Normalize one account record.
     *
     * Required public shape: string `id` and `username`, boolean `active`,
     * list `roles`, string `display_name`, and array `data`. `password_hash`
     * and `fingerprint` stay internal to authentication and are stripped
     * before the account is exposed as the current user.
     */
    public static function normalizeAccount(mixed $entry, ?string $key = null): ?array
    {
        if (!is_array($entry)) {
            return null;
        }
        $username = trim((string)($entry['username'] ?? $key ?? ''));
        if ($username === '' || strlen($username) > 190 || preg_match('/[\x00-\x1f\x7f]/', $username)) {
            return null;
        }
        $id = trim((string)($entry['id'] ?? $username));
        if ($id === '' || strlen($id) > 190 || preg_match('/[\x00-\x1f\x7f]/', $id)) {
            return null;
        }
        $roles = [];
        foreach ((array)($entry['roles'] ?? []) as $role) {
            $role = trim((string)$role);
            if ($role !== '' && preg_match('/^[a-z0-9][a-z0-9_.:-]*$/i', $role)) {
                $roles[$role] = true;
            }
        }
        $roles = array_keys($roles);
        sort($roles);
        $active = (bool)($entry['active'] ?? true);
        $passwordHash = (string)($entry['password_hash'] ?? '');
        $displayName = trim((string)($entry['display_name'] ?? $username));
        $data = is_array($entry['data'] ?? null) ? $entry['data'] : [];

        // The fingerprint covers every revocation-relevant field. Changing a
        // password, disabling the account, or changing its roles must invalidate
        // existing sessions when the periodic revalidation next runs.
        $inputs = [
            $id,
            $username,
            $passwordHash,
            $active ? '1' : '0',
            implode(',', $roles),
        ];
        // A state hash alone is reversible: mutate and exactly revert, and the
        // fingerprint returns to a value it already had — so sessions and
        // chains that never validated during the mutation window would
        // silently resurrect. Providers that can mutate accounts therefore
        // mix in a monotonic revocation seed which never decreases, making
        // every fingerprint value single-use. Configuration accounts carry
        // none because they cannot mutate at runtime, which is exactly the
        // case that cannot recur.
        if (array_key_exists('revocation', $entry)) {
            $inputs[] = (string)(is_scalar($entry['revocation']) ? $entry['revocation'] : '');
        }
        $fingerprint = substr(hash('sha256', implode("\0", $inputs)), 0, 32);

        return [
            'id' => $id,
            'username' => $username,
            'display_name' => $displayName === '' ? $username : $displayName,
            'roles' => $roles,
            'active' => $active,
            'data' => $data,
            'password_hash' => $passwordHash,
            'fingerprint' => $fingerprint,
        ];
    }

    /** Remove secrets and revocation internals before exposing an account. */
    public static function publicAccount(array $account): array
    {
        return [
            'id' => $account['id'],
            'username' => $account['username'],
            'display_name' => $account['display_name'],
            'roles' => array_values($account['roles']),
            // Activation is not a secret — the users provider's own public
            // shape carries it too — and approval listeners cannot tell a
            // deactivated account from an active one without it.
            'active' => (bool)($account['active'] ?? false),
            'data' => $account['data'],
        ];
    }

    private static function lower(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
    }
}
