<?php
declare(strict_types=1);

/**
 * End-to-end extension hook tests.
 *
 * A fixture plugin boots through the normal plugin manager and verifies that
 * filters can adjust site metadata, navigation, and extension assets before
 * the response view is rendered.
 *
 * Run: php tests/ExtensionHooksTest.php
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

$root = sys_get_temp_dir() . '/pk-extension-hooks-' . getmypid();
pk_test_register_cleanup($root);
write_fixture($root . '/config/pagekitchen.defaults.php', <<<'PHP'
<?php
return [
    'site' => ['name' => 'Fixture', 'slogan' => '', 'base_url' => 'http://localhost', 'language' => 'en'],
    'theme' => 'custom',
    'routing' => ['mode' => 'query'],
    'database' => ['enabled' => false],
    'auth' => ['enabled' => false],
    'plugins' => ['enabled' => ['example']],
    'navigation' => [['label' => 'Home', 'path' => '']],
    'footer' => [
        'navigation' => [['label' => 'Docs', 'path' => 'docs']],
        'license' => ['label' => 'Config license', 'path' => 'license'],
        'copyright' => ['owner' => 'Config Owner', 'from' => 2020],
    ],
    'social_links' => [['label' => 'Config social', 'url' => 'https://config.example.test']],
];
PHP);
write_fixture($root . '/config/routes.php', <<<'PHP'
<?php
use PageKitchen\Controllers\PageController;
return ['/' => [PageController::class, 'home']];
PHP);
write_fixture($root . '/app/Views/layouts/base.php', <<<'PHP'
SITE:<?= htmlspecialchars($site['name'], ENT_QUOTES, 'UTF-8') ?>
NAV:<?php foreach ($navigation as $item): ?>[<?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?>]<?php endforeach; ?>
FOOTER:<?php foreach ($footer_navigation as $item): ?>[<?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?>]<?php endforeach; ?>
LICENSE:<?= htmlspecialchars($footer_license['label'] ?? '', ENT_QUOTES, 'UTF-8') ?>
COPYRIGHT:<?= htmlspecialchars($footer_copyright['owner'] ?? '', ENT_QUOTES, 'UTF-8') ?>
SOCIAL:<?php foreach ($social_links as $item): ?>[<?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?>]<?php endforeach; ?>
STYLES:<?php foreach ($extension_styles as $style): ?>[<?= htmlspecialchars($style, ENT_QUOTES, 'UTF-8') ?>]<?php endforeach; ?>
SCRIPTS:<?php foreach ($extension_scripts as $script): ?>[<?= htmlspecialchars($script, ENT_QUOTES, 'UTF-8') ?>]<?php endforeach; ?>
PHP);
write_fixture($root . '/app/Views/pages/page.php', 'PAGE');
write_fixture($root . '/app/Views/errors/404.php', 'MISSING');
write_fixture($root . '/content/pages/home.md', "---\ntitle: Home\n---\n\nHome.\n");
// The active theme carries a conventional stylesheet so the test can assert
// the cascade contract: plugin assets load before theme assets.
write_fixture($root . '/themes/custom/assets/css/theme.css', '/* theme */');
write_fixture($root . '/plugins/example/plugin.json', json_encode(['name' => 'example']));
write_fixture($root . '/plugins/example/bootstrap.php', <<<'PHP'
<?php
pk_register_filter('site.metadata', static function (array $site): array {
    $site['name'] = 'Filtered Fixture';
    return $site;
});
pk_register_filter('navigation.items', static function (array $items): array {
    $items[] = ['label' => 'Plugin item', 'path' => 'example'];
    return $items;
});
pk_register_filter('footer.navigation', static function (array $items): array {
    $items[] = ['label' => 'Plugin footer', 'path' => 'example-docs'];
    return $items;
});
pk_register_filter('footer.license', static function (array $item): array {
    $item['label'] = 'Filtered license';
    return $item;
});
pk_register_filter('footer.copyright', static function (array $item): array {
    $item['owner'] = 'Filtered Owner';
    return $item;
});
pk_register_filter('social.links', static function (array $items): array {
    $items[] = ['label' => 'Plugin social', 'url' => 'https://plugin.example.test'];
    return $items;
});
pk_register_filter('assets.styles', static function (array $styles): array {
    $styles[] = pk_plugin_asset_path('example', 'assets/example.css');
    return $styles;
});
pk_register_filter('assets.scripts', static function (array $scripts): array {
    $scripts[] = pk_plugin_asset_path('example', 'assets/example.js');
    return $scripts;
});
PHP);

$_SERVER['SCRIPT_NAME'] = '/index.php';
$response = Kernel::boot($root)->handle(new Request('GET', '/', [], [], []));
$body = $response->body();

ok($response->status() === 200, 'fixture page renders through kernel');
ok(str_contains($body, 'SITE:Filtered Fixture'), 'plugin can filter site metadata');
ok(str_contains($body, '[Home]'), 'empty internal path remains a valid home navigation item');
ok(str_contains($body, '[Plugin item]'), 'plugin can filter navigation items');
ok(str_contains($body, '[Plugin footer]'), 'plugin can filter footer navigation items');
ok(str_contains($body, 'LICENSE:Filtered license'), 'plugin can filter the footer license');
ok(str_contains($body, 'COPYRIGHT:Filtered Owner'), 'plugin can filter the footer copyright');
ok(str_contains($body, '[Config social]'), 'configured social links reach the view');
ok(str_contains($body, '[Plugin social]'), 'plugin can filter social links');
ok(str_contains($body, '[/?page=assets/plugins/example/assets/example.css]'), 'plugin stylesheet route reaches view');
ok(str_contains($body, '[/?page=assets/plugins/example/assets/example.js]'), 'plugin script route reaches view');
// The theme is the final cascade layer: plugin styles must come first in
// document order so theme rules win at equal specificity.
$pluginStylePos = strpos($body, 'assets/plugins/example/assets/example.css');
$themeStylePos = strpos($body, 'assets/themes/custom/assets/css/theme.css');
ok($pluginStylePos !== false && $themeStylePos !== false && $pluginStylePos < $themeStylePos, 'plugin stylesheet loads before the theme stylesheet');

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
