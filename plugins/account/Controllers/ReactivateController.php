<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Account\Controllers;

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Response;
use PageKitchen\Plugins\Account\Services\Lifecycle;
use PageKitchen\Plugins\Account\Services\RegisterCsrf;

/**
 * Reactivation confirmation controller.
 *
 * The completion half of the deferred login: the authentication layer
 * verified the password, found the account deactivated, and the approval
 * chain redirected here. What proves the credentials is the server-side
 * pending state written during that login — never anything the client
 * supplies — so this controller's whole access control is the presence of
 * valid pending state. The confirmation exists because reactivation must be
 * a deliberate act: silently restoring access on every sign-in would make
 * deactivation meaningless as a pause, and casual cycling is exactly what
 * the progressive cooldown then prices.
 *
 * Confirming reactivates through the provider contract and completes the
 * sign-in through the neutral session-establishment filter, because only
 * the authentication layer may create sessions. Cancelling clears the
 * pending state and returns to the login page with the account untouched.
 */
final class ReactivateController
{
    public function __construct(private Kernel $kernel) {}

    public function handle(string $action): Response
    {
        if ($action !== '') {
            return $this->kernel->notFoundResponse();
        }
        $method = $this->kernel->request()?->method ?? 'GET';
        return $method === 'POST' ? $this->submit() : $this->show();
    }

    private function show(): Response
    {
        $pending = $this->pending();
        if ($pending === null) {
            return $this->redirectLogin();
        }
        $lifecycle = Lifecycle::forKernel($this->kernel);
        if ($lifecycle === null) {
            return $this->renderNotice('Reactivation unavailable', 'info', 'Account reactivation is not available on this site.');
        }
        $state = $lifecycle->deactivationState($pending['account_id']);
        $content = $this->kernel->view()->renderPlugin('account', 'reactivate', [
            'csrf_token' => RegisterCsrf::token($this->kernel->session()),
            'next_cooldown_hours' => (int)$state['next_cooldown_hours'],
            'next_cooldown_text' => Lifecycle::formatHours((int)$state['next_cooldown_hours']),
            'reset_after_days' => (int)$state['reset_after_days'],
            'url_for' => fn(string $path = ''): string => $this->kernel->urlFor($path),
        ]);
        $body = $this->kernel->view()->renderPartial('layouts/base', [
            'content' => $content,
            'title' => 'Reactivate your account',
            'meta' => ['robots' => 'noindex,nofollow'],
        ]);
        return new Response($body, 200, $this->kernel->securityHeaders());
    }

    private function submit(): Response
    {
        $pending = $this->pending();
        if ($pending === null) {
            return $this->redirectLogin();
        }
        $lifecycle = Lifecycle::forKernel($this->kernel);
        if ($lifecycle === null) {
            return $this->renderNotice('Reactivation unavailable', 'info', 'Account reactivation is not available on this site.');
        }
        $post = $this->kernel->request()?->post ?? [];
        if (!RegisterCsrf::validate($this->kernel->session(), $post['csrf_token'] ?? null)) {
            return $this->renderNotice('Confirmation failed', 'error', 'Your session expired. Please sign in again.');
        }

        $decision = is_string($post['reactivate_action'] ?? null) ? $post['reactivate_action'] : '';
        if ($decision !== 'confirm') {
            // Anything but the explicit confirm is the decline: the pending
            // state dies here either way, because a half-open reactivation
            // must never linger in a session.
            $lifecycle->clearPendingReactivation();
            return $this->redirectLogin();
        }

        $accountId = $pending['account_id'];
        if (!$lifecycle->reactivate($accountId, $this->kernel->clientIp())) {
            $lifecycle->clearPendingReactivation();
            return $this->renderNotice('Reactivation failed', 'error', 'The account could not be reactivated. Please try again later.');
        }
        $lifecycle->clearPendingReactivation();

        // Completion is the authentication layer's own act: it re-reads the
        // account, rotates the session id, and stamps the fingerprint. A
        // refusal here leaves the account reactivated but the visitor signed
        // out — the login page is the honest landing either way.
        $user = pk_apply_filter('auth.session.establish', null, [
            'kernel' => $this->kernel,
            'account_id' => $accountId,
            'remember_me' => $pending['remember_me'],
            'source' => 'reactivation',
            'ip' => $this->kernel->clientIp(),
        ]);
        if (!is_array($user)) {
            return $this->redirectLogin();
        }
        return new Response('', 303, ['Location' => $this->kernel->urlFor('account')] + $this->kernel->securityHeaders());
    }

    /** Valid pending state or null; an authenticated visitor never needs this page. */
    private function pending(): ?array
    {
        $user = pk_apply_filter('auth.user', null, [
            'kernel' => $this->kernel,
            'request' => $this->kernel->request(),
        ]);
        if (is_array($user)) {
            return null;
        }
        $lifecycle = Lifecycle::forKernel($this->kernel);
        return $lifecycle?->pendingReactivation();
    }

    private function redirectLogin(): Response
    {
        return new Response('', 303, ['Location' => $this->kernel->urlFor('login')] + $this->kernel->securityHeaders());
    }

    private function renderNotice(string $title, string $noticeType, string $message): Response
    {
        $content = $this->kernel->view()->renderPlugin('account', 'notice', [
            'title' => $title,
            'notice_type' => $noticeType,
            'message' => $message,
            'links' => [['label' => 'Log in', 'url' => $this->kernel->urlFor('login')]],
        ]);
        $body = $this->kernel->view()->renderPartial('layouts/base', [
            'content' => $content,
            'title' => $title,
            'meta' => ['robots' => 'noindex,nofollow'],
        ]);
        return new Response($body, 200, $this->kernel->securityHeaders());
    }
}
