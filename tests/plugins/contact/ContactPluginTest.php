<?php
declare(strict_types=1);

/**
 * Contact plugin end-to-end tests.
 *
 * Covers the complete public flow without needing real email infrastructure:
 * form rendering, validation, delivery, flash output after redirect, the
 * navigation entry, and disabled-plugin isolation. Spam protection is covered
 * as integration through the real hook contract with the antispam plugin
 * enabled — including the honest inverse: with antispam disabled the form
 * works and delivers unprotected.
 *
 * Run: php tests/plugins/contact/ContactPluginTest.php
 */

// Start the test session before any output. Web requests enter the controller
// before output, so this mirrors the production ordering while keeping the CLI
// test free of session cookie warnings.
session_start();

require_once dirname(__DIR__, 3) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/test-support.php';

use PageKitchen\Core\Kernel;
use PageKitchen\Core\PluginRouteRegistry;
use PageKitchen\Core\Request;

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

function makeContactApp(bool $contactEnabled, ?string $navigationLabel = null, bool $navigationHasContact = false, array $antispamExtra = [], bool $antispamEnabled = true, bool $emailEnabled = true): string
{
    $root = sys_get_temp_dir() . '/pk-contact-test-' . getmypid() . '-' . uniqid();
    pk_test_register_cleanup($root);
    mkdir($root . '/config/plugins', 0777, true);
    mkdir($root . '/content/pages', 0777, true);
    mkdir($root . '/app/Views/layouts', 0777, true);
    mkdir($root . '/app/Views/pages', 0777, true);
    mkdir($root . '/app/Views/errors', 0777, true);
    mkdir($root . '/plugins', 0777, true);
    symlink(dirname(__DIR__, 3) . '/plugins/contact', $root . '/plugins/contact');
    symlink(dirname(__DIR__, 3) . '/plugins/antispam', $root . '/plugins/antispam');
    symlink(dirname(__DIR__, 3) . '/plugins/email', $root . '/plugins/email');

    $enabledList = [];
    if ($contactEnabled) {
        $enabledList[] = "'contact'";
    }
    if ($antispamEnabled) {
        $enabledList[] = "'antispam'";
    }
    if ($emailEnabled) {
        $enabledList[] = "'email'";
    }
    $enabled = '[' . implode(', ', $enabledList) . ']';
    // A null label leaves the key absent so the plugin default applies; any
    // string — including the empty one — is written into the fixture config.
    $labelLine = $navigationLabel === null ? '' : "\n        'navigation_label' => '{$navigationLabel}',";
    $navigation = $navigationHasContact ? "[['label' => 'Reach us', 'path' => 'contact']]" : '[]';
    file_put_contents($root . '/config/pagekitchen.defaults.php', <<<PHP
<?php
return [
    'site' => ['name' => 'Fixture', 'slogan' => '', 'base_url' => 'http://localhost', 'language' => 'en'],
    'theme' => 'base',
    'routing' => ['mode' => 'query'],
    'navigation' => {$navigation},
    'database' => ['enabled' => false],
    'auth' => ['enabled' => false],
    'plugins' => ['enabled' => {$enabled}],
];
PHP);
    // The antispam section lives in the plugin-owned configuration file —
    // the fixture exercises the real per-plugin config mechanism rather than
    // a legacy section in the main file. Test submissions are instant and
    // numerous, so the fixture drops the fill-time floor and the volume caps
    // unless a scenario overrides them through $antispamExtra.
    $antispamExtra += ['min_fill_seconds' => 0, 'rate_limit_per_ip' => 0, 'rate_limit_global' => 0];
    $extraLines = '';
    foreach ($antispamExtra as $key => $value) {
        $extraLines .= "\n    '{$key}' => " . var_export($value, true) . ',';
    }
    file_put_contents($root . '/config/plugins/antispam.conf.php', <<<PHP
<?php
return [{$extraLines}
];
PHP);
    file_put_contents($root . '/config/plugins/contact.conf.php', <<<PHP
<?php
return [
    'recipient' => 'contact@example.test',{$labelLine}
];
PHP);
    file_put_contents($root . '/config/plugins/email.conf.php', <<<'PHP'
<?php
return [
    'transport' => 'file',
    'from' => 'no-reply@example.test',
    'outbox_dir' => 'data/email-outbox',
];
PHP);
    file_put_contents($root . '/config/routes.php', <<<'PHP'
<?php
use PageKitchen\Controllers\PageController;
return [
    '/' => [PageController::class, 'home'],
    '/{slug}' => [PageController::class, 'show'],
];
PHP);
    // The fixture layout lists the shared navigation labels so the test can
    // verify the plugin's automatic navigation entry.
    file_put_contents($root . '/app/Views/layouts/base.php', 'layout[<?php foreach (($navigation ?? []) as $navItem): ?>|<?= $navItem["label"] ?? "" ?><?php endforeach; ?><?= $content ?>]');
    file_put_contents($root . '/app/Views/pages/page.php', 'page');
    file_put_contents($root . '/app/Views/errors/404.php', 'missing');
    file_put_contents($root . '/content/pages/home.md', "---\ntitle: Home\n---\n\nHome body.\n");
    return $root;
}

/** The email plugin's file-transport outbox inside one fixture root. */
function contactOutboxFiles(string $root): array
{
    return glob($root . '/data/email-outbox/*.eml') ?: [];
}

/** Fetch the form and pull a fresh nonce out of its markup. */
function freshContactToken(Kernel $kernel): string
{
    $response = $kernel->handle(new Request('GET', '/contact', [], [], []));
    preg_match('/name="as_token" value="([^"]+)"/', $response->body(), $match);
    return $match[1] ?? '';
}

function validContactPost(string $token): array
{
    return [
        'as_token' => $token,
        'name' => 'Example Person',
        'email' => 'person@example.test',
        'subject' => 'Hello there',
        'message' => "This is a test message.\nIt has two lines.",
    ];
}

$_SERVER['SCRIPT_NAME'] = '/index.php';

// The unprotected scenario must run before the first antispam-enabled kernel
// boots in this process: hook registrations are process-global state, so once
// an antispam kernel has booted its filters answer every later kernel too.
// It uses its own spool so later delivery counts are unaffected.
$unprotectedRoot = makeContactApp(true, null, false, [], false);
$unprotectedKernel = Kernel::boot($unprotectedRoot);
$response = $unprotectedKernel->handle(new Request('GET', '/contact', [], [], []));
ok($response->status() === 200, 'unprotected form still renders');
ok(!str_contains($response->body(), 'as_token'), 'unprotected form carries no protection fields');
$response = $unprotectedKernel->handle(new Request('POST', '/contact', [], validContactPost(''), []));
ok($response->status() === 303, 'unprotected submission delivers without any token');
ok(count(contactOutboxFiles($unprotectedRoot)) === 1, 'unprotected message reaches the outbox');

$root = makeContactApp(true);
$kernel = Kernel::boot($root);

$response = $kernel->handle(new Request('GET', '/contact', [], [], []));
ok($response->status() === 200, 'contact plugin serves the form');
ok(str_contains($response->body(), 'class="stacked-form"'), 'contact form renders');
ok(str_contains($response->body(), 'name="as_token"'), 'form includes the protection nonce field');
ok(str_contains($response->body(), 'name="website"'), 'form includes the honeypot field');
preg_match('/name="as_token" value="([^"]+)"/', $response->body(), $tokenMatch);
$token = $tokenMatch[1] ?? '';
ok($token !== '', 'nonce can be read from the rendered form');

$secondToken = freshContactToken($kernel);
ok($secondToken !== '' && $secondToken !== $token, 'every rendered form carries a fresh nonce');

// The first nonce stays valid after later renders: the session pool covers
// visitors with several open tabs.
$response = $kernel->handle(new Request('POST', '/contact', [], validContactPost($token), []));
ok($response->status() === 303, 'valid submission redirects after delivery');
ok(($response->headers()['Location'] ?? '') === '/?page=contact', 'valid submission redirects back to contact');
$files = contactOutboxFiles($root);
ok(count($files) === 1, 'file transport writes one outbox message');
$spooled = $files === [] ? '' : (string)file_get_contents($files[0]);
ok(str_contains($spooled, 'To: contact@example.test'), 'spooled message uses configured recipient');
ok(str_contains($spooled, 'Reply-To: person@example.test'), 'spooled message uses submitter as Reply-To');
ok(str_contains($spooled, 'Subject: Contact form: Hello there'), 'spooled message includes safe subject');
ok(str_contains($spooled, 'This is a test message.'), 'spooled message includes submitted body');

$response = $kernel->handle(new Request('GET', '/contact', [], [], []));
ok(str_contains($response->body(), 'Your message has been sent.'), 'success flash renders after redirect');

// Replay: the nonce above was consumed by the successful submission, so the
// classic bot pattern — capture once, submit many times — dies here.
$response = $kernel->handle(new Request('POST', '/contact', [], validContactPost($token), []));
ok($response->status() === 403, 'replayed nonce is rejected');
ok(str_contains($response->body(), 'security token is invalid'), 'replay renders the invalid-token message');
ok(count(contactOutboxFiles($root)) === 1, 'replayed submission is not delivered');

$invalidPost = validContactPost(freshContactToken($kernel));
$invalidPost['email'] = 'not-an-email';
$response = $kernel->handle(new Request('POST', '/contact', [], $invalidPost, []));
ok($response->status() === 422, 'invalid email is rejected');
ok(str_contains($response->body(), 'Please enter a valid email address.'), 'validation error renders');
ok(str_contains($response->body(), 'value="Example Person"'), 'valid entered fields are preserved');

$missingTokenPost = validContactPost('');
unset($missingTokenPost['as_token']);
$response = $kernel->handle(new Request('POST', '/contact', [], $missingTokenPost, []));
ok($response->status() === 403, 'missing nonce is rejected');

$forgedPost = validContactPost(bin2hex(random_bytes(32)));
$response = $kernel->handle(new Request('POST', '/contact', [], $forgedPost, []));
ok($response->status() === 403, 'forged nonce is rejected');

$honeypotPost = validContactPost(freshContactToken($kernel));
$honeypotPost['website'] = 'spam.example';
$response = $kernel->handle(new Request('POST', '/contact', [], $honeypotPost, []));
ok($response->status() === 303, 'honeypot submission receives a normal redirect');
ok(count(contactOutboxFiles($root)) === 1, 'honeypot submission is not delivered');

$injectionPost = validContactPost(freshContactToken($kernel));
$injectionPost['subject'] = "Hello\r\nX-Injected: yes";
$response = $kernel->handle(new Request('POST', '/contact', [], $injectionPost, []));
ok($response->status() === 303, 'multiline subject input is accepted only after normalization');
// Normalization flattens CR/LF into spaces, so the input text survives in
// the subject but can never become a header line of its own.
$injected = false;
foreach (contactOutboxFiles($root) as $spoolFile) {
    $injected = $injected || (bool)preg_match('/^X-Injected/m', (string)file_get_contents($spoolFile));
}
ok(!$injected, 'CRLF in the subject cannot inject headers');

// Content scoring end-to-end: a link-drop spam shape is rejected honestly,
// never delivered, and visible in the quarantine with its reason codes.
$spoolCount = count(contactOutboxFiles($root));
$spamPost = validContactPost(freshContactToken($kernel));
$spamPost['message'] = "Check https://spam1.example and https://spam2.example or www.spam3.example now";
$response = $kernel->handle(new Request('POST', '/contact', [], $spamPost, []));
ok($response->status() === 422, 'spam-shaped submission is rejected');
ok(str_contains($response->body(), 'looks like spam'), 'spam rejection is honest about the reason');
ok(count(contactOutboxFiles($root)) === $spoolCount, 'spam-shaped submission is not delivered');
$quarantineFile = $root . '/data/antispam-quarantine.log';
ok(is_file($quarantineFile), 'quarantine log is written');
$quarantined = (string)file_get_contents($quarantineFile);
ok(str_contains($quarantined, 'content_links:3'), 'quarantine entry carries the scoring reason codes');
ok(str_contains($quarantined, 'spam1.example'), 'quarantine entry preserves the content for review');

// Borderline content passes: one link in a genuine message is normal human
// behavior and must not be punished.
$borderlinePost = validContactPost(freshContactToken($kernel));
$borderlinePost['message'] = 'I read https://example.test/article and would like a quote for the same setup.';
$spoolCount = count(contactOutboxFiles($root));
$response = $kernel->handle(new Request('POST', '/contact', [], $borderlinePost, []));
ok($response->status() === 303, 'single-link genuine message is delivered');
ok(count(contactOutboxFiles($root)) === $spoolCount + 1, 'single-link message reaches the outbox');

// The honeypot discard is quarantined as well: nothing evaporates silently.
$before = is_file($quarantineFile) ? count(file($quarantineFile)) : 0;
$hpPost = validContactPost(freshContactToken($kernel));
$hpPost['website'] = 'spam.example';
$kernel->handle(new Request('POST', '/contact', [], $hpPost, []));
$after = is_file($quarantineFile) ? count(file($quarantineFile)) : 0;
ok($after === $before + 1, 'honeypot submission lands in the quarantine log');
ok(str_contains((string)file_get_contents($quarantineFile), 'honeypot'), 'honeypot entry names its reason');

// Scoring can be disabled for sites whose genuine mail trips it.
$noScoreRoot = makeContactApp(true, null, false, ['spam_score_threshold' => 0]);
$noScoreKernel = Kernel::boot($noScoreRoot);
$spammyPost = validContactPost(freshContactToken($noScoreKernel));
$spammyPost['message'] = 'We actually sell crypto casino backlinks: https://a.example https://b.example https://c.example';
$response = $noScoreKernel->handle(new Request('POST', '/contact', [], $spammyPost, []));
ok($response->status() === 303, 'zero scoring threshold disables rejection');
ok(count(contactOutboxFiles($noScoreRoot)) === 1, 'spam-shaped message is delivered when scoring is off');

// Throttling end-to-end: a capped kernel rejects excess attempts with 429,
// and rejected attempts burn budget exactly like successful ones.
$throttledRoot = makeContactApp(true, null, false, ['rate_limit_per_ip' => 2]);
$throttledKernel = Kernel::boot($throttledRoot);
$server = ['REMOTE_ADDR' => '10.9.9.9'];
$kernel_request = static fn(array $post): Request => new Request('POST', '/contact', [], $post, $server);
$response = $throttledKernel->handle($kernel_request(validContactPost(freshContactToken($throttledKernel))));
ok($response->status() === 303, 'throttle: first attempt passes');
// Two rejected attempts burn the same budget as good ones — nonce-less posts
// count, or probing would be free.
$response = $throttledKernel->handle($kernel_request(['name' => 'x']));
ok($response->status() === 403, 'throttle: nonce-less attempt is rejected');
$response = $throttledKernel->handle($kernel_request(validContactPost(freshContactToken($throttledKernel))));
ok($response->status() === 429, 'throttle: the cap rejects excess attempts with 429');
ok(str_contains($response->body(), 'Too many messages'), 'throttle: the 429 page is honest about the reason');

// Captcha integration: an enabled kernel renders the widget and widens the
// content security policy for exactly the provider's domains.
$captchaKernel = Kernel::boot(makeContactApp(true, null, false, [
    'captcha' => ['provider' => 'turnstile', 'site_key' => 'test-site-key', 'secret_key' => 'test-secret'],
]));
$response = $captchaKernel->handle(new Request('GET', '/contact', [], [], []));
ok(str_contains($response->body(), 'class="cf-turnstile"'), 'captcha widget renders when enabled');
ok(str_contains($response->body(), 'data-sitekey="test-site-key"'), 'captcha widget carries the site key');
$csp = $response->headers()['Content-Security-Policy'] ?? '';
ok(str_contains($csp, 'script-src challenges.cloudflare.com'), 'CSP allows the provider script domain');
ok(str_contains($csp, 'frame-src challenges.cloudflare.com'), 'CSP allows the provider frame domain');

$response = $kernel->handle(new Request('GET', '/contact', [], [], []));
ok(!str_contains($response->body(), 'cf-turnstile'), 'no widget renders when captcha is disabled');
$csp = $response->headers()['Content-Security-Policy'] ?? '';
ok(!str_contains($csp, 'cloudflare'), 'CSP stays tight when captcha is disabled');

$response = $kernel->handle(new Request('GET', '/contact/extra', [], [], []));
ok($response->status() === 404, 'unknown contact action is not found');

// Navigation integration: an enabled plugin advertises its reachable form.
$response = $kernel->handle(new Request('GET', '/', [], [], []));
ok(substr_count($response->body(), '|Contact') === 1, 'contact plugin appends its navigation entry by default');

$customKernel = Kernel::boot(makeContactApp(true, 'Write to us'));
$response = $customKernel->handle(new Request('GET', '/', [], [], []));
ok(str_contains($response->body(), '|Write to us'), 'custom navigation label renders');
ok(!str_contains($response->body(), '|Contact'), 'custom label replaces the default');

$hiddenKernel = Kernel::boot(makeContactApp(true, ''));
$response = $hiddenKernel->handle(new Request('GET', '/', [], [], []));
ok(!str_contains($response->body(), '|Contact'), 'empty navigation label disables the automatic entry');

$dedupKernel = Kernel::boot(makeContactApp(true, null, true));
$response = $dedupKernel->handle(new Request('GET', '/', [], [], []));
ok(!str_contains($response->body(), '|Contact'), 'configured contact entry is never duplicated');
ok(substr_count($response->body(), '|Reach us') === 1, 'configured contact entry survives untouched');

// Without an enabled email provider the contract passes its default through:
// delivery is unavailable and the visitor gets the honest not-configured
// surface, never a pretended success.
$noEmailRoot = makeContactApp(true, null, false, [], true, false);
$noEmailKernel = Kernel::boot($noEmailRoot);
$noEmailPost = validContactPost(freshContactToken($noEmailKernel));
$response = $noEmailKernel->handle(new Request('POST', '/contact', [], $noEmailPost, []));
ok($response->status() === 500, 'no email provider surfaces the not-configured error');
ok(str_contains($response->body(), 'not configured'), 'not-configured message is honest about the cause');
ok(count(contactOutboxFiles($noEmailRoot)) === 0, 'no provider means nothing pretends delivery');

PluginRouteRegistry::reset();
$disabledRoot = makeContactApp(false);
$disabledKernel = Kernel::boot($disabledRoot);
$response = $disabledKernel->handle(new Request('GET', '/contact', [], [], []));
ok($response->status() === 404, 'disabled contact plugin does not serve the route');

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
