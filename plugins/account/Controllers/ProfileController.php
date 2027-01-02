<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Account\Controllers;

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Response;
use PageKitchen\Plugins\Account\Services\Lifecycle;
use PageKitchen\Plugins\Account\Services\Profile;
use PageKitchen\Plugins\Account\Services\RegisterCsrf;
use PageKitchen\Plugins\Account\Services\RegisterFlash;

/**
 * Profile and security management controller.
 *
 * Same transport discipline as the pre-authentication flows: CSRF first,
 * post/redirect/get for every successful mutation, validation errors
 * rendered in place. Two additions shape this controller. Every sensitive
 * submission proves identity again with the current password through the
 * neutral step-up contract — the session alone must never be enough to
 * change the credential or the recovery address — and the email-change
 * completion is a two-step confirmation: the GET renders a confirm button
 * without consuming anything because mail scanners follow links, and only
 * the deliberate POST consumes the token.
 *
 * The controller resolves the current user through the neutral auth.user
 * contract and never references the auth plugin directly. Route access
 * already redirects anonymous visitors to sign in; the resolution here is
 * the same answer as data, for the forms.
 */
final class ProfileController
{
    private const INVALID_LINK = 'This confirmation link is invalid or has expired. Request a fresh email change from your account page.';

    public function __construct(private Kernel $kernel) {}

    public function handle(string $action): Response
    {
        $method = $this->kernel->request()?->method ?? 'GET';
        return match ($action) {
            '' => $method === 'POST' ? $this->kernel->notFoundResponse() : $this->overview(),
            'profile' => $method === 'POST' ? $this->submitProfile() : $this->redirectOverview(),
            'password' => $method === 'POST' ? $this->submitPassword() : $this->redirectOverview(),
            'email' => $method === 'POST' ? $this->submitEmail() : $this->redirectOverview(),
            'email-confirm' => $this->emailConfirm($method),
            'sessions' => $method === 'POST' ? $this->submitSessions() : $this->redirectOverview(),
            'lifecycle' => $method === 'POST' ? $this->kernel->notFoundResponse() : $this->lifecycle(),
            'deactivate' => $method === 'POST' ? $this->submitDeactivation() : $this->redirectLifecycle(),
            'delete' => $method === 'POST' ? $this->submitDeletion() : $this->redirectLifecycle(),
            default => $this->kernel->notFoundResponse(),
        };
    }

    /** The acting account, resolved through the neutral contract. */
    private function currentUser(): ?array
    {
        $user = pk_apply_filter('auth.user', null, [
            'kernel' => $this->kernel,
            'request' => $this->kernel->request(),
        ]);
        return is_array($user) && is_string($user['id'] ?? null) ? $user : null;
    }

    private function overview(array $errors = [], string $section = '', int $status = 200): Response
    {
        $user = $this->currentUser();
        $profile = Profile::forKernel($this->kernel);
        if ($user === null) {
            return new Response('', 303, ['Location' => $this->kernel->urlFor('login')] + $this->kernel->securityHeaders());
        }
        if ($profile === null || !$this->enabled()) {
            return $this->renderPage('Account management unavailable', 'info', 'Account management is not available on this site.');
        }

        $flash = RegisterFlash::consume($this->kernel->session(), 'profile');
        $pending = $profile->pendingEmailChange((string)$user['id']);
        $sessions = $profile->sessionsOverview((string)$user['id']);
        $config = (array)$this->kernel->config()->get('account', []);

        // Extension sections: trusted plugin markup where authentication
        // extensions render their management — two-factor enrollment,
        // passkeys, anything whose operation belongs to its own plugin's
        // routes. The value is a list of sections with id, title, and html;
        // malformed entries drop rather than breaking the page.
        $sections = pk_apply_filter('account.overview.sections', [], [
            'kernel' => $this->kernel,
            'request' => $this->kernel->request(),
            'user' => $user,
        ]);
        $sections = is_array($sections) ? $sections : [];

        $content = $this->kernel->view()->renderPlugin('account', 'profile', [
            'notice' => $flash['message'],
            'notice_type' => $flash['type'],
            'errors' => $errors,
            'error_section' => $section,
            'user' => $user,
            'email' => is_string($user['data']['email'] ?? null) ? (string)$user['data']['email'] : null,
            'pending_email' => $pending,
            'mail_available' => $profile->mailAvailable(),
            'sessions' => $sessions,
            'csrf_token' => RegisterCsrf::token($this->kernel->session()),
            'password_min_length' => max(1, (int)($config['password_min_length'] ?? 12)),
            'password_max_length' => max(1, (int)($config['password_max_length'] ?? 1024)),
            'extension_sections' => $sections,
            'lifecycle_available' => $this->lifecycleEnabled() && Lifecycle::forKernel($this->kernel) !== null,
            // Signing out is session management, so the control belongs on
            // this page — but the form posts to the authentication layer's
            // own route with its own CSRF token, which only that layer may
            // build. The neutral filter renders it as trusted markup, the
            // same discipline as the login form's slots; pass-through empty
            // means no authentication layer answers and nothing renders.
            'logout_control' => pk_apply_filter('auth.logout.form', '', [
                'kernel' => $this->kernel,
                'request' => $this->kernel->request(),
            ]),
            'url_for' => fn(string $path = ''): string => $this->kernel->urlFor($path),
        ]);
        $body = $this->kernel->view()->renderPartial('layouts/base', [
            'content' => $content,
            'title' => 'Your account',
            'meta' => [
                'description' => 'Manage your ' . (string)($this->kernel->site()['name'] ?? '') . ' account.',
                'robots' => 'noindex,nofollow',
            ],
        ]);
        return new Response($body, $status, $this->kernel->securityHeaders());
    }

    private function submitProfile(): Response
    {
        [$user, $profile] = $this->requireReady();
        if ($user === null || $profile === null) {
            return $this->unavailableOrLogin($user);
        }
        $post = $this->kernel->request()?->post ?? [];
        if (!RegisterCsrf::validate($this->kernel->session(), $post['csrf_token'] ?? null)) {
            return $this->overview(['profile' => 'Your session expired. Please try again.'], 'profile', 403);
        }
        $displayName = is_string($post['display_name'] ?? null) ? $post['display_name'] : '';
        $extension = pk_apply_filter('account.profile.validate', ['errors' => []], [
            'kernel' => $this->kernel,
            'request' => $this->kernel->request(),
            'user' => $user,
            'raw_post' => $post,
        ]);
        $errors = [];
        foreach ((array)($extension['errors'] ?? []) as $field => $message) {
            if (is_string($message) && $message !== '') {
                $errors[is_string($field) ? $field : 'extension'] = $message;
            }
        }
        if ($errors === []) {
            $result = $profile->updateDisplayName($user, $displayName);
            if (!($result['ok'] ?? false)) {
                $errors = (array)($result['errors'] ?? ['display_name' => 'The display name could not be saved.']);
            }
        }
        if ($errors !== []) {
            return $this->overview($errors, 'profile', 422);
        }
        RegisterFlash::set($this->kernel->session(), 'profile', 'success', 'Your profile has been updated.');
        return $this->redirectOverview();
    }

    private function submitPassword(): Response
    {
        [$user, $profile] = $this->requireReady();
        if ($user === null || $profile === null) {
            return $this->unavailableOrLogin($user);
        }
        $post = $this->kernel->request()?->post ?? [];
        if (!RegisterCsrf::validate($this->kernel->session(), $post['csrf_token'] ?? null)) {
            return $this->overview(['password' => 'Your session expired. Please try again.'], 'password', 403);
        }

        // Fresh proof of identity first, before any validation of the new
        // credential: the current password is the authorization, and a
        // failure must cost throttle budget without revealing which part
        // was wrong beyond the password field itself.
        $current = is_string($post['current_password'] ?? null) ? $post['current_password'] : '';
        $proof = $profile->confirmIdentity($current, $this->kernel->clientIp());
        if (($proof['status'] ?? '') === 'throttled') {
            return $this->overview(['password' => 'Too many attempts. Please try again later.'], 'password', 429);
        }
        if (($proof['verified'] ?? false) !== true) {
            return $this->overview(['current_password' => 'The current password is incorrect.'], 'password', 422);
        }

        $password = is_string($post['password'] ?? null) ? $post['password'] : '';
        $confirm = is_string($post['confirm_password'] ?? null) ? $post['confirm_password'] : '';
        $errors = $profile->validatePassword($password, $confirm);
        $extension = pk_apply_filter('account.password.validate', ['errors' => []], [
            'kernel' => $this->kernel,
            'request' => $this->kernel->request(),
            'user' => $user,
            'raw_post' => $post,
        ]);
        foreach ((array)($extension['errors'] ?? []) as $field => $message) {
            if (is_string($message) && $message !== '') {
                $errors[is_string($field) ? $field : 'extension'] = $message;
            }
        }
        if ($errors !== []) {
            return $this->overview($errors, 'password', 422);
        }
        if (!$profile->changePassword($user, $password)) {
            return $this->overview(['password' => 'The password could not be updated. Please try again.'], 'password', 500);
        }
        RegisterFlash::set($this->kernel->session(), 'profile', 'success', 'Your password has been updated. Other sessions have been signed out.');
        return $this->redirectOverview();
    }

    private function submitEmail(): Response
    {
        [$user, $profile] = $this->requireReady();
        if ($user === null || $profile === null) {
            return $this->unavailableOrLogin($user);
        }
        $post = $this->kernel->request()?->post ?? [];
        if (!RegisterCsrf::validate($this->kernel->session(), $post['csrf_token'] ?? null)) {
            return $this->overview(['email' => 'Your session expired. Please try again.'], 'email', 403);
        }
        if (!$profile->mailAvailable()) {
            return $this->overview(['email' => 'Email changes are temporarily unavailable. Please try again later.'], 'email', 503);
        }

        $current = is_string($post['current_password'] ?? null) ? $post['current_password'] : '';
        $proof = $profile->confirmIdentity($current, $this->kernel->clientIp());
        if (($proof['status'] ?? '') === 'throttled') {
            return $this->overview(['email' => 'Too many attempts. Please try again later.'], 'email', 429);
        }
        if (($proof['verified'] ?? false) !== true) {
            return $this->overview(['email_current_password' => 'The current password is incorrect.'], 'email', 422);
        }

        $newEmail = is_string($post['new_email'] ?? null) ? $post['new_email'] : '';
        $currentEmail = is_string($user['data']['email'] ?? null) ? (string)$user['data']['email'] : null;
        $errors = $profile->validateEmailChange($newEmail, $currentEmail);
        $extension = pk_apply_filter('account.email_change.validate', ['errors' => []], [
            'kernel' => $this->kernel,
            'request' => $this->kernel->request(),
            'user' => $user,
            'raw_post' => $post,
        ]);
        foreach ((array)($extension['errors'] ?? []) as $field => $message) {
            if (is_string($message) && $message !== '') {
                $errors[is_string($field) ? $field : 'extension'] = $message;
            }
        }
        if ($errors !== []) {
            return $this->overview($errors, 'email', 422);
        }
        $profile->requestEmailChange($user, $newEmail, $this->kernel->clientIp());
        RegisterFlash::set($this->kernel->session(), 'profile', 'success', 'A verification link is on its way to the new address. The change completes when you open it.');
        return $this->redirectOverview();
    }

    /**
     * Email-change completion, two steps by design: the GET peeks and
     * renders a deliberate confirmation button because mail scanners follow
     * links and must never consume the token; only the POST consumes. The
     * session must belong to the account the change is for — completing as
     * a different account would make the link a portable credential.
     */
    private function emailConfirm(string $method): Response
    {
        [$user, $profile] = $this->requireReady();
        if ($user === null || $profile === null) {
            return $this->unavailableOrLogin($user);
        }
        if ($method === 'POST') {
            $post = $this->kernel->request()?->post ?? [];
            $token = trim(is_string($post['token'] ?? null) ? $post['token'] : '');
            // The binding check comes before CSRF here deliberately: it is a
            // read-only peek that mutates nothing, and it must gate every
            // render of the confirm form — the form displays the pending
            // address, which must never become visible to a session the
            // token does not belong to, even in an error re-render.
            if ($token === '' || !$this->tokenMatchesUser($profile, $token, $user)) {
                return $this->renderPage('Confirmation link invalid', 'error', self::INVALID_LINK);
            }
            if (!RegisterCsrf::validate($this->kernel->session(), $post['csrf_token'] ?? null)) {
                return $this->renderConfirmForm($token, 403, 'error', 'Your session expired. Please try again.');
            }
            $result = $profile->completeEmailChange($token);
            if (!($result['ok'] ?? false)) {
                if (($result['error'] ?? '') === 'unavailable') {
                    return $this->renderPage('Address unavailable', 'error', 'This email address cannot be used for your account. Request a fresh change with a different address.');
                }
                return $this->renderPage('Confirmation link invalid', 'error', self::INVALID_LINK);
            }
            RegisterFlash::set($this->kernel->session(), 'profile', 'success', 'Your email address has been updated.');
            return $this->redirectOverview();
        }

        $token = trim((string)($this->kernel->request()?->query['token'] ?? ''));
        if ($token === '' || !$this->tokenMatchesUser($profile, $token, $user)) {
            return $this->renderPage('Confirmation link invalid', 'error', self::INVALID_LINK);
        }
        return $this->renderConfirmForm($token, 200, '', '');
    }

    /**
     * The token must belong to the signed-in account. Peeking here never
     * consumes; the check binds the completion to the session that
     * requested it, so a leaked link is useless in anyone else's session.
     */
    private function tokenMatchesUser(Profile $profile, string $token, array $user): bool
    {
        $peek = $profile->tokens()->peek($token);
        return $peek !== null && (string)$peek['account_id'] === (string)$user['id'];
    }

    private function submitSessions(): Response
    {
        [$user, $profile] = $this->requireReady();
        if ($user === null || $profile === null) {
            return $this->unavailableOrLogin($user);
        }
        $post = $this->kernel->request()?->post ?? [];
        if (!RegisterCsrf::validate($this->kernel->session(), $post['csrf_token'] ?? null)) {
            return $this->overview(['sessions' => 'Your session expired. Please try again.'], 'sessions', 403);
        }
        $accountId = (string)$user['id'];
        if (($post['revoke_others'] ?? '') === '1') {
            $revoked = $profile->revokeOtherSessions($accountId);
            $message = $revoked === null
                ? 'The session list is temporarily unavailable. Please try again later.'
                : ($revoked === 0 ? 'There were no other sessions to sign out.' : 'Signed out ' . $revoked . ' other session' . ($revoked === 1 ? '' : 's') . '.');
            RegisterFlash::set($this->kernel->session(), 'profile', $revoked === null ? 'error' : 'success', $message);
            return $this->redirectOverview();
        }
        $selector = trim((string)($post['selector'] ?? ''));
        if ($selector !== '' && $profile->revokeSession($accountId, $selector)) {
            RegisterFlash::set($this->kernel->session(), 'profile', 'success', 'The session has been signed out.');
        } else {
            RegisterFlash::set($this->kernel->session(), 'profile', 'error', 'The session could not be signed out. It may already be gone.');
        }
        return $this->redirectOverview();
    }

    private function renderConfirmForm(string $token, int $status, string $noticeType, string $notice): Response
    {
        // The confirmer must see which address they are confirming — bare
        // "the new address" copy reads like a template error and asks for a
        // blind confirmation. Peeking here never consumes anything.
        $profile = Profile::forKernel($this->kernel);
        $peek = $profile !== null ? $profile->tokens()->peek($token) : null;
        $content = $this->kernel->view()->renderPlugin('account', 'email-confirm', [
            'notice' => $notice,
            'notice_type' => $noticeType,
            'token' => $token,
            'new_email' => is_array($peek) ? (string)$peek['new_email'] : '',
            'csrf_token' => RegisterCsrf::token($this->kernel->session()),
            'url_for' => fn(string $path = ''): string => $this->kernel->urlFor($path),
        ]);
        $body = $this->kernel->view()->renderPartial('layouts/base', [
            'content' => $content,
            'title' => 'Confirm email change',
            'meta' => ['robots' => 'noindex,nofollow'],
        ]);
        return new Response($body, $status, $this->kernel->securityHeaders());
    }

    /** Standalone notice page for completion outcomes and unavailability. */
    private function renderPage(string $title, string $noticeType, string $message, array $links = []): Response
    {
        if ($links === []) {
            $links = [['label' => 'Your account', 'url' => $this->kernel->urlFor('account')]];
        }
        $content = $this->kernel->view()->renderPlugin('account', 'notice', [
            'title' => $title,
            'notice_type' => $noticeType,
            'message' => $message,
            'links' => $links,
        ]);
        $body = $this->kernel->view()->renderPartial('layouts/base', [
            'content' => $content,
            'title' => $title,
            'meta' => ['robots' => 'noindex,nofollow'],
        ]);
        return new Response($body, 200, $this->kernel->securityHeaders());
    }

    /**
     * The lifecycle page: deactivation with its cooldown state and the
     * deletion danger zone. Both sections authenticate twice like every
     * sensitive form on this surface.
     */
    private function lifecycle(array $errors = [], string $section = '', int $status = 200): Response
    {
        $user = $this->currentUser();
        $lifecycle = Lifecycle::forKernel($this->kernel);
        if ($user === null) {
            return new Response('', 303, ['Location' => $this->kernel->urlFor('login')] + $this->kernel->securityHeaders());
        }
        if ($lifecycle === null || !$this->enabled() || !$this->lifecycleEnabled()) {
            return $this->renderPage('Account management unavailable', 'info', 'Account management is not available on this site.');
        }
        $state = $lifecycle->deactivationState((string)$user['id']);
        $content = $this->kernel->view()->renderPlugin('account', 'lifecycle', [
            'errors' => $errors,
            'error_section' => $section,
            'user' => $user,
            'protected' => $lifecycle->isProtected($user),
            'state' => $state,
            'wait_text' => $state['wait_seconds'] > 0 ? Lifecycle::formatWait((int)$state['wait_seconds']) : '',
            'next_cooldown_text' => Lifecycle::formatHours((int)$state['next_cooldown_hours']),
            'csrf_token' => RegisterCsrf::token($this->kernel->session()),
            'url_for' => fn(string $path = ''): string => $this->kernel->urlFor($path),
        ]);
        $body = $this->kernel->view()->renderPartial('layouts/base', [
            'content' => $content,
            'title' => 'Deactivation and deletion',
            'meta' => [
                'description' => 'Deactivate or delete your account.',
                'robots' => 'noindex,nofollow',
            ],
        ]);
        return new Response($body, $status, $this->kernel->securityHeaders());
    }

    /**
     * Deactivation requires fresh proof because a hijacked session must not
     * silence the account it rides on — without it, an attacker could lock
     * the owner out repeatedly and turn a stolen session into harassment.
     * The confirmation renders in place rather than redirecting: the session
     * ends with the mutation, so there is no authenticated page left to land
     * on, and a refresh simply finds an anonymous visitor and sends them to
     * sign in.
     */
    private function submitDeactivation(): Response
    {
        $user = $this->currentUser();
        $lifecycle = Lifecycle::forKernel($this->kernel);
        if ($user === null) {
            return new Response('', 303, ['Location' => $this->kernel->urlFor('login')] + $this->kernel->securityHeaders());
        }
        if ($lifecycle === null || !$this->enabled() || !$this->lifecycleEnabled()) {
            return $this->renderPage('Account management unavailable', 'info', 'Account management is not available on this site.');
        }
        if ($lifecycle->isProtected($user)) {
            return $this->lifecycle([], '', 403);
        }
        $post = $this->kernel->request()?->post ?? [];
        if (!RegisterCsrf::validate($this->kernel->session(), $post['csrf_token'] ?? null)) {
            return $this->lifecycle(['deactivation' => 'Your session expired. Please try again.'], 'deactivation', 403);
        }
        $current = is_string($post['current_password'] ?? null) ? $post['current_password'] : '';
        $proof = $lifecycle->confirmIdentity($current, $this->kernel->clientIp());
        if (($proof['status'] ?? '') === 'throttled') {
            return $this->lifecycle(['deactivation' => 'Too many attempts. Please try again later.'], 'deactivation', 429);
        }
        if (($proof['verified'] ?? false) !== true) {
            return $this->lifecycle(['deactivate_current_password' => 'The current password is incorrect.'], 'deactivation', 422);
        }
        $state = $lifecycle->deactivationState((string)$user['id']);
        if (!$state['can_deactivate']) {
            return $this->lifecycle(['deactivation' => 'Deactivation is not available yet. Please try again later.'], 'deactivation', 429);
        }
        if (!$lifecycle->deactivate($user, $this->kernel->clientIp())) {
            return $this->lifecycle(['deactivation' => 'The account could not be deactivated. Please try again.'], 'deactivation', 500);
        }
        return $this->renderPage(
            'Your account has been deactivated',
            'info',
            'Your account is now deactivated and every session is signed out. You can reactivate it at any time by signing in with your username and password.'
        );
    }

    /**
     * Deletion requires both proofs of intent: the typed word, because no
     * button alone may carry an irreversible erasure, and the current
     * password, because the session alone must never be enough to destroy
     * the account it rides on.
     */
    private function submitDeletion(): Response
    {
        $user = $this->currentUser();
        $lifecycle = Lifecycle::forKernel($this->kernel);
        if ($user === null) {
            return new Response('', 303, ['Location' => $this->kernel->urlFor('login')] + $this->kernel->securityHeaders());
        }
        if ($lifecycle === null || !$this->enabled() || !$this->lifecycleEnabled()) {
            return $this->renderPage('Account management unavailable', 'info', 'Account management is not available on this site.');
        }
        if ($lifecycle->isProtected($user)) {
            return $this->lifecycle([], '', 403);
        }
        $post = $this->kernel->request()?->post ?? [];
        if (!RegisterCsrf::validate($this->kernel->session(), $post['csrf_token'] ?? null)) {
            return $this->lifecycle(['deletion' => 'Your session expired. Please try again.'], 'deletion', 403);
        }
        $confirm = is_string($post['confirm_delete'] ?? null) ? trim($post['confirm_delete']) : '';
        if ($confirm !== 'DELETE') {
            return $this->lifecycle(['confirm_delete' => 'Type DELETE to confirm permanent deletion.'], 'deletion', 422);
        }
        $current = is_string($post['current_password'] ?? null) ? $post['current_password'] : '';
        $proof = $lifecycle->confirmIdentity($current, $this->kernel->clientIp());
        if (($proof['status'] ?? '') === 'throttled') {
            return $this->lifecycle(['deletion' => 'Too many attempts. Please try again later.'], 'deletion', 429);
        }
        if (($proof['verified'] ?? false) !== true) {
            return $this->lifecycle(['delete_current_password' => 'The current password is incorrect.'], 'deletion', 422);
        }
        if (!$lifecycle->deleteAccount($user, $this->kernel->clientIp())) {
            return $this->lifecycle(['deletion' => 'The account could not be deleted. Please try again.'], 'deletion', 500);
        }
        return $this->renderPage(
            'Your account has been deleted',
            'info',
            'Your account and personal data have been permanently removed. This cannot be undone.'
        );
    }

    private function redirectLifecycle(): Response
    {
        return new Response('', 303, ['Location' => $this->kernel->urlFor('account/lifecycle')] + $this->kernel->securityHeaders());
    }

    private function redirectOverview(): Response
    {
        return new Response('', 303, ['Location' => $this->kernel->urlFor('account')] + $this->kernel->securityHeaders());
    }

    /**
     * Resolve the pair every mutating action needs. The user comes first:
     * a missing session means the access layer let something odd through,
     * and the answer is the login redirect, not an error page.
     */
    private function requireReady(): array
    {
        $user = $this->currentUser();
        if ($user === null) {
            return [null, null];
        }
        $profile = Profile::forKernel($this->kernel);
        if ($profile === null || !$this->enabled()) {
            return [$user, null];
        }
        return [$user, $profile];
    }

    private function unavailableOrLogin(?array $user): Response
    {
        if ($user === null) {
            return new Response('', 303, ['Location' => $this->kernel->urlFor('login')] + $this->kernel->securityHeaders());
        }
        return $this->renderPage('Account management unavailable', 'info', 'Account management is not available on this site.');
    }

    private function enabled(): bool
    {
        $config = (array)$this->kernel->config()->get('account', []);
        $profile = is_array($config['profile'] ?? null) ? $config['profile'] : [];
        return (bool)($profile['enabled'] ?? true);
    }

    private function lifecycleEnabled(): bool
    {
        $config = (array)$this->kernel->config()->get('account', []);
        $lifecycle = is_array($config['lifecycle'] ?? null) ? $config['lifecycle'] : [];
        return (bool)($lifecycle['enabled'] ?? true);
    }
}
