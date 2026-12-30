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
 */

// A reachable login flow needs a visible entry point by default. An empty
// configured label disables the entry for sites that place their own link.
// Authenticated visitors see their display name instead: the same login path
// then renders the session page with the logout control, so the item doubles
// as the account menu until a dedicated account plugin exists. The engagement
// probe matters — resolving the user must never start a session for a
// cookieless anonymous visitor, or static rendering would pay a session file
// for every bot and first-time hit.
pk_register_filter('navigation.items', static function (array $items, array $context): array {
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('auth') !== true) {
        return $items;
    }
    $label = trim((string)$kernel->config()->get('auth.navigation_label', 'Log in'));
    if ($label === '') {
        return $items;
    }
    foreach ($items as $item) {
        if (is_array($item) && trim((string)($item['path'] ?? '')) === 'login') {
            return $items;
        }
    }
    $user = AuthService::forKernel($kernel)->currentUserIfEngaged();
    if (is_array($user)) {
        $displayName = trim((string)($user['display_name'] ?? ''));
        if ($displayName !== '') {
            $label = $displayName;
        }
    }
    $items[] = ['label' => $label, 'path' => 'login'];
    return $items;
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
