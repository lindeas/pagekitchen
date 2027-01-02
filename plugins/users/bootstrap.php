<?php
// SPDX-License-Identifier: GPL-2.0-or-later

use PageKitchen\Core\Kernel;
use PageKitchen\Plugins\Users\Services\UserRememberStore;
use PageKitchen\Plugins\Users\Services\UsersException;
use PageKitchen\Plugins\Users\Services\UserStore;

/**
 * Users plugin bootstrap.
 *
 * Registration only: no database connection is opened here. The plugin owns
 * the mutable-account store and exposes it through two kinds of contracts:
 *
 * Authentication-provider filters consumed by the auth plugin:
 *
 *   auth.account.find — filter: supply an account by username.
 *       value: null or a previous provider's account array
 *       context: kernel, username
 *       return: raw account array (id, username, password_hash, active,
 *       roles, display_name, data) or the incoming value when unknown
 *
 *   auth.account.find_id — filter: same, keyed by stable account id.
 *
 *   auth.remember.store — filter: replace remember-me token storage with the
 *       database-backed implementation. Chains then live in the same backup,
 *       pruning, and operational boundary as the accounts they belong to.
 *       When no database connection resolves, the incoming file-backed
 *       default passes through unchanged.
 *
 * Account-management service filters consumed by sibling features such as
 * registration, profile, or administration plugins. None of them exposes
 * secrets: every account that crosses these boundaries passes through
 * UserStore::publicAccount first.
 *
 *   users.account.find / users.account.find_id / users.account.find_email —
 *       filters: public-safe account lookup by username, id, or email;
 *       context carries username, id, or email.
 *
 *   users.account.create — filter: create an account.
 *       value: null
 *       context: kernel plus the create input (username, password_hash,
 *       email, display_name, roles, active)
 *       return: ['ok' => bool, 'error' => ?string, 'account' => public array|null]
 *
 *   users.account.update_profile / users.account.set_password /
 *   users.account.set_active / users.account.set_roles / users.account.delete —
 *       filters: mutate one account. Context carries id plus the mutation
 *       fields; the result has the same ok/error/account shape. delete is the
 *       one-way erasure: it anonymizes the row in place and never returns the
 *       mutated account.
 *
 *   users.account.list — filter: public-safe account list.
 *       context: kernel, optional limit and offset
 *       return: ['accounts' => list, 'count' => int]
 *
 * The per-kernel plugin check inside every filter is part of the isolation
 * boundary: hook registration is process-global, so a kernel where this
 * plugin is not loaded must see the pass-through default even in a process
 * that previously booted one where it was.
 */

/**
 * Shared guard and store resolution for every filter below. Returns null
 * when this kernel may not use the provider, which maps every filter to its
 * pass-through default.
 */
function pk_users_store_for(array $context): ?UserStore
{
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('users') !== true) {
        return null;
    }
    return UserStore::forKernel($kernel);
}

/** Uniform result shape for the mutating service filters. */
function pk_users_result(callable $operation): array
{
    try {
        $account = $operation();
        return ['ok' => true, 'error' => null, 'account' => is_array($account) ? UserStore::publicAccount($account) : null];
    } catch (UsersException $e) {
        return ['ok' => false, 'error' => $e->errorCode(), 'account' => null];
    }
}

pk_register_filter('auth.account.find', static function (mixed $value, array $context): mixed {
    if (is_array($value)) {
        return $value;
    }
    $store = pk_users_store_for($context);
    $username = trim((string)($context['username'] ?? ''));
    if ($store === null || $username === '') {
        return $value;
    }
    return $store->findByUsername($username) ?? $value;
});

pk_register_filter('auth.account.find_id', static function (mixed $value, array $context): mixed {
    if (is_array($value)) {
        return $value;
    }
    $store = pk_users_store_for($context);
    $id = trim((string)($context['id'] ?? ''));
    if ($store === null || $id === '') {
        return $value;
    }
    return $store->findById($id) ?? $value;
});

// Remember-me chains belong with the accounts they authenticate: one backup
// boundary, one pruning story, and the compare-and-swap rotation atomicity a
// database gives for free. The swap happens only when a connection actually
// resolves; otherwise the file-backed default keeps serving because a chain
// store split across two backends is still better than none.
pk_register_filter('auth.remember.store', static function (mixed $value, array $context): mixed {
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('users') !== true) {
        return $value;
    }
    $store = UserRememberStore::forKernel($kernel);
    return $store ?? $value;
});

pk_register_filter('users.account.find', static function (mixed $value, array $context): mixed {
    if (is_array($value)) {
        return $value;
    }
    $store = pk_users_store_for($context);
    $username = trim((string)($context['username'] ?? ''));
    if ($store === null || $username === '') {
        return $value;
    }
    $account = $store->findByUsername($username);
    return $account !== null ? UserStore::publicAccount($account) : $value;
});

pk_register_filter('users.account.find_id', static function (mixed $value, array $context): mixed {
    if (is_array($value)) {
        return $value;
    }
    $store = pk_users_store_for($context);
    $id = trim((string)($context['id'] ?? ''));
    if ($store === null || $id === '') {
        return $value;
    }
    $account = $store->findById($id);
    return $account !== null ? UserStore::publicAccount($account) : $value;
});

// Email is unique per account, so email-first flows such as registration
// need the same lookup keyed by address rather than username.
pk_register_filter('users.account.find_email', static function (mixed $value, array $context): mixed {
    if (is_array($value)) {
        return $value;
    }
    $store = pk_users_store_for($context);
    $email = trim((string)($context['email'] ?? ''));
    if ($store === null || $email === '') {
        return $value;
    }
    $account = $store->findByEmail(strtolower($email));
    return $account !== null ? UserStore::publicAccount($account) : $value;
});

pk_register_filter('users.account.create', static function (mixed $value, array $context): mixed {
    $store = pk_users_store_for($context);
    if (is_array($value) || $store === null) {
        return $value;
    }
    return pk_users_result(static function () use ($store, $context): array {
        return $store->create([
            'username' => $context['username'] ?? null,
            'password_hash' => $context['password_hash'] ?? null,
            'email' => $context['email'] ?? null,
            'display_name' => $context['display_name'] ?? null,
            'roles' => $context['roles'] ?? [],
            'active' => $context['active'] ?? true,
        ]);
    });
});

pk_register_filter('users.account.update_profile', static function (mixed $value, array $context): mixed {
    $store = pk_users_store_for($context);
    $id = trim((string)($context['id'] ?? ''));
    if (is_array($value) || $store === null || $id === '') {
        return $value;
    }
    return pk_users_result(static function () use ($store, $id, $context): array {
        $fields = [];
        if (array_key_exists('display_name', $context)) {
            $fields['display_name'] = $context['display_name'];
        }
        if (array_key_exists('email', $context)) {
            $fields['email'] = $context['email'];
        }
        return $store->updateProfile($id, $fields);
    });
});

pk_register_filter('users.account.set_password', static function (mixed $value, array $context): mixed {
    $store = pk_users_store_for($context);
    $id = trim((string)($context['id'] ?? ''));
    $hash = (string)($context['password_hash'] ?? '');
    if (is_array($value) || $store === null || $id === '') {
        return $value;
    }
    return pk_users_result(static function () use ($store, $id, $hash): ?array {
        $store->setPasswordHash($id, $hash);
        return null;
    });
});

pk_register_filter('users.account.set_active', static function (mixed $value, array $context): mixed {
    $store = pk_users_store_for($context);
    $id = trim((string)($context['id'] ?? ''));
    if (is_array($value) || $store === null || $id === '') {
        return $value;
    }
    return pk_users_result(static function () use ($store, $id, $context): ?array {
        $store->setActive($id, (bool)($context['active'] ?? false));
        return null;
    });
});

pk_register_filter('users.account.set_roles', static function (mixed $value, array $context): mixed {
    $store = pk_users_store_for($context);
    $id = trim((string)($context['id'] ?? ''));
    if (is_array($value) || $store === null || $id === '') {
        return $value;
    }
    return pk_users_result(static function () use ($store, $id, $context): ?array {
        $store->setRoles($id, (array)($context['roles'] ?? []));
        return null;
    });
});

pk_register_filter('users.account.delete', static function (mixed $value, array $context): mixed {
    $store = pk_users_store_for($context);
    $id = trim((string)($context['id'] ?? ''));
    if (is_array($value) || $store === null || $id === '') {
        return $value;
    }
    return pk_users_result(static function () use ($store, $id): ?array {
        $store->delete($id);
        return null;
    });
});

pk_register_filter('users.account.list', static function (mixed $value, array $context): mixed {
    $store = pk_users_store_for($context);
    if (is_array($value) || $store === null) {
        return $value;
    }
    $limit = (int)($context['limit'] ?? 100);
    $offset = (int)($context['offset'] ?? 0);
    $accounts = array_map(
        static fn(array $account): array => UserStore::publicAccount($account),
        $store->listUsers($limit, $offset)
    );
    return ['accounts' => $accounts, 'count' => $store->countUsers()];
});
