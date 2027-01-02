#!/usr/bin/env php
<?php
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Operator CLI for the users plugin.
 *
 * The plugin owns this tool because core scripts must stay neutral about
 * plugin names. It bootstraps the application exactly like the web entry
 * point, so plugin loading, database configuration, and capability guards
 * all behave the same way.
 *
 *   php plugins/users/scripts/users.php create-admin --username=<name> [--email=<email>]
 *   php plugins/users/scripts/users.php set-password --username=<name>
 *   php plugins/users/scripts/users.php promote --username=<name>
 *   php plugins/users/scripts/users.php demote --username=<name>
 *   php plugins/users/scripts/users.php list
 *
 * Passwords are never accepted as arguments because arguments land in shell
 * history and process listings; the tool prompts with echo disabled instead.
 * `create-admin` is the initial-administrator provisioning path: it creates
 * an active account carrying the administrator role documented in the
 * plugin README. `promote` and `demote` add and remove that role on an
 * existing account; demoting the last active administrator is refused
 * because a site with zero active administrators cannot be administered.
 */

// __DIR__ is <root>/plugins/users/scripts, so three levels up is the app root.
// PAGEKITCHEN_ROOT overrides it for non-standard deployments and tests.
$root = getenv('PAGEKITCHEN_ROOT') !== false ? rtrim((string)getenv('PAGEKITCHEN_ROOT'), '/') : dirname(__DIR__, 3);
require $root . '/app/bootstrap.php';

use PageKitchen\Core\Kernel;
use PageKitchen\Plugins\Users\Services\UsersException;
use PageKitchen\Plugins\Users\Services\UserStore;

$arguments = $argv;
array_shift($arguments);
$command = array_shift($arguments) ?? '';
$options = [];
foreach ($arguments as $argument) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $argument, $m)) {
        $options[$m[1]] = $m[2] ?? true;
    }
}

if (!in_array($command, ['create-admin', 'set-password', 'promote', 'demote', 'list'], true)) {
    echo "Usage:\n"
        . "  php plugins/users/scripts/users.php create-admin --username=<name> [--email=<email>]\n"
        . "  php plugins/users/scripts/users.php set-password --username=<name>\n"
        . "  php plugins/users/scripts/users.php promote --username=<name>\n"
        . "  php plugins/users/scripts/users.php demote --username=<name>\n"
        . "  php plugins/users/scripts/users.php list\n";
    exit($command === '' || $command === 'help' || $command === '--help' ? 0 : 1);
}

$kernel = Kernel::boot($root);
$kernel->loadPlugins();
if ($kernel->plugins()->isLoaded('users') !== true) {
    fwrite(STDERR, "The users plugin is not loaded. Enable the database capability and list both database and users in plugins.enabled.\n");
    exit(1);
}
$store = UserStore::forKernel($kernel);
if ($store === null) {
    fwrite(STDERR, "No database connection is available for this installation.\n");
    exit(1);
}
try {
    $store->countUsers();
} catch (PDOException $e) {
    fwrite(STDERR, "The users table is missing. Apply the plugin migrations first: php scripts/migrate.php --apply\n");
    exit(1);
}

/** Read one secret line with terminal echo disabled where possible. */
function pk_users_prompt_secret(string $prompt): string
{
    echo $prompt;
    $isTty = function_exists('posix_isatty') && posix_isatty(STDIN);
    if ($isTty) {
        shell_exec('stty -echo 2>/dev/null');
    }
    $line = fgets(STDIN);
    if ($isTty) {
        shell_exec('stty echo 2>/dev/null');
        echo "\n";
    }
    if ($line === false) {
        fwrite(STDERR, "No input received.\n");
        exit(1);
    }
    return rtrim($line, "\r\n");
}

/** Read a password twice and return its hash, enforcing a minimal length. */
function pk_users_prompt_password(): string
{
    $password = pk_users_prompt_secret('Password: ');
    if (strlen($password) < 12) {
        fwrite(STDERR, "Passwords must be at least 12 characters.\n");
        exit(1);
    }
    $confirm = pk_users_prompt_secret('Confirm password: ');
    if (!hash_equals($password, $confirm)) {
        fwrite(STDERR, "Passwords do not match.\n");
        exit(1);
    }
    return password_hash($password, PASSWORD_DEFAULT);
}

if ($command === 'list') {
    $accounts = $store->listUsers(500, 0);
    if ($accounts === []) {
        echo "No accounts.\n";
        exit(0);
    }
    foreach ($accounts as $account) {
        printf(
            "%-5s %-20s %-30s %-10s %s\n",
            $account['id'],
            $account['username'],
            (string)($account['data']['email'] ?? ''),
            implode(',', $account['roles']),
            $account['active'] ? 'active' : 'disabled'
        );
    }
    exit(0);
}

$username = trim((string)($options['username'] ?? ''));
if ($username === '') {
    fwrite(STDERR, "--username is required.\n");
    exit(1);
}

if ($command === 'create-admin') {
    $email = isset($options['email']) ? trim((string)$options['email']) : null;
    $hash = pk_users_prompt_password();
    try {
        $account = $store->create([
            'username' => $username,
            'password_hash' => $hash,
            'email' => $email,
            'roles' => [UserStore::ADMIN_ROLE],
            'active' => true,
        ]);
    } catch (UsersException $e) {
        fwrite(STDERR, "Could not create the administrator: {$e->getMessage()}\n");
        exit(1);
    }
    echo "Created administrator '{$account['username']}' with the " . UserStore::ADMIN_ROLE . " role.\n";
    exit(0);
}

$account = $store->findByUsername($username);
if ($account === null) {
    fwrite(STDERR, "No account named '{$username}'.\n");
    exit(1);
}

// promote and demote edit only the administrator role; any other roles the
// account carries pass through untouched. The store itself refuses to demote
// the last active administrator, so the refusal cannot be bypassed by a
// future surface.
if ($command === 'promote' || $command === 'demote') {
    $roles = (array)$account['roles'];
    $hasRole = in_array(UserStore::ADMIN_ROLE, $roles, true);
    if ($command === 'promote' && $hasRole) {
        echo "'{$account['username']}' already carries the " . UserStore::ADMIN_ROLE . " role.\n";
        exit(0);
    }
    if ($command === 'demote' && !$hasRole) {
        echo "'{$account['username']}' does not carry the " . UserStore::ADMIN_ROLE . " role.\n";
        exit(0);
    }
    $roles = $command === 'promote'
        ? array_merge($roles, [UserStore::ADMIN_ROLE])
        : array_values(array_filter($roles, static fn(string $role): bool => $role !== UserStore::ADMIN_ROLE));
    try {
        $store->setRoles($account['id'], $roles);
    } catch (UsersException $e) {
        fwrite(STDERR, "Could not change the roles: {$e->getMessage()}\n");
        exit(1);
    }
    echo $command === 'promote'
        ? "'{$account['username']}' now carries the " . UserStore::ADMIN_ROLE . " role; existing sessions revoke at the next revalidation.\n"
        : "The " . UserStore::ADMIN_ROLE . " role was removed from '{$account['username']}'; existing sessions revoke at the next revalidation.\n";
    exit(0);
}

// set-password is the account-recovery path: it needs no old password
// because the operator running it already controls the database host.
$hash = pk_users_prompt_password();
try {
    $store->setPasswordHash($account['id'], $hash);
} catch (UsersException $e) {
    fwrite(STDERR, "Could not set the password: {$e->getMessage()}\n");
    exit(1);
}
echo "Password updated for '{$account['username']}'; existing sessions revoke at the next revalidation.\n";
exit(0);
