<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Auth\Controllers;

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Response;
use PageKitchen\Plugins\Auth\Services\AuthService;
use PageKitchen\Core\RedirectTarget;
use PageKitchen\Plugins\Auth\Services\RememberTokens;

/**
 * Login and logout controller for the optional authentication plugin.
 *
 * The controller owns only transport flow: CSRF validation, input bounds,
 * post/redirect/get behavior, and safe internal redirect targets. Credential
 * verification, throttling, sessions, and account lookup stay in services so
 * administrative and command-line consumers can use the same boundaries.
 */
final class AuthController
{
    public function __construct(private Kernel $kernel) {}

    public function login(string $action): Response
    {
        if ($action !== '') {
            return $this->kernel->notFoundResponse();
        }
        $service = AuthService::forKernel($this->kernel);
        $request = $this->kernel->request();
        $method = $request?->method ?? 'GET';
        $user = $service->currentUser();
        if ($method !== 'POST') {
            // The bare session page exists only as the fallback account menu.
            // When a plugin provides a real account home, an authenticated
            // visitor asking for the login page belongs there instead — the
            // same way most platforms behave. The home answer is already
            // validated down to a safe internal path by the service.
            if ($user !== null) {
                $home = $service->accountHomePath();
                if ($home !== '') {
                    return new Response('', 303, ['Location' => $this->kernel->urlFor($home)] + $this->kernel->securityHeaders());
                }
            }
            return $this->renderLogin($service, $user);
        }

        $post = $request?->post ?? [];
        if (!$service->validateCsrf($post['csrf_token'] ?? null)) {
            return $this->renderLogin($service, $user, 403, 'Your login session expired. Please try again.');
        }

        $username = trim(is_string($post['username'] ?? null) ? $post['username'] : '');
        $password = is_string($post['password'] ?? null) ? $post['password'] : '';
        $rememberMe = !empty($post['remember_me']);
        if ($username === '' || strlen($username) > 190 || $password === '' || strlen($password) > 1024) {
            return $this->renderLogin($service, $user, 422, 'Enter a valid username and password.', $username);
        }

        // Throttle keys resolve through the kernel so a reverse proxy cannot
        // collapse every visitor into one budget and no client can rotate a
        // spoofed forwarded header to escape its own.
        $ip = $this->kernel->clientIp();
        $result = $service->attempt($username, $password, $rememberMe, $ip, [
            'request' => $request,
            'raw_post' => $post,
        ]);
        $status = (string)($result['status'] ?? 'failed');
        if ($status === 'success') {
            $user = is_array($result['user'] ?? null) ? $result['user'] : null;
            $target = RedirectTarget::sanitize($post['redirect'] ?? $request?->query['redirect'] ?? '', ['login', 'logout']);
            $location = RedirectTarget::url($this->kernel, $target);
            $location = pk_apply_filter('auth.login.redirect', $location, [
                'kernel' => $this->kernel,
                'request' => $request,
                'user' => $user,
                'target_path' => (string)$target['path'],
                'target' => $target,
            ]);
            if (!is_string($location) || $location === '') {
                $location = $this->kernel->urlFor('');
            }
            return new Response('', 303, ['Location' => $location] + $this->kernel->securityHeaders());
        }

        if ($status === 'rejected' && trim((string)($result['redirect'] ?? '')) !== '') {
            // Deferred approval flows such as two-factor verification return an
            // internal application path. External URLs are not accepted here,
            // which keeps this extension point from becoming an open redirect.
            $approvalTarget = RedirectTarget::sanitize($result['redirect'], ['login', 'logout']);
            if (($approvalTarget['path'] ?? '') !== '') {
                return new Response('', 303, ['Location' => RedirectTarget::url($this->kernel, $approvalTarget)] + $this->kernel->securityHeaders());
            }
        }

        $message = (string)($result['message'] ?? 'The username or password is incorrect.');
        if ($status === 'throttled') {
            return $this->renderLogin($service, $user, 429, $message, $username, [
                'Retry-After' => (string)max(1, (int)($result['retry_after'] ?? 60)),
            ]);
        }
        return $this->renderLogin($service, $user, 403, $message, $username);
    }

    public function logout(string $action): Response
    {
        if ($action !== '') {
            return $this->kernel->notFoundResponse();
        }
        $service = AuthService::forKernel($this->kernel);
        $request = $this->kernel->request();
        $post = $request?->post ?? [];
        if (!$service->validateCsrf($post['csrf_token'] ?? null)) {
            return new Response('Forbidden', 403, $this->kernel->securityHeaders());
        }
        $user = $service->currentUser();
        $service->logout();
        pk_do_hook('auth.logout', [
            'kernel' => $this->kernel,
            'request' => $request,
            'user' => $user,
        ]);
        return new Response('', 303, ['Location' => $this->kernel->urlFor('')] + $this->kernel->securityHeaders());
    }

    private function renderLogin(AuthService $service, ?array $user, int $status = 200, string $notice = '', string $username = '', array $headers = []): Response
    {
        $request = $this->kernel->request();
        $redirectCandidate = $request?->query['redirect'] ?? $request?->post['redirect'] ?? '';
        $redirect = RedirectTarget::toString(RedirectTarget::sanitize($redirectCandidate, ['login', 'logout']));

        // Extension slots exist only on the credential form, never on the
        // authenticated session page. Submitted values are offered back so
        // extension fields re-populate after a failed attempt — minus the
        // password, which is never re-rendered, and the CSRF token, which is
        // re-generated per response and worthless to a re-populating field.
        $slots = ['fields' => '', 'controls' => '', 'links' => ''];
        if ($user === null) {
            $formValues = is_array($request?->post) ? $request->post : [];
            unset($formValues['password'], $formValues['csrf_token']);
            $slotContext = [
                'kernel' => $this->kernel,
                'request' => $request,
                'form_values' => $formValues,
                'username' => $username,
            ];
            foreach (array_keys($slots) as $slot) {
                $html = pk_apply_filter('auth.login.form.' . $slot, '', $slotContext);
                $slots[$slot] = is_string($html) ? $html : '';
            }
        }

        // The captcha widget is not an always-on extension slot: the decision
        // to demand the proof belongs to this plugin because only the login
        // throttle knows the address's recent failure count. The providing
        // plugin owns only the markup; with none listening, the filter passes
        // its empty default through and the form renders exactly as before.
        $captchaWidget = '';
        if ($user === null && $service->captchaRequiredForRender($this->kernel->clientIp())) {
            $widget = pk_apply_filter('auth.login.captcha_widget', '', [
                'kernel' => $this->kernel,
                'request' => $request,
            ]);
            $captchaWidget = is_string($widget) ? $widget : '';
        }

        $logoutControl = '';
        if ($user !== null) {
            $logoutControl = $this->kernel->view()->renderPlugin('auth', 'logout-control', [
                'csrf_token' => $service->csrfToken(),
                'url_for' => fn(string $path = ''): string => $this->kernel->urlFor($path),
            ]);
        }
        $content = $this->kernel->view()->renderPlugin('auth', 'login', [
            'user' => $user,
            'logout_control' => $logoutControl,
            'notice' => $notice,
            'notice_type' => $status >= 400 ? 'error' : 'info',
            'username' => $username,
            'csrf_token' => $service->csrfToken(),
            'redirect' => $redirect,
            'remember_enabled' => RememberTokens::forKernel($this->kernel)->enabled(),
            'extension_fields' => $slots['fields'],
            'extension_controls' => $slots['controls'],
            'extension_links' => $slots['links'],
            'captcha_widget' => $captchaWidget,
            'url_for' => fn(string $path = ''): string => $this->kernel->urlFor($path),
        ]);
        $body = $this->kernel->view()->renderPartial('layouts/base', [
            'content' => $content,
            'title' => 'Log in',
            'meta' => [
                'description' => 'Log in to ' . (string)($this->kernel->site()['name'] ?? 'this site') . '.',
                'robots' => 'noindex,nofollow',
            ],
        ]);
        return new Response($body, $status, $headers + $this->kernel->securityHeaders());
    }
}
