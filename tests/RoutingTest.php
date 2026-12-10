<?php
declare(strict_types=1);

/**
 * Kernel and router tests.
 *
 * Uses a temporary miniature application root. Covers query-mode routing,
 * subdirectory base paths, nested content slugs, method handling, redirects,
 * and the rule that plugin prefixes beat the broad content catch-all.
 *
 * Run: php tests/RoutingTest.php
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

use PageKitchen\Core\Kernel;
use PageKitchen\Core\PluginRouteRegistry;
use PageKitchen\Core\Request;
use PageKitchen\Core\Response;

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

function makeAppRoot(string $baseUrl): string
{
    $root = sys_get_temp_dir() . '/pk-routing-test-' . getmypid() . '-' . uniqid();
    mkdir($root . '/config', 0777, true);
    mkdir($root . '/content/pages/services', 0777, true);
    mkdir($root . '/content/resources', 0777, true);
    mkdir($root . '/app/Views/layouts', 0777, true);
    mkdir($root . '/app/Views/pages', 0777, true);
    mkdir($root . '/app/Views/errors', 0777, true);

    file_put_contents($root . '/config/pagekitchen.defaults.php', <<<PHP
<?php
return [
    'site' => ['name' => 'Fixture', 'slogan' => '', 'base_url' => '{$baseUrl}', 'language' => 'en'],
    'theme' => 'base',
    'routing' => ['mode' => 'query'],
    'database' => ['enabled' => false],
    'auth' => ['enabled' => false],
    'plugins' => ['enabled' => []],
];
PHP);
    file_put_contents($root . '/config/routes.php', <<<'PHP'
<?php
use PageKitchen\Controllers\ContactController;
use PageKitchen\Controllers\PageController;
use PageKitchen\Controllers\ResourceController;
return [
    '/' => [PageController::class, 'home'],
    '/contact-submit' => ['handler' => [ContactController::class, 'submit'], 'methods' => ['POST']],
    '/resources' => [ResourceController::class, 'index'],
    '/resources/{slug}' => [ResourceController::class, 'show'],
    '/{slug}' => [PageController::class, 'show'],
];
PHP);
    file_put_contents($root . '/config/redirects.php', "<?php\nreturn ['/old' => '/about'];\n");
    file_put_contents($root . '/app/Views/layouts/base.php', 'layout[<?= $url_for(\'about\') ?>]<?= $content ?>');
    file_put_contents($root . '/app/Views/pages/page.php', 'page:<?= htmlspecialchars($page[\'meta\'][\'title\'], ENT_QUOTES, \'UTF-8\') ?>');
    file_put_contents($root . '/app/Views/pages/resources.php', 'resources-index');
    file_put_contents($root . '/app/Views/pages/contact.php', 'contact:<?= $submitted ? \'valid\' : \'invalid\' ?>');
    file_put_contents($root . '/app/Views/errors/404.php', 'missing');
    file_put_contents($root . '/content/pages/home.md', "---\ntitle: Home\n---\n\nHome body.\n");
    file_put_contents($root . '/content/pages/about.md', "---\ntitle: About us\n---\n\nAbout body.\n");
    file_put_contents($root . '/content/pages/services/example-service.md', "---\ntitle: Example service\n---\n\nService body.\n");
    file_put_contents($root . '/content/resources/welcome.md', "---\ntitle: Welcome\n---\n\nResource body.\n");

    return $root;
}

// In web deployment SCRIPT_NAME carries the mount point. The fixture sets it
// explicitly because CLI test scripts otherwise look like a mounted path.
$_SERVER['SCRIPT_NAME'] = '/index.php';
$root = makeAppRoot('http://localhost');
$kernel = Kernel::boot($root);

$response = $kernel->handle(new Request('GET', '/', ['page' => 'about'], [], []));
ok($response->status() === 200, 'query page parameter routes to content page');
ok(str_contains($response->body(), 'page:About us'), 'query-routed page renders expected content');
ok(str_contains($response->body(), 'layout[/?page=about]'), 'generated links stay in query mode');

$response = $kernel->handle(new Request('GET', '/', ['page' => '<script>'], [], []));
ok($response->status() === 404, 'invalid query route value cannot become a path');

$response = $kernel->handle(new Request('GET', '/services/example-service', [], [], []));
ok($response->status() === 200 && str_contains($response->body(), 'page:Example service'), 'nested content slug resolves');

$response = $kernel->handle(new Request('POST', '/about', [], [], []));
ok($response->status() === 405, 'POST to a GET-only page is rejected');

$response = $kernel->handle(new Request('HEAD', '/', [], [], []));
ok($response->status() === 200, 'HEAD is accepted for a GET route');
ok(isset($response->headers()['Content-Security-Policy']), 'successful responses carry security headers');

$response = $kernel->handle(new Request('POST', '/contact-submit', [], ['email' => 'person@example.test', 'message' => 'Hello'], []));
ok($response->status() === 200 && str_contains($response->body(), 'contact:valid'), 'valid contact POST passes validation');

$response = $kernel->handle(new Request('POST', '/contact-submit', [], ['email' => 'not-an-email', 'message' => 'Hello'], []));
ok($response->status() === 200 && str_contains($response->body(), 'contact:invalid'), 'invalid contact POST fails validation without transport');

$response = $kernel->handle(new Request('GET', '/old', [], [], []));
ok($response->status() === 301 && ($response->headers()['Location'] ?? '') === '/?page=about', 'internal redirect stays in query mode');

PluginRouteRegistry::register('fixture', 'services', [
    'methods' => ['GET'],
    'dispatcher' => fn(string $action, array $context): Response => new Response('plugin:' . $action, 200),
]);
$response = $kernel->handle(new Request('GET', '/services/example-service', [], [], []));
ok($response->status() === 200 && $response->body() === 'plugin:example-service', 'plugin prefix beats broad content catch-all');

// Simulate Apache serving the app below /pagekitchen without rewrite rules.
$_SERVER['SCRIPT_NAME'] = '/pagekitchen/index.php';
$subdirRoot = makeAppRoot('http://localhost/pagekitchen');
$subdirKernel = Kernel::boot($subdirRoot);
$response = $subdirKernel->handle(new Request('GET', '/pagekitchen', ['page' => 'about'], [], []));
ok($response->status() === 200, 'subdirectory query URL routes');
ok(str_contains($response->body(), 'layout[/pagekitchen/?page=about]'), 'subdirectory generated links keep base path');

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
