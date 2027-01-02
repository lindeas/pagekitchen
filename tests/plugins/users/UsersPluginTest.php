<?php
declare(strict_types=1);

/**
 * Users plugin end-to-end tests.
 *
 * Covers the capability and dependency guards, the shipped migration files
 * applied through the neutral runner, the account store's validation and
 * mutation behavior, the authentication-provider integration with real
 * logins, fingerprint-driven session revocation, the public service filters,
 * per-kernel isolation, and the operator CLI.
 *
 * Run: php tests/plugins/users/UsersPluginTest.php
 */

// Same pre-output session ordering as the auth test: login flow assertions
// need the hardened session machinery to behave as it does in a web request.
ob_start();
session_start();
$_SERVER['SCRIPT_NAME'] = '/index.php';

require_once dirname(__DIR__, 3) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/test-support.php';

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Request;
use PageKitchen\Plugins\Users\Services\UsersException;
use PageKitchen\Plugins\Auth\Services\RememberTokens;
use PageKitchen\Plugins\Users\Services\UserRememberStore;
use PageKitchen\Plugins\Users\Services\UserStore;
use PageKitchen\Services\MigrationRunner;
use PageKitchen\Services\SchemaVerifier;

$passed = 0;
$failed = 0;

function ok(bool $condition, string $name): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "PASS  {$name}\n";
    } else {
        $failed++;
        echo "FAIL  {$name}\n";
    }
}

function tempRoot(string $prefix): string
{
    $root = sys_get_temp_dir() . '/' . $prefix . '-' . getmypid() . '-' . uniqid();
    pk_test_register_cleanup($root);
    mkdir($root, 0777, true);
    return $root;
}

function makeUsersApp(bool $databaseEnabled, array $enabledPlugins, bool $forCli = false): string
{
    $root = tempRoot('pk-users-test');
    mkdir($root . '/config/plugins', 0777, true);
    mkdir($root . '/content/pages', 0777, true);
    mkdir($root . '/plugins', 0777, true);
    mkdir($root . '/data', 0777, true);
    if ($forCli) {
        // CLI subprocesses load the application through the root path, so
        // their fixture links the real app code. Writing view fixtures into
        // a symlinked app would land in the real repository, which is why
        // the two fixture modes must not mix. CLI fixtures never render
        // pages, so the real views are unused either way.
        symlink(dirname(__DIR__, 3) . '/app', $root . '/app');
    } else {
        mkdir($root . '/app/Views/layouts', 0777, true);
        mkdir($root . '/app/Views/pages', 0777, true);
        mkdir($root . '/app/Views/errors', 0777, true);
    }
    symlink(dirname(__DIR__, 3) . '/plugins/database', $root . '/plugins/database');
    symlink(dirname(__DIR__, 3) . '/plugins/users', $root . '/plugins/users');
    symlink(dirname(__DIR__, 3) . '/plugins/auth', $root . '/plugins/auth');
    touch($root . '/data/app.sqlite');

    $enabled = '[' . implode(', ', array_map(static fn(string $plugin): string => "'" . $plugin . "'", $enabledPlugins)) . ']';
    $databaseEnabledPhp = $databaseEnabled ? 'true' : 'false';
    file_put_contents($root . '/config/pagekitchen.defaults.php', <<<PHP
<?php
return [
    'site' => ['name' => 'Fixture', 'slogan' => '', 'base_url' => 'http://localhost', 'language' => 'en'],
    'theme' => 'base',
    'routing' => ['mode' => 'query'],
    'navigation' => [],
    'database' => ['enabled' => {$databaseEnabledPhp}],
    'auth' => ['enabled' => true],
    'plugins' => ['enabled' => {$enabled}],
];
PHP);
    file_put_contents($root . '/config/plugins/database.conf.php', <<<'PHP'
<?php
return ['connection' => ['driver' => 'sqlite', 'sqlite' => ['file' => 'data/app.sqlite']]];
PHP);
    // The auth plugin is enabled with no configuration accounts: the users
    // provider is the only account source in these fixtures. Revalidation on
    // every request makes revocation assertions deterministic.
    file_put_contents($root . '/config/plugins/auth.conf.php', <<<'PHP'
<?php
return ['users' => [], 'session' => ['revalidate_interval' => 0]];
PHP);
    file_put_contents($root . '/config/routes.php', <<<'PHP'
<?php
use PageKitchen\Controllers\PageController;
return [
    '/' => [PageController::class, 'home'],
    '/{slug}' => [PageController::class, 'show'],
];
PHP);
    if (!$forCli) {
        file_put_contents($root . '/app/Views/layouts/base.php', 'layout[<?= $content ?>]');
        file_put_contents($root . '/app/Views/pages/page.php', 'page:<?= $page["html"] ?? "" ?>');
        file_put_contents($root . '/app/Views/errors/404.php', 'missing');
    }
    file_put_contents($root . '/content/pages/home.md', "---\ntitle: Home\n---\n\nHome body.\n");
    return $root;
}

function migrateUsersSchema(Kernel $kernel): MigrationRunner
{
    $connection = pk_apply_filter('database.connection', null, ['kernel' => $kernel]);
    $sources = [];
    foreach ($kernel->plugins()->loaded() as $name => $info) {
        if (is_dir($info['path'] . '/database/migrations')) {
            // The schema key stays null on purpose: this fixture must apply
            // the shipped migration files, because they are the artifacts
            // under test. Passing the schema would silently switch the
            // fixture to the bootstrap path and the files would test nothing.
            $sources[] = ['owner' => (string)$name, 'dir' => $info['path'] . '/database/migrations', 'schema' => null];
        }
    }
    $runner = new MigrationRunner($connection, $sources);
    $runner->apply(static function (): void {
    });
    return $runner;
}

function usersLogin(Kernel $kernel, string $username, string $password): string
{
    $response = $kernel->handle(new Request('GET', '/login', [], [], []));
    preg_match('/name="csrf_token" value="([^"]+)"/', $response->body(), $match);
    $csrf = $match[1] ?? '';
    $kernel->handle(new Request('POST', '/login', [], [
        'username' => $username,
        'password' => $password,
        'csrf_token' => $csrf,
    ], []));
    return $csrf;
}

function clearUsersAuthState(): void
{
    unset($_SESSION['pagekitchen_auth'], $_SESSION['pagekitchen_auth_csrf']);
}

$password = 'correct horse battery staple';

// --- Capability and dependency guards -------------------------------------------

$offRoot = makeUsersApp(false, ['database', 'users', 'auth']);
$offKernel = Kernel::boot($offRoot);
$offResponse = $offKernel->handle(new Request('GET', '/', [], [], []));
ok($offResponse->status() === 200, 'disabled database capability leaves static rendering intact');
ok(!in_array('users', array_keys($offKernel->plugins()->loaded()), true), 'users plugin skips cleanly without the database capability');

$noDbPluginRoot = makeUsersApp(true, ['users', 'auth']);
$noDbPluginKernel = Kernel::boot($noDbPluginRoot);
$noDbPluginKernel->handle(new Request('GET', '/', [], [], []));
// Hard dependencies resolve on demand: listing users alone is enough
// because the manager loads the database plugin as its dependency.
ok(in_array('users', array_keys($noDbPluginKernel->plugins()->loaded()), true), 'users plugin loads through dependency resolution alone');
ok(in_array('database', array_keys($noDbPluginKernel->plugins()->loaded()), true), 'database plugin auto-loads as the users dependency');

$noAuthRoot = makeUsersApp(true, ['database', 'users']);
$noAuthKernel = Kernel::boot($noAuthRoot);
$noAuthKernel->handle(new Request('GET', '/', [], [], []));
ok(in_array('users', array_keys($noAuthKernel->plugins()->loaded()), true), 'users plugin loads without the auth plugin because the integration is optional');

// --- Shipped migrations apply through the neutral runner -------------------------

$root = makeUsersApp(true, ['database', 'users', 'auth']);
$kernel = Kernel::boot($root);
$kernel->handle(new Request('GET', '/', [], [], []));
ok(in_array('users', array_keys($kernel->plugins()->loaded()), true), 'users plugin loads with database capability and dependency');

$runner = migrateUsersSchema($kernel);
$connection = pk_apply_filter('database.connection', null, ['kernel' => $kernel]);
$tables = array_map('strval', $connection->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN) ?: []);
ok(in_array('users', $tables, true), 'shipped migrations create the users table');
$owners = array_keys($runner->status()['owners']);
ok(in_array('users', $owners, true), 'migration ownership is scoped to the plugin name');

$verifier = new SchemaVerifier($connection);
$verify = $verifier->verify(dirname(__DIR__, 3) . '/plugins/users/database/schema.sqlite.sql');
ok($verify['errors'] === [] && $verify['warnings'] === [], 'canonical schema verifies against the migrated database in both directions');
// The verifier must also pass on the MySQL parse of the shipped schema even
// though the fixture runs sqlite: parsing is driver-independent.
$parsedMysql = SchemaVerifier::parseSchema((string)file_get_contents(dirname(__DIR__, 3) . '/plugins/users/database/schema.mysql.sql'));
ok(isset($parsedMysql['users']) && in_array('password_hash', $parsedMysql['users'], true), 'mysql canonical schema parses completely');

// Lint every shipped migration file against the standard.
$lintClean = true;
foreach ($runner->files('users') as $file) {
    if ($runner->lintFile($file['path'])['errors'] !== []) {
        $lintClean = false;
    }
}
ok($lintClean, 'shipped migration files pass the lint standard');

// --- Store behavior: validation, conflicts, mutations -----------------------------

$store = UserStore::forKernel($kernel);
ok($store instanceof UserStore, 'store resolves through the kernel connection');

$created = $store->create([
    'username' => 'Admin',
    'password_hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]),
    'email' => 'Admin@Example.com',
    'display_name' => 'Site Administrator',
    'roles' => ['admin'],
]);
ok(($created['username'] ?? null) === 'admin', 'usernames store lowercase');
ok(($created['display_name'] ?? null) === 'Site Administrator', 'display name preserves casing');
ok(($created['data']['email'] ?? null) === 'admin@example.com', 'emails store lowercase');
ok(($created['roles'] ?? null) === ['admin'], 'roles round-trip');
ok(($created['active'] ?? null) === true, 'new accounts default to active');
ok(is_string($created['id']) && $created['id'] !== '', 'accounts expose a stable string id');

ok(($store->findByUsername('ADMIN')['id'] ?? null) === $created['id'], 'username lookup is case-insensitive');
ok(($store->findById($created['id'])['username'] ?? null) === 'admin', 'id lookup round-trips');
ok($store->findById('abc') === null, 'non-numeric ids miss cleanly');

$exception = null;
try {
    $store->create(['username' => 'admin', 'password_hash' => 'x']);
} catch (UsersException $e) {
    $exception = $e;
}
ok($exception?->errorCode() === UsersException::DUPLICATE_USERNAME, 'duplicate usernames are rejected with a public code');

$exception = null;
try {
    $store->create(['username' => 'other', 'password_hash' => 'x', 'email' => 'ADMIN@example.com']);
} catch (UsersException $e) {
    $exception = $e;
}
ok($exception?->errorCode() === UsersException::DUPLICATE_EMAIL, 'duplicate emails reject case-insensitively');

$exception = null;
try {
    $store->create(['username' => 'bad name!', 'password_hash' => 'x']);
} catch (UsersException $e) {
    $exception = $e;
}
ok($exception?->errorCode() === UsersException::INVALID_USERNAME, 'invalid usernames are rejected');

$exception = null;
try {
    $store->create(['username' => 'valid', 'password_hash' => 'x', 'email' => 'not-an-email']);
} catch (UsersException $e) {
    $exception = $e;
}
ok($exception?->errorCode() === UsersException::INVALID_EMAIL, 'invalid emails are rejected');

$exception = null;
try {
    $store->create(['username' => 'nohash']);
} catch (UsersException $e) {
    $exception = $e;
}
ok($exception?->errorCode() === UsersException::INVALID_INPUT, 'missing password hash is rejected');

$second = $store->create(['username' => 'member', 'password_hash' => password_hash('member pass phrase', PASSWORD_BCRYPT, ['cost' => 4])]);
ok(($second['display_name'] ?? null) === 'member', 'display name falls back to the username');
ok($store->countUsers() === 2, 'count reflects created accounts');

$store->setRoles($second['id'], ['editor', 'author']);
ok(($store->findById($second['id'])['roles'] ?? null) === ['author', 'editor'], 'role replacement sorts and stores');
$store->setActive($second['id'], false);
ok(($store->findById($second['id'])['active'] ?? null) === false, 'deactivation persists');
$updated = $store->updateProfile($second['id'], ['display_name' => 'Member One', 'email' => 'member@example.com']);
ok(($updated['display_name'] ?? null) === 'Member One' && ($updated['data']['email'] ?? null) === 'member@example.com', 'profile update persists both fields');

$exception = null;
try {
    $store->updateProfile($second['id'], ['email' => 'admin@example.com']);
} catch (UsersException $e) {
    $exception = $e;
}
ok($exception?->errorCode() === UsersException::DUPLICATE_EMAIL, 'profile updates cannot steal another account email');

$exception = null;
try {
    $store->setActive('999', true);
} catch (UsersException $e) {
    $exception = $e;
}
ok($exception?->errorCode() === UsersException::NOT_FOUND, 'mutating a missing account reports not found');

$list = $store->listUsers();
ok(count($list) === 2 && $list[0]['username'] === 'admin', 'listing orders by id');
$public = UserStore::publicAccount($list[0]);
ok(!array_key_exists('password_hash', $public) && !array_key_exists('fingerprint', $public), 'public accounts strip secrets');

// --- The last-administrator demotion guard -------------------------------------------------

// The store refuses to demote the last active administrator no matter which
// surface asks, because a site with zero active administrators cannot be
// administered through any interface. The fixture administrator is the only
// one at this point, so every mutation below must restore the roles it moves.
$exception = null;
try {
    $store->setRoles($created['id'], []);
} catch (UsersException $e) {
    $exception = $e;
}
ok($exception?->errorCode() === UsersException::LAST_ADMIN, 'demoting the only active administrator is refused');
ok(($store->findById($created['id'])['roles'] ?? null) === ['admin'], 'a refused demotion leaves the roles untouched');

$guard = $store->create(['username' => 'guardadmin', 'password_hash' => 'x', 'roles' => ['admin']]);
$store->setRoles($created['id'], []);
ok(($store->findById($created['id'])['roles'] ?? null) === [], 'demotion succeeds while another active administrator exists');
$store->setRoles($created['id'], ['admin']);
ok(($store->findById($created['id'])['roles'] ?? null) === ['admin'], 'the administrator role is restorable after demotion');

// Inactive administrators do not count: a suspended account cannot run the
// site, so it must not shield the last active one either.
$store->setActive($guard['id'], false);
$exception = null;
try {
    $store->setRoles($created['id'], []);
} catch (UsersException $e) {
    $exception = $e;
}
ok($exception?->errorCode() === UsersException::LAST_ADMIN, 'an inactive administrator does not count as another administrator');

// The emergency path in the other direction: a suspended administrator can
// always be demoted, because the guard only protects active accounts. The
// pin only discriminates when zero active administrators remain, so the
// sequence first arranges exactly that state: a second administrator
// unlocks the fixture demotion, and suspending the second empties the
// active count.
$guardTwo = $store->create(['username' => 'guardtwo', 'password_hash' => 'x', 'roles' => ['admin']]);
$store->setRoles($created['id'], []);
$store->setActive($guardTwo['id'], false);
// Caught rather than crashing the suite: a regression that extends the
// guard to inactive accounts must fail this pin, not the whole file.
$exception = null;
try {
    $store->setRoles($guard['id'], []);
} catch (UsersException $e) {
    $exception = $e;
}
ok($exception === null && ($store->findById($guard['id'])['roles'] ?? null) === [], 'an inactive administrator can always be demoted');
$store->setRoles($created['id'], ['admin']);
ok(($store->findById($created['id'])['roles'] ?? null) === ['admin'], 'the fixture administrator is restored for downstream pins');

// Non-administrator role edits never trip the guard.
$store->setRoles($second['id'], ['author']);
ok(($store->findById($second['id'])['roles'] ?? null) === ['author'], 'ordinary role replacement is unaffected by the guard');
$store->setRoles($second['id'], ['editor', 'author']);

// The guard fixture rows leave through direct SQL rather than the
// anonymizing delete because downstream pins count rows, and an anonymized
// row still counts. Fixture databases are throwaway; the deletion contract
// itself is pinned in its own section below.
$guardCleanup = new PDO('sqlite:' . $root . '/data/app.sqlite');
$guardCleanup->prepare('DELETE FROM users WHERE username = ?')->execute(['guardadmin']);
$guardCleanup->prepare('DELETE FROM users WHERE username = ?')->execute(['guardtwo']);

// --- Authentication integration ------------------------------------------------------

clearUsersAuthState();
usersLogin($kernel, 'admin', $password);
$user = pk_apply_filter('auth.user', null, ['kernel' => $kernel]);
ok(is_array($user) && ($user['username'] ?? '') === 'admin', 'database account logs in through the auth plugin');
ok(in_array('admin', (array)($user['roles'] ?? []), true), 'database roles reach the session');
ok(($user['data']['email'] ?? null) === 'admin@example.com', 'account data reaches the session without secrets');
ok(!array_key_exists('password_hash', (array)$user), 'session user never carries the password hash');

clearUsersAuthState();
usersLogin($kernel, 'admin', 'wrong password');
ok(pk_apply_filter('auth.user', null, ['kernel' => $kernel]) === null, 'wrong passwords do not authenticate');

// Deactivation revokes the live session at the next revalidation.
clearUsersAuthState();
usersLogin($kernel, 'admin', $password);
ok(pk_apply_filter('auth.user', null, ['kernel' => $kernel]) !== null, 'session established before deactivation');
$store->setActive($created['id'], false);
ok(pk_apply_filter('auth.user', null, ['kernel' => $kernel]) === null, 'deactivation revokes the session at revalidation');
$store->setActive($created['id'], true);

// Revocation is a one-way door: a session that never revalidates during the
// inactive window must stay dead after reactivation, or deactivation cannot
// purge stolen credentials — the thief simply waits for the owner to return.
// That means the fingerprint may never return to a value it already had,
// which a pure state hash cannot promise on its own: deactivate and
// reactivate restore the exact same inputs.
clearUsersAuthState();
usersLogin($kernel, 'admin', $password);
$fpBeforeCycle = (string)($_SESSION['pagekitchen_auth']['fingerprint'] ?? '');
ok($fpBeforeCycle !== '', 'the session carries the pre-cycle fingerprint');
$store->setActive($created['id'], false);
$store->setActive($created['id'], true);
ok(pk_apply_filter('auth.user', null, ['kernel' => $kernel]) === null, 'a session that missed the inactive window stays dead after reactivation');
clearUsersAuthState();
usersLogin($kernel, 'admin', $password);
$fpAfterCycle = (string)($_SESSION['pagekitchen_auth']['fingerprint'] ?? '');
ok($fpAfterCycle !== '' && $fpAfterCycle !== $fpBeforeCycle, 'the fingerprint never returns to a pre-cycle value');
clearUsersAuthState();

// Password changes revoke through the fingerprint as well.
clearUsersAuthState();
usersLogin($kernel, 'admin', $password);
ok(pk_apply_filter('auth.user', null, ['kernel' => $kernel]) !== null, 'session established before password change');
$store->setPasswordHash($created['id'], password_hash('a brand new passphrase', PASSWORD_BCRYPT, ['cost' => 4]));
ok(pk_apply_filter('auth.user', null, ['kernel' => $kernel]) === null, 'password change revokes the session at revalidation');
clearUsersAuthState();
usersLogin($kernel, 'admin', 'a brand new passphrase');
ok(pk_apply_filter('auth.user', null, ['kernel' => $kernel]) !== null, 'the new password authenticates after rotation');
$store->setPasswordHash($created['id'], password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]));

// --- Remember-me token storage integration ---------------------------------------------

// With the users provider active, chains live in the database beside the
// accounts they authenticate; the static-first file store stays untouched.
clearUsersAuthState();
$rememberLoginPage = $kernel->handle(new Request('GET', '/login', [], [], []));
preg_match('/name="csrf_token" value="([^"]+)"/', $rememberLoginPage->body(), $rememberCsrfMatch);
$kernel->handle(new Request('POST', '/login', [], [
    'username' => 'admin',
    'password' => $password,
    'csrf_token' => $rememberCsrfMatch[1] ?? '',
    'remember_me' => '1',
], []));
$sqlChains = $connection->query('SELECT COUNT(*) FROM user_remember_tokens')->fetchColumn();
ok((int)$sqlChains === 1, 'remembered login stores the chain in the database');
ok(!is_file($root . '/data/auth/remember-tokens.json'), 'database-backed storage never touches the file store');
$sqlRow = $connection->query('SELECT * FROM user_remember_tokens LIMIT 1')->fetch(PDO::FETCH_ASSOC);
ok(is_array($sqlRow) && strlen((string)($sqlRow['validator_hash'] ?? '')) === 64, 'sql chain stores only the validator hash');
$rememberCookieName = RememberTokens::forKernel($kernel)->cookieName();
$sqlEmission = end(RememberTokens::forKernel($kernel)->emittedCookies()) ?: [];
ok(($sqlEmission['value'] ?? '') !== '', 'sql-backed issuance emits the token cookie');

// End-to-end resumption through the SQL store: browser restart, no session,
// and the chain rotates inside the database.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
session_id('');
$_SESSION = [];
foreach (array_keys($_COOKIE) as $usersCookie) {
    if (!str_ends_with((string)$usersCookie, '_rm')) {
        unset($_COOKIE[$usersCookie]);
    }
}
$_COOKIE[$rememberCookieName] = (string)$sqlEmission['value'];
$resumeKernel = Kernel::boot($root);
$resumeKernel->handle(new Request('GET', '/', [], [], []));
$resumedUser = pk_apply_filter('auth.user', null, ['kernel' => $resumeKernel]);
ok(is_array($resumedUser) && ($resumedUser['username'] ?? '') === 'admin', 'sql-backed chain resumes the database account');
$rotatedRow = $connection->query('SELECT * FROM user_remember_tokens LIMIT 1')->fetch(PDO::FETCH_ASSOC);
ok(is_array($rotatedRow) && (string)($rotatedRow['validator_hash'] ?? '') !== (string)($sqlRow['validator_hash'] ?? ''), 'sql chain rotates at consumption');
ok((string)($rotatedRow['previous_validator_hash'] ?? '') === (string)($sqlRow['validator_hash'] ?? ''), 'sql rotation records the previous hash');

// Rotation can never rewrite the frozen identity fields — selector, owner,
// and the issuance fingerprint stay immutable because passive revocation
// depends on them.
$sqlRememberStore = PageKitchen\Plugins\Users\Services\UserRememberStore::forKernel($resumeKernel);
if ($sqlRememberStore !== null) {
    $sqlSelector = (string)($rotatedRow['selector'] ?? '');
    $sqlRememberStore->rotate($sqlSelector, (string)$rotatedRow['validator_hash'], [
        'validator_hash' => hash('sha256', 'frozen-probe'),
        'fingerprint' => 'forged',
        'account_id' => '999',
    ]);
    $frozenRow = $connection->query('SELECT * FROM user_remember_tokens LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    ok((string)($frozenRow['fingerprint'] ?? '') === (string)($rotatedRow['fingerprint'] ?? 'x'), 'sql rotation cannot rewrite the issuance fingerprint');
    ok((string)($frozenRow['account_id'] ?? '') === (string)($rotatedRow['account_id'] ?? 'x'), 'sql rotation cannot rewrite the chain owner');
    // Restore the winning validator so later scenarios see a coherent chain.
    $sqlRememberStore->rotate($sqlSelector, hash('sha256', 'frozen-probe'), ['validator_hash' => (string)$rotatedRow['validator_hash']]);
}

// The flagship cross-plugin revocation: a password change through the users
// store rewrites the fingerprint, killing the chain at its next presentation
// without any write-time wiring between the plugins.
$store->setPasswordHash($created['id'], password_hash('rotated passphrase', PASSWORD_BCRYPT, ['cost' => 4]));
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
session_id('');
$_SESSION = [];
foreach (array_keys($_COOKIE) as $usersCookie) {
    if (!str_ends_with((string)$usersCookie, '_rm')) {
        unset($_COOKIE[$usersCookie]);
    }
}
$rotatedEmission = end(RememberTokens::forKernel($resumeKernel)->emittedCookies()) ?: [];
$_COOKIE[$rememberCookieName] = (string)$rotatedEmission['value'];
$revokedKernel = Kernel::boot($root);
$revokedKernel->handle(new Request('GET', '/', [], [], []));
ok(pk_apply_filter('auth.user', null, ['kernel' => $revokedKernel]) === null, 'password change kills the sql chain passively');
ok((int)$connection->query('SELECT COUNT(*) FROM user_remember_tokens')->fetchColumn() === 0, 'fingerprint-mismatched sql chain deletes itself');
$store->setPasswordHash($created['id'], password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]));

// Deactivation revokes chains the same way, through the same fingerprint.
clearUsersAuthState();
$deactLoginPage = $kernel->handle(new Request('GET', '/login', [], [], []));
preg_match('/name="csrf_token" value="([^"]+)"/', $deactLoginPage->body(), $deactCsrfMatch);
$kernel->handle(new Request('POST', '/login', [], [
    'username' => 'admin',
    'password' => $password,
    'csrf_token' => $deactCsrfMatch[1] ?? '',
    'remember_me' => '1',
], []));
ok((int)$connection->query('SELECT COUNT(*) FROM user_remember_tokens')->fetchColumn() === 1, 'deactivation fixture starts with one sql chain');
$store->setActive($created['id'], false);
$deactEmission = end(RememberTokens::forKernel($kernel)->emittedCookies()) ?: [];
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
session_id('');
$_SESSION = [];
foreach (array_keys($_COOKIE) as $usersCookie) {
    if (!str_ends_with((string)$usersCookie, '_rm')) {
        unset($_COOKIE[$usersCookie]);
    }
}
$_COOKIE[$rememberCookieName] = (string)$deactEmission['value'];
$deactKernel = Kernel::boot($root);
$deactKernel->handle(new Request('GET', '/', [], [], []));
ok(pk_apply_filter('auth.user', null, ['kernel' => $deactKernel]) === null, 'deactivation kills the sql chain passively');
$store->setActive($created['id'], true);
$connection->exec('DELETE FROM user_remember_tokens');

// Store-level contract: compare-and-swap rotation refuses stale expectations,
// and account revocation clears every chain the account holds.
$sqlStore = UserRememberStore::forKernel($kernel);
ok($sqlStore instanceof UserRememberStore, 'sql store resolves through the kernel connection');
$probeSelector = bin2hex(random_bytes(12));
$sqlStore->create([
    'selector' => $probeSelector,
    'account_id' => (string)$created['id'],
    'validator_hash' => hash('sha256', 'probe-v1'),
    'previous_validator_hash' => '',
    'rotated_at' => time(),
    'fingerprint' => 'probe-fp',
    'created_at' => time(),
    'expires_at' => time() + 3600,
    'last_used_at' => time(),
]);
ok(($sqlStore->find($probeSelector)['account_id'] ?? null) === (string)$created['id'], 'sql store finds the created chain');
ok($sqlStore->rotate($probeSelector, hash('sha256', 'probe-v1'), ['validator_hash' => hash('sha256', 'probe-v2')]) === true, 'sql compare-and-swap applies against the current hash');
ok($sqlStore->rotate($probeSelector, hash('sha256', 'probe-v1'), ['validator_hash' => hash('sha256', 'probe-v3')]) === false, 'sql compare-and-swap refuses a stale expectation');
ok(($sqlStore->find($probeSelector)['validator_hash'] ?? '') === hash('sha256', 'probe-v2'), 'refused sql rotation leaves the winner state intact');
$sqlStore->deleteForAccount((string)$created['id']);
ok($sqlStore->find($probeSelector) === null, 'sql account revocation removes every chain');

// --- Public service filters ------------------------------------------------------------

$found = pk_apply_filter('users.account.find', null, ['kernel' => $kernel, 'username' => 'ADMIN']);
ok(is_array($found) && ($found['username'] ?? null) === 'admin' && !array_key_exists('password_hash', (array)$found), 'service find is case-insensitive and public-safe');

$createdThroughFilter = pk_apply_filter('users.account.create', null, [
    'kernel' => $kernel,
    'username' => 'serviceuser',
    'password_hash' => password_hash('service pass phrase', PASSWORD_BCRYPT, ['cost' => 4]),
    'roles' => ['member'],
]);
ok(($createdThroughFilter['ok'] ?? null) === true && ($createdThroughFilter['account']['username'] ?? null) === 'serviceuser', 'service create returns the public account');

$conflict = pk_apply_filter('users.account.create', null, [
    'kernel' => $kernel,
    'username' => 'serviceuser',
    'password_hash' => 'x',
]);
ok(($conflict['ok'] ?? null) === false && ($conflict['error'] ?? null) === 'duplicate_username', 'service create surfaces conflict codes');

$listed = pk_apply_filter('users.account.list', null, ['kernel' => $kernel]);
ok(is_array($listed) && ($listed['count'] ?? 0) === 3 && count((array)$listed['accounts']) === 3, 'service list returns accounts and total count');
$listedSecrets = false;
foreach ((array)$listed['accounts'] as $account) {
    if (array_key_exists('password_hash', (array)$account)) {
        $listedSecrets = true;
    }
}
ok(!$listedSecrets, 'service list strips secrets from every row');

$roleUpdate = pk_apply_filter('users.account.set_roles', null, [
    'kernel' => $kernel,
    'id' => $createdThroughFilter['account']['id'],
    'roles' => ['member', 'reviewer'],
]);
ok(($roleUpdate['ok'] ?? null) === true, 'service role update succeeds');
ok((pk_apply_filter('users.account.find', null, ['kernel' => $kernel, 'username' => 'serviceuser'])['roles'] ?? null) === ['member', 'reviewer'], 'service role update persists');

// --- Static-first boundary: engagement probing never opens the database -------------------

// The remember-me store swap resolves through the database connection. The
// engagement probe constructs the token service for every anonymous render,
// so storage resolution must stay lazy or static-first traffic would pay a
// database connection it never uses. This listener observes resolutions
// because registration is process-global and cannot be intercepted per kernel.
$connectionResolutions = 0;
pk_register_filter('database.connection', static function (mixed $value, array $context) use (&$connectionResolutions): mixed {
    if ($value instanceof PDO) {
        $connectionResolutions++;
    }
    return $value;
});
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
session_id('');
$_SESSION = [];
$_COOKIE = [];
$resolutionsBefore = $connectionResolutions;
$staticKernel = Kernel::boot($root);
$staticResponse = $staticKernel->handle(new Request('GET', '/', [], [], []));
ok($staticResponse->status() === 200, 'anonymous static rendering works with users and auth active');
ok($connectionResolutions === $resolutionsBefore, 'cookieless engagement probing never resolves the database connection');
ok(session_status() === PHP_SESSION_NONE, 'cookieless probing still never starts a session');

// --- Per-kernel isolation ---------------------------------------------------------------

// A kernel without the users plugin in the same process must see the neutral
// pass-through defaults even though this process already registered every
// filter through the enabled fixture above.
$isolatedRoot = makeUsersApp(true, ['database', 'auth']);
$isolatedKernel = Kernel::boot($isolatedRoot);
$isolatedKernel->handle(new Request('GET', '/', [], [], []));
ok(!in_array('users', array_keys($isolatedKernel->plugins()->loaded()), true), 'isolation fixture does not load users');
ok(pk_apply_filter('users.account.find', null, ['kernel' => $isolatedKernel, 'username' => 'admin']) === null, 'isolated kernel sees pass-through account find');
ok(pk_apply_filter('users.account.list', null, ['kernel' => $isolatedKernel]) === null, 'isolated kernel sees pass-through account list');
ok(pk_apply_filter('auth.account.find', null, ['kernel' => $isolatedKernel, 'username' => 'admin']) === null, 'isolated kernel sees no provided auth account');

// --- Operator CLI -------------------------------------------------------------------------

// The list command is non-interactive; password flows are prompt-based and
// covered through the store assertions above.
$cliExit = 0;
// The list fixture needs accounts, so it reuses the migrated database file
// by copying it into an app-linked CLI root. PAGEKITCHEN_ROOT points the CLI
// at the fixture because scripts derive their root from their own location.
$listRoot = makeUsersApp(true, ['database', 'users', 'auth'], true);
copy($root . '/data/app.sqlite', $listRoot . '/data/app.sqlite');
$cliOutput = [];
exec(
    'PAGEKITCHEN_ROOT=' . escapeshellarg($listRoot) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/plugins/users/scripts/users.php') . ' list 2>&1',
    $cliOutput,
    $cliExit
);
$cliText = implode("\n", $cliOutput);
ok($cliExit === 0 && str_contains($cliText, 'admin') && str_contains($cliText, 'serviceuser'), 'CLI list renders fixture accounts');
ok(!str_contains($cliText, '$2y$'), 'CLI list never prints password hashes');

// The migrate CLI end-to-end on a fresh deployment root: discovery, apply,
// status, and verify all agree.
$cliRoot = makeUsersApp(true, ['database', 'users', 'auth'], true);
$cliOut = [];
$cliCode = 0;
exec(
    'PAGEKITCHEN_ROOT=' . escapeshellarg($cliRoot) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/scripts/migrate.php') . ' --apply 2>&1',
    $cliOut,
    $cliCode
);
$cliText = implode("\n", $cliOut);
ok($cliCode === 0 && str_contains($cliText, 'installing users from canonical schema'), 'migrate CLI bootstraps a fresh deployment from the canonical schema');
$cliOut = [];
exec(
    'PAGEKITCHEN_ROOT=' . escapeshellarg($cliRoot) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/scripts/migrate.php') . ' --status 2>&1',
    $cliOut,
    $cliCode
);
ok(str_contains(implode("\n", $cliOut), 'APPLIED'), 'migrate CLI status reports applied plugin files');
$cliOut = [];
exec(
    'PAGEKITCHEN_ROOT=' . escapeshellarg($cliRoot) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/scripts/migrate.php') . ' --verify 2>&1',
    $cliOut,
    $cliCode
);
ok($cliCode === 0 && str_contains(implode("\n", $cliOut), 'structure matches'), 'migrate CLI verify confirms the applied structure');
$cliOut = [];
exec(
    'PAGEKITCHEN_ROOT=' . escapeshellarg($cliRoot) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/scripts/migrate.php') . ' --lint 2>&1',
    $cliOut,
    $cliCode
);
ok($cliCode === 0 && str_contains(implode("\n", $cliOut), 'lint: clean'), 'migrate CLI lint passes on shipped files');

// create-admin is the initial-administrator provisioning path. Piped stdin
// stands in for the interactive password prompt.
$provisionRoot = makeUsersApp(true, ['database', 'users', 'auth'], true);
exec(
    'PAGEKITCHEN_ROOT=' . escapeshellarg($provisionRoot) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/scripts/migrate.php') . ' --apply >/dev/null 2>&1'
);
$cliOut = [];
$cliCode = 0;
$provisionInput = escapeshellarg("provision passphrase 1\nprovision passphrase 1\n");
exec(
    'printf ' . $provisionInput . ' | PAGEKITCHEN_ROOT=' . escapeshellarg($provisionRoot) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/plugins/users/scripts/users.php') . ' create-admin --username=boss --email=boss@example.com 2>&1',
    $cliOut,
    $cliCode
);
ok($cliCode === 0 && str_contains(implode("\n", $cliOut), 'boss'), 'create-admin provisions the initial administrator');
$provisionConnection = new PDO('sqlite:' . $provisionRoot . '/data/app.sqlite');
$provisionRow = $provisionConnection->query("SELECT roles, email, active FROM users WHERE username = 'boss'")->fetch(PDO::FETCH_ASSOC);
ok(is_array($provisionRow) && str_contains((string)$provisionRow['roles'], 'admin'), 'provisioned administrator carries the admin role');
ok(($provisionRow['email'] ?? null) === 'boss@example.com' && (int)$provisionRow['active'] === 1, 'provisioned administrator is active with the given email');
$hashColumn = $provisionConnection->query("SELECT password_hash FROM users WHERE username = 'boss'")->fetchColumn();
ok(is_string($hashColumn) && password_verify('provision passphrase 1', $hashColumn), 'provisioned password verifies against the stored hash');

// Short passwords refuse before touching the database.
$cliOut = [];
exec(
    'printf ' . escapeshellarg("short\nshort\n") . ' | PAGEKITCHEN_ROOT=' . escapeshellarg($provisionRoot) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/plugins/users/scripts/users.php') . ' create-admin --username=weak 2>&1',
    $cliOut,
    $cliCode
);
ok($cliCode !== 0 && str_contains(implode("\n", $cliOut), '12 characters'), 'create-admin refuses short passwords');

// set-password is the recovery path.
$cliOut = [];
exec(
    'printf ' . escapeshellarg("recovered passphrase\nrecovered passphrase\n") . ' | PAGEKITCHEN_ROOT=' . escapeshellarg($provisionRoot) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/plugins/users/scripts/users.php') . ' set-password --username=boss 2>&1',
    $cliOut,
    $cliCode
);
ok($cliCode === 0, 'set-password resets an existing account password');
$hashColumn = (new PDO('sqlite:' . $provisionRoot . '/data/app.sqlite'))->query("SELECT password_hash FROM users WHERE username = 'boss'")->fetchColumn();
ok(is_string($hashColumn) && password_verify('recovered passphrase', $hashColumn), 'recovered password verifies against the stored hash');

// promote and demote manage the administrator role on existing accounts,
// with the store's last-administrator guard visible through the CLI.
$cliOut = [];
exec(
    'PAGEKITCHEN_ROOT=' . escapeshellarg($provisionRoot) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/plugins/users/scripts/users.php') . ' demote --username=boss 2>&1',
    $cliOut,
    $cliCode
);
ok($cliCode !== 0 && str_contains(implode("\n", $cliOut), 'last active administrator'), 'demoting the only administrator refuses through the CLI');
$bossRoles = (new PDO('sqlite:' . $provisionRoot . '/data/app.sqlite'))->query("SELECT roles FROM users WHERE username = 'boss'")->fetchColumn();
ok(str_contains((string)$bossRoles, 'admin'), 'the refused CLI demotion leaves the roles untouched');

$provisionConnection = new PDO('sqlite:' . $provisionRoot . '/data/app.sqlite');
$provisionConnection->prepare('INSERT INTO users (username, email, password_hash, display_name, roles, active, created_at, updated_at) VALUES (?, NULL, ?, ?, ?, 1, ?, ?)')
    ->execute(['worker', 'x', 'worker', json_encode([]), gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
$cliOut = [];
exec(
    'PAGEKITCHEN_ROOT=' . escapeshellarg($provisionRoot) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/plugins/users/scripts/users.php') . ' promote --username=worker 2>&1',
    $cliOut,
    $cliCode
);
ok($cliCode === 0, 'promote adds the administrator role through the CLI');
$workerRoles = (string)(new PDO('sqlite:' . $provisionRoot . '/data/app.sqlite'))->query("SELECT roles FROM users WHERE username = 'worker'")->fetchColumn();
ok(str_contains($workerRoles, 'admin'), 'the promoted account carries the administrator role');

$cliOut = [];
exec(
    'PAGEKITCHEN_ROOT=' . escapeshellarg($provisionRoot) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/plugins/users/scripts/users.php') . ' demote --username=boss 2>&1',
    $cliOut,
    $cliCode
);
ok($cliCode === 0, 'demotion succeeds through the CLI once another administrator exists');
$bossRoles = (string)(new PDO('sqlite:' . $provisionRoot . '/data/app.sqlite'))->query("SELECT roles FROM users WHERE username = 'boss'")->fetchColumn();
ok(!str_contains($bossRoles, 'admin'), 'the demoted account no longer carries the administrator role');

// Baseline adoption: with no schema applied it must refuse, because nothing
// proves the database already matches. After applying and wiping the ledger
// (the pre-ledger adoption scenario) it must mark files without re-running.
$baselineRoot = makeUsersApp(true, ['database', 'users', 'auth'], true);
$cliOut = [];
exec(
    'PAGEKITCHEN_ROOT=' . escapeshellarg($baselineRoot) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/scripts/migrate.php') . ' --baseline 2>&1',
    $cliOut,
    $cliCode
);
ok($cliCode !== 0 && str_contains(implode("\n", $cliOut), 'refused'), 'baseline refuses when the structure does not match');
exec(
    'PAGEKITCHEN_ROOT=' . escapeshellarg($baselineRoot) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/scripts/migrate.php') . ' --apply >/dev/null 2>&1'
);
(new PDO('sqlite:' . $baselineRoot . '/data/app.sqlite'))->exec('DROP TABLE schema_migrations');
$cliOut = [];
exec(
    'PAGEKITCHEN_ROOT=' . escapeshellarg($baselineRoot) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/scripts/migrate.php') . ' --baseline 2>&1',
    $cliOut,
    $cliCode
);
ok($cliCode === 0 && str_contains(implode("\n", $cliOut), 'marked'), 'baseline adopts a matching pre-ledger database');
$adoptedRows = (int)(new PDO('sqlite:' . $baselineRoot . '/data/app.sqlite'))->query("SELECT COUNT(*) FROM schema_migrations WHERE state = 'applied'")->fetchColumn();
ok($adoptedRows >= 1, 'baseline ledger rows record the adoption as applied');

// --- Deletion by anonymization -----------------------------------------------------------

// Deletion erases in place: the row survives for referential integrity while
// every personal field is wiped, because downstream data references account
// ids and hard removal would orphan it.
$deletee = $store->create([
    'username' => 'deletee',
    'password_hash' => password_hash('deletee pass phrase', PASSWORD_BCRYPT, ['cost' => 4]),
    'email' => 'deletee@example.com',
    'display_name' => 'Delete Me',
]);
$store->delete($deletee['id']);
$erased = $store->findById($deletee['id']);
ok($erased !== null, 'the row survives deletion');
ok(str_starts_with((string)($erased['username'] ?? ''), 'deleted_user_'), 'the username is replaced by the placeholder');
// The null-coalescing fallback cannot express this pin — a null email and a
// missing key both collapse — so the key is read plainly: erased means present
// and null.
ok(array_key_exists('email', (array)($erased['data'] ?? [])) && $erased['data']['email'] === null, 'the email is erased');
ok(($erased['active'] ?? true) === false, 'the erased account is inactive');
ok(($erased['roles'] ?? ['x']) === [], 'the roles are erased');
ok($erased['display_name'] === $erased['username'], 'the display name carries nothing personal anymore');
ok(!password_verify('deletee pass phrase', (string)$erased['password_hash']), 'the original credential no longer verifies');
ok($store->findByUsername('deletee') === null, 'the original username no longer resolves');
ok($store->findByEmail('deletee@example.com') === null, 'the original email no longer resolves');

// The freed email and the freed username both register again immediately.
$reused = $store->create([
    'username' => 'deletee',
    'password_hash' => password_hash('fresh pass phrase', PASSWORD_BCRYPT, ['cost' => 4]),
    'email' => 'deletee@example.com',
]);
ok(($reused['username'] ?? null) === 'deletee', 'the freed username and email register again after deletion');

// Deleting an already-erased account reports not found: there is no account
// left to delete, and a repeat must never scramble a second time.
$exception = null;
try {
    $store->delete($deletee['id']);
} catch (UsersException $e) {
    $exception = $e;
}
ok($exception?->errorCode() === UsersException::NOT_FOUND, 'deleting an already-erased account reports not found');

// The placeholder prefix is reserved so a registered username can never
// collide with an erasure.
$exception = null;
try {
    $store->create(['username' => 'deleted_user_999', 'password_hash' => password_hash('x pass phrase', PASSWORD_BCRYPT, ['cost' => 4])]);
} catch (UsersException $e) {
    $exception = $e;
}
ok($exception?->errorCode() === UsersException::INVALID_USERNAME, 'the placeholder prefix is reserved at creation');

// The contract filter carries the same erasure for loosely coupled consumers.
$filtered = $store->create([
    'username' => 'filterdeletee',
    'password_hash' => password_hash('filter pass phrase', PASSWORD_BCRYPT, ['cost' => 4]),
    'email' => 'filterdeletee@example.com',
]);
$deleteResult = pk_apply_filter('users.account.delete', null, ['kernel' => $kernel, 'id' => $filtered['id']]);
ok(is_array($deleteResult) && ($deleteResult['ok'] ?? false) === true, 'the delete filter reports success');
ok($store->findByUsername('filterdeletee') === null, 'the filter deletion erases the username');
$passThrough = pk_apply_filter('users.account.delete', ['ok' => true], ['kernel' => $kernel, 'id' => '1']);
ok(($passThrough['ok'] ?? false) === true && $store->findById('1') !== null && $store->findById('1')['username'] === 'admin', 'an existing answer passes through without acting');

// Deletion revokes sessions through the fingerprint like every mutation.
clearUsersAuthState();
usersLogin($kernel, 'admin', $password);
ok(pk_apply_filter('auth.user', null, ['kernel' => $kernel]) !== null, 'session established before deletion');
$store->delete($created['id']);
ok(pk_apply_filter('auth.user', null, ['kernel' => $kernel]) === null, 'deletion revokes the session at revalidation');
clearUsersAuthState();

// Deletion removes the account's remember chains outright — a deleted
// account can never resume one again.
$chainee = $store->create([
    'username' => 'chainee',
    'password_hash' => password_hash('chainee pass phrase', PASSWORD_BCRYPT, ['cost' => 4]),
    'email' => 'chainee@example.com',
]);
$chainConnection = pk_apply_filter('database.connection', null, ['kernel' => $kernel]);
$chainConnection->prepare('INSERT INTO user_remember_tokens (selector, account_id, validator_hash, rotated_at, fingerprint, created_at, expires_at, last_used_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute(['testselectorchainee', (int)$chainee['id'], str_repeat('a', 64), time(), str_repeat('b', 32), time(), time() + 3600, time()]);
$store->delete($chainee['id']);
$chainsLeft = (int)$chainConnection->query('SELECT COUNT(*) FROM user_remember_tokens WHERE account_id = ' . (int)$chainee['id'])->fetchColumn();
ok($chainsLeft === 0, 'deletion removes the account remember chains');

clearUsersAuthState();
ob_end_flush();
echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
