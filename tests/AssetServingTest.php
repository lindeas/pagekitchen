<?php
declare(strict_types=1);

/**
 * Routed theme/plugin asset serving tests.
 *
 * Covers the routed extension-asset model: assets stay in source
 * folders, enabled plugins expose their files through a validated route, and
 * code or traversal paths cannot be downloaded through that route.
 *
 * Run: php tests/AssetServingTest.php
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

function write_fixture(string $path, string $content): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $content);
}

$root = sys_get_temp_dir() . '/pk-asset-serving-' . getmypid();
pk_test_register_cleanup($root);
write_fixture($root . '/config/pagekitchen.defaults.php', <<<'PHP'
<?php
return [
    'theme' => 'custom',
    'routing' => ['mode' => 'query'],
    'plugins' => ['enabled' => ['example']],
];
PHP);
write_fixture($root . '/config/routes.php', <<<'PHP'
<?php
use PageKitchen\Controllers\AssetController;
return [
    '/assets/plugins/{slug}' => [AssetController::class, 'plugin'],
    '/assets/themes/{slug}' => [AssetController::class, 'theme'],
];
PHP);
write_fixture($root . '/plugins/example/plugin.json', '{"name":"example"}');
write_fixture($root . '/plugins/example/assets/example.css', '.example{display:block}');
write_fixture($root . '/plugins/example/bootstrap.php', '<?php // Source must not be downloadable.');
write_fixture($root . '/plugins/disabled/assets/disabled.css', '.disabled{}');
write_fixture($root . '/themes/custom/assets/theme.css', 'body{margin:0}');
write_fixture($root . '/themes/custom/theme.php', '<?php // Source must not be downloadable.');

ok(pk_plugin_asset_path('example', 'assets/example.css') === 'assets/plugins/example/assets/example.css', 'plugin asset path helper namespaces route');
ok(pk_theme_asset_path('custom', 'assets/theme.css') === 'assets/themes/custom/assets/theme.css', 'theme asset path helper namespaces route');

$invalidHelper = false;
try {
    pk_plugin_asset_path('example', '../secret.css');
} catch (InvalidArgumentException) {
    $invalidHelper = true;
}
ok($invalidHelper, 'asset path helper rejects traversal');
$invalidHelper = false;
try {
    pk_theme_asset_path('custom', 'assets/.hidden.css');
} catch (InvalidArgumentException) {
    $invalidHelper = true;
}
ok($invalidHelper, 'asset path helper rejects hidden path segments');

$_SERVER['SCRIPT_NAME'] = '/index.php';
$kernel = Kernel::boot($root);

$response = $kernel->handle(new Request('GET', '/', ['page' => 'assets/plugins/example/assets/example.css'], [], []));
ok($response->status() === 200, 'query-routed plugin asset serves');
ok($response->body() === '.example{display:block}', 'plugin asset body comes from source folder');
ok(($response->headers()['Content-Type'] ?? '') === 'text/css', 'plugin stylesheet gets CSS content type');
ok(($response->headers()['X-Content-Type-Options'] ?? '') === 'nosniff', 'asset response sets nosniff');

$response = $kernel->handle(new Request('GET', '/assets/themes/custom/assets/theme.css', [], [], []));
ok($response->status() === 200 && $response->body() === 'body{margin:0}', 'theme asset serves from source folder');

$_SERVER['SCRIPT_NAME'] = '/pagekitchen/index.php';
$subdirKernel = Kernel::boot($root);
$response = $subdirKernel->handle(new Request('GET', '/pagekitchen', ['page' => 'assets/plugins/example/assets/example.css'], [], []));
ok($response->status() === 200, 'subdirectory query URL serves plugin asset');
$_SERVER['SCRIPT_NAME'] = '/index.php';

$response = $kernel->handle(new Request('GET', '/assets/plugins/disabled/assets/disabled.css', [], [], []));
ok($response->status() === 404, 'disabled plugin assets are not exposed');

$response = $kernel->handle(new Request('GET', '/assets/plugins/example/../secret.css', [], [], []));
ok($response->status() === 400, 'plugin asset traversal is rejected');

$response = $kernel->handle(new Request('GET', '/assets/themes/custom/assets/.hidden.css', [], [], []));
ok($response->status() === 400, 'hidden asset path segments are rejected');

$response = $kernel->handle(new Request('GET', '/assets/plugins/example/bootstrap.php', [], [], []));
ok($response->status() === 404, 'plugin PHP source cannot be downloaded through asset route');

$response = $kernel->handle(new Request('GET', '/assets/plugins/example/plugin.json', [], [], []));
ok($response->status() === 404, 'plugin manifest cannot be downloaded through asset route');

$response = $kernel->handle(new Request('GET', '/assets/themes/custom/theme.php', [], [], []));
ok($response->status() === 404, 'theme PHP source cannot be downloaded through asset route');

// Relative url() references inside served stylesheets must be rewritten into
// routed URLs, because the browser otherwise resolves them against the route
// path and they never load. Data URIs, absolute URLs, and root-absolute paths
// are already usable and must pass through untouched.
write_fixture(
    $root . '/themes/custom/assets/css/site.css',
    '.a{background:url("../img/bg.svg")}'
    . '.b{background:url( "img/near.png" )}'
    . '.c{background:url(data:image/svg+xml;base64,AAAA)}'
    . '.d{background:url(https://cdn.example.com/x.png)}'
    . '.e{background:url(/already-absolute.png)}'
);
$response = $kernel->handle(new Request('GET', '/', ['page' => 'assets/themes/custom/assets/css/site.css'], [], []));
$css = $response->body();
ok(str_contains($css, 'url("/?page=assets/themes/custom/assets/img/bg.svg")'), 'css parent-relative url rewrites to routed asset');
ok(str_contains($css, 'url("/?page=assets/themes/custom/assets/css/img/near.png")'), 'css sibling-relative url rewrites to routed asset');
ok(str_contains($css, 'url(data:image/svg+xml;base64,AAAA)'), 'css data uri passes through untouched');
ok(str_contains($css, 'url(https://cdn.example.com/x.png)'), 'css absolute url passes through untouched');
ok(str_contains($css, 'url(/already-absolute.png)'), 'css root-absolute url passes through untouched');

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
