<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Account\Services;

use PageKitchen\Core\Kernel;
use PDO;
use WeakMap;

/**
 * Self-service account lifecycle: deactivation, reactivation, deletion.
 *
 * Deactivation is the reversible half. The account goes inactive through the
 * provider contract, which alters the authentication fingerprint, so every
 * session and every remember chain dies at the next validation without any
 * token-table wiring. Reactivation is deliberately not silent: signing in
 * with correct credentials on a deactivated account opens a confirmation
 * step instead of restoring access outright, because casual
 * deactivate-reactivate cycling is exactly the abuse the progressive
 * cooldown then prices. The confirmation state lives server-side in the
 * visitor's session — a client-supplied account id is not proof that the
 * password already matched.
 *
 * The cooldown is progressive: each completed deactivate-reactivate cycle
 * inside the trailing reset window raises the waiting period before the
 * account may deactivate again, so flipping back and forth to dodge
 * visibility costs more each time. Sustained activity — no completed cycle
 * inside the window — resets the progression. The schedule is configuration
 * because communities price this abuse differently.
 *
 * Deletion is the irreversible half. The provider erases the account by
 * anonymizing it in place, product-owned data cleanup is offered through
 * the documented action hook, and this plugin erases its own rows for the
 * account — lifecycle events, pending email changes, reset and verification
 * tokens — because they carry addresses and audit data a deleted account no
 * longer needs. The hook fires after the mutation on purpose: erasure is a
 * right a broken listener must never be able to veto, and listeners receive
 * the captured snapshot so they can match their data without resolving the
 * already-erased account.
 *
 * Both directions authenticate twice like the rest of the profile surface:
 * the session says who is asking, and the current password proves it is
 * still them. A hijacked session must not be able to erase or silence the
 * account it rides on.
 */
final class Lifecycle
{
    /**
     * Roles that bar self-service lifecycle operations. Administration
     * accounts cannot deactivate or erase themselves here: the lifecycle of
     * an account that runs the site is an operator decision, not a
     * self-service one, and an administrator who wants out is demoted first
     * — which the users store itself refuses while they are the last active
     * administrator. The string is the documented administrator-role
     * contract of the users plugin, duplicated here because plugins never
     * reference each other's classes.
     */
    private const PROTECTED_ROLES = ['admin'];

    /** Waiting periods in hours before the next deactivation, indexed by completed cycles. */
    private const DEFAULT_COOLDOWN_HOURS = [0, 24, 168, 720];
    private const DEFAULT_RESET_AFTER_DAYS = 90;
    /** Pending reactivation state older than this no longer completes. */
    private const PENDING_TTL = 600;
    private const PENDING_KEY = 'pagekitchen_account_reactivation';

    private static ?WeakMap $instances = null;

    private function __construct(
        private Kernel $kernel,
        private PDO $db,
        private array $config,
    ) {}

    /**
     * The service for one kernel, or null when a hard dependency is missing:
     * the database connection, the users provider, or this plugin's
     * lifecycle table. The probe mirrors the profile service so a
     * mid-migration deployment degrades instead of fataling.
     */
    public static function forKernel(Kernel $kernel): ?self
    {
        self::$instances ??= new WeakMap();
        if (!isset(self::$instances[$kernel])) {
            self::$instances[$kernel] = ['service' => self::resolve($kernel)];
        }
        return self::$instances[$kernel]['service'];
    }

    private static function resolve(Kernel $kernel): ?self
    {
        if ($kernel->plugins()?->isLoaded('account') !== true) {
            return null;
        }
        $connection = pk_apply_filter('database.connection', null, ['kernel' => $kernel]);
        if (!$connection instanceof PDO) {
            return null;
        }
        try {
            $probe = pk_apply_filter('users.account.list', null, ['kernel' => $kernel, 'limit' => 1]);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($probe)) {
            return null;
        }
        try {
            $connection->query('SELECT 1 FROM account_lifecycle_events WHERE 1 = 0');
        } catch (\Throwable) {
            return null;
        }
        $config = (array)$kernel->config()->get('account', []);
        $lifecycle = is_array($config['lifecycle'] ?? null) ? $config['lifecycle'] : [];
        return new self($kernel, $connection, array_merge($config, $lifecycle));
    }

    /**
     * Whether the account is barred from self-service lifecycle operations
     * by a protected role. The session identity carries the role list
     * already, so the check needs no provider round-trip.
     */
    public function isProtected(array $user): bool
    {
        return array_intersect(array_map('strval', (array)($user['roles'] ?? [])), self::PROTECTED_ROLES) !== [];
    }

    /** Fresh proof through the neutral step-up contract, mirroring the profile surface. */
    public function confirmIdentity(string $password, string $ip): array
    {
        $result = pk_apply_filter('auth.step_up.confirm', null, [
            'kernel' => $this->kernel,
            'method' => 'password',
            'proof' => ['password' => $password],
            'ip' => $ip,
        ]);
        if (!is_array($result)) {
            return ['verified' => false, 'status' => 'unavailable', 'retry_after' => 0];
        }
        return $result;
    }

    /**
     * The deactivation state for one account: whether it may deactivate now,
     * how long it must otherwise wait, and the schedule information the
     * interface needs to explain the progression honestly.
     */
    public function deactivationState(string $accountId): array
    {
        $schedule = $this->cooldownHours();
        $resetDays = $this->resetAfterDays();
        $events = $this->eventsForAccount($accountId);
        $now = time();

        // Completed cycles are deactivated-reactivated pairs; the completion
        // time is the reactivation. Only completions inside the trailing
        // reset window count toward the progression — an account that stayed
        // active starts over, which is exactly what the window is for.
        $windowStart = $now - $resetDays * 86400;
        $cycleCount = 0;
        $inDeactivated = false;
        $lastReactivation = null;
        foreach ($events as $event) {
            if ($event['action'] === 'deactivated') {
                $inDeactivated = true;
            } elseif ($event['action'] === 'reactivated') {
                $lastReactivation = $event['created_at'];
                if ($inDeactivated) {
                    $inDeactivated = false;
                    if ($event['created_at'] >= $windowStart) {
                        $cycleCount++;
                    }
                }
            }
        }
        // The waiting period after the next completed cycle, so the interface
        // can warn honestly before the deactivation that creates it.
        $nextCooldown = $schedule[min($cycleCount + 1, count($schedule) - 1)];
        $state = [
            'can_deactivate' => true,
            'wait_seconds' => 0,
            'cycles' => $cycleCount,
            'next_cooldown_hours' => $nextCooldown,
            'reset_after_days' => $resetDays,
        ];
        // No reactivation on record means the account never cycled, so no
        // waiting period can apply — the cooldown prices re-deactivation,
        // not the first leave.
        if ($lastReactivation === null) {
            return $state;
        }
        $requiredHours = $schedule[min($cycleCount, count($schedule) - 1)];
        $waitSeconds = $lastReactivation + $requiredHours * 3600 - $now;
        if ($requiredHours > 0 && $waitSeconds > 0) {
            $state['can_deactivate'] = false;
            $state['wait_seconds'] = $waitSeconds;
        }
        return $state;
    }

    /**
     * Deactivate the account: provider mutation first, audit event second,
     * session termination last. The mutation flips the fingerprint, so every
     * other session and chain is already dying passively; ending the acting
     * session explicitly is what makes the sign-out immediate instead of
     * visible-until-revalidation.
     */
    public function deactivate(array $user, string $ip): bool
    {
        if ($this->isProtected($user)) {
            return false;
        }
        $state = $this->deactivationState((string)$user['id']);
        if (!$state['can_deactivate']) {
            return false;
        }
        $result = pk_apply_filter('users.account.set_active', null, [
            'kernel' => $this->kernel,
            'id' => (string)$user['id'],
            'active' => false,
        ]);
        if (!is_array($result) || ($result['ok'] ?? false) !== true) {
            return false;
        }
        $this->logEvent((string)$user['id'], 'deactivated', $ip);
        pk_do_hook('account.deactivated', [
            'kernel' => $this->kernel,
            'account_id' => (string)$user['id'],
        ]);
        $this->endSession();
        return true;
    }

    /**
     * Reactivate a deactivated account whose credentials already matched at
     * login. Returns true when the account is active again; the session
     * completion is the controller's concern because it decides the landing.
     */
    public function reactivate(string $accountId, string $ip): bool
    {
        $result = pk_apply_filter('users.account.set_active', null, [
            'kernel' => $this->kernel,
            'id' => $accountId,
            'active' => true,
        ]);
        if (!is_array($result) || ($result['ok'] ?? false) !== true) {
            return false;
        }
        $this->logEvent($accountId, 'reactivated', $ip);
        pk_do_hook('account.reactivated', [
            'kernel' => $this->kernel,
            'account_id' => $accountId,
        ]);
        return true;
    }

    /**
     * Erase the account permanently. The snapshot is captured before the
     * mutation because the provider wipes exactly the fields listeners need
     * to match their own data. Own-table cleanup covers everything keyed by
     * the account id: lifecycle events, pending email changes, reset and
     * verification tokens — the token tables store addresses in plaintext
     * for delivery, and a deleted account's addresses have no business
     * surviving it. The deletion hook fires after the mutation with the
     * snapshot, so a broken listener can never veto a completed erasure.
     */
    public function deleteAccount(array $user, string $ip): bool
    {
        if ($this->isProtected($user)) {
            return false;
        }
        $accountId = (string)$user['id'];
        $snapshot = [
            'id' => $accountId,
            'username' => (string)($user['username'] ?? ''),
            'display_name' => (string)($user['display_name'] ?? ''),
            'email' => is_array($user['data'] ?? null) ? ($user['data']['email'] ?? null) : null,
        ];
        $result = pk_apply_filter('users.account.delete', null, [
            'kernel' => $this->kernel,
            'id' => $accountId,
        ]);
        if (!is_array($result) || ($result['ok'] ?? false) !== true) {
            return false;
        }
        $id = (int)$accountId;
        foreach (['account_lifecycle_events', 'account_email_changes', 'account_password_resets', 'account_email_verifications'] as $table) {
            $this->db->prepare("DELETE FROM {$table} WHERE account_id = ?")->execute([$id]);
        }
        pk_do_hook('account.deletion', [
            'kernel' => $this->kernel,
            'account' => $snapshot,
        ]);
        $this->endSession();
        return true;
    }

    /**
     * Whether the account is currently in a self-deactivated state: the
     * newest lifecycle event is a deactivation. This is the reactivation
     * eligibility test, and it must be the event log rather than the
     * provider's active flag — that one flag conflates self-deactivation
     * with never-verified registrations and operator suspensions, and
     * offering self-service reactivation to either of those would defeat
     * email verification and suspension alike. The limitation is honest:
     * out-of-band activation changes do not log here, so operator tooling
     * that reactivates or suspends outside this flow must treat the event
     * log as part of the state it manages.
     */
    public function isDeactivated(string $accountId): bool
    {
        $stmt = $this->db->prepare('SELECT action FROM account_lifecycle_events WHERE account_id = ? ORDER BY created_at DESC, id DESC LIMIT 1');
        $stmt->execute([(int)$accountId]);
        return $stmt->fetchColumn() === 'deactivated';
    }

    /** Store the pending reactivation behind the server-side session. */
    public function storePendingReactivation(string $accountId, bool $rememberMe): void
    {
        $this->kernel->session()->start();
        $_SESSION[self::PENDING_KEY] = [
            'account_id' => $accountId,
            'remember_me' => $rememberMe,
            'created' => time(),
        ];
    }

    /** Read the pending reactivation without consuming it; expired state reads as absent. */
    public function pendingReactivation(): ?array
    {
        $this->kernel->session()->start();
        $pending = $_SESSION[self::PENDING_KEY] ?? null;
        if (!is_array($pending) || !is_string($pending['account_id'] ?? null)) {
            return null;
        }
        if (time() - (int)($pending['created'] ?? 0) > self::PENDING_TTL) {
            unset($_SESSION[self::PENDING_KEY]);
            return null;
        }
        return [
            'account_id' => $pending['account_id'],
            'remember_me' => (bool)($pending['remember_me'] ?? false),
        ];
    }

    public function clearPendingReactivation(): void
    {
        $this->kernel->session()->start();
        unset($_SESSION[self::PENDING_KEY]);
    }

    /** Humanized waiting time for the cooldown notice. */
    public static function formatWait(int $seconds): string
    {
        if ($seconds < 3600) {
            $minutes = max(1, (int)ceil($seconds / 60));
            return $minutes . ' minute' . ($minutes !== 1 ? 's' : '');
        }
        if ($seconds < 86400) {
            $hours = (int)ceil($seconds / 3600);
            return $hours . ' hour' . ($hours !== 1 ? 's' : '');
        }
        $days = (int)ceil($seconds / 86400);
        return $days . ' day' . ($days !== 1 ? 's' : '');
    }

    /** Humanized delay for the progression warning, in hours. */
    public static function formatHours(int $hours): string
    {
        if ($hours < 24) {
            return $hours . ' hour' . ($hours !== 1 ? 's' : '');
        }
        $days = (int)round($hours / 24);
        return $days . ' day' . ($days !== 1 ? 's' : '');
    }

    private function endSession(): void
    {
        pk_apply_filter('auth.session.end', null, ['kernel' => $this->kernel]);
    }

    private function logEvent(string $accountId, string $action, string $ip): void
    {
        $this->db->prepare('INSERT INTO account_lifecycle_events (account_id, action, ip, created_at) VALUES (?, ?, ?, ?)')
            ->execute([(int)$accountId, $action, substr($ip, 0, 45), time()]);
    }

    /** @return array<int, array{action: string, created_at: int}> */
    private function eventsForAccount(string $accountId): array
    {
        $stmt = $this->db->prepare('SELECT action, created_at FROM account_lifecycle_events WHERE account_id = ? ORDER BY created_at ASC, id ASC');
        $stmt->execute([(int)$accountId]);
        $events = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $action = (string)($row['action'] ?? '');
            if (!in_array($action, ['deactivated', 'reactivated'], true)) {
                continue;
            }
            $events[] = ['action' => $action, 'created_at' => (int)$row['created_at']];
        }
        return $events;
    }

    /** @return array<int, int> */
    private function cooldownHours(): array
    {
        $hours = $this->config['cooldown_hours'] ?? null;
        if (!is_array($hours) || $hours === []) {
            return self::DEFAULT_COOLDOWN_HOURS;
        }
        $hours = array_values(array_filter(array_map('intval', $hours), static fn(int $h): bool => $h >= 0));
        return $hours === [] ? self::DEFAULT_COOLDOWN_HOURS : $hours;
    }

    private function resetAfterDays(): int
    {
        $days = $this->config['reset_after_days'] ?? null;
        return is_numeric($days) && (int)$days > 0 ? (int)$days : self::DEFAULT_RESET_AFTER_DAYS;
    }
}
