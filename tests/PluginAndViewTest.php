<?php
declare(strict_types=1);

/**
 * Plugin loading and view-resolution tests.
 *
 * Covers explicit plugin opt-in, capability skipping, invalid plugin names,
 * and the rule that a validated theme override wins while core views remain
 * the fallback.
 *
 * Run: php tests/PluginAndViewTest.php
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once __DIR__ . '/test-support.php';

use PageKitchen\Core\Config;
use PageKitchen\Core\PluginManager;
use PageKitchen\Core\PluginRouteRegistry;
use PageKitchen\Core\View;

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

$base = sys_get_temp_dir() . '/pk-plugin-view-test-' . getmypid();
pk_test_register_cleanup($base);
$plugins = $base . '/plugins';
mkdir($plugins . '/plain', 0777, true);
mkdir($plugins . '/needs-db', 0777, true);
mkdir($plugins . '/broken', 0777, true);
file_put_contents($plugins . '/plain/plugin.json', json_encode(['name' => 'plain', 'requires' => []]));
file_put_contents($plugins . '/plain/bootstrap.php', "<?php\npk_register_plugin_route('plain', 'plain');\n");
file_put_contents($plugins . '/needs-db/plugin.json', json_encode(['name' => 'needs-db', 'requires' => ['database' => true]]));
file_put_contents($plugins . '/needs-db/bootstrap.php', "<?php\npk_register_plugin_route('needs-db', 'needs-db');\n");
file_put_contents($plugins . '/broken/plugin.json', '{not json');

// Config::load expects application files, so exercise it through a temporary
// config root rather than adding a test-only constructor path to production code.
$app = $base . '/app-root';
mkdir($app . '/config', 0777, true);
file_put_contents($app . '/config/pagekitchen.defaults.php', "<?php\nreturn ['database' => ['enabled' => false], 'auth' => ['enabled' => false], 'plugins' => ['enabled' => ['plain', 'needs-db']]];\n");
file_put_contents($app . '/config/pagekitchen.conf.php', "<?php\nreturn ['navigation' => [['label' => 'Home', 'path' => '']]];\n");
$config = Config::load($app);
ok($config->get('navigation.0.label') === 'Home', 'local configuration can replace navigation');
ok($config->get('plugins.enabled') === ['plain', 'needs-db'], 'local configuration preserves unrelated defaults');
$manager = new PluginManager($plugins, $config);
$manager->loadEnabled();
$loaded = array_keys($manager->loaded());
ok(in_array('plain', $loaded, true), 'enabled plugin loads');
ok(!in_array('needs-db', $loaded, true), 'plugin requiring disabled database is skipped');
ok(isset(PluginRouteRegistry::all()['plain']), 'loaded plugin bootstrap can register its route');
ok(!isset(PluginRouteRegistry::all()['needs-db']), 'skipped plugin bootstrap never runs');
ok(!$manager->load('../plain'), 'invalid plugin name is rejected');

foreach (['assets', 'resources'] as $reservedPrefix) {
    $reserved = false;
    try {
        PluginRouteRegistry::register('fixture', $reservedPrefix);
    } catch (InvalidArgumentException) {
        $reserved = true;
    }
    ok($reserved, 'core route prefix ' . $reservedPrefix . ' cannot be registered by a plugin');
}

$threw = false;
try {
    $manager->load('broken');
} catch (RuntimeException) {
    $threw = true;
}
ok($threw, 'malformed manifest fails loudly');

// Theme resolution: the same template path in the active theme wins; missing
// theme templates fall back to core views.
mkdir($base . '/views-root/themes/custom/views', 0777, true);
mkdir($base . '/views-root/app/Views', 0777, true);
file_put_contents($base . '/views-root/themes/custom/views/test.php', 'theme');
file_put_contents($base . '/views-root/app/Views/test.php', 'core');
file_put_contents($base . '/views-root/app/Views/fallback.php', 'fallback');
$view = new View($base . '/views-root', 'custom');
ok($view->renderPartial('test') === 'theme', 'theme override wins over core view');
ok($view->renderPartial('fallback') === 'fallback', 'core view remains fallback');

mkdir($base . '/views-root/plugins/example/Views', 0777, true);
mkdir($base . '/views-root/themes/custom/views/plugins/example', 0777, true);
file_put_contents($base . '/views-root/plugins/example/Views/panel.php', 'plugin view');
file_put_contents($base . '/views-root/plugins/example/Views/fallback.php', 'plugin fallback');
file_put_contents($base . '/views-root/themes/custom/views/plugins/example/panel.php', 'theme plugin override');
ok($view->renderPlugin('example', 'panel') === 'theme plugin override', 'theme can override plugin view');
ok($view->renderPlugin('example', 'fallback') === 'plugin fallback', 'plugin view remains fallback');

// A content-selected template that exists in no theme and no core view
// degrades to the standard page template instead of throwing.
mkdir($base . '/views-root/app/Views/pages', 0777, true);
file_put_contents($base . '/views-root/app/Views/pages/page.php', 'standard page');
ok($view->renderPartial('pages/home') === 'standard page', 'missing page template degrades to standard page');

// Frontmatter-selected template names are data, not code: traversal input
// must degrade to the standard page template instead of including whatever
// PHP file the path reaches.
mkdir($base . '/views-root/app/Views/errors', 0777, true);
file_put_contents($base . '/views-root/app/Views/errors/404.php', 'ERROR-TEMPLATE-MARKER');
ok($view->renderPartial('pages/../../../app/Views/errors/404') === 'standard page', 'traversal template input degrades to standard page');
$loudFailure = false;
try {
    $view->renderPartial('../escape');
    $loudFailure = false;
} catch (RuntimeException) {
    $loudFailure = true;
}
ok($loudFailure, 'traversal outside the content flow fails loudly');

// A theme-provided custom template still wins over the fallback.
mkdir($base . '/views-root/themes/custom/views/pages', 0777, true);
file_put_contents($base . '/views-root/themes/custom/views/pages/home.php', 'theme home');
ok($view->renderPartial('pages/home') === 'theme home', 'theme page template wins over degradation');

// Non-page templates keep the strict behavior.
$strictFailure = false;
try {
    $view->renderPartial('layouts/missing');
} catch (RuntimeException) {
    $strictFailure = true;
}
ok($strictFailure, 'non-page templates still throw when missing');

$invalidTheme = false;
try {
    new View($base . '/views-root', '../custom');
} catch (InvalidArgumentException) {
    $invalidTheme = true;
}
ok($invalidTheme, 'theme name cannot traverse filesystem paths');

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
