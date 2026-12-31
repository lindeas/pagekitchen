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

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
