<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Account\Controllers;

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Response;
use PageKitchen\Plugins\Account\Services\PasswordReset;
use PageKitchen\Plugins\Account\Services\RegisterCsrf;
use PageKitchen\Plugins\Account\Services\RegisterFlash;

/**
 * Password reset controller: the request form and the completion form.
 *
 * Same transport discipline as the registration controller — CSRF first,
 * throttling before validation work, post/redirect/get everywhere, and the
 * non-enumerating uniform answer as the security boundary of the request
 * half. The completion half needs no enumeration defense: the unguessable
 * token is the whole proof, so invalid, expired, and replayed links all
 * render one identical failure notice.
 *
 * The two forms validate the token differently by design. The completion
 * form render peeks without consuming, because mail scanners follow links
 * and a scanner must never burn the owner's reset. The actual submission
 * consumes atomically, so only one completion can ever succeed.
 */
final class ResetController
{
    /** The one answer every accepted request receives, verbatim. */
    private const UNIFORM_MESSAGE = 'If this address can be reset, a message with reset instructions is on its way to it. Please check your email.';

    private const INVALID_LINK = 'This reset link is invalid or has expired. Request a fresh one.';

    public function __construct(private Kernel $kernel) {}

    public function handle(string $action): Response
    {
        if ($action === 'confirm') {
            return $this->confirm();
        }
        if ($action !== '') {
            return $this->kernel->notFoundResponse();
        }
        $method = $this->kernel->request()?->method ?? 'GET';
        return $method === 'POST' ? $this->submitRequest() : $this->showRequest();
    }

    private function showRequest(): Response
    {
        if (!$this->available()) {
            return $this->renderUnavailable();
        }
        $flash = RegisterFlash::consume($this->kernel->session(), 'reset');
        return $this->renderRequestForm(200, $flash['type'], $flash['message'], [], '');
    }

    private function submitRequest(): Response
    {
        $reset = PasswordReset::forKernel($this->kernel);
        if ($reset === null || !$this->enabled()) {
            return $this->renderUnavailable();
        }

        $request = $this->kernel->request();
        $post = $request?->post ?? [];
        $email = trim(is_string($post['email'] ?? null) ? $post['email'] : '');

        if (!RegisterCsrf::validate($this->kernel->session(), $post['csrf_token'] ?? null)) {
            return $this->renderRequestForm(403, 'error', 'Your session expired. Please try again.', [], $email);
        }

        // Same antispam contract as registration, at the same two decision
        // points: a drop verdict receives the uniform answer because a bot
        // must learn nothing from its attempts.
        $gate = pk_apply_filter('antispam.gate', ['verdict' => 'pass'], [
            'kernel' => $this->kernel,
            'form' => 'password-reset',
            'post' => $post,
        ]);
        if (($gate['verdict'] ?? 'pass') === 'drop') {
            return $this->uniformSuccess();
        }
        if (($gate['verdict'] ?? 'pass') !== 'pass') {
            return $this->renderRequestForm(
                (int)($gate['status'] ?? 403),
                'error',
                (string)($gate['message'] ?? 'The submission was rejected. Please try again.'),
                [],
                $email
            );
        }

        $ip = $this->kernel->clientIp();
        $throttle = $reset->throttle()->checkAndRecord($ip);
        if (($throttle['limited'] ?? false) === true) {
            return $this->renderRequestForm(429, 'error', 'Too many attempts. Please try again later.', [], $email, [
                'Retry-After' => (string)max(1, (int)($throttle['retry_after'] ?? 60)),
            ]);
        }

        $errors = $reset->validateRequest($email);
        $extension = pk_apply_filter('account.reset.validate', ['errors' => []], [
            'kernel' => $this->kernel,
            'request' => $request,
            'email' => $email,
            'raw_post' => $post,
        ]);
        foreach ((array)($extension['errors'] ?? []) as $field => $message) {
            if (is_string($message) && $message !== '') {
                $errors[is_string($field) ? $field : 'extension'] = $message;
            }
        }
        if ($errors !== []) {
            return $this->renderRequestForm(422, 'error', 'Please correct the highlighted fields and try again.', $errors, $email);
        }

        $screen = pk_apply_filter('antispam.screen', ['verdict' => 'pass'], [
            'kernel' => $this->kernel,
            'form' => 'password-reset',
            'post' => $post,
            'values' => ['email' => $email],
            'content_field' => 'email',
        ]);
        if (($screen['verdict'] ?? 'pass') === 'drop') {
            return $this->uniformSuccess();
        }
        if (($screen['verdict'] ?? 'pass') !== 'pass') {
            return $this->renderRequestForm(
                (int)($screen['status'] ?? 403),
                'error',
                (string)($screen['message'] ?? 'The submission was rejected. Please try again.'),
                [],
                $email
            );
        }

        // The existence-dependent work is silent by design; the answer is
        // the uniform success regardless of what it did.
        $reset->request($email, $ip);
        return $this->uniformSuccess();
    }

    private function confirm(): Response
    {
        $reset = PasswordReset::forKernel($this->kernel);
        if ($reset === null || !$this->enabled()) {
            return $this->renderUnavailable();
        }
        $method = $this->kernel->request()?->method ?? 'GET';

        if ($method === 'POST') {
            return $this->submitCompletion($reset);
        }

        $token = trim((string)($this->kernel->request()?->query['token'] ?? ''));
        // Peek, never consume: a mail scanner following this link must not
        // burn the owner's reset.
        if ($token === '' || $reset->tokens()->peek($token) === null) {
            return $this->renderPage('Reset link invalid', 'error', self::INVALID_LINK);
        }
        return $this->renderCompletionForm(200, '', '', [], $token);
    }

    private function submitCompletion(PasswordReset $reset): Response
    {
        $post = $this->kernel->request()?->post ?? [];
        $token = trim(is_string($post['token'] ?? null) ? $post['token'] : '');

        if (!RegisterCsrf::validate($this->kernel->session(), $post['csrf_token'] ?? null)) {
            return $this->renderCompletionForm(403, 'error', 'Your session expired. Please try again.', [], $token);
        }
        // A token that no longer peeks valid is dead before any work starts;
        // the identical failure notice covers invalid, expired, and replayed.
        if ($token === '' || $reset->tokens()->peek($token) === null) {
            return $this->renderPage('Reset link invalid', 'error', self::INVALID_LINK);
        }

        $password = is_string($post['password'] ?? null) ? $post['password'] : '';
        $confirm = is_string($post['confirm_password'] ?? null) ? $post['confirm_password'] : '';
        $errors = $reset->validatePassword($password, $confirm);

        // Extensions may reject the new credential — password quality or
        // breach screening live here. Their errors are input validation and
        // may surface; rejection must never burn the link.
        $extension = pk_apply_filter('account.reset.completion.validate', ['errors' => []], [
            'kernel' => $this->kernel,
            'request' => $this->kernel->request(),
            'raw_post' => $post,
        ]);
        foreach ((array)($extension['errors'] ?? []) as $field => $message) {
            if (is_string($message) && $message !== '') {
                $errors[is_string($field) ? $field : 'extension'] = $message;
            }
        }
        if ($errors !== []) {
            return $this->renderCompletionForm(422, 'error', 'Please correct the highlighted fields and try again.', $errors, $token);
        }

        if ($reset->complete($token, $password) === null) {
            return $this->renderPage('Reset link invalid', 'error', self::INVALID_LINK);
        }

        $loginUrl = $this->kernel->urlFor('login');
        return $this->renderPage(
            'Password updated',
            'success',
            'Your password has been updated. You can now sign in with your new password.',
            [['label' => 'Sign in', 'url' => $loginUrl]]
        );
    }

    private function uniformSuccess(): Response
    {
        RegisterFlash::set($this->kernel->session(), 'reset', 'success', self::UNIFORM_MESSAGE);
        return new Response('', 303, ['Location' => $this->kernel->urlFor('password-reset')] + $this->kernel->securityHeaders());
    }

    private function renderUnavailable(): Response
    {
        return $this->renderPage('Password reset unavailable', 'info', 'Password reset is not available on this site.');
    }

    private function renderRequestForm(int $status, string $noticeType, string $notice, array $errors, string $email, array $headers = []): Response
    {
        if (!$this->available()) {
            return $this->renderUnavailable();
        }
        $slots = $this->slots('account.reset.form');
        $content = $this->kernel->view()->renderPlugin('account', 'reset-request', [
            'notice' => $notice,
            'notice_type' => $noticeType,
            'errors' => $errors,
            'email' => $email,
            'csrf_token' => RegisterCsrf::token($this->kernel->session()),
            'extension_fields' => $slots['fields'],
            'extension_controls' => $slots['controls'],
            'extension_links' => $slots['links'],
            'url_for' => fn(string $path = ''): string => $this->kernel->urlFor($path),
        ]);
        $body = $this->kernel->view()->renderPartial('layouts/base', [
            'content' => $content,
            'title' => 'Reset password',
            'meta' => [
                'description' => 'Reset the password of your ' . (string)($this->kernel->site()['name'] ?? '') . ' account.',
                'robots' => 'noindex,nofollow',
            ],
        ]);
        return new Response($body, $status, $headers + $this->kernel->securityHeaders());
    }

    private function renderCompletionForm(int $status, string $noticeType, string $notice, array $errors, string $token, array $headers = []): Response
    {
        if (!$this->available()) {
            return $this->renderUnavailable();
        }
        $slots = $this->slots('account.reset.completion.form');
        $config = (array)$this->kernel->config()->get('account', []);
        $content = $this->kernel->view()->renderPlugin('account', 'reset-confirm', [
            'notice' => $notice,
            'notice_type' => $noticeType,
            'errors' => $errors,
            'token' => $token,
            'csrf_token' => RegisterCsrf::token($this->kernel->session()),
            'password_min_length' => max(1, (int)($config['password_min_length'] ?? 12)),
            'password_max_length' => max(1, (int)($config['password_max_length'] ?? 1024)),
            'extension_fields' => $slots['fields'],
            'extension_controls' => $slots['controls'],
            'extension_links' => $slots['links'],
            'url_for' => fn(string $path = ''): string => $this->kernel->urlFor($path),
        ]);
        $body = $this->kernel->view()->renderPartial('layouts/base', [
            'content' => $content,
            'title' => 'Choose a new password',
            'meta' => ['robots' => 'noindex,nofollow'],
        ]);
        return new Response($body, $status, $headers + $this->kernel->securityHeaders());
    }

    /**
     * Render the trusted extension slots for one form. Same contract as the
     * registration and login forms: fields and controls inside the form,
     * links outside it, output never escaped because only trusted plugins
     * can render it, submitted values offered back minus secrets.
     */
    private function slots(string $prefix): array
    {
        $request = $this->kernel->request();
        $slots = ['fields' => '', 'controls' => '', 'links' => ''];
        $formValues = is_array($request?->post) ? $request->post : [];
        unset($formValues['password'], $formValues['confirm_password'], $formValues['csrf_token'], $formValues['token']);
        $slotContext = [
            'kernel' => $this->kernel,
            'request' => $request,
            'form_values' => $formValues,
        ];
        foreach (array_keys($slots) as $slot) {
            $html = pk_apply_filter($prefix . '.' . $slot, '', $slotContext);
            $slots[$slot] = is_string($html) ? $html : '';
        }
        return $slots;
    }

    /** Render a standalone notice page for completion outcomes and unavailability. */
    private function renderPage(string $title, string $noticeType, string $message, array $links = []): Response
    {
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

    private function available(): bool
    {
        return $this->enabled() && PasswordReset::forKernel($this->kernel) !== null;
    }

    private function enabled(): bool
    {
        $config = (array)$this->kernel->config()->get('account', []);
        $reset = is_array($config['reset'] ?? null) ? $config['reset'] : [];
        return (bool)($reset['enabled'] ?? true);
    }
}
