<?php
declare(strict_types=1);

/**
 * Base layout head and navigation tests.
 *
 * Verifies that the rendered shell escapes configured values, emits the
 * expected metadata, respects the configured favicon path, and builds links
 * through the shared URL generator.
 *
 * Run: php tests/HeadTest.php
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once __DIR__ . '/test-support.php';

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

$view = new View(dirname(__DIR__), 'base');
$view->share('site', [
    'name' => 'Example <Site>',
    'slogan' => 'A test site.',
    'language' => 'en',
    'base_url' => 'https://example.test/pagekitchen',
    'favicon' => 'assets/favicon.svg',
    'logo_icon' => 'assets/icon.svg',
]);
$view->share('footer_meta', [
    'text' => 'Powered by Fixture.',
    'credit' => 'Built by Example',
    'credit_url' => 'https://example.test',
]);
$view->share('base_path', '/pagekitchen');
$view->share('current_path', '/about');
$view->share('url_for', fn(string $path = ''): string => '/pagekitchen/?page=' . $path);
$view->share('navigation', [
    ['label' => 'About', 'path' => 'about'],
    ['label' => 'Docs', 'path' => 'docs'],
    ['label' => 'Contact', 'path' => 'contact'],
    ['label' => 'Demo', 'url' => 'https://meet.example.test'],
    ['label' => 'Bad', 'url' => 'javascript:alert(1)'],
    ['label' => '', 'path' => 'ignored'],
]);
$view->share('footer_navigation', [
    ['label' => 'Docs', 'path' => 'docs'],
]);
$view->share('footer_license', ['label' => 'GPL-2.0-or-later', 'path' => 'license']);
$view->share('footer_copyright', ['owner' => 'Example Owner', 'from' => 2020, 'to' => 2024]);
$view->share('social_links', [
    ['label' => 'Code', 'url' => 'https://code.example.test', 'icon' => 'assets/icons/code.svg'],
    ['url' => 'https://icon-only.example.test', 'icon' => 'assets/icons/github.svg'],
    ['label' => 'Plugin', 'url' => 'https://plugin.example.test', 'icon' => 'assets/plugins/example/assets/icon.svg'],
    ['label' => 'Bad icon', 'url' => 'https://bad-icon.example.test', 'icon' => '../secret.svg'],
    ['label' => 'Unsafe', 'url' => 'javascript:social(1)'],
    ['label' => 'Internal', 'url' => '/internal-social'],
    ['label' => '', 'url' => 'https://empty.example.test'],
    'broken',
]);
$view->share('extension_styles', ['/pagekitchen/?page=assets/themes/custom/assets/theme.css']);
$view->share('extension_scripts', ['/pagekitchen/?page=assets/plugins/example/assets/example.js']);

$html = $view->renderPartial('layouts/base', [
    'content' => '<main>Body</main>',
    'title' => 'About',
    'meta' => [
        'description' => 'Page description.',
        'robots' => 'noindex,nofollow',
        'canonical' => 'https://example.test/pagekitchen/?page=about',
    ],
]);

ok(str_contains($html, '<html lang="en">'), 'document language renders');
ok(str_contains($html, '<title>About — Example &lt;Site&gt;</title>'), 'title combines page and escaped site name');
ok(str_contains($html, '<meta name="description" content="Page description."'), 'page description renders');
ok(str_contains($html, '<meta name="robots" content="noindex,nofollow"'), 'robots metadata renders');
ok(str_contains($html, '<link rel="icon" href="/pagekitchen/assets/favicon.svg"'), 'configured favicon path gets base path');
ok(str_contains($html, '<img class="brand-icon" src="/pagekitchen/assets/icon.svg"'), 'configured brand icon gets base path');
ok(str_contains($html, '<span class="brand-name">Example &lt;Site&gt;</span>'), 'brand site name remains visible');
ok(str_contains($html, '<span class="brand-slogan">A test site.</span>'), 'configured slogan renders in the brand block');
ok(str_contains($html, '<link rel="canonical" href="https://example.test/pagekitchen/?page=about"'), 'canonical URL renders');
ok(str_contains($html, '<meta property="og:site_name" content="Example &lt;Site&gt;"'), 'Open Graph site name renders escaped');
ok(str_contains($html, '<meta property="og:title" content="About — Example &lt;Site&gt;"'), 'Open Graph title renders escaped');
ok(str_contains($html, '<meta property="og:url" content="https://example.test/pagekitchen/?page=about"'), 'Open Graph URL renders');
ok(str_contains($html, '<meta name="twitter:card" content="summary"'), 'Twitter card metadata renders');
ok(str_contains($html, 'href="/pagekitchen/?page=about" aria-current="page"'), 'current navigation item is marked');
ok(str_contains($html, 'href="/pagekitchen/?page=contact"'), 'configured navigation item renders');
ok(str_contains($html, 'href="https://meet.example.test"'), 'external navigation URL renders');
ok(!str_contains($html, 'javascript:alert'), 'unsafe external navigation URL is skipped');
ok(!str_contains($html, '>ignored<'), 'empty navigation label is skipped');
ok(str_contains($html, 'Powered by Fixture.'), 'configured footer text renders');
ok(str_contains($html, '<a href="https://example.test">Built by Example</a>'), 'configured linked footer credit renders');
ok(str_contains($html, 'class="skip-link" href="#content"'), 'skip-to-content link renders');
ok(str_contains($html, '<main id="content">'), 'main content has skip target');
ok(str_contains($html, 'class="footer-nav"'), 'footer navigation renders');
ok(str_contains($html, 'href="/pagekitchen/?page=license"'), 'configured footer license path renders');
ok(str_contains($html, 'class="footer-license"'), 'dedicated footer license renders');
ok(str_contains($html, '>GPL-2.0-or-later</a>'), 'configured footer license label renders');
ok(str_contains($html, '<span class="footer-copyright">© 2020–2024 Example Owner</span>'), 'configured footer copyright renders');
ok(str_contains($html, 'class="social-links"'), 'social link section renders');
ok(str_contains($html, '<a href="https://code.example.test">'), 'configured social link renders');
ok(str_contains($html, 'class="social-icon social-icon-code"'), 'bundled social icon uses a mask class');
ok(str_contains($html, 'class="social-icon-only" aria-label="github"'), 'icon-only social link has an accessible label');
ok(str_contains($html, 'class="social-icon social-icon-github"'), 'icon-only social link renders without text');
ok(str_contains($html, '<img class="social-raster-icon" src="/pagekitchen/?page=assets/plugins/example/assets/icon.svg"'), 'extension social icon uses the asset route');
ok(!str_contains($html, '../secret.svg'), 'invalid social icon path is skipped');
ok(!str_contains($html, 'javascript:social'), 'unsafe social URL is skipped');
ok(!str_contains($html, 'href="/internal-social"'), 'social links reject internal paths');
ok(!str_contains($html, 'href="https://empty.example.test"'), 'social entry without label or icon is skipped');
ok(str_contains($html, '<link rel="stylesheet" href="/pagekitchen/?page=assets/themes/custom/assets/theme.css"'), 'extension stylesheet renders after base stylesheet');
ok(str_contains($html, '<script src="/pagekitchen/?page=assets/plugins/example/assets/example.js" defer></script>'), 'extension script renders with deferred loading');

$view->share('current_path', '/docs/installation');
$nestedHtml = $view->renderPartial('layouts/base', [
    'content' => '<p>Nested docs</p>',
    'title' => 'Installation',
    'meta' => ['description' => 'Nested page.'],
]);
ok(str_contains($nestedHtml, 'href="/pagekitchen/?page=docs" aria-current="location"'), 'nested page marks section navigation current');

$homeHtml = $view->renderPartial('layouts/base', [
    'content' => '<main>Home</main>',
    'title' => 'PageKitchen',
    'meta' => ['slug' => 'home', 'description' => 'Home description.'],
]);
ok(str_contains($homeHtml, '<title>Example &lt;Site&gt; — A test site.</title>'), 'homepage title joins the slogan when nothing else accompanies the site name');

$noSloganHomeHtml = $view->renderPartial('layouts/base', [
    'content' => '<main>Home</main>',
    'title' => 'Home',
    'site' => ['name' => 'Plain Site', 'slogan' => ''],
    'meta' => ['slug' => 'home', 'description' => 'Home description.'],
]);
ok(str_contains($noSloganHomeHtml, '<title>Plain Site</title>'), 'bare site-name title stays bare when no slogan is configured');

$seoTitleHtml = $view->renderPartial('layouts/base', [
    'content' => '<main>Custom</main>',
    'title' => 'Visible title',
    'meta' => ['seo_title' => 'Search title', 'description' => 'Description.'],
]);
ok(str_contains($seoTitleHtml, '<title>Search title — Example &lt;Site&gt;</title>'), 'seo_title can override visible title in metadata');

$imageHtml = $view->renderPartial('layouts/base', [
    'content' => '<main>Image</main>',
    'title' => 'Image page',
    'meta' => ['image' => 'assets/og.png', 'description' => 'Image description.'],
]);
ok(str_contains($imageHtml, '<meta property="og:image" content="https://example.test/pagekitchen/assets/og.png"'), 'relative social image resolves against configured base URL');
ok(str_contains($imageHtml, '<meta name="twitter:card" content="summary_large_image"'), 'social card upgrades when an image exists');

$noIconHtml = $view->renderPartial('layouts/base', [
    'content' => '<main>No icon</main>',
    'title' => 'No icon',
    'site' => ['name' => 'No Icon Site', 'logo_icon' => ''],
]);
// Empty logo_icon no longer means "omit" — it means the theme decides. The
// base theme ships assets/logo.svg, so the brand image still renders.
ok(str_contains($noIconHtml, 'brand-icon'), 'empty logo_icon falls back to the theme logo');

$textLicenseHtml = $view->renderPartial('layouts/base', [
    'content' => '<main>Text license</main>',
    'title' => 'Text license',
    'footer_license' => ['label' => 'Custom license'],
]);
ok(str_contains($textLicenseHtml, '<span class="footer-license">Custom license</span>'), 'footer license can render without a link');

$noLicenseHtml = $view->renderPartial('layouts/base', [
    'content' => '<main>No license</main>',
    'title' => 'No license',
    'footer_license' => [],
]);
ok(!str_contains($noLicenseHtml, 'footer-license'), 'empty footer license config hides the link');

$currentYear = (int)date('Y');
$currentCopyrightHtml = $view->renderPartial('layouts/base', [
    'content' => '<main>Current copyright</main>',
    'title' => 'Current copyright',
    'footer_copyright' => ['owner' => 'Current Owner', 'from' => $currentYear, 'to' => null],
]);
ok(str_contains($currentCopyrightHtml, '© ' . $currentYear . ' Current Owner'), 'copyright to year defaults to current year');

$rangeCopyrightHtml = $view->renderPartial('layouts/base', [
    'content' => '<main>Range copyright</main>',
    'title' => 'Range copyright',
    'footer_copyright' => ['from' => 2020, 'to' => 2024],
]);
ok(str_contains($rangeCopyrightHtml, '© 2020–2024'), 'copyright owner is optional');

$badCopyrightHtml = $view->renderPartial('layouts/base', [
    'content' => '<main>Bad copyright</main>',
    'title' => 'Bad copyright',
    'footer_copyright' => ['owner' => 'Bad Owner', 'from' => 'bad', 'to' => 2024],
]);
ok(!str_contains($badCopyrightHtml, 'footer-copyright'), 'invalid copyright from year hides the notice');

$unsafeFooterHtml = $view->renderPartial('layouts/base', [
    'content' => '<main>Footer</main>',
    'title' => 'Footer',
    'site' => ['name' => 'Unsafe Footer', 'footer_text' => 'Powered by Fixture.', 'footer_credit' => 'Unsafe', 'footer_credit_url' => 'javascript:alert(1)'],
]);
ok(!str_contains($unsafeFooterHtml, 'javascript:alert'), 'unsafe footer credit URL is not emitted');

// Theme-convention branding: with empty config keys, the active theme's own
// assets/logo.* and assets/favicon.* files are used; the favicon falls back
// to the logo. The fixture root only needs the layout and the theme files.
$fixture = sys_get_temp_dir() . '/pk-branding-' . getmypid();
pk_test_register_cleanup($fixture);
mkdir($fixture . '/app/Views/layouts', 0777, true);
mkdir($fixture . '/themes/brandable/assets', 0777, true);
copy(dirname(__DIR__) . '/app/Views/layouts/base.php', $fixture . '/app/Views/layouts/base.php');
file_put_contents($fixture . '/themes/brandable/assets/logo.png', 'png');
file_put_contents($fixture . '/themes/brandable/assets/favicon.svg', '<svg/>');

$brandView = new View($fixture, 'brandable');
$brandView->share('site', ['name' => 'Brandable', 'base_url' => 'https://example.test']);
$brandView->share('base_path', '');
$brandView->share('current_path', '');
$brandView->share('url_for', fn(string $path = ''): string => '/?page=' . $path);
$brandHtml = $brandView->renderPartial('layouts/base', ['content' => 'x', 'title' => 'T']);

ok(str_contains($brandHtml, '<img class="brand-icon" src="/?page=assets/themes/brandable/assets/logo.png"'), 'theme logo convention is used when config is empty');
ok(str_contains($brandHtml, '<link rel="icon" href="/?page=assets/themes/brandable/assets/favicon.svg"'), 'theme favicon convention is used when config is empty');

// Without a favicon file the favicon falls back to the theme logo.
unlink($fixture . '/themes/brandable/assets/favicon.svg');
$noFaviconHtml = $brandView->renderPartial('layouts/base', ['content' => 'x', 'title' => 'T']);
ok(str_contains($noFaviconHtml, '<link rel="icon" href="/?page=assets/themes/brandable/assets/logo.png"'), 'favicon falls back to the theme logo');
ok(str_contains($noFaviconHtml, 'type="image/png"'), 'png favicon type renders');

// Explicit config values still win over theme conventions.
$brandView->share('site', ['name' => 'Brandable', 'favicon' => 'assets/site.svg', 'logo_icon' => 'assets/site-icon.svg']);
$configHtml = $brandView->renderPartial('layouts/base', ['content' => 'x', 'title' => 'T']);
ok(str_contains($configHtml, '<link rel="icon" href="/assets/site.svg"'), 'configured favicon wins over theme convention');
ok(str_contains($configHtml, '<img class="brand-icon" src="/assets/site-icon.svg"'), 'configured logo wins over theme convention');

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
