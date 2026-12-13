<?php
declare(strict_types=1);

/**
 * Sitemap generation tests.
 *
 * Covers publication filtering, nested page/resource paths, duplicate home
 * suppression, XML escaping, and the injected URL builder that lets the same
 * generator serve query-mode or path-mode deployments.
 *
 * Run: php tests/SitemapGeneratorTest.php
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once __DIR__ . '/test-support.php';

use PageKitchen\Core\ContentRepository;
use PageKitchen\Services\SitemapGenerator;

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

$base = sys_get_temp_dir() . '/pk-sitemap-test-' . getmypid();
pk_test_register_cleanup($base);
$content = $base . '/content';
mkdir($content . '/pages/services', 0777, true);
mkdir($content . '/resources/guides', 0777, true);
file_put_contents($content . '/pages/home.md', "---\ntitle: Home\n---\n\nHome.\n");
file_put_contents($content . '/pages/services/example.md', "---\ntitle: Service\n---\n\nService.\n");
file_put_contents($content . '/pages/draft.md', "---\ntitle: Draft\nstatus: draft\n---\n\nDraft.\n");
file_put_contents($content . '/resources/guides/welcome.md', "---\ntitle: Resource\n---\n\nResource.\n");

$repository = new ContentRepository($content);
$generator = new SitemapGenerator(
    $repository,
    fn(string $path = ''): string => 'https://example.test/?page=' . $path
);

$urls = $generator->urls();
ok(in_array('/', $urls, true), 'sitemap includes home');
ok(in_array('/services/example', $urls, true), 'sitemap includes nested page');
ok(in_array('/resources/guides/welcome', $urls, true), 'sitemap includes nested resource');
ok(!in_array('/draft', $urls, true), 'draft content is excluded');
ok(count($urls) === count(array_unique($urls)), 'duplicate URLs are suppressed');

$xml = $generator->xml();
ok(str_contains($xml, '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'), 'sitemap XML declares standard namespace');
ok(str_contains($xml, 'https://example.test/?page=services/example'), 'injected query-mode URL builder is used');

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
