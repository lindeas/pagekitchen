<?php
declare(strict_types=1);

/**
 * Core redirect-target sanitizer tests.
 *
 * The sanitizer is generic security machinery every return-target flow
 * relies on — login redirects, deferred verification completions,
 * administrative quick actions — so its rejection rules are pinned directly
 * rather than only end-to-end through one consumer.
 *
 * Run: php tests/RedirectTargetTest.php
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

use PageKitchen\Core\RedirectTarget;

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

// External and structural attacks reduce to the empty target.
ok(RedirectTarget::sanitize('https://evil.example/')['path'] === '', 'external URLs are rejected');
ok(RedirectTarget::sanitize('//evil.example/path')['path'] === '', 'protocol-relative URLs are rejected');
ok(RedirectTarget::sanitize('javascript:alert(1)')['path'] === '', 'scheme-carrying input is rejected');
ok(RedirectTarget::sanitize('..\\..\\secret')['path'] === '', 'backslash input is rejected');
ok(RedirectTarget::sanitize('a/../../b')['path'] === '', 'traversal is rejected');
ok(RedirectTarget::sanitize("path\x07ring")['path'] === '', 'control characters are rejected');
ok(RedirectTarget::sanitize('')['path'] === '', 'empty input is rejected');
ok(RedirectTarget::sanitize(null)['path'] === '', 'non-string input is rejected');
ok(RedirectTarget::sanitize('/login')['path'] === 'login', 'internal paths pass without exclusions');

// The exclusion parameter is the caller's loop policy.
ok(RedirectTarget::sanitize('login', ['login', 'logout'])['path'] === '', 'excluded paths are rejected');
ok(RedirectTarget::sanitize('login', ['logout'])['path'] === 'login', 'unexcluded paths pass the exclusion list');
ok(RedirectTarget::sanitize('account', ['login', 'logout'])['path'] === 'account', 'ordinary internal paths pass exclusions');

// Legitimate shape survives: nested paths, scalar query, fragment.
$target = RedirectTarget::sanitize('users-admin/invitations?filter=pending&page=users-admin/invitations#list');
ok($target['path'] === 'users-admin/invitations', 'query-mode page arguments normalize into the path');
ok(($target['query'] ?? []) === ['filter' => 'pending'], 'non-routing scalar query arguments survive');
ok(($target['fragment'] ?? '') === 'list', 'fragments survive');

// Round-trip serialization for hidden form fields.
$serialized = RedirectTarget::toString(RedirectTarget::sanitize('panel/section?a=b'));
ok($serialized === 'panel/section?a=b', 'serialization round-trips path and query');
ok(RedirectTarget::toString(['path' => '', 'query' => [], 'fragment' => '']) === '', 'empty targets serialize empty');

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
