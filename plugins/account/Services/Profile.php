<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Account\Services;

use PageKitchen\Core\Kernel;
use PDO;
use WeakMap;

/**
 * Authenticated profile and security management.
 *
 * The authenticated half of the self-service lifecycle: display-name
 * editing, password change with fresh proof of the current password,
 * email-change verification, and the remember-chain security overview.
 * Unlike registration and reset there is no non-enumeration boundary here
 * except one, and it shapes the email change: the new address's uniqueness
 * is never judged at request time, because an authenticated form that
 * answers "taken" is an account-existence oracle for any address anyone
 * types — open registration's non-enumeration would be pointless the moment
 * this form leaked it. The answer is uniform, the verification link goes to
 * the new address regardless, and uniqueness is enforced at completion,
 * where the completer has already proven control of the mailbox and the
 * answer reveals nothing they could not infer.
 *
 * Sensitive operations authenticate twice by design: the session says who
 * is asking, and the current password proves it is still them — a hijacked
 * or borrowed session must not be enough to change the credential or the
 * recovery address. The proof runs through the neutral step-up contract so
 * verification is throttled exactly like a login attempt; an unthrottled
 * current-password field would be a password guessing oracle.
 *
 * Revocation is layered. A completed password change alters the
 * authentication fingerprint, so other sessions and every remember chain
 * die passively — while the acting session adopts the new fingerprint
 * through the restamp contract, because logging out the user who just
 * proved their identity is nonsense. Both a password change and a
 * completed reset retire pending email changes actively: a link issued
 * under the old credential must never outlive it.
 */
final class Profile
{
    private static ?WeakMap $instances = null;

    private function __construct(
        private Kernel $kernel,
        private PDO $db,
        private array $config,
    ) {}

    /**
     * The service for one kernel, or null when a hard dependency is missing:
     * the database connection, the users provider, or this plugin's
     * email-change table. Authentication itself is not probed — a deployment
     * without it simply never has an authenticated session, so the routes
     * stay unreachable on their own. Mail delivery is deliberately not part
     * of this probe: only the email-change section needs it, and degrading
     * password management because mail is down would punish the wrong flow.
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
        // Same provider probe as registration: unanswered is pass-through
        // null, a mid-setup provider throws, and both degrade cleanly.
        try {
            $probe = pk_apply_filter('users.account.list', null, ['kernel' => $kernel, 'limit' => 1]);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($probe)) {
            return null;
        }
        // The email-change table is this plugin's own footprint; a
        // mid-migration deployment degrades instead of fataling.
        try {
            $connection->query('SELECT 1 FROM account_email_changes WHERE 1 = 0');
        } catch (\Throwable) {
            return null;
        }
        $config = (array)$kernel->config()->get('account', []);
        $profile = is_array($config['profile'] ?? null) ? $config['profile'] : [];
        return new self($kernel, $connection, array_merge($config, $profile));
    }

    public function tokens(): EmailChangeTokens
    {
        return new EmailChangeTokens($this->db, (int)($this->config['email_token_ttl'] ?? 86400));
    }

    /**
     * Whether mail delivery answers the contract on this kernel. Probed
     * per call rather than cached in resolution because only the
     * email-change section depends on it.
     */
    public function mailAvailable(): bool
    {
        $probe = pk_apply_filter('email.send', [
            'sent' => false, 'status' => 'unavailable', 'message_id' => null, 'error' => null,
        ], ['kernel' => $this->kernel, 'message' => ['to' => '', 'subject' => '', 'template' => '']]);
        return is_array($probe) && ($probe['status'] ?? 'unavailable') !== 'unavailable';
    }

    /** The account's pending email change for the overview display, or null. */
    public function pendingEmailChange(string $accountId): ?array
    {
        return $this->tokens()->pendingForAccount($accountId);
    }

    /**
     * Validate display-name input. The length and control-character rules
     * mirror the provider's own validation so input passing here cannot
     * fail the mutation later. Empty is rejected rather than clearing the
     * name: the provider falls back to the username when no display name is
     * set, so an empty stored value is not a meaningful state to request.
     */
    public function validateDisplayName(string $displayName): array
    {
        $displayName = trim($displayName);
        if ($displayName === '') {
            return ['display_name' => 'Enter a display name.'];
        }
        if (strlen($displayName) > 190 || preg_match('/[\x00-\x1f\x7f]/', $displayName)) {
            return ['display_name' => 'The display name must be at most 190 characters without control characters.'];
        }
        return [];
    }

    /**
     * Update the display name through the provider contract. Returns the
     * updated public account on success, or an error array keyed by field.
     */
    public function updateDisplayName(array $user, string $displayName): array
    {
        $errors = $this->validateDisplayName($displayName);
        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }
        $result = pk_apply_filter('users.account.update_profile', null, [
            'kernel' => $this->kernel,
            'id' => (string)$user['id'],
            'display_name' => trim($displayName),
        ]);
        if (!is_array($result) || ($result['ok'] ?? false) !== true) {
            return ['ok' => false, 'errors' => ['display_name' => 'The display name could not be saved. Please try again.']];
        }
        pk_do_hook('account.profile.updated', [
            'kernel' => $this->kernel,
            'account_id' => (string)$user['id'],
        ]);
        return ['ok' => true, 'errors' => []];
    }

    /** Validate a new password against the shared self-service policy. */
    public function validatePassword(string $password, string $confirm): array
    {
        $errors = [];
        $min = max(1, (int)($this->config['password_min_length'] ?? 12));
        $max = max($min, (int)($this->config['password_max_length'] ?? 1024));
        if (strlen($password) < $min) {
            $errors['password'] = 'Choose a password of at least ' . $min . ' characters.';
        } elseif (strlen($password) > $max) {
            $errors['password'] = 'Choose a shorter password.';
        } elseif ($password !== $confirm) {
            $errors['confirm_password'] = 'The passwords do not match.';
        }
        return $errors;
    }

    /**
     * Replace the account's password hash through the provider contract,
     * retire every pending email change, and restamp the acting session.
     *
     * The retirement is the security point: pending email-change links were
     * issued under the old credential, and the classic account-takeover
     * sequence is exactly "hijack session, request address change, lose the
     * session when the owner recovers" — the attacker must not keep a live
     * completion path past the credential change. Reset completion does the
     * same for the same reason.
     *
     * The restamp keeps the acting session alive while every other session
     * and every remember chain dies passively through the fingerprint: the
     * user who just proved their identity stays signed in, everyone else is
     * out. The current browser's remember chain dies too — passive
     * revocation cannot tell chains apart, and re-establishing persistence
     * is one checkbox at the next sign-in.
     */
    public function changePassword(array $user, string $password): bool
    {
        $result = pk_apply_filter('users.account.set_password', null, [
            'kernel' => $this->kernel,
            'id' => (string)$user['id'],
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        ]);
        if (!is_array($result) || ($result['ok'] ?? false) !== true) {
            return false;
        }
        $this->tokens()->retireAllForAccount((string)$user['id']);
        pk_apply_filter('auth.session.restamp', null, [
            'kernel' => $this->kernel,
            'account_id' => (string)$user['id'],
        ]);
        pk_do_hook('account.password.changed', [
            'kernel' => $this->kernel,
            'account_id' => (string)$user['id'],
        ]);
        return true;
    }

    /**
     * Validate the requested new address. Format and "same as current" are
     * ordinary input validation — the owner knows their own address, so
     * neither reveals anything. Uniqueness is deliberately absent here; see
     * the class documentation for why it belongs at completion.
     */
    public function validateEmailChange(string $newEmail, ?string $currentEmail): array
    {
        $newEmail = strtolower(trim($newEmail));
        if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL) || strlen($newEmail) > 254) {
            return ['new_email' => 'Enter a valid email address.'];
        }
        if ($currentEmail !== null && $newEmail === strtolower($currentEmail)) {
            return ['new_email' => 'This is already the account\'s email address.'];
        }
        return [];
    }

    /**
     * Issue the change token and mail the verification link to the new
     * address. The answer to the user is uniform whether or not the address
     * is usable; the mail itself is the only existence-dependent work, and
     * it goes only to the address being claimed.
     */
    public function requestEmailChange(array $user, string $newEmail, string $ip): void
    {
        $newEmail = strtolower(trim($newEmail));
        $token = $this->tokens()->issue((string)$user['id'], $newEmail);
        $hours = (int)ceil($this->tokens()->ttl() / 3600);
        $siteName = (string)(((array)$this->kernel->config()->get('site', []))['name'] ?? '');
        $base = $this->kernel->absoluteUrlFor('account/email-confirm');
        $separator = str_contains($base, '?') ? '&' : '?';
        $url = $base . $separator . 'token=' . urlencode($token);
        pk_apply_filter('email.send', [
            'sent' => false, 'status' => 'unavailable', 'message_id' => null, 'error' => 'No email provider is enabled',
        ], [
            'kernel' => $this->kernel,
            'message' => [
                'to' => $newEmail,
                'subject' => 'Confirm your new email address on ' . trim(str_replace(["\r", "\n"], ' ', $siteName)),
                'template' => 'email-change',
                'variables' => [
                    'user_name' => (string)($user['display_name'] ?? ''),
                    'site_name' => $siteName,
                    'confirm_url' => $url,
                    'expires_hours' => (string)$hours,
                ],
                'site_name' => $siteName,
                'source' => 'account.email-change',
            ],
        ]);
        pk_do_hook('account.email_change.requested', [
            'kernel' => $this->kernel,
            'account_id' => (string)$user['id'],
        ]);
    }

    /**
     * Complete an email change: consume the token, enforce uniqueness now —
     * the completer has proven mailbox control, so the answer is no longer
     * existence disclosure — apply the new address, retire parallel pending
     * changes, and mail the security notice to the old address. Returns a
     * result array with `ok` and a visitor-safe `error` when not.
     */
    public function completeEmailChange(string $token): array
    {
        $consumed = $this->tokens()->consume($token);
        if ($consumed === null) {
            return ['ok' => false, 'error' => 'invalid'];
        }
        $accountId = $consumed['account_id'];
        $newEmail = strtolower($consumed['new_email']);

        $existing = pk_apply_filter('users.account.find_email', null, [
            'kernel' => $this->kernel,
            'email' => $newEmail,
        ]);
        if (is_array($existing) && (string)($existing['id'] ?? '') !== $accountId) {
            // Retire the row shape honestly: the change can never apply, so
            // nothing may stay pending behind the owner's back.
            $this->tokens()->retireAllForAccount($accountId);
            return ['ok' => false, 'error' => 'unavailable'];
        }

        $account = pk_apply_filter('users.account.find_id', null, [
            'kernel' => $this->kernel,
            'id' => $accountId,
        ]);
        if (!is_array($account)) {
            return ['ok' => false, 'error' => 'invalid'];
        }
        $oldEmail = is_string($account['data']['email'] ?? null) ? (string)$account['data']['email'] : null;

        $result = pk_apply_filter('users.account.update_profile', null, [
            'kernel' => $this->kernel,
            'id' => $accountId,
            'email' => $newEmail,
        ]);
        if (!is_array($result) || ($result['ok'] ?? false) !== true) {
            return ['ok' => false, 'error' => 'unavailable'];
        }
        $this->tokens()->retireAllForAccount($accountId);
        if ($oldEmail !== null && $oldEmail !== '' && strtolower($oldEmail) !== $newEmail) {
            $this->sendChangeNotice($oldEmail, (string)($account['display_name'] ?? ''));
        }
        pk_do_hook('account.email_change.completed', [
            'kernel' => $this->kernel,
            'account_id' => $accountId,
        ]);
        return ['ok' => true, 'error' => null];
    }

    /**
     * The security overview of remember chains for one account, through the
     * neutral auth contract. Shape: ['available' => bool, 'chains' => rows,
     * 'presented' => ?selector]; unavailable when no auth layer answers or
     * the backing store cannot list.
     */
    public function sessionsOverview(string $accountId): array
    {
        $result = pk_apply_filter('auth.remember.chains', null, [
            'kernel' => $this->kernel,
            'account_id' => $accountId,
        ]);
        if (!is_array($result)) {
            return ['available' => false, 'chains' => [], 'presented' => null];
        }
        return [
            'available' => (bool)($result['available'] ?? false),
            'chains' => is_array($result['chains'] ?? null) ? $result['chains'] : [],
            'presented' => is_string($result['presented'] ?? null) ? $result['presented'] : null,
        ];
    }

    /** Revoke one chain by selector; the auth layer enforces ownership. */
    public function revokeSession(string $accountId, string $selector): bool
    {
        $result = pk_apply_filter('auth.remember.revoke', null, [
            'kernel' => $this->kernel,
            'account_id' => $accountId,
            'selector' => $selector,
        ]);
        $revoked = is_array($result) && ($result['revoked'] ?? false) === true;
        if ($revoked) {
            pk_do_hook('account.sessions.revoked', [
                'kernel' => $this->kernel,
                'account_id' => $accountId,
                'scope' => 'single',
            ]);
        }
        return $revoked;
    }

    /**
     * Revoke every chain except the one this browser presents — the "sign
     * out other devices" action. Returns the count, or null when the
     * backing store cannot list and partial revocation would be a lie.
     */
    public function revokeOtherSessions(string $accountId): ?int
    {
        $result = pk_apply_filter('auth.remember.revoke_others', null, [
            'kernel' => $this->kernel,
            'account_id' => $accountId,
        ]);
        if (!is_array($result) || !is_int($result['revoked'] ?? null)) {
            return null;
        }
        pk_do_hook('account.sessions.revoked', [
            'kernel' => $this->kernel,
            'account_id' => $accountId,
            'scope' => 'others',
        ]);
        return $result['revoked'];
    }

    /**
     * Confirm fresh proof of identity through the neutral step-up contract.
     * Returns the contract result array; a missing auth layer reads as
     * unavailable, never as failure — failure implies the password was wrong.
     */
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

    /** The notice to the old address after a completed change. */
    private function sendChangeNotice(string $oldEmail, string $displayName): void
    {
        $siteName = (string)(((array)$this->kernel->config()->get('site', []))['name'] ?? '');
        pk_apply_filter('email.send', [
            'sent' => false, 'status' => 'unavailable', 'message_id' => null, 'error' => 'No email provider is enabled',
        ], [
            'kernel' => $this->kernel,
            'message' => [
                'to' => $oldEmail,
                'subject' => 'Your ' . trim(str_replace(["\r", "\n"], ' ', $siteName)) . ' account email was changed',
                'template' => 'security-notice',
                'variables' => [
                    'user_name' => $displayName,
                    'site_name' => $siteName,
                    'notice_text' => 'The email address of your account was changed. If you did not make this change, reset your password immediately and contact the site operator — the recovery address is the key to your account.',
                    'event_time' => gmdate('Y-m-d H:i:s') . ' UTC',
                    'security_url' => $this->kernel->absoluteUrlFor('account'),
                ],
                'site_name' => $siteName,
                'source' => 'account.email-change',
            ],
        ]);
    }
}
