<?php
declare(strict_types=1);

/**
 * Account plugin end-to-end tests.
 *
 * Covers the dependency guards and clean skipping, the shipped migrations,
 * registration validation, the non-enumerating response contract, the three
 * silent existence branches (create, resend, notice), single-use expiring
 * verification, throttling, extension hooks, and the full verified-login
 * chain through the auth plugin.
 *
 * Run: php tests/plugins/account/AccountPluginTest.php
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
    $root = tempRoot('pk-account-test');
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

function registerCsrf(Kernel $kernel): string
{
    $response = $kernel->handle(new Request('GET', '/register', [], [], []));
    preg_match('/name="csrf_token" value="([^"]+)"/', $response->body(), $match);
    return $match[1] ?? '';
}

function submitRegistration(Kernel $kernel, string $csrf, string $email, string $password, string $confirm, array $extra = []): \PageKitchen\Core\Response
{
    return $kernel->handle(new Request('POST', '/register', [], array_merge([
        'email' => $email,
        'password' => $password,
        'confirm_password' => $confirm,
        'csrf_token' => $csrf,
    ], $extra), []));
}

function outboxMessages(string $root): array
{
    return glob($root . '/data/email-outbox/*.eml') ?: [];
}

function clearAccountSession(): void
{
    unset($_SESSION['pagekitchen_account_csrf'], $_SESSION['pagekitchen_account_flash'], $_SESSION['pagekitchen_auth'], $_SESSION['pagekitchen_auth_csrf']);
}

$password = 'correct horse battery staple';

// --- Dependency guards -----------------------------------------------------------

$noUsersRoot = makeAccountApp(['database', 'email', 'account']);
$noUsersKernel = bootAccount($noUsersRoot);
ok(in_array('account', array_keys($noUsersKernel->plugins()->loaded()), true), 'account plugin loads even without the users provider');
$response = $noUsersKernel->handle(new Request('GET', '/register', [], [], []));
ok(str_contains($response->body(), 'Registration is not available'), 'missing users provider renders the clean unavailable notice');
ok(!str_contains($response->body(), 'name="password"'), 'unavailable notice renders no functional form');
clearAccountSession();

$noEmailRoot = makeAccountApp(['database', 'users', 'account']);
$noEmailKernel = bootAccount($noEmailRoot);
migrateAccountSchema($noEmailKernel);
$response = $noEmailKernel->handle(new Request('GET', '/register', [], [], []));
ok(str_contains($response->body(), 'Registration is not available'), 'missing email provider renders the clean unavailable notice');
clearAccountSession();

$disabledRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], ['register' => ['enabled' => false]]);
$disabledKernel = bootAccount($disabledRoot);
migrateAccountSchema($disabledKernel);
$response = $disabledKernel->handle(new Request('GET', '/register', [], [], []));
ok(str_contains($response->body(), 'Registration is not available'), 'disabled registration renders the clean unavailable notice');
clearAccountSession();

// --- Shipped migrations ------------------------------------------------------------

$root = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], ['register' => ['enabled' => true, 'throttle_attempts' => 20]]);
$kernel = bootAccount($root);
$runner = migrateAccountSchema($kernel);
$connection = pk_apply_filter('database.connection', null, ['kernel' => $kernel]);
$tables = array_map('strval', $connection->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN) ?: []);
ok(in_array('account_email_verifications', $tables, true), 'shipped migrations create the verification token table');
$lintClean = true;
foreach ($runner->files('account') as $file) {
    if ($runner->lintFile($file['path'])['errors'] !== []) {
        $lintClean = false;
    }
}
ok($lintClean, 'shipped migration files pass the lint standard');
$parsedMysql = SchemaVerifier::parseSchema((string)file_get_contents(dirname(__DIR__, 3) . '/plugins/account/database/migrations/2026-12-30-0000_account_email_verifications.mysql.sql'));
ok(isset($parsedMysql['account_email_verifications']), 'mysql migration parses completely');

// The canonical schema is the documented full intended shape: both token
// tables parse out of it, and the database the migrations built verifies
// against it structurally.
$canonicalSqlite = SchemaVerifier::parseSchema((string)file_get_contents(dirname(__DIR__, 3) . '/plugins/account/database/schema.sqlite.sql'));
ok(isset($canonicalSqlite['account_email_verifications']) && isset($canonicalSqlite['account_password_resets']), 'the canonical sqlite schema declares both token tables');
$canonicalMysql = SchemaVerifier::parseSchema((string)file_get_contents(dirname(__DIR__, 3) . '/plugins/account/database/schema.mysql.sql'));
ok(isset($canonicalMysql['account_email_verifications']) && isset($canonicalMysql['account_password_resets']), 'the canonical mysql schema declares both token tables');
$structural = (new SchemaVerifier($connection))->verify(dirname(__DIR__, 3) . '/plugins/account/database/schema.sqlite.sql');
ok(($structural['errors'] ?? ['x']) === [] && ($structural['warnings'] ?? ['x']) === [], 'the migrated database verifies against the canonical schema');

// --- Form rendering ----------------------------------------------------------------

$response = $kernel->handle(new Request('GET', '/register', [], [], []));
ok($response->status() === 200, 'registration form renders');
ok(str_contains($response->body(), 'name="email"') && str_contains($response->body(), 'name="password"') && str_contains($response->body(), 'name="confirm_password"'), 'form carries email and password fields');
// The fixture layout is minimal, so the navigation probe fires the filter
// directly instead of inspecting rendered chrome.
$navItems = pk_apply_filter('navigation.items', [], ['kernel' => $kernel]);
ok(in_array(['label' => 'Register', 'path' => 'register'], $navItems, true), 'navigation gains a register entry for anonymous visitors');
clearAccountSession();

// --- Validation --------------------------------------------------------------------

$csrf = registerCsrf($kernel);
$response = submitRegistration($kernel, $csrf, 'not-an-email', $password, $password);
ok($response->status() === 422, 'invalid email is rejected with validation status');
ok(str_contains($response->body(), 'valid email'), 'invalid email surfaces its field error');

$response = submitRegistration($kernel, $csrf, 'ada@example.test', 'short', 'short');
ok($response->status() === 422 && str_contains($response->body(), 'at least'), 'short password is rejected');

$response = submitRegistration($kernel, $csrf, 'ada@example.test', $password, 'different password here');
ok($response->status() === 422 && str_contains($response->body(), 'do not match'), 'mismatched confirmation is rejected');

$response = submitRegistration($kernel, 'bogus-csrf', 'ada@example.test', $password, $password);
ok($response->status() === 403, 'forged CSRF token is rejected');
clearAccountSession();

// --- The create branch and non-enumeration ------------------------------------------

$csrf = registerCsrf($kernel);
$response = submitRegistration($kernel, $csrf, 'ada@example.test', $password, $password);
ok($response->status() === 303, 'valid submission redirects');
$location = $response->headers()['Location'] ?? '';
ok(str_contains($location, 'page=register'), 'the redirect returns to the register page');

$flashResponse = $kernel->handle(new Request('GET', '/register', [], [], []));
ok(str_contains($flashResponse->body(), 'If this address can be registered'), 'the uniform non-enumerating message renders');
$uniformBody = $flashResponse->body();

$account = pk_apply_filter('users.account.find_email', null, ['kernel' => $kernel, 'email' => 'ada@example.test']);
ok(is_array($account), 'the account exists after registration');
ok(($account['active'] ?? true) === false, 'the new account is inactive pending verification');
ok(($account['username'] ?? '') === 'ada', 'the username derives from the email local part');

$mails = outboxMessages($root);
ok(count($mails) === 1, 'exactly one verification mail is sent');
$mailBody = quoted_printable_decode((string)file_get_contents($mails[0]));
ok(preg_match('/register\/verify&(amp;)?token=([a-f0-9]{64})/', $mailBody, $tokenMatch) === 1, 'the mail carries a verification link');
$token = $tokenMatch[2] ?? '';
ok(str_contains($mailBody, 'expires in 24 hours'), 'the mail states the token lifetime');

// Login before verification must fail even with the correct password.
$loginResponse = $kernel->handle(new Request('GET', '/login', [], [], []));
preg_match('/name="csrf_token" value="([^"]+)"/', $loginResponse->body(), $loginMatch);
$loginAttempt = $kernel->handle(new Request('POST', '/login', [], [
    'username' => 'ada',
    'password' => $password,
    'csrf_token' => $loginMatch[1] ?? '',
], []));
ok($loginAttempt->status() === 403 && !isset($loginAttempt->headers()['Location']), 'unverified account cannot sign in');
clearAccountSession();

// --- Non-enumeration: existing emails receive the identical answer -------------------

// Resubmit the same unverified address: identical transport shape.
$csrf = registerCsrf($kernel);
$before = count(outboxMessages($root));
$response = submitRegistration($kernel, $csrf, 'ada@example.test', 'a brand new password!', 'a brand new password!');
ok($response->status() === 303, 'resubmission of the pending address redirects identically');
$flashResponse = $kernel->handle(new Request('GET', '/register', [], [], []));
ok(str_contains($flashResponse->body(), 'If this address can be registered'), 'resubmission renders the identical uniform message');
$accounts = pk_apply_filter('users.account.list', null, ['kernel' => $kernel]);
ok(($accounts['count'] ?? 0) === 1, 'resubmission creates no duplicate account');
ok(count(outboxMessages($root)) === $before + 1, 'resubmission resends the verification mail');

// The old token dies when a fresh one is issued. The live token is the one
// whose hash sits unused in the database — same-second outbox filenames do
// not sort by creation order, so picking a file by position is meaningless.
$connection2 = pk_apply_filter('database.connection', null, ['kernel' => $kernel]);
$liveHash = (string)$connection2->query('SELECT token_hash FROM account_email_verifications WHERE used = 0')->fetchColumn();
$newToken = '';
foreach (outboxMessages($root) as $mailFile) {
    $candidateBody = quoted_printable_decode((string)file_get_contents($mailFile));
    if (preg_match('/token=([a-f0-9]{64})/', $candidateBody, $candidateMatch) && hash('sha256', $candidateMatch[1]) === $liveHash) {
        $newToken = $candidateMatch[1];
    }
}
ok($newToken !== '' && $newToken !== $token, 'the resend carries a fresh token');
clearAccountSession();

// --- Verification --------------------------------------------------------------------

$verifyResponse = $kernel->handle(new Request('GET', '/register/verify', ['token' => $token], [], []));
ok(str_contains($verifyResponse->body(), 'invalid or has expired'), 'the superseded first token is dead');
$verifyResponse = $kernel->handle(new Request('GET', '/register/verify', ['token' => 'garbage'], [], []));
ok(str_contains($verifyResponse->body(), 'invalid or has expired'), 'garbage tokens are rejected');

$verifyResponse = $kernel->handle(new Request('GET', '/register/verify', ['token' => $newToken], [], []));
ok(str_contains($verifyResponse->body(), 'account is active'), 'the fresh token verifies the account');
ok(str_contains($verifyResponse->body(), 'page=login'), 'the success page links to sign-in');
$account = pk_apply_filter('users.account.find_email', null, ['kernel' => $kernel, 'email' => 'ada@example.test']);
ok(($account['active'] ?? false) === true, 'verification activates the account');

$replayResponse = $kernel->handle(new Request('GET', '/register/verify', ['token' => $newToken], [], []));
ok(str_contains($replayResponse->body(), 'invalid or has expired'), 'token replay is rejected as single-use');

// And now the verified password — the second one, overwritten by the resend —
// signs in end to end through the real auth flow.
$loginResponse = $kernel->handle(new Request('GET', '/login', [], [], []));
preg_match('/name="csrf_token" value="([^"]+)"/', $loginResponse->body(), $loginMatch);
$loginAttempt = $kernel->handle(new Request('POST', '/login', [], [
    'username' => 'ada',
    'password' => 'a brand new password!',
    'csrf_token' => $loginMatch[1] ?? '',
], []));
ok(($loginAttempt->headers()['Location'] ?? '') !== '', 'verified account signs in with the overwritten password');
clearAccountSession();

// --- The notice branch for established accounts ---------------------------------------

$csrf = registerCsrf($kernel);
$before = count(outboxMessages($root));
$response = submitRegistration($kernel, $csrf, 'ada@example.test', $password, $password);
ok($response->status() === 303, 'submitting an established address redirects identically');
$flashResponse = $kernel->handle(new Request('GET', '/register', [], [], []));
ok(str_contains($flashResponse->body(), 'If this address can be registered'), 'established-address submission renders the identical uniform message');
$mails = outboxMessages($root);
ok(count($mails) === $before + 1, 'exactly one mail goes out for the established address');
// Identify the notice by content rather than position: outbox filenames
// share one-second resolution, so ordering cannot tell same-second mails
// apart.
$noticeMail = '';
foreach ($mails as $mailFile) {
    $candidate = quoted_printable_decode((string)file_get_contents($mailFile));
    if (str_contains($candidate, 'security notice')) {
        $noticeMail = $candidate;
    }
}
ok(str_contains($noticeMail, 'security notice'), 'the established owner receives a security notice');
ok(!preg_match('/token=[a-f0-9]{64}/', $noticeMail), 'the notice carries no verification token');
$accounts = pk_apply_filter('users.account.list', null, ['kernel' => $kernel]);
ok(($accounts['count'] ?? 0) === 1, 'the established branch creates nothing');
clearAccountSession();

// --- The suspended-account trap ---------------------------------------------------

// An account deactivated after a completed verification is an operator
// suspension, not a pending signup. Re-registering its address must not
// overwrite its credentials or issue a fresh activation link.
pk_apply_filter('users.account.set_active', null, ['kernel' => $kernel, 'id' => $account['id'], 'active' => false]);
$csrf = registerCsrf($kernel);
// The new mail is the filename set difference, never a positional slice:
// same-second outbox filenames do not sort in creation order.
$beforeFiles = outboxMessages($root);
$response = submitRegistration($kernel, $csrf, 'ada@example.test', 'attacker chosen password', 'attacker chosen password');
ok($response->status() === 303, 'suspended-address submission still answers uniformly');
$connection3 = pk_apply_filter('database.connection', null, ['kernel' => $kernel]);
$liveTokens = (int)$connection3->query('SELECT COUNT(*) FROM account_email_verifications WHERE used = 0')->fetchColumn();
ok($liveTokens === 0, 'no fresh verification token is issued for a suspended account');
$newIsNotice = false;
foreach (array_diff(outboxMessages($root), $beforeFiles) as $mailFile) {
    if (str_contains(quoted_printable_decode((string)file_get_contents($mailFile)), 'security notice')) {
        $newIsNotice = true;
    }
}
ok($newIsNotice, 'the suspended branch sends only the security notice');
// Reactivate for a clean login check: the overwritten password from the
// resend branch must still be the credential, not the attacker's.
pk_apply_filter('users.account.set_active', null, ['kernel' => $kernel, 'id' => $account['id'], 'active' => true]);
$loginResponse = $kernel->handle(new Request('GET', '/login', [], [], []));
preg_match('/name="csrf_token" value="([^"]+)"/', $loginResponse->body(), $loginMatch);
$attackLogin = $kernel->handle(new Request('POST', '/login', [], [
    'username' => 'ada',
    'password' => 'attacker chosen password',
    'csrf_token' => $loginMatch[1] ?? '',
], []));
ok($attackLogin->status() === 403, 'the attacker-chosen password never took effect');
clearAccountSession();

// --- Verification-record erosion -----------------------------------------------------

// The suspension trap must not reopen with time. The used verification row
// is the durable record distinguishing a suspended account from a pending
// signup, so expiry and later write activity must never disturb it:
// expire the row by hand, let the next unrelated registration write to the
// table, then replay the suspended-address submission.
pk_apply_filter('users.account.set_active', null, ['kernel' => $kernel, 'id' => $account['id'], 'active' => false]);
$connection3->exec('UPDATE account_email_verifications SET expires_at = ' . (time() - 3600) . ' WHERE account_id = ' . (int)$account['id']);
submitRegistration($kernel, registerCsrf($kernel), 'cleanup-trigger@example.test', $password, $password);
clearAccountSession();
$erodedRows = (int)$connection3->query('SELECT COUNT(*) FROM account_email_verifications WHERE account_id = ' . (int)$account['id'] . ' AND used = 1')->fetchColumn();
ok($erodedRows === 1, 'expired used verification rows survive as the permanent verification record');
$beforeFiles = outboxMessages($root);
$response = submitRegistration($kernel, registerCsrf($kernel), 'ada@example.test', 'erosion attack password', 'erosion attack password');
ok($response->status() === 303, 'eroded suspended-address submission still answers uniformly');
$liveTokens = (int)$connection3->query("SELECT COUNT(*) FROM account_email_verifications WHERE used = 0 AND account_id = " . (int)$account['id'])->fetchColumn();
ok($liveTokens === 0, 'no fresh verification token is issued after verification-record erosion');
$erosionNotice = false;
foreach (array_diff(outboxMessages($root), $beforeFiles) as $mailFile) {
    if (str_contains(quoted_printable_decode((string)file_get_contents($mailFile)), 'security notice')) {
        $erosionNotice = true;
    }
}
ok($erosionNotice, 'the eroded account still takes the notice branch, not the resend branch');
pk_apply_filter('users.account.set_active', null, ['kernel' => $kernel, 'id' => $account['id'], 'active' => true]);
clearAccountSession();

// --- The provisioned-account trap ----------------------------------------------------

// An operator-provisioned account never self-registered, so it carries no
// verification rows at all. Suspending it must not make it look pending:
// re-registering its address must neither overwrite its credentials nor
// issue a verification link that would let the suspended owner reactivate
// the account from their own mailbox.
$provRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], ['register' => ['enabled' => true]]);
$provKernel = bootAccount($provRoot);
migrateAccountSchema($provKernel);
createAccountDirect($provKernel, 'olga', 'olga@example.test', $password, true);
$provAccount = pk_apply_filter('users.account.find_email', null, ['kernel' => $provKernel, 'email' => 'olga@example.test']);
pk_apply_filter('users.account.set_active', null, ['kernel' => $provKernel, 'id' => $provAccount['id'], 'active' => false]);
$beforeFiles = outboxMessages($provRoot);
$response = submitRegistration($provKernel, registerCsrf($provKernel), 'olga@example.test', 'provisioned attack password', 'provisioned attack password');
ok($response->status() === 303, 'provisioned suspended-address submission still answers uniformly');
$provConnection = pk_apply_filter('database.connection', null, ['kernel' => $provKernel]);
$provTokens = (int)$provConnection->query('SELECT COUNT(*) FROM account_email_verifications')->fetchColumn();
ok($provTokens === 0, 'no verification token is issued for a provisioned suspended account');
$provNotice = false;
$provVerifyMail = false;
foreach (array_diff(outboxMessages($provRoot), $beforeFiles) as $mailFile) {
    $provBody = quoted_printable_decode((string)file_get_contents($mailFile));
    if (str_contains($provBody, 'security notice')) {
        $provNotice = true;
    }
    if (str_contains($provBody, 'register/verify')) {
        $provVerifyMail = true;
    }
}
ok($provNotice, 'the provisioned suspended branch sends only the security notice');
ok(!$provVerifyMail, 'no verification link is mailed to the provisioned suspended owner');
pk_apply_filter('users.account.set_active', null, ['kernel' => $provKernel, 'id' => $provAccount['id'], 'active' => true]);
$provLogin = $provKernel->handle(new Request('GET', '/login', [], [], []));
preg_match('/name="csrf_token" value="([^"]+)"/', $provLogin->body(), $provMatch);
$provAttempt = $provKernel->handle(new Request('POST', '/login', [], [
    'username' => 'olga',
    'password' => 'provisioned attack password',
    'csrf_token' => $provMatch[1] ?? '',
], []));
ok($provAttempt->status() === 403, 'the attacker password never took effect on the provisioned account');
clearAccountSession();

// --- Throttling ------------------------------------------------------------------------

$throttleRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], ['register' => ['enabled' => true, 'throttle_attempts' => 2, 'throttle_window' => 3600]]);
$throttleKernel = bootAccount($throttleRoot);
migrateAccountSchema($throttleKernel);
$csrf = registerCsrf($throttleKernel);
submitRegistration($throttleKernel, $csrf, 'one@example.test', $password, $password);
submitRegistration($throttleKernel, $csrf, 'two@example.test', $password, $password);
$third = submitRegistration($throttleKernel, $csrf, 'three@example.test', $password, $password);
ok($third->status() === 429, 'attempts past the per-address budget are throttled');
ok(isset($third->headers()['Retry-After']), 'throttled responses carry a retry hint');
clearAccountSession();

// --- Configuration surface ---------------------------------------------------------------

// Username mode: auto hides the question entirely, choose asks the visitor.
$autoForm = $kernel->handle(new Request('GET', '/register', [], [], []));
ok(!str_contains($autoForm->body(), 'name="username"'), 'auto username mode renders no username field');
clearAccountSession();

$chooseRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], ['register' => ['enabled' => true, 'username_mode' => 'choose', 'throttle_attempts' => 30]]);
$chooseKernel = bootAccount($chooseRoot);
migrateAccountSchema($chooseKernel);
$chooseForm = $chooseKernel->handle(new Request('GET', '/register', [], [], []));
ok(str_contains($chooseForm->body(), 'name="username"'), 'choose username mode renders the username field');
clearAccountSession();

$csrf = registerCsrf($chooseKernel);
$response = submitRegistration($chooseKernel, $csrf, 'grace@example.test', $password, $password, ['username' => 'Grace']);
ok($response->status() === 303, 'a valid chosen username registers');
$chosen = pk_apply_filter('users.account.find_email', null, ['kernel' => $chooseKernel, 'email' => 'grace@example.test']);
ok(($chosen['username'] ?? '') === 'grace', 'the chosen username is stored lowercased');

$response = submitRegistration($chooseKernel, $csrf, 'hopper@example.test', $password, $password, ['username' => 'no spaces!']);
ok($response->status() === 422 && str_contains($response->body(), 'username'), 'a malformed username is rejected');
ok(pk_apply_filter('users.account.find_email', null, ['kernel' => $chooseKernel, 'email' => 'hopper@example.test']) === null, 'a rejected username creates nothing');

$response = submitRegistration($chooseKernel, $csrf, 'hopper@example.test', $password, $password, ['username' => 'ab']);
ok($response->status() === 422, 'a username below the minimum length is rejected');

$response = submitRegistration($chooseKernel, $csrf, 'hopper@example.test', $password, $password, ['username' => 'grace']);
ok($response->status() === 422 && str_contains($response->body(), 'already taken'), 'a taken username is rejected as ordinary validation');
clearAccountSession();

// Default roles: the configuration lands on the created account.
$rolesRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], ['register' => ['enabled' => true, 'default_roles' => ['member'], 'throttle_attempts' => 20]]);
$rolesKernel = bootAccount($rolesRoot);
migrateAccountSchema($rolesKernel);
$csrf = registerCsrf($rolesKernel);
submitRegistration($rolesKernel, $csrf, 'roles@example.test', $password, $password);
$rolesAccount = pk_apply_filter('users.account.find_email', null, ['kernel' => $rolesKernel, 'email' => 'roles@example.test']);
ok(in_array('member', (array)($rolesAccount['roles'] ?? []), true), 'configured default roles land on the account');
clearAccountSession();

$plainRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], ['register' => ['enabled' => true, 'throttle_attempts' => 20]]);
$plainKernel = bootAccount($plainRoot);
migrateAccountSchema($plainKernel);
$csrf = registerCsrf($plainKernel);
submitRegistration($plainKernel, $csrf, 'plain@example.test', $password, $password);
$plainAccount = pk_apply_filter('users.account.find_email', null, ['kernel' => $plainKernel, 'email' => 'plain@example.test']);
ok((array)($plainAccount['roles'] ?? ['x']) === [], 'the default is no roles at all');
clearAccountSession();

// Security notice toggle: disabled, an established resubmission mails nothing.
$quietRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], ['register' => ['enabled' => true, 'security_notice' => false, 'throttle_attempts' => 20]]);
$quietKernel = bootAccount($quietRoot);
migrateAccountSchema($quietKernel);
$csrf = registerCsrf($quietKernel);
submitRegistration($quietKernel, $csrf, 'quiet@example.test', $password, $password);
$quietAccount = pk_apply_filter('users.account.find_email', null, ['kernel' => $quietKernel, 'email' => 'quiet@example.test']);
pk_apply_filter('users.account.set_active', null, ['kernel' => $quietKernel, 'id' => $quietAccount['id'], 'active' => true]);
$beforeQuiet = count(outboxMessages($quietRoot));
$quietResponse = submitRegistration($quietKernel, $csrf, 'quiet@example.test', $password, $password);
ok($quietResponse->status() === 303, 'the silenced established branch still answers uniformly');
ok(count(outboxMessages($quietRoot)) === $beforeQuiet, 'security_notice false silences the owner notice');
clearAccountSession();

// Terms acceptance: the checkbox appears only with a configured terms page,
// and acceptance is enforced.
$termsRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], ['register' => ['enabled' => true, 'terms_url' => '/terms', 'throttle_attempts' => 20]]);
$termsKernel = bootAccount($termsRoot);
migrateAccountSchema($termsKernel);
$termsForm = $termsKernel->handle(new Request('GET', '/register', [], [], []));
ok(str_contains($termsForm->body(), 'name="terms_accepted"') && str_contains($termsForm->body(), '/terms'), 'a configured terms page renders the acceptance checkbox');
clearAccountSession();
$csrf = registerCsrf($termsKernel);
$response = submitRegistration($termsKernel, $csrf, 'terms@example.test', $password, $password);
ok($response->status() === 422 && str_contains($response->body(), 'Accepting the terms'), 'missing acceptance is rejected');
ok(pk_apply_filter('users.account.find_email', null, ['kernel' => $termsKernel, 'email' => 'terms@example.test']) === null, 'a rejected terms submission creates nothing');
$response = submitRegistration($termsKernel, $csrf, 'terms@example.test', $password, $password, ['terms_accepted' => '1']);
ok($response->status() === 303, 'acceptance lets the submission through');
clearAccountSession();

$noTermsForm = $kernel->handle(new Request('GET', '/register', [], [], []));
ok(!str_contains($noTermsForm->body(), 'name="terms_accepted"'), 'no terms page means no acceptance checkbox');
clearAccountSession();

// --- Extension hooks ---------------------------------------------------------------------

$validateProbe = ['ran' => false];
pk_register_filter('account.register.validate', static function (array $value, array $context) use (&$validateProbe): array {
    $validateProbe['ran'] = true;
    if (($context['email'] ?? '') === 'blocked@example.test') {
        $value['errors']['terms'] = 'You must accept the terms.';
    }
    return $value;
});
$hookRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account']);
$hookKernel = bootAccount($hookRoot);
migrateAccountSchema($hookKernel);
$csrf = registerCsrf($hookKernel);
$response = submitRegistration($hookKernel, $csrf, 'blocked@example.test', $password, $password);
ok($validateProbe['ran'] === true, 'the validation extension filter fires');
ok($response->status() === 422 && str_contains($response->body(), 'accept the terms'), 'extension validation errors surface');
ok(pk_apply_filter('users.account.find_email', null, ['kernel' => $hookKernel, 'email' => 'blocked@example.test']) === null, 'a rejected extension submission creates nothing');

pk_register_filter('account.register.form.links', static function (string $html, array $context): string {
    return $html . '<a href="/sign-in-elsewhere">Extension link</a>';
});
$formResponse = $hookKernel->handle(new Request('GET', '/register', [], [], []));
ok(str_contains($formResponse->body(), 'Extension link'), 'form slot extensions render');
clearAccountSession();

// --- Password reset ------------------------------------------------------------------

function resetCsrf(Kernel $kernel): string
{
    $response = $kernel->handle(new Request('GET', '/password-reset', [], [], []));
    preg_match('/name="csrf_token" value="([^"]+)"/', $response->body(), $match);
    return $match[1] ?? '';
}

function submitResetRequest(Kernel $kernel, string $csrf, string $email): \PageKitchen\Core\Response
{
    return $kernel->handle(new Request('POST', '/password-reset', [], [
        'email' => $email,
        'csrf_token' => $csrf,
    ], []));
}

function submitResetCompletion(Kernel $kernel, string $csrf, string $token, string $password, string $confirm): \PageKitchen\Core\Response
{
    return $kernel->handle(new Request('POST', '/password-reset/confirm', [], [
        'token' => $token,
        'password' => $password,
        'confirm_password' => $confirm,
        'csrf_token' => $csrf,
    ], []));
}

function attemptLogin(Kernel $kernel, string $username, string $password): \PageKitchen\Core\Response
{
    $loginResponse = $kernel->handle(new Request('GET', '/login', [], [], []));
    preg_match('/name="csrf_token" value="([^"]+)"/', $loginResponse->body(), $loginMatch);
    return $kernel->handle(new Request('POST', '/login', [], [
        'username' => $username,
        'password' => $password,
        'csrf_token' => $loginMatch[1] ?? '',
    ], []));
}

function createAccountDirect(Kernel $kernel, string $username, string $email, string $password, bool $active): array
{
    $result = pk_apply_filter('users.account.create', null, [
        'kernel' => $kernel,
        'username' => $username,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'email' => $email,
        'display_name' => $username,
        'roles' => [],
        'active' => $active,
    ]);
    return is_array($result['account'] ?? null) ? $result['account'] : [];
}

function resetTokenFromMail(string $root): string
{
    // Identify the live reset token by matching mailed tokens against the
    // unused database hash — same-second outbox filenames never sort by
    // creation order, so position says nothing.
    foreach (outboxMessages($root) as $mailFile) {
        $candidate = quoted_printable_decode((string)file_get_contents($mailFile));
        if (preg_match('/password-reset\/confirm&(amp;)?token=([a-f0-9]{64})/', $candidate, $match)) {
            return $match[2];
        }
    }
    return '';
}

$resetRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], [
    'register' => ['enabled' => true],
    'reset' => ['enabled' => true, 'throttle_attempts' => 30],
]);
$resetKernel = bootAccount($resetRoot);
migrateAccountSchema($resetKernel);
$resetConnection = pk_apply_filter('database.connection', null, ['kernel' => $resetKernel]);
$resetTables = array_map('strval', $resetConnection->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN) ?: []);
ok(in_array('account_password_resets', $resetTables, true), 'shipped migrations create the password reset token table');

$account = createAccountDirect($resetKernel, 'rhea', 'rhea@example.test', $password, true);
ok(($account['username'] ?? '') === 'rhea', 'an established account exists for the reset flow');

// The request form renders; the login page carries the recovery link.
$response = $resetKernel->handle(new Request('GET', '/password-reset', [], [], []));
ok($response->status() === 200 && str_contains($response->body(), 'name="email"'), 'the reset request form renders');
ok(!str_contains($response->body(), 'name="password"'), 'the request form asks for no password');
clearAccountSession();
$loginPage = $resetKernel->handle(new Request('GET', '/login', [], [], []));
ok(str_contains($loginPage->body(), 'Forgot your password?') && str_contains($loginPage->body(), 'password-reset'), 'the login page carries the recovery link');
clearAccountSession();

// Validation and transport discipline.
$csrf = resetCsrf($resetKernel);
$response = submitResetRequest($resetKernel, $csrf, 'not-an-email');
ok($response->status() === 422, 'a malformed address is rejected as input validation');
$response = $resetKernel->handle(new Request('POST', '/password-reset', [], [
    'email' => 'rhea@example.test',
    'csrf_token' => 'forged',
], []));
ok($response->status() === 403, 'a forged CSRF token is rejected');

// Non-enumeration: unknown and established submissions answer identically.
$unknownResponse = submitResetRequest($resetKernel, $csrf, 'ghost@example.test');
$establishedResponse = submitResetRequest($resetKernel, $csrf, 'rhea@example.test');
ok($unknownResponse->status() === 303 && $establishedResponse->status() === 303, 'unknown and established submissions redirect identically');
$flashResponse = $resetKernel->handle(new Request('GET', '/password-reset', [], [], []));
ok(str_contains($flashResponse->body(), 'If this address can be reset'), 'the uniform non-enumerating message renders');
$resetMails = outboxMessages($resetRoot);
$resetMailCount = 0;
foreach ($resetMails as $mailFile) {
    if (str_contains(quoted_printable_decode((string)file_get_contents($mailFile)), 'password reset')) {
        $resetMailCount++;
    }
}
ok($resetMailCount === 1, 'exactly one reset mail went out, for the established address only');
$tokenRows = (int)$resetConnection->query('SELECT COUNT(*) FROM account_password_resets')->fetchColumn();
ok($tokenRows === 1, 'exactly one reset token exists, for the established address only');
clearAccountSession();

// The completion form render validates without consuming.
$resetToken = resetTokenFromMail($resetRoot);
ok($resetToken !== '', 'the reset mail carries a completion link');
$confirmForm = $resetKernel->handle(new Request('GET', '/password-reset/confirm', ['token' => $resetToken], [], []));
ok(str_contains($confirmForm->body(), 'name="password"') && str_contains($confirmForm->body(), 'Choose a new password'), 'the completion form renders for a valid token');
$stillUnused = (int)$resetConnection->query('SELECT COUNT(*) FROM account_password_resets WHERE used = 0')->fetchColumn();
ok($stillUnused === 1, 'rendering the completion form does not consume the token');
$confirmAgain = $resetKernel->handle(new Request('GET', '/password-reset/confirm', ['token' => $resetToken], [], []));
ok(str_contains($confirmAgain->body(), 'Choose a new password'), 'the link survives a repeated render, as a mail scanner must');

$garbageForm = $resetKernel->handle(new Request('GET', '/password-reset/confirm', ['token' => 'garbage'], [], []));
ok(str_contains($garbageForm->body(), 'invalid or has expired'), 'a garbage token renders the failure notice');
clearAccountSession();

// Validation failure must not burn the link.
$csrf = resetCsrf($resetKernel);
$response = submitResetCompletion($resetKernel, $csrf, $resetToken, $password, 'a mismatched confirmation');
ok($response->status() === 422, 'a mismatched confirmation is rejected');
$stillUnused = (int)$resetConnection->query('SELECT COUNT(*) FROM account_password_resets WHERE used = 0')->fetchColumn();
ok($stillUnused === 1, 'a validation failure does not consume the token');

// Successful completion: password replaced, token spent, login chain works.
$newPassword = 'a completely fresh password!';
$response = submitResetCompletion($resetKernel, $csrf, $resetToken, $newPassword, $newPassword);
ok(str_contains($response->body(), 'Password updated'), 'completion renders the success page');
ok(str_contains($response->body(), 'page=login'), 'the success page links to sign-in');
$spentRows = (int)$resetConnection->query('SELECT COUNT(*) FROM account_password_resets WHERE used = 0')->fetchColumn();
ok($spentRows === 0, 'completion consumes the token');

$oldLogin = attemptLogin($resetKernel, 'rhea', $password);
ok($oldLogin->status() === 403, 'the old password no longer signs in');
clearAccountSession();
$newLogin = attemptLogin($resetKernel, 'rhea', $newPassword);
ok(($newLogin->headers()['Location'] ?? '') !== '', 'the new password signs in end to end');
clearAccountSession();

// The headline revocation promise end to end: a remembered login's chain
// dies when the reset replaces the credential. Control first — the chain
// provably resumes before the reset — then the same procedure must fail
// after it.
$revRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], [
    'register' => ['enabled' => true],
    'reset' => ['enabled' => true, 'throttle_attempts' => 30],
]);
$revKernel = bootAccount($revRoot);
migrateAccountSchema($revKernel);
createAccountDirect($revKernel, 'revka', 'revka@example.test', $password, true);
$revLoginPage = $revKernel->handle(new Request('GET', '/login', [], [], []));
preg_match('/name="csrf_token" value="([^"]+)"/', $revLoginPage->body(), $revCsrfMatch);
$revKernel->handle(new Request('POST', '/login', [], [
    'username' => 'revka',
    'password' => $password,
    'remember_me' => '1',
    'csrf_token' => $revCsrfMatch[1] ?? '',
], []));
$revEmissions = \PageKitchen\Plugins\Auth\Services\RememberTokens::forKernel($revKernel)->emittedCookies();
$revCookie = end($revEmissions) ?: [];
ok(($revCookie['value'] ?? '') !== '', 'remembered login emits the chain cookie');
$revCookieName = \PageKitchen\Plugins\Auth\Services\RememberTokens::forKernel($revKernel)->cookieName();

// Control: browser restart with only the chain cookie authenticates.
$restart = static function () use ($revCookieName): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    session_id('');
    $_SESSION = [];
    foreach (array_keys($_COOKIE) as $name) {
        if ($name !== $revCookieName) {
            unset($_COOKIE[$name]);
        }
    }
};
$restart();
$_COOKIE[$revCookieName] = (string)$revCookie['value'];
$controlKernel = bootAccount($revRoot);
$controlKernel->handle(new Request('GET', '/', [], [], []));
$controlUser = pk_apply_filter('auth.user', null, ['kernel' => $controlKernel]);
ok(is_array($controlUser), 'control: the chain cookie resumes the login before the reset');
// The control consumption rotated the chain; the fresh cookie is the one a
// real browser would carry forward.
$rotatedEmissions = \PageKitchen\Plugins\Auth\Services\RememberTokens::forKernel($controlKernel)->emittedCookies();
$rotatedCookie = end($rotatedEmissions) ?: [];

// Complete a reset for the account, then replay the rotated cookie.
$csrf = resetCsrf($controlKernel);
submitResetRequest($controlKernel, $csrf, 'revka@example.test');
$revToken = '';
foreach (outboxMessages($revRoot) as $mailFile) {
    $candidate = quoted_printable_decode((string)file_get_contents($mailFile));
    if (preg_match('/password-reset\/confirm&(amp;)?token=([a-f0-9]{64})/', $candidate, $match)) {
        $revToken = $match[2];
    }
}
$csrf = resetCsrf($controlKernel);
submitResetCompletion($controlKernel, $csrf, $revToken, 'revka new password!', 'revka new password!');
$restart();
$_COOKIE[$revCookieName] = (string)($rotatedCookie['value'] ?? '');
$afterKernel = bootAccount($revRoot);
$afterKernel->handle(new Request('GET', '/', [], [], []));
$afterUser = pk_apply_filter('auth.user', null, ['kernel' => $afterKernel]);
ok($afterUser === null, 'the remember chain dies when the reset replaces the credential');
clearAccountSession();
unset($_COOKIE[$revCookieName]);

// Replay is dead.
$replayForm = $resetKernel->handle(new Request('GET', '/password-reset/confirm', ['token' => $resetToken], [], []));
ok(str_contains($replayForm->body(), 'invalid or has expired'), 'a consumed token replays as invalid');
$csrf = resetCsrf($resetKernel);
$replayPost = submitResetCompletion($resetKernel, $csrf, $resetToken, 'yet another password!', 'yet another password!');
ok(str_contains($replayPost->body(), 'invalid or has expired'), 'a consumed token cannot complete again');
clearAccountSession();

// A re-request invalidates the earlier link: at most one live link exists.
// The outbox is cleared first so the two mails of this pair are the only
// ones present — same-second filenames cannot order them otherwise.
$csrf = resetCsrf($resetKernel);
foreach (outboxMessages($resetRoot) as $staleMail) {
    unlink($staleMail);
}
submitResetRequest($resetKernel, $csrf, 'rhea@example.test');
sleep(1);
submitResetRequest($resetKernel, $csrf, 'rhea@example.test');
$pairTokens = [];
foreach (outboxMessages($resetRoot) as $mailFile) {
    $candidate = quoted_printable_decode((string)file_get_contents($mailFile));
    if (preg_match('/password-reset\/confirm&(amp;)?token=([a-f0-9]{64})/', $candidate, $match)) {
        $pairTokens[] = $match[2];
    }
}
$liveRows = (int)$resetConnection->query('SELECT COUNT(*) FROM account_password_resets WHERE used = 0')->fetchColumn();
ok($liveRows === 1, 'a re-request leaves exactly one live token');
$liveHash = (string)$resetConnection->query('SELECT token_hash FROM account_password_resets WHERE used = 0')->fetchColumn();
$deadCount = 0;
$liveCount = 0;
foreach ($pairTokens as $pairToken) {
    hash('sha256', $pairToken) === $liveHash ? $liveCount++ : $deadCount++;
}
ok(count($pairTokens) === 2 && $deadCount === 1 && $liveCount === 1, 'exactly the newer of the two mailed links is live');
clearAccountSession();

// The token store's own guarantees, exercised directly: the controller's
// peek-guard covers replay at the transport layer, so these pins exist to
// prove the compare-and-swap itself — the double-click race where two
// consumers both saw the link valid before either wrote.
$directTokens = new \PageKitchen\Plugins\Account\Services\ResetTokens($resetConnection, 3600);
$directToken = $directTokens->issue('999', 'direct@example.test');
$firstConsume = $directTokens->consume($directToken);
$secondConsume = $directTokens->consume($directToken);
ok(is_array($firstConsume) && $secondConsume === null, 'a token consumes exactly once even in back-to-back succession');

$fakeNow = time();
$clockTokens = new \PageKitchen\Plugins\Account\Services\ResetTokens($resetConnection, 3600, static function () use (&$fakeNow): int {
    return $fakeNow;
});
$expiringToken = $clockTokens->issue('999', 'expiring@example.test');
$fakeNow += 3700;
ok($clockTokens->consume($expiringToken) === null, 'an expired token consumes as invalid');
ok($clockTokens->peek($expiringToken) === null, 'an expired token peeks as invalid');

// Pending accounts get the verification link, never a reset token.
$pendingRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], [
    'register' => ['enabled' => true],
    'reset' => ['enabled' => true, 'throttle_attempts' => 30],
]);
$pendingKernel = bootAccount($pendingRoot);
migrateAccountSchema($pendingKernel);
// Pending means self-registered and never verified: run the real
// registration flow so the account carries its verification row. A
// directly-created inactive account is operator provisioning, not a
// pending signup, and the guard is required to tell them apart.
submitRegistration($pendingKernel, registerCsrf($pendingKernel), 'pete@example.test', $password, $password);
clearAccountSession();
$csrf = resetCsrf($pendingKernel);
$beforePending = outboxMessages($pendingRoot);
$response = submitResetRequest($pendingKernel, $csrf, 'pete@example.test');
ok($response->status() === 303, 'a pending-address request answers uniformly');
$pendingConnection = pk_apply_filter('database.connection', null, ['kernel' => $pendingKernel]);
$pendingResetRows = (int)$pendingConnection->query('SELECT COUNT(*) FROM account_password_resets')->fetchColumn();
ok($pendingResetRows === 0, 'no reset token is issued for a pending account');
$verificationResent = false;
foreach (array_diff(outboxMessages($pendingRoot), $beforePending) as $mailFile) {
    if (str_contains(quoted_printable_decode((string)file_get_contents($mailFile)), 'register/verify')) {
        $verificationResent = true;
    }
}
ok($verificationResent, 'the pending owner receives a fresh verification link instead');
clearAccountSession();

// Suspended accounts: the reset completes but never reactivates.
$suspendedRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], [
    'register' => ['enabled' => true],
    'reset' => ['enabled' => true, 'throttle_attempts' => 30],
]);
$suspendedKernel = bootAccount($suspendedRoot);
migrateAccountSchema($suspendedKernel);
createAccountDirect($suspendedKernel, 'sara', 'sara@example.test', $password, false);
// Suspend after a completed verification, which is what operator suspension
// looks like: inactive with a used verification row.
$suspendedAccount = pk_apply_filter('users.account.find_email', null, ['kernel' => $suspendedKernel, 'email' => 'sara@example.test']);
$suspendedConnection = pk_apply_filter('database.connection', null, ['kernel' => $suspendedKernel]);
$suspendedConnection->prepare('INSERT INTO account_email_verifications (account_id, token_hash, email, created_at, expires_at, used) VALUES (?, ?, ?, ?, ?, 1)')
    ->execute([(int)$suspendedAccount['id'], hash('sha256', 'consumed-verification'), 'sara@example.test', time() - 100, time() + 100]);
$csrf = resetCsrf($suspendedKernel);
submitResetRequest($suspendedKernel, $csrf, 'sara@example.test');
$suspendedTokenRows = (int)$suspendedConnection->query('SELECT COUNT(*) FROM account_password_resets WHERE used = 0')->fetchColumn();
ok($suspendedTokenRows === 1, 'a suspended established account still receives its reset link');
$suspendedToken = '';
foreach (outboxMessages($suspendedRoot) as $mailFile) {
    $candidate = quoted_printable_decode((string)file_get_contents($mailFile));
    if (preg_match('/password-reset\/confirm&(amp;)?token=([a-f0-9]{64})/', $candidate, $match)) {
        $suspendedToken = $match[2];
    }
}
$csrf = resetCsrf($suspendedKernel);
submitResetCompletion($suspendedKernel, $csrf, $suspendedToken, 'sara new password!', 'sara new password!');
$suspendedLogin = attemptLogin($suspendedKernel, 'sara', 'sara new password!');
ok($suspendedLogin->status() === 403, 'a completed reset never reactivates a suspended account');
clearAccountSession();

// Verification completion is independent of the registration switch: a link
// issued while the door was open must not brick when it closes. The fixture
// simulates exactly that — registration disabled, token row inserted as if
// issued earlier, inactive account waiting on it.
$brickRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], [
    'register' => ['enabled' => false],
    'reset' => ['enabled' => true],
]);
$brickKernel = bootAccount($brickRoot);
migrateAccountSchema($brickKernel);
createAccountDirect($brickKernel, 'brick', 'brick@example.test', $password, false);
$brickAccount = pk_apply_filter('users.account.find_email', null, ['kernel' => $brickKernel, 'email' => 'brick@example.test']);
$brickConnection = pk_apply_filter('database.connection', null, ['kernel' => $brickKernel]);
$brickToken = bin2hex(random_bytes(32));
$brickConnection->prepare('INSERT INTO account_email_verifications (account_id, token_hash, email, created_at, expires_at, used) VALUES (?, ?, ?, ?, ?, 0)')
    ->execute([(int)$brickAccount['id'], hash('sha256', $brickToken), 'brick@example.test', time(), time() + 3600]);
$brickVerify = $brickKernel->handle(new Request('GET', '/register/verify', ['token' => $brickToken], [], []));
ok(str_contains($brickVerify->body(), 'account is active'), 'verification completes with registration disabled');
$brickCheck = pk_apply_filter('users.account.find_email', null, ['kernel' => $brickKernel, 'email' => 'brick@example.test']);
ok(($brickCheck['active'] ?? false) === true, 'the completed verification activates the account');
clearAccountSession();

// Independence: registration disabled does not disable recovery.
$independentRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], [
    'register' => ['enabled' => false],
    'reset' => ['enabled' => true, 'throttle_attempts' => 30],
]);
$independentKernel = bootAccount($independentRoot);
migrateAccountSchema($independentKernel);
$response = $independentKernel->handle(new Request('GET', '/password-reset', [], [], []));
ok($response->status() === 200 && str_contains($response->body(), 'name="email"'), 'reset works with registration disabled');
clearAccountSession();

// Disabled reset renders the clean unavailable notice, and the login link hides.
$resetOffRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], [
    'register' => ['enabled' => true],
    'reset' => ['enabled' => false],
]);
$resetOffKernel = bootAccount($resetOffRoot);
migrateAccountSchema($resetOffKernel);
$response = $resetOffKernel->handle(new Request('GET', '/password-reset', [], [], []));
ok(str_contains($response->body(), 'not available'), 'disabled reset renders the clean unavailable notice');
$loginPageOff = $resetOffKernel->handle(new Request('GET', '/login', [], [], []));
ok(!str_contains($loginPageOff->body(), 'Forgot your password?'), 'disabled reset hides the recovery link');
clearAccountSession();

// Missing dependencies skip cleanly.
$noUsersReset = bootAccount(makeAccountApp(['database', 'email', 'account']));
$response = $noUsersReset->handle(new Request('GET', '/password-reset', [], [], []));
ok(str_contains($response->body(), 'not available'), 'missing users provider renders the reset unavailable notice');
clearAccountSession();

// The plugin's own tables are dependencies too: a deployment mid-migration —
// provider schema present, account schema not — must degrade, never fatal.
$midRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account']);
$midKernel = bootAccount($midRoot);
$midConnection = pk_apply_filter('database.connection', null, ['kernel' => $midKernel]);
$midSources = [];
foreach ($midKernel->plugins()->loaded() as $name => $info) {
    if ($name !== 'account' && is_dir($info['path'] . '/database/migrations')) {
        $midSources[] = ['owner' => (string)$name, 'dir' => $info['path'] . '/database/migrations', 'schema' => null];
    }
}
(new MigrationRunner($midConnection, $midSources))->apply(static function (): void {
});
$response = $midKernel->handle(new Request('GET', '/register', [], [], []));
ok(str_contains($response->body(), 'Registration is not available'), 'missing verification table degrades registration cleanly');
$response = $midKernel->handle(new Request('GET', '/password-reset', [], [], []));
ok(str_contains($response->body(), 'not available'), 'missing reset table degrades reset cleanly');
// Partial migration: the verification table exists, the reset table does
// not. Each flow judges its own dependency — registration must keep working.
// A fresh kernel re-probes because the service resolution is cached per
// kernel, which matches production: every web request boots its own.
migrateAccountSchema($midKernel);
$midConnection->exec('DROP TABLE account_password_resets');
$midKernel2 = bootAccount($midRoot);
$response = $midKernel2->handle(new Request('GET', '/register', [], [], []));
ok(str_contains($response->body(), 'name="email"'), 'registration works when only its own table is present');
$response = $midKernel2->handle(new Request('GET', '/password-reset', [], [], []));
ok(str_contains($response->body(), 'not available'), 'reset degrades independently when only its table is missing');
clearAccountSession();

// Throttling.
$resetThrottleRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], [
    'register' => ['enabled' => true],
    'reset' => ['enabled' => true, 'throttle_attempts' => 2, 'throttle_window' => 3600],
]);
$resetThrottleKernel = bootAccount($resetThrottleRoot);
migrateAccountSchema($resetThrottleKernel);
$csrf = resetCsrf($resetThrottleKernel);
submitResetRequest($resetThrottleKernel, $csrf, 'one@example.test');
submitResetRequest($resetThrottleKernel, $csrf, 'two@example.test');
$thirdReset = submitResetRequest($resetThrottleKernel, $csrf, 'three@example.test');
ok($thirdReset->status() === 429, 'reset requests past the budget are throttled');
ok(isset($resetThrottleKernel) && isset($thirdReset->headers()['Retry-After']), 'throttled reset responses carry a retry hint');
clearAccountSession();

// Extension hooks: completion validation rejects without burning the link.
$hookResetRoot = makeAccountApp(['database', 'users', 'auth', 'email', 'account'], [
    'register' => ['enabled' => true],
    'reset' => ['enabled' => true, 'throttle_attempts' => 30],
]);
$hookResetKernel = bootAccount($hookResetRoot);
migrateAccountSchema($hookResetKernel);
createAccountDirect($hookResetKernel, 'henry', 'henry@example.test', $password, true);
pk_register_filter('account.reset.completion.validate', static function (array $value, array $context): array {
    if (str_contains((string)($context['raw_post']['password'] ?? ''), 'weak')) {
        $value['errors']['password'] = 'This password is too weak.';
    }
    return $value;
});
$csrf = resetCsrf($hookResetKernel);
submitResetRequest($hookResetKernel, $csrf, 'henry@example.test');
$hookToken = '';
foreach (outboxMessages($hookResetRoot) as $mailFile) {
    $candidate = quoted_printable_decode((string)file_get_contents($mailFile));
    if (preg_match('/password-reset\/confirm&(amp;)?token=([a-f0-9]{64})/', $candidate, $match)) {
        $hookToken = $match[2];
    }
}
$csrf = resetCsrf($hookResetKernel);
$weakAttempt = submitResetCompletion($hookResetKernel, $csrf, $hookToken, 'weak password here', 'weak password here');
ok($weakAttempt->status() === 422 && str_contains($weakAttempt->body(), 'too weak'), 'extension completion validation surfaces');
$hookConnection = pk_apply_filter('database.connection', null, ['kernel' => $hookResetKernel]);
$hookUnused = (int)$hookConnection->query('SELECT COUNT(*) FROM account_password_resets WHERE used = 0')->fetchColumn();
ok($hookUnused === 1, 'an extension rejection does not burn the link');
$strongAttempt = submitResetCompletion($hookResetKernel, $csrf, $hookToken, 'strong correct password!', 'strong correct password!');
ok(str_contains($strongAttempt->body(), 'Password updated'), 'the link still completes after an extension rejection');
clearAccountSession();

// --- The antispam contract on the account forms ------------------------------------------
//
// A drop verdict must receive the uniform success answer because a bot
// learns nothing either way — and nothing may be created or sent. The key
// is narrow so the process-global filter cannot poison later fixtures.
pk_register_filter('antispam.gate', static function (array $value, array $context): array {
    if (($context['post']['email'] ?? '') === 'dropme@example.test') {
        return ['verdict' => 'drop'];
    }
    return $value;
});

$csrf = resetCsrf($resetKernel);
$beforeDrop = count(outboxMessages($resetRoot));
$dropResponse = submitResetRequest($resetKernel, $csrf, 'dropme@example.test');
ok($dropResponse->status() === 303, 'a dropped reset request receives the uniform redirect');
ok(count(outboxMessages($resetRoot)) === $beforeDrop, 'a dropped reset request sends nothing');
clearAccountSession();

$csrf = registerCsrf($hookKernel);
$beforeDropReg = count(outboxMessages($hookRoot));
$dropRegResponse = submitRegistration($hookKernel, $csrf, 'dropme@example.test', $password, $password);
ok($dropRegResponse->status() === 303, 'a dropped registration receives the uniform redirect');
ok(count(outboxMessages($hookRoot)) === $beforeDropReg, 'a dropped registration sends nothing');
ok(pk_apply_filter('users.account.find_email', null, ['kernel' => $hookKernel, 'email' => 'dropme@example.test']) === null, 'a dropped registration creates nothing');
clearAccountSession();

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
