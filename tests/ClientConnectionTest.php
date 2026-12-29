<?php
declare(strict_types=1);

/**
 * Trusted-proxy request resolution tests.
 *
 * Covers the spoofable-header trap in both directions: forwarded headers
 * ignored without trust (attacker rotation), and real clients resolved when
 * a trusted proxy chain is configured. Also covers the secure-transport
 * decision behind TLS-terminating proxies and the kernel-level wiring that
 * throttling, audit, and cookie consumers share.
 *
 * Run: php tests/ClientConnectionTest.php
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once __DIR__ . '/test-support.php';

use PageKitchen\Core\ClientConnection;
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

// --- Client address resolution ---------------------------------------------

$direct = ClientConnection::ip(['REMOTE_ADDR' => '10.0.0.5'], []);
ok($direct === '10.0.0.5', 'direct connection uses the peer address');

$spoofed = ClientConnection::ip(['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4'], []);
ok($spoofed === '10.0.0.5', 'forwarded header is ignored without trusted proxies');

$proxied = ClientConnection::ip(
    ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 10.0.0.1'],
    ['10.0.0.1']
);
ok($proxied === '1.2.3.4', 'trusted proxy chain resolves the real client');

$chain = ClientConnection::ip(
    ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '9.9.9.9, 1.2.3.4, 10.0.0.2'],
    ['10.0.0.1', '10.0.0.2']
);
ok($chain === '1.2.3.4', 'chain walk stops at the first non-trusted hop, not the spoofable leftmost');

$cidr = ClientConnection::ip(
    ['REMOTE_ADDR' => '10.0.0.9', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4'],
    ['10.0.0.0/24']
);
ok($cidr === '1.2.3.4', 'CIDR ranges match trusted proxies');

$malformed = ClientConnection::ip(
    ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, garbage'],
    ['10.0.0.1']
);
ok($malformed === '10.0.0.1', 'malformed chain entries fall back to the direct peer');

$v6 = ClientConnection::ip(
    ['REMOTE_ADDR' => '2001:db8:1::1', 'HTTP_X_FORWARDED_FOR' => '2001:db8:2::7, 2001:db8:1::1'],
    ['2001:db8:1::/48']
);
ok($v6 === '2001:db8:2::7', 'IPv6 chains resolve through CIDR trust');

ok(ClientConnection::ip([], []) === 'unknown', 'missing peer address resolves to unknown');

$allTrusted = ClientConnection::ip(
    ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '10.0.0.2, 10.0.0.1'],
    ['10.0.0.0/8']
);
ok($allTrusted === '10.0.0.1', 'an all-trusted chain falls back to the direct peer');

// --- Secure transport detection ---------------------------------------------

ok(ClientConnection::isSecure([], [], 'https://example.com'), 'canonical HTTPS base URL is authoritative');
ok(!ClientConnection::isSecure([], [], 'http://example.com'), 'plain canonical URL alone is not secure');
ok(ClientConnection::isSecure(['HTTPS' => 'on'], []), 'direct HTTPS flag is secure');
ok(ClientConnection::isSecure(['SERVER_PORT' => 443], []), 'port 443 is secure');

$trustedProto = ClientConnection::isSecure(
    ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https'],
    ['10.0.0.0/8']
);
ok($trustedProto, 'forwarded proto counts through a trusted proxy');

$spoofedProto = ClientConnection::isSecure(
    ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https'],
    ['10.0.0.0/8']
);
ok(!$spoofedProto, 'forwarded proto from an untrusted peer is ignored');

$noTrustProto = ClientConnection::isSecure(
    ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https'],
    []
);
ok(!$noTrustProto, 'forwarded proto with no configured trust is ignored');

$upperProto = ClientConnection::isSecure(
    ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'HTTPS'],
    ['10.0.0.1']
);
ok($upperProto, 'forwarded proto matching is case-insensitive');

// --- CIDR matching edge cases ------------------------------------------------

ok(ClientConnection::ipInList('10.0.0.255', ['10.0.0.0/24']), 'CIDR matches the last address in range');
ok(!ClientConnection::ipInList('10.0.1.0', ['10.0.0.0/24']), 'CIDR rejects the first address out of range');
ok(ClientConnection::ipInList('10.0.0.127', ['10.0.0.0/25']), 'partial-byte prefix matches inside the boundary');
ok(!ClientConnection::ipInList('10.0.0.128', ['10.0.0.0/25']), 'partial-byte prefix rejects across the boundary');
ok(ClientConnection::ipInList('2001:db8::1', ['2001:db8::/32']), 'IPv6 CIDR matches');
ok(!ClientConnection::ipInList('2001:db9::1', ['2001:db8::/32']), 'IPv6 CIDR rejects outside the prefix');
ok(!ClientConnection::ipInList('10.0.0.1', ['2001:db8::/32']), 'address family mismatch never matches');
ok(!ClientConnection::ipInList('10.0.0.1', ['10.0.0.0/999']), 'out-of-range prefix length fails closed');
ok(!ClientConnection::ipInList('10.0.0.1', ['garbage/24']), 'malformed network fails closed');
ok(!ClientConnection::ipInList('10.0.0.1', ['10.0.0.0/xy']), 'non-numeric prefix fails closed');
ok(ClientConnection::ipInList('10.0.0.1', ['10.0.0.1']), 'exact addresses match without a prefix');
ok(!ClientConnection::ipInList('not-an-ip', ['10.0.0.0/8']), 'unparseable client input never matches');
ok(ClientConnection::ipInList('2001:db8::1', ['2001:DB8::1']), 'IPv6 exact matches ignore case');
ok(ClientConnection::ipInList('2001:db8::1', ['2001:0db8:0000:0000:0000:0000:0000:0001']), 'IPv6 exact matches ignore compression form');
ok(ClientConnection::isSecure(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_PROTO' => ' https '], ['10.0.0.1']), 'forwarded proto tolerates stray whitespace');

// --- Kernel wiring -----------------------------------------------------------

function makeProxyRoot(string $baseUrl, array $trustedProxies): string
{
    $root = sys_get_temp_dir() . '/pk-proxy-test-' . getmypid() . '-' . uniqid();
    pk_test_register_cleanup($root);
    mkdir($root . '/config', 0777, true);
    mkdir($root . '/content/pages', 0777, true);
    mkdir($root . '/app/Views/layouts', 0777, true);
    mkdir($root . '/app/Views/pages', 0777, true);
    mkdir($root . '/app/Views/errors', 0777, true);
    $proxiesPhp = var_export($trustedProxies, true);
    file_put_contents($root . '/config/pagekitchen.defaults.php', <<<PHP
<?php
return [
    'site' => ['name' => 'Fixture', 'slogan' => '', 'base_url' => '{$baseUrl}', 'language' => 'en'],
    'theme' => 'base',
    'routing' => ['mode' => 'query'],
    'request' => ['trusted_proxies' => {$proxiesPhp}],
    'database' => ['enabled' => false],
    'auth' => ['enabled' => false],
    'plugins' => ['enabled' => []],
];
PHP);
    file_put_contents($root . '/config/routes.php', <<<'PHP'
<?php
use PageKitchen\Controllers\PageController;
return ['/{slug}' => [PageController::class, 'show']];
PHP);
    file_put_contents($root . '/app/Views/layouts/base.php', '<?= $content ?>');
    file_put_contents($root . '/app/Views/pages/page.php', 'page');
    file_put_contents($root . '/app/Views/errors/404.php', 'missing');
    file_put_contents($root . '/content/pages/probe.md', "---\ntitle: Probe\n---\n\nbody\n");
    return $root;
}

$proxyRoot = makeProxyRoot('http://localhost', ['10.0.0.0/8']);
$proxyKernel = Kernel::boot($proxyRoot);
$proxyKernel->handle(new Request('GET', '/', ['page' => 'probe'], [], [
    'REMOTE_ADDR' => '10.0.0.2',
    'HTTP_X_FORWARDED_FOR' => '198.51.100.7, 10.0.0.2',
    'HTTP_X_FORWARDED_PROTO' => 'https',
]));
ok($proxyKernel->clientIp() === '198.51.100.7', 'kernel resolves the real client through configured trust');
ok($proxyKernel->isSecureConnection(), 'kernel detects secure transport through a trusted proxy');
ok($proxyKernel->trustedProxies() === ['10.0.0.0/8'], 'kernel exposes the configured proxy list');

// The secure flag must reach the session cookie contract, not just the
// kernel accessor: a regression to inline detection would silently strip
// secure transport behind TLS-terminating proxies.
$session = $proxyKernel->session();
$secureProperty = new ReflectionProperty($session, 'secure');
ok($secureProperty->getValue($session) === true, 'session cookie security follows the trusted forwarded proto');

$proxyKernel->handle(new Request('GET', '/', ['page' => 'probe'], [], [
    'REMOTE_ADDR' => '203.0.113.1',
    'HTTP_X_FORWARDED_FOR' => '198.51.100.7',
    'HTTP_X_FORWARDED_PROTO' => 'https',
]));
ok($proxyKernel->clientIp() === '203.0.113.1', 'kernel ignores forwarded headers from an untrusted peer');
ok(!$proxyKernel->isSecureConnection(), 'kernel ignores forwarded proto from an untrusted peer');

$openRoot = makeProxyRoot('http://localhost', []);
$openKernel = Kernel::boot($openRoot);
$openKernel->handle(new Request('GET', '/', ['page' => 'probe'], [], [
    'REMOTE_ADDR' => '10.0.0.2',
    'HTTP_X_FORWARDED_FOR' => '198.51.100.7',
    'HTTP_X_FORWARDED_PROTO' => 'https',
]));
ok($openKernel->clientIp() === '10.0.0.2', 'empty trust list ignores every forwarded header');
ok(!$openKernel->isSecureConnection(), 'empty trust list never honors forwarded proto');

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
