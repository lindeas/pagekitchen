<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Auth\Services;

use PageKitchen\Core\Kernel;
use PageKitchen\Core\RedirectTarget;
use WeakMap;

/**
 * Per-kernel authentication service.
 *
 * This service owns credential verification, login throttling, CSRF tokens,
 * and authenticated session state. It does not know where accounts live: the
 * configuration-backed directory is the dependency-free default, while the
 * `auth.account.find` and `auth.account.find_id` filters let a downstream
 * account plugin supply database-backed users without making this plugin or
 * the static core depend on a database.
 */
final class AuthService
{
    // A throwaway bcrypt hash used only to keep unknown-user verification in
    // the same cost class as known-user verification. It is not a secret.
    private const DUMMY_PASSWORD_HASH = '$2y$12$YZsWHAPArxt6yFFLjRnltuiyf1OaYKmW7tb8tY9w9zFpW/rJDG.PW';

    private static ?WeakMap $instances = null;

    private UserDirectory $directory;
    private SessionManager $sessions;
    private ?LoginThrottle $throttle = null;
    private bool $rememberResumed = false;

    private function __construct(private Kernel $kernel, private array $config)
    {
        $users = is_array($config['users'] ?? null) ? $config['users'] : [];
        $this->directory = new UserDirectory($users);
        $sessionConfig = is_array($config['session'] ?? null) ? $config['session'] : [];
        $this->sessions = new SessionManager($sessionConfig, $kernel->session());
    }

    public static function forKernel(Kernel $kernel): self
    {
        self::$instances ??= new WeakMap();
        if (!isset(self::$instances[$kernel])) {
            $config = $kernel->config()->get('auth', []);
            self::$instances[$kernel] = new self($kernel, is_array($config) ? $config : []);
        }
        return self::$instances[$kernel];
    }

    /**
     * Return the current authenticated public user, or null.
     *
     * Sessions expire after the configured idle lifetime and are revalidated
     * against the account directory at a low frequency. A missing account, a
     * disabled account, a password change, or a role change revokes the
     * session; a temporary account-store failure does not mass-log users out.
     */
    public function currentUser(): ?array
    {
        $payload = $this->sessions->authPayload();
        $now = time();
        $sessionConfig = is_array($this->config['session'] ?? null) ? $this->config['session'] : [];
        // One idle lifetime for every session, however it was established.
        // Remember-me users hit this timeout like anyone else, but their chain
        // resumes them transparently below — persistence belongs to rotating
        // tokens, not to a long-lived session file.
        $lifetime = max(1, is_numeric($sessionConfig['lifetime'] ?? null) ? (int)$sessionConfig['lifetime'] : 7200);
        if ($payload !== null && $now - (int)$payload['last_activity'] > $lifetime) {
            $this->sessions->clearAuthentication();
            $payload = null;
        }
        if ($payload === null) {
            $this->resumeFromRemember();
            $payload = $this->sessions->authPayload();
            if ($payload === null) {
                return null;
            }
        }

        $revalidateInterval = max(0, is_numeric($sessionConfig['revalidate_interval'] ?? null) ? (int)$sessionConfig['revalidate_interval'] : 30);
        if ($now - (int)$payload['last_check'] >= $revalidateInterval) {
            try {
                $account = $this->findAccountById((string)($payload['user']['id'] ?? ''));
            } catch (\Throwable) {
                // Account-store availability must not become a mass logout.
                // Keep the session payload unchanged so the next request retries.
                $account = null;
                $storeUnavailable = true;
            }
            if (empty($storeUnavailable)) {
                if ($account === null
                    || !$account['active']
                    || !hash_equals((string)$payload['fingerprint'], $account['fingerprint'])) {
                    $this->sessions->clearAuthentication();
                    return null;
                }
                $payload['user'] = UserDirectory::publicAccount($account);
                $payload['fingerprint'] = $account['fingerprint'];
                $payload['last_check'] = $now;
            }
        }

        $rotateInterval = max(0, is_numeric($sessionConfig['regenerate_interval'] ?? null) ? (int)$sessionConfig['regenerate_interval'] : 1800);
        $payload = $this->sessions->rotateIfDue($payload, $rotateInterval);
        $payload['last_activity'] = $now;
        $this->sessions->writeAuthPayload($payload);
        return is_array($payload['user'] ?? null) ? $payload['user'] : null;
    }

    /**
     * The current user for page furniture, without ever starting a session
     * for a visitor who cannot have one. A cookieless request with no active
     * session cannot carry authentication state, so this returns null instead
     * of paying a garbage session file for every anonymous hit — the static
     * rendering guarantee depends on that discipline. When a session is
     * already active (the login flow, a form feature) or the request carries
     * the shared session cookie, resolution costs nothing extra and delegates
     * fully. A presented remember-me cookie also counts as engagement because
     * it can authenticate without any session — resolution then consumes and
     * rotates the chain, which is exactly the work the cookie pays for.
     */
    public function currentUserIfEngaged(): ?array
    {
        if (session_status() !== PHP_SESSION_ACTIVE
            && !$this->kernel->session()->hasRequestCookie()
            && !RememberTokens::forKernel($this->kernel)->hasRequestCookie()) {
            return null;
        }
        return $this->currentUser();
    }

    /**
     * Resume authentication from a presented remember-me chain, once per
     * service lifetime — one kernel serves one request, and a failed consume
     * must never be retried inside it. A successful consume establishes the
     * same authenticated session a password login would, marked by source so
     * step-up confirmation can later tell remembered identity apart from
     * freshly proven identity.
     */
    private function resumeFromRemember(): void
    {
        if ($this->rememberResumed) {
            return;
        }
        $this->rememberResumed = true;
        $tokens = RememberTokens::forKernel($this->kernel);
        if (!$tokens->hasRequestCookie()) {
            return;
        }
        $chain = $tokens->consume();
        if ($chain === null) {
            return;
        }
        try {
            $account = $this->findAccountById((string)$chain['account_id']);
        } catch (\Throwable) {
            // Account-store unavailability refuses this resumption but keeps
            // the rotated chain alive — the next request may succeed.
            return;
        }
        if ($account === null
            || !$account['active']
            || !hash_equals((string)$chain['fingerprint'], (string)$account['fingerprint'])) {
            // Passive revocation: the credential, activation, or roles changed
            // since issuance, so every chain stamped with the old fingerprint
            // dies here without any write-time wiring.
            $tokens->revokePresented();
            return;
        }
        $this->establishAccountSession($account, true, 'remember', $this->kernel->clientIp(), [
            'request' => $this->kernel->request(),
        ]);
    }

    /**
     * Verify a password login and create an authenticated session on success.
     * Failure details are deliberately generic so the response cannot reveal
     * whether the account exists.
     */
    public function attempt(string $username, string $password, bool $rememberMe, string $ip, array $hookContext = []): array
    {
        $username = trim($username);
        // Address policy runs before everything — before the throttle write,
        // before extension gates, before any hint of credential work. A
        // denied client must cost exactly nothing: no budget storage it can
        // grow by rotating addresses, no verification time it can burn. The
        // response renders the same credential-failure message so the policy
        // shape cannot be probed from the body — the cheaper timing is the
        // point of the policy, not a leak, because knowing one is denied
        // does not help evade it. The failure hook carries the real status
        // for audit. Sessions are not address-bound: this gate covers the
        // login transport only.
        if ($this->isDeniedAddress($ip)) {
            $result = [
                'status' => 'denied',
                'message' => 'The username or password is incorrect.',
            ];
            $this->dispatchFailure($result, $username, $ip, $rememberMe, []);
            return $result;
        }
        $throttle = $this->throttle();
        $state = $throttle->checkAndRecord($username, $ip);
        if ($state['limited']) {
            $result = [
                'status' => 'throttled',
                'message' => 'Too many login attempts. Please try again later.',
                'retry_after' => $state['retry_after'],
            ];
            $this->dispatchFailure($result, $username, $ip, $rememberMe, $state);
            return $result;
        }

        // The captcha requirement keys on the address, never the pair: the
        // form must render the widget before any username exists, so pair
        // counting could never draw it. Verification runs before everything
        // else — a missing or failing humanity proof must not leak whether
        // the credentials were any good, and must not burn verification time.
        // The contract with the providing plugin: null means nobody is
        // providing captcha and the requirement stays inert, exactly boolean
        // true passes, and anything else fails closed — a broken provider is
        // a broken security control, never a bypass.
        if ($this->captchaRequired((int)$state['counts']['ip'])) {
            $proof = is_array($hookContext['raw_post'] ?? null) ? $hookContext['raw_post'] : [];
            $verdict = pk_apply_filter('auth.login.captcha_verify', null, [
                'kernel' => $this->kernel,
                'post' => $proof,
                'ip' => $ip,
            ]);
            if ($verdict !== null && $verdict !== true) {
                $result = [
                    'status' => 'captcha',
                    'message' => 'The captcha verification failed. Please try again.',
                ];
                $this->dispatchFailure($result, $username, $ip, $rememberMe, $state);
                return $result;
            }
        }

        // Extensions can reject a login before password verification — an
        // additional sign-in field failing its own check is the proven use
        // case. The raw POST is offered
        // to trusted server-side extensions because additional login fields
        // belong to them; it contains the password and must never be logged.
        // The rejection is still a login failure for observability and costs
        // throttle budget like every other POST that reaches this service.
        $formData = array_merge(
            is_array($hookContext['form_data'] ?? null) ? $hookContext['form_data'] : [],
            ['username' => $username, 'remember_me' => $rememberMe]
        );
        $preAuth = pk_apply_filter('auth.login.pre_auth', ['errors' => []], array_merge($hookContext, [
            'kernel' => $this->kernel,
            'form_data' => $formData,
        ]));
        // A malformed pre-auth gate is a broken security control, so it fails
        // closed instead of silently meaning “no objections”.
        if (!is_array($preAuth) || !is_array($preAuth['errors'] ?? null)) {
            $preAuthErrors = ['The login could not be completed.'];
        } else {
            $preAuthErrors = array_values(array_filter(array_map('strval', $preAuth['errors'])));
        }
        if ($preAuthErrors !== []) {
            $result = [
                'status' => 'rejected',
                'message' => $preAuthErrors[0],
            ];
            $this->dispatchFailure($result, $username, $ip, $rememberMe, $state);
            return $result;
        }

        $account = $username === '' ? null : $this->findAccount($username);
        $hash = $account !== null && $account['password_hash'] !== ''
            ? $account['password_hash']
            : self::DUMMY_PASSWORD_HASH;
        $passwordMatches = password_verify($password, $hash) && $account !== null;
        if (!$passwordMatches) {
            $result = [
                'status' => 'failed',
                'message' => 'The username or password is incorrect.',
            ];
            $this->dispatchFailure($result, $username, $ip, $rememberMe, $state);
            return $result;
        }

        $user = UserDirectory::publicAccount($account);
        if (!$account['active']) {
            // A deactivated account with correct credentials never reaches a
            // session, but it may enter a deferred reactivation flow: the
            // approval chain runs seeded rejected, and only a listener
            // supplying a valid internal redirect produces the deferral.
            // Without one the outcome is byte-identical to a wrong password —
            // the failure must not confirm that the credentials were correct,
            // because that confirms both the account and its secret.
            $reactivation = pk_apply_filter('auth.login.approve', [
                'approved' => false,
                'message' => '',
                'redirect' => '',
            ], array_merge($hookContext, [
                'kernel' => $this->kernel,
                'account' => $user,
                'remember_me' => $rememberMe,
                'form_data' => $formData,
            ]));
            $redirect = is_array($reactivation) && is_string($reactivation['redirect'] ?? null) ? $reactivation['redirect'] : '';
            $redirect = RedirectTarget::toString(RedirectTarget::sanitize($redirect, ['login', 'logout']));
            if ($redirect !== '') {
                return [
                    'status' => 'rejected',
                    'message' => trim((string)(is_array($reactivation) ? ($reactivation['message'] ?? '') : '')),
                    'redirect' => $redirect,
                ];
            }
            $result = [
                'status' => 'failed',
                'message' => 'The username or password is incorrect.',
            ];
            $this->dispatchFailure($result, $username, $ip, $rememberMe, $state);
            return $result;
        }

        $approval = pk_apply_filter('auth.login.approve', [
            'approved' => true,
            'message' => '',
            'redirect' => '',
        ], array_merge($hookContext, [
            'kernel' => $this->kernel,
            'account' => $user,
            'remember_me' => $rememberMe,
            'form_data' => $formData,
        ]));
        if (!is_array($approval) || ($approval['approved'] ?? false) !== true) {
            $redirect = is_array($approval) && is_string($approval['redirect'] ?? null) ? $approval['redirect'] : '';
            // Only a valid internal target can represent a deferred verification
            // flow. An external or malformed redirect is a failed login instead;
            // otherwise a broken extension could suppress failure observability.
            $redirect = RedirectTarget::toString(RedirectTarget::sanitize($redirect, ['login', 'logout']));
            $result = [
                'status' => 'rejected',
                'message' => trim((string)(is_array($approval) ? ($approval['message'] ?? '') : '')) ?: 'The login could not be completed.',
                'redirect' => $redirect,
            ];
            // A rejection carrying a valid redirect is a deferred verification
            // flow, not a failed authentication. The completing plugin is
            // responsible for establishing the session through establishSession().
            if ($redirect === '') {
                $this->dispatchFailure($result, $username, $ip, $rememberMe, $state);
            }
            return $result;
        }

        return $this->establishAccountSession($account, $rememberMe, 'password', $ip, $hookContext);
    }

    /**
     * Establish an authenticated session after a deferred verification flow.
     *
     * This is the supported completion point for trusted server-side plugins
     * such as two-factor verification or account reactivation. It re-reads
     * the account by stable id, refuses missing or inactive accounts, rotates
     * the session id, and emits the same success hook as a password login.
     * Callers must pass only non-secret hook context; credentials never belong
     * in a deferred verification step.
     */
    public function establishSession(string $accountId, bool $rememberMe = false, string $source = 'extension', array $hookContext = []): ?array
    {
        $accountId = trim($accountId);
        if ($accountId === '') {
            return null;
        }
        $account = $this->findAccountById($accountId);
        if ($account === null || !$account['active']) {
            return null;
        }
        $ip = trim((string)($hookContext['ip'] ?? ''));
        $result = $this->establishAccountSession($account, $rememberMe, $source, $ip, $hookContext);
        return is_array($result['user'] ?? null) ? $result['user'] : null;
    }

    /**
     * Re-stamp the current session after its own account credentials change.
     *
     * Password and role changes intentionally alter the revocation fingerprint
     * so other sessions die. The session whose owner just completed that change
     * may call this method in the same trusted workflow to adopt the new
     * fingerprint instead of logging itself out. It is not a general refresh
     * API: using it after someone else's change would weaken revocation.
     */
    public function restampSession(string $accountId): ?array
    {
        $payload = $this->sessions->authPayload();
        if ($payload === null || (string)($payload['user']['id'] ?? '') !== trim($accountId)) {
            return null;
        }
        $account = $this->findAccountById(trim($accountId));
        if ($account === null || !$account['active']) {
            $this->sessions->clearAuthentication();
            return null;
        }
        $payload['user'] = UserDirectory::publicAccount($account);
        $payload['fingerprint'] = $account['fingerprint'];
        $payload['last_check'] = time();
        $this->sessions->writeAuthPayload($payload);
        return $payload['user'];
    }

    /**
     * Confirm fresh proof of identity for a sensitive operation.
     *
     * Step-up is the neutral contract credential and account plugins consume
     * before password changes, email changes, two-factor management, or
     * lifecycle operations instead of improvising their own rules. Password
     * verification is the built-in method; other methods (a future TOTP or
     * passkey proof) verify through the documented `auth.step_up.verify`
     * filter. Every attempt — whatever the method — costs the same
     * username+IP budget login guessing costs, because an unthrottled
     * confirmation endpoint would be a verification oracle for exactly the
     * same credentials. Any successful deliberate proof clears that budget
     * again — it is the frequency class of a password login, unlike
     * automatic remember-me resumptions, which never clear anything.
     *
     * The proof array carries secrets: it travels only to the verifying
     * filter itself and never into the audit events. Success stamps the
     * session with method and time, and consumers
     * then decide how recent a proof they require through recentStepUp().
     */
    public function confirmStepUp(string $method, array $proof, string $ip): array
    {
        $method = trim($method);
        // The full identity path, not a raw payload read: an expired or
        // revoked session carries no authority to elevate, however present
        // its data still is. A valid remember-me chain may resume the
        // session here first — that is exactly the resumption the contract
        // exists to interrogate.
        if ($this->currentUser() === null || $method === '') {
            return ['verified' => false, 'status' => 'unavailable', 'retry_after' => 0];
        }
        $payload = $this->sessions->authPayload();
        if ($payload === null) {
            return ['verified' => false, 'status' => 'unavailable', 'retry_after' => 0];
        }
        $username = (string)($payload['user']['username'] ?? '');
        $state = $this->throttle()->checkAndRecord($username, $ip);
        if ($state['limited']) {
            $result = ['verified' => false, 'status' => 'throttled', 'retry_after' => (int)$state['retry_after']];
            $this->dispatchStepUp($result, $method, $username, $ip);
            return $result;
        }

        $verified = false;
        if ($method === 'password') {
            // Verification always uses the account's current hash: a password
            // changed since this session began is the credential that counts.
            $account = $this->findAccountById((string)($payload['user']['id'] ?? ''));
            $hash = $account !== null && $account['active'] && $account['password_hash'] !== ''
                ? (string)$account['password_hash']
                : self::DUMMY_PASSWORD_HASH;
            $verified = $account !== null
                && $account['active']
                && password_verify((string)($proof['password'] ?? ''), $hash);
        } else {
            $provided = pk_apply_filter('auth.step_up.verify', false, [
                'kernel' => $this->kernel,
                'account' => is_array($payload['user'] ?? null) ? $payload['user'] : [],
                'method' => $method,
                'proof' => $proof,
                'ip' => $ip,
            ]);
            // A malformed verifier return is a broken security control; only
            // an exact boolean true may ever verify.
            $verified = $provided === true;
        }

        if (!$verified) {
            $result = ['verified' => false, 'status' => 'failed', 'retry_after' => 0];
            $this->dispatchStepUp($result, $method, $username, $ip);
            return $result;
        }
        // Any successful step-up clears the pair budget: the budget measures
        // an ongoing guessing episode, and a deliberate fresh proof of
        // identity ends it. This is the frequency class of a password login
        // — rare and user-initiated — unlike automatic remember-me
        // resumptions, which must never clear anything. The pair key scopes
        // to the session's own account, so nobody else can exploit the
        // clearing, and without it a legitimate user would throttle
        // themselves out after a few successful sensitive operations in one
        // sitting.
        $this->throttle()->recordSuccess($username, $ip);
        $payload['step_up'] = ['method' => $method, 'at' => time()];
        $this->sessions->writeAuthPayload($payload);
        $result = ['verified' => true, 'status' => 'verified', 'retry_after' => 0];
        $this->dispatchStepUp($result, $method, $username, $ip);
        return $result;
    }

    /**
     * The session's fresh step-up stamp, or null when none applies.
     * Consumers pass the maximum age their operation tolerates and may
     * restrict acceptable methods — a passkey-only account management flow
     * is free to demand exactly the methods it trusts.
     */
    public function recentStepUp(int $maxAge, array $methods = []): ?array
    {
        $payload = $this->sessions->authPayload();
        $stamp = is_array($payload) && is_array($payload['step_up'] ?? null) ? $payload['step_up'] : null;
        if ($stamp === null
            || !is_string($stamp['method'] ?? null)
            || !is_numeric($stamp['at'] ?? null)
            || time() - (int)$stamp['at'] > max(0, $maxAge)) {
            return null;
        }
        if ($methods !== [] && !in_array((string)$stamp['method'], $methods, true)) {
            return null;
        }
        return ['method' => (string)$stamp['method'], 'at' => (int)$stamp['at']];
    }

    /** Observe step-up outcomes with a payload that can never carry the proof secrets. */
    private function dispatchStepUp(array $result, string $method, string $username, string $ip): void
    {
        pk_do_hook($result['verified'] ? 'auth.step_up.success' : 'auth.step_up.failure', [
            'kernel' => $this->kernel,
            'method' => $method,
            'username' => $username,
            'status' => (string)$result['status'],
            'ip' => $ip,
            'time' => time(),
        ]);
    }

    /** End only the authenticated identity, preserving unrelated feature session state. */
    public function logout(): void
    {
        // The remember-me chain dies with its session: logout on one device
        // must not leave a silent resumption path behind on it.
        RememberTokens::forKernel($this->kernel)->revokePresented();
        $this->sessions->clearAuthentication();
    }

    /**
     * The authenticated account home path, or an empty string when no plugin
     * provides one. Account-management features answer the neutral filter
     * with their overview path; the answer is validated down to a safe
     * internal application path here so a malformed or external answer can
     * never turn the navigation entry or the login page redirect into an
     * open redirect. An empty answer means the classic world: the menu entry
     * and the login page keep pointing at this plugin's own session page.
     */
    public function accountHomePath(): string
    {
        $candidate = pk_apply_filter('auth.account_home.path', '', [
            'kernel' => $this->kernel,
            'request' => $this->kernel->request(),
        ]);
        if (!is_string($candidate) || trim($candidate) === '') {
            return '';
        }
        $target = RedirectTarget::sanitize($candidate, ['login', 'logout']);
        return (string)($target['path'] ?? '');
    }

    public function csrfToken(): string
    {
        return $this->sessions->csrfToken();
    }

    public function validateCsrf(mixed $token): bool
    {
        return $this->sessions->validateCsrf($token);
    }

    /** Operational read API for login-throttle state. */
    public function throttleAttempts(): array
    {
        return $this->throttle()->attempts();
    }

    /** Create the authenticated session and emit the domain success event. */
    private function establishAccountSession(array $account, bool $rememberMe, string $source, string $ip, array $hookContext): array
    {
        $user = UserDirectory::publicAccount($account);
        $this->sessions->createAuthenticated($user, $account['fingerprint'], $source);
        // A resumption rotates its chain instead of issuing a new one; every
        // other remember-me establishment issues a fresh chain. An explicit
        // login without the checkbox revokes the presented chain — otherwise
        // the device would silently re-authenticate later against the user's
        // stated choice. Issuance is best-effort: private storage may be
        // unwritable on a broken deployment, and that must never fail a login
        // that already proved its credentials.
        $tokens = RememberTokens::forKernel($this->kernel);
        try {
            if ($rememberMe && $source !== 'remember') {
                $tokens->issue($account);
            } elseif (!$rememberMe && $source !== 'remember') {
                $tokens->revokePresented();
            }
        } catch (\Throwable) {
            // Degraded remember-me never blocks authentication itself.
        }
        // Only fresh proof of the credential clears the guessing budget. A
        // remember-me resumption is automatic and frequent, and it proves
        // possession of a derivative token rather than the password — letting
        // it clear the pair budget would let a victim's ordinary browsing
        // silently erase an attacker's accumulated failures from a shared
        // network address.
        if ($ip !== '' && $source !== 'remember') {
            $this->throttle()->recordSuccess((string)$account['username'], $ip);
        }
        pk_do_hook('auth.login.success', array_merge($hookContext, [
            'kernel' => $this->kernel,
            'user' => $user,
            'remember_me' => $rememberMe,
            'source' => $source,
            'form_data' => array_merge(
                is_array($hookContext['form_data'] ?? null) ? $hookContext['form_data'] : [],
                ['username' => (string)$account['username'], 'remember_me' => $rememberMe]
            ),
        ]));
        return [
            'status' => 'success',
            'user' => $user,
        ];
    }

    /**
     * Emit credential-failure observability without exposing secrets.
     * The hook deliberately receives no request object, raw POST, form array,
     * or password because all of those can carry the credential being tried.
     */
    private function dispatchFailure(array $result, string $username, string $ip, bool $rememberMe, array $throttleState): void
    {
        pk_do_hook('auth.login.failure', [
            'kernel' => $this->kernel,
            'username' => $username,
            'ip' => $ip,
            'status' => (string)($result['status'] ?? 'failed'),
            'message' => (string)($result['message'] ?? ''),
            'retry_after' => max(0, (int)($result['retry_after'] ?? 0)),
            'remember_me' => $rememberMe,
            'source' => 'password',
            'throttle' => [
                'pair_attempts' => (int)($throttleState['counts']['pair'] ?? 0),
                'ip_attempts' => (int)($throttleState['counts']['ip'] ?? 0),
                'global_attempts' => (int)($throttleState['counts']['global'] ?? 0),
                'limited_buckets' => array_values(array_filter(array_map('strval', (array)($throttleState['buckets'] ?? [])))),
            ],
            'time' => time(),
        ]);
    }

    /** Account lookup by username, with extension providers winning over config. */
    private function findAccount(string $username): ?array
    {
        $provided = pk_apply_filter('auth.account.find', null, [
            'kernel' => $this->kernel,
            'username' => $username,
        ]);
        $account = UserDirectory::normalizeAccount($provided);
        return $account ?? $this->directory->find($username);
    }

    /** Account lookup by stable id, used only for session revalidation. */
    private function findAccountById(string $id): ?array
    {
        $provided = pk_apply_filter('auth.account.find_id', null, [
            'kernel' => $this->kernel,
            'id' => $id,
        ]);
        $account = UserDirectory::normalizeAccount($provided);
        return $account ?? $this->directory->findById($id);
    }

    /**
     * Whether the client address is barred from even attempting a login.
     * The deny list wins first; a non-empty allow list then bars everything
     * it does not contain. Both lists take exact addresses or CIDR ranges
     * and default to empty — no policy at all — because a lockout-by-default
     * surprise is worse than no list. Matching normalizes address forms
     * through the same fuzz-proven core primitive trusted-proxy resolution
     * uses, so IPv6 representations cannot slip past an exact entry.
     */
    private function isDeniedAddress(string $ip): bool
    {
        $login = is_array($this->config['login'] ?? null) ? $this->config['login'] : [];
        // Scalars count as single-entry lists: an operator who forgets the
        // array brackets means exactly one entry, and silently dropping that
        // intent would fail an allow policy open to the entire internet.
        $deny = $this->addressList($login['ip_deny'] ?? null);
        $allow = $this->addressList($login['ip_allow'] ?? null);
        if (\PageKitchen\Core\ClientConnection::ipInList($ip, $deny)) {
            return true;
        }
        return $allow !== [] && !\PageKitchen\Core\ClientConnection::ipInList($ip, $allow);
    }

    /**
     * Whether the captcha humanity proof is required at this failure count.
     * The threshold counts recent failures from the address; the attempt
     * count passed in already includes the current attempt, so the comparison
     * is strict. Zero disables the requirement entirely — no provider, no
     * widget, no verification — because captcha trades accessibility and
     * third-party scripts and must never be a surprise default.
     */
    private function captchaRequired(int $ipAttempts): bool
    {
        $threshold = $this->captchaThreshold();
        return $threshold > 0 && $ipAttempts > $threshold;
    }

    /**
     * Whether the login form should offer the captcha widget to this address.
     * Render-time counting excludes any current attempt, so the boundary is
     * the inclusive mirror of the strict verification comparison.
     */
    public function captchaRequiredForRender(string $ip): bool
    {
        $threshold = $this->captchaThreshold();
        return $threshold > 0 && $this->throttle()->ipFailures($ip) >= $threshold;
    }

    /** The configured captcha threshold: failures from one address before the proof is required. */
    private function captchaThreshold(): int
    {
        $login = is_array($this->config['login'] ?? null) ? $this->config['login'] : [];
        return max(0, is_numeric($login['captcha_after_failures'] ?? null) ? (int)$login['captcha_after_failures'] : 0);
    }

    /** Normalize one address-list config value: arrays pass through, a scalar becomes one entry. */
    private function addressList(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        return is_string($value) && trim($value) !== '' ? [trim($value)] : [];
    }

    /** Construct the throttle lazily so read-only session checks never touch storage. */
    private function throttle(): LoginThrottle
    {
        if ($this->throttle === null) {
            $this->throttle = new LoginThrottle($this->kernel->root(), $this->config);
        }
        return $this->throttle;
    }
}
