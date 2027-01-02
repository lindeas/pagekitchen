<?php
declare(strict_types=1);

/**
 * Account lifecycle end-to-end tests.
 *
 * Covers self-service deactivation with its proof gate and cooldown
 * progression, the reactivation confirmation flow including its pending-state
 * discipline and the non-enumeration boundary of deactivated sign-ins, and
 * permanent deletion with its typed confirmation, erasure semantics, and the
 * product-data cleanup hook.
 *
 * Run: php tests/plugins/account/AccountLifecycleTest.php
 */

ob_start();
session_start();
$_SERVER['SCRIPT_NAME'] = '/index.php';

require_once dirname(__DIR__, 3) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/test-support.php';

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Request;
use PageKitchen\Services\MigrationRunner;
use PageKitchen\Services\SchemaVerifier;
use PageKitchen\Plugins\Account\Services\Lifecycle;
use PageKitchen\Plugins\Account\Services\RegisterCsrf;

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

function makeLifecycleApp(array $enabledPlugins, array $extraConfig = []): string
{
    $root = tempRoot('pk-lifecycle-test');
    mkdir($root . '/config/plugins', 0777, true);
    mkdir($root . '/content/pages', 0777, true);
    mkdir($root . '/plugins', 0777, true);
    mkdir($root . '/data', 0777, true);
    mkdir($root . '/app/Views/layouts', 0777, true);
    mkdir($root . '/app/Views/pages', 0777, true);
    mkdir($root . '/app/Views/errors', 0777, true);
    foreach (['database', 'users', 'auth', 'email', 'account'] as $plugin) {
        symlink(dirname(__DIR__, 3) . '/plugins/' . $plugin, $root . '/plugins/' . $plugin);
    }
    touch($root . '/data/app.sqlite');

    $enabled = '[' . implode(', ', array_map(static fn(string $plugin): string => "'" . $plugin . "'", $enabledPlugins)) . ']';
    file_put_contents($root . '/config/pagekitchen.defaults.php', <<<PHP
<?php
return [
    'site' => ['name' => 'Fixture', 'slogan' => '', 'base_url' => 'http://localhost', 'language' => 'en'],
    'theme' => 'base',
    'routing' => ['mode' => 'query'],
    'navigation' => [],
    'database' => ['enabled' => true],
    'auth' => ['enabled' => true],
    'plugins' => ['enabled' => {$enabled}],
];
PHP);
    file_put_contents($root . '/config/plugins/database.conf.php', <<<'PHP'
<?php
return ['connection' => ['driver' => 'sqlite', 'sqlite' => ['file' => 'data/app.sqlite']]];
PHP);
    file_put_contents($root . '/config/plugins/auth.conf.php', <<<'PHP'
<?php
return ['users' => [], 'session' => ['revalidate_interval' => 0]];
PHP);
    file_put_contents($root . '/config/plugins/email.conf.php', <<<'PHP'
<?php
return ['transport' => 'file', 'from' => 'no-reply@fixture.test', 'spool' => true];
PHP);
    $accountConfig = array_merge([
        'register' => ['enabled' => true],
    ], $extraConfig);
    file_put_contents($root . '/config/plugins/account.conf.php', '<?php return ' . var_export($accountConfig, true) . ';');
    file_put_contents($root . '/config/routes.php', <<<'PHP'
<?php
use PageKitchen\Controllers\PageController;
return [
    '/' => [PageController::class, 'home'],
    '/{slug}' => [PageController::class, 'show'],
];
PHP);
    file_put_contents($root . '/app/Views/layouts/base.php', 'layout[<?= $content ?>]');
    file_put_contents($root . '/app/Views/pages/page.php', 'page:<?= $page["html"] ?? "" ?>');
    file_put_contents($root . '/app/Views/errors/404.php', 'missing');
    file_put_contents($root . '/content/pages/home.md', "---\ntitle: Home\n---\n\nHome body.\n");
    return $root;
}

function migrateLifecycleSchema(Kernel $kernel): void
{
    $connection = pk_apply_filter('database.connection', null, ['kernel' => $kernel]);
    $sources = [];
    foreach ($kernel->plugins()->loaded() as $name => $info) {
        if (is_dir($info['path'] . '/database/migrations')) {
            $sources[] = ['owner' => (string)$name, 'dir' => $info['path'] . '/database/migrations', 'schema' => null];
        }
    }
    (new MigrationRunner($connection, $sources))->apply(static function (): void {
    });
}

function bootLifecycle(string $root): Kernel
{
    $kernel = Kernel::boot($root);
    $kernel->handle(new Request('GET', '/', [], [], []));
    return $kernel;
}

function clearLifecycleSession(): void
{
    unset($_SESSION['pagekitchen_account_csrf'], $_SESSION['pagekitchen_account_flash'], $_SESSION['pagekitchen_auth'], $_SESSION['pagekitchen_auth_csrf'], $_SESSION['pagekitchen_account_reactivation']);
    foreach (array_keys($_COOKIE) as $cookieName) {
        unset($_COOKIE[$cookieName]);
    }
}

function uniqueIp(): string
{
    static $counter = 0;
    $counter++;
    return '203.0.113.' . min(250, $counter);
}

function createAccount(Kernel $kernel, string $username, string $email, string $password): array
{
    $result = pk_apply_filter('users.account.create', null, [
        'kernel' => $kernel,
        'username' => $username,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'email' => $email,
        'active' => true,
    ]);
    if (!is_array($result) || ($result['ok'] ?? false) !== true) {
        fwrite(STDERR, "fixture account creation failed\n");
        exit(1);
    }
    return $result['account'];
}

function loginUser(Kernel $kernel, string $username, string $password): \PageKitchen\Core\Response
{
    $loginPage = $kernel->handle(new Request('GET', '/login', [], [], []));
    preg_match('/name="csrf_token" value="([^"]+)"/', $loginPage->body(), $match);
    return $kernel->handle(new Request('POST', '/login', [], [
        'username' => $username,
        'password' => $password,
        'csrf_token' => $match[1] ?? '',
    ], ['REMOTE_ADDR' => uniqueIp()]));
}

function scrapeCsrf(\PageKitchen\Core\Response $response): string
{
    preg_match('/name="csrf_token" value="([^"]+)"/', $response->body(), $match);
    return $match[1] ?? '';
}

function findAccount(Kernel $kernel, string $username): ?array
{
    return pk_apply_filter('users.account.find', null, ['kernel' => $kernel, 'username' => $username]);
}

$password = 'correct horse battery staple';

// --- Clean skipping --------------------------------------------------------------------

$root = makeLifecycleApp(['database', 'users', 'auth', 'email', 'account']);
$kernel = bootLifecycle($root);
migrateLifecycleSchema($kernel);

$canonicalSqlite = SchemaVerifier::parseSchema((string)file_get_contents(dirname(__DIR__, 3) . '/plugins/account/database/schema.sqlite.sql'));
ok(isset($canonicalSqlite['account_lifecycle_events']), 'the canonical sqlite schema declares the lifecycle event table');
$canonicalMysql = SchemaVerifier::parseSchema((string)file_get_contents(dirname(__DIR__, 3) . '/plugins/account/database/schema.mysql.sql'));
ok(isset($canonicalMysql['account_lifecycle_events']), 'the canonical mysql schema declares the lifecycle event table');
$connection = pk_apply_filter('database.connection', null, ['kernel' => $kernel]);
$structural = (new SchemaVerifier($connection))->verify(dirname(__DIR__, 3) . '/plugins/account/database/schema.sqlite.sql');
ok(($structural['errors'] ?? ['x']) === [] && ($structural['warnings'] ?? ['x']) === [], 'the migrated database verifies against the canonical schema');

$noUsersRoot = makeLifecycleApp(['database', 'auth', 'email', 'account']);
$noUsersKernel = bootLifecycle($noUsersRoot);
ok(Lifecycle::forKernel($noUsersKernel) === null, 'the lifecycle service is unavailable without the users provider');

$unmigratedRoot = makeLifecycleApp(['database', 'users', 'auth', 'email', 'account']);
$unmigratedKernel = bootLifecycle($unmigratedRoot);
ok(Lifecycle::forKernel($unmigratedKernel) === null, 'the lifecycle service is unavailable before its table is migrated');
clearLifecycleSession();

// --- The lifecycle page -----------------------------------------------------------------

$ada = createAccount($kernel, 'ada', 'ada@example.test', $password);
loginUser($kernel, 'ada', $password);

$response = $kernel->handle(new Request('GET', '/account', [], [], []));
ok(str_contains($response->body(), 'account/lifecycle'), 'the overview links to the lifecycle page');

$response = $kernel->handle(new Request('GET', '/account/lifecycle', [], [], []));
ok($response->status() === 200 && str_contains($response->body(), 'Deactivate your account'), 'the lifecycle page renders the deactivation section');
ok(str_contains($response->body(), 'Delete your account'), 'the lifecycle page renders the deletion section');
ok(str_contains($response->body(), 'name="confirm_delete"'), 'the deletion form carries the typed confirmation field');
clearLifecycleSession();

// --- Deactivation ------------------------------------------------------------------------

// Wrong proof refuses before anything mutates.
loginUser($kernel, 'ada', $password);
$page = $kernel->handle(new Request('GET', '/account/lifecycle', [], [], []));
$csrf = scrapeCsrf($page);
$response = $kernel->handle(new Request('POST', '/account/deactivate', [], [
    'csrf_token' => $csrf,
    'current_password' => 'wrong password entirely',
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 422, 'a wrong current password refuses deactivation');
ok(str_contains($response->body(), 'current password is incorrect'), 'the refusal names the password field');
$account = findAccount($kernel, 'ada');
ok(($account['active'] ?? false) === true, 'the account stays active after a refused deactivation');

// A missing CSRF token refuses before the proof is even consulted.
$page = $kernel->handle(new Request('GET', '/account/lifecycle', [], [], []));
$csrf = scrapeCsrf($page);
$response = $kernel->handle(new Request('POST', '/account/deactivate', [], [
    'csrf_token' => 'bogus',
    'current_password' => $password,
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 403, 'a broken CSRF proof refuses deactivation');
$account = findAccount($kernel, 'ada');
ok(($account['active'] ?? false) === true, 'the account stays active after the CSRF refusal');

// The happy path: correct proof deactivates, ends the session, and confirms in place.
$response = $kernel->handle(new Request('POST', '/account/deactivate', [], [
    'csrf_token' => $csrf,
    'current_password' => $password,
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 200 && str_contains($response->body(), 'has been deactivated'), 'deactivation confirms in place');
$account = findAccount($kernel, 'ada');
ok(($account['active'] ?? true) === false, 'the account is inactive after deactivation');
$response = $kernel->handle(new Request('GET', '/account', [], [], []));
ok($response->status() === 303, 'the session ends with deactivation so the account page redirects to sign in');
$events = $connection->query("SELECT COUNT(*) FROM account_lifecycle_events WHERE action = 'deactivated'")->fetchColumn();
ok((int)$events === 1, 'the deactivation is audited in the lifecycle event log');
clearLifecycleSession();

// --- The non-enumeration boundary of deactivated sign-ins ----------------------------------

// On a deployment without the account plugin there is no reactivation offer,
// and a correct password on a deactivated account must fail exactly like a
// wrong one — same status, same message — because any difference confirms
// both the account and its secret.
$plainRoot = makeLifecycleApp(['database', 'users', 'auth', 'email']);
$plainKernel = bootLifecycle($plainRoot);
migrateLifecycleSchema($plainKernel);
createAccount($plainKernel, 'eve', 'eve@example.test', $password);
pk_apply_filter('users.account.set_active', null, ['kernel' => $plainKernel, 'id' => '1', 'active' => false]);
$plainKernel = bootLifecycle($plainRoot);
$response = $plainKernel->handle(new Request('GET', '/login', [], [], []));
$csrfPlain = scrapeCsrf($response);
$deactivated = $plainKernel->handle(new Request('POST', '/login', [], [
    'username' => 'eve', 'password' => $password, 'csrf_token' => $csrfPlain,
], ['REMOTE_ADDR' => uniqueIp()]));
$plainKernel2 = bootLifecycle($plainRoot);
$response = $plainKernel2->handle(new Request('GET', '/login', [], [], []));
$csrfPlain2 = scrapeCsrf($response);
$wrongPassword = $plainKernel2->handle(new Request('POST', '/login', [], [
    'username' => 'eve', 'password' => 'not the password', 'csrf_token' => $csrfPlain2,
], ['REMOTE_ADDR' => uniqueIp()]));
ok($deactivated->status() === $wrongPassword->status(), 'a correct password on a listener-less deactivated account fails with the wrong-password status');
ok($deactivated->body() === $wrongPassword->body() || (str_contains($deactivated->body(), 'username or password is incorrect') && str_contains($wrongPassword->body(), 'username or password is incorrect')), 'both failures carry the same incorrect-credentials message');
clearLifecycleSession();

// --- Reactivation ------------------------------------------------------------------------

// Correct credentials on the deactivated account defer to the confirmation.
$response = $kernel->handle(new Request('GET', '/login', [], [], []));
$csrfLogin = scrapeCsrf($response);
$response = $kernel->handle(new Request('POST', '/login', [], [
    'username' => 'ada', 'password' => $password, 'csrf_token' => $csrfLogin,
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 303, 'a correct password on a deactivated account redirects rather than failing');
$location = (string)($response->headers()['Location'] ?? '');
ok(str_contains($location, 'reactivate'), 'the redirect targets the reactivation confirmation');
$response = $kernel->handle(new Request('GET', '/account', [], [], []));
ok($response->status() === 303, 'the deferred login establishes no session');

// The confirmation renders because the pending state exists.
$response = $kernel->handle(new Request('GET', '/reactivate', [], [], []));
ok($response->status() === 200 && str_contains($response->body(), 'Reactivate your account'), 'the confirmation renders with valid pending state');

// Cancelling leaves the account inactive and clears the pending state.
$csrfReactivate = scrapeCsrf($response);
$response = $kernel->handle(new Request('POST', '/reactivate', [], [
    'csrf_token' => $csrfReactivate,
    'reactivate_action' => 'cancel',
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 303 && str_contains((string)($response->headers()['Location'] ?? ''), 'login'), 'cancelling returns to the login page');
$account = findAccount($kernel, 'ada');
ok(($account['active'] ?? true) === false, 'the account stays inactive after cancel');
$response = $kernel->handle(new Request('GET', '/reactivate', [], [], []));
ok($response->status() === 303, 'the pending state is gone after cancel so the page redirects away');
clearLifecycleSession();

// No pending state means no confirmation page at all.
$response = $kernel->handle(new Request('GET', '/reactivate', [], [], []));
ok($response->status() === 303 && str_contains((string)($response->headers()['Location'] ?? ''), 'login'), 'the reactivation page redirects without pending state');

// Confirming reactivates and completes the sign-in in one act.
$response = $kernel->handle(new Request('GET', '/login', [], [], []));
$csrfLogin = scrapeCsrf($response);
$kernel->handle(new Request('POST', '/login', [], [
    'username' => 'ada', 'password' => $password, 'csrf_token' => $csrfLogin,
], ['REMOTE_ADDR' => uniqueIp()]));
$response = $kernel->handle(new Request('GET', '/reactivate', [], [], []));
$csrfReactivate = scrapeCsrf($response);
$response = $kernel->handle(new Request('POST', '/reactivate', [], [
    'csrf_token' => $csrfReactivate,
    'reactivate_action' => 'confirm',
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 303 && str_contains((string)($response->headers()['Location'] ?? ''), 'account'), 'confirming lands on the account home');
$account = findAccount($kernel, 'ada');
ok(($account['active'] ?? false) === true, 'the account is active again after confirmation');
$response = $kernel->handle(new Request('GET', '/account', [], [], []));
ok($response->status() === 200, 'the reactivated visitor is signed in');
$events = $connection->query("SELECT COUNT(*) FROM account_lifecycle_events WHERE action = 'reactivated'")->fetchColumn();
ok((int)$events === 1, 'the reactivation is audited in the lifecycle event log');
clearLifecycleSession();

// An expired pending state no longer completes.
$response = $kernel->handle(new Request('GET', '/login', [], [], []));
$csrfLogin = scrapeCsrf($response);
pk_apply_filter('users.account.set_active', null, ['kernel' => $kernel, 'id' => '1', 'active' => false]);
$kernel = bootLifecycle($root);
$response = $kernel->handle(new Request('GET', '/login', [], [], []));
$csrfLogin = scrapeCsrf($response);
$kernel->handle(new Request('POST', '/login', [], [
    'username' => 'ada', 'password' => $password, 'csrf_token' => $csrfLogin,
], ['REMOTE_ADDR' => uniqueIp()]));
$_SESSION['pagekitchen_account_reactivation']['created'] = time() - 700;
$response = $kernel->handle(new Request('GET', '/reactivate', [], [], []));
ok($response->status() === 303, 'an expired pending state redirects away instead of confirming');
clearLifecycleSession();
pk_apply_filter('users.account.set_active', null, ['kernel' => $kernel, 'id' => '1', 'active' => true]);

// --- The reactivation offer discriminates deactivation from other inactive states ----------
// The provider's active flag conflates self-deactivation with never-verified
// registrations and operator suspensions. Offering either of those a
// self-service reactivation would defeat email verification and suspension
// alike, so the offer keys on the lifecycle event log, never on the flag.

// A never-verified registration: inactive from creation, no lifecycle events.
createAccount($kernel, 'unverified', 'unverified@example.test', $password);
pk_apply_filter('users.account.set_active', null, ['kernel' => $kernel, 'id' => '2', 'active' => false]);
$kernel = bootLifecycle($root);
$response = $kernel->handle(new Request('GET', '/login', [], [], []));
$csrfLogin = scrapeCsrf($response);
$response = $kernel->handle(new Request('POST', '/login', [], [
    'username' => 'unverified', 'password' => $password, 'csrf_token' => $csrfLogin,
], ['REMOTE_ADDR' => uniqueIp()]));
ok(!str_contains((string)($response->headers()['Location'] ?? ''), 'reactivate'), 'a never-verified account gets no reactivation offer');
ok(str_contains($response->body(), 'username or password is incorrect') || $response->status() === 403, 'the never-verified sign-in fails like a wrong password');
clearLifecycleSession();

// An operator suspension: active once, suspended out-of-band, no events.
createAccount($kernel, 'suspended', 'suspended@example.test', $password);
pk_apply_filter('users.account.set_active', null, ['kernel' => $kernel, 'id' => '3', 'active' => false]);
$kernel = bootLifecycle($root);
$response = $kernel->handle(new Request('GET', '/login', [], [], []));
$csrfLogin = scrapeCsrf($response);
$response = $kernel->handle(new Request('POST', '/login', [], [
    'username' => 'suspended', 'password' => $password, 'csrf_token' => $csrfLogin,
], ['REMOTE_ADDR' => uniqueIp()]));
ok(!str_contains((string)($response->headers()['Location'] ?? ''), 'reactivate'), 'an operator-suspended account gets no reactivation offer');
clearLifecycleSession();

// --- The progressive cooldown --------------------------------------------------------------

// One completed cycle means the next deactivation within 24 hours is refused.
// The events exist from the flow above; the reactivation just happened, so
// the lifecycle page must now show the waiting period instead of the form.
$kernel = bootLifecycle($root);
loginUser($kernel, 'ada', $password);
$response = $kernel->handle(new Request('GET', '/account/lifecycle', [], [], []));
ok(str_contains($response->body(), 'not available yet'), 'the cooldown notice replaces the deactivation form after a fresh cycle');
ok(!str_contains($response->body(), 'account-deactivate-form'), 'the deactivation form itself is withheld during cooldown');

// The server refuses even a forced submission during cooldown.
$page = $kernel->handle(new Request('GET', '/account/lifecycle', [], [], []));
// No form means no token in this page; use the session's token directly.
preg_match('/name="csrf_token" value="([^"]+)"/', $page->body(), $m);
$csrf = $m[1] ?? '';
if ($csrf === '') {
    // The form is withheld, so scrape the token from the overview instead.
    $overview = $kernel->handle(new Request('GET', '/account', [], [], []));
    $csrf = scrapeCsrf($overview);
}
$response = $kernel->handle(new Request('POST', '/account/deactivate', [], [
    'csrf_token' => $csrf,
    'current_password' => $password,
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 429, 'a forced deactivation during cooldown is refused server-side');
$account = findAccount($kernel, 'ada');
ok(($account['active'] ?? false) === true, 'the account stays active through the refused cooldown deactivation');
clearLifecycleSession();

// Backdating the reactivation past the cooldown frees deactivation again.
$connection->exec('UPDATE account_lifecycle_events SET created_at = created_at - 90000');
$kernel = bootLifecycle($root);
loginUser($kernel, 'ada', $password);
$response = $kernel->handle(new Request('GET', '/account/lifecycle', [], [], []));
ok(str_contains($response->body(), 'account-deactivate-form'), 'the deactivation form returns once the cooldown has passed');
ok(str_contains($response->body(), 'you will need to wait at least 7 days'), 'the progression warning names the next waiting period');
clearLifecycleSession();

// Cycles outside the reset window no longer count: backdating every event
// beyond the default ninety days clears the progression entirely.
$connection->exec('UPDATE account_lifecycle_events SET created_at = created_at - 8000000');
$kernel = bootLifecycle($root);
loginUser($kernel, 'ada', $password);
$response = $kernel->handle(new Request('GET', '/account/lifecycle', [], [], []));
ok(str_contains($response->body(), 'account-deactivate-form'), 'deactivation stays available with ancient cycles');
// The warning itself is permanent truthful information — even a first
// deactivation creates a waiting period for the next one. What the reset
// changes is which step it names: ancient cycles fall back to the first
// progression step instead of the later one the in-window cycle produced.
ok(str_contains($response->body(), 'you will need to wait at least 1 day'), 'ancient cycles reset the progression warning to the first step');
ok(!str_contains($response->body(), 'you will need to wait at least 7 days'), 'the later progression step no longer applies to ancient cycles');
clearLifecycleSession();

// --- Deletion ------------------------------------------------------------------------------

// The typed confirmation is required before anything else.
loginUser($kernel, 'ada', $password);
$page = $kernel->handle(new Request('GET', '/account/lifecycle', [], [], []));
preg_match_all('/name="csrf_token" value="([^"]+)"/', $page->body(), $matches);
$csrf = $matches[1][0] ?? '';
$response = $kernel->handle(new Request('POST', '/account/delete', [], [
    'csrf_token' => $csrf,
    'confirm_delete' => 'delete',
    'current_password' => $password,
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 422, 'a lowercase typed confirmation refuses deletion');
$account = findAccount($kernel, 'ada');
ok($account !== null && $account['username'] === 'ada', 'the account is intact after the typed-confirmation refusal');

$response = $kernel->handle(new Request('POST', '/account/delete', [], [
    'csrf_token' => $csrf,
    'confirm_delete' => 'DELETE',
    'current_password' => 'wrong password entirely',
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 422 && str_contains($response->body(), 'current password is incorrect'), 'a wrong current password refuses deletion');
$account = findAccount($kernel, 'ada');
ok($account !== null && $account['username'] === 'ada', 'the account is intact after the password refusal');

// The cleanup hook observes the deletion with the pre-erasure snapshot.
$hookSnapshot = null;
pk_register_hook('account.deletion', static function (array $context) use (&$hookSnapshot): void {
    $hookSnapshot = $context['account'] ?? null;
});

// The happy path erases: correct proof plus the typed word.
$response = $kernel->handle(new Request('POST', '/account/delete', [], [
    'csrf_token' => $csrf,
    'confirm_delete' => 'DELETE',
    'current_password' => $password,
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 200 && str_contains($response->body(), 'has been deleted'), 'deletion confirms in place');
$account = findAccount($kernel, 'ada');
ok($account === null, 'the account no longer resolves by its original username');
$connection = pk_apply_filter('database.connection', null, ['kernel' => $kernel]);
$row = $connection->query('SELECT * FROM users WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
ok(is_array($row) && str_starts_with((string)$row['username'], 'deleted_user_'), 'the row survives anonymized with the placeholder username');
ok($row['email'] === null, 'the email is erased');
ok((int)$row['active'] === 0, 'the anonymized account is inactive');
ok(is_array($hookSnapshot) && ($hookSnapshot['username'] ?? '') === 'ada' && ($hookSnapshot['email'] ?? '') === 'ada@example.test', 'the deletion hook receives the pre-erasure snapshot');
$remaining = $connection->query('SELECT COUNT(*) FROM account_lifecycle_events')->fetchColumn();
ok((int)$remaining === 0, 'the lifecycle events of the deleted account are erased');
$response = $kernel->handle(new Request('GET', '/account', [], [], []));
ok($response->status() === 303, 'the session ends with deletion');
clearLifecycleSession();

// The freed email can register again immediately.
$recreated = pk_apply_filter('users.account.create', null, [
    'kernel' => $kernel,
    'username' => 'adanew',
    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
    'email' => 'ada@example.test',
    'active' => true,
]);
ok(is_array($recreated) && ($recreated['ok'] ?? false) === true, 'the freed email registers again after deletion');

// The anonymized placeholder cannot authenticate.
$response = $kernel->handle(new Request('GET', '/login', [], [], []));
$csrfLogin = scrapeCsrf($response);
$response = $kernel->handle(new Request('POST', '/login', [], [
    'username' => 'deleted_user_1', 'password' => $password, 'csrf_token' => $csrfLogin,
], ['REMOTE_ADDR' => uniqueIp()]));
ok(!str_contains((string)($response->headers()['Location'] ?? ''), 'account') && $response->status() !== 303 || str_contains($response->body(), 'incorrect'), 'the placeholder account cannot sign in');
clearLifecycleSession();

// --- Service-level enforcement -------------------------------------------------------------
// The controller is not the only consumer of the lifecycle service, so the
// service itself carries the cooldown gate and the proof-independent rules.
// These pins exercise it directly: a service that trusts its callers would
// be a bypass for every future consumer.

$serviceRoot = makeLifecycleApp(['database', 'users', 'auth', 'email', 'account']);
$serviceKernel = bootLifecycle($serviceRoot);
migrateLifecycleSchema($serviceKernel);
$serviceConn = pk_apply_filter('database.connection', null, ['kernel' => $serviceKernel]);
$serviceUser = createAccount($serviceKernel, 'svc', 'svc@example.test', $password);
$service = Lifecycle::forKernel($serviceKernel);

// One completed cycle in the log, fresh: the service must refuse deactivation.
$serviceConn->prepare('INSERT INTO account_lifecycle_events (account_id, action, ip, created_at) VALUES (?, ?, ?, ?)')
    ->execute([(int)$serviceUser['id'], 'deactivated', '', time() - 20000]);
$serviceConn->prepare('INSERT INTO account_lifecycle_events (account_id, action, ip, created_at) VALUES (?, ?, ?, ?)')
    ->execute([(int)$serviceUser['id'], 'reactivated', '', time() - 10000]);
$directState = $service->deactivationState((string)$serviceUser['id']);
ok($directState['can_deactivate'] === false, 'the service reads a fresh cycle as cooldown');
ok((int)$directState['cycles'] === 1, 'the cycle count derives from the event pairs');
ok($service->deactivate($serviceUser, '203.0.113.240') === false, 'the service itself refuses deactivation during cooldown');
$svcAccount = findAccount($serviceKernel, 'svc');
ok(($svcAccount['active'] ?? false) === true, 'the account survives the service-level refusal');

// The same cycle backdated beyond the cooldown frees the service-level path.
$serviceConn->exec('UPDATE account_lifecycle_events SET created_at = created_at - 90000');
ok($service->deactivationState((string)$serviceUser['id'])['can_deactivate'] === true, 'the service reads an expired cooldown as free');
$kernelSvcRefreshed = bootLifecycle($serviceRoot);
$serviceRefreshed = Lifecycle::forKernel($kernelSvcRefreshed);
ok($serviceRefreshed->deactivate($serviceUser, '203.0.113.241') === true, 'the service deactivates once the cooldown expires');
clearLifecycleSession();

// --- Administrator role protection ---------------------------------------------------------
// Administration accounts cannot leave through self-service: the lifecycle
// of the account that runs the site is an operator decision. The pins use a
// dedicated fixture so the role mutations never collide with the accounts
// above.

$adminRoot = makeLifecycleApp(['database', 'users', 'auth', 'email', 'account']);
$adminKernel = bootLifecycle($adminRoot);
migrateLifecycleSchema($adminKernel);
$adminConn = pk_apply_filter('database.connection', null, ['kernel' => $adminKernel]);
$mkAdmin = static function (Kernel $kernel, string $username) use ($password): array {
    $result = pk_apply_filter('users.account.create', null, [
        'kernel' => $kernel,
        'username' => $username,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'email' => $username . '@example.test',
        'roles' => ['admin'],
        'active' => true,
    ]);
    if (!is_array($result) || ($result['ok'] ?? false) !== true) {
        fwrite(STDERR, "fixture admin creation failed\n");
        exit(1);
    }
    return $result['account'];
};
$rootAdmin = $mkAdmin($adminKernel, 'rootadmin');
$adminService = Lifecycle::forKernel($adminKernel);

ok($adminService->isProtected($rootAdmin) === true, 'the service reads the administrator role as protected');
ok($adminService->isProtected(['roles' => ['editor']]) === false, 'an ordinary role is not protected');
ok($adminService->isProtected(['roles' => []]) === false, 'a roleless account is not protected');

// The page explains instead of offering the forms.
loginUser($adminKernel, 'rootadmin', $password);
$response = $adminKernel->handle(new Request('GET', '/account/lifecycle', [], [], []));
ok($response->status() === 200 && str_contains($response->body(), 'administrator role'), 'the lifecycle page explains the administrator protection');
ok(!str_contains($response->body(), 'account-deactivate-form'), 'the deactivation form is not offered to administrators');
ok(!str_contains($response->body(), 'confirm_delete'), 'the deletion form is not offered to administrators');

// Crafted POSTs refuse before any proof is consumed. The token comes from
// the plugin's own generator rather than a scrape because the page mixes
// plugin-owned and auth-owned tokens, and only the account one must be
// valid — otherwise the refusal could pass vacuously through the CSRF gate
// instead of the protection gate.
$csrfAdmin = RegisterCsrf::token($adminKernel->session());
$response = $adminKernel->handle(new Request('POST', '/account/deactivate', [], [
    'csrf_token' => $csrfAdmin,
    'current_password' => $password,
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 403, 'a crafted deactivation POST is refused for administrators');
ok((int)$adminConn->query('SELECT COUNT(*) FROM account_lifecycle_events')->fetchColumn() === 0, 'the refusal logs no lifecycle event');
$response = $adminKernel->handle(new Request('POST', '/account/delete', [], [
    'csrf_token' => $csrfAdmin,
    'current_password' => $password,
    'confirm_delete' => 'DELETE',
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 403, 'a crafted deletion POST is refused for administrators');
$stillAdmin = pk_apply_filter('users.account.find', null, ['kernel' => $adminKernel, 'username' => 'rootadmin']);
ok(is_array($stillAdmin) && ($stillAdmin['active'] ?? false) === true, 'the administrator account survives both crafted posts');
clearLifecycleSession();

// The service itself refuses, because the controller is not its only consumer.
ok($adminService->deactivate($rootAdmin, '203.0.113.242') === false, 'the service refuses administrator deactivation directly');
ok($adminService->deleteAccount($rootAdmin, '203.0.113.243') === false, 'the service refuses administrator deletion directly');
$stillAdmin = pk_apply_filter('users.account.find', null, ['kernel' => $adminKernel, 'username' => 'rootadmin']);
ok(is_array($stillAdmin) && !str_starts_with((string)$stillAdmin['username'], 'deleted_user_'), 'the administrator row is untouched by the service refusals');

// After a real demotion the same account can leave like any other. The store
// guard requires a second administrator first, which is exactly the operator
// path the interface copy describes.
$secondAdmin = $mkAdmin($adminKernel, 'secondadmin');
$demoted = pk_apply_filter('users.account.set_roles', null, [
    'kernel' => $adminKernel,
    'id' => (string)$rootAdmin['id'],
    'roles' => [],
]);
ok(is_array($demoted) && ($demoted['ok'] ?? false) === true, 'the demotion succeeds once a second administrator exists');
$demotedAccount = pk_apply_filter('users.account.find', null, ['kernel' => $adminKernel, 'username' => 'rootadmin']);
ok($adminService->isProtected($demotedAccount) === false, 'the demoted account reads as unprotected');
ok($adminService->deactivate($demotedAccount, '203.0.113.244') === true, 'the demoted account can deactivate');
$demotedState = pk_apply_filter('users.account.find', null, ['kernel' => $adminKernel, 'username' => 'rootadmin']);
ok(($demotedState['active'] ?? true) === false, 'the demoted account is inactive after deactivation');
clearLifecycleSession();

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
