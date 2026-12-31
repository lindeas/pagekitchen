<?php
// SPDX-License-Identifier: GPL-2.0-or-later

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Response;
use PageKitchen\Plugins\Account\Controllers\RegisterController;

/**
 * Account plugin bootstrap.
 *
 * Registration only: no session starts, no database connection opens, and no
 * token storage is touched here. The plugin owns the public self-service
 * account lifecycle — this iteration implements registration with email
 * verification; password reset, profile management, and account lifecycle
 * join the same plugin as their own iterations.
 *
 * The plugin consumes contracts rather than coupling to siblings:
 *
 *   users.account.find_email / users.account.find / users.account.find_id —
 *       provider lookups, never direct class references. When no provider
 *       answers, registration skips cleanly with an unavailable notice.
 *
 *   users.account.create / users.account.set_password / users.account.set_active
 *       — provider mutations. Accounts are created inactive and activate
 *       only through the single-use verification link.
 *
 *   email.send — the neutral delivery contract. Verification and notice
 *       mail are invisible infrastructure: delivery failure never changes
 *       the visitor answer.
 *
 *   antispam.gate / antispam.screen — the optional protection contract,
 *       same three decision points as the contact form. Nothing listening
 *       means the form works with only its own throttle.
 *
 * Hooks this plugin fires for extensions:
 *
 *   account.register.validate — filter: add extension validation errors.
 *       value: ['errors' => []]; context: kernel, request, email, raw_post.
 *       Errors are input validation, so they may surface — they must never
 *       reveal account existence.
 *
 *   account.register.form.fields / account.register.form.controls /
 *   account.register.form.links — filters: append trusted HTML to the form
 *       slots, mirroring the login form contract: fields and controls inside
 *       the form, links outside it. Form-values re-population works the same
 *       way, minus the passwords and the CSRF token.
 *
 *   account.register.success — action: a new inactive account was created.
 *       context: kernel, account_id, username, email
 *
 *   account.register.verified — action: an email verification completed and
 *       the account activated. context: kernel, account_id, email
 */

// A reachable registration form needs a visible entry point by default. An
// empty configured label disables the entry, and an entry already present —
// anything pointing at the register path — is never duplicated. The entry
// hides itself for authenticated visitors: they have no use for it, and the
// engagement-aware probe never starts a session for anonymous traffic.
pk_register_filter('navigation.items', static function (array $items, array $context): array {
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('account') !== true) {
        return $items;
    }
    $config = (array)$kernel->config()->get('account', []);
    $register = is_array($config['register'] ?? null) ? $config['register'] : [];
    if ((bool)($register['enabled'] ?? true) !== true) {
        return $items;
    }
    $label = trim((string)($register['navigation_label'] ?? 'Register'));
    if ($label === '') {
        return $items;
    }
    foreach ($items as $item) {
        if (is_array($item) && trim((string)($item['path'] ?? '')) === 'register') {
            return $items;
        }
    }
    // Authenticated visitors do not need a registration entry. The probe
    // rides the neutral current-user contract, which never starts a session
    // for a visitor who is not already engaged with one.
    $user = pk_apply_filter('auth.user', null, ['kernel' => $kernel, 'request' => $context['request'] ?? null]);
    if (is_array($user)) {
        return $items;
    }
    $items[] = ['label' => $label, 'path' => 'register'];
    return $items;
});

pk_register_plugin_route('account', 'register', [
    'methods' => ['GET', 'POST'],
    'access' => 'public',
    'dispatcher' => static function (string $action, array $context): Response {
        $kernel = $context['kernel'] ?? null;
        if (!$kernel instanceof Kernel) {
            return new Response('Account plugin context is unavailable', 500);
        }
        return (new RegisterController($kernel))->handle($action);
    },
]);
