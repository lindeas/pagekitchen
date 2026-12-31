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

function makeAppRoot(string $baseUrl): string
{
    $root = sys_get_temp_dir() . '/pk-routing-test-' . getmypid() . '-' . uniqid();
    pk_test_register_cleanup($root);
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
use PageKitchen\Controllers\PageController;
use PageKitchen\Controllers\ResourceController;
return [
    '/' => [PageController::class, 'home'],
    '/resources' => [ResourceController::class, 'index'],
    '/resources/{slug}' => [ResourceController::class, 'show'],
    '/{slug}' => [PageController::class, 'show'],
];
PHP);
    file_put_contents($root . '/config/redirects.php', "<?php\nreturn ['/old' => '/about'];\n");
    file_put_contents($root . '/app/Views/layouts/base.php', 'layout[<?= $url_for(\'about\') ?>]<?= $content ?>');
    file_put_contents($root . '/app/Views/pages/page.php', 'page:<?= htmlspecialchars($page[\'meta\'][\'title\'], ENT_QUOTES, \'UTF-8\') ?>::<?= $page[\'html\'] ?>');
    file_put_contents($root . '/app/Views/pages/resources.php', 'resources-index');
    file_put_contents($root . '/app/Views/errors/404.php', 'missing');
    file_put_contents($root . '/content/pages/home.md', "---\ntitle: Home\n---\n\nHome body. [svc](/services/example-service) [res](/resources) [miss](/missing-page) [root](/) ![img](/assets/test.css) [bare](resources/welcome) [dot](./about) [up](../services/example-service)\n");
    file_put_contents($root . '/content/pages/about.md', "---\ntitle: About us\n---\n\nAbout body.\n");
    file_put_contents($root . '/content/pages/services/example-service.md', "---\ntitle: Example service\n---\n\nService body.\n");
    file_put_contents($root . '/content/resources/welcome.md', "---\ntitle: Welcome\n---\n\nResource body.\n");
    mkdir($root . '/public_html/assets', 0777, true);
    file_put_contents($root . '/public_html/assets/test.css', 'fixture');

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

$response = $kernel->handle(new Request('GET', '/old', [], [], []));
ok($response->status() === 301 && ($response->headers()['Location'] ?? '') === '/?page=about', 'internal redirect stays in query mode');

mkdir($root . '/plugins/fixture', 0777, true);
file_put_contents($root . '/plugins/fixture/plugin.json', json_encode(['name' => 'fixture', 'requires' => []]));
file_put_contents($root . '/plugins/fixture/bootstrap.php', <<<'PHP'
<?php
use PageKitchen\Core\Response;
pk_register_plugin_route('fixture', 'services', [
    'methods' => ['GET'],
    'dispatcher' => fn(string $action, array $context): Response => new Response('plugin:' . $action, 200),
]);
PHP);
$kernel->plugins()->load('fixture');
$response = $kernel->handle(new Request('GET', '/services/example-service', [], [], []));
ok($response->status() === 200 && $response->body() === 'plugin:example-service', 'plugin prefix beats broad content catch-all');

$response = $kernel->handle(new Request('GET', '/', [], [], []));
ok(str_contains($response->body(), 'href="/?page=services/example-service"'), 'site-relative page link resolves through router');
ok(str_contains($response->body(), 'href="/?page=resources"'), 'site-relative controller route resolves through router');
ok(str_contains($response->body(), 'src="/assets/test.css"'), 'site-relative link to a real file keeps file URL');
ok(str_contains($response->body(), 'href="/?page=missing-page"'), 'unknown site-relative link still routes through the app');
ok(str_contains($response->body(), 'href="/"'), 'root link resolves to the deployment base');
ok(str_contains($response->body(), 'href="/?page=resources/welcome"'), 'bare relative link resolves site-relative');
ok(str_contains($response->body(), 'href="/?page=about"'), 'dot-relative link normalizes site-relative');
ok(substr_count($response->body(), 'href="/?page=services/example-service"') === 2, 'parent-relative link normalizes site-relative');

// Simulate Apache serving the app below /pagekitchen without rewrite rules.
$_SERVER['SCRIPT_NAME'] = '/pagekitchen/index.php';
$subdirRoot = makeAppRoot('http://localhost/pagekitchen');
$subdirKernel = Kernel::boot($subdirRoot);
$response = $subdirKernel->handle(new Request('GET', '/pagekitchen', ['page' => 'about'], [], []));
ok($response->status() === 200, 'subdirectory query URL routes');
ok(str_contains($response->body(), 'layout[/pagekitchen/?page=about]'), 'subdirectory generated links keep base path');

$response = $subdirKernel->handle(new Request('GET', '/pagekitchen', [], [], []));
ok(str_contains($response->body(), 'href="/pagekitchen/?page=services/example-service"'), 'subdirectory site-relative page link keeps base path');
ok(str_contains($response->body(), 'src="/pagekitchen/assets/test.css"'), 'subdirectory site-relative file link keeps base path');


// A placeholder route in the rich target form keeps its declared methods:
// the slug-matching wrapper must not double-wrap the definition, drop the
// methods, and corrupt the callable.
final class RichPlaceholderFixtureController
{
    public function __construct(private \PageKitchen\Core\Kernel $kernel) {}
    public function handle(string $slug): \PageKitchen\Core\Response
    {
        return new \PageKitchen\Core\Response('slug:' . $slug, 200, $this->kernel->securityHeaders());
    }
}
$richRouter = new \PageKitchen\Core\Router([
    '/submit/{slug}' => ['handler' => [RichPlaceholderFixtureController::class, 'handle'], 'methods' => ['POST']],
]);
$response = $richRouter->dispatch(new Request('POST', '/submit/hello', [], [], []), $kernel);
ok($response->status() === 200 && $response->body() === 'slug:hello', 'rich placeholder route dispatches with slug params');
$response = $richRouter->dispatch(new Request('GET', '/submit/hello', [], [], []), $kernel);
ok($response->status() === 405, 'rich placeholder route rejects undeclared methods');

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
