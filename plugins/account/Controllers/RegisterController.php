<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Account\Controllers;

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Response;
use PageKitchen\Plugins\Account\Services\RegisterCsrf;
use PageKitchen\Plugins\Account\Services\RegisterFlash;
use PageKitchen\Plugins\Account\Services\Registration;

/**
 * Registration and email verification controller.
 *
 * The controller owns only transport flow: CSRF validation, input bounds,
 * throttling, post/redirect/get behavior, and the non-enumerating response.
 * Orchestration — the existence-dependent branches — lives in the
 * Registration service. The uniform success answer is the security
 * boundary of this feature: whatever the submission's email means to the
 * system, the visitor sees the same words, the same redirect, and the same
 * timing shape.
 *
 * Spam protection is not implemented here. The controller fires the
 * `antispam.*` contract at the same three decision points the contact form
 * uses and honors the verdicts, so protection comes from whatever
 * implements that contract; a `drop` verdict still receives the uniform
 * success answer because a bot must learn nothing from its attempts.
 */
final class RegisterController
{
    /** The one answer every accepted submission receives, verbatim. */
    private const UNIFORM_MESSAGE = 'If this address can be registered, a message with confirmation instructions is on its way to it. Please check your email.';

    public function __construct(private Kernel $kernel) {}

    public function handle(string $action): Response
    {
        if ($action === 'verify') {
            return $this->verify();
        }
        if ($action !== '') {
            return $this->kernel->notFoundResponse();
        }
        $method = $this->kernel->request()?->method ?? 'GET';
        return $method === 'POST' ? $this->submit() : $this->show();
    }

    private function show(): Response
    {
        $flash = RegisterFlash::consume($this->kernel->session(), 'register');
        return $this->renderForm(200, $flash['type'], $flash['message'], [], ['email' => '']);
    }

    private function submit(): Response
    {
        $registration = Registration::forKernel($this->kernel);
        if ($registration === null || !$this->enabled()) {
            return $this->renderUnavailable();
        }

        $request = $this->kernel->request();
        $post = $request?->post ?? [];
        $email = trim(is_string($post['email'] ?? null) ? $post['email'] : '');
        $values = ['email' => $email];

        if (!RegisterCsrf::validate($this->kernel->session(), $post['csrf_token'] ?? null)) {
            return $this->renderForm(403, 'error', 'Your session expired. Please try again.', [], $values);
        }

        // The pre-validation gate comes before anything is even looked at. A
        // `drop` verdict means a definite bot: pretend success and register
        // nothing, so the bot learns nothing.
        $gate = pk_apply_filter('antispam.gate', ['verdict' => 'pass'], [
            'kernel' => $this->kernel,
            'form' => 'register',
            'post' => $post,
        ]);
        if (($gate['verdict'] ?? 'pass') === 'drop') {
            return $this->uniformSuccess();
        }
        if (($gate['verdict'] ?? 'pass') !== 'pass') {
            return $this->renderForm(
                (int)($gate['status'] ?? 403),
                'error',
                (string)($gate['message'] ?? 'The submission was rejected. Please try again.'),
                [],
                $values
            );
        }

        // Throttling precedes validation work: the point of a cost is that
        // the attacker pays it regardless of how malformed the input is.
        $ip = $this->kernel->clientIp();
        $throttle = $registration->throttle()->checkAndRecord($ip);
        if (($throttle['limited'] ?? false) === true) {
            return $this->renderForm(429, 'error', 'Too many attempts. Please try again later.', [], $values, [
                'Retry-After' => (string)max(1, (int)($throttle['retry_after'] ?? 60)),
            ]);
        }

        $password = is_string($post['password'] ?? null) ? $post['password'] : '';
        $confirm = is_string($post['confirm_password'] ?? null) ? $post['confirm_password'] : '';
        $username = is_string($post['username'] ?? null) ? $post['username'] : '';
        $termsAccepted = ($post['terms_accepted'] ?? '') === '1';
        $values['username'] = strtolower(trim($username));
        $errors = $registration->validate($email, $password, $confirm, $username, $termsAccepted);

        // Extensions may add their own validation failures — product terms,
        // invite codes, extra profile fields. Their errors are input
        // validation, never existence disclosure, so they can surface.
        $extension = pk_apply_filter('account.register.validate', ['errors' => []], [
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
            return $this->renderForm(422, 'error', 'Please correct the highlighted fields and try again.', $errors, $values);
        }

        // Content screening runs after validation: scoring input that fails
        // validation anyway would be wasted work.
        $screen = pk_apply_filter('antispam.screen', ['verdict' => 'pass'], [
            'kernel' => $this->kernel,
            'form' => 'register',
            'post' => $post,
            'values' => $values,
            'content_field' => 'email',
        ]);
        if (($screen['verdict'] ?? 'pass') === 'drop') {
            return $this->uniformSuccess();
        }
        if (($screen['verdict'] ?? 'pass') !== 'pass') {
            return $this->renderForm(
                (int)($screen['status'] ?? 403),
                'error',
                (string)($screen['message'] ?? 'The submission was rejected. Please try again.'),
                [],
                $values
            );
        }

        // The existence-dependent work is silent by design; the answer is
        // the uniform success regardless of what it did.
        $registration->submit($email, $password, $ip, $username);
        return $this->uniformSuccess();
    }

    private function verify(): Response
    {
        $registration = Registration::forKernel($this->kernel);
        // Completion is deliberately independent of the enabled switch: it
        // gates new registrations, not proofs already issued. The token is
        // the authorization, and a pending account has no other activation
        // path — gating completion would brick it permanently and invisibly
        // the moment an operator toggles registration off.
        if ($registration === null) {
            return $this->renderUnavailable();
        }
        $token = trim((string)($this->kernel->request()?->query['token'] ?? ''));
        $account = $token !== '' ? $registration->verify($token) : null;
        if ($account === null) {
            return $this->renderPage('Verification link invalid', 'error', 'This confirmation link is invalid or has expired. Register again to receive a fresh one.');
        }
        $loginUrl = $this->kernel->urlFor('login');
        return $this->renderPage(
            'Email confirmed',
            'success',
            'Your email address is confirmed and your account is active. You can now sign in.',
            [['label' => 'Sign in', 'url' => $loginUrl]]
        );
    }

    private function uniformSuccess(): Response
    {
        RegisterFlash::set($this->kernel->session(), 'register', 'success', self::UNIFORM_MESSAGE);
        return new Response('', 303, ['Location' => $this->kernel->urlFor('register')] + $this->kernel->securityHeaders());
    }

    private function renderUnavailable(): Response
    {
        return $this->renderPage('Registration unavailable', 'info', 'Registration is not available on this site.');
    }

    private function renderForm(int $status, string $noticeType, string $notice, array $errors, array $values, array $headers = []): Response
    {
        if (!$this->enabled() || Registration::forKernel($this->kernel) === null) {
            return $this->renderUnavailable();
        }
        $request = $this->kernel->request();

        // Same trusted-slot design as the login form: input fields and
        // controls inside the form, links outside it, output never escaped
        // because only trusted plugins can render it. Submitted values are
        // offered back so extension fields re-populate — minus the password.
        $slots = ['fields' => '', 'controls' => '', 'links' => ''];
        $formValues = is_array($request?->post) ? $request->post : [];
        unset($formValues['password'], $formValues['confirm_password'], $formValues['csrf_token']);
        $slotContext = [
            'kernel' => $this->kernel,
            'request' => $request,
            'form_values' => $formValues,
            'email' => $values['email'],
        ];
        foreach (array_keys($slots) as $slot) {
            $html = pk_apply_filter('account.register.form.' . $slot, '', $slotContext);
            $slots[$slot] = is_string($html) ? $html : '';
        }

        $registration = Registration::forKernel($this->kernel);
        $accountConfig = (array)$this->kernel->config()->get('account', []);
        $registerConfig = is_array($accountConfig['register'] ?? null) ? $accountConfig['register'] : [];
        $content = $this->kernel->view()->renderPlugin('account', 'register', [
            'notice' => $notice,
            'notice_type' => $noticeType,
            'errors' => $errors,
            'email' => $values['email'],
            'username' => (string)($values['username'] ?? ''),
            'username_mode' => $registration?->usernameMode() ?? 'auto',
            'username_min_length' => max(1, (int)($registerConfig['username_min_length'] ?? 3)),
            'terms_url' => $registration?->termsUrl() ?? '',
            'csrf_token' => RegisterCsrf::token($this->kernel->session()),
            'password_min_length' => max(1, (int)($accountConfig['password_min_length'] ?? 12)),
            'password_max_length' => max(1, (int)($accountConfig['password_max_length'] ?? 1024)),
            'extension_fields' => $slots['fields'],
            'extension_controls' => $slots['controls'],
            'extension_links' => $slots['links'],
            'url_for' => fn(string $path = ''): string => $this->kernel->urlFor($path),
        ]);
        $body = $this->kernel->view()->renderPartial('layouts/base', [
            'content' => $content,
            'title' => 'Register',
            'meta' => [
                'description' => 'Create an account on ' . (string)($this->kernel->site()['name'] ?? 'this site') . '.',
                'robots' => 'noindex,nofollow',
            ],
        ]);
        return new Response($body, $status, $headers + $this->kernel->securityHeaders());
    }

    /** Render a standalone notice page for verification outcomes and unavailability. */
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

    private function enabled(): bool
    {
        $config = (array)$this->kernel->config()->get('account', []);
        $register = is_array($config['register'] ?? null) ? $config['register'] : [];
        return (bool)($register['enabled'] ?? true);
    }
}
