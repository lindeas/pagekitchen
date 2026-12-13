<?php
declare(strict_types=1);

/**
 * File-backed content repository tests.
 *
 * Covers frontmatter parsing, fallback metadata, nested resource lookup, and
 * the rule that a crafted slug cannot escape the configured content root.
 *
 * Run: php tests/ContentRepositoryTest.php
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once __DIR__ . '/test-support.php';

use PageKitchen\Core\ContentRepository;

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

$base = sys_get_temp_dir() . '/pk-content-test-' . getmypid();
pk_test_register_cleanup($base);
$content = $base . '/content';
mkdir($content . '/pages/services', 0777, true);
mkdir($content . '/resources/guides', 0777, true);
mkdir($base . '/content-evil', 0777, true);

file_put_contents($content . '/pages/home.md', "---\ntitle: Home title\ndescription: Home description\n---\n\nWelcome **home**.\n");
file_put_contents($content . '/pages/services/example-service.md', "---\ntitle: Wrong path title\nslug: anywhere-else\nstatus: published\n---\n\nService body.\n");
file_put_contents($content . '/resources/guides/welcome.md', "Welcome resource.\n");
file_put_contents($base . '/content-evil/secret.md', 'outside');

$repository = new ContentRepository($content);
$home = $repository->find('');
ok($home !== null, 'empty slug resolves the home page');
ok($home['meta']['title'] === 'Home title', 'frontmatter title is used');
ok(str_contains($home['html'], '<strong>home</strong>'), 'markdown body is rendered');

$service = $repository->find('services/example-service');
ok($service !== null, 'nested page resolves');
ok($service['meta']['slug'] === 'services/example-service', 'file path overrides contradictory frontmatter slug');

$resource = $repository->find('resources/guides/welcome');
ok($resource !== null, 'nested resource resolves through collection prefix');

$outside = $repository->find('../../content-evil/secret');
ok($outside === null, 'slug traversal cannot escape content root');

$all = $repository->all();
ok(count($all) === 3, 'all() discovers pages and resources recursively');
$sections = array_column($all, 'section');
ok(in_array('pages', $sections, true) && in_array('resources', $sections, true), 'all() labels content sections');

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
