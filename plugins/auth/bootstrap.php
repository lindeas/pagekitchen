<?php
// SPDX-License-Identifier: GPL-2.0-or-later

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Request;
use PageKitchen\Core\Response;
use PageKitchen\Plugins\Auth\Controllers\AuthController;
use PageKitchen\Plugins\Auth\Services\AuthService;
use PageKitchen\Plugins\Auth\Services\RedirectTarget;

/**
 * Authentication plugin bootstrap.
 *
 * Registration only: no session starts, no credential file is read, and no
 * throttle storage is touched here. The plugin owns the public `login` and
 * `logout` routes plus the neutral service filters other features consume.
 *
 *   auth.user — filter: supplies the current public user array or null.
 *       value: user array or null, initially null
 *       context: kernel, request
 *
 *   auth.access — filter: refines authorization for a non-public plugin route.
 *       value: decision array with allowed, status, message, redirect, user
 *       context: kernel, request, access, plugin, prefix
 *
 *   auth.account.find / auth.account.find_id — filters: optionally supply an
 *       external account record before the configuration-backed directory is
 *       consulted. They are consumed by AuthService, not registered here.
 *
 *   auth.login.pre_auth / auth.login.approve — filters: reject or defer a
 *       password login. auth.login.success and auth.login.failure are action
 *       events emitted by AuthService. The full schemas live in this plugin's
 *       README because they are provider contracts rather than core hooks.
 *
 *   auth.login.form.fields / auth.login.form.controls / auth.login.form.links
 *       — filters: append trusted HTML to the login form slots. They are
 *       consumed by the controller, not registered here; the README documents
 *       placement, the form-values re-population contract, and the rule that
 *       slots never render on the authenticated session page.
 *
 *   auth.remember.store — filter: replace remember-me token storage. Consumed
 *       by RememberTokens, not registered here. auth.remember.theft is the
 *       action event fired when cloned-cookie detection revokes a chain. The
 *       README documents the chain model and the store contract.
 *
 *   auth.step_up.verify — filter: verify a non-password proof of fresh
 *       identity for sensitive operations. Consumed by the step-up contract
 *       in AuthService, not registered here; auth.step_up.success and
 *       auth.step_up.failure are the matching audit events. The README
 *       documents the recent-proof contract consumers share.
 *
 * Service filters registered here for sibling features such as the account
 * plugin's profile management. All per-kernel guarded like every filter in
 * this plugin:
 *
 *   auth.step_up.confirm — filter: confirm a fresh proof of identity.
 *       value: null; context: kernel, method, proof, ip.
 *       return: the confirmStepUp result array or the incoming null.
 *
 *   auth.step_up.recent — filter: the session's recent step-up stamp.
 *       value: null; context: kernel, max_age, methods.
 *
 *   auth.session.restamp — filter: adopt the new revocation fingerprint in
 *       the current session after its own credential change.
 *       value: null; context: kernel, account_id.
 *
 *   auth.remember.chains — filter: public-safe remember-chain rows for one
 *       account's security overview. value: null; context: kernel,
 *       account_id. return: ['available' => bool, 'chains' => rows,
 *       'presented' => ?selector] or the incoming null.
 *
 *   auth.remember.revoke — filter: revoke one chain, owner-scoped.
 *       value: null; context: kernel, account_id, selector.
 *       return: ['revoked' => bool].
 *
 *   auth.remember.revoke_others — filter: revoke every chain except the
 *       presented one. value: null; context: kernel, account_id.
 *       return: ['revoked' => ?int] — null when the store cannot list.
 */

// A reachable login flow needs a visible entry point by default. An empty
// configured label disables the entry for sites that place their own link.
// The entry is the site's single identity menu item: anonymous visitors get
// a login link, authenticated visitors see their display name — pointing at
// the account home when a plugin provides one through the neutral filter,
// or at the login path otherwise, whose session page is the fallback
// account menu. The engagement probe matters — resolving the user must
// never start a session for a cookieless anonymous visitor, or static
// rendering would pay a session file for every bot and first-time hit.
pk_register_filter('navigation.items', static function (array $items, array $context): array {
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('auth') !== true) {
        return $items;
    }
    $label = trim((string)$kernel->config()->get('auth.navigation_label', 'Log in'));
    if ($label === '') {
        return $items;
    }
    $user = AuthService::forKernel($kernel)->currentUserIfEngaged();
    $path = 'login';
    if (is_array($user)) {
        // The identity label is the display name, falling back to the
        // username exactly like the session page itself does — an account
        // without a display name must never render as "Log in" while signed in.
        $displayName = trim((string)($user['display_name'] ?? ''));
        if ($displayName === '') {
            $displayName = trim((string)($user['username'] ?? ''));
        }
        if ($displayName !== '') {
            $label = $displayName;
        }
        $home = AuthService::forKernel($kernel)->accountHomePath();
        if ($home !== '') {
            $path = $home;
        }
    }
    foreach ($items as $item) {
        if (is_array($item) && trim((string)($item['path'] ?? '')) === $path) {
            return $items;
        }
    }
    $items[] = ['label' => $label, 'path' => $path];
    return $items;
});

// The logout control as trusted markup for account-management features.
// Sign-out is a state-changing POST to this plugin's own route with this
// plugin's CSRF token, so consumers must never rebuild the form themselves:
// they embed what this filter renders. The control exists only for an
// engaged authenticated visitor — rendering it for anyone else would be a
// meaningless control, and minting the token would start a session for
// traffic that never had one.
pk_register_filter('auth.logout.form', static function (mixed $html, array $context): mixed {
    if (is_string($html) && $html !== '') {
        // Service-filter discipline like the sibling contracts: a prior
        // answer wins, because two providers cannot both own the control.
        return $html;
    }
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('auth') !== true) {
        return $html;
    }
    $service = AuthService::forKernel($kernel);
    if (!is_array($service->currentUserIfEngaged())) {
        return $html;
    }
    return $kernel->view()->renderPlugin('auth', 'logout-control', [
        'csrf_token' => $service->csrfToken(),
        'url_for' => fn(string $path = ''): string => $kernel->urlFor($path),
    ]);
});

pk_register_filter('assets.styles', static function (array $styles, array $context): array {
    $kernel = $context['kernel'] ?? null;
    if ($kernel instanceof Kernel && $kernel->plugins()?->isLoaded('auth') === true) {
        $styles[] = pk_plugin_asset_path('auth', 'assets/auth.css');
    }
    return $styles;
});

// The generic current-user contract. Registration is process-global in test
// and long-running processes, so the per-kernel plugin check is part of the
// security boundary rather than an optimization. Resolution is engagement-
// aware: a cookieless, sessionless request cannot carry authentication
// state, and probing must never create a garbage session file for one.
pk_register_filter('auth.user', static function (mixed $user, array $context): mixed {
    if (is_array($user)) {
        return $user;
    }
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('auth') !== true) {
        return $user;
    }
    return AuthService::forKernel($kernel)->currentUserIfEngaged();
});

// The auth plugin implements the neutral role and login-refinement portion of
// core route access. Core performs the basic authenticated/unauthenticated
// decision without knowing this plugin exists; this filter only refines it.
pk_register_filter('auth.access', static function (mixed $decision, array $context): mixed {
    if (!is_array($decision)) {
        return $decision;
    }
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('auth') !== true) {
        return $decision;
    }
    $access = $context['access'] ?? 'authenticated';
    $user = is_array($decision['user'] ?? null) ? $decision['user'] : null;

    if ($user === null) {
        $decision['allowed'] = false;
        $request = $context['request'] ?? null;
        $redirectsForMethod = !is_object($request) || !isset($request->method) || in_array($request->method, ['GET', 'HEAD'], true);
        $useRedirect = !is_array($access) || ($access['redirect'] ?? true) !== false;
        if ($redirectsForMethod && $useRedirect) {
            $target = $request instanceof Request ? RedirectTarget::capture($request) : '';
            $location = $kernel->urlFor('login');
            if ($target !== '') {
                $location .= (str_contains($location, '?') ? '&' : '?') . 'redirect=' . rawurlencode($target);
            }
            $decision['redirect'] = $location;
        }
        return $decision;
    }

    $requiredRoles = [];
    if (is_array($access)) {
        $configuredRoles = is_array($access['roles'] ?? null) ? $access['roles'] : [];
        if (is_string($access['role'] ?? null)) {
            $configuredRoles[] = $access['role'];
        }
        foreach ($configuredRoles as $role) {
            $role = trim((string)$role);
            if ($role !== '') {
                $requiredRoles[] = $role;
            }
        }
    }
    if ($requiredRoles !== [] && array_intersect($requiredRoles, (array)($user['roles'] ?? [])) === []) {
        $decision['allowed'] = false;
        $decision['status'] = 403;
        $decision['message'] = 'Forbidden';
        $decision['redirect'] = '';
    }
    return $decision;
});

// The step-up and session services as neutral filters, so sibling features
// never reference this plugin's classes. Same per-kernel guard as auth.user:
// registration is process-global, and a kernel where this plugin is not
// loaded must see the pass-through default.
pk_register_filter('auth.step_up.confirm', static function (mixed $value, array $context): mixed {
    if (is_array($value)) {
        return $value;
    }
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('auth') !== true) {
        return $value;
    }
    $method = is_string($context['method'] ?? null) ? $context['method'] : '';
    $proof = is_array($context['proof'] ?? null) ? $context['proof'] : [];
    $ip = is_string($context['ip'] ?? null) ? $context['ip'] : '';
    return AuthService::forKernel($kernel)->confirmStepUp($method, $proof, $ip);
});

pk_register_filter('auth.step_up.recent', static function (mixed $value, array $context): mixed {
    if (is_array($value)) {
        return $value;
    }
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('auth') !== true) {
        return $value;
    }
    $maxAge = is_numeric($context['max_age'] ?? null) ? (int)$context['max_age'] : 0;
    $methods = is_array($context['methods'] ?? null) ? $context['methods'] : [];
    return AuthService::forKernel($kernel)->recentStepUp($maxAge, $methods);
});

pk_register_filter('auth.session.restamp', static function (mixed $value, array $context): mixed {
    if (is_array($value)) {
        return $value;
    }
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('auth') !== true) {
        return $value;
    }
    $accountId = is_string($context['account_id'] ?? null) ? $context['account_id'] : '';
    return AuthService::forKernel($kernel)->restampSession($accountId);
});

// Deferred-login completion and session termination for loosely coupled
// plugins. establish is the filter form of the documented service completion
// point: a reactivation or verification flow finishes its own server-side
// pending state and then asks the authentication layer to create the session,
// because only this plugin may rotate the session id and stamp the
// fingerprint. end terminates the current authentication exactly like the
// logout control does; lifecycle operations consume it after deactivation or
// deletion because a session must not outlive the account state that
// invalidates it.
pk_register_filter('auth.session.establish', static function (mixed $value, array $context): mixed {
    if (is_array($value)) {
        return $value;
    }
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('auth') !== true) {
        return $value;
    }
    $accountId = is_string($context['account_id'] ?? null) ? $context['account_id'] : '';
    $rememberMe = (bool)($context['remember_me'] ?? false);
    $source = is_string($context['source'] ?? null) && trim((string)$context['source']) !== ''
        ? trim((string)$context['source'])
        : 'extension';
    $ip = is_string($context['ip'] ?? null) ? $context['ip'] : '';
    return AuthService::forKernel($kernel)->establishSession($accountId, $rememberMe, $source, [
        'kernel' => $kernel,
        'ip' => $ip,
    ]);
});

pk_register_filter('auth.session.end', static function (mixed $value, array $context): mixed {
    if ($value === true) {
        return $value;
    }
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('auth') !== true) {
        return $value;
    }
    AuthService::forKernel($kernel)->logout();
    return true;
});

// Remember-chain introspection and revocation for security overviews. The
// service strips secrets before anything crosses the filter boundary, and
// revocation is owner-scoped inside the service: a caller can never touch
// another account's chains, whatever selector it passes.
pk_register_filter('auth.remember.chains', static function (mixed $value, array $context): mixed {
    if (is_array($value)) {
        return $value;
    }
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('auth') !== true) {
        return $value;
    }
    $accountId = is_string($context['account_id'] ?? null) ? $context['account_id'] : '';
    $tokens = \PageKitchen\Plugins\Auth\Services\RememberTokens::forKernel($kernel);
    $chains = $tokens->chainsForAccount($accountId);
    return [
        'available' => $chains !== null,
        'chains' => $chains ?? [],
        'presented' => $tokens->presentedSelector(),
    ];
});

pk_register_filter('auth.remember.revoke', static function (mixed $value, array $context): mixed {
    if (is_array($value)) {
        return $value;
    }
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('auth') !== true) {
        return $value;
    }
    $accountId = is_string($context['account_id'] ?? null) ? $context['account_id'] : '';
    $selector = is_string($context['selector'] ?? null) ? $context['selector'] : '';
    return ['revoked' => \PageKitchen\Plugins\Auth\Services\RememberTokens::forKernel($kernel)->revokeChain($accountId, $selector)];
});

pk_register_filter('auth.remember.revoke_others', static function (mixed $value, array $context): mixed {
    if (is_array($value)) {
        return $value;
    }
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('auth') !== true) {
        return $value;
    }
    $accountId = is_string($context['account_id'] ?? null) ? $context['account_id'] : '';
    $tokens = \PageKitchen\Plugins\Auth\Services\RememberTokens::forKernel($kernel);
    return ['revoked' => $tokens->revokeOthersForAccount($accountId, (string)($tokens->presentedSelector() ?? ''))];
});

pk_register_plugin_route('auth', 'login', [
    'methods' => ['GET', 'POST'],
    'dispatcher' => static function (string $action, array $context): Response {
        $kernel = $context['kernel'] ?? null;
        if (!$kernel instanceof Kernel) {
            return new Response('Authentication context is unavailable', 500);
        }
        return (new AuthController($kernel))->login($action);
    },
]);

// Logout changes state and is therefore POST-only. GET receives the core 405.
pk_register_plugin_route('auth', 'logout', [
    'methods' => ['POST'],
    'dispatcher' => static function (string $action, array $context): Response {
        $kernel = $context['kernel'] ?? null;
        if (!$kernel instanceof Kernel) {
            return new Response('Authentication context is unavailable', 500);
        }
        return (new AuthController($kernel))->logout($action);
    },
]);
