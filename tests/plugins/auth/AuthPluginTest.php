<?php
declare(strict_types=1);

/**
 * Authentication plugin end-to-end tests.
 *
 * Covers the disabled default, dependency-free configuration accounts, login
 * and logout flow, CSRF, throttling, safe redirects, route access enforcement,
 * role checks, external account providers, and session revocation. The test
 * session starts before output just as a web request starts before response
 * output; every kernel still decides for itself whether the plugin is loaded.
 *
 * Run: php tests/plugins/auth/AuthPluginTest.php
 */

// Keep test output buffered so session hardening sees the same pre-response
// ordering as a web request even though the test prints progress lines.
ob_start();
session_start();
// Kernel base-path detection reads the invoking script name. Present the
// fixture as a root web deployment instead of a CLI file below tests/.
$_SERVER['SCRIPT_NAME'] = '/index.php';

require_once dirname(__DIR__, 3) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/test-support.php';

use PageKitchen\Core\Kernel;
use PageKitchen\Core\PluginRouteRegistry;
use PageKitchen\Core\Request;
use PageKitchen\Core\Response;
use PageKitchen\Plugins\Auth\Services\AuthException;
use PageKitchen\Plugins\Auth\Services\AuthService;
use PageKitchen\Plugins\Auth\Services\LoginThrottle;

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

function makeAuthApp(bool $authEnabled, array $enabledPlugins, array $authConfig, array $trustedProxies = []): string
{
    $root = tempRoot('pk-auth-test');
    mkdir($root . '/config/plugins', 0777, true);
    mkdir($root . '/content/pages', 0777, true);
    mkdir($root . '/app/Views/layouts', 0777, true);
    mkdir($root . '/app/Views/pages', 0777, true);
    mkdir($root . '/app/Views/errors', 0777, true);
    mkdir($root . '/plugins', 0777, true);
    mkdir($root . '/data', 0777, true);
    symlink(dirname(__DIR__, 3) . '/plugins/auth', $root . '/plugins/auth');

    $enabled = '[' . implode(', ', array_map(static fn(string $plugin): string => "'" . $plugin . "'", $enabledPlugins)) . ']';
    $authEnabledPhp = $authEnabled ? 'true' : 'false';
    $proxiesPhp = var_export($trustedProxies, true);
    file_put_contents($root . '/config/pagekitchen.defaults.php', <<<PHP
<?php
return [
    'site' => ['name' => 'Fixture', 'slogan' => '', 'base_url' => 'http://localhost', 'language' => 'en'],
    'theme' => 'base',
    'routing' => ['mode' => 'query'],
    'navigation' => [],
    'request' => ['trusted_proxies' => {$proxiesPhp}],
    'database' => ['enabled' => false],
    'auth' => ['enabled' => {$authEnabledPhp}],
    'plugins' => ['enabled' => {$enabled}],
];
PHP);
    file_put_contents(
        $root . '/config/plugins/auth.conf.php',
        "<?php\nreturn " . var_export($authConfig, true) . ";\n"
    );
    file_put_contents($root . '/config/routes.php', <<<'PHP'
<?php
use PageKitchen\Controllers\PageController;
return [
    '/' => [PageController::class, 'home'],
    '/{slug}' => [PageController::class, 'show'],
];
PHP);
    file_put_contents($root . '/app/Views/layouts/base.php', 'layout[nav:<?php foreach (($navigation ?? []) as $navItem): ?>|<?= $navItem["label"] ?? "" ?><?php endforeach; ?> styles:<?= implode(",", $extension_styles ?? []) ?>]<?= $content ?>');
    file_put_contents($root . '/app/Views/pages/page.php', 'page:<?= $page["html"] ?? "" ?>');
    file_put_contents($root . '/app/Views/errors/404.php', 'missing');
    file_put_contents($root . '/content/pages/home.md', "---\ntitle: Home\n---\n\nHome body.\n");
    return $root;
}

function addGuardPlugin(string $root, string $name, mixed $access, array $methods = ['GET']): void
{
    mkdir($root . '/plugins/' . $name, 0777, true);
    file_put_contents($root . '/plugins/' . $name . '/plugin.json', json_encode([
        'name' => $name,
        'requires' => ['database' => false, 'auth' => false, 'plugins' => []],
    ]));
    file_put_contents($root . '/plugins/' . $name . '/bootstrap.php', "<?php\nuse PageKitchen\\Core\\Response;\npk_register_plugin_route('{$name}', '{$name}', [\n    'methods' => " . var_export($methods, true) . ",\n    'access' => " . var_export($access, true) . ",\n    'dispatcher' => static function (): Response { return new Response('secret-{$name}'); },\n]);\n");
}

function authCsrf(Response $response): string
{
    preg_match('/name="csrf_token" value="([^"]+)"/', $response->body(), $match);
    return $match[1] ?? '';
}

function clearAuthSessionState(): void
{
    unset($_SESSION['pagekitchen_auth'], $_SESSION['pagekitchen_auth_csrf']);
}

$password = 'correct horse battery staple';
$passwordHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
$baseAuthConfig = [
    'users' => [
        'admin' => [
            'id' => 'admin-id',
            'password_hash' => $passwordHash,
            'display_name' => 'Administrator',
            'roles' => ['admin'],
            'active' => true,
        ],
    ],
    'session' => ['lifetime' => 7200, 'remember_me_lifetime' => 2592000, 'regenerate_interval' => 1800, 'revalidate_interval' => 30],
    'login' => ['throttle_attempts' => 2, 'throttle_window' => 900, 'throttle_file' => 'data/auth/login-attempts.json'],
];

// --- Disabled capability: no provider, no session integration, static output ---

$disabledRoot = makeAuthApp(false, ['auth', 'noproviderguard'], $baseAuthConfig);
addGuardPlugin($disabledRoot, 'noproviderguard', 'authenticated');
$disabledKernel = Kernel::boot($disabledRoot);
$disabledResponse = $disabledKernel->handle(new Request('GET', '/', [], [], []));
ok($disabledResponse->status() === 200, 'disabled auth leaves static page rendering intact');
ok(str_contains($disabledResponse->body(), 'Home body.'), 'disabled auth still renders page content');
ok(!in_array('auth', array_keys($disabledKernel->plugins()->loaded()), true), 'auth plugin does not load while the capability is disabled');
ok(pk_apply_filter('auth.user', null, ['kernel' => $disabledKernel]) === null, 'disabled auth leaves the current-user filter null');
$noProviderResponse = $disabledKernel->handle(new Request('GET', '/noproviderguard', [], [], []));
ok($noProviderResponse->status() === 403, 'protected route denies cleanly without an auth provider');
ok(!str_contains($disabledResponse->body(), 'Log in'), 'disabled auth adds no login navigation entry');

$capabilityOnlyRoot = makeAuthApp(true, [], $baseAuthConfig);
$capabilityOnlyKernel = Kernel::boot($capabilityOnlyRoot);
$capabilityOnlyKernel->handle(new Request('GET', '/', [], [], []));
ok(!in_array('auth', array_keys($capabilityOnlyKernel->plugins()->loaded()), true), 'auth capability alone does not enable the plugin');
ok(pk_apply_filter('auth.user', null, ['kernel' => $capabilityOnlyKernel]) === null, 'capability-only install has no current-user provider');

// --- Enabled plugin: rendering, CSRF, throttling, login, access, and logout ---

$root = makeAuthApp(true, ['auth', 'guardone', 'guardrole', 'guardpost', 'guardapi'], $baseAuthConfig);
addGuardPlugin($root, 'guardone', 'authenticated');
addGuardPlugin($root, 'guardrole', ['roles' => ['admin']]);
addGuardPlugin($root, 'guardpost', 'authenticated', ['POST']);
addGuardPlugin($root, 'guardapi', ['roles' => ['admin'], 'redirect' => false]);
$kernel = Kernel::boot($root);
// Login form extension slots are registered before the whole login flow so
// the original authenticated phase exercises them too. They are additive
// trusted HTML and must never break the core credential controls.
$slotContexts = [];
foreach (['fields', 'controls', 'links'] as $slotName) {
    pk_register_filter('auth.login.form.' . $slotName, static function (string $html, array $context) use (&$slotContexts, $slotName): string {
        $slotContexts[$slotName][] = $context;
        return $html . '<div class="slot-' . $slotName . '">x</div>';
    });
}
pk_register_filter('auth.login.form.fields', static function (string $html, array $context): string {
    $organization = htmlspecialchars((string)($context['form_values']['organization'] ?? ''), ENT_QUOTES, 'UTF-8');
    return $html . '<input type="text" name="organization" value="' . $organization . '">';
});
$staticResponse = $kernel->handle(new Request('GET', '/', [], [], []));
ok($staticResponse->status() === 200, 'enabled auth leaves static page rendering intact');
ok(in_array('auth', array_keys($kernel->plugins()->loaded()), true), 'auth plugin loads when explicitly enabled');
ok(str_contains($staticResponse->body(), '|Log in'), 'auth plugin advertises the login page in navigation');
ok(str_contains($staticResponse->body(), 'assets/plugins/auth/assets/auth.css'), 'auth plugin ships its neutral stylesheet through the asset pipeline');
ok(!isset($_SESSION['pagekitchen_auth']), 'static rendering does not create authenticated session state');
$_SESSION['fixture_feature_state'] = 'kept';

$loginPage = $kernel->handle(new Request('GET', '/login', [], [], []));
ok(($_SESSION['fixture_feature_state'] ?? null) === 'kept', 'auth session hardening preserves unrelated feature session state');
ok($loginPage->status() === 200, 'login page renders');
ok(str_contains($loginPage->body(), 'name="username"'), 'login page renders the username form');
ok(str_contains($loginPage->body(), 'autocomplete="current-password"'), 'login password field uses the correct autocomplete hint');
$csrf = authCsrf($loginPage);
ok($csrf !== '', 'login form carries a CSRF token');

$badCsrf = $kernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => 'forged',
    'username' => 'admin',
    'password' => $password,
], ['REMOTE_ADDR' => '203.0.113.10']));
ok($badCsrf->status() === 403, 'forged login CSRF token is rejected');

$failureEvents = [];
pk_register_hook('auth.login.failure', static function (array $context) use (&$failureEvents): void {
    $failureEvents[] = $context;
});
pk_register_filter('auth.login.pre_auth', static function (array $decision, array $context): array {
    if (($context['form_data']['username'] ?? '') === 'blocked') {
        $decision['errors'][] = 'This account cannot log in here.';
    }
    return $decision;
});
$preAuthRejected = $kernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $csrf,
    'username' => 'blocked',
    'password' => 'wrong',
], ['REMOTE_ADDR' => '203.0.113.61']));
ok($preAuthRejected->status() === 403 && str_contains($preAuthRejected->body(), 'cannot log in here'), 'pre-auth rejection is denied before password verification');
$preAuthFailure = end($failureEvents) ?: [];
ok(($preAuthFailure['status'] ?? '') === 'rejected'
    && ($preAuthFailure['username'] ?? '') === 'blocked'
    && ($preAuthFailure['ip'] ?? '') === '203.0.113.61'
    && (int)($preAuthFailure['throttle']['pair_attempts'] ?? 0) === 1,
    'pre-auth rejection emits the safe failure hook with throttle state');
$wrongExisting = $kernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $csrf,
    'username' => 'admin',
    'password' => 'wrong',
], ['REMOTE_ADDR' => '203.0.113.60']));
ok($wrongExisting->status() === 403, 'wrong password for an existing user is rejected generically');
$failureEvent = end($failureEvents) ?: [];
ok(($failureEvent['status'] ?? '') === 'failed'
    && ($failureEvent['username'] ?? '') === 'admin'
    && ($failureEvent['ip'] ?? '') === '203.0.113.60'
    && (int)($failureEvent['throttle']['pair_attempts'] ?? 0) === 1,
    'login failure hook carries safe reason, identity, address, and throttle state');
ok(!array_key_exists('password', $failureEvent)
    && !array_key_exists('raw_post', $failureEvent)
    && !array_key_exists('request', $failureEvent)
    && !array_key_exists('form_data', $failureEvent),
    'login failure hook never receives credentials or raw POST data');

foreach ([1, 2] as $attempt) {
    $failedLogin = $kernel->handle(new Request('POST', '/login', [], [
        'csrf_token' => $csrf,
        'username' => $attempt === 1 ? 'missing' : 'MISSING',
        'password' => 'wrong',
    ], ['REMOTE_ADDR' => '203.0.113.10']));
    ok($failedLogin->status() === 403, 'wrong credentials are rejected with a generic error');
    ok(str_contains($failedLogin->body(), 'username or password is incorrect'), 'wrong credentials do not reveal whether the account exists');
}
$throttledLogin = $kernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $csrf,
    'username' => 'missing',
    'password' => 'wrong',
], ['REMOTE_ADDR' => '203.0.113.10']));
ok($throttledLogin->status() === 429, 'repeated failures are throttled');
ok(isset($throttledLogin->headers()['Retry-After']), 'throttled login carries Retry-After');
$throttleContents = is_file($root . '/data/auth/login-attempts.json') ? (string)file_get_contents($root . '/data/auth/login-attempts.json') : '';
ok($throttleContents !== '', 'login throttle writes private runtime state');
ok(!str_contains($throttleContents, 'missing') && !str_contains($throttleContents, '203.0.113.10'), 'throttle store does not contain raw usernames or IP addresses');
$throttleAttempts = AuthService::forKernel($kernel)->throttleAttempts();
$pairCounts = array_map(static fn(array $entry): int => (int)($entry['attempts'] ?? 0), array_values((array)($throttleAttempts['pairs'] ?? [])));
$ipCounts = array_map(static fn(array $entry): int => (int)($entry['attempts'] ?? 0), array_values((array)($throttleAttempts['ips'] ?? [])));
ok(in_array(3, $pairCounts, true), 'throttle state exposes the pair budget including the denied attempt');
ok(in_array(3, $ipCounts, true), 'throttle state exposes the aggregate IP budget including the denied attempt');
ok((int)($throttleAttempts['global']['attempts'] ?? 0) === 5, 'throttle state exposes the global budget including every denied attempt');

$redirectedProtected = $kernel->handle(new Request('GET', '/guardone', [], [], []));
ok($redirectedProtected->status() === 303, 'unauthenticated protected route redirects to login');
$redirectLocation = $redirectedProtected->headers()['Location'] ?? '';
ok(str_contains($redirectLocation, 'page=login') && str_contains($redirectLocation, 'redirect=guardone'), 'login redirect preserves the protected target');
$redirectedProtectedQuery = $kernel->handle(new Request('GET', '/guardone', ['tab' => 'security'], [], []));
parse_str((string)parse_url((string)($redirectedProtectedQuery->headers()['Location'] ?? ''), PHP_URL_QUERY), $loginRedirectQuery);
ok(($loginRedirectQuery['redirect'] ?? '') === 'guardone?tab=security', 'login redirect preserves protected-target query parameters');
$protectedPost = $kernel->handle(new Request('POST', '/guardpost', [], [], []));
ok($protectedPost->status() === 403 && !isset($protectedPost->headers()['Location']), 'unauthenticated protected POST receives 403 rather than a login redirect');
$protectedApi = $kernel->handle(new Request('GET', '/guardapi', [], [], []));
ok($protectedApi->status() === 403 && !isset($protectedApi->headers()['Location']), 'redirect-disabled protected route receives a plain 403');

$successEvents = [];
pk_register_hook('auth.login.success', static function (array $context) use (&$successEvents): void {
    $successEvents[] = $context;
});
$evilRedirect = $kernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $csrf,
    'username' => 'admin',
    'password' => $password,
    'redirect' => 'https://evil.example/',
], ['REMOTE_ADDR' => '203.0.113.11']));
ok(($evilRedirect->headers()['Location'] ?? '') === '/', 'external login redirect targets are rejected');
$passwordSuccess = end($successEvents) ?: [];
ok(($passwordSuccess['source'] ?? '') === 'password' && ($passwordSuccess['user']['username'] ?? '') === 'admin', 'password login emits the success hook from the authentication service');

$logoutGet = $kernel->handle(new Request('GET', '/logout', [], [], []));
ok($logoutGet->status() === 405, 'logout is POST-only');

clearAuthSessionState();
$loginPage = $kernel->handle(new Request('GET', '/login', [], [], []));
$csrf = authCsrf($loginPage);
$successfulLogin = $kernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $csrf,
    'username' => 'admin',
    'password' => $password,
    'remember_me' => '1',
    'redirect' => 'guardone?tab=security#panel',
], ['REMOTE_ADDR' => '203.0.113.11']));
ok($successfulLogin->status() === 303, 'correct credentials redirect after login');
ok(($successfulLogin->headers()['Location'] ?? '') === '/?page=guardone&tab=security#panel', 'correct internal redirect target preserves query and fragment in query mode');
$currentUser = pk_apply_filter('auth.user', null, ['kernel' => $kernel]);
ok(is_array($currentUser) && $currentUser['username'] === 'admin', 'current-user filter returns the authenticated account');
ok(is_array($currentUser) && !array_key_exists('password_hash', $currentUser) && !array_key_exists('fingerprint', $currentUser), 'current-user data strips authentication secrets');
ok(is_array($currentUser) && in_array('admin', $currentUser['roles'], true), 'current-user data exposes roles for authorization');

$protectedResponse = $kernel->handle(new Request('GET', '/guardone', [], [], []));
ok($protectedResponse->status() === 200 && str_contains($protectedResponse->body(), 'secret-guardone'), 'authenticated user reaches an authenticated route');
$roleResponse = $kernel->handle(new Request('GET', '/guardrole', [], [], []));
ok($roleResponse->status() === 200 && str_contains($roleResponse->body(), 'secret-guardrole'), 'admin role reaches a role-restricted route');
$apiResponse = $kernel->handle(new Request('GET', '/guardapi', [], [], []));
ok($apiResponse->status() === 200 && str_contains($apiResponse->body(), 'secret-guardapi'), 'admin role reaches a redirect-disabled route');
$_SESSION['pagekitchen_auth']['user']['roles'] = ['member'];
$roleDenied = $kernel->handle(new Request('GET', '/guardrole', [], [], []));
ok($roleDenied->status() === 403, 'missing required role is denied');
$_SESSION['pagekitchen_auth']['user']['roles'] = ['admin'];

$accountPage = $kernel->handle(new Request('GET', '/login', [], [], []));
ok(str_contains($accountPage->body(), 'You are logged in as'), 'login page shows authenticated state');
ok(!str_contains($accountPage->body(), 'slot-fields') && !str_contains($accountPage->body(), 'slot-links'), 'authenticated session page renders no extension slots');
ok(str_contains($accountPage->body(), 'action="/?page=logout"'), 'authenticated login page offers the logout form');

// A changed revocation fingerprint simulates a password or role change. The
// next provider revalidation must revoke the session rather than trusting it.
$_SESSION['pagekitchen_auth']['fingerprint'] = 'changed-elsewhere';
$_SESSION['pagekitchen_auth']['last_check'] = 0;
ok(pk_apply_filter('auth.user', null, ['kernel' => $kernel]) === null, 'changed account fingerprint revokes the session');
ok(!isset($_SESSION['pagekitchen_auth']), 'revoked authentication state is cleared');

// Log in again, then log out through the CSRF-protected POST flow.
$loginPage = $kernel->handle(new Request('GET', '/login', [], [], []));
$csrf = authCsrf($loginPage);
$kernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $csrf,
    'username' => 'admin',
    'password' => $password,
], ['REMOTE_ADDR' => '203.0.113.12']));
ok(pk_apply_filter('auth.user', null, ['kernel' => $kernel]) !== null, 'second login succeeds before logout');
ok(($_SESSION['pagekitchen_auth_csrf'] ?? '') !== '' && ($_SESSION['pagekitchen_auth_csrf'] ?? '') !== $csrf, 'login rotates the pre-authentication CSRF token');
$_SESSION['pagekitchen_auth']['last_activity'] = time() - 7201;
ok(pk_apply_filter('auth.user', null, ['kernel' => $kernel]) === null, 'idle session lifetime expires authentication');
ok(!isset($_SESSION['pagekitchen_auth']), 'expired authentication state is cleared');
$loginPage = $kernel->handle(new Request('GET', '/login', [], [], []));
$csrf = authCsrf($loginPage);
$kernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $csrf,
    'username' => 'admin',
    'password' => $password,
], ['REMOTE_ADDR' => '203.0.113.12']));
ok(pk_apply_filter('auth.user', null, ['kernel' => $kernel]) !== null, 'login succeeds again after idle expiry');

// The navigation entry follows the authentication state: anonymous visitors
// see the configured login label, authenticated ones their display name.
$authenticatedHome = $kernel->handle(new Request('GET', '/', [], [], []));
ok(str_contains($authenticatedHome->body(), '|Administrator'), 'authenticated navigation shows the display name');
ok(!str_contains($authenticatedHome->body(), '|Log in'), 'authenticated navigation drops the login label');

// Engagement contract: a cookieless request with no active session must
// resolve to null without starting a session. Static rendering depends on
// this — otherwise every anonymous hit would write a garbage session file.
$sessionName = $kernel->session()->name();
$sessionId = session_id();
$cookieBackup = $_COOKIE[$sessionName] ?? null;
session_write_close();
unset($_COOKIE[$sessionName]);
ok(session_status() === PHP_SESSION_NONE, 'test simulation reaches the no-active-session state');
ok(AuthService::forKernel($kernel)->currentUserIfEngaged() === null, 'cookieless sessionless engagement resolves to null');
ok(session_status() === PHP_SESSION_NONE, 'engagement probing does not start a session');
$_COOKIE[$sessionName] = $sessionId;
$engagedUser = AuthService::forKernel($kernel)->currentUserIfEngaged();
ok(is_array($engagedUser) && ($engagedUser['username'] ?? '') === 'admin', 'cookie-carrying engagement resumes the authenticated session');
unset($_COOKIE[$sessionName]);
if ($cookieBackup !== null) {
    $_COOKIE[$sessionName] = $cookieBackup;
}

$accountPage = $kernel->handle(new Request('GET', '/login', [], [], []));
$logoutCsrf = authCsrf($accountPage);
ok($logoutCsrf !== '' && $logoutCsrf !== $csrf, 'authenticated logout form carries the rotated CSRF token');
$logout = $kernel->handle(new Request('POST', '/logout', [], ['csrf_token' => $logoutCsrf], []));
ok($logout->status() === 303, 'logout POST redirects');
ok(pk_apply_filter('auth.user', null, ['kernel' => $kernel]) === null, 'logout clears the authenticated user');
$anonymousHome = $kernel->handle(new Request('GET', '/', [], [], []));
ok(str_contains($anonymousHome->body(), '|Log in'), 'logout returns the navigation entry to the login label');

// --- Deferred completion and password-change session re-stamping ------------

$invalidApprovalRedirect = false;
pk_register_filter('auth.login.approve', static function (array $decision, array $context) use (&$invalidApprovalRedirect): array {
    if (($context['account']['username'] ?? '') === 'admin') {
        $decision['approved'] = false;
        $decision['message'] = 'Two-factor verification is required.';
        $decision['redirect'] = 'twofa?user=admin-id#verify';
    }
    if (($context['account']['username'] ?? '') === 'external' && $invalidApprovalRedirect) {
        $decision['approved'] = false;
        $decision['message'] = 'Verification is unavailable.';
        $decision['redirect'] = 'https://evil.example/';
    }
    return $decision;
});
clearAuthSessionState();
$loginPage = $kernel->handle(new Request('GET', '/login', [], [], []));
$csrf = authCsrf($loginPage);
$deferredLogin = $kernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $csrf,
    'username' => 'admin',
    'password' => $password,
], ['REMOTE_ADDR' => '203.0.113.70']));
ok($deferredLogin->status() === 303, 'deferred approval redirects to its verification flow');
ok(($deferredLogin->headers()['Location'] ?? '') === '/?page=twofa&user=admin-id#verify', 'deferred approval redirect preserves query and fragment');
ok(pk_apply_filter('auth.user', null, ['kernel' => $kernel]) === null, 'deferred approval does not authenticate before completion');
$completedUser = AuthService::forKernel($kernel)->establishSession('admin-id', true, 'two_factor', ['ip' => '203.0.113.70']);
ok(is_array($completedUser) && ($completedUser['username'] ?? '') === 'admin', 'deferred login completion establishes the session through the public API');
ok(pk_apply_filter('auth.user', null, ['kernel' => $kernel]) !== null, 'completed deferred login becomes the current user');
$completionSuccess = end($successEvents) ?: [];
ok(($completionSuccess['source'] ?? '') === 'two_factor', 'deferred completion emits the success hook with its own source');
ok(AuthService::forKernel($kernel)->establishSession('missing-id', false, 'two_factor') === null, 'deferred completion refuses a missing account');

$restampHash = password_hash('first-password', PASSWORD_BCRYPT, ['cost' => 4]);
$restampAccount = static function () use (&$restampHash): array {
    return [
        'id' => 'restamp-id',
        'username' => 'restamp',
        'password_hash' => $restampHash,
        'roles' => ['member'],
        'active' => true,
    ];
};
pk_register_filter('auth.account.find', static function (mixed $account, array $context) use (&$restampAccount): mixed {
    return ($context['username'] ?? '') === 'restamp' ? $restampAccount() : $account;
});
pk_register_filter('auth.account.find_id', static function (mixed $account, array $context) use (&$restampAccount): mixed {
    return ($context['id'] ?? '') === 'restamp-id' ? $restampAccount() : $account;
});
clearAuthSessionState();
$loginPage = $kernel->handle(new Request('GET', '/login', [], [], []));
$csrf = authCsrf($loginPage);
$kernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $csrf,
    'username' => 'restamp',
    'password' => 'first-password',
], ['REMOTE_ADDR' => '203.0.113.71']));
$oldFingerprint = (string)($_SESSION['pagekitchen_auth']['fingerprint'] ?? '');
$restampHash = password_hash('second-password', PASSWORD_BCRYPT, ['cost' => 4]);
$restamped = AuthService::forKernel($kernel)->restampSession('restamp-id');
$newFingerprint = (string)($_SESSION['pagekitchen_auth']['fingerprint'] ?? '');
ok(is_array($restamped) && $oldFingerprint !== '' && $newFingerprint !== $oldFingerprint, 'password-change re-stamping adopts the new revocation fingerprint');
$_SESSION['pagekitchen_auth']['last_check'] = 0;
ok(pk_apply_filter('auth.user', null, ['kernel' => $kernel]) !== null, 're-stamped password-change session survives revalidation');

// --- External account provider contract: no database requirement in core ----

$externalRoot = makeAuthApp(true, ['externalaccounts', 'brokenguard'], [
    'users' => [],
    'login' => ['throttle_attempts' => 0, 'throttle_window' => 900, 'throttle_file' => 'data/auth/login-attempts.json'],
]);
addGuardPlugin($externalRoot, 'brokenguard', 'authenticated');
mkdir($externalRoot . '/plugins/externalaccounts', 0777, true);
file_put_contents($externalRoot . '/plugins/externalaccounts/plugin.json', json_encode([
    'name' => 'externalaccounts',
    'requires' => ['plugins' => ['auth']],
]));
file_put_contents($externalRoot . '/plugins/externalaccounts/bootstrap.php', <<<PHP
<?php
// Fixture provider standing in for a downstream database-backed account plugin.
pk_register_filter('auth.account.find', static function (mixed \$account, array \$context): mixed {
    \$kernel = \$context['kernel'] ?? null;
    if (!\$kernel instanceof \\PageKitchen\\Core\\Kernel || \$kernel->plugins()?->isLoaded('externalaccounts') !== true) {
        return \$account;
    }
    if ((\$context['username'] ?? '') !== 'external') {
        return \$account;
    }
    return [
        'id' => 'external-id',
        'username' => 'external',
        'password_hash' => '{$passwordHash}',
        'roles' => ['member'],
        'active' => true,
    ];
});
pk_register_filter('auth.account.find_id', static function (mixed \$account, array \$context): mixed {
    \$kernel = \$context['kernel'] ?? null;
    if (!\$kernel instanceof \\PageKitchen\\Core\\Kernel || \$kernel->plugins()?->isLoaded('externalaccounts') !== true) {
        return \$account;
    }
    if ((\$context['id'] ?? '') !== 'external-id') {
        return \$account;
    }
    return [
        'id' => 'external-id',
        'username' => 'external',
        'password_hash' => '{$passwordHash}',
        'roles' => ['member'],
        'active' => true,
    ];
});
PHP);
clearAuthSessionState();
$externalKernel = Kernel::boot($externalRoot);
$externalKernel->handle(new Request('GET', '/', [], [], []));
$externalLoaded = array_keys($externalKernel->plugins()->loaded());
ok(in_array('auth', $externalLoaded, true), 'external account plugin loads auth as a hard dependency');
ok(in_array('externalaccounts', $externalLoaded, true), 'external account plugin loads');
$externalLoginPage = $externalKernel->handle(new Request('GET', '/login', [], [], []));
$externalCsrf = authCsrf($externalLoginPage);
$invalidApprovalRedirect = true;
$invalidApprovalLogin = $externalKernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $externalCsrf,
    'username' => 'external',
    'password' => $password,
], ['REMOTE_ADDR' => '198.51.100.19']));
$invalidApprovalRedirect = false;
$invalidApprovalFailure = end($failureEvents) ?: [];
ok($invalidApprovalLogin->status() === 403
    && !isset($invalidApprovalLogin->headers()['Location'])
    && ($invalidApprovalFailure['status'] ?? '') === 'rejected',
    'invalid deferred approval redirects become observable failures');
$externalLogin = $externalKernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $externalCsrf,
    'username' => 'external',
    'password' => $password,
], ['REMOTE_ADDR' => '198.51.100.20']));
ok($externalLogin->status() === 303, 'external account provider can authenticate without a database dependency in auth');
$externalUser = pk_apply_filter('auth.user', null, ['kernel' => $externalKernel]);
ok(is_array($externalUser) && $externalUser['id'] === 'external-id', 'external account identity becomes the current user');

$providerIsolatedRoot = makeAuthApp(true, ['auth'], [
    'users' => [],
    'login' => [
        'throttle_attempts' => 0,
        'throttle_ip_attempts' => 0,
        'throttle_global_attempts' => 0,
        'throttle_file' => 'data/auth/login-attempts.json',
    ],
]);
clearAuthSessionState();
$providerIsolatedKernel = Kernel::boot($providerIsolatedRoot);
$providerIsolatedKernel->handle(new Request('GET', '/', [], [], []));
$providerIsolatedLoginPage = $providerIsolatedKernel->handle(new Request('GET', '/login', [], [], []));
$providerIsolatedCsrf = authCsrf($providerIsolatedLoginPage);
$providerIsolatedLogin = $providerIsolatedKernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $providerIsolatedCsrf,
    'username' => 'external',
    'password' => $password,
], ['REMOTE_ADDR' => '198.51.100.22']));
ok($providerIsolatedLogin->status() === 403, 'external account provider does not answer in a kernel where it is disabled');
ok(pk_apply_filter('auth.user', null, ['kernel' => $providerIsolatedKernel]) === null, 'external account identity does not leak into the disabled-provider kernel');

$pathViolation = null;
try {
    new LoginThrottle($externalRoot, ['login' => ['throttle_file' => 'public_html/login-attempts.json']]);
} catch (AuthException $exception) {
    $pathViolation = $exception;
}
ok($pathViolation instanceof AuthException, 'throttle storage cannot escape the private data directory');

// --- Shared feature-session coexistence -------------------------------------

$coexistRoot = makeAuthApp(true, ['auth', 'contact', 'antispam'], [
    'users' => [],
    'login' => ['throttle_attempts' => 0, 'throttle_ip_attempts' => 0, 'throttle_global_attempts' => 0, 'throttle_file' => 'data/auth/login-attempts.json'],
]);
symlink(dirname(__DIR__, 3) . '/plugins/contact', $coexistRoot . '/plugins/contact');
symlink(dirname(__DIR__, 3) . '/plugins/antispam', $coexistRoot . '/plugins/antispam');
$_SESSION = [];
$coexistKernel = Kernel::boot($coexistRoot);
$contactResponse = $coexistKernel->handle(new Request('GET', '/contact', [], [], []));
ok($contactResponse->status() === 200 && str_contains($contactResponse->body(), 'name="as_token"'), 'contact and antispam render inside the shared session fixture');
$sharedSessionName = $coexistKernel->session()->name();
ok(session_name() === $sharedSessionName, 'contact and antispam use the neutral installation session name');
ok(isset($_SESSION['pagekitchen_antispam_nonces']), 'antispam state exists before authentication starts');
$sharedSessionId = session_id();
$coexistLogin = $coexistKernel->handle(new Request('GET', '/login', [], [], []));
ok($coexistLogin->status() === 200, 'login renders in the shared session fixture');
ok(session_name() === $sharedSessionName && session_id() === $sharedSessionId, 'authentication adopts the same shared feature session');
ok(isset($_SESSION['pagekitchen_antispam_nonces'], $_SESSION['pagekitchen_auth_csrf']), 'auth and antispam state coexist in one session');

// --- Throttle budget units: aggregate IP, global cap, and bounded storage ---

$throttleClock = 500000;
$throttleUnitRoot = tempRoot('pk-auth-throttle-unit');
$unitThrottle = new LoginThrottle($throttleUnitRoot, [
    'login' => [
        'throttle_file' => 'data/auth/unit-attempts.json',
        'throttle_attempts' => 2,
        'throttle_ip_attempts' => 3,
        'throttle_global_attempts' => 100,
        'throttle_window' => 900,
    ],
], static function () use (&$throttleClock): int {
    return $throttleClock;
});
ok(!$unitThrottle->checkAndRecord('one', '198.51.100.1')['limited'], 'throttle unit: first pair attempt is allowed');
ok(!$unitThrottle->checkAndRecord('one', '198.51.100.1')['limited'], 'throttle unit: second pair attempt is allowed');
$pairLimited = $unitThrottle->checkAndRecord('one', '198.51.100.1');
ok($pairLimited['limited'] && in_array('pair', $pairLimited['buckets'], true), 'throttle unit: the attempt after the pair budget is already limited');
ok((int)($pairLimited['counts']['pair'] ?? 0) === 3, 'throttle unit: the denied attempt is recorded as it is judged');
$sprayLimited = $unitThrottle->checkAndRecord('two', '198.51.100.1');
ok($sprayLimited['limited'] && in_array('ip', $sprayLimited['buckets'], true), 'throttle unit: spraying different usernames hits the aggregate IP budget');

$globalThrottle = new LoginThrottle($throttleUnitRoot, [
    'login' => [
        'throttle_file' => 'data/auth/global-attempts.json',
        'throttle_attempts' => 0,
        'throttle_ip_attempts' => 0,
        'throttle_global_attempts' => 2,
        'throttle_window' => 900,
    ],
], static function () use (&$throttleClock): int {
    return $throttleClock;
});
$globalThrottle->checkAndRecord('one', '198.51.100.2');
$globalThrottle->checkAndRecord('two', '198.51.100.3');
$globalLimited = $globalThrottle->checkAndRecord('three', '198.51.100.4');
ok($globalLimited['limited'] && in_array('global', $globalLimited['buckets'], true), 'throttle unit: rotating addresses hit the global circuit breaker');

$floodThrottle = new LoginThrottle($throttleUnitRoot, [
    'login' => [
        'throttle_file' => 'data/auth/flood-attempts.json',
        'throttle_attempts' => 2,
        'throttle_ip_attempts' => 0,
        'throttle_global_attempts' => 0,
        'throttle_window' => 900,
        'throttle_max_entries' => 100,
    ],
], static function () use (&$throttleClock): int {
    return $throttleClock;
});
for ($i = 0; $i < 10; $i++) {
    $floodResult = $floodThrottle->checkAndRecord('flood', '198.51.100.5');
}
ok((int)($floodResult['counts']['pair'] ?? 0) === 3, 'throttle unit: a continuing flood cannot grow one bucket without bound');
$floodThrottle->recordSuccess('flood', '198.51.100.5');
ok(($floodThrottle->attempts()['pairs'] ?? []) === [], 'successful authentication clears the pair budget');
$clearThrottle = new LoginThrottle($throttleUnitRoot, [
    'login' => [
        'throttle_file' => 'data/auth/clear-attempts.json',
        'throttle_attempts' => 2,
        'throttle_ip_attempts' => 2,
        'throttle_global_attempts' => 2,
        'throttle_window' => 900,
    ],
], static function () use (&$throttleClock): int {
    return $throttleClock;
});
$clearThrottle->checkAndRecord('cleared', '198.51.100.6');
$clearThrottle->recordSuccess('cleared', '198.51.100.6');
$clearAttempts = $clearThrottle->attempts();
$clearIpCounts = array_map(
    static fn(array $entry): int => (int)($entry['attempts'] ?? 0),
    array_values((array)($clearAttempts['ips'] ?? []))
);
ok(($clearAttempts['pairs'] ?? []) === []
    && in_array(1, $clearIpCounts, true)
    && (int)($clearAttempts['global']['attempts'] ?? 0) === 1,
    'successful authentication leaves aggregate IP and global cost intact');
for ($i = 0; $i < 105; $i++) {
    $floodThrottle->checkAndRecord('user' . $i, '198.51.100.' . (10 + $i));
}
ok(count($floodThrottle->attempts()['pairs'] ?? []) <= 100, 'throttle unit: attacker-chosen keys cannot grow the store without bound');

// --- Storage symlink, access validation, and cross-kernel route isolation ---

$symlinkRoot = tempRoot('pk-auth-symlink');
mkdir($symlinkRoot . '/data', 0777, true);
mkdir($symlinkRoot . '/public_html', 0777, true);
symlink($symlinkRoot . '/public_html', $symlinkRoot . '/data/auth');
$symlinkViolation = null;
try {
    new LoginThrottle($symlinkRoot, ['login' => ['throttle_file' => 'data/auth/login-attempts.json']]);
} catch (AuthException $exception) {
    $symlinkViolation = $exception;
}
ok($symlinkViolation instanceof AuthException, 'throttle storage cannot escape into public_html through a symlink');

$invalidAccess = null;
try {
    PluginRouteRegistry::register('fixture', 'invalidaccess', ['access' => 'admin']);
} catch (InvalidArgumentException $exception) {
    $invalidAccess = $exception;
}
ok($invalidAccess instanceof InvalidArgumentException, 'unknown string access declarations are rejected instead of weakening authorization');
$invalidAccessShape = null;
try {
    PluginRouteRegistry::register('fixture', 'invalidaccessshape', ['access' => ['rolez' => ['admin']]]);
} catch (InvalidArgumentException $exception) {
    $invalidAccessShape = $exception;
}
ok($invalidAccessShape instanceof InvalidArgumentException, 'unknown access array keys are rejected');

// --- Trusted proxy integration: throttle keys follow the real client ------
// Behind a configured reverse proxy every visitor shares the proxy's direct
// peer address. Keying throttles on it would collapse all visitors into one
// budget, while honoring forwarded headers blindly would let an attacker
// rotate them. The resolution must follow the trusted chain and nothing else.

$proxyEvents = [];
pk_register_hook('auth.login.failure', static function (array $context) use (&$proxyEvents): void {
    $proxyEvents[] = $context;
});
$proxyRoot = makeAuthApp(true, ['auth'], $baseAuthConfig, ['10.0.0.0/8']);
$proxyKernel = Kernel::boot($proxyRoot);
$proxyLoginPage = $proxyKernel->handle(new Request('GET', '/login', [], [], []));
$proxyCsrf = authCsrf($proxyLoginPage);

$proxyServer = static fn(string $peer, string $forwardedFor): array => [
    'REMOTE_ADDR' => $peer,
    'HTTP_X_FORWARDED_FOR' => $forwardedFor,
];
foreach ([1, 2] as $attempt) {
    $proxyFailure = $proxyKernel->handle(new Request('POST', '/login', [], [
        'csrf_token' => $proxyCsrf,
        'username' => 'missing',
        'password' => 'wrong',
    ], $proxyServer('10.0.0.2', '198.51.100.7, 10.0.0.2')));
    ok($proxyFailure->status() === 403, 'proxied failures pass before the budget is full');
}
$proxyEvent = end($proxyEvents) ?: [];
ok(($proxyEvent['ip'] ?? '') === '198.51.100.7', 'failure audit resolves the real client through the trusted chain');

$proxyThrottled = $proxyKernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $proxyCsrf,
    'username' => 'missing',
    'password' => 'wrong',
], $proxyServer('10.0.0.2', '198.51.100.7, 10.0.0.2')));
ok($proxyThrottled->status() === 429, 'the real client exhausts its own budget through the proxy');

$otherClient = $proxyKernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $proxyCsrf,
    'username' => 'missing',
    'password' => 'wrong',
], $proxyServer('10.0.0.2', '198.51.100.99, 10.0.0.2')));
ok($otherClient->status() === 403, 'a different client behind the same proxy keeps its own budget');

$spoofedClient = $proxyKernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $proxyCsrf,
    'username' => 'missing',
    'password' => 'wrong',
], $proxyServer('203.0.113.77', '198.51.100.7')));
$spoofedEvent = end($proxyEvents) ?: [];
ok($spoofedClient->status() === 403 && ($spoofedEvent['ip'] ?? '') === '203.0.113.77',
    'an untrusted peer cannot borrow a throttled identity through a forged header');

// --- Login form extension contract: fields, controls, links, values -------

$slottedLoginPage = $kernel->handle(new Request('GET', '/login', [], [], []));
ok($slottedLoginPage->status() === 200, 'login page renders with extension slots registered');
ok(str_contains($slottedLoginPage->body(), 'slot-fields'), 'extension fields render inside the form');
ok(str_contains($slottedLoginPage->body(), 'slot-controls'), 'extension controls render inside the form');
ok(str_contains($slottedLoginPage->body(), 'slot-links'), 'extension links render on the login page');
$fieldsPos = strpos($slottedLoginPage->body(), 'slot-fields');
$rememberPos = strpos($slottedLoginPage->body(), 'auth-remember');
$submitPos = strpos($slottedLoginPage->body(), '>Log in</button>');
$controlsPos = strpos($slottedLoginPage->body(), 'slot-controls');
$formEndPos = strpos($slottedLoginPage->body(), '</form>');
$linksPos = strpos($slottedLoginPage->body(), 'slot-links');
ok($fieldsPos !== false && $rememberPos !== false && $fieldsPos < $rememberPos, 'extension fields sit before the remember-me row');
ok($controlsPos !== false && $submitPos !== false && $controlsPos > $submitPos && $controlsPos < $formEndPos, 'extension controls sit after the submit button inside the form');
ok($linksPos !== false && $formEndPos !== false && $linksPos > $formEndPos, 'extension links render outside the form');

$slotContext = ($slotContexts['fields'][0] ?? []);
ok(($slotContext['kernel'] ?? null) instanceof Kernel, 'slot filters receive the kernel');

$slottedCsrf = authCsrf($slottedLoginPage);
$organizationPost = $kernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $slottedCsrf,
    'username' => 'missing',
    'password' => 'wrong-secret',
    'organization' => 'acme',
], ['REMOTE_ADDR' => '203.0.113.66']));
ok(str_contains($organizationPost->body(), 'value="acme"'), 'extension fields re-populate after a failed attempt');
$failedSlotContext = end($slotContexts['fields']) ?: [];
$failedFormValues = is_array($failedSlotContext['form_values'] ?? null) ? $failedSlotContext['form_values'] : [];
ok(($failedFormValues['organization'] ?? '') === 'acme', 'slot context carries the submitted extension values');
ok(!array_key_exists('password', $failedFormValues), 'slot context never carries the password');
ok(!array_key_exists('csrf_token', $failedFormValues), 'slot context never carries the CSRF token');

$isolatedRoot = makeAuthApp(false, [], $baseAuthConfig);
$isolatedKernel = Kernel::boot($isolatedRoot);
$isolatedKernel->handle(new Request('GET', '/', [], [], []));
$isolatedLogin = $isolatedKernel->handle(new Request('GET', '/login', [], [], []));
ok($isolatedLogin->status() === 404 && !str_contains($isolatedLogin->body(), 'name="username"'), 'auth routes do not leak into a later kernel where the plugin is disabled');

// A malformed authorization filter result is a fail-closed decision, never a
// pass-through. This runs last because hook registration is process-global.
pk_register_filter('auth.access', static fn(): string => 'broken');
$brokenDecision = $externalKernel->handle(new Request('GET', '/brokenguard', [], [], []));
ok($brokenDecision->status() === 403, 'malformed access decisions fail closed');

// A malformed pre-auth filter result is likewise a broken security control.
// This also runs last because hook registration cannot be withdrawn.
pk_register_filter('auth.login.pre_auth', static fn(): string => 'broken');
$brokenPreauthLoginPage = $externalKernel->handle(new Request('GET', '/login', [], [], []));
$brokenPreauthCsrf = authCsrf($brokenPreauthLoginPage);
$brokenPreauthLogin = $externalKernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $brokenPreauthCsrf,
    'username' => 'external',
    'password' => $password,
], ['REMOTE_ADDR' => '198.51.100.21']));
ok($brokenPreauthLogin->status() === 403
    && str_contains($brokenPreauthLogin->body(), 'login could not be completed')
    && pk_apply_filter('auth.user', null, ['kernel' => $externalKernel]) === null,
    'malformed pre-auth decisions fail closed');

// A malformed slot result is dropped rather than fatal or echoed. This runs
// last because hook registration cannot be withdrawn.
pk_register_filter('auth.login.form.fields', static fn(): array => ['broken']);
$brokenSlotPage = $kernel->handle(new Request('GET', '/login', [], [], []));
ok($brokenSlotPage->status() === 200 && !str_contains($brokenSlotPage->body(), 'slot-fields'), 'malformed extension slot output is dropped, not echoed or fatal');
ok(!str_contains($brokenSlotPage->body(), 'Array'), 'a malformed slot array is never echoed into the page');

clearAuthSessionState();
PluginRouteRegistry::reset();

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
