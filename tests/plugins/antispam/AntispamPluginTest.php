<?php
declare(strict_types=1);

/**
 * Antispam plugin tests.
 *
 * Unit coverage for the individual services with injected clocks and
 * transports — no network, no kernel — plus pipeline verdict logic, the
 * per-plugin configuration file mechanism, and plugin dependency loading.
 * End-to-end integration through the contact form lives in
 * ContactPluginTest.php.
 *
 * Run: php tests/plugins/antispam/AntispamPluginTest.php
 */

session_start();

require_once dirname(__DIR__, 3) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/test-support.php';

use PageKitchen\Core\Kernel;
use PageKitchen\Core\PluginRouteRegistry;
use PageKitchen\Core\Request;
use PageKitchen\Core\Session;
use PageKitchen\Plugins\Antispam\Services\Captcha;
use PageKitchen\Plugins\Antispam\Services\ClientIp;
use PageKitchen\Plugins\Antispam\Services\Pipeline;
use PageKitchen\Plugins\Antispam\Services\Quarantine;
use PageKitchen\Plugins\Antispam\Services\Scorer;
use PageKitchen\Plugins\Antispam\Services\Throttle;
use PageKitchen\Plugins\Antispam\Services\Tokens;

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

function tempRoot(string $prefix): string
{
    $root = sys_get_temp_dir() . '/' . $prefix . '-' . getmypid() . '-' . uniqid();
    pk_test_register_cleanup($root);
    mkdir($root, 0777, true);
    return $root;
}

$root = tempRoot('pk-antispam-test');

// --- Tokens: nonce pool behavior with an injected clock -------------------

$clock = 100000;
$tokens = new Tokens(new Session('pk_antispam_test'), 4, 7200, static function () use (&$clock): int {
    return $clock;
});
$_SESSION['pagekitchen_antispam_nonces'] = [];
unset($_SESSION['pagekitchen_antispam_first_issue']);
$unitNonce = $tokens->token();
$clock += 3;
ok($tokens->consumeToken($unitNonce)['reason'] === 'too_fast', 'nonce younger than the floor is too fast');
ok($tokens->consumeToken($unitNonce)['reason'] === 'invalid', 'consumed nonce cannot be presented again');
$unitNonce = $tokens->token();
$clock += 4;
ok($tokens->consumeToken($unitNonce)['ok'], 'nonce exactly at the floor is accepted');
$unitNonce = $tokens->token();
$clock += 7201;
ok($tokens->consumeToken($unitNonce)['reason'] === 'expired', 'nonce older than the maximum age is expired');
$unitNonce = $tokens->token();
$clock += 7200;
ok($tokens->consumeToken($unitNonce)['ok'], 'nonce exactly at the maximum age is accepted');
ok($tokens->consumeToken(null)['reason'] === 'invalid', 'missing token is invalid');
ok($tokens->consumeToken(bin2hex(random_bytes(32)))['reason'] === 'invalid', 'forged token is invalid');

// Retry flow: once the session has genuinely aged past the floor, a fresh
// nonce issued by an error re-render submits instantly — correcting one
// field in two seconds is human behavior, not bot behavior.
$_SESSION = [];
$clock = 300000;
$retryTokens = new Tokens(new Session('pk_antispam_test'), 4, 7200, static function () use (&$clock): int {
    return $clock;
});
$first = $retryTokens->token();
$clock += 10;
ok($retryTokens->consumeToken($first)['ok'], 'retry flow: aged first submission passes');
$retry = $retryTokens->token();
ok($retryTokens->consumeToken($retry)['ok'], 'retry after an error re-render is not punished by the floor');

// --- Throttle: caps, window sliding, fail-open, stats ---------------------

$throttleClock = 200000;
$throttle = new Throttle($root, ['rate_limit_per_ip' => 2, 'rate_limit_global' => 100], static function () use (&$throttleClock): int {
    return $throttleClock;
});
ok($throttle->checkAndRecord('10.0.0.1')['ok'], 'throttle: first attempt passes');
ok($throttle->checkAndRecord('10.0.0.1')['ok'], 'throttle: second attempt passes');
$third = $throttle->checkAndRecord('10.0.0.1');
ok(!$third['ok'] && $third['reason'] === 'ip_cap', 'throttle: third attempt hits the per-IP cap');
ok($throttle->checkAndRecord('10.0.0.2')['ok'], 'throttle: a different IP has its own budget');
$throttleClock += 3601;
ok($throttle->checkAndRecord('10.0.0.1')['ok'], 'throttle: the window slides and the budget returns');

$globalThrottle = new Throttle($root, ['rate_limit_per_ip' => 0, 'rate_limit_global' => 2, 'throttle_store' => 'data/global-throttle.json'], static function () use (&$throttleClock): int {
    return $throttleClock;
});
$globalThrottle->checkAndRecord('10.0.1.1');
$globalThrottle->checkAndRecord('10.0.1.2');
$verdict = $globalThrottle->checkAndRecord('10.0.1.3');
ok(!$verdict['ok'] && $verdict['reason'] === 'global_cap', 'throttle: the global cap fires across different IPs');

$unlimited = new Throttle($root, ['rate_limit_per_ip' => 0, 'rate_limit_global' => 0, 'throttle_store' => 'data/unlimited-throttle.json']);
$allowed = true;
for ($i = 0; $i < 10; $i++) {
    $allowed = $allowed && $unlimited->checkAndRecord('10.0.0.9')['ok'];
}
ok($allowed, 'throttle: zero caps disable the checks');

$refused = new Throttle($root, ['throttle_store' => 'public_html/throttle.json']);
ok($refused->checkAndRecord('10.0.0.1')['ok'], 'throttle: web-accessible store path is refused and fails open');
ok(!is_file($root . '/public_html/throttle.json'), 'throttle: refused store is never written');

if (!is_dir($root . '/public_html')) {
    mkdir($root . '/public_html', 0777, true);
}
symlink($root . '/public_html', $root . '/data/public-throttle');
$symlinkRefused = new Throttle($root, ['throttle_store' => 'data/public-throttle/symlinked-throttle.json']);
ok($symlinkRefused->checkAndRecord('10.0.0.1')['ok'], 'throttle: store symlinked into public_html is refused and fails open');
ok(!is_file($root . '/public_html/symlinked-throttle.json'), 'throttle: symlinked store is never written');

$statsThrottle = new Throttle($root, ['throttle_store' => 'data/stats-throttle.json'], static function () use (&$throttleClock): int {
    return $throttleClock;
});
$statsThrottle->checkAndRecord('10.0.2.1');
$statsThrottle->checkAndRecord('10.0.2.1');
$stats = $statsThrottle->stats();
ok($stats['store_usable'], 'throttle stats: store reports usable');
ok(($stats['per_ip']['10.0.2.1'] ?? 0) === 2, 'throttle stats: per-IP counts are accurate');
ok($stats['global_count'] >= 2, 'throttle stats: the global count accumulates');

// --- Scorer: exact cost arithmetic and the content-field contract ---------

$scorer = new Scorer(['crypto']);
$clean = $scorer->score(['name' => 'A', 'subject' => 'B', 'message' => 'No links here.']);
ok($clean['score'] === 0 && $clean['reasons'] === [], 'scorer: clean submission scores zero');
$oneLink = $scorer->score(['name' => '', 'subject' => '', 'message' => 'see https://a.example please']);
ok($oneLink['score'] === 0, 'scorer: the first content link is free');
$threeLinks = $scorer->score(['name' => '', 'subject' => '', 'message' => 'https://a.example https://b.example https://c.example']);
ok($threeLinks['score'] === 6 && $threeLinks['reasons'] === ['content_links:3'], 'scorer: extra content links cost three each');
$subjectLink = $scorer->score(['name' => '', 'subject' => 'visit www.x.example', 'message' => 'hi']);
ok($subjectLink['score'] === 3 && $subjectLink['reasons'] === ['field_links:1'], 'scorer: a link outside the content field costs');
$keyword = $scorer->score(['name' => '', 'subject' => 'Crypto offer', 'message' => 'crypto crypto crypto']);
ok($keyword['score'] === 2 && $keyword['reasons'] === ['keyword:crypto'], 'scorer: repeated keyword hits count once');
// The content field is a contract parameter, not a hardcoded key: a form
// whose long text lives elsewhere names its own field.
$customField = (new Scorer([], 'body'))->score(['body' => 'see https://a.example', 'message' => 'https://b.example']);
ok($customField['score'] === 3, 'scorer: the content field is configurable per form');

// --- Quarantine: roundtrip, ordering, cap, UTF-8 survival -----------------

$qStore = sys_get_temp_dir() . '/pk-quarantine-' . getmypid() . '-' . uniqid() . '/q.log';
pk_test_register_cleanup(dirname($qStore));
$quarantine = new Quarantine($root, ['quarantine_store' => $qStore]);
$quarantine->add(['name' => 'First', 'message' => 'one'], ['test'], 1, '10.0.0.1');
$quarantine->add(['name' => 'Second', 'message' => 'two'], ['test'], 1, '10.0.0.1');
$entries = $quarantine->entries();
ok(count($entries) === 2 && $entries[0]['fields']['name'] === 'Second', 'quarantine entries read newest first');
ok(($entries[0]['fields']['message'] ?? '') === 'two', 'quarantine stores the submission as a generic field map');
ok($quarantine->count() === 2, 'quarantine count matches entries');
for ($i = 0; $i < 505; $i++) {
    $quarantine->add(['name' => 'Flood', 'message' => 'x'], ['flood'], 1, '10.0.0.1');
}
ok($quarantine->count() <= Quarantine::CAP, 'quarantine log stays capped under a flood');
ok($quarantine->count() > 0, 'quarantine cap trimming keeps recent entries');

// Bot payloads carry invalid UTF-8: the audit entry must survive it, not
// vanish into a failed json_encode.
$utf8Store = sys_get_temp_dir() . '/pk-quarantine-utf8-' . getmypid() . '-' . uniqid() . '/q.log';
pk_test_register_cleanup(dirname($utf8Store));
$utf8Quarantine = new Quarantine($root, ['quarantine_store' => $utf8Store]);
$utf8Quarantine->add(['name' => "Bad \xC3\x28 bytes", 'message' => "\xFF\xFE broken"], ['test'], 1, '10.0.0.1');
$utf8Entries = $utf8Quarantine->entries();
ok(count($utf8Entries) === 1 && $utf8Entries[0]['fields']['name'] !== '', 'quarantine entry survives invalid UTF-8 in the payload');

mkdir($root . '/public_html/quarantine-target', 0777, true);
symlink($root . '/public_html/quarantine-target', $root . '/data/public-quarantine');
$symlinkQuarantine = new Quarantine($root, ['quarantine_store' => 'data/public-quarantine/q.log']);
ok(!$symlinkQuarantine->add(['name' => 'Hidden', 'message' => 'secret'], ['test'], 1, '10.0.0.1'), 'quarantine store symlinked into public_html is refused');
ok(!is_file($root . '/public_html/quarantine-target/q.log'), 'quarantine symlinked store is never written');

// --- ClientIp: the spoofable-header trap in both directions ---------------

$direct = ClientIp::resolve(['REMOTE_ADDR' => '10.0.0.5'], []);
ok($direct === '10.0.0.5', 'client IP: direct connection uses the peer address');
$spoofed = ClientIp::resolve(['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4'], []);
ok($spoofed === '10.0.0.5', 'client IP: forwarded header is ignored without trusted proxies');
$proxied = ClientIp::resolve(
    ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 10.0.0.1'],
    ['10.0.0.1']
);
ok($proxied === '1.2.3.4', 'client IP: trusted proxy chain resolves the real client');
$chain = ClientIp::resolve(
    ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '9.9.9.9, 1.2.3.4, 10.0.0.2'],
    ['10.0.0.1', '10.0.0.2']
);
ok($chain === '1.2.3.4', 'client IP: chain walk stops at the first non-trusted hop, not the spoofable leftmost');
$cidr = ClientIp::resolve(
    ['REMOTE_ADDR' => '10.0.0.9', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4'],
    ['10.0.0.0/24']
);
ok($cidr === '1.2.3.4', 'client IP: CIDR ranges match trusted proxies');
$malformed = ClientIp::resolve(
    ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, garbage'],
    ['10.0.0.1']
);
ok($malformed === '10.0.0.1', 'client IP: malformed chain entries fall back to the direct peer');

// --- Captcha: verification with an injected transport, no network ---------

$captchaOn = new Captcha([
    'captcha' => ['provider' => 'turnstile', 'site_key' => 'site', 'secret_key' => 'secret'],
], static fn(string $url, array $fields): string => json_encode(['success' => true]));
ok($captchaOn->enabled(), 'captcha is enabled with provider and both keys');
ok($captchaOn->fieldName() === 'cf-turnstile-response', 'captcha exposes the provider response field');
ok($captchaOn->verify('token', '10.0.0.1'), 'captcha passes on a provider success');
ok(!$captchaOn->verify('', '10.0.0.1'), 'captcha rejects an empty response token');
$captchaFail = new Captcha([
    'captcha' => ['provider' => 'turnstile', 'site_key' => 'site', 'secret_key' => 'secret'],
], static fn(string $url, array $fields): string => json_encode(['success' => false]));
ok(!$captchaFail->verify('token', '10.0.0.1'), 'captcha rejects a provider failure');
$captchaBroken = new Captcha([
    'captcha' => ['provider' => 'turnstile', 'site_key' => 'site', 'secret_key' => 'secret'],
], static fn(string $url, array $fields): ?string => null);
ok(!$captchaBroken->verify('token', '10.0.0.1'), 'captcha fails closed on a transport error');
$captchaOff = new Captcha(['captcha' => ['provider' => '', 'site_key' => '', 'secret_key' => '']]);
ok(!$captchaOff->enabled(), 'captcha is disabled without a provider');
$captchaHalf = new Captcha(['captcha' => ['provider' => 'turnstile', 'site_key' => 'site', 'secret_key' => '']]);
ok(!$captchaHalf->enabled(), 'captcha stays disabled without both keys');

// --- Pipeline: verdict logic without a kernel ------------------------------

$_SESSION = [];
$pipelineClock = time();
$pipeline = new Pipeline($root, ['min_fill_seconds' => 0, 'rate_limit_per_ip' => 0, 'rate_limit_global' => 0], new Session('pk_antispam_test'));
$fields = $pipeline->formFields();
ok(str_contains($fields, 'name="as_token"'), 'pipeline: form fields carry the nonce input');
ok(str_contains($fields, 'name="website"'), 'pipeline: form fields carry the honeypot');
preg_match('/name="as_token" value="([^"]+)"/', $fields, $m);
$nonce = $m[1] ?? '';

$server = ['REMOTE_ADDR' => '10.5.5.5'];
$gate = $pipeline->gate(['as_token' => $nonce], $server);
ok($gate['verdict'] === 'pass', 'pipeline: a valid gate submission passes');
ok(($gate['ip'] ?? '') === '10.5.5.5', 'pipeline: the gate resolves and returns the client IP');
$gate = $pipeline->gate(['as_token' => $nonce], $server);
ok($gate['verdict'] === 'reject' && $gate['status'] === 403, 'pipeline: replay is rejected with 403');
$gate = $pipeline->gate([], $server);
ok($gate['verdict'] === 'reject', 'pipeline: a token-less post is rejected');
$fields = $pipeline->formFields();
preg_match('/name="as_token" value="([^"]+)"/', $fields, $m);
$gate = $pipeline->gate(['as_token' => $m[1], 'website' => 'spam.example'], $server);
ok($gate['verdict'] === 'drop', 'pipeline: a filled honeypot is a drop verdict');
$screen = $pipeline->screen([], ['name' => 'A', 'message' => 'https://a.example https://b.example https://c.example'], $server);
ok($screen['verdict'] === 'reject' && $screen['status'] === 422, 'pipeline: spam shape is rejected honestly at 422');
$screen = $pipeline->screen([], ['name' => 'A', 'message' => 'A perfectly normal message.'], $server);
ok($screen['verdict'] === 'pass', 'pipeline: a clean submission passes the screen');

// --- Plugin configuration files: config/plugins/<name>.conf.php ------------

$configRoot = tempRoot('pk-plugin-config-test');
mkdir($configRoot . '/config/plugins', 0777, true);
file_put_contents($configRoot . '/config/pagekitchen.defaults.php', <<<PHP
<?php
return [
    'site' => ['name' => 'Fixture', 'slogan' => '', 'base_url' => 'http://localhost', 'language' => 'en'],
    'theme' => 'base',
    'routing' => ['mode' => 'query'],
    'database' => ['enabled' => false],
    'auth' => ['enabled' => false],
    'plugins' => ['enabled' => []],
];
PHP);
file_put_contents($configRoot . '/config/plugins/antispam.conf.php', <<<PHP
<?php
return ['min_fill_seconds' => 7, 'nested' => ['a' => 1]];
PHP);
mkdir($configRoot . '/content/pages', 0777, true);
mkdir($configRoot . '/app/Views/layouts', 0777, true);
mkdir($configRoot . '/app/Views/pages', 0777, true);
mkdir($configRoot . '/app/Views/errors', 0777, true);
file_put_contents($configRoot . '/config/routes.php', "<?php\nreturn [];\n");
file_put_contents($configRoot . '/app/Views/layouts/base.php', '<?= $content ?>');
file_put_contents($configRoot . '/app/Views/pages/page.php', 'page');
file_put_contents($configRoot . '/app/Views/errors/404.php', 'missing');
file_put_contents($configRoot . '/content/pages/home.md', "---\ntitle: Home\n---\n\nHome.\n");
$kernel = Kernel::boot($configRoot);
ok($kernel->config()->get('antispam.min_fill_seconds') === 7, 'plugin config file loads under the plugin section');
ok($kernel->config()->get('antispam.nested.a') === 1, 'plugin config file supports nested keys');
ok($kernel->config()->get('antispam.nonexistent', 'fallback') === 'fallback', 'absent plugin keys fall back to defaults');

// --- Plugin dependencies: requires.plugins resolution ----------------------

$depRoot = tempRoot('pk-plugin-dep-test');
mkdir($depRoot . '/config', 0777, true);
mkdir($depRoot . '/content/pages', 0777, true);
mkdir($depRoot . '/app/Views/layouts', 0777, true);
mkdir($depRoot . '/app/Views/pages', 0777, true);
mkdir($depRoot . '/app/Views/errors', 0777, true);
mkdir($depRoot . '/plugins/depbase', 0777, true);
mkdir($depRoot . '/plugins/depuser', 0777, true);
mkdir($depRoot . '/plugins/depbroken', 0777, true);
file_put_contents($depRoot . '/plugins/depbase/plugin.json', json_encode(['name' => 'depbase', 'requires' => []]));
file_put_contents($depRoot . '/plugins/depbase/bootstrap.php', "<?php\n// no-op fixture plugin\n");
// depuser hard-requires depbase but is the only one in plugins.enabled:
// the dependency must load automatically.
file_put_contents($depRoot . '/plugins/depuser/plugin.json', json_encode(['name' => 'depuser', 'requires' => ['plugins' => ['depbase']]]));
file_put_contents($depRoot . '/plugins/depuser/bootstrap.php', "<?php\n// no-op fixture plugin\n");
// depbroken requires a plugin that does not exist and must be skipped.
file_put_contents($depRoot . '/plugins/depbroken/plugin.json', json_encode(['name' => 'depbroken', 'requires' => ['plugins' => ['nonexistent']]]));
file_put_contents($depRoot . '/plugins/depbroken/bootstrap.php', "<?php\n// no-op fixture plugin\n");
file_put_contents($depRoot . '/config/pagekitchen.defaults.php', <<<PHP
<?php
return [
    'site' => ['name' => 'Fixture', 'slogan' => '', 'base_url' => 'http://localhost', 'language' => 'en'],
    'theme' => 'base',
    'routing' => ['mode' => 'query'],
    'database' => ['enabled' => false],
    'auth' => ['enabled' => false],
    'plugins' => ['enabled' => ['depuser', 'depbroken']],
];
PHP);
file_put_contents($depRoot . '/config/routes.php', "<?php\nreturn [];\n");
file_put_contents($depRoot . '/app/Views/layouts/base.php', '<?= $content ?>');
file_put_contents($depRoot . '/app/Views/pages/page.php', 'page');
file_put_contents($depRoot . '/app/Views/errors/404.php', 'missing');
file_put_contents($depRoot . '/content/pages/home.md', "---\ntitle: Home\n---\n\nHome.\n");
$depKernel = Kernel::boot($depRoot);
// Plugins load when the first request is handled, not at boot.
$depKernel->handle(new Request('GET', '/', [], [], []));
$loaded = array_keys($depKernel->plugins()->loaded());
ok(in_array('depuser', $loaded, true), 'dependent plugin loads');
ok(in_array('depbase', $loaded, true), 'hard dependency loads automatically without being enabled');
ok(!in_array('depbroken', $loaded, true), 'plugin with an unmet dependency is skipped');

PluginRouteRegistry::reset();

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
