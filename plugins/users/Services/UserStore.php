<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Users\Services;

use PageKitchen\Core\Kernel;
use PDO;
use WeakMap;

/**
 * Database-backed mutable account store.
 *
 * Rows are exposed in the neutral account shape the authentication contract
 * consumes: string `id` and `username`, boolean `active`, list `roles`,
 * string `display_name`, array `data`, and internal `password_hash`. The
 * authentication layer computes the revocation fingerprint from these fields,
 * so every mutation here — password, activation, roles — revokes existing
 * sessions at the next revalidation without any token table.
 *
 * Usernames are case-insensitive by contract and stored lowercase; the
 * display name preserves whatever casing the owner chose. Emails are
 * lowercase, unique, and optional because small products may key accounts on
 * usernames alone. Timestamps are UTC `Y-m-d H:i:s` strings, portable across
 * both supported drivers.
 *
 * The store never hashes passwords itself: hashing policy belongs to the
 * caller (provisioning tool, registration plugin), so this class accepts
 * `password_hash` values and treats them as opaque.
 */
final class UserStore
{
    private const USERNAME_RE = '/^[a-z0-9][a-z0-9._-]*$/';
    private const USERNAME_MAX = 64;
    private const ROLE_RE = '/^[a-z0-9][a-z0-9_.:-]*$/i';

    private static ?WeakMap $instances = null;

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * The store for one kernel, resolved through the database plugin's lazy
     * connection service. Memoized per kernel so repeated lookups inside one
     * request share one instance; returns null when this kernel has no
     * database, which callers treat as "the provider is unavailable" rather
     * than as an error because static-first deployments are valid.
     */
    public static function forKernel(Kernel $kernel): ?self
    {
        self::$instances ??= new WeakMap();
        if (!isset(self::$instances[$kernel])) {
            $connection = pk_apply_filter('database.connection', null, ['kernel' => $kernel]);
            // The value is wrapped because WeakMap cannot memoize null: an
            // unwrapped null would re-resolve the connection on every call.
            self::$instances[$kernel] = ['store' => $connection instanceof PDO ? new self($connection) : null];
        }
        return self::$instances[$kernel]['store'];
    }

    /** Look up one account by username, case-insensitively. */
    public function findByUsername(string $username): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM users WHERE username = ?');
        $stmt->execute([self::lower(trim($username))]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->normalizeRow($row) : null;
    }

    /** Look up one account by its stable id, used for session revalidation. */
    public function findById(string $id): ?array
    {
        if (!preg_match('/^\d+$/', $id)) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([(int)$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->normalizeRow($row) : null;
    }

    /**
     * Create one account and return it in normalized shape.
     *
     * Input keys: `username`, `password_hash`, optional `email`,
     * `display_name`, `roles` list, `active` boolean. Validation failures and
     * uniqueness conflicts raise UsersException with a public error code.
     */
    public function create(array $input): array
    {
        $username = $this->validatedUsername($input['username'] ?? null);
        $email = $this->validatedEmail($input['email'] ?? null);
        $passwordHash = trim((string)($input['password_hash'] ?? ''));
        if ($passwordHash === '') {
            throw new UsersException(UsersException::INVALID_INPUT, 'password_hash is required');
        }
        $displayName = $this->validatedDisplayName($input['display_name'] ?? null, (string)($input['username'] ?? ''));
        $roles = $this->validatedRoles($input['roles'] ?? []);
        $active = (bool)($input['active'] ?? true);
        if ($this->findByUsername($username) !== null) {
            throw new UsersException(UsersException::DUPLICATE_USERNAME, 'an account with this username already exists');
        }
        if ($email !== null && $this->findByEmail($email) !== null) {
            throw new UsersException(UsersException::DUPLICATE_EMAIL, 'an account with this email already exists');
        }
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $this->db->prepare(
            'INSERT INTO users (username, email, password_hash, display_name, roles, active, created_at, updated_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        try {
            $stmt->execute([
                $username,
                $email,
                $passwordHash,
                $displayName,
                json_encode($roles),
                $active ? 1 : 0,
                $now,
                $now,
            ]);
        } catch (\PDOException $e) {
            // The friendly pre-checks above cannot close the race between
            // check and insert; the unique indexes are the real guard. Map
            // their violation back onto the public error codes instead of
            // leaking a raw database exception for expected operator input.
            $mapped = self::mapUniqueViolation($e);
            if ($mapped !== null) {
                throw $mapped;
            }
            throw $e;
        }
        return $this->findById((string)$this->db->lastInsertId());
    }

    /** Replace the password hash; existing sessions revoke through the fingerprint. */
    public function setPasswordHash(string $id, string $passwordHash): void
    {
        if (trim($passwordHash) === '') {
            throw new UsersException(UsersException::INVALID_INPUT, 'password_hash must not be empty');
        }
        $this->requireAccount($id);
        $this->db->prepare('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?')
            ->execute([$passwordHash, gmdate('Y-m-d H:i:s'), (int)$id]);
    }

    /** Update presentation fields: display name and email. */
    public function updateProfile(string $id, array $fields): array
    {
        $account = $this->requireAccount($id);
        $displayName = array_key_exists('display_name', $fields)
            ? $this->validatedDisplayName($fields['display_name'], $account['username'])
            : $account['display_name'];
        $email = array_key_exists('email', $fields)
            ? $this->validatedEmail($fields['email'])
            : ($account['data']['email'] ?? null);
        if ($email !== null) {
            $existing = $this->findByEmail($email);
            if ($existing !== null && $existing['id'] !== $account['id']) {
                throw new UsersException(UsersException::DUPLICATE_EMAIL, 'an account with this email already exists');
            }
        }
        try {
            $this->db->prepare('UPDATE users SET display_name = ?, email = ?, updated_at = ? WHERE id = ?')
                ->execute([$displayName, $email, gmdate('Y-m-d H:i:s'), (int)$id]);
        } catch (\PDOException $e) {
            $mapped = self::mapUniqueViolation($e);
            if ($mapped !== null) {
                throw $mapped;
            }
            throw $e;
        }
        return $this->findById($id);
    }

    /** Enable or disable an account; disabling revokes sessions by fingerprint. */
    public function setActive(string $id, bool $active): void
    {
        $this->requireAccount($id);
        $this->db->prepare('UPDATE users SET active = ?, updated_at = ? WHERE id = ?')
            ->execute([$active ? 1 : 0, gmdate('Y-m-d H:i:s'), (int)$id]);
    }

    /** Replace the role list; role changes revoke sessions by fingerprint. */
    public function setRoles(string $id, array $roles): void
    {
        $this->requireAccount($id);
        $roles = $this->validatedRoles($roles);
        $this->db->prepare('UPDATE users SET roles = ?, updated_at = ? WHERE id = ?')
            ->execute([json_encode($roles), gmdate('Y-m-d H:i:s'), (int)$id]);
    }

    public function countUsers(): int
    {
        return (int)$this->db->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    /**
     * Accounts in normalized secret-carrying shape, ordered by id.
     * Callers exposing the list must pass rows through publicAccount first.
     *
     * @return array<int, array>
     */
    public function listUsers(int $limit = 100, int $offset = 0): array
    {
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        $stmt = $this->db->prepare('SELECT * FROM users ORDER BY id ASC LIMIT ? OFFSET ?');
        // LIMIT/OFFSET must bind as integers on both drivers; string binding
        // breaks MySQL native prepares.
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->bindValue(2, $offset, PDO::PARAM_INT);
        $stmt->execute();
        $accounts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $accounts[] = $this->normalizeRow($row);
        }
        return $accounts;
    }

    /** Remove secrets before an account leaves the service boundary. */
    public static function publicAccount(array $account): array
    {
        return [
            'id' => $account['id'],
            'username' => $account['username'],
            'display_name' => $account['display_name'],
            'roles' => array_values($account['roles']),
            'active' => $account['active'],
            'data' => $account['data'],
        ];
    }

    /** Normalize one database row into the neutral account shape. */
    private function normalizeRow(array $row): array
    {
        $roles = json_decode((string)($row['roles'] ?? '[]'), true);
        $roles = is_array($roles) ? array_values(array_filter(array_map('strval', $roles))) : [];
        sort($roles);
        $username = (string)$row['username'];
        return [
            'id' => (string)$row['id'],
            'username' => $username,
            'display_name' => trim((string)($row['display_name'] ?? '')) !== '' ? (string)$row['display_name'] : $username,
            'roles' => $roles,
            'active' => (bool)$row['active'],
            'data' => [
                'email' => $row['email'] !== null && $row['email'] !== '' ? (string)$row['email'] : null,
                'created_at' => (string)($row['created_at'] ?? ''),
                'updated_at' => (string)($row['updated_at'] ?? ''),
            ],
            'password_hash' => (string)$row['password_hash'],
        ];
    }

    /** Translate a unique-index violation into a public duplicate error. */
    private static function mapUniqueViolation(\PDOException $e): ?UsersException
    {
        $message = $e->getMessage();
        // SQLite names the columns, MySQL and MariaDB name the index.
        if (str_contains($message, 'users.username') || str_contains($message, 'users_username_unique')) {
            return new UsersException(UsersException::DUPLICATE_USERNAME, 'an account with this username already exists');
        }
        if (str_contains($message, 'users.email') || str_contains($message, 'users_email_unique')) {
            return new UsersException(UsersException::DUPLICATE_EMAIL, 'an account with this email already exists');
        }
        return null;
    }

    /** Look up one account by its unique email address. */
    public function findByEmail(string $email): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->normalizeRow($row) : null;
    }

    private function requireAccount(string $id): array
    {
        $account = $this->findById($id);
        if ($account === null) {
            throw new UsersException(UsersException::NOT_FOUND, 'account not found');
        }
        return $account;
    }

    private function validatedUsername(mixed $username): string
    {
        $username = self::lower(trim((string)$username));
        if ($username === '' || strlen($username) > self::USERNAME_MAX || !preg_match(self::USERNAME_RE, $username)) {
            throw new UsersException(
                UsersException::INVALID_USERNAME,
                'username must be 1-' . self::USERNAME_MAX . ' characters of lowercase letters, digits, dot, dash, or underscore, starting with a letter or digit'
            );
        }
        return $username;
    }

    private function validatedEmail(mixed $email): ?string
    {
        $email = self::lower(trim((string)($email ?? '')));
        if ($email === '') {
            return null;
        }
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new UsersException(UsersException::INVALID_EMAIL, 'email is not a valid address');
        }
        return $email;
    }

    private function validatedDisplayName(mixed $displayName, string $fallback): string
    {
        $displayName = trim((string)($displayName ?? ''));
        if ($displayName === '') {
            return trim($fallback) !== '' ? trim($fallback) : 'user';
        }
        if (strlen($displayName) > 190 || preg_match('/[\x00-\x1f\x7f]/', $displayName)) {
            throw new UsersException(UsersException::INVALID_INPUT, 'display name is empty or contains control characters');
        }
        return $displayName;
    }

    /** @return array<int, string> */
    private function validatedRoles(mixed $roles): array
    {
        $out = [];
        foreach ((array)$roles as $role) {
            $role = trim((string)$role);
            if ($role === '') {
                continue;
            }
            if (!preg_match(self::ROLE_RE, $role)) {
                throw new UsersException(UsersException::INVALID_INPUT, 'invalid role name: ' . $role);
            }
            $out[$role] = true;
        }
        $out = array_keys($out);
        sort($out);
        return $out;
    }

    private static function lower(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
    }
}
