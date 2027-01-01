<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Account\Services;

use PageKitchen\Core\Kernel;
use PDO;
use WeakMap;

/**
 * Registration orchestration behind the non-enumeration boundary.
 *
 * Every public answer to a submission is identical whether or not the
 * address already has an account, because any difference — an error, a
 * timing side channel a probe can amplify, a different email — turns the
 * form into an account-existence oracle. The existence-dependent work
 * happens silently inside three branches:
 *
 *   no account yet     — create an inactive account, issue a verification
 *                        token, mail the link. Inactive means the account
 *                        cannot authenticate until the email owner proves
 *                        control of the address by opening the link.
 *
 *   pending account    — an inactive account with no completed verification
 *                        is still waiting for its first proof. Re-submitting
 *                        overwrites the password and resends the link. This
 *                        is safe because control of the address is the whole
 *                        ownership proof at this stage, and it is necessary
 *                        because a lost or expired first mail must never
 *                        brick the address behind a silent uniqueness wall.
 *
 *   established account — active, or inactive after a completed verification
 *                        (an operator suspension). The address owner receives
 *                        a security notice that someone registered with
 *                        their address; nothing about the account changes.
 *                        Overwriting a suspended account's credentials is
 *                        the specific trap this branch exists to prevent.
 *
 * All delivery failure is invisible to the visitor by design. Spooled mail
 * retries by itself; hard failure surfaces through the email plugin's
 * observability hooks, and the self-healing resend branch means a visitor
 * can always try again once delivery is repaired.
 */
final class Registration
{
    private static ?WeakMap $instances = null;

    private function __construct(
        private Kernel $kernel,
        private PDO $db,
        private array $config,
    ) {}

    /**
     * The service for one kernel, or null when registration cannot work:
     * no database connection, or no account provider answering the users
     * contract. Callers treat null as the skip-cleanly condition and render
     * the unavailable notice instead of a broken form.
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
        // The provider probe rides the list contract because it has a
        // distinguishable pass-through shape: unanswered, the initial null
        // comes back; answered, the provider's result array does. A provider
        // whose schema is not migrated yet throws rather than answering —
        // that deployment is mid-setup, not broken, so it degrades to the
        // same clean unavailability instead of a fatal page.
        try {
            $probe = pk_apply_filter('users.account.list', null, ['kernel' => $kernel, 'limit' => 1]);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($probe)) {
            return null;
        }
        // Mail delivery is the second hard dependency: verification is the
        // only way an account activates, so registration without it is a
        // dead end. The probe fires the contract with an invalid spec —
        // validation fails before any transport work, so nothing sends —
        // and reads the status: the pass-through default 'unavailable' means
        // no provider answers the contract at all.
        $mailProbe = pk_apply_filter('email.send', [
            'sent' => false, 'status' => 'unavailable', 'message_id' => null, 'error' => null,
        ], ['kernel' => $kernel, 'message' => ['to' => '', 'subject' => '', 'template' => '']]);
        if (!is_array($mailProbe) || ($mailProbe['status'] ?? 'unavailable') === 'unavailable') {
            return null;
        }
        // The plugin's own token table is the third hard dependency, and the
        // users probe cannot see it: a deployment whose operator migrated the
        // provider but not yet this plugin is mid-setup, not broken, so it
        // degrades to the same clean unavailability instead of a fatal page.
        // The probe is a no-row select because both supported drivers parse
        // it identically and it throws exactly when the table is missing.
        try {
            $connection->query('SELECT 1 FROM account_email_verifications WHERE 1 = 0');
        } catch (\Throwable) {
            return null;
        }
        $config = (array)$kernel->config()->get('account', []);
        // Shared policy keys live at the plugin root so every self-service
        // flow enforces one password policy; the register subarray carries
        // only registration-specific behavior.
        $register = is_array($config['register'] ?? null) ? $config['register'] : [];
        return new self($kernel, $connection, array_merge($config, $register));
    }

    public function tokens(): VerificationTokens
    {
        return new VerificationTokens($this->db, (int)($this->config['token_ttl'] ?? 86400));
    }

    public function throttle(): RegistrationThrottle
    {
        return new RegistrationThrottle($this->kernel->root(), $this->config);
    }

    /**
     * Validate the submission input. Returns a list of visitor-safe error
     * strings; an empty list means the input may proceed. Existence of the
     * address is never part of validation because that answer is private.
     */
    public function validate(string $email, string $password, string $confirm, string $username = '', bool $termsAccepted = false): array
    {
        $errors = [];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            $errors['email'] = 'Enter a valid email address.';
        }
        $min = max(1, (int)($this->config['password_min_length'] ?? 12));
        $max = max($min, (int)($this->config['password_max_length'] ?? 1024));
        if (strlen($password) < $min) {
            $errors['password'] = 'Choose a password of at least ' . $min . ' characters.';
        } elseif (strlen($password) > $max) {
            $errors['password'] = 'Choose a shorter password.';
        } elseif ($password !== $confirm) {
            $errors['confirm_password'] = 'The passwords do not match.';
        }
        if ($this->usernameMode() === 'choose') {
            // The pattern and the 64-character cap mirror the provider's own
            // validation, so input passing here cannot fail creation later.
            // A taken username is ordinary input validation, not the private
            // existence answer — usernames are the public-facing identifier,
            // unlike the email address.
            $candidate = strtolower(trim($username));
            $usernameMin = max(1, (int)($this->config['username_min_length'] ?? 3));
            if (strlen($candidate) < $usernameMin || strlen($candidate) > 64 || !preg_match('/^[a-z0-9][a-z0-9._-]*$/', $candidate)) {
                $errors['username'] = 'Choose a username of ' . $usernameMin . ' to 64 characters: lowercase letters, digits, dot, dash, or underscore, starting with a letter or digit.';
            } elseif ($this->usernameTaken($candidate)) {
                $errors['username'] = 'This username is already taken.';
            }
        }
        if ($this->termsUrl() !== '' && !$termsAccepted) {
            $errors['terms'] = 'Accepting the terms is required to register.';
        }
        return $errors;
    }

    /** Whether visitors pick their own username or one is derived from the address. */
    public function usernameMode(): string
    {
        return ($this->config['username_mode'] ?? 'auto') === 'choose' ? 'choose' : 'auto';
    }

    /** The terms page the acceptance checkbox links to, or empty when no acceptance is required. */
    public function termsUrl(): string
    {
        return trim((string)($this->config['terms_url'] ?? ''));
    }

    /**
     * Perform the silent existence-dependent work for one valid submission.
     * The return value is observability detail for hooks, never visitor copy.
     */
    public function submit(string $email, string $password, string $ip, string $username = ''): array
    {
        $email = strtolower(trim($email));
        // Hashing happens unconditionally before the branch: every branch
        // then carries the same cost, so response timing cannot reveal
        // whether the address has an account. Same discipline as the dummy
        // verification hash in the login flow.
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $existing = $this->findByEmail($email);

        if ($existing === null) {
            return $this->createPending($email, $hash, $ip, $username);
        }

        if ($this->isPendingVerification($existing)) {
            // The resend branch: the address owner is still proving control,
            // so the freshest password and a fresh link simply replace the
            // stalled first attempt.
            pk_apply_filter('users.account.set_password', null, [
                'kernel' => $this->kernel,
                'id' => $existing['id'],
                'password_hash' => $hash,
            ]);
            $this->sendVerification($existing['id'], $email, $existing['display_name'], $ip);
            return ['outcome' => 'resent', 'account_id' => $existing['id']];
        }

        // The security notice is the default because it doubles as the
        // signpost a forgetful owner needs, but an operator may silence it —
        // the account itself is never touched either way.
        if ((bool)($this->config['security_notice'] ?? true) === true) {
            $this->sendNotice($email, $existing['display_name'], $ip);
        }
        return ['outcome' => 'noticed', 'account_id' => $existing['id']];
    }

    /**
     * Consume a verification token and activate its account. Returns the
     * public-safe account array on success, null for any invalid, expired,
     * or replayed token — the visitor copy is identical for all three.
     */
    public function verify(string $token): ?array
    {
        $consumed = $this->tokens()->consume($token);
        if ($consumed === null) {
            return null;
        }
        pk_apply_filter('users.account.set_active', null, [
            'kernel' => $this->kernel,
            'id' => $consumed['account_id'],
            'active' => true,
        ]);
        $account = pk_apply_filter('users.account.find_id', null, [
            'kernel' => $this->kernel,
            'id' => $consumed['account_id'],
        ]);
        pk_do_hook('account.register.verified', [
            'kernel' => $this->kernel,
            'account_id' => $consumed['account_id'],
            'email' => $consumed['email'],
        ]);
        return is_array($account) ? $account : [];
    }

    /**
     * An account is pending verification while inactive with no completed
     * verification on record. Public because the definition is shared: the
     * password reset flow answers requests for pending accounts with a
     * fresh verification link rather than a reset, so activation stays
     * single-path and "verified" always means the same thing.
     */
    public function isPendingVerification(array $account): bool
    {
        if (($account['active'] ?? false) === true) {
            return false;
        }
        // Two distinctions decide, and both live in the verification table
        // because it is the only durable record of the account's origin.
        // An inactive account with a consumed row was verified once and then
        // deactivated — an operator suspension, never a pending signup. An
        // inactive account with no rows at all was never self-registered —
        // operator provisioning creates accounts directly — so it is
        // established as well, and re-registering its address must not
        // overwrite its credentials either. Only an inactive account whose
        // rows are all unconsumed is genuinely pending.
        $stmt = $this->db->prepare('SELECT COUNT(*) AS rows_total, COALESCE(SUM(used), 0) AS rows_used FROM account_email_verifications WHERE account_id = ?');
        $stmt->execute([(int)$account['id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return false;
        }
        return (int)$row['rows_total'] > 0 && (int)$row['rows_used'] === 0;
    }

    private function createPending(string $email, string $hash, string $ip, string $chosenUsername = ''): array
    {
        // Choose mode carries a validated username; auto mode derives one.
        // A creation race on a validated-then-taken username degrades to the
        // uniform answer like any provider fault — rare, and never a fatal.
        $username = $this->usernameMode() === 'choose' && trim($chosenUsername) !== ''
            ? strtolower(trim($chosenUsername))
            : $this->generateUsername($email);
        $roles = array_values(array_filter(array_map(
            static fn(mixed $role): string => trim((string)$role),
            (array)($this->config['default_roles'] ?? [])
        ), static fn(string $role): bool => $role !== ''));
        $result = pk_apply_filter('users.account.create', null, [
            'kernel' => $this->kernel,
            'username' => $username,
            'password_hash' => $hash,
            'email' => $email,
            'display_name' => $username,
            'roles' => $roles,
            'active' => false,
        ]);
        if (!is_array($result) || ($result['ok'] ?? false) !== true || !is_array($result['account'] ?? null)) {
            // Creation failing after validation — a race on the unique email,
            // or a provider fault — is operator-facing detail only. The
            // visitor still receives the uniform answer.
            return ['outcome' => 'create_failed', 'account_id' => null, 'error' => (string)($result['error'] ?? 'unknown')];
        }
        $account = $result['account'];
        $this->sendVerification((string)$account['id'], $email, (string)$account['display_name'], $ip);
        pk_do_hook('account.register.success', [
            'kernel' => $this->kernel,
            'account_id' => (string)$account['id'],
            'username' => (string)$account['username'],
            'email' => $email,
        ]);
        return ['outcome' => 'created', 'account_id' => (string)$account['id']];
    }

    /**
     * Send a fresh verification link for a pending account. Public because
     * the password reset flow reuses it: a reset request for an unverified
     * account means the owner is still proving control of the address, so
     * the helpful answer is the verification link, not a password reset
     * they could not use.
     */
    public function resendVerification(array $account, string $email, string $ip): void
    {
        $this->sendVerification((string)$account['id'], $email, (string)($account['display_name'] ?? ''), $ip);
    }

    /** Issue a fresh token and send the verification mail through the email contract. */
    private function sendVerification(string $accountId, string $email, string $displayName, string $ip): void
    {
        $token = $this->tokens()->issue($accountId, $email);
        $verifyUrl = $this->verifyUrl($token);
        $hours = (int)ceil($this->tokens()->ttl() / 3600);
        $siteName = (string)(((array)$this->kernel->config()->get('site', []))['name'] ?? '');
        pk_apply_filter('email.send', [
            'sent' => false, 'status' => 'unavailable', 'message_id' => null, 'error' => 'No email provider is enabled',
        ], [
            'kernel' => $this->kernel,
            'message' => [
                'to' => $email,
                'subject' => 'Confirm your ' . trim(str_replace(["\r", "\n"], ' ', $siteName)) . ' account',
                'template' => 'registration-welcome',
                'variables' => [
                    'user_name' => $displayName,
                    'site_name' => $siteName,
                    'verification_url' => $verifyUrl,
                    'expires_hours' => (string)$hours,
                    'login_url' => $this->kernel->absoluteUrlFor('login'),
                ],
                'site_name' => $siteName,
                'source' => 'account.register',
            ],
        ]);
    }

    /**
     * Tell the address owner that someone registered with their established
     * address. The notice goes only to the owner's mailbox, so it reveals
     * nothing to the submitter, and it doubles as the signpost a forgetful
     * owner needs — the sign-in page is one click away.
     */
    private function sendNotice(string $email, string $displayName, string $ip): void
    {
        $siteName = (string)(((array)$this->kernel->config()->get('site', []))['name'] ?? '');
        pk_apply_filter('email.send', [
            'sent' => false, 'status' => 'unavailable', 'message_id' => null, 'error' => 'No email provider is enabled',
        ], [
            'kernel' => $this->kernel,
            'message' => [
                'to' => $email,
                'subject' => 'Security notice for your ' . trim(str_replace(["\r", "\n"], ' ', $siteName)) . ' account',
                'template' => 'security-notice',
                'variables' => [
                    'user_name' => $displayName,
                    'site_name' => $siteName,
                    'notice_text' => 'Someone just registered a new account with this email address. If you already have an account, nothing changed — you can simply sign in. If you have forgotten your password, use the recovery options on the sign-in page.',
                    'event_time' => gmdate('Y-m-d H:i:s') . ' UTC',
                    'event_ip' => $ip,
                    'security_url' => $this->kernel->absoluteUrlFor('login'),
                ],
                'site_name' => $siteName,
                'source' => 'account.register',
            ],
        ]);
    }

    /** The verification link in whichever routing mode the deployment uses. */
    private function verifyUrl(string $token): string
    {
        $base = $this->kernel->absoluteUrlFor('register/verify');
        $separator = str_contains($base, '?') ? '&' : '?';
        return $base . $separator . 'token=' . urlencode($token);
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

    /**
     * Derive a unique username from the email local part. Registration is
     * email-first, so the username is a behind-the-scenes identifier the
     * owner rarely types; collision suffixes keep it unique without ever
     * blocking the signup on a naming conflict.
     */
    private function generateUsername(string $email): string
    {
        $localPart = strtolower(trim(explode('@', $email)[0] ?? ''));
        $base = preg_replace('/[^a-z0-9._-]/', '', $localPart) ?? '';
        $base = ltrim($base, '._-');
        if (strlen($base) < 3) {
            $base = 'user';
        }
        // Room for the collision suffix: the username cap is 64 characters,
        // and suffixes stay short because collisions are rare.
        $base = substr($base, 0, 58);
        $username = $base;
        $suffix = 1;
        while ($this->usernameTaken($username)) {
            $suffix++;
            $username = substr($base, 0, 58 - strlen((string)$suffix) - 1) . '-' . $suffix;
        }
        return $username;
    }

    private function usernameTaken(string $username): bool
    {
        $account = pk_apply_filter('users.account.find', null, [
            'kernel' => $this->kernel,
            'username' => $username,
        ]);
        return is_array($account);
    }
}
