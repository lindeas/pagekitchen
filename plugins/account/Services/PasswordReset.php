<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Account\Services;

use PageKitchen\Core\Kernel;
use PDO;
use WeakMap;

/**
 * Password reset orchestration behind the same non-enumeration boundary as
 * registration.
 *
 * Every accepted reset request receives one identical answer, because the
 * request form is otherwise a cleaner account-existence oracle than
 * registration: it asks for nothing but the address. The existence-dependent
 * work is silent inside three branches:
 *
 *   no account yet      — nothing happens at all.
 *
 *   pending verification — the account exists but its address was never
 *                         proven. A password reset cannot help its owner
 *                         sign in, because the account still cannot
 *                         authenticate. The helpful answer is a fresh
 *                         verification link, and routing through it keeps
 *                         activation single-path: "verified" always means
 *                         the same thing no matter which door the owner
 *                         knocked on.
 *
 *   established account  — issue a single-use reset token and mail the
 *                         link. Suspended accounts receive it too: only the
 *                         owner's mailbox can use it, so there is no
 *                         credential-overwrite trap, and resetting never
 *                         reactivates — the active flag is untouched.
 *
 * Timing needs no artificial uniformity here. Unlike registration, no
 * branch performs an expensive operation the others skip: mail delivery is
 * spooled, so every branch is bounded small file and database work, and the
 * per-address throttle caps exactly the repeated sampling an attacker would
 * need to average network jitter away.
 *
 * Completion is the sensitive half. The link is the whole proof of address
 * control, so the token is single-use, short-lived, and validated without
 * consumption on the form render — a mail scanner following the link must
 * not burn it. A completed reset retires every outstanding link for the
 * account, and sessions plus remember-me chains revoke passively: the
 * password change alters the authentication fingerprint, so every session
 * dies at its next revalidation and every chain at its next use. No
 * write-time wiring is needed for revocation, and none exists.
 */
final class PasswordReset
{
    private static ?WeakMap $instances = null;

    private function __construct(
        private Kernel $kernel,
        private PDO $db,
        private array $config,
    ) {}

    /**
     * The service for one kernel, or null under the same dependency failures
     * as registration: the reset flow shares the database, the account
     * provider, and mail delivery, so their probe is shared too.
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
        // Registration's resolution is the dependency probe: it answers null
        // exactly when the database, the provider, or mail delivery is
        // missing. Reset is independent of the registration enabled switch —
        // operator-provisioned accounts need recovery even on sites that
        // never open public registration.
        if (Registration::forKernel($kernel) === null) {
            return null;
        }
        $connection = pk_apply_filter('database.connection', null, ['kernel' => $kernel]);
        if (!$connection instanceof PDO) {
            return null;
        }
        // The reset flow needs its own token table beyond the shared probe:
        // a deployment mid-migration can have the verification table without
        // this one, and each flow degrades independently rather than taking
        // the other down.
        try {
            $connection->query('SELECT 1 FROM account_password_resets WHERE 1 = 0');
        } catch (\Throwable) {
            return null;
        }
        $config = (array)$kernel->config()->get('account', []);
        $reset = is_array($config['reset'] ?? null) ? $config['reset'] : [];
        return new self($kernel, $connection, array_merge($config, $reset));
    }

    public function tokens(): ResetTokens
    {
        return new ResetTokens($this->db, (int)($this->config['token_ttl'] ?? 3600));
    }

    public function throttle(): RegistrationThrottle
    {
        // The throttle service reads generic throttle keys; the reset flow
        // only owes it its own store file so the two flows never share one
        // budget.
        $config = $this->config;
        $config['throttle_file'] = trim((string)($config['throttle_file'] ?? '')) !== ''
            ? $config['throttle_file']
            : 'data/account/reset-attempts.json';
        return new RegistrationThrottle($this->kernel->root(), $config);
    }

    /**
     * Validate the reset request input. A malformed address is ordinary
     * input validation, never existence disclosure; existence is not part
     * of the answer at all.
     */
    public function validateRequest(string $email): array
    {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            return ['email' => 'Enter a valid email address.'];
        }
        return [];
    }

    /** Validate the new password against the shared self-service policy. */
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
     * Perform the silent existence-dependent work for one valid reset
     * request. The return value is observability detail for hooks, never
     * visitor copy.
     */
    public function request(string $email, string $ip): array
    {
        $email = strtolower(trim($email));
        $existing = $this->findByEmail($email);

        if ($existing === null) {
            return ['outcome' => 'unknown', 'account_id' => null];
        }

        $registration = Registration::forKernel($this->kernel);
        if ($registration !== null && $registration->isPendingVerification($existing)) {
            $registration->resendVerification($existing, $email, $ip);
            return ['outcome' => 'verification_resent', 'account_id' => (string)$existing['id']];
        }

        $token = $this->tokens()->issue((string)$existing['id'], $email);
        $this->sendResetMail($email, (string)($existing['display_name'] ?? ''), $token);
        pk_do_hook('account.reset.requested', [
            'kernel' => $this->kernel,
            'account_id' => (string)$existing['id'],
            'email' => $email,
        ]);
        return ['outcome' => 'sent', 'account_id' => (string)$existing['id']];
    }

    /**
     * Complete a reset: consume the token, replace the credential, and
     * retire every outstanding link for the account. Returns the account id
     * on success, null for any invalid, expired, or replayed token. Callers
     * validate the password first: a validation failure must never burn the
     * link, so consumption happens only once the new credential is known to
     * be acceptable.
     */
    public function complete(string $token, string $password): ?string
    {
        $consumed = $this->tokens()->consume($token);
        if ($consumed === null) {
            return null;
        }
        $this->tokens()->retireAllForAccount($consumed['account_id']);
        // Pending email changes die with the credential too: they were
        // issued under the old password's authority, and the classic
        // takeover sequence — hijack a session, request an address change,
        // lose the session when the owner recovers — must not leave the
        // attacker a live completion link past the owner's recovery.
        (new EmailChangeTokens($this->db))->retireAllForAccount($consumed['account_id']);
        $result = pk_apply_filter('users.account.set_password', null, [
            'kernel' => $this->kernel,
            'id' => $consumed['account_id'],
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        ]);
        if (!is_array($result) || ($result['ok'] ?? false) !== true) {
            // The token is already consumed, so the owner must re-request —
            // the self-healing request flow makes that a detour, not a dead
            // end. The failure itself is operator-facing detail.
            return null;
        }
        pk_do_hook('account.reset.success', [
            'kernel' => $this->kernel,
            'account_id' => $consumed['account_id'],
            'email' => $consumed['email'],
        ]);
        return $consumed['account_id'];
    }

    /** The reset link in whichever routing mode the deployment uses. */
    private function resetUrl(string $token): string
    {
        $base = $this->kernel->absoluteUrlFor('password-reset/confirm');
        $separator = str_contains($base, '?') ? '&' : '?';
        return $base . $separator . 'token=' . urlencode($token);
    }

    private function sendResetMail(string $email, string $displayName, string $token): void
    {
        $hours = (int)ceil($this->tokens()->ttl() / 3600);
        $siteName = (string)(((array)$this->kernel->config()->get('site', []))['name'] ?? '');
        pk_apply_filter('email.send', [
            'sent' => false, 'status' => 'unavailable', 'message_id' => null, 'error' => 'No email provider is enabled',
        ], [
            'kernel' => $this->kernel,
            'message' => [
                'to' => $email,
                'subject' => 'Reset your ' . trim(str_replace(["\r", "\n"], ' ', $siteName)) . ' password',
                'template' => 'password-reset',
                'variables' => [
                    'user_name' => $displayName,
                    'site_name' => $siteName,
                    'reset_url' => $this->resetUrl($token),
                    'expires_hours' => (string)$hours,
                ],
                'site_name' => $siteName,
                'source' => 'account.reset',
            ],
        ]);
    }

    /**
     * Look up an account by email through the provider contract. Returns the
     * raw public account array or null when unknown or no provider answers.
     */
    private function findByEmail(string $email): ?array
    {
        $account = pk_apply_filter('users.account.find_email', null, [
            'kernel' => $this->kernel,
            'email' => $email,
        ]);
        return is_array($account) ? $account : null;
    }
}
