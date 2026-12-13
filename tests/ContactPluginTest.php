<?php
declare(strict_types=1);

/**
 * Contact plugin end-to-end tests.
 *
 * Covers the complete public flow without needing real email infrastructure:
 * form rendering, CSRF rejection, validation, honeypot behavior, file-spool
 * delivery, flash output after redirect, and disabled-plugin isolation.
 *
 * Run: php tests/ContactPluginTest.php
 */

// Start the test session before any output. Web requests enter the controller
// before output, so this mirrors the production ordering while keeping the CLI
// test free of session cookie warnings.
session_start();

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once __DIR__ . '/test-support.php';

use PageKitchen\Core\Kernel;
use PageKitchen\Core\PluginRouteRegistry;
use PageKitchen\Core\Request;
use PageKitchen\Plugins\Contact\Services\ContactMailer;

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

function makeContactApp(bool $pluginEnabled, string $spool, ?string $navigationLabel = null, bool $navigationHasContact = false): string
{
    $root = sys_get_temp_dir() . '/pk-contact-test-' . getmypid() . '-' . uniqid();
    pk_test_register_cleanup($root);
    mkdir($root . '/config', 0777, true);
    mkdir($root . '/content/pages', 0777, true);
    mkdir($root . '/app/Views/layouts', 0777, true);
    mkdir($root . '/app/Views/pages', 0777, true);
    mkdir($root . '/app/Views/errors', 0777, true);
    mkdir($root . '/plugins', 0777, true);
    symlink(dirname(__DIR__) . '/plugins/contact', $root . '/plugins/contact');

    $enabled = $pluginEnabled ? "['contact']" : '[]';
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
    'contact' => [
        'recipient' => 'contact@example.test',
        'transport' => 'file',
        'from' => 'no-reply@example.test',
        'spool' => '{$spool}',{$labelLine}
    ],
    'database' => ['enabled' => false],
    'auth' => ['enabled' => false],
    'plugins' => ['enabled' => {$enabled}],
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

$_SERVER['SCRIPT_NAME'] = '/index.php';
$spool = sys_get_temp_dir() . '/pk-contact-spool-' . getmypid() . '-' . uniqid();
pk_test_register_cleanup($spool);
$root = makeContactApp(true, $spool);
$kernel = Kernel::boot($root);

$response = $kernel->handle(new Request('GET', '/contact', [], [], []));
ok($response->status() === 200, 'contact plugin serves the form');
ok(str_contains($response->body(), 'class="stacked-form"'), 'contact form renders');
ok(str_contains($response->body(), 'name="csrf_token"'), 'form includes a CSRF token');
preg_match('/name="csrf_token" value="([^"]+)"/', $response->body(), $tokenMatch);
$token = $tokenMatch[1] ?? '';
ok($token !== '', 'CSRF token can be read from the rendered form');

$validPost = [
    'csrf_token' => $token,
    'name' => 'Example Person',
    'email' => 'person@example.test',
    'subject' => 'Hello there',
    'message' => "This is a test message.\nIt has two lines.",
];
$response = $kernel->handle(new Request('POST', '/contact', [], $validPost, []));
ok($response->status() === 303, 'valid submission redirects after delivery');
ok(($response->headers()['Location'] ?? '') === '/?page=contact', 'valid submission redirects back to contact');
$files = glob($spool . '/*.txt') ?: [];
ok(count($files) === 1, 'file transport writes one spooled message');
$spooled = $files === [] ? '' : (string)file_get_contents($files[0]);
ok(str_contains($spooled, 'To: contact@example.test'), 'spooled message uses configured recipient');
ok(str_contains($spooled, 'Reply-To: person@example.test'), 'spooled message uses submitter as Reply-To');
ok(str_contains($spooled, 'Subject: Contact form: Hello there'), 'spooled message includes safe subject');
ok(str_contains($spooled, 'This is a test message.'), 'spooled message includes submitted body');

$response = $kernel->handle(new Request('GET', '/contact', [], [], []));
ok(str_contains($response->body(), 'Your message has been sent.'), 'success flash renders after redirect');

$invalidPost = $validPost;
$invalidPost['email'] = 'not-an-email';
$response = $kernel->handle(new Request('POST', '/contact', [], $invalidPost, []));
ok($response->status() === 422, 'invalid email is rejected');
ok(str_contains($response->body(), 'Please enter a valid email address.'), 'validation error renders');
ok(str_contains($response->body(), 'value="Example Person"'), 'valid entered fields are preserved');

$missingTokenPost = $validPost;
unset($missingTokenPost['csrf_token']);
$response = $kernel->handle(new Request('POST', '/contact', [], $missingTokenPost, []));
ok($response->status() === 403, 'missing CSRF token is rejected');

$honeypotPost = $validPost;
$honeypotPost['website'] = 'spam.example';
$response = $kernel->handle(new Request('POST', '/contact', [], $honeypotPost, []));
ok($response->status() === 303, 'honeypot submission receives a normal redirect');
$files = glob($spool . '/*.txt') ?: [];
ok(count($files) === 1, 'honeypot submission is not delivered');

$injectionPost = $validPost;
$injectionPost['subject'] = "Hello\r\nX-Injected: yes";
$response = $kernel->handle(new Request('POST', '/contact', [], $injectionPost, []));
ok($response->status() === 303, 'multiline subject input is accepted only after normalization');
$files = glob($spool . '/*.txt') ?: [];
sort($files);
ok(count($files) === 2, 'normalized submission is delivered');
$injectedSpool = (string)file_get_contents(end($files));
ok(!str_contains($injectedSpool, "\nX-Injected:"), 'subject cannot inject a new email header');

$publicSpoolMailer = new ContactMailer($root, [
    'recipient' => 'contact@example.test',
    'transport' => 'file',
    'spool' => 'data/../public_html/contact-mail',
], ['name' => 'Fixture', 'base_url' => 'http://localhost']);
ok(!$publicSpoolMailer->send($validPost), 'file transport refuses a public spool path');

$response = $kernel->handle(new Request('GET', '/contact/extra', [], [], []));
ok($response->status() === 404, 'unknown contact action is not found');

// Navigation integration: an enabled plugin advertises its reachable form.
$response = $kernel->handle(new Request('GET', '/', [], [], []));
ok(substr_count($response->body(), '|Contact') === 1, 'contact plugin appends its navigation entry by default');

$customKernel = Kernel::boot(makeContactApp(true, $spool, 'Write to us'));
$response = $customKernel->handle(new Request('GET', '/', [], [], []));
ok(str_contains($response->body(), '|Write to us'), 'custom navigation label renders');
ok(!str_contains($response->body(), '|Contact'), 'custom label replaces the default');

$hiddenKernel = Kernel::boot(makeContactApp(true, $spool, ''));
$response = $hiddenKernel->handle(new Request('GET', '/', [], [], []));
ok(!str_contains($response->body(), '|Contact'), 'empty navigation label disables the automatic entry');

$dedupKernel = Kernel::boot(makeContactApp(true, $spool, null, true));
$response = $dedupKernel->handle(new Request('GET', '/', [], [], []));
ok(!str_contains($response->body(), '|Contact'), 'configured contact entry is never duplicated');
ok(substr_count($response->body(), '|Reach us') === 1, 'configured contact entry survives untouched');

PluginRouteRegistry::reset();
$disabledRoot = makeContactApp(false, $spool);
$disabledKernel = Kernel::boot($disabledRoot);
$response = $disabledKernel->handle(new Request('GET', '/contact', [], [], []));
ok($response->status() === 404, 'disabled contact plugin does not serve the route');

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
