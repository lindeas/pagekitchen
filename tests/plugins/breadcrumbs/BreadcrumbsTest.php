<?php
declare(strict_types=1);

/**
 * Breadcrumbs plugin tests.
 *
 * Covers the trail building rules end to end through a real kernel: nested
 * pages produce linked crumbs with content titles, the current page is text
 * with aria-current, slug fallback applies when no content item exists, the
 * homepage plus top-level pages render no trail at all, and a plugin-owned
 * route never borrows the title of a content page it shadows.
 *
 * Run: php tests/plugins/breadcrumbs/BreadcrumbsTest.php
 */

require_once dirname(__DIR__, 3) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/test-support.php';

// Buffer all output so the contact plugin's session setup never runs into
// "headers already sent": assertions echo long before the first contact
// kernel boots, and PHP treats any output as sent headers even in CLI.
ob_start();

use PageKitchen\Core\Kernel;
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

// Build a minimal application root with a nested content tree. The plugin is
// symlinked in like the contact tests do, so the real bootstrap is exercised.
function makeBreadcrumbsApp(bool $pluginEnabled): string
{
    $root = sys_get_temp_dir() . '/pk-breadcrumbs-test-' . getmypid() . '-' . uniqid();
    pk_test_register_cleanup($root);
    mkdir($root . '/config', 0777, true);
    mkdir($root . '/content/pages/services', 0777, true);
    mkdir($root . '/app/Views/layouts', 0777, true);
    mkdir($root . '/app/Views/pages', 0777, true);
    mkdir($root . '/app/Views/errors', 0777, true);
    mkdir($root . '/plugins', 0777, true);
    symlink(dirname(__DIR__, 3) . '/plugins/breadcrumbs', $root . '/plugins/breadcrumbs');

    $enabled = $pluginEnabled ? "['breadcrumbs']" : '[]';
    file_put_contents($root . '/config/pagekitchen.defaults.php', <<<PHP
<?php
return [
    'site' => ['name' => 'Fixture', 'slogan' => '', 'base_url' => 'http://localhost', 'language' => 'en'],
    'theme' => 'base',
    'routing' => ['mode' => 'query'],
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
    '/services/{slug}' => [PageController::class, 'show'],
];
PHP);
    // Templates own the breadcrumb placement, mirroring the real contract:
    // the layout never emits them, page templates echo the shared variable.
    // The fixture layout also lists the extension styles so the test can
    // verify the plugin ships and registers its default stylesheet.
    file_put_contents($root . '/app/Views/layouts/base.php', 'layout[<?php foreach (($extension_styles ?? []) as $style): ?>|<?= $style ?><?php endforeach; ?><?= $content ?>]');
    file_put_contents($root . '/app/Views/pages/page.php', '<?= $breadcrumbs ?? "" ?>page');
    file_put_contents($root . '/app/Views/errors/404.php', 'missing');

    file_put_contents($root . '/content/pages/home.md', "---\ntitle: Home\n---\nWelcome.\n");
    file_put_contents($root . '/content/pages/contact.md', "---\ntitle: Shadowed content title\n---\nReachable while no plugin owns the address.\n");
    file_put_contents($root . '/content/pages/services.md', "---\ntitle: Our services\n---\nIndex.\n");
    file_put_contents($root . '/content/pages/services/installation.md', "---\ntitle: Installation & setup\n---\nBody.\n");
    // No legal.md on purpose: the intermediate segment must fall back to a
    // humanized slug when no content item carries a title for it.
    mkdir($root . '/content/pages/legal', 0777, true);
    file_put_contents($root . '/content/pages/legal/privacy.md', "---\ntitle: Privacy policy\n---\nBody.\n");
    return $root;
}

// Build the shadowing fixture: the contact plugin owns /contact while a
// content page sits at the same address with a deliberately different title.
// The trail must label the plugin page from the slug, never from the
// unreachable content item. Contact needs its plugin configuration to boot.
function makeShadowedContactApp(): string
{
    $root = sys_get_temp_dir() . '/pk-breadcrumbs-shadow-' . getmypid() . '-' . uniqid();
    pk_test_register_cleanup($root);
    mkdir($root . '/config/plugins', 0777, true);
    mkdir($root . '/content/pages', 0777, true);
    mkdir($root . '/app/Views/layouts', 0777, true);
    mkdir($root . '/app/Views/pages', 0777, true);
    mkdir($root . '/app/Views/errors', 0777, true);
    mkdir($root . '/plugins', 0777, true);
    symlink(dirname(__DIR__, 3) . '/plugins/breadcrumbs', $root . '/plugins/breadcrumbs');
    symlink(dirname(__DIR__, 3) . '/plugins/contact', $root . '/plugins/contact');

    file_put_contents($root . '/config/pagekitchen.defaults.php', <<<'PHP'
<?php
return [
    'site' => ['name' => 'Fixture', 'slogan' => '', 'base_url' => 'http://localhost', 'language' => 'en'],
    'theme' => 'base',
    'routing' => ['mode' => 'query'],
    'database' => ['enabled' => false],
    'auth' => ['enabled' => false],
    'plugins' => ['enabled' => ['breadcrumbs', 'contact']],
];
PHP);
    file_put_contents($root . '/config/plugins/contact.conf.php', <<<'PHP'
<?php
return [
    'recipient' => 'contact@example.test',
    'transport' => 'file',
    'from' => 'no-reply@example.test',
    'spool' => sys_get_temp_dir() . '/pk-breadcrumbs-shadow-spool',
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
    file_put_contents($root . '/app/Views/layouts/base.php', '<?= $content ?>');
    file_put_contents($root . '/app/Views/pages/page.php', '<?= $breadcrumbs ?? "" ?>page');
    file_put_contents($root . '/app/Views/errors/404.php', 'missing');
    file_put_contents($root . '/content/pages/home.md', "---\ntitle: Home\n---\nWelcome.\n");
    file_put_contents($root . '/content/pages/contact.md', "---\ntitle: Shadowed content title\n---\nUnreachable body.\n");
    return $root;
}

function requestPath(string $root, string $path): string
{
    $kernel = new Kernel($root);
    $request = new Request('GET', $path, [], [], []);
    $response = $kernel->handle($request);
    return $response->body();
}

// The disabled scenario also runs first as a control. Hook registration is
// process-global after the enabled kernel boots, so the final cross-kernel
// assertions below prove that per-kernel ownership guards do the isolation.
$rootOff = makeBreadcrumbsApp(false);
$html = requestPath($rootOff, '/services/installation');
ok(!str_contains($html, 'class="breadcrumbs"'), 'disabled plugin renders nothing');
ok(!str_contains($html, 'breadcrumbs.css'), 'disabled plugin registers no stylesheet');

$root = makeBreadcrumbsApp(true);

$html = requestPath($root, '/services/installation');
ok(str_contains($html, 'class="breadcrumbs"'), 'nested page renders the breadcrumb nav');
ok(str_contains($html, 'breadcrumbs.css'), 'plugin registers its default stylesheet');
ok(substr_count($html, 'class="breadcrumbs"') === 1, 'the trail renders exactly once per request');
ok(str_contains($html, '>Home</a>'), 'trail starts with a Home link');
ok(str_contains($html, '?page=services') && str_contains($html, '>Our services</a>'), 'intermediate crumb links with the content title');
ok(str_contains($html, '<li aria-current="page">Installation &amp; setup</li>'), 'current page is unlinked text with aria-current');
ok(!str_contains($html, '<a href="?page=services/installation"'), 'current page is never a link');

$html = requestPath($root, '/services');
ok(str_contains($html, '>Home</a>') && str_contains($html, '<li aria-current="page">Our services</li>'), 'top-level page renders Home › page');

$html = requestPath($root, '/legal/privacy');
ok(str_contains($html, '>Legal</a>'), 'content-less intermediate segment falls back to a humanized slug');

$html = requestPath($root, '/');
ok(!str_contains($html, 'class="breadcrumbs"'), 'homepage renders no trail');

// Run the control before any contact-enabled kernel boots as well. After the
// shadowing scenario, the same assertion is repeated to prove process-global
// registration no longer changes ownership in a contact-disabled kernel.
$html = requestPath($root, '/contact');
ok(str_contains($html, '<li aria-current="page">Shadowed content title</li>'), 'content-owned page keeps its content title in the trail');

$rootShadow = makeShadowedContactApp();
$html = requestPath($rootShadow, '/contact');
ok(str_contains($html, 'class="breadcrumbs"'), 'plugin-owned page still renders a trail');
ok(str_contains($html, '<li aria-current="page">Contact</li>'), 'plugin-owned trail label comes from the humanized slug');
ok(!str_contains($html, 'Shadowed content title'), 'shadowed content title never leaks into the plugin page');

// Once contact has booted anywhere in this process its hook and route
// registration remain process-global. Kernels where the plugins are not
// loaded must still behave as if those registrations do not exist.
$html = requestPath($rootOff, '/services/installation');
ok(!str_contains($html, 'class="breadcrumbs"'), 'breadcrumbs output does not leak into a later disabled kernel');
ok(!str_contains($html, 'breadcrumbs.css'), 'breadcrumbs assets do not leak into a later disabled kernel');

$html = requestPath($root, '/contact');
ok(str_contains($html, '<li aria-current="page">Shadowed content title</li>'), 'contact route registration does not relabel content in a contact-disabled kernel');

echo "Results: {$passed} passed, {$failed} failed\n";
ob_end_flush();
exit($failed > 0 ? 1 : 0);
