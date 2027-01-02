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
use PageKitchen\Plugins\Auth\Services\RememberTokens;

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
    'session' => ['lifetime' => 7200, 'regenerate_interval' => 1800, 'revalidate_interval' => 30],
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

// --- Persistent remember-me: issuance, resumption, rotation, theft, revocation ---

// The fixture gets its own account so the process-global approval filters of
// the deferred-flow phases cannot interfere, and its own root so chain rows
// never mix with the main flow. Hook listeners for the theft event collect
// here because registration is process-global.
$theftEvents = [];
pk_register_hook('auth.remember.theft', static function (array $context) use (&$theftEvents): void {
    $theftEvents[] = $context;
});
$remConfig = $baseAuthConfig;
$remConfig['users'] = [
    'remuser' => [
        'id' => 'rem-id',
        'password_hash' => $passwordHash,
        'display_name' => 'Remembered User',
        'roles' => [],
        'active' => true,
    ],
];
$remRoot = makeAuthApp(true, ['auth'], $remConfig);

function remChains(string $root): array
{
    $file = $root . '/data/auth/remember-tokens.json';
    if (!is_file($file)) {
        return [];
    }
    $decoded = json_decode((string)file_get_contents($file), true);
    return is_array($decoded['chains'] ?? null) ? $decoded['chains'] : [];
}

function remBrowserRestart(): void
{
    // A closed browser loses the session cookie and every server-side session
    // key with it; only the persistent remember-me cookie survives. The id
    // must reset too, because PHP otherwise reuses it on the next start and
    // the test would silently resume through the orphaned session file
    // instead of the token chain — exactly the confusion this simulation
    // exists to prevent.
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    session_id('');
    $_SESSION = [];
    foreach (array_keys($_COOKIE) as $cookieName) {
        if (!str_ends_with((string)$cookieName, '_rm')) {
            unset($_COOKIE[$cookieName]);
        }
    }
}

function remLogin(Kernel $kernel, bool $remember, string $ip): void
{
    $loginPage = $kernel->handle(new Request('GET', '/login', [], [], []));
    $csrf = authCsrf($loginPage);
    $post = [
        'csrf_token' => $csrf,
        'username' => 'remuser',
        'password' => $GLOBALS['password'] ?? '',
    ];
    if ($remember) {
        $post['remember_me'] = '1';
    }
    $kernel->handle(new Request('POST', '/login', [], $post, ['REMOTE_ADDR' => $ip]));
}

// Issuance is opt-in: an unchecked login writes no chain and emits no cookie.
$noRememberKernel = Kernel::boot($remRoot);
remLogin($noRememberKernel, false, '203.0.113.70');
ok(remChains($remRoot) === [], 'login without the checkbox issues no remember-me chain');
ok(RememberTokens::forKernel($noRememberKernel)->emittedCookies() === [], 'login without the checkbox emits no remember-me cookie');

// A checked login issues exactly one chain, hashes only, and emits the
// selector:validator cookie whose plaintext exists nowhere server-side.
clearAuthSessionState();
$remKernel = Kernel::boot($remRoot);
remLogin($remKernel, true, '203.0.113.71');
$chains = remChains($remRoot);
ok(count($chains) === 1, 'remembered login issues exactly one chain');
$chain = reset($chains) ?: [];
$emissions = RememberTokens::forKernel($remKernel)->emittedCookies();
$issued = end($emissions) ?: [];
ok(($issued['value'] ?? '') !== '', 'remembered login emits the token cookie');
[$issuedSelector, $issuedValidator] = array_pad(explode(':', (string)($issued['value'] ?? '')), 2, '');
ok(preg_match('/^[0-9a-f]{24}$/', $issuedSelector) === 1 && preg_match('/^[0-9a-f]{64}$/', $issuedValidator) === 1, 'cookie carries the selector:validator shape');
ok(($chain['selector'] ?? '') === $issuedSelector, 'chain row keys on the cookie selector');
ok(hash_equals((string)($chain['validator_hash'] ?? ''), hash('sha256', $issuedValidator)), 'storage keeps only the validator hash');
ok(($chain['fingerprint'] ?? '') !== '' && strlen((string)($chain['fingerprint'] ?? '')) === 32, 'chain carries the account revocation fingerprint');
ok((int)($chain['expires_at'] ?? 0) > time(), 'chain expiry slides forward of issuance');
ok(!str_contains(json_encode($chains) ?: '', $issuedValidator), 'plaintext validator appears nowhere in storage');

// Resumption end to end: a browser restart with only the remember-me cookie
// authenticates the navigation without any session cookie, rotates the chain,
// and records how identity was proven.
$cookieName = RememberTokens::forKernel($remKernel)->cookieName();
$originalHash = (string)$chain['validator_hash'];
remBrowserRestart();
$_COOKIE[$cookieName] = (string)$issued['value'];
$resumeKernel = Kernel::boot($remRoot);
$resumeHome = $resumeKernel->handle(new Request('GET', '/', [], [], []));
ok(str_contains($resumeHome->body(), '|Remembered User'), 'remember-me cookie alone engages authenticated resolution');
ok(session_status() === PHP_SESSION_ACTIVE, 'resumption starts the shared session');
ok(($_SESSION['pagekitchen_auth']['source'] ?? '') === 'remember', 'resumed session records the remember source');
$rotatedChains = remChains($remRoot);
$rotated = reset($rotatedChains) ?: [];
ok(count($rotatedChains) === 1 && ($rotated['validator_hash'] ?? '') !== $originalHash, 'consumption rotates the validator');
ok(($rotated['previous_validator_hash'] ?? '') === $originalHash, 'rotation records the previous hash for the race window');
$rotateEmissions = RememberTokens::forKernel($resumeKernel)->emittedCookies();
$rotatedCookie = end($rotateEmissions) ?: [];
[$rotatedSelector, $rotatedValidator] = array_pad(explode(':', (string)($rotatedCookie['value'] ?? '')), 2, '');
ok(($rotatedCookie['value'] ?? '') !== '' && hash_equals((string)($rotated['validator_hash'] ?? 'x'), hash('sha256', $rotatedValidator)), 'rotation emits the fresh validator cookie');

// The central promise of the model: an idle-expired session never logs a
// remembered user out — the chain resumes transparently inside the very
// request that finds the session stale. The probe kernel must be fresh
// because consumption intentionally happens at most once per request.
$idleRoot = makeAuthApp(true, ['auth'], $remConfig);
$idleLogin = Kernel::boot($idleRoot);
remLogin($idleLogin, true, '203.0.113.79');
$emittedList = RememberTokens::forKernel($idleLogin)->emittedCookies();
$idleEmission = end($emittedList) ?: [];
$idleCookieName = RememberTokens::forKernel($idleLogin)->cookieName();
$idleChains = remChains($idleRoot);
$idleHashBefore = (string)(reset($idleChains)['validator_hash'] ?? '');
$_COOKIE[$idleCookieName] = (string)$idleEmission['value'];
$_SESSION['pagekitchen_auth']['last_activity'] = time() - 7201;
$idleProbe = Kernel::boot($idleRoot);
$idleProbe->handle(new Request('GET', '/', [], [], []));
$idleUser = pk_apply_filter('auth.user', null, ['kernel' => $idleProbe]);
ok(is_array($idleUser) && ($idleUser['username'] ?? '') === 'remuser', 'idle expiry resumes transparently through the chain in the same request');
ok(($_SESSION['pagekitchen_auth']['source'] ?? '') === 'remember', 'transparently resumed session records the remember source');
$idleChains = remChains($idleRoot);
$idleRow = reset($idleChains) ?: [];
ok(($idleRow['validator_hash'] ?? '') !== $idleHashBefore, 'transparent resume rotates the chain exactly once');

// The race window: a stale tab replaying the pre-rotation validator inside
// the grace period still authenticates, without rotating again and without
// reading as theft — browsers restoring many tabs must not burn the chain.
remBrowserRestart();
$_COOKIE[$cookieName] = (string)$issued['value'];
$graceKernel = Kernel::boot($remRoot);
// Plugins load at the first handled request, exactly as in production, so
// every scenario drives a real request before probing the filter.
$graceKernel->handle(new Request('GET', '/', [], [], []));
$graceUser = pk_apply_filter('auth.user', null, ['kernel' => $graceKernel]);
ok(is_array($graceUser) && ($graceUser['username'] ?? '') === 'remuser', 'grace-window replay of the previous validator authenticates');
$afterGrace = remChains($remRoot);
$afterGraceRow = reset($afterGrace) ?: [];
ok(($afterGraceRow['validator_hash'] ?? '') === ($rotated['validator_hash'] ?? ''), 'grace replay does not rotate again');
ok(RememberTokens::forKernel($graceKernel)->emittedCookies() === [], 'grace replay emits no cookie — the jar already has the current one');
ok($theftEvents === [], 'grace replay never reads as theft');

// Cloned-cookie detection: a validator matching neither the current nor the
// previous hash revokes the chain for victim and thief alike and reports the
// security event without leaking token material.
remBrowserRestart();
$_COOKIE[$cookieName] = $rotatedSelector . ':' . str_repeat('ab', 32);
$theftKernel = Kernel::boot($remRoot);
$theftKernel->handle(new Request('GET', '/', [], [], []));
$theftUser = pk_apply_filter('auth.user', null, ['kernel' => $theftKernel]);
ok($theftUser === null, 'cloned cookie never authenticates');
ok(remChains($remRoot) === [], 'cloned cookie revokes the whole chain');
$emittedList = RememberTokens::forKernel($theftKernel)->emittedCookies();
$theftEmission = end($emittedList) ?: [];
ok(($theftEmission['value'] ?? 'x') === '', 'theft response expires the browser cookie');
ok(count($theftEvents) === 1, 'theft detection fires the security event once');
$theftContext = $theftEvents[0] ?? [];
ok(($theftContext['account_id'] ?? '') === 'rem-id' && !isset($theftContext['validator']) && !isset($theftContext['validator_hash']), 'theft event carries the account but no token material');

// Replay after rotation with no grace window configured reads as theft — the
// realistic cloned-cookie scenario rather than crafted garbage.
$zeroGraceConfig = $remConfig;
$zeroGraceConfig['remember'] = ['rotation_grace' => 0];
$zeroRoot = makeAuthApp(true, ['auth'], $zeroGraceConfig);
$zeroKernel = Kernel::boot($zeroRoot);
remLogin($zeroKernel, true, '203.0.113.72');
$emittedList = RememberTokens::forKernel($zeroKernel)->emittedCookies();
$zeroEmission = end($emittedList) ?: [];
$zeroCookieName = RememberTokens::forKernel($zeroKernel)->cookieName();
remBrowserRestart();
$_COOKIE[$zeroCookieName] = (string)$zeroEmission['value'];
$zeroRotate = Kernel::boot($zeroRoot);
$zeroRotate->handle(new Request('GET', '/', [], [], []));
$zeroChains = remChains($zeroRoot);
$zeroRow = reset($zeroChains) ?: [];
ok(count(remChains($zeroRoot)) === 1 && ($zeroRow['previous_validator_hash'] ?? '') !== '', 'zero-grace chain rotates on first consumption');
remBrowserRestart();
$_COOKIE[$zeroCookieName] = (string)$zeroEmission['value'];
$zeroTheft = Kernel::boot($zeroRoot);
$zeroTheft->handle(new Request('GET', '/', [], [], []));
ok(pk_apply_filter('auth.user', null, ['kernel' => $zeroTheft]) === null, 'replayed pre-rotation validator outside any grace window fails');
ok(remChains($zeroRoot) === [], 'replayed pre-rotation validator revokes the chain without grace');

// Expiry: a chain past its lifetime never authenticates and cleans itself up.
$expiryRoot = makeAuthApp(true, ['auth'], $remConfig);
$expiryKernel = Kernel::boot($expiryRoot);
remLogin($expiryKernel, true, '203.0.113.73');
$emittedList = RememberTokens::forKernel($expiryKernel)->emittedCookies();
$expiryEmission = end($emittedList) ?: [];
$expiryFile = $expiryRoot . '/data/auth/remember-tokens.json';
$expiryState = json_decode((string)file_get_contents($expiryFile), true);
foreach (array_keys($expiryState['chains'] ?? []) as $sel) {
    $expiryState['chains'][$sel]['expires_at'] = time() - 10;
}
file_put_contents($expiryFile, json_encode($expiryState));
$expiryCookieName = RememberTokens::forKernel($expiryKernel)->cookieName();
remBrowserRestart();
$_COOKIE[$expiryCookieName] = (string)$expiryEmission['value'];
$expiredKernel = Kernel::boot($expiryRoot);
$expiredKernel->handle(new Request('GET', '/', [], [], []));
ok(pk_apply_filter('auth.user', null, ['kernel' => $expiredKernel]) === null, 'expired chain never authenticates');
ok(remChains($expiryRoot) === [], 'expired chain deletes itself at presentation');

// Passive credential revocation: a password change rewrites the account
// fingerprint, so the chain dies at its next presentation with no write-time
// wiring anywhere.
$revokeRoot = makeAuthApp(true, ['auth'], $remConfig);
$revokeKernel = Kernel::boot($revokeRoot);
remLogin($revokeKernel, true, '203.0.113.74');
$emittedList = RememberTokens::forKernel($revokeKernel)->emittedCookies();
$revokeEmission = end($emittedList) ?: [];
$revokeCookieName = RememberTokens::forKernel($revokeKernel)->cookieName();
$changedConfig = $remConfig;
$changedConfig['users']['remuser']['password_hash'] = password_hash('a wholly new passphrase', PASSWORD_BCRYPT, ['cost' => 4]);
file_put_contents($revokeRoot . '/config/plugins/auth.conf.php', "<?php\nreturn " . var_export($changedConfig, true) . ";\n");
remBrowserRestart();
$_COOKIE[$revokeCookieName] = (string)$revokeEmission['value'];
$revokedKernel = Kernel::boot($revokeRoot);
$revokedKernel->handle(new Request('GET', '/', [], [], []));
ok(pk_apply_filter('auth.user', null, ['kernel' => $revokedKernel]) === null, 'password change kills the chain passively');
ok(remChains($revokeRoot) === [], 'fingerprint-mismatched chain deletes itself');

// Logout revokes the device chain: the cookie that outlives the session must
// not become a silent way back in after the user explicitly signed out.
$logoutRoot = makeAuthApp(true, ['auth'], $remConfig);
$logoutKernel = Kernel::boot($logoutRoot);
remLogin($logoutKernel, true, '203.0.113.75');
ok(count(remChains($logoutRoot)) === 1, 'logout fixture starts with one chain');
$logoutCookieName = RememberTokens::forKernel($logoutKernel)->cookieName();
$emittedList = RememberTokens::forKernel($logoutKernel)->emittedCookies();
$logoutCookie = (string)(end($emittedList)['value'] ?? '');
// Test cookies do not propagate themselves: the browser jar carries the
// emitted token into every later request, including the logout POST.
$_COOKIE[$logoutCookieName] = $logoutCookie;
$accountPage = $logoutKernel->handle(new Request('GET', '/login', [], [], []));
$logoutCsrf = authCsrf($accountPage);
$logoutKernel->handle(new Request('POST', '/logout', [], ['csrf_token' => $logoutCsrf], ['REMOTE_ADDR' => '203.0.113.75']));
ok(remChains($logoutRoot) === [], 'logout revokes the presented chain server-side');
remBrowserRestart();
$_COOKIE[$logoutCookieName] = $logoutCookie;
$afterLogoutKernel = Kernel::boot($logoutRoot);
$afterLogoutKernel->handle(new Request('GET', '/', [], [], []));
ok(pk_apply_filter('auth.user', null, ['kernel' => $afterLogoutKernel]) === null, 'the revoked cookie cannot resume after logout');

// An explicit fresh login without the checkbox revokes the presented chain:
// the user unchecked remember-me, so the device must not silently persist.
$explicitRoot = makeAuthApp(true, ['auth'], $remConfig);
$explicitKernel = Kernel::boot($explicitRoot);
remLogin($explicitKernel, true, '203.0.113.76');
$emittedList = RememberTokens::forKernel($explicitKernel)->emittedCookies();
$explicitEmission = end($emittedList) ?: [];
$explicitCookieName = RememberTokens::forKernel($explicitKernel)->cookieName();
remBrowserRestart();
$_COOKIE[$explicitCookieName] = (string)$explicitEmission['value'];
$freshKernel = Kernel::boot($explicitRoot);
remLogin($freshKernel, false, '203.0.113.77');
ok(remChains($explicitRoot) === [], 'explicit non-remembered login revokes the presented chain');
// Arriving at the form already consumed the chain once, so exactly one
// rotation emission is legitimate; a second non-empty emission would mean
// the POST itself issued a fresh chain against the user's unchecked choice.
$nonEmptyEmissions = array_filter(RememberTokens::forKernel($freshKernel)->emittedCookies(), static fn(array $e): bool => ($e['value'] ?? '') !== '');
ok(count($nonEmptyEmissions) === 1, 'non-remembered login never issues a fresh chain cookie');

// A disabled feature neither renders the checkbox nor issues chains, and a
// malformed cookie expires quietly instead of crashing resolution.
$disabledRememberConfig = $remConfig;
$disabledRememberConfig['remember'] = ['enabled' => false];
$offRoot = makeAuthApp(true, ['auth'], $disabledRememberConfig);
$offKernel = Kernel::boot($offRoot);
$offPage = $offKernel->handle(new Request('GET', '/login', [], [], []));
ok(!str_contains($offPage->body(), 'auth-remember'), 'disabled remember-me renders no checkbox');
$offCsrf = authCsrf($offPage);
$offKernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $offCsrf,
    'username' => 'remuser',
    'password' => $password,
    'remember_me' => '1',
], ['REMOTE_ADDR' => '203.0.113.78']));
ok(remChains($offRoot) === [], 'disabled remember-me issues no chain even when asked');

remBrowserRestart();
$garbageKernel = Kernel::boot($remRoot);
$garbageCookieName = RememberTokens::forKernel($garbageKernel)->cookieName();
$_COOKIE[$garbageCookieName] = 'total garbage not a token';
$garbageKernel->handle(new Request('GET', '/', [], [], []));
$garbageUser = pk_apply_filter('auth.user', null, ['kernel' => $garbageKernel]);
$emittedList = RememberTokens::forKernel($garbageKernel)->emittedCookies();
$garbageEmission = end($emittedList) ?: [];
ok($garbageUser === null && ($garbageEmission['value'] ?? 'x') === '', 'malformed cookie never authenticates and expires quietly');
unset($_COOKIE[$garbageCookieName]);

// A remember-me resumption must never clear the password-guessing budget:
// it is automatic and proves a derivative token, not the credential. If it
// cleared the pair budget, a victim's ordinary browsing from a shared
// network address would silently erase an attacker's accumulated failures.
$throttleRoot = makeAuthApp(true, ['auth'], $remConfig);
$throttleKernel = Kernel::boot($throttleRoot);
remLogin($throttleKernel, true, '203.0.113.90');
$emittedList = RememberTokens::forKernel($throttleKernel)->emittedCookies();
$throttleEmission = end($emittedList) ?: [];
$throttleCookieName = RememberTokens::forKernel($throttleKernel)->cookieName();
for ($i = 0; $i < 2; $i++) {
    $failPage = $throttleKernel->handle(new Request('GET', '/login', [], [], ['REMOTE_ADDR' => '203.0.113.90']));
    $failCsrf = authCsrf($failPage);
    $throttleKernel->handle(new Request('POST', '/login', [], [
        'csrf_token' => $failCsrf,
        'username' => 'remuser',
        'password' => 'wrong-password',
    ], ['REMOTE_ADDR' => '203.0.113.90']));
}
remBrowserRestart();
$_COOKIE[$throttleCookieName] = (string)$throttleEmission['value'];
$resumeProbe = Kernel::boot($throttleRoot);
$resumeProbe->handle(new Request('GET', '/', [], [], ['REMOTE_ADDR' => '203.0.113.90']));
ok(pk_apply_filter('auth.user', null, ['kernel' => $resumeProbe]) !== null, 'remembered victim resumes from the shared address');
remBrowserRestart();
$throttleCheck = Kernel::boot($throttleRoot);
$checkPage = $throttleCheck->handle(new Request('GET', '/login', [], [], ['REMOTE_ADDR' => '203.0.113.90']));
$checkCsrf = authCsrf($checkPage);
$passwordAttempt = $throttleCheck->handle(new Request('POST', '/login', [], [
    'csrf_token' => $checkCsrf,
    'username' => 'remuser',
    'password' => $GLOBALS['password'] ?? '',
], ['REMOTE_ADDR' => '203.0.113.90']));
ok($passwordAttempt->status() === 429, 'remember-me resumption does not clear the password-guessing budget');

// A torn store read must never become a spurious logout: undecodable content
// fails safe — no authentication, but the chain and the cookie both survive
// for the next request.
$tornRoot = makeAuthApp(true, ['auth'], $remConfig);
$tornKernel = Kernel::boot($tornRoot);
remLogin($tornKernel, true, '203.0.113.80');
$emittedList = RememberTokens::forKernel($tornKernel)->emittedCookies();
$tornEmission = end($emittedList) ?: [];
$tornCookieName = RememberTokens::forKernel($tornKernel)->cookieName();
file_put_contents($tornRoot . '/data/auth/remember-tokens.json', '{"chains":{"incomplete":');
remBrowserRestart();
$_COOKIE[$tornCookieName] = (string)$tornEmission['value'];
$tornProbe = Kernel::boot($tornRoot);
$tornProbe->handle(new Request('GET', '/', [], [], []));
ok(pk_apply_filter('auth.user', null, ['kernel' => $tornProbe]) === null, 'undecodable token store refuses authentication');
ok(RememberTokens::forKernel($tornProbe)->emittedCookies() === [], 'undecodable store never expires the browser cookie');

// Storage compare-and-swap is the race foundation: a rotation against a stale
// expectation must fail rather than overwrite the winner.
$storeProbe = new PageKitchen\Plugins\Auth\Services\RememberStore($remRoot, []);
$probeSelector = bin2hex(random_bytes(12));
$storeProbe->create([
    'selector' => $probeSelector,
    'account_id' => 'rem-id',
    'validator_hash' => hash('sha256', 'v1'),
    'previous_validator_hash' => '',
    'rotated_at' => time(),
    'fingerprint' => 'fp',
    'created_at' => time(),
    'expires_at' => time() + 3600,
    'last_used_at' => time(),
]);
ok($storeProbe->rotate($probeSelector, hash('sha256', 'v1'), ['validator_hash' => hash('sha256', 'v2')]) === true, 'compare-and-swap rotation applies against the current hash');
ok($storeProbe->rotate($probeSelector, hash('sha256', 'v1'), ['validator_hash' => hash('sha256', 'v3')]) === false, 'compare-and-swap rotation refuses a stale expectation');
ok(($storeProbe->find($probeSelector)['validator_hash'] ?? '') === hash('sha256', 'v2'), 'refused rotation leaves the winner state intact');
ok($storeProbe->rotate($probeSelector, hash('sha256', 'v2'), ['validator_hash' => hash('sha256', 'v4'), 'fingerprint' => 'forged', 'account_id' => 'other', 'selector' => 'forged']) === true, 'rotation accepts operational updates');
$probeRow = $storeProbe->find($probeSelector) ?: [];
ok(($probeRow['validator_hash'] ?? '') === hash('sha256', 'v4'), 'rotation applies the operational validator update');
ok(($probeRow['fingerprint'] ?? '') === 'fp' && ($probeRow['account_id'] ?? '') === 'rem-id' && ($probeRow['selector'] ?? '') === $probeSelector, 'rotation cannot rewrite the frozen identity fields');
$storeProbe->deleteForAccount('rem-id');
ok($storeProbe->find($probeSelector) === null, 'account-wide revocation removes every chain');
clearAuthSessionState();

// --- Login address policy: allow and deny lists -------------------------------
// Denials run before any credential work: no throttle storage, no verification,
// and a response indistinguishable from a credential failure, while the audit
// hook carries the real status.
$denyConfig = $baseAuthConfig;
$denyConfig['users'] = $remConfig['users'];
$denyConfig['login']['ip_deny'] = ['203.0.113.150', '198.51.100.0/25', '2001:db8:bad::/48'];
$denyRoot = makeAuthApp(true, ['auth'], $denyConfig);
$denyKernel = Kernel::boot($denyRoot);
$denyEvents = [];
pk_register_hook('auth.login.failure', static function (array $context) use (&$denyEvents): void {
    $denyEvents[] = $context;
});
$denyLogin = static function (Kernel $kernel, string $ip, string $password): Response {
    $page = $kernel->handle(new Request('GET', '/login', [], [], ['REMOTE_ADDR' => $ip]));
    $csrf = authCsrf($page);
    return $kernel->handle(new Request('POST', '/login', [], [
        'csrf_token' => $csrf,
        'username' => 'remuser',
        'password' => $password,
    ], ['REMOTE_ADDR' => $ip]));
};

// Exact match, CIDR range, and IPv6 range all deny — even with the correct
// password, and even across IPv6 representation forms.
ok($denyLogin($denyKernel, '203.0.113.150', $password)->status() !== 303, 'exact deny entry bars the correct password');
ok($denyLogin($denyKernel, '198.51.100.10', $password)->status() !== 303, 'deny CIDR range bars the correct password');
$v6Deny = $denyLogin($denyKernel, '2001:DB8:bad::5', $password);
ok($v6Deny->status() !== 303, 'IPv6 deny range bars across representation forms');

// The response is indistinguishable from a credential failure, so the policy
// shape cannot be probed, while the audit hook carries the real status.
$denyAudit = $denyLogin($denyKernel, '203.0.113.150', 'definitely wrong');
$denyAuditBody = $denyAudit->body();
$wrongOnlyKernel = Kernel::boot(makeAuthApp(true, ['auth'], $remConfig));
$wrongOnly = $denyLogin($wrongOnlyKernel, '203.0.113.151', 'definitely wrong');
ok(!str_contains(strtolower($denyAuditBody), 'denied') && !str_contains(strtolower($denyAuditBody), 'address'), 'denial response never reveals the policy');
$deniedEvents = array_filter($denyEvents, static fn(array $event): bool => ($event['status'] ?? '') === 'denied');
ok(count($deniedEvents) >= 3, 'every denial is audited through the login failure hook with its real status');
$firstDeny = reset($deniedEvents) ?: [];
ok(($firstDeny['username'] ?? '') === 'remuser' && ($firstDeny['ip'] ?? '') !== '', 'denial audit carries username and address for observability');

// Denials cost nothing: the throttle store stays empty no matter how often a
// denied client hammers.
for ($i = 0; $i < 4; $i++) {
    $denyLogin($denyKernel, '203.0.113.150', 'bruteforce');
}
$denyThrottle = (string)@file_get_contents($denyRoot . '/data/auth/login-attempts.json');
ok(!str_contains($denyThrottle, 'pairs'), 'denied clients never reach the throttle store');

// Non-listed addresses still log in normally through the same configuration.
clearAuthSessionState();
$freeKernel = Kernel::boot($denyRoot);
ok($denyLogin($freeKernel, '203.0.113.151', $password)->status() === 303, 'addresses outside the deny lists log in normally');
clearAuthSessionState();

// A non-empty allow list bars everything it does not contain; the deny list
// still wins inside it.
$allowConfig = $denyConfig;
$allowConfig['login']['ip_deny'] = ['203.0.113.160'];
$allowConfig['login']['ip_allow'] = ['203.0.113.160/29'];
$allowRoot = makeAuthApp(true, ['auth'], $allowConfig);
$allowKernel = Kernel::boot($allowRoot);
ok($denyLogin($allowKernel, '203.0.113.199', $password)->status() !== 303, 'a non-empty allow list bars everything outside it');
ok($denyLogin($allowKernel, '203.0.113.160', $password)->status() !== 303, 'the deny list wins even inside the allow range');
clearAuthSessionState();
$allowOkKernel = Kernel::boot($allowRoot);
ok($denyLogin($allowOkKernel, '203.0.113.161', $password)->status() === 303, 'an allowed address logs in normally');
clearAuthSessionState();

// A scalar list entry is honored as one entry instead of silently dropping
// the policy — the operator intent is unambiguous, and dropping it would
// fail an allow policy open.
$scalarConfig = $denyConfig;
$scalarConfig['login']['ip_deny'] = [];
$scalarConfig['login']['ip_allow'] = '203.0.113.170';
$scalarKernel = Kernel::boot(makeAuthApp(true, ['auth'], $scalarConfig));
ok($denyLogin($scalarKernel, '203.0.113.199', $password)->status() !== 303, 'a scalar allow entry still bars outside addresses');
clearAuthSessionState();
$scalarOkKernel = Kernel::boot(makeAuthApp(true, ['auth'], $scalarConfig));
ok($denyLogin($scalarOkKernel, '203.0.113.170', $password)->status() === 303, 'the scalar allow entry admits its own address');
clearAuthSessionState();

// --- Step-up confirmation contract ------------------------------------------
// The neutral recent-proof contract: password natively, extension methods
// through the documented filter, one shared guessing budget with login.

// Password proof verifies, stamps the session, and the stamp reads back
// through the recency API with method discrimination.
$stepRoot = makeAuthApp(true, ['auth'], $remConfig);
$stepKernel = Kernel::boot($stepRoot);
remLogin($stepKernel, false, '203.0.113.120');
$stepEvents = [];
pk_register_hook('auth.step_up.success', static function (array $context) use (&$stepEvents): void {
    $stepEvents[] = ['kind' => 'success', 'context' => $context];
});
pk_register_hook('auth.step_up.failure', static function (array $context) use (&$stepEvents): void {
    $stepEvents[] = ['kind' => 'failure', 'context' => $context];
});
$stepService = AuthService::forKernel($stepKernel);
$confirmed = $stepService->confirmStepUp('password', ['password' => $password], '203.0.113.120');
ok($confirmed['verified'] === true && $confirmed['status'] === 'verified', 'correct password proof verifies for step-up');
$stamp = $stepService->recentStepUp(600);
ok(is_array($stamp) && $stamp['method'] === 'password', 'verified step-up stamps the session with method and time');
ok($stepService->recentStepUp(600, ['totp']) === null, 'method-restricted recency refuses other methods');
ok($stepService->recentStepUp(600, ['password', 'totp']) !== null, 'method-restricted recency accepts a listed method');
ok(is_array($stepEvents[0] ?? null) && $stepEvents[0]['kind'] === 'success'
    && ($stepEvents[0]['context']['method'] ?? '') === 'password'
    && !str_contains((string)json_encode($stepEvents[0]['context']), $password),
    'step-up success hook fires without ever carrying the proof secret');

// A wrong password fails, fires the failure hook safely, and leaves no stamp
// beyond the earlier one — it never overwrites a newer proof.
$before = count($stepEvents);
$wrong = $stepService->confirmStepUp('password', ['password' => 'not the password'], '203.0.113.121');
ok($wrong['verified'] === false && $wrong['status'] === 'failed', 'wrong password proof fails');
ok(count($stepEvents) === $before + 1 && $stepEvents[$before]['kind'] === 'failure'
    && !str_contains((string)json_encode($stepEvents[$before]['context']), 'not the password'),
    'step-up failure hook fires without the proof secret');
ok(($stepService->recentStepUp(600)['method'] ?? '') === 'password', 'a failed proof never overwrites the surviving earlier stamp');

// Every attempt costs the same username+IP budget login guessing costs: the
// fixture caps pairs at two failures, so the third consecutive failure of
// this pair is throttled — and even the correct password then refuses
// without verifying, because a throttled endpoint must not be an oracle.
$stepService->confirmStepUp('password', ['password' => 'wrong one'], '203.0.113.122');
$stepService->confirmStepUp('password', ['password' => 'wrong two'], '203.0.113.122');
$thirdWrong = $stepService->confirmStepUp('password', ['password' => 'wrong three'], '203.0.113.122');
ok($thirdWrong['verified'] === false && $thirdWrong['status'] === 'throttled' && $thirdWrong['retry_after'] > 0, 'repeated step-up failures throttle like login failures');
$oracleProbe = $stepService->confirmStepUp('password', ['password' => $password], '203.0.113.122');
ok($oracleProbe['verified'] === false && $oracleProbe['status'] === 'throttled', 'a throttled step-up endpoint verifies nothing, not even the correct password');

// Freshly proven password proof clears the pair budget — the same rule the
// login path follows — demonstrated on a fresh pair: one failure, one
// success, then two more failures stay inside the budget instead of hitting
// it one attempt earlier.
$clearRoot = makeAuthApp(true, ['auth'], $remConfig);
$clearKernel = Kernel::boot($clearRoot);
remLogin($clearKernel, false, '203.0.113.123');
$clearService = AuthService::forKernel($clearKernel);
$clearService->confirmStepUp('password', ['password' => 'wrong'], '203.0.113.123');
$clearService->confirmStepUp('password', ['password' => $password], '203.0.113.123');
$clearService->confirmStepUp('password', ['password' => 'wrong'], '203.0.113.123');
$clearProbe = $clearService->confirmStepUp('password', ['password' => 'wrong'], '203.0.113.123');
// The fixture pair budget is two: without the clearing this probe is the
// third failure overall and throttles, with it only the second since the
// proof — the discriminating distance between the two outcomes.
ok($clearProbe['status'] === 'failed', 'freshly proven password proof clears the pair budget');

// Extension methods verify through the documented filter: exact boolean true
// verifies, anything else fails closed, and the method lands in the stamp.
pk_register_filter('auth.step_up.verify', static function (mixed $value, array $context): mixed {
    if (($context['method'] ?? '') === 'totp' && is_array($context['proof'] ?? null)) {
        return ($context['proof']['code'] ?? '') === '123456';
    }
    return $value;
});
$extKernel = Kernel::boot($stepRoot);
remLogin($extKernel, false, '203.0.113.125');
$extService = AuthService::forKernel($extKernel);
$totp = $extService->confirmStepUp('totp', ['code' => '123456'], '203.0.113.125');
ok($totp['verified'] === true, 'extension method verifies through the step-up filter');
ok(($extService->recentStepUp(600)['method'] ?? '') === 'totp', 'extension method lands in the step-up stamp');
$totpWrong = $extService->confirmStepUp('totp', ['code' => '000000'], '203.0.113.126');
ok($totpWrong['verified'] === false && $totpWrong['status'] === 'failed', 'a failing extension proof refuses');
// A successful extension proof clears the pair budget like any deliberate
// fresh proof: one failure, one success, one failure, and the next probe is
// only the second failure since the proof rather than a throttled third.
$extClear = AuthService::forKernel($extKernel);
$extClear->confirmStepUp('totp', ['code' => '000000'], '203.0.113.128');
$extClear->confirmStepUp('totp', ['code' => '123456'], '203.0.113.128');
$extClear->confirmStepUp('totp', ['code' => '000000'], '203.0.113.128');
$extProbe = $extClear->confirmStepUp('totp', ['code' => '000000'], '203.0.113.128');
ok($extProbe['status'] === 'failed', 'a successful extension proof clears the pair budget like password proof');
$unknownMethod = $extService->confirmStepUp('nonexistent-method', ['whatever' => 'x'], '203.0.113.126');
ok($unknownMethod['verified'] === false, 'a method nobody implements fails closed');
pk_register_filter('auth.step_up.verify', static function (mixed $value, array $context): mixed {
    if (($context['method'] ?? '') === 'broken-method') {
        return 'yes';
    }
    return $value;
});
$brokenVerifier = $extService->confirmStepUp('broken-method', ['whatever' => 'x'], '203.0.113.126');
ok($brokenVerifier['verified'] === false, 'a malformed verifier return fails closed');

// The stamp expires by age: an old proof no longer satisfies recency.
if (session_status() === PHP_SESSION_ACTIVE && is_array($_SESSION['pagekitchen_auth'] ?? null)) {
    $_SESSION['pagekitchen_auth']['step_up'] = ['method' => 'password', 'at' => time() - 1000];
    ok($extService->recentStepUp(600) === null, 'an aged stamp no longer satisfies recency');
    ok($extService->recentStepUp(1200) !== null, 'a longer tolerance still accepts the same stamp');
}

// The central use case: a remember-resumed session stepping up. The chain
// proves continuity, not fresh knowledge — the resume inside the gate must
// still end in a real password verification.
$remStepRoot = makeAuthApp(true, ['auth'], $remConfig);
$remStepKernel = Kernel::boot($remStepRoot);
remLogin($remStepKernel, true, '203.0.113.130');
$emittedList = RememberTokens::forKernel($remStepKernel)->emittedCookies();
$remStepEmission = end($emittedList) ?: [];
$remStepCookieName = RememberTokens::forKernel($remStepKernel)->cookieName();
remBrowserRestart();
$_COOKIE[$remStepCookieName] = (string)$remStepEmission['value'];
$remStepProbe = Kernel::boot($remStepRoot);
$remStepProbe->handle(new Request('GET', '/', [], [], ['REMOTE_ADDR' => '203.0.113.130']));
$remStepService = AuthService::forKernel($remStepProbe);
ok(pk_apply_filter('auth.user', null, ['kernel' => $remStepProbe]) !== null, 'remembered victim resumes before the step-up probe');
$remStepWrong = $remStepService->confirmStepUp('password', ['password' => 'wrong'], '203.0.113.130');
ok($remStepWrong['verified'] === false, 'a remember-resumed session cannot fake fresh proof with a wrong password');
$remStepRight = $remStepService->confirmStepUp('password', ['password' => $password], '203.0.113.130');
ok($remStepRight['verified'] === true, 'a remember-resumed session steps up with the correct password');
ok(($remStepService->recentStepUp(600)['method'] ?? '') === 'password', 'the resumed session carries the step-up stamp');
clearAuthSessionState();

// An expired session carries no authority to elevate, however present its
// data still is: ageing the activity past the idle lifetime must close the
// gate exactly like a missing session.
$expiredKernel = Kernel::boot($stepRoot);
remLogin($expiredKernel, false, '203.0.113.129');
if (session_status() === PHP_SESSION_ACTIVE && is_array($_SESSION['pagekitchen_auth'] ?? null)) {
    $_SESSION['pagekitchen_auth']['last_activity'] = time() - 8000;
    $_SESSION['pagekitchen_auth']['last_check'] = time();
    $expiredProbe = AuthService::forKernel($expiredKernel)->confirmStepUp('password', ['password' => $password], '203.0.113.129');
    ok($expiredProbe['verified'] === false && $expiredProbe['status'] === 'unavailable', 'an expired session cannot step up however present its data is');
}
clearAuthSessionState();

// Without an authenticated session there is nothing to step up.
clearAuthSessionState();
$anonymousKernel = Kernel::boot($stepRoot);
$anonymousKernel->handle(new Request('GET', '/', [], [], []));
$anonymous = AuthService::forKernel($anonymousKernel)->confirmStepUp('password', ['password' => $password], '203.0.113.127');
ok($anonymous['verified'] === false && $anonymous['status'] === 'unavailable', 'step-up without a session is unavailable');
clearAuthSessionState();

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

// --- Login captcha: humanity proof required after configurable failures ---

// The verify and widget providers are controllable so one registration can
// play every contract role: absent provider (null), passing, failing, and
// broken. Filter registration is process-global, so the mute variables do
// the switching.
$captchaVerifyMode = null;
$captchaVerifyContexts = [];
pk_register_filter('auth.login.captcha_verify', static function ($verdict, array $context) use (&$captchaVerifyMode, &$captchaVerifyContexts) {
    $captchaVerifyContexts[] = $context;
    if ($captchaVerifyMode === null) {
        return $verdict;
    }
    return $captchaVerifyMode;
});
pk_register_filter('auth.login.captcha_widget', static function (string $html, array $context): string {
    return $html . '<div class="test-captcha-widget"></div>';
});

$captchaAuthConfig = $baseAuthConfig;
$captchaAuthConfig['login']['captcha_after_failures'] = 2;
$captchaRoot = makeAuthApp(true, ['auth'], $captchaAuthConfig);
$captchaKernel = Kernel::boot($captchaRoot);
$captchaKernel->handle(new Request('GET', '/', [], [], []));
clearAuthSessionState();

$captchaIp = '198.51.100.90';
$captchaPage = $captchaKernel->handle(new Request('GET', '/login', [], [], ['REMOTE_ADDR' => $captchaIp]));
ok($captchaPage->status() === 200 && !str_contains($captchaPage->body(), 'test-captcha-widget'), 'login form renders no captcha widget before the failure threshold');
$captchaCsrf = authCsrf($captchaPage);

// The widget filter is global, yet a kernel without the threshold must never
// render it: zero disables the requirement entirely.
$plainPage = $kernel->handle(new Request('GET', '/login', [], [], ['REMOTE_ADDR' => '198.51.100.99']));
ok(!str_contains($plainPage->body(), 'test-captcha-widget'), 'unconfigured auth never renders the captcha widget even when a provider listens');

foreach (['stuff-one', 'stuff-two'] as $stuffed) {
    $stuffedLogin = $captchaKernel->handle(new Request('POST', '/login', [], [
        'csrf_token' => $captchaCsrf,
        'username' => $stuffed,
        'password' => 'wrong',
    ], ['REMOTE_ADDR' => $captchaIp]));
    ok($stuffedLogin->status() === 403, 'credential-stuffing failures build the address count');
}

$captchaPage = $captchaKernel->handle(new Request('GET', '/login', [], [], ['REMOTE_ADDR' => $captchaIp]));
ok(str_contains($captchaPage->body(), 'test-captcha-widget'), 'login form renders the captcha widget once the address reaches the threshold');
$captchaCsrf = authCsrf($captchaPage);

// Correct credentials cannot pass while the required proof fails. The proof
// failure message is deliberately distinct — unlike the invisible address
// policy, the captcha requirement is visible to the user by design.
$captchaVerifyMode = false;
$prooflessLogin = $captchaKernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $captchaCsrf,
    'username' => 'admin',
    'password' => $password,
], ['REMOTE_ADDR' => $captchaIp]));
ok($prooflessLogin->status() === 403 && str_contains($prooflessLogin->body(), 'captcha verification failed'), 'correct password cannot pass when the required captcha proof fails');
$captchaEvent = end($failureEvents) ?: [];
ok(($captchaEvent['status'] ?? '') === 'captcha'
    && ($captchaEvent['username'] ?? '') === 'admin'
    && ($captchaEvent['ip'] ?? '') === $captchaIp,
    'captcha failure audits with its own status, username, and address');
$verifyContext = end($captchaVerifyContexts) ?: [];
ok(is_array($verifyContext['post'] ?? null) && ($verifyContext['ip'] ?? '') === $captchaIp,
    'the verify filter receives the raw POST and the resolved client address');
ok(pk_apply_filter('auth.user', null, ['kernel' => $captchaKernel]) === null, 'captcha failure establishes no session');

// The captcha gate runs before extension pre-auth rejection: a humanity
// proof is the cheaper check and bots must never reach account logic.
$blockedLogin = $captchaKernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $captchaCsrf,
    'username' => 'blocked',
    'password' => 'wrong',
], ['REMOTE_ADDR' => $captchaIp]));
$captchaEvent = end($failureEvents) ?: [];
ok(($captchaEvent['status'] ?? '') === 'captcha', 'captcha verification precedes pre-auth extension gates');

// A passing proof lets the correct credentials through.
$captchaVerifyMode = true;
$provedLogin = $captchaKernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $captchaCsrf,
    'username' => 'admin',
    'password' => $password,
], ['REMOTE_ADDR' => $captchaIp]));
ok($provedLogin->status() === 303, 'correct credentials pass once the captcha proof verifies');
clearAuthSessionState();

// No provider means null after every listener, and the requirement stays
// inert: active only when the providing plugin is present, exactly as the
// feature is documented. A fresh address keeps the counts unambiguous.
$captchaVerifyMode = null;
$inertIp = '198.51.100.91';
$inertPage = $captchaKernel->handle(new Request('GET', '/login', [], [], ['REMOTE_ADDR' => $inertIp]));
$inertCsrf = authCsrf($inertPage);
foreach (['stuff-three', 'stuff-four'] as $stuffed) {
    $captchaKernel->handle(new Request('POST', '/login', [], [
        'csrf_token' => $inertCsrf,
        'username' => $stuffed,
        'password' => 'wrong',
    ], ['REMOTE_ADDR' => $inertIp]));
}
$inertLogin = $captchaKernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $inertCsrf,
    'username' => 'admin',
    'password' => $password,
], ['REMOTE_ADDR' => $inertIp]));
ok($inertLogin->status() === 303, 'without a captcha provider the requirement stays inert and login proceeds');
clearAuthSessionState();

// A provider returning garbage is a broken security control and fails closed.
$captchaVerifyMode = 'not-a-boolean';
$garbageIp = '198.51.100.92';
$garbagePage = $captchaKernel->handle(new Request('GET', '/login', [], [], ['REMOTE_ADDR' => $garbageIp]));
$garbageCsrf = authCsrf($garbagePage);
foreach (['stuff-five', 'stuff-six'] as $stuffed) {
    $captchaKernel->handle(new Request('POST', '/login', [], [
        'csrf_token' => $garbageCsrf,
        'username' => $stuffed,
        'password' => 'wrong',
    ], ['REMOTE_ADDR' => $garbageIp]));
}
$garbageLogin = $captchaKernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $garbageCsrf,
    'username' => 'admin',
    'password' => $password,
], ['REMOTE_ADDR' => $garbageIp]));
ok($garbageLogin->status() === 403 && pk_apply_filter('auth.user', null, ['kernel' => $captchaKernel]) === null,
    'a malformed captcha verdict fails closed');
$captchaVerifyMode = null;

// The counting must reach past the threshold even when the address throttle
// budget itself is zeroed: counting is infrastructure, limiting is the budget.
$zeroBudgetConfig = $captchaAuthConfig;
$zeroBudgetConfig['login']['throttle_attempts'] = 0;
$zeroBudgetConfig['login']['throttle_ip_attempts'] = 0;
$zeroBudgetConfig['login']['throttle_global_attempts'] = 0;
$zeroBudgetRoot = makeAuthApp(true, ['auth'], $zeroBudgetConfig);
$zeroBudgetKernel = Kernel::boot($zeroBudgetRoot);
$zeroBudgetKernel->handle(new Request('GET', '/', [], [], []));
$zeroIp = '198.51.100.93';
$zeroPage = $zeroBudgetKernel->handle(new Request('GET', '/login', [], [], ['REMOTE_ADDR' => $zeroIp]));
$zeroCsrf = authCsrf($zeroPage);
foreach (['stuff-seven', 'stuff-eight'] as $stuffed) {
    $zeroBudgetKernel->handle(new Request('POST', '/login', [], [
        'csrf_token' => $zeroCsrf,
        'username' => $stuffed,
        'password' => 'wrong',
    ], ['REMOTE_ADDR' => $zeroIp]));
}
$zeroRender = $zeroBudgetKernel->handle(new Request('GET', '/login', [], [], ['REMOTE_ADDR' => $zeroIp]));
ok(str_contains($zeroRender->body(), 'test-captcha-widget'), 'captcha counting survives fully zeroed throttle budgets');
$zeroCsrf = authCsrf($zeroRender);
$captchaVerifyMode = false;
$zeroLogin = $zeroBudgetKernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $zeroCsrf,
    'username' => 'admin',
    'password' => $password,
], ['REMOTE_ADDR' => $zeroIp]));
ok($zeroLogin->status() === 403 && str_contains($zeroLogin->body(), 'captcha verification failed'), 'the captcha gate engages with fully zeroed throttle budgets');
$captchaVerifyMode = null;
clearAuthSessionState();

// --- End to end: the antispam challenge provider through the login flow ----

// The whole point of the hook contract: two plugins that know nothing of
// each other's classes produce a working no-JavaScript login captcha. The
// controllable verify filter registered above must step aside for the real
// provider to answer, so it stays in null passthrough here.
$e2eConfig = $baseAuthConfig;
$e2eConfig['login']['captcha_after_failures'] = 2;
$e2eRoot = makeAuthApp(true, ['auth', 'antispam'], $e2eConfig);
symlink(dirname(__DIR__, 3) . '/plugins/antispam', $e2eRoot . '/plugins/antispam');
file_put_contents($e2eRoot . '/config/plugins/antispam.conf.php', "<?php\nreturn ['login_captcha' => ['provider' => 'challenge']];\n");
$e2eKernel = Kernel::boot($e2eRoot);
$e2eKernel->handle(new Request('GET', '/', [], [], []));
clearAuthSessionState();

$e2eIp = '198.51.100.95';
$e2ePage = $e2eKernel->handle(new Request('GET', '/login', [], [], ['REMOTE_ADDR' => $e2eIp]));
ok(!str_contains($e2ePage->body(), 'pk-challenge-response'), 'end-to-end: no challenge input before the failure threshold');
$e2eCsrf = authCsrf($e2ePage);
foreach (['e2e-one', 'e2e-two'] as $stuffed) {
    $e2eKernel->handle(new Request('POST', '/login', [], [
        'csrf_token' => $e2eCsrf,
        'username' => $stuffed,
        'password' => 'wrong',
    ], ['REMOTE_ADDR' => $e2eIp]));
}
$e2ePage = $e2eKernel->handle(new Request('GET', '/login', [], [], ['REMOTE_ADDR' => $e2eIp]));
ok(str_contains($e2ePage->body(), 'pk-challenge-response') && !str_contains($e2ePage->body(), '<script src="https://challenges.cloudflare.com'),
    'end-to-end: the challenge widget renders through the real provider chain');
$e2eCsrf = authCsrf($e2ePage);

// Correct credentials without the challenge answer fail; the audit status
// is the captcha one.
$e2eDenied = $e2eKernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $e2eCsrf,
    'username' => 'admin',
    'password' => $password,
], ['REMOTE_ADDR' => $e2eIp]));
ok($e2eDenied->status() === 403 && str_contains($e2eDenied->body(), 'captcha verification failed'), 'end-to-end: correct password fails without the challenge answer');
$e2eEvent = end($failureEvents) ?: [];
ok(($e2eEvent['status'] ?? '') === 'captcha', 'end-to-end: the failure audits with the captcha status');

// Solving the challenge passes the login. The test reads the minted answer
// from the session state exactly as the rendered image would show it.
$e2eAnswer = (string)($_SESSION['pagekitchen_antispam_challenge_login']['answer'] ?? '');
ok($e2eAnswer !== '', 'end-to-end: the render minted a session challenge');
$e2eSolved = $e2eKernel->handle(new Request('POST', '/login', [], [
    'csrf_token' => $e2eCsrf,
    'username' => 'admin',
    'password' => $password,
    'pk-challenge-response' => $e2eAnswer,
], ['REMOTE_ADDR' => $e2eIp]));
ok($e2eSolved->status() === 303, 'end-to-end: correct credentials pass with the solved challenge');
clearAuthSessionState();

// --- Deactivated accounts at the login boundary -------------------------------------------
// A correct password on a deactivated account never reaches a session. The
// approval chain runs seeded rejected: a listener may supply an internal
// redirect into a deferred reactivation flow, but without one the failure is
// byte-identical to a wrong password, because any difference confirms both
// the account and its secret. Even a listener that force-approves cannot
// authenticate an inactive account — approval is not its decision to make.

$inactiveConfig = $baseAuthConfig;
$inactiveConfig['users']['dormant'] = [
    'id' => 'dormant-id',
    'password_hash' => $passwordHash,
    'display_name' => 'Dormant',
    'roles' => [],
    'active' => false,
];
$inactiveConfig['users']['activeuser'] = [
    'id' => 'active-id',
    'password_hash' => $passwordHash,
    'display_name' => 'Active',
    'roles' => [],
    'active' => true,
];
$inactiveKernel = Kernel::boot(makeAuthApp(true, ['auth'], $inactiveConfig));
$inactiveKernel->handle(new Request('GET', '/', [], [], []));
$inactiveService = AuthService::forKernel($inactiveKernel);

// One variable-driven approve listener for the whole section: hooks cannot
// be unregistered, and the pass-through default keeps the pin matrix honest.
$approveStub = null;
pk_register_filter('auth.login.approve', static function (mixed $approval, array $context) use (&$approveStub): mixed {
    if (!is_array($approveStub)) {
        return $approval;
    }
    return array_merge(is_array($approval) ? $approval : [], $approveStub);
});

$correctInactive = $inactiveService->attempt('dormant', 'correct horse battery staple', false, '198.51.100.201', []);
ok(($correctInactive['status'] ?? '') === 'failed', 'a correct password on a deactivated account fails without a listener');
ok(($correctInactive['message'] ?? '') === 'The username or password is incorrect.', 'the failure carries the wrong-password message verbatim');
$wrongInactive = $inactiveService->attempt('dormant', 'not the password', false, '198.51.100.202', []);
ok(($wrongInactive['status'] ?? '') === ($correctInactive['status'] ?? '') && ($wrongInactive['message'] ?? '') === ($correctInactive['message'] ?? ''), 'correct and wrong passwords on a deactivated account are indistinguishable');

$approveStub = ['approved' => true];
$forceApproved = $inactiveService->attempt('dormant', 'correct horse battery staple', false, '198.51.100.203', []);
ok(($forceApproved['status'] ?? '') === 'failed', 'a force-approving listener cannot authenticate a deactivated account');
ok($inactiveService->currentUser() === null, 'no session exists after the force-approved attempt');

$approveStub = ['approved' => false, 'redirect' => 'reactivate'];
$deferred = $inactiveService->attempt('dormant', 'correct horse battery staple', false, '198.51.100.204', []);
ok(($deferred['status'] ?? '') === 'rejected' && ($deferred['redirect'] ?? '') === 'reactivate', 'a listener redirect defers the deactivated login');
ok($inactiveService->currentUser() === null, 'the deferred login establishes no session');

$approveStub = ['approved' => false, 'redirect' => 'https://evil.example.net/steal'];
$externalDeferred = $inactiveService->attempt('dormant', 'correct horse battery staple', false, '198.51.100.205', []);
ok(($externalDeferred['status'] ?? '') === 'failed', 'an external redirect answer degrades to the generic failure');
$approveStub = null;

// The active-account approval flow is unaffected by the inactive handling.
// The control user is not admin on purpose: an earlier section permanently
// defers every admin login into a simulated two-factor rejection.
$activeApproval = $inactiveService->attempt('activeuser', 'correct horse battery staple', false, '198.51.100.206', []);
ok(($activeApproval['status'] ?? '') === 'success', 'active accounts still sign in normally');
$inactiveService->logout();
unset($_SESSION['pagekitchen_auth']);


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
// --- Chain introspection and revocation against the file-backed store ---------------------
// The account plugin's security overview consumes these methods through the
// neutral filters; here they are pinned against the file-backed default
// store, which the account suite never exercises because the users plugin
// always swaps in the database store there. Chains are issued through the
// service API directly rather than the login flow, because the sections
// above register poisonous hooks that cannot be withdrawn — the login flow
// is already pinned end to end in the sections before them.
$listRoot = makeAuthApp(true, ['auth'], $remConfig);
$listKernel = Kernel::boot($listRoot);
// Plugins load lazily on the first request; the filter guards read the
// manager, so the boot must handle one before any filter probing.
$listKernel->handle(new Request('GET', '/', [], [], []));
$listTokens = RememberTokens::forKernel($listKernel);
$listAccount = ['id' => 'rem-id', 'fingerprint' => str_repeat('ab', 16)];
$listTokens->issue($listAccount);
$listTokens->issue($listAccount);
// Issuing twice from one service deletes no rows: nothing is ever presented
// in these requests, so both chains coexist as two devices would.
$fileRows = remChains($listRoot);
ok(count($fileRows) === 2, 'two issued chains coexist in the file store');

$listChains = $listTokens->chainsForAccount('rem-id');
ok(is_array($listChains) && count($listChains) === 2, 'chainsForAccount lists both file-backed chains');
$firstRow = is_array($listChains) ? ($listChains[0] ?? []) : [];
ok(isset($firstRow['selector'], $firstRow['created_at'], $firstRow['last_used_at'], $firstRow['expires_at']), 'public chain rows carry the overview fields');
ok(!isset($firstRow['validator_hash']) && !isset($firstRow['fingerprint']) && !isset($firstRow['account_id']), 'public chain rows strip secrets and internals');
ok($listTokens->chainsForAccount('') === null, 'an empty account id lists nothing');

// Owner scoping: a chain never dies for the wrong account id.
$fileSelectors = array_values(array_map(static fn(array $row): string => (string)$row['selector'], $fileRows));
$firstListSelector = $fileSelectors[0] ?? '';
$secondListSelector = $fileSelectors[1] ?? '';
ok($listTokens->revokeChain('someone-else', $firstListSelector) === false, 'revocation with the wrong owner refuses');
ok(count((array)$listTokens->chainsForAccount('rem-id')) === 2, 'a refused revocation changes nothing');
ok($listTokens->revokeChain('rem-id', $firstListSelector) === true, 'owner-scoped revocation succeeds');
ok(count((array)$listTokens->chainsForAccount('rem-id')) === 1, 'exactly the one chain is gone');

// Revoking others keeps only the keeper.
$revokeCount = $listTokens->revokeOthersForAccount('rem-id', $secondListSelector);
$remaining = array_map(static fn(array $row): string => (string)$row['selector'], (array)$listTokens->chainsForAccount('rem-id'));
ok($revokeCount === 0 && $remaining === [$secondListSelector], 'revoking others keeps the presented chain');

// The filter contract strips through the same boundary.
$filterResult = pk_apply_filter('auth.remember.chains', null, ['kernel' => $listKernel, 'account_id' => 'rem-id']);
ok(is_array($filterResult) && ($filterResult['available'] ?? false) === true && count((array)$filterResult['chains']) === 1, 'the chains filter answers with the available overview');
$noAuthKernel = Kernel::boot(makeAuthApp(true, [], $remConfig));
$noAuthKernel->handle(new Request('GET', '/', [], [], []));
$noAuthResult = pk_apply_filter('auth.remember.chains', null, ['kernel' => $noAuthKernel, 'account_id' => 'rem-id']);
ok($noAuthResult === null, 'the chains filter passes through where auth is not loaded');

// --- The account home contract -----------------------------------------------------------
// Registered last because the stub filter cannot be unregistered: everything
// above already proved the listener-free classic world, including the
// authenticated session page rendering on the login path.

$homelessKernel = Kernel::boot(makeAuthApp(true, ['auth'], $baseAuthConfig));
$homelessKernel->handle(new Request('GET', '/', [], [], []));
ok(AuthService::forKernel($homelessKernel)->accountHomePath() === '', 'no listener means no account home');

// One filter registration driven by a variable, because hooks cannot be
// unregistered and several answer shapes need pinning in one process.
$homeStub = null;
pk_register_filter('auth.account_home.path', static function (mixed $path, array $context) use (&$homeStub): mixed {
    return is_string($homeStub) ? $homeStub : $path;
});

$homeStub = 'https://evil.example.net/steal';
ok(AuthService::forKernel($homelessKernel)->accountHomePath() === '', 'an external account home answer is refused');
$homeStub = '//evil.example.net/steal';
ok(AuthService::forKernel($homelessKernel)->accountHomePath() === '', 'a protocol-relative account home answer is refused');
$homeStub = 'login';
ok(AuthService::forKernel($homelessKernel)->accountHomePath() === '', 'an answer pointing at the login page itself is refused');
$homeStub = 'account';
ok(AuthService::forKernel($homelessKernel)->accountHomePath() === 'account', 'a valid internal answer resolves');

AuthService::forKernel($homelessKernel)->establishSession('admin-id', false, 'test', ['ip' => '203.0.113.99']);
$homeNav = pk_apply_filter('navigation.items', [], ['kernel' => $homelessKernel]);
ok(in_array(['label' => 'Administrator', 'path' => 'account'], $homeNav, true), 'the identity entry points at the account home when one answers');
ok(!in_array(['label' => 'Administrator', 'path' => 'login'], $homeNav, true), 'the identity entry no longer points at the bare login page');
$homeRedirect = $homelessKernel->handle(new Request('GET', '/login', [], [], []));
ok($homeRedirect->status() === 303, 'the authenticated login page redirects when an account home answers');
ok(str_contains((string)($homeRedirect->headers()['Location'] ?? ''), 'page=account'), 'the account home redirect lands on the answered path');

// The logout control filter: trusted markup for account-management features.
// It renders only for an engaged authenticated visitor and never where the
// plugin is not loaded.
$logoutForm = pk_apply_filter('auth.logout.form', '', ['kernel' => $homelessKernel]);
ok(str_contains($logoutForm, 'auth-logout-form') && str_contains($logoutForm, 'page=logout'), 'the logout form filter renders the control for the authenticated visitor');
$anonKernel = Kernel::boot(makeAuthApp(true, ['auth'], $baseAuthConfig));
$anonKernel->handle(new Request('GET', '/', [], [], []));
unset($_SESSION['pagekitchen_auth']);
ok(pk_apply_filter('auth.logout.form', '', ['kernel' => $anonKernel]) === '', 'the logout form filter renders nothing for anonymous visitors');
$noAuthHomeKernel = Kernel::boot(makeAuthApp(true, [], $baseAuthConfig));
$noAuthHomeKernel->handle(new Request('GET', '/', [], [], []));
ok(pk_apply_filter('auth.logout.form', '', ['kernel' => $noAuthHomeKernel]) === '', 'the logout form filter passes through where auth is not loaded');

// --- The session establish and end filters --------------------------------------------------

// establish is the filter form of the documented completion point: deferred
// flows finish through it. end terminates the current authentication exactly
// like the logout control.
$established = pk_apply_filter('auth.session.establish', null, [
    'kernel' => $inactiveKernel,
    'account_id' => 'admin-id',
    'source' => 'test',
    'ip' => '198.51.100.207',
]);
ok(is_array($established) && ($established['username'] ?? '') === 'admin', 'the establish filter creates a session for an active account');
ok(pk_apply_filter('auth.user', null, ['kernel' => $inactiveKernel]) !== null, 'the established session resolves');

$ended = pk_apply_filter('auth.session.end', null, ['kernel' => $inactiveKernel]);
ok($ended === true, 'the end filter answers true after acting');
ok(pk_apply_filter('auth.user', null, ['kernel' => $inactiveKernel]) === null, 'the session is gone after the end filter');

$refusedInactive = pk_apply_filter('auth.session.establish', null, [
    'kernel' => $inactiveKernel,
    'account_id' => 'dormant-id',
    'source' => 'test',
]);
ok($refusedInactive === null, 'the establish filter refuses a deactivated account');
$refusedUnknown = pk_apply_filter('auth.session.establish', null, [
    'kernel' => $inactiveKernel,
    'account_id' => 'nobody',
    'source' => 'test',
]);
ok($refusedUnknown === null, 'the establish filter refuses an unknown account');

$noAuthSessKernel = Kernel::boot(makeAuthApp(true, [], $baseAuthConfig));
$noAuthSessKernel->handle(new Request('GET', '/', [], [], []));
ok(pk_apply_filter('auth.session.establish', null, ['kernel' => $noAuthSessKernel, 'account_id' => 'admin-id']) === null, 'the establish filter passes through where auth is not loaded');
ok(pk_apply_filter('auth.session.end', null, ['kernel' => $noAuthSessKernel]) === null, 'the end filter passes through where auth is not loaded');
unset($_SESSION['pagekitchen_auth']);

PluginRouteRegistry::reset();

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
