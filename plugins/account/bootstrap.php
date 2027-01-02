<?php
// SPDX-License-Identifier: GPL-2.0-or-later

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Response;
use PageKitchen\Plugins\Account\Controllers\RegisterController;
use PageKitchen\Plugins\Account\Controllers\ResetController;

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
 *
 *   account.reset.validate — filter: add extension validation errors to the
 *       reset request. value: ['errors' => []]; context: kernel, request,
 *       email, raw_post.
 *
 *   account.reset.completion.validate — filter: reject the new credential
 *       (password quality, breach screening). Errors are input validation;
 *       rejection never burns the reset link.
 *
 *   account.reset.form.fields / account.reset.form.controls /
 *   account.reset.form.links — filters: trusted HTML slots on the reset
 *       request form. account.reset.completion.form.fields / .controls /
 *       .links are the completion form equivalents.
 *
 *   account.reset.requested — action: a reset mail went out for an
 *       established account. context: kernel, account_id, email
 *
 *   account.reset.success — action: a reset completed and the credential
 *       changed. context: kernel, account_id, email. Sessions and remember
 *       chains revoke passively through the authentication fingerprint.
 *
 * Profile and security management (the authenticated flows):
 *
 *   account.overview.sections — filter: append extension sections to the
 *       account overview. value: list of ['id' => slug, 'title' => string,
 *       'html' => trusted markup]; context: kernel, request, user. This is
 *       the slot where authentication extensions render two-factor and
 *       passkey management; their operations live on their own routes.
 *
 *   account.profile.validate — filter: add validation errors to the
 *       display-name update. value: ['errors' => []]; context: kernel,
 *       request, user, raw_post.
 *
 *   account.password.validate — filter: reject the new credential
 *       (password quality, breach screening). Same shape; rejection never
 *       consumes the identity proof.
 *
 *   account.email_change.validate — filter: reject the requested new
 *       address. Same shape.
 *
 *   account.profile.updated — action: the display name changed.
 *       context: kernel, account_id
 *
 *   account.password.changed — action: the credential changed through the
 *       authenticated flow. context: kernel, account_id. Other sessions
 *       and all remember chains revoke passively; the acting session is
 *       restamped.
 *
 *   account.email_change.requested — action: a verification link went to
 *       the new address. context: kernel, account_id
 *
 *   account.email_change.completed — action: the address changed.
 *       context: kernel, account_id
 *
 *   account.sessions.revoked — action: remember chains were revoked.
 *       context: kernel, account_id, scope ('single' or 'others')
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

pk_register_plugin_route('account', 'password-reset', [
    'methods' => ['GET', 'POST'],
    'access' => 'public',
    'dispatcher' => static function (string $action, array $context): Response {
        $kernel = $context['kernel'] ?? null;
        if (!$kernel instanceof Kernel) {
            return new Response('Account plugin context is unavailable', 500);
        }
        return (new ResetController($kernel))->handle($action);
    },
]);

// The authenticated profile and security hub. Access is authenticated, so
// core redirects anonymous visitors to sign in before the controller ever
// runs; the email-change completion shares the prefix because the change
// was authorized by the authenticated session at request time — completing
// it is bound to that same account, which makes a leaked link useless in
// anyone else's session.
pk_register_plugin_route('account', 'account', [
    'methods' => ['GET', 'POST'],
    'access' => 'authenticated',
    'dispatcher' => static function (string $action, array $context): Response {
        $kernel = $context['kernel'] ?? null;
        if (!$kernel instanceof Kernel) {
            return new Response('Account plugin context is unavailable', 500);
        }
        return (new \PageKitchen\Plugins\Account\Controllers\ProfileController($kernel))->handle($action);
    },
]);

// The reactivation confirmation is public because the visitor holding it is
// not authenticated yet — the deferred login is precisely not a session.
// Access control is the server-side pending state inside the controller.
pk_register_plugin_route('account', 'reactivate', [
    'methods' => ['GET', 'POST'],
    'access' => 'public',
    'dispatcher' => static function (string $action, array $context): Response {
        $kernel = $context['kernel'] ?? null;
        if (!$kernel instanceof Kernel) {
            return new Response('Account plugin context is unavailable', 500);
        }
        return (new \PageKitchen\Plugins\Account\Controllers\ReactivateController($kernel))->handle($action);
    },
]);

// The deactivated-account half of the approval chain. A correct password on
// a deactivated account reaches this filter seeded rejected; supplying the
// reactivation redirect turns the failure into a deferred flow. The pending
// state is written here, server-side and session-bound, because the client
// must never carry the proof that the password already matched. An inactive
// account without this answer simply fails its sign-in exactly like a wrong
// password, and an active account is none of this listener's business.
pk_register_filter('auth.login.approve', static function (mixed $approval, array $context): mixed {
    if (!is_array($approval)) {
        return $approval;
    }
    $account = is_array($context['account'] ?? null) ? $context['account'] : [];
    if (($account['active'] ?? true) !== false) {
        return $approval;
    }
    // A redirect another listener already supplied wins: two deferred flows
    // cannot both own the same login, and the first claim stands.
    if (trim((string)($approval['redirect'] ?? '')) !== '') {
        return $approval;
    }
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('account') !== true) {
        return $approval;
    }
    $lifecycle = \PageKitchen\Plugins\Account\Services\Lifecycle::forKernel($kernel);
    $accountId = is_string($account['id'] ?? null) ? $account['id'] : '';
    // Inactive alone is never enough: never-verified registrations and
    // operator suspensions are inactive too, and offering them self-service
    // reactivation would defeat verification and suspension alike. Only a
    // genuinely self-deactivated account — one whose newest lifecycle event
    // is its deactivation — earns the confirmation offer.
    if ($lifecycle === null || $accountId === '' || !$lifecycle->isDeactivated($accountId)) {
        return $approval;
    }
    $config = (array)$kernel->config()->get('account', []);
    $lifecycleConfig = is_array($config['lifecycle'] ?? null) ? $config['lifecycle'] : [];
    if ((bool)($lifecycleConfig['enabled'] ?? true) !== true) {
        return $approval;
    }
    $lifecycle->storePendingReactivation($accountId, (bool)($context['remember_me'] ?? false));
    $approval['redirect'] = 'reactivate';
    return $approval;
});

// The overview is the authenticated account home, and the authentication
// layer owns the site's single identity menu entry: it points here when this
// filter answers. The answer is conditional on the service probe, never just
// on the plugin being enabled — a mid-migration or provider-less deployment
// must fall back to the classic session page rather than redirecting every
// authenticated visitor into the unavailable notice, which would strand them
// without even the logout control. An answer another plugin already gave is
// passed through untouched: two account homes cannot both win, and the first
// registered provider keeps its claim.
pk_register_filter('auth.account_home.path', static function (mixed $path, array $context): mixed {
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('account') !== true) {
        return $path;
    }
    if (is_string($path) && trim($path) !== '') {
        return $path;
    }
    $config = (array)$kernel->config()->get('account', []);
    $profile = is_array($config['profile'] ?? null) ? $config['profile'] : [];
    if ((bool)($profile['enabled'] ?? true) !== true) {
        return $path;
    }
    if (\PageKitchen\Plugins\Account\Services\Profile::forKernel($kernel) === null) {
        return $path;
    }
    return 'account';
});

// The recovery entry point belongs on the login page, which is where a
// locked-out visitor looks for it. The login form's documented link slot
// carries it: trusted plugin markup, outside the form, never rendered on
// the authenticated session page — exactly the visibility rule recovery
// needs, since a signed-in visitor has no use for a reset link.
pk_register_filter('auth.login.form.links', static function (string $html, array $context): string {
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('account') !== true) {
        return $html;
    }
    $config = (array)$kernel->config()->get('account', []);
    $reset = is_array($config['reset'] ?? null) ? $config['reset'] : [];
    if ((bool)($reset['enabled'] ?? true) !== true) {
        return $html;
    }
    $url = htmlspecialchars($kernel->urlFor('password-reset'), ENT_QUOTES, 'UTF-8');
    return $html . '<p class="account-recovery-link"><a href="' . $url . '">Forgot your password?</a></p>';
});
