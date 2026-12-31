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
use PageKitchen\Plugins\Antispam\Services\Challenge;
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

// The store bounds distinct source keys: a botnet rotating through thousands
// of addresses must not grow the file — and every locked mutation of it —
// linearly with attack volume. Volume still counts against the global cap.
$boundThrottle = new Throttle($root, ['rate_limit_per_ip' => 0, 'rate_limit_global' => 0, 'throttle_store' => 'data/bound-throttle.json'], static function () use (&$throttleClock): int {
    return $throttleClock;
});
for ($i = 0; $i < 4200; $i++) {
    $boundThrottle->checkAndRecord('10.9.' . intdiv($i, 256) . '.' . ($i % 256));
}
$state = json_decode((string)file_get_contents($root . '/data/bound-throttle.json'), true);
ok(count($state['ips']) <= 4096, 'throttle: distinct tracked IPs stay bounded under rotation');
ok(count($state['global']) === 4200, 'throttle: rotating volume still counts against the global budget');
// A source that earned its key before the bound keeps its accurate count.
$boundThrottle->checkAndRecord('10.9.0.0');
$state = json_decode((string)file_get_contents($root . '/data/bound-throttle.json'), true);
ok(count($state['ips']['10.9.0.0']) === 2, 'throttle: known sources keep counting past the bound');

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

// --- Captcha: verification with an injected transport, no network ---------

$captchaOn = new Captcha(
    ['provider' => 'turnstile', 'site_key' => 'site', 'secret_key' => 'secret'],
    static fn(string $url, array $fields): string => json_encode(['success' => true]));
ok($captchaOn->enabled(), 'captcha is enabled with provider and both keys');
ok($captchaOn->fieldName() === 'cf-turnstile-response', 'captcha exposes the provider response field');
ok($captchaOn->verify('token', '10.0.0.1'), 'captcha passes on a provider success');
ok(!$captchaOn->verify('', '10.0.0.1'), 'captcha rejects an empty response token');
$captchaFail = new Captcha(
    ['provider' => 'turnstile', 'site_key' => 'site', 'secret_key' => 'secret'],
    static fn(string $url, array $fields): string => json_encode(['success' => false]));
ok(!$captchaFail->verify('token', '10.0.0.1'), 'captcha rejects a provider failure');
$captchaBroken = new Captcha(
    ['provider' => 'turnstile', 'site_key' => 'site', 'secret_key' => 'secret'],
    static fn(string $url, array $fields): ?string => null);
ok(!$captchaBroken->verify('token', '10.0.0.1'), 'captcha fails closed on a transport error');
$captchaOff = new Captcha(['provider' => '', 'site_key' => '', 'secret_key' => '']);
ok(!$captchaOff->enabled(), 'captcha is disabled without a provider');
$captchaHalf = new Captcha(['provider' => 'turnstile', 'site_key' => 'site', 'secret_key' => '']);
ok(!$captchaHalf->enabled(), 'captcha stays disabled without both keys');

// --- Challenge: the self-hosted no-JavaScript captcha provider -------------

$_SESSION = [];
$challengeClock = 400000;
$challenge = new Challenge(new Session('pk_antispam_test'), 'form', static function () use (&$challengeClock): int {
    return $challengeClock;
}, true);
// Prime the challenge through the render path, then read the minted answer
// out of the session — tests must not guess what the image shows.
$html = $challenge->questionHtml();
ok(str_contains($html, 'data:image/png;base64,'), 'challenge renders an inline data-URI image when GD is present');
ok(!str_contains($html, '<script'), 'challenge markup carries no JavaScript at all');
$minted = $_SESSION['pagekitchen_antispam_challenge_form'] ?? [];
ok(($minted['kind'] ?? '') === 'image' && strlen((string)($minted['answer'] ?? '')) === 5, 'challenge mints a five-character image code');
ok((bool)preg_match('/^[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]+$/', (string)$minted['answer']), 'challenge code uses only unambiguous characters');
$answer = (string)$minted['answer'];

// Re-rendering must reuse the same challenge: refreshing the form must never
// invalidate the image the visitor is reading.
$again = $challenge->questionHtml();
ok(($_SESSION['pagekitchen_antispam_challenge_form']['answer'] ?? '') === $answer, 're-rendering reuses the active challenge');

ok(!$challenge->verify('wrong'), 'challenge rejects a wrong answer');
ok(!$challenge->verify(''), 'challenge rejects an empty answer');
ok(!$challenge->verify(null), 'challenge rejects a missing answer');
ok(($challenge->verify(strtolower($answer))), 'challenge accepts the correct answer case-insensitively');
ok(!isset($_SESSION['pagekitchen_antispam_challenge_form']), 'a passed challenge is consumed');
ok(!$challenge->verify($answer), 'a consumed challenge cannot be replayed');

// Expiry: an aged challenge fails and the next render mints a fresh one.
$challenge->questionHtml();
$expiredAnswer = (string)($_SESSION['pagekitchen_antispam_challenge_form']['answer'] ?? '');
$challengeClock += 1300;
ok(!$challenge->verify($expiredAnswer), 'an expired challenge never passes');

// The arithmetic fallback for hosts without GD: mints a question, verifies
// numerically, and never emits image markup.
$_SESSION = [];
$textChallenge = new Challenge(new Session('pk_antispam_test'), 'form', static function () use (&$challengeClock): int {
    return $challengeClock;
}, false);
$textHtml = $textChallenge->questionHtml();
ok(str_contains($textHtml, 'What is'), 'arithmetic fallback renders a plain-text question when GD is missing');
ok(!str_contains($textHtml, 'data:image'), 'arithmetic fallback renders no image');
$textMinted = $_SESSION['pagekitchen_antispam_challenge_form'] ?? [];
ok(($textMinted['kind'] ?? '') === 'arithmetic', 'arithmetic fallback mints an arithmetic challenge');
ok($textChallenge->verify((string)$textMinted['answer']), 'arithmetic challenge accepts the correct sum');
$_SESSION = [];

// Surface independence: consuming the login challenge must not kill the
// challenge a form tab still displays, and the two mint independently.
$_SESSION = [];
$formChallenge = new Challenge(new Session('pk_antispam_test'), 'form', static function () use (&$challengeClock): int {
    return $challengeClock;
}, true);
$loginChallenge = new Challenge(new Session('pk_antispam_test'), 'login', static function () use (&$challengeClock): int {
    return $challengeClock;
}, true);
$formChallenge->questionHtml();
$loginChallenge->questionHtml();
$formAnswer = (string)($_SESSION['pagekitchen_antispam_challenge_form']['answer'] ?? '');
$loginAnswer = (string)($_SESSION['pagekitchen_antispam_challenge_login']['answer'] ?? '');
ok($formAnswer !== '' && $loginAnswer !== '', 'form and login surfaces mint independent challenges');
ok($loginChallenge->verify($loginAnswer), 'login surface verifies its own challenge');
ok(isset($_SESSION['pagekitchen_antispam_challenge_form']), 'consuming the login challenge leaves the form challenge alive');
ok($formChallenge->verify($formAnswer), 'the form challenge still verifies after the login consumption');
$_SESSION = [];

// The Captcha service integration: the challenge provider needs no keys,
// verifies locally, and advertises no CSP domains or external script.
$challengeCaptcha = new Captcha(['provider' => 'challenge', 'site_key' => '', 'secret_key' => ''], null, new Session('pk_antispam_test'));
ok($challengeCaptcha->enabled(), 'challenge provider is enabled by name alone, without keys');
ok($challengeCaptcha->cspDomains() === [], 'challenge provider widens no CSP domains');
ok($challengeCaptcha->fieldName() === 'pk-challenge-response', 'challenge provider exposes its input field name');
$widget = $challengeCaptcha->widgetHtml();
ok(!str_contains($widget, '<script') && str_contains($widget, 'name="pk-challenge-response"'), 'challenge widget renders no script and the answer input');
$mintedAnswer = (string)($_SESSION['pagekitchen_antispam_challenge_form']['answer'] ?? '');
ok($challengeCaptcha->verify($mintedAnswer), 'captcha service verifies the challenge locally');
ok(!$challengeCaptcha->verify($mintedAnswer), 'captcha service cannot replay the consumed challenge');
$_SESSION = [];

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

// --- Login captcha adapters: the auth plugin's hooks -----------------------

// The adapters answer through the documented filters only. Verification of
// the network round trip itself lives in the Captcha unit tests above with
// an injected transport; here a missing token exercises the fail-closed
// branch, which returns before any transport call.
$loginCaptchaRoot = tempRoot('pk-login-captcha-test');
mkdir($loginCaptchaRoot . '/config/plugins', 0777, true);
mkdir($loginCaptchaRoot . '/content/pages', 0777, true);
mkdir($loginCaptchaRoot . '/app/Views/layouts', 0777, true);
mkdir($loginCaptchaRoot . '/app/Views/pages', 0777, true);
mkdir($loginCaptchaRoot . '/app/Views/errors', 0777, true);
mkdir($loginCaptchaRoot . '/plugins', 0777, true);
symlink(dirname(__DIR__, 3) . '/plugins/antispam', $loginCaptchaRoot . '/plugins/antispam');
file_put_contents($loginCaptchaRoot . '/config/pagekitchen.defaults.php', <<<PHP
<?php
return [
    'site' => ['name' => 'Fixture', 'slogan' => '', 'base_url' => 'http://localhost', 'language' => 'en'],
    'theme' => 'base',
    'routing' => ['mode' => 'query'],
    'database' => ['enabled' => false],
    'auth' => ['enabled' => false],
    'plugins' => ['enabled' => ['antispam']],
];
PHP);
file_put_contents($loginCaptchaRoot . '/config/plugins/antispam.conf.php', <<<PHP
<?php
return ['login_captcha' => ['provider' => 'turnstile', 'site_key' => 'site-key', 'secret_key' => 'secret-key']];
PHP);
file_put_contents($loginCaptchaRoot . '/config/routes.php', "<?php\nreturn [];\n");
file_put_contents($loginCaptchaRoot . '/app/Views/layouts/base.php', '<?= $content ?>');
file_put_contents($loginCaptchaRoot . '/app/Views/pages/page.php', 'page');
file_put_contents($loginCaptchaRoot . '/app/Views/errors/404.php', 'missing');
file_put_contents($loginCaptchaRoot . '/content/pages/home.md', "---\ntitle: Home\n---\n\nHome.\n");
$loginCaptchaKernel = Kernel::boot($loginCaptchaRoot);
$loginCaptchaKernel->handle(new Request('GET', '/', [], [], []));

$widget = pk_apply_filter('auth.login.captcha_widget', '', ['kernel' => $loginCaptchaKernel]);
ok(str_contains($widget, 'cf-turnstile') && str_contains($widget, 'site-key') && str_contains($widget, 'api.js'),
    'login captcha widget renders the provider script and div when captcha is enabled');

$verdict = pk_apply_filter('auth.login.captcha_verify', null, [
    'kernel' => $loginCaptchaKernel,
    'post' => [],
    'ip' => '10.9.9.9',
]);
ok($verdict === false, 'enabled captcha makes the login verify adapter a real provider that fails a missing token closed');

// Without keys the plugin is not a provider at all: both filters pass their
// values through untouched, which is what keeps the requirement inert.
$noKeysRoot = tempRoot('pk-login-captcha-nokeys');
mkdir($noKeysRoot . '/config/plugins', 0777, true);
mkdir($noKeysRoot . '/content/pages', 0777, true);
mkdir($noKeysRoot . '/app/Views/layouts', 0777, true);
mkdir($noKeysRoot . '/app/Views/pages', 0777, true);
mkdir($noKeysRoot . '/app/Views/errors', 0777, true);
mkdir($noKeysRoot . '/plugins', 0777, true);
symlink(dirname(__DIR__, 3) . '/plugins/antispam', $noKeysRoot . '/plugins/antispam');
file_put_contents($noKeysRoot . '/config/pagekitchen.defaults.php', <<<PHP
<?php
return [
    'site' => ['name' => 'Fixture', 'slogan' => '', 'base_url' => 'http://localhost', 'language' => 'en'],
    'theme' => 'base',
    'routing' => ['mode' => 'query'],
    'database' => ['enabled' => false],
    'auth' => ['enabled' => false],
    'plugins' => ['enabled' => ['antispam']],
];
PHP);
file_put_contents($noKeysRoot . '/config/plugins/antispam.conf.php', "<?php\nreturn [];\n");
file_put_contents($noKeysRoot . '/config/routes.php', "<?php\nreturn [];\n");
file_put_contents($noKeysRoot . '/app/Views/layouts/base.php', '<?= $content ?>');
file_put_contents($noKeysRoot . '/app/Views/pages/page.php', 'page');
file_put_contents($noKeysRoot . '/app/Views/errors/404.php', 'missing');
file_put_contents($noKeysRoot . '/content/pages/home.md', "---\ntitle: Home\n---\n\nHome.\n");
$noKeysKernel = Kernel::boot($noKeysRoot);
$noKeysKernel->handle(new Request('GET', '/', [], [], []));

$widget = pk_apply_filter('auth.login.captcha_widget', '', ['kernel' => $noKeysKernel]);
ok($widget === '', 'login captcha widget stays empty when captcha is not configured');
$verdict = pk_apply_filter('auth.login.captcha_verify', null, [
    'kernel' => $noKeysKernel,
    'post' => [],
    'ip' => '10.9.9.9',
]);
ok($verdict === null, 'unconfigured captcha passes the verify verdict through so the requirement stays inert');

// --- Surface separation: forms captcha and login captcha are independent ---

// A kernel with only the forms surface configured must not answer the login
// hooks at all — the inert passthrough is what keeps surfaces independent.
$formsOnlyRoot = tempRoot('pk-captcha-forms-only');
mkdir($formsOnlyRoot . '/config/plugins', 0777, true);
mkdir($formsOnlyRoot . '/content/pages', 0777, true);
mkdir($formsOnlyRoot . '/app/Views/layouts', 0777, true);
mkdir($formsOnlyRoot . '/app/Views/pages', 0777, true);
mkdir($formsOnlyRoot . '/app/Views/errors', 0777, true);
mkdir($formsOnlyRoot . '/plugins', 0777, true);
symlink(dirname(__DIR__, 3) . '/plugins/antispam', $formsOnlyRoot . '/plugins/antispam');
file_put_contents($formsOnlyRoot . '/config/pagekitchen.defaults.php', <<<PHP
<?php
return [
    'site' => ['name' => 'Fixture', 'slogan' => '', 'base_url' => 'http://localhost', 'language' => 'en'],
    'theme' => 'base',
    'routing' => ['mode' => 'query'],
    'database' => ['enabled' => false],
    'auth' => ['enabled' => false],
    'plugins' => ['enabled' => ['antispam']],
];
PHP);
file_put_contents($formsOnlyRoot . '/config/plugins/antispam.conf.php', <<<PHP
<?php
return ['captcha' => ['provider' => 'turnstile', 'site_key' => 'site-key', 'secret_key' => 'secret-key']];
PHP);
file_put_contents($formsOnlyRoot . '/config/routes.php', "<?php\nreturn [];\n");
file_put_contents($formsOnlyRoot . '/app/Views/layouts/base.php', '<?= $content ?>');
file_put_contents($formsOnlyRoot . '/app/Views/pages/page.php', 'page');
file_put_contents($formsOnlyRoot . '/app/Views/errors/404.php', 'missing');
file_put_contents($formsOnlyRoot . '/content/pages/home.md', "---\ntitle: Home\n---\n\nHome.\n");
$formsOnlyKernel = Kernel::boot($formsOnlyRoot);
$formsOnlyKernel->handle(new Request('GET', '/', [], [], []));

$widget = pk_apply_filter('auth.login.captcha_widget', '', ['kernel' => $formsOnlyKernel]);
ok($widget === '', 'forms-only captcha never renders on the login surface');
$verdict = pk_apply_filter('auth.login.captcha_verify', null, [
    'kernel' => $formsOnlyKernel,
    'post' => [],
    'ip' => '10.9.9.9',
]);
ok($verdict === null, 'forms-only captcha leaves the login verify verdict inert');

// The mirror: a kernel with only the login surface configured renders no
// captcha in the forms pipeline output.
$pipeline = new Pipeline($root, [
    'min_fill_seconds' => 0,
    'rate_limit_per_ip' => 0,
    'rate_limit_global' => 0,
    'login_captcha' => ['provider' => 'turnstile', 'site_key' => 'site', 'secret_key' => 'secret'],
], new Session('pk_antispam_test'));
ok(!str_contains($pipeline->formFields(), 'cf-turnstile'), 'login-only captcha never renders on the forms surface');
ok(!$pipeline->captcha()->enabled(), 'login-only captcha leaves the forms captcha disabled');
ok($pipeline->loginCaptcha()->enabled(), 'the login surface answers from its own section');

// The content security policy widens for whichever surface is active. The
// forms-only kernel carries turnstile for forms: the login page still gets
// the widened policy because the policy is global, and that is fine — the
// widening is exactly the configured provider's domains either way.
$headers = pk_apply_filter('security.headers', ['Content-Security-Policy' => "default-src 'self'; script-src 'self'"], ['kernel' => $formsOnlyKernel]);
ok(str_contains($headers['Content-Security-Policy'] ?? '', 'challenges.cloudflare.com'), 'CSP widens for the forms surface provider');
$bareHeaders = pk_apply_filter('security.headers', ['Content-Security-Policy' => "default-src 'self'; script-src 'self'"], ['kernel' => $noKeysKernel]);
ok(!str_contains($bareHeaders['Content-Security-Policy'] ?? '', 'cloudflare'), 'CSP stays untouched when no surface configures captcha');

PluginRouteRegistry::reset();

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
