<?php
declare(strict_types=1);

/**
 * Account profile and security management end-to-end tests.
 *
 * Covers access control and clean skipping, display-name editing, password
 * change with current-password proof and session revocation, the email-change
 * verification lifecycle including its enumeration and takeover discipline,
 * the remember-chain security overview with revocation, and navigation.
 *
 * Run: php tests/plugins/account/AccountProfileTest.php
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

function makeAccountApp(array $enabledPlugins, array $extraConfig = []): string
{
    $root = tempRoot('pk-profile-test');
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

function migrateAccountSchema(Kernel $kernel): MigrationRunner
{
    $connection = pk_apply_filter('database.connection', null, ['kernel' => $kernel]);
    $sources = [];
    foreach ($kernel->plugins()->loaded() as $name => $info) {
        if (is_dir($info['path'] . '/database/migrations')) {
            // schema => null is deliberate: these tests exercise the shipped
            // migration files. Passing the schema path would let the runner
            // bootstrap instead, and the files would test nothing.
            $sources[] = ['owner' => (string)$name, 'dir' => $info['path'] . '/database/migrations', 'schema' => null];
        }
    }
    $runner = new MigrationRunner($connection, $sources);
    $runner->apply(static function (): void {
    });
    return $runner;
}

function bootAccount(string $root): Kernel
{
    $kernel = Kernel::boot($root);
    $kernel->handle(new Request('GET', '/', [], [], []));
    return $kernel;
}

function clearAccountSession(): void
{
    unset($_SESSION['pagekitchen_account_csrf'], $_SESSION['pagekitchen_account_flash'], $_SESSION['pagekitchen_auth'], $_SESSION['pagekitchen_auth_csrf']);
    foreach (array_keys($_COOKIE) as $cookieName) {
        unset($_COOKIE[$cookieName]);
    }
}

function outboxMessages(string $root): array
{
    return glob($root . '/data/email-outbox/*.eml') ?: [];
}

$password = 'correct horse battery staple';

/**
 * Every credential-carrying request uses a fresh source address. The login
 * and step-up throttles budget per address and per username+address pair,
 * and the aggregate budgets never clear on success — a test file that runs
 * everything from one address throttles itself after a handful of logins,
 * which is exactly the false reality the fixture must not model. Distinct
 * addresses keep throttling itself testable elsewhere while these tests
 * measure the profile flows.
 */
function uniqueIp(): string
{
    static $counter = 0;
    $counter++;
    return '203.0.113.' . min(250, $counter);
}

/**
 * Create one active account through the provider contract — the same path
 * the operator provisioning CLI uses — and return its public shape.
 */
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

/** Sign in through the real login flow and return the response. */
function loginUser(Kernel $kernel, string $username, string $password, bool $remember = false): \PageKitchen\Core\Response
{
    $loginPage = $kernel->handle(new Request('GET', '/login', [], [], []));
    preg_match('/name="csrf_token" value="([^"]+)"/', $loginPage->body(), $match);
    $post = [
        'username' => $username,
        'password' => $password,
        'csrf_token' => $match[1] ?? '',
    ];
    if ($remember) {
        $post['remember_me'] = '1';
    }
    return $kernel->handle(new Request('POST', '/login', [], $post, ['REMOTE_ADDR' => uniqueIp()]));
}

/** The account overview CSRF token, scraped from the rendered page. */
function profileCsrf(Kernel $kernel): string
{
    $response = $kernel->handle(new Request('GET', '/account', [], [], []));
    preg_match('/name="csrf_token" value="([^"]+)"/', $response->body(), $match);
    return $match[1] ?? '';
}

// --- Access control and clean skipping ----------------------------------------------

$root = makeAccountApp(['database', 'users', 'auth', 'email', 'account']);
$kernel = bootAccount($root);
migrateAccountSchema($kernel);

$response = $kernel->handle(new Request('GET', '/account', [], [], []));
ok($response->status() === 303 && str_contains((string)($response->headers()['Location'] ?? ''), 'login'), 'anonymous visitors redirect to sign in');

use PageKitchen\Plugins\Account\Services\Profile;

$noUsersRoot = makeAccountApp(['database', 'auth', 'email', 'account']);
$noUsersKernel = bootAccount($noUsersRoot);
ok(Profile::forKernel($noUsersKernel) === null, 'the profile service is unavailable without the users provider');
ok(pk_apply_filter('auth.account_home.path', '', ['kernel' => $noUsersKernel]) === '', 'the account home filter passes through without the users provider');

$unmigratedRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account']);
$unmigratedKernel = bootAccount($unmigratedRoot);
ok(Profile::forKernel($unmigratedKernel) === null, 'the profile service is unavailable before its table is migrated');
clearAccountSession();

$disabledRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], ['profile' => ['enabled' => false]]);
$disabledKernel = bootAccount($disabledRoot);
migrateAccountSchema($disabledKernel);
createAccount($disabledKernel, 'ada', 'ada@example.test', $password);
loginUser($disabledKernel, 'ada', $password);
$response = $disabledKernel->handle(new Request('GET', '/account', [], [], []));
ok(str_contains($response->body(), 'not available'), 'profile.enabled=false renders the unavailable notice');
ok(pk_apply_filter('auth.account_home.path', '', ['kernel' => $disabledKernel]) === '', 'the account home filter passes through when the feature is disabled');
// The disabled deployment degrades to the classic world: the login page
// keeps rendering its session page with the logout control instead of
// redirecting into the unavailable notice.
$response = $disabledKernel->handle(new Request('GET', '/login', [], [], []));
ok($response->status() === 200, 'the login page renders its session page when no account home answers');
ok(str_contains($response->body(), 'auth-logout-form'), 'the fallback session page carries the logout control');
clearAccountSession();

// --- The migrated base fixture --------------------------------------------------------

$kernel = bootAccount($root);
$ada = createAccount($kernel, 'ada', 'ada@example.test', $password);

// The canonical schema declares the email-change table and the migrated
// database verifies against it.
$canonicalSqlite = SchemaVerifier::parseSchema((string)file_get_contents(dirname(__DIR__, 3) . '/plugins/account/database/schema.sqlite.sql'));
ok(isset($canonicalSqlite['account_email_changes']), 'the canonical sqlite schema declares the email-change table');
$canonicalMysql = SchemaVerifier::parseSchema((string)file_get_contents(dirname(__DIR__, 3) . '/plugins/account/database/schema.mysql.sql'));
ok(isset($canonicalMysql['account_email_changes']), 'the canonical mysql schema declares the email-change table');
$connection = pk_apply_filter('database.connection', null, ['kernel' => $kernel]);
$structural = (new SchemaVerifier($connection))->verify(dirname(__DIR__, 3) . '/plugins/account/database/schema.sqlite.sql');
ok(($structural['errors'] ?? ['x']) === [] && ($structural['warnings'] ?? ['x']) === [], 'the migrated database verifies against the canonical schema');

// --- Navigation: the single identity entry ----------------------------------------------
// The authentication layer owns one identity menu entry. Anonymous visitors
// get a login link; authenticated visitors get their account home through the
// neutral filter this plugin answers. No separate account entry may exist
// beside it — two overlapping entries was exactly the seam the merge closes.

$navItems = pk_apply_filter('navigation.items', [], ['kernel' => $kernel]);
ok(in_array(['label' => 'Log in', 'path' => 'login'], $navItems, true), 'anonymous visitors see the login entry pointing at the login page');
ok(!in_array(['label' => 'Account', 'path' => 'account'], $navItems, true), 'anonymous visitors see no account entry');

$homeAnswer = pk_apply_filter('auth.account_home.path', '', ['kernel' => $kernel]);
ok($homeAnswer === 'account', 'the account home filter answers with the overview path');
$politeAnswer = pk_apply_filter('auth.account_home.path', 'elsewhere', ['kernel' => $kernel]);
ok($politeAnswer === 'elsewhere', 'an existing account home answer passes through untouched');

loginUser($kernel, 'ada', $password);
$navItems = pk_apply_filter('navigation.items', [], ['kernel' => $kernel]);
// Ada has no display name yet at this point in the suite: the entry falls
// back to the username, exactly like the session page itself does.
ok(in_array(['label' => 'ada', 'path' => 'account'], $navItems, true), 'authenticated visitors see one identity entry pointing at the account home');
ok(!in_array(['label' => 'Account', 'path' => 'account'], $navItems, true), 'no separate account entry exists beside the merged identity entry');
ok(!in_array(['label' => 'ada', 'path' => 'login'], $navItems, true), 'the identity entry no longer points at the bare login page');

$response = $kernel->handle(new Request('GET', '/login', [], [], []));
ok($response->status() === 303, 'an authenticated GET of the login page redirects');
ok(str_contains((string)($response->headers()['Location'] ?? ''), 'page=account') || str_ends_with((string)($response->headers()['Location'] ?? ''), '/account'), 'the login redirect lands on the account home');

// --- Overview rendering ------------------------------------------------------------------

$response = $kernel->handle(new Request('GET', '/account', [], [], []));
ok($response->status() === 200, 'the overview renders for the authenticated user');
ok(str_contains($response->body(), 'Change password') && str_contains($response->body(), 'Remembered sessions'), 'the overview carries the password and sessions sections');
ok(str_contains($response->body(), 'ada@example.test'), 'the overview shows the current email address');
ok(str_contains($response->body(), 'auth-logout-form'), 'the overview renders the logout control');
ok((bool)preg_match('/<form method="post" action="[^"]*page=logout[^"]*"/', $response->body()) || str_contains($response->body(), '/logout'), 'the logout control posts to the authentication layer logout route');

// --- Display name editing ------------------------------------------------------------------

$csrf = profileCsrf($kernel);
$response = $kernel->handle(new Request('POST', '/account/profile', [], [
    'csrf_token' => $csrf,
    'display_name' => 'Ada Lovelace',
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 303, 'a valid display-name update redirects');
$updated = pk_apply_filter('users.account.find_id', null, ['kernel' => $kernel, 'id' => (string)$ada['id']]);
ok(($updated['display_name'] ?? '') === 'Ada Lovelace', 'the display name persists through the provider');

$response = $kernel->handle(new Request('POST', '/account/profile', [], [
    'csrf_token' => $csrf,
    'display_name' => '',
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 422, 'an empty display name is rejected');

$response = $kernel->handle(new Request('POST', '/account/profile', [], [
    'csrf_token' => 'bogus',
    'display_name' => 'Forged Name',
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 403, 'a forged CSRF token is rejected');
$unchanged = pk_apply_filter('users.account.find_id', null, ['kernel' => $kernel, 'id' => (string)$ada['id']]);
ok(($unchanged['display_name'] ?? '') === 'Ada Lovelace', 'a forged submission changes nothing');

// --- Password change ------------------------------------------------------------------------

// Wrong current password: the proof fails and nothing changes.
$csrf = profileCsrf($kernel);
$response = $kernel->handle(new Request('POST', '/account/password', [], [
    'csrf_token' => $csrf,
    'current_password' => 'wrong password entirely',
    'password' => 'a brand new password 1',
    'confirm_password' => 'a brand new password 1',
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 422 && str_contains($response->body(), 'current password is incorrect'), 'a wrong current password is rejected');
clearAccountSession();
$verifyKernel = bootAccount($root);
$loginAttempt = loginUser($verifyKernel, 'ada', 'a brand new password 1');
ok($loginAttempt->status() === 403, 'the rejected new password never took effect');
clearAccountSession();

// Validation of the new credential happens after the proof.
$kernel = bootAccount($root);
loginUser($kernel, 'ada', $password);
$csrf = profileCsrf($kernel);
$response = $kernel->handle(new Request('POST', '/account/password', [], [
    'csrf_token' => $csrf,
    'current_password' => $password,
    'password' => 'short',
    'confirm_password' => 'short',
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 422 && str_contains($response->body(), 'at least'), 'a short new password is rejected');

// The successful change: acting session survives, the new credential works,
// and other sessions plus remember chains die.
$csrf = profileCsrf($kernel);
$response = $kernel->handle(new Request('POST', '/account/password', [], [
    'csrf_token' => $csrf,
    'current_password' => $password,
    'password' => 'a brand new password 1',
    'confirm_password' => 'a brand new password 1',
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 303, 'a valid password change redirects');
$flashResponse = $kernel->handle(new Request('GET', '/account', [], [], []));
ok(str_contains($flashResponse->body(), 'password has been updated'), 'the success flash renders after the redirect');
ok(str_contains($flashResponse->body(), 'Ada Lovelace'), 'the acting session survives the password change');
clearAccountSession();
$verifyKernel = bootAccount($root);
$loginAttempt = loginUser($verifyKernel, 'ada', 'a brand new password 1');
ok(($loginAttempt->headers()['Location'] ?? '') !== '', 'the new password signs in');
$loginAttempt = loginUser($verifyKernel, 'ada', $password);
ok($loginAttempt->status() === 403, 'the old password is dead');
clearAccountSession();

// A session holding the pre-change fingerprint dies at revalidation even
// though it was perfectly valid before: other sessions revoke passively.
// Session A logs in and its payload is captured; the password then changes
// inside session A itself; the captured pre-change payload is exactly what
// a second browser's session still holds at that moment.
$kernel = bootAccount($root);
loginUser($kernel, 'ada', 'a brand new password 1');
$stalePayload = $_SESSION['pagekitchen_auth'] ?? null;
ok(is_array($stalePayload), 'the session payload exists after login');
$staleFingerprint = (string)($stalePayload['fingerprint'] ?? '');
$csrf = profileCsrf($kernel);
$changeResponse = $kernel->handle(new Request('POST', '/account/password', [], [
    'csrf_token' => $csrf,
    'current_password' => 'a brand new password 1',
    'password' => 'a second new password 1',
    'confirm_password' => 'a second new password 1',
], ['REMOTE_ADDR' => uniqueIp()]));
ok($changeResponse->status() === 303, 'the second password change succeeds');
ok((string)(($_SESSION['pagekitchen_auth'] ?? [])['fingerprint'] ?? '') !== $staleFingerprint && (string)(($_SESSION['pagekitchen_auth'] ?? [])['fingerprint'] ?? '') !== '', 'the acting session adopts the new fingerprint');
// Browser B: only the captured pre-change payload exists. Resolution must
// revoke it at revalidation because the fingerprint no longer matches.
clearAccountSession();
$_SESSION['pagekitchen_auth'] = $stalePayload;
$staleKernel = bootAccount($root);
$staleUser = pk_apply_filter('auth.user', null, ['kernel' => $staleKernel]);
ok($staleUser === null, 'a session with the pre-change fingerprint revokes at revalidation');
clearAccountSession();

// --- Email change ------------------------------------------------------------------------

$kernel = bootAccount($root);
loginUser($kernel, 'ada', 'a second new password 1');

// Wrong current password: no mail, no pending change.
$csrf = profileCsrf($kernel);
$mailCountBefore = count(outboxMessages($root));
$response = $kernel->handle(new Request('POST', '/account/email', [], [
    'csrf_token' => $csrf,
    'current_password' => 'wrong password entirely',
    'new_email' => 'ada.new@example.test',
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 422 && str_contains($response->body(), 'current password is incorrect'), 'email change rejects a wrong current password');
ok(count(outboxMessages($root)) === $mailCountBefore, 'no verification mail goes out for a failed proof');

// Same-address input is ordinary validation.
$response = $kernel->handle(new Request('POST', '/account/email', [], [
    'csrf_token' => $csrf,
    'current_password' => 'a second new password 1',
    'new_email' => 'ada@example.test',
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 422 && str_contains($response->body(), 'already'), 'changing to the current address is validation feedback');

// The valid request: uniform answer, mail to the new address, pending row.
$response = $kernel->handle(new Request('POST', '/account/email', [], [
    'csrf_token' => $csrf,
    'current_password' => 'a second new password 1',
    'new_email' => 'ada.new@example.test',
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 303, 'a valid email-change request redirects');
$mails = outboxMessages($root);
$changeMail = null;
foreach ($mails as $mail) {
    $decoded = quoted_printable_decode((string)file_get_contents($mail));
    if (str_contains($decoded, 'ada.new@example.test') || preg_match('/email-confirm&(amp;)?token=/', $decoded)) {
        $changeMail = $decoded;
    }
}
ok(is_string($changeMail), 'the verification mail goes out');
ok(is_string($changeMail) && preg_match('/email-confirm&(amp;)?token=([a-f0-9]{64})/', $changeMail, $tokenMatch) === 1, 'the mail carries the confirmation link');
$emailToken = $tokenMatch[2] ?? '';

$overview = $kernel->handle(new Request('GET', '/account', [], [], []));
ok(str_contains($overview->body(), 'ada.new@example.test') && str_contains($overview->body(), 'waiting for confirmation'), 'the overview shows the pending change');

// The GET peeks without consuming: the row must survive the render.
$confirmPage = $kernel->handle(new Request('GET', '/account/email-confirm', ['token' => $emailToken], [], []));
ok($confirmPage->status() === 200 && str_contains($confirmPage->body(), 'Confirm email change'), 'the confirmation page renders');
$peek = (new \PageKitchen\Plugins\Account\Services\EmailChangeTokens(
    pk_apply_filter('database.connection', null, ['kernel' => $kernel])
))->peek($emailToken);
ok($peek !== null, 'the confirmation render does not consume the token');

// Completion applies the change, notices the old address, retires the token.
preg_match('/name="csrf_token" value="([^"]+)"/', $confirmPage->body(), $confirmCsrfMatch);
$complete = $kernel->handle(new Request('POST', '/account/email-confirm', [], [
    'csrf_token' => $confirmCsrfMatch[1] ?? '',
    'token' => $emailToken,
], ['REMOTE_ADDR' => uniqueIp()]));
ok($complete->status() === 303, 'completion redirects to the overview');
$after = pk_apply_filter('users.account.find_id', null, ['kernel' => $kernel, 'id' => (string)$ada['id']]);
ok(($after['data']['email'] ?? '') === 'ada.new@example.test', 'the account email updates');
$noticeMail = null;
foreach (outboxMessages($root) as $mail) {
    $decoded = quoted_printable_decode((string)file_get_contents($mail));
    if (str_contains($decoded, 'email address of your account was changed') || str_contains($decoded, 'account email was changed')) {
        $noticeMail = $decoded;
    }
}
ok(is_string($noticeMail), 'the security notice goes to the old address');

// Replay is dead.
$replay = $kernel->handle(new Request('POST', '/account/email-confirm', [], [
    'csrf_token' => $confirmCsrfMatch[1] ?? '',
    'token' => $emailToken,
], ['REMOTE_ADDR' => uniqueIp()]));
ok(!($replay->status() === 303), 'a replayed token cannot complete again');
clearAccountSession();

// --- Email-change completion binds to the owning session ----------------------------------

$kernel = bootAccount($root);
createAccount($kernel, 'grace', 'grace@example.test', $password);
loginUser($kernel, 'grace', $password);
$csrf = profileCsrf($kernel);
$kernel->handle(new Request('POST', '/account/email', [], [
    'csrf_token' => $csrf,
    'current_password' => $password,
    'new_email' => 'grace.new@example.test',
], ['REMOTE_ADDR' => uniqueIp()]));
$graceToken = null;
foreach (outboxMessages($root) as $mail) {
    $decoded = quoted_printable_decode((string)file_get_contents($mail));
    if (preg_match('/email-confirm&(amp;)?token=([a-f0-9]{64})/', $decoded, $m) && str_contains($decoded, 'grace')) {
        $graceToken = $m[2];
    }
}
ok(is_string($graceToken), 'grace\'s change mail carries a token');
clearAccountSession();

// Ada's session may not complete grace's change.
$kernel = bootAccount($root);
loginUser($kernel, 'ada', 'a second new password 1');
$foreign = $kernel->handle(new Request('GET', '/account/email-confirm', ['token' => $graceToken], [], []));
ok(str_contains($foreign->body(), 'invalid'), 'a token is invalid in another account\'s session');
ok(!str_contains($foreign->body(), 'grace.new@example.test'), 'the invalid page never discloses the pending address');
// Nor may a forged POST — even one carrying the real token with a broken
// CSRF proof — reach the confirm form, because the form displays the
// pending address: the binding check must gate every render of it.
$foreignPost = $kernel->handle(new Request('POST', '/account/email-confirm', [], [
    'csrf_token' => 'forged',
    'token' => $graceToken,
], ['REMOTE_ADDR' => uniqueIp()]));
ok(!str_contains($foreignPost->body(), 'grace.new@example.test'), 'a forged foreign POST never discloses the pending address either');
clearAccountSession();

// --- A fresh request invalidates the earlier link -------------------------------------------
// At most one live link exists per account: issuing a new change invalidates
// every earlier unused one, because only the newest address may ever
// complete. The rule is what keeps a mistyped or superseded request from
// staying live behind the owner's back. The fixture uses its own account so
// no shared state moves — downstream pins depend on the other accounts'
// addresses exactly as the earlier sections left them.

$kernel = bootAccount($root);
createAccount($kernel, 'ivan', 'ivan@example.test', $password);
loginUser($kernel, 'ivan', $password);
$csrf = profileCsrf($kernel);
$kernel->handle(new Request('POST', '/account/email', [], [
    'csrf_token' => $csrf,
    'current_password' => $password,
    'new_email' => 'ivan.first@example.test',
], ['REMOTE_ADDR' => uniqueIp()]));
$kernel->handle(new Request('POST', '/account/email', [], [
    'csrf_token' => $csrf,
    'current_password' => $password,
    'new_email' => 'ivan.second@example.test',
], ['REMOTE_ADDR' => uniqueIp()]));
$firstToken = $secondToken = null;
foreach (outboxMessages($root) as $mail) {
    $decoded = quoted_printable_decode((string)file_get_contents($mail));
    if (preg_match('/email-confirm&(amp;)?token=([a-f0-9]{64})/', $decoded, $m)) {
        if (str_contains($decoded, 'ivan.first@example.test')) {
            $firstToken = $m[2];
        }
        if (str_contains($decoded, 'ivan.second@example.test')) {
            $secondToken = $m[2];
        }
    }
}
ok(is_string($firstToken) && is_string($secondToken) && $firstToken !== $secondToken, 'both request mails carry distinct tokens');
$tokenStore = new \PageKitchen\Plugins\Account\Services\EmailChangeTokens(
    pk_apply_filter('database.connection', null, ['kernel' => $kernel])
);
ok($tokenStore->peek((string)$firstToken) === null, 'the earlier token dies when the fresh one is issued');
ok(is_array($tokenStore->peek((string)$secondToken)), 'the newest token stays live');

$confirmPage = $kernel->handle(new Request('GET', '/account/email-confirm', ['token' => $secondToken], [], []));
preg_match('/name="csrf_token" value="([^"]+)"/', $confirmPage->body(), $secondCsrf);
$kernel->handle(new Request('POST', '/account/email-confirm', [], [
    'csrf_token' => $secondCsrf[1] ?? '',
    'token' => $secondToken,
], ['REMOTE_ADDR' => uniqueIp()]));
$ivanAfter = pk_apply_filter('users.account.find', null, ['kernel' => $kernel, 'username' => 'ivan']);
ok(($ivanAfter['data']['email'] ?? '') === 'ivan.second@example.test', 'the newest change completes to the newest address');
clearAccountSession();

// --- Uniqueness is enforced at completion, not at request ---------------------------------

$kernel = bootAccount($root);
loginUser($kernel, 'grace', $password);
$csrf = profileCsrf($kernel);
// Grace requests a change to ada.new@example.test — which is taken. The
// request answers uniformly and the mail goes out; only completion fails.
$response = $kernel->handle(new Request('POST', '/account/email', [], [
    'csrf_token' => $csrf,
    'current_password' => $password,
    'new_email' => 'ada.new@example.test',
], ['REMOTE_ADDR' => uniqueIp()]));
ok($response->status() === 303, 'a request for a taken address answers uniformly');
$takenToken = null;
foreach (outboxMessages($root) as $mail) {
    $decoded = quoted_printable_decode((string)file_get_contents($mail));
    if (preg_match_all('/email-confirm&(amp;)?token=([a-f0-9]{64})/', $decoded, $mm) && str_contains($decoded, 'ada.new@example.test')) {
        foreach ($mm[2] as $candidate) {
            $takenToken = $candidate;
        }
    }
}
ok(is_string($takenToken), 'the verification mail for a taken address still goes out');
$confirmPage = $kernel->handle(new Request('GET', '/account/email-confirm', ['token' => $takenToken], [], []));
preg_match('/name="csrf_token" value="([^"]+)"/', $confirmPage->body(), $takenCsrfMatch);
$complete = $kernel->handle(new Request('POST', '/account/email-confirm', [], [
    'csrf_token' => $takenCsrfMatch[1] ?? '',
    'token' => $takenToken,
], ['REMOTE_ADDR' => uniqueIp()]));
ok(str_contains($complete->body(), 'cannot be used'), 'completion for a taken address fails honestly');
$graceAfter = pk_apply_filter('users.account.find_id', null, ['kernel' => $kernel, 'id' => (string)(pk_apply_filter('users.account.find', null, ['kernel' => $kernel, 'username' => 'grace'])['id'] ?? '')]);
ok(($graceAfter['data']['email'] ?? '') === 'grace@example.test', 'the account keeps its old address');
clearAccountSession();

// --- The retirement cascade ---------------------------------------------------------------

// A password change retires pending email changes.
$kernel = bootAccount($root);
loginUser($kernel, 'grace', $password);
$csrf = profileCsrf($kernel);
$kernel->handle(new Request('POST', '/account/email', [], [
    'csrf_token' => $csrf,
    'current_password' => $password,
    'new_email' => 'grace.next@example.test',
], ['REMOTE_ADDR' => uniqueIp()]));
$tokens = new \PageKitchen\Plugins\Account\Services\EmailChangeTokens(
    pk_apply_filter('database.connection', null, ['kernel' => $kernel])
);
$graceId = (string)(pk_apply_filter('users.account.find', null, ['kernel' => $kernel, 'username' => 'grace'])['id'] ?? '');
ok($tokens->pendingForAccount($graceId) !== null, 'the pending change exists before the password change');
$kernel->handle(new Request('POST', '/account/password', [], [
    'csrf_token' => $csrf,
    'current_password' => $password,
    'password' => 'grace new password 12',
    'confirm_password' => 'grace new password 12',
], ['REMOTE_ADDR' => uniqueIp()]));
ok($tokens->pendingForAccount($graceId) === null, 'a password change retires pending email changes');
clearAccountSession();

// A completed password reset retires pending email changes too: the owner
// regaining control must cut off any change requested under a hijacked
// session. Grace has no live session here — the reset arrives by mail,
// exactly like the real recovery path.
$kernel = bootAccount($root);
loginUser($kernel, 'grace', 'grace new password 12');
$csrf = profileCsrf($kernel);
$kernel->handle(new Request('POST', '/account/email', [], [
    'csrf_token' => $csrf,
    'current_password' => 'grace new password 12',
    'new_email' => 'grace.final@example.test',
], ['REMOTE_ADDR' => uniqueIp()]));
$tokens = new \PageKitchen\Plugins\Account\Services\EmailChangeTokens(
    pk_apply_filter('database.connection', null, ['kernel' => $kernel])
);
$graceId = (string)(pk_apply_filter('users.account.find', null, ['kernel' => $kernel, 'username' => 'grace'])['id'] ?? '');
ok($tokens->pendingForAccount($graceId) !== null, 'the pending change exists before the reset');
clearAccountSession();

// Request and complete a reset through the real flow.
$kernel = bootAccount($root);
$resetPage = $kernel->handle(new Request('GET', '/password-reset', [], [], []));
preg_match('/name="csrf_token" value="([^"]+)"/', $resetPage->body(), $resetCsrfMatch);
$kernel->handle(new Request('POST', '/password-reset', [], [
    'csrf_token' => $resetCsrfMatch[1] ?? '',
    'email' => 'grace@example.test',
], ['REMOTE_ADDR' => uniqueIp()]));
$resetToken = null;
foreach (outboxMessages($root) as $mail) {
    $decoded = quoted_printable_decode((string)file_get_contents($mail));
    if (preg_match('/password-reset\/confirm&(amp;)?token=([a-f0-9]{64})/', $decoded, $m)) {
        $resetToken = $m[2];
    }
}
ok(is_string($resetToken), 'the reset mail carries a token');
$confirmPage = $kernel->handle(new Request('GET', '/password-reset/confirm', ['token' => $resetToken], [], []));
preg_match('/name="csrf_token" value="([^"]+)"/', $confirmPage->body(), $resetConfirmCsrf);
$completeReset = $kernel->handle(new Request('POST', '/password-reset/confirm', [], [
    'csrf_token' => $resetConfirmCsrf[1] ?? '',
    'token' => $resetToken,
    'password' => 'grace recovered pass 1',
    'confirm_password' => 'grace recovered pass 1',
], ['REMOTE_ADDR' => uniqueIp()]));
ok(str_contains($completeReset->body(), 'password has been updated'), 'the reset completes');
ok($tokens->pendingForAccount($graceId) === null, 'a completed reset retires pending email changes');
clearAccountSession();

// --- Sessions overview and revocation -------------------------------------------------------

$kernel = bootAccount($root);
loginUser($kernel, 'ada', 'a second new password 1', true);
$emissions = \PageKitchen\Plugins\Auth\Services\RememberTokens::forKernel($kernel)->emittedCookies();
$adaCookie = end($emissions) ?: [];
ok(($adaCookie['value'] ?? '') !== '', 'the remembered login emits a chain cookie');

// A second chain from a "different device": separate login, separate cookie.
$firstCookieValue = (string)$adaCookie['value'];
clearAccountSession();
$kernel = bootAccount($root);
loginUser($kernel, 'ada', 'a second new password 1', true);
$emissions2 = \PageKitchen\Plugins\Auth\Services\RememberTokens::forKernel($kernel)->emittedCookies();
$secondCookie = end($emissions2) ?: [];
ok((string)($secondCookie['value'] ?? '') !== '' && (string)$secondCookie['value'] !== $firstCookieValue, 'the second device holds a distinct chain');

// The overview lists both chains; the presented one reads as this device.
$cookieName = \PageKitchen\Plugins\Auth\Services\RememberTokens::forKernel($kernel)->cookieName();
$_COOKIE[$cookieName] = (string)$secondCookie['value'];
$overview = $kernel->handle(new Request('GET', '/account', [], [], []));
ok(substr_count($overview->body(), 'account-session-detail') === 2, 'the overview lists both chains');
ok(str_contains($overview->body(), 'this device'), 'the presented chain reads as this device');

// Cross-account revocation is impossible: grace's selector in ada's form
// must not touch grace's chain. Grace signs in on her own device — the
// cookie jar is cleared first because a browser can hold only one remember
// cookie for the site, and presenting ada's here would make the login
// correctly delete ada's chain as an overwritten orphan.
clearAccountSession();
$kernel = bootAccount($root);
loginUser($kernel, 'grace', 'grace recovered pass 1', true);
$graceEmissions = \PageKitchen\Plugins\Auth\Services\RememberTokens::forKernel($kernel)->emittedCookies();
$graceCookie = end($graceEmissions) ?: [];
[$graceSelector] = array_pad(explode(':', (string)($graceCookie['value'] ?? '')), 2, '');
clearAccountSession();

$kernel = bootAccount($root);
loginUser($kernel, 'ada', 'a second new password 1');
$csrf = profileCsrf($kernel);
$kernel->handle(new Request('POST', '/account/sessions', [], [
    'csrf_token' => $csrf,
    'selector' => $graceSelector,
], ['REMOTE_ADDR' => uniqueIp()]));
$graceChains = \PageKitchen\Plugins\Auth\Services\RememberTokens::forKernel($kernel)->chainsForAccount(
    (string)(pk_apply_filter('users.account.find', null, ['kernel' => $kernel, 'username' => 'grace'])['id'] ?? '')
);
ok(is_array($graceChains) && count($graceChains) === 1, 'a foreign selector revokes nothing');

// Single revocation of the first chain: the second survives.
[$firstSelector] = array_pad(explode(':', $firstCookieValue), 2, '');
$kernel->handle(new Request('POST', '/account/sessions', [], [
    'csrf_token' => $csrf,
    'selector' => $firstSelector,
], ['REMOTE_ADDR' => uniqueIp()]));
$adaId = (string)(pk_apply_filter('users.account.find', null, ['kernel' => $kernel, 'username' => 'ada'])['id'] ?? '');
$adaChains = \PageKitchen\Plugins\Auth\Services\RememberTokens::forKernel($kernel)->chainsForAccount($adaId);
ok(is_array($adaChains) && count($adaChains) === 1 && ($adaChains[0]['selector'] ?? '') !== $firstSelector, 'single revocation removes exactly one chain');

// Revoke others: everything but the presented chain dies.
[$secondSelector] = array_pad(explode(':', (string)$secondCookie['value']), 2, '');
$_COOKIE[$cookieName] = (string)$secondCookie['value'];
$kernel->handle(new Request('POST', '/account/sessions', [], [
    'csrf_token' => $csrf,
    'revoke_others' => '1',
], ['REMOTE_ADDR' => uniqueIp()]));
$adaChains = \PageKitchen\Plugins\Auth\Services\RememberTokens::forKernel($kernel)->chainsForAccount($adaId);
$selectors = array_map(static fn(array $row): string => (string)$row['selector'], is_array($adaChains) ? $adaChains : []);
ok($selectors === [$secondSelector], 'revoking others keeps only the presented chain');
clearAccountSession();

// A revoked chain no longer resumes, even with its cookie intact.
$kernel = bootAccount($root);
loginUser($kernel, 'ada', 'a second new password 1', true);
$emissions3 = \PageKitchen\Plugins\Auth\Services\RememberTokens::forKernel($kernel)->emittedCookies();
$thirdCookie = end($emissions3) ?: [];
[$thirdSelector] = array_pad(explode(':', (string)$thirdCookie['value']), 2, '');
$csrf = profileCsrf($kernel);
$kernel->handle(new Request('POST', '/account/sessions', [], [
    'csrf_token' => $csrf,
    'selector' => $thirdSelector,
], ['REMOTE_ADDR' => uniqueIp()]));
// Browser restart with only the revoked chain's cookie.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
session_id('');
$_SESSION = [];
foreach (array_keys($_COOKIE) as $name) {
    unset($_COOKIE[$name]);
}
$_COOKIE[$cookieName] = (string)$thirdCookie['value'];
$resumeKernel = bootAccount($root);
$resumeUser = pk_apply_filter('auth.user', null, ['kernel' => $resumeKernel]);
ok($resumeUser === null, 'a revoked chain cannot resume authentication');
clearAccountSession();

// --- Extension sections -------------------------------------------------------------------------

$extensionRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account']);
$extensionKernel = bootAccount($extensionRoot);
migrateAccountSchema($extensionKernel);
createAccount($extensionKernel, 'ada', 'ada@example.test', $password);
loginUser($extensionKernel, 'ada', $password);
pk_register_filter('account.overview.sections', static function (array $sections): array {
    $sections[] = ['id' => 'fixture-ext', 'title' => 'Two-factor authentication', 'html' => '<p>extension-slot-output</p>'];
    return $sections;
});
$overview = $extensionKernel->handle(new Request('GET', '/account', [], [], []));
ok(str_contains($overview->body(), 'extension-slot-output') && str_contains($overview->body(), 'Two-factor authentication'), 'extension sections render on the overview');
clearAccountSession();

echo "\nResults: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
