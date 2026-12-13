<?php
declare(strict_types=1);

/**
 * Breadcrumbs plugin tests.
 *
 * Covers the trail building rules end to end through a real kernel: nested
 * pages produce linked crumbs with content titles, the current page is text
 * with aria-current, slug fallback applies when no content item exists, and
 * the homepage plus top-level pages render no trail at all.
 *
 * Run: php tests/BreadcrumbsTest.php
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once __DIR__ . '/test-support.php';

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
    symlink(dirname(__DIR__) . '/plugins/breadcrumbs', $root . '/plugins/breadcrumbs');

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
    file_put_contents($root . '/content/pages/services.md', "---\ntitle: Our services\n---\nIndex.\n");
    file_put_contents($root . '/content/pages/services/installation.md', "---\ntitle: Installation & setup\n---\nBody.\n");
    // No legal.md on purpose: the intermediate segment must fall back to a
    // humanized slug when no content item carries a title for it.
    mkdir($root . '/content/pages/legal', 0777, true);
    file_put_contents($root . '/content/pages/legal/privacy.md', "---\ntitle: Privacy policy\n---\nBody.\n");
    return $root;
}

function requestPath(string $root, string $path): string
{
    $kernel = new Kernel($root);
    $request = new Request('GET', $path, [], [], []);
    $response = $kernel->handle($request);
    return $response->body();
}

// The disabled scenario must run first: plugins bootstrap through
// `require_once`, so once an enabled kernel has booted in this process the
// filter stays registered for every later kernel regardless of configuration.
// The runner isolates each test file in its own process, which is what makes
// this ordering a valid substitute for real per-request isolation.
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

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
