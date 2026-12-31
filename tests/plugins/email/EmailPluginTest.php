<?php
declare(strict_types=1);

/**
 * Email plugin tests.
 *
 * Covers the neutral contract end to end: template rendering with escaping
 * asymmetry, the mail/file transports, spool backoff and dead-lettering, the
 * claim discipline that prevents double delivery, the email.send filter
 * contract through a real kernel, and the path confinement that keeps private
 * message content out of the document root.
 *
 * Run: php tests/plugins/email/EmailPluginTest.php
 */

session_start();

require_once dirname(__DIR__, 3) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/test-support.php';

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Request;
use PageKitchen\Plugins\Email\Services\EmailException;
use PageKitchen\Plugins\Email\Services\EmailPaths;
use PageKitchen\Plugins\Email\Services\Mailer;
use PageKitchen\Plugins\Email\Services\Spool;
use PageKitchen\Plugins\Email\Services\Templates;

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

function emailTestRoot(): string
{
    $root = sys_get_temp_dir() . '/pk-email-test-' . getmypid() . '-' . uniqid();
    pk_test_register_cleanup($root);
    mkdir($root . '/data', 0777, true);
    return $root;
}

// --- Templates: substitution, conditionals, escaping asymmetry -------------

$templates = new Templates();
$mailerProbe = Mailer::fromConfig(emailTestRoot(), ['transport' => 'file']);
$inventory = [$mailerProbe->defaultTemplateDir()];

$rendered = $templates->render('password-reset', [
    'user_name' => 'Ada',
    'site_name' => 'Fixture',
    'reset_url' => 'https://fixture.test/reset?t=abc',
    'expires_hours' => '2',
], $inventory);
ok(str_contains($rendered['text'], 'Hello Ada'), 'template substitutes scalar variables');
ok(str_contains($rendered['text'], 'https://fixture.test/reset?t=abc'), 'template substitutes the action URL');
ok(is_string($rendered['html']), 'html template pair renders alongside text');

$conditional = $templates->render('password-reset', [
    'user_name' => 'A', 'site_name' => 'S', 'reset_url' => 'https://x', 'expires_hours' => '2',
], $inventory);
ok(!str_contains($conditional['text'], '{{'), 'no placeholder survives a fully populated render');

$missingVar = $templates->render('security-notice', [
    'user_name' => 'A', 'site_name' => 'S', 'notice_text' => 'Sign-in', 'event_time' => 'now',
], $inventory);
ok(!str_contains($missingVar['text'], 'Address:'), 'conditional block collapses when its variable is absent');
$withIp = $templates->render('security-notice', [
    'user_name' => 'A', 'site_name' => 'S', 'notice_text' => 'Sign-in', 'event_time' => 'now', 'event_ip' => '192.0.2.8',
], $inventory);
ok(str_contains($withIp['text'], 'Address: 192.0.2.8'), 'conditional block renders when its variable is present');

// The escaping asymmetry is the security property: user-controlled values
// flow through these templates, and HTML markup in them must become inert
// text in the rich part while staying verbatim in the plain part.
$evil = $templates->render('registration-welcome', [
    'user_name' => '<script>alert(1)</script>', 'site_name' => 'S',
], $inventory);
ok(str_contains($evil['text'], '<script>alert(1)</script>'), 'text part substitutes raw');
ok(str_contains($evil['html'], '&lt;script&gt;'), 'html part escapes substituted values');
ok(!str_contains($evil['html'], '<script>alert'), 'no executable markup reaches the html part');

// Collapsed conditionals must not leave blank-line artifacts in the output.
$sparse = $templates->render('registration-welcome', ['user_name' => 'A', 'site_name' => 'S'], $inventory);
ok(!preg_match('/\n{3,}/', $sparse['text']), 'collapsed conditionals leave no blank-line runs');
ok(str_contains($sparse['text'], 'created.'), 'sparse render keeps the unconditional content');

// Substitution never re-scans replaced content: a user-controlled value
// carrying another placeholder's literal text must stay inert text, not
// expand the second variable.
$injection = $templates->render('security-notice', [
    'user_name' => '{{notice_text}}',
    'site_name' => 'S',
    'notice_text' => 'SECRET-EVENT',
    'event_time' => 'now',
], $inventory);
ok(substr_count($injection['text'], 'SECRET-EVENT') === 1, 'user values cannot re-expand other placeholders');
ok(str_contains($injection['text'], 'Hello {{notice_text}}'), 'placeholder-shaped user input renders verbatim');

// Raw-output restore must not be collideable: user input spelling a
// predictable token with literal null bytes would otherwise drag trusted raw
// markup into a position meant for escaped content.
$collisionRoot = emailTestRoot();
mkdir($collisionRoot . '/tpl2', 0777, true);
file_put_contents($collisionRoot . '/tpl2/collision.txt', 'plain {{user}}');
file_put_contents($collisionRoot . '/tpl2/collision.html', '<div>{{{markup}}} {{user}}</div>');
$collision = $templates->render('collision', ['user' => "\x00RAW0\x00", 'markup' => '<b>trusted</b>'], [$collisionRoot . '/tpl2']);
ok(substr_count($collision['html'], '<b>trusted</b>') === 1, 'crafted token input cannot duplicate raw markup');

// Template names are file stems, never paths.
try {
    $templates->render('../contact-notification', [], $inventory);
    ok(false, 'path traversal in template names is refused');
} catch (EmailException) {
    ok(true, 'path traversal in template names is refused');
}
try {
    $templates->render('no-such-template', [], $inventory);
    ok(false, 'missing templates fail loudly');
} catch (EmailException) {
    ok(true, 'missing templates fail loudly');
}

// Sender-supplied directories win over the default inventory.
$root = emailTestRoot();
mkdir($root . '/tpl', 0777, true);
file_put_contents($root . '/tpl/password-reset.txt', 'custom {{user_name}}');
$custom = $templates->render('password-reset', ['user_name' => 'x'], [$root . '/tpl', ...$inventory]);
ok(str_contains($custom['text'], 'custom x'), 'sender template directory wins over the inventory');
ok($custom['html'] === null, 'a text-only template pair carries no html part');

// --- Spool: enqueue, backoff, drain, dead-letter, claiming ------------------

$root = emailTestRoot();
$now = 1000000;
$spool = new Spool($root, ['spool_dir' => 'data/spool'], function () use (&$now) { return $now; });
$id = $spool->enqueue(['to' => 'u@x.test', 'subject' => 'Hi', 'headers' => ['A: b'], 'body' => 'body', 'template' => 't']);
ok(is_file($root . '/data/spool/' . $id . '.json'), 'enqueue writes one spool entry');
$entry = json_decode((string)file_get_contents($root . '/data/spool/' . $id . '.json'), true);
ok($entry['next_retry'] > $now, 'first retry waits one backoff interval');

// Not yet due: drain leaves it alone.
$result = $spool->drain(fn() => true);
ok($result['sent'] === 0, 'drain skips entries whose backoff has not elapsed');

// Due and transport succeeds: entry removed.
$now += 3600;
$result = $spool->drain(fn() => true);
ok($result['sent'] === 1, 'due entry retries through the transport');
ok(!is_file($root . '/data/spool/' . $id . '.json'), 'successful retry removes the entry');

// Failing transport defers with growing backoff and preserves the entry.
$spool2 = new Spool($root, ['spool_dir' => 'data/spool2', 'retry_base_seconds' => 60], function () use (&$now) { return $now; });
$id2 = $spool2->enqueue(['to' => 'u@x.test', 'subject' => 'Hi', 'headers' => [], 'body' => 'b']);
$now += 3600;
$result = $spool2->drain(fn() => false);
$entry = json_decode((string)file_get_contents($root . '/data/spool2/' . $id2 . '.json'), true);
ok($result['deferred'] === 1, 'failed retry defers the entry');
ok((int)$entry['attempts'] === 1, 'attempt count increments');
// attempts is now 1, so the next backoff step is the base interval again —
// the growth shows on the second failure.
$firstGap = (int)$entry['next_retry'] - $now;
$now += $firstGap;
$spool2->drain(fn() => false);
$entry = json_decode((string)file_get_contents($root . '/data/spool2/' . $id2 . '.json'), true);
$secondGap = (int)$entry['next_retry'] - $now;
ok($secondGap > $firstGap, 'backoff grows exponentially across failures');

// Dead-lettering: at the attempt cap the entry moves aside for the operator.
$spool3 = new Spool($root, ['spool_dir' => 'data/spool3', 'retry_attempts' => 2], function () use (&$now) { return $now; });
$id3 = $spool3->enqueue(['to' => 'u@x.test', 'subject' => 'Hi', 'headers' => [], 'body' => 'b']);
$now += 3600;
$spool3->drain(fn() => false);
$now += 3600;
$result = $spool3->drain(fn() => false);
ok($result['dead'] === 1, 'exhausted entries dead-letter');
ok(is_file($root . '/data/spool3/dead/' . $id3 . '.json'), 'dead-lettered entry is preserved for the operator');
ok(!is_file($root . '/data/spool3/' . $id3 . '.json'), 'dead-lettered entry leaves the pending queue');

// Claim discipline: a claimed entry cannot be picked up by a second drain.
$spool4 = new Spool($root, ['spool_dir' => 'data/spool4'], function () use (&$now) { return $now; });
$id4 = $spool4->enqueue(['to' => 'u@x.test', 'subject' => 'Hi', 'headers' => [], 'body' => 'b']);
$now += 3600;
rename($root . '/data/spool4/' . $id4 . '.json', $root . '/data/spool4/' . $id4 . '.json.claim');
$result = $spool4->drain(fn() => true);
ok($result['sent'] === 0, 'a claimed entry is invisible to concurrent drains');
unlink($root . '/data/spool4/' . $id4 . '.json.claim');

// Stale claims return to the queue: a worker killed mid-processing must not
// strand mail in invisible limbo. Fresh claims stay claimed — reclaiming a
// live worker's entry would duplicate a delivery.
$spool5 = new Spool($root, ['spool_dir' => 'data/spool5'], function () use (&$now) { return $now; });
$id5 = $spool5->enqueue(['to' => 'u@x.test', 'subject' => 'Hi', 'headers' => [], 'body' => 'b']);
$now += 3600;
rename($root . '/data/spool5/' . $id5 . '.json', $root . '/data/spool5/' . $id5 . '.json.claim');
touch($root . '/data/spool5/' . $id5 . '.json.claim', $now - 601);
$result = $spool5->drain(fn() => true);
ok($result['sent'] === 1, 'stale claims are reclaimed and delivered');
$spool6 = new Spool($root, ['spool_dir' => 'data/spool6'], function () use (&$now) { return $now; });
$id6 = $spool6->enqueue(['to' => 'u@x.test', 'subject' => 'Hi', 'headers' => [], 'body' => 'b']);
$now += 3600;
rename($root . '/data/spool6/' . $id6 . '.json', $root . '/data/spool6/' . $id6 . '.json.claim');
touch($root . '/data/spool6/' . $id6 . '.json.claim', $now - 60);
$result = $spool6->drain(fn() => true);
ok($result['sent'] === 0, 'fresh claims stay claimed for the live worker');
unlink($root . '/data/spool6/' . $id6 . '.json.claim');

// The stats read API reports pending and dead entries for a future admin.
$stats = $spool3->stats();
ok($stats['dead_count'] === 1, 'stats report dead letters');
ok($stats['dead'][0]['to'] === 'u@x.test', 'stats carry the recipient for operator review');

// A corrupt entry can never become deliverable: it dead-letters at once so
// the queue does not re-read it forever, and the operator sees it in stats.
// Valid entries behind it still deliver — one poison pill must not stall mail.
$spool7 = new Spool($root, ['spool_dir' => 'data/spool7'], function () use (&$now) { return $now; });
$id7 = $spool7->enqueue(['to' => 'u@x.test', 'subject' => 'Hi', 'headers' => [], 'body' => 'b']);
file_put_contents($root . '/data/spool7/00000000-000000-corrupt.json', "{not valid json");
$now += 3600;
$result = $spool7->drain(fn() => true);
ok($result['sent'] === 1, 'valid entries deliver past a corrupt neighbor');
ok($result['dead'] === 1, 'corrupt entries dead-letter immediately');
ok(is_file($root . '/data/spool7/dead/corrupt-00000000-000000-corrupt.json'), 'corrupt entry is preserved as evidence in dead/');
ok(!is_file($root . '/data/spool7/00000000-000000-corrupt.json'), 'corrupt entry leaves the pending queue');
$stats = $spool7->stats();
$corruptSeen = false;
foreach ($stats['dead'] as $deadEntry) {
    if (($deadEntry['corrupt'] ?? false) === true) {
        $corruptSeen = true;
    }
}
ok($corruptSeen, 'stats surface corrupt dead letters instead of hiding them');

// --- Mailer: envelope construction, transports, spool integration -----------

// A text-only template takes the single-part plain path, which must still be
// valid MIME: explicit transfer encoding, no raw 8bit bytes, CRLF lines.
// Contact notifications are exactly this shape, often with non-ASCII names.
$root = emailTestRoot();
mkdir($root . '/tpl', 0777, true);
file_put_contents($root . '/tpl/plain-only.txt', "Hallo {{name}}\n\nSecond line here.\n");
$plainMailer = Mailer::fromConfig($root, ['transport' => 'file', 'from' => 'no-reply@fixture.test']);
$plainMailer->send(['to' => 'u@x.test', 'subject' => 's', 'template' => 'plain-only', 'templates_dirs' => [$root . '/tpl'], 'variables' => ['name' => 'Åsa Wärm']]);
$rawPlain = (string)file_get_contents(glob($root . '/data/email-outbox/*.eml')[0]);
ok(str_contains($rawPlain, 'Content-Transfer-Encoding: quoted-printable'), 'single-part plain mail declares its encoding');
ok(preg_match('/[^\x00-\x7F]/', $rawPlain) !== 1, 'single-part plain mail carries no raw 8bit bytes');
ok(preg_match('/[^\r]\n/', $rawPlain) !== 1, 'single-part plain mail uses CRLF line endings');
$plainBody = quoted_printable_decode(substr($rawPlain, strpos($rawPlain, "\r\n\r\n") + 4));
ok(str_contains($plainBody, 'Åsa Wärm'), 'single-part plain content round-trips');

// File transport produces a complete RFC-shaped message.
$root = emailTestRoot();
$mailer = Mailer::fromConfig($root, ['transport' => 'file', 'from' => 'no-reply@fixture.test', 'site_name' => 'Fixture']);
$result = $mailer->send([
    'to' => 'user@example.test',
    'subject' => 'Welcome aboard',
    'template' => 'registration-welcome',
    'variables' => ['user_name' => 'Ada', 'site_name' => 'Fixture', 'login_url' => 'https://fixture.test/login'],
]);
ok($result['sent'] === true, 'file transport reports success');
ok($result['status'] === 'sent', 'successful delivery carries the sent status');
$outbox = glob($root . '/data/email-outbox/*.eml') ?: [];
ok(count($outbox) === 1, 'file transport writes one message');
$message = (string)file_get_contents($outbox[0]);
ok(str_contains($message, 'To: user@example.test'), 'envelope carries the recipient');
ok(str_contains($message, 'From: Fixture <no-reply@fixture.test>'), 'envelope carries the sender with display name');
ok(str_contains($message, 'X-Auto-Response-Suppress: All'), 'envelope suppresses machine responses');
ok(str_contains($message, 'Content-Transfer-Encoding: quoted-printable'), 'parts encode as quoted-printable');
ok(preg_match('/^Message-ID: <[^>]+>/m', $message) === 1, 'envelope carries a Message-ID');
ok(preg_match('/^Date: /m', $message) === 1, 'envelope carries a Date header');
ok(str_contains($message, 'multipart/alternative'), 'paired template sends multipart');
ok(str_contains($message, 'automated message from'), 'html part renders inside the transactional layout');
ok(str_contains($message, 'text/plain'), 'multipart carries the plain-text part');

// Sender-supplied headers extend but never duplicate the structural set,
// and header names are case-insensitive on the wire.
$hdrRoot = emailTestRoot();
$hdrMailer = Mailer::fromConfig($hdrRoot, ['transport' => 'file', 'from' => 'n@x.test']);
$hdrMailer->send([
    'to' => 'a@b.test', 'subject' => 'x', 'template' => 'password-reset',
    'variables' => ['user_name' => 'a', 'site_name' => 's', 'reset_url' => 'https://x', 'expires_hours' => '2'],
    'headers' => ['message-id' => 'evil-inject', 'X-Custom' => 'kept', "X-Bad\nName" => 'dropped'],
]);
$hdrMessage = (string)file_get_contents(glob($hdrRoot . '/data/email-outbox/*.eml')[0]);
ok(substr_count(strtolower($hdrMessage), 'message-id:') === 1, 'structural headers cannot be duplicated by case variation');
ok(!str_contains($hdrMessage, 'evil-inject'), 'overriding header values are dropped');
ok(str_contains($hdrMessage, 'X-Custom: kept'), 'legitimate custom headers survive');
ok(!str_contains($hdrMessage, 'X-Bad'), 'malformed header names are dropped');

// CR/LF in the display-name source cannot inject headers: config and spec
// values are input like any other, even when the operator is the usual writer.
$crlfRoot = emailTestRoot();
$crlfMailer = Mailer::fromConfig($crlfRoot, ['transport' => 'file', 'from' => 'n@x.test', 'site_name' => "Good\r\nX-Injected: yes"]);
$crlfMailer->send(['to' => 'a@b.test', 'subject' => 'x', 'template' => 'password-reset', 'variables' => ['user_name' => 'a', 'site_name' => 's', 'reset_url' => 'https://x', 'expires_hours' => '2']]);
// The header path is incidentally safe here — RFC 2047 encoding base64s
// control characters — but the body would carry raw line breaks that corrupt
// the MIME framing, and incidental safety is not a boundary. The honest pin
// is flattening at the source, verified over the whole message.
$crlfMessage = (string)file_get_contents(glob($crlfRoot . '/data/email-outbox/*.eml')[0]);
ok(!str_contains($crlfMessage, "Good\r\n"), 'the display name source is flattened everywhere');

// A text-only template pair sends plain text without pretending rich content.
// Fresh root: the assertion must not depend on the order glob returns when
// several messages share an outbox.
$plainRoot = emailTestRoot();
mkdir($plainRoot . '/tpl', 0777, true);
file_put_contents($plainRoot . '/tpl/plain-note.txt', 'plain only for {{user_name}}');
$plainMailer = Mailer::fromConfig($plainRoot, ['transport' => 'file', 'from' => 'n@x.test']);
$plainMailer->send([
    'to' => 'user@example.test',
    'subject' => 'Plain',
    'template' => 'plain-note',
    'templates_dirs' => [$plainRoot . '/tpl'],
    'variables' => ['user_name' => 'Ada'],
]);
$outbox = glob($plainRoot . '/data/email-outbox/*.eml') ?: [];
$plain = (string)file_get_contents($outbox[0]);
ok(str_contains($plain, 'Content-Type: text/plain'), 'text-only template sends as plain text');
ok(!str_contains($plain, 'multipart'), 'text-only template sends no multipart framing');

// Input validation failures never reach the transport or the spool.
$calls = 0;
$probe = Mailer::fromConfig(emailTestRoot(), ['transport' => 'mail', 'spool_dir' => 'data/sp'], function () use (&$calls) { $calls++; return true; });
$result = $probe->send(['to' => 'not-an-email', 'subject' => 'x', 'template' => 'password-reset', 'variables' => []]);
ok($result['sent'] === false && $calls === 0, 'invalid recipient never reaches the transport');
$result = $probe->send(['to' => "a@b.test\r\nBcc: evil@test", 'subject' => 'x', 'template' => 'password-reset', 'variables' => []]);
ok($result['sent'] === false && $calls === 0, 'CRLF recipient never reaches the transport');
$result = $probe->send(['to' => 'a@b.test', 'subject' => "x\ny", 'template' => 'password-reset', 'variables' => []]);
ok($result['sent'] === false && $calls === 0, 'multiline subject never reaches the transport');
$result = $probe->send(['to' => 'a@b.test', 'subject' => 'x', 'template' => 'missing-template', 'variables' => []]);
ok($result['status'] === 'failed' && $calls === 0, 'missing template fails without transport or spool');

// A failing transport spools the rendered envelope and reports honestly.
$failRoot = emailTestRoot();
$failMailer = Mailer::fromConfig($failRoot, ['transport' => 'mail', 'spool_dir' => 'data/spool'], fn() => false);
$result = $failMailer->send([
    'to' => 'user@example.test', 'subject' => 'Hi', 'template' => 'security-notice',
    'variables' => ['user_name' => 'A', 'site_name' => 'S', 'notice_text' => 'Sign-in', 'event_time' => 'now'],
]);
ok($result['status'] === 'spooled', 'transport failure with spool reports the spooled status');
ok(count(glob($failRoot . '/data/spool/*.json') ?: []) === 1, 'transport failure enqueues the rendered envelope');
$spooledEntry = json_decode((string)file_get_contents(glob($failRoot . '/data/spool/*.json')[0]), true);
ok(str_contains($spooledEntry['body'], 'Sign-in'), 'spool carries the rendered body, not a template reference');

// The drain path delivers through the live transport and reports the outcome.
$delivered = 0;
$retryMailer = Mailer::fromConfig($failRoot, ['transport' => 'mail', 'spool_dir' => 'data/spool'], function () use (&$delivered) { $delivered++; return true; });
foreach (glob($failRoot . '/data/spool/*.json') as $file) {
    $e = json_decode((string)file_get_contents($file), true);
    $e['next_retry'] = 0;
    file_put_contents($file, json_encode($e));
}
$result = $retryMailer->drainSpool();
ok($result['sent'] === 1 && $delivered === 1, 'spool drain retries through the live transport');

// A caller forgetting a variable must never ship mail with raw placeholders:
// the recipient cannot act on instructions to open a literal '{{reset_url}}',
// and the operator never finds out. Failed loudly, before transport or spool.
$phRoot = emailTestRoot();
$phCalls = 0;
$phMailer = Mailer::fromConfig($phRoot, ['transport' => 'mail', 'spool_dir' => 'data/spool'], function () use (&$phCalls) { $phCalls++; return true; });
$result = $phMailer->send(['to' => 'a@b.test', 'subject' => 'x', 'template' => 'password-reset', 'variables' => ['user_name' => 'a', 'site_name' => 's', 'expires_hours' => '2']]);
ok($result['status'] === 'failed', 'unfilled placeholders fail the send');
ok(str_contains((string)$result['error'], 'reset_url'), 'the error names the missing variable');
ok($phCalls === 0, 'placeholder-broken mail never reaches the transport');
ok(count(glob($phRoot . '/data/spool/*.json') ?: []) === 0, 'caller bugs are never spooled');
// No false positive: optional variables inside collapsed conditionals are
// absent by design, not forgotten.
$result = $phMailer->send(['to' => 'a@b.test', 'subject' => 'x', 'template' => 'security-notice', 'variables' => ['user_name' => 'a', 'site_name' => 's', 'notice_text' => 'Sign-in', 'event_time' => 'now']]);
ok($result['status'] === 'sent', 'collapsed optional blocks do not trip the gate');
// The harder residue case: the verification guard is present so the block
// renders, but a variable used only inside it is missing — broken mail all
// the same.
$result = $phMailer->send(['to' => 'a@b.test', 'subject' => 'x', 'template' => 'registration-welcome', 'variables' => ['user_name' => 'a', 'site_name' => 's', 'verification_url' => 'https://x']]);
ok($result['status'] === 'failed', 'rendered-block residue fails the send');
// Same case with the inner variable provided delivers cleanly.
$result = $phMailer->send(['to' => 'a@b.test', 'subject' => 'x', 'template' => 'registration-welcome', 'variables' => ['user_name' => 'a', 'site_name' => 's', 'verification_url' => 'https://x', 'expires_hours' => '24']]);
ok($result['status'] === 'sent', 'fully populated conditional blocks deliver');

// And no false positive when user content itself contains brace text: the
// check reads the template, never the output, so provenance is unambiguous.
// And no false positive from triple-brace raw output either.
mkdir($phRoot . '/tpl', 0777, true);
file_put_contents($phRoot . '/tpl/note.txt', 'User wrote: {{message}}');
$result = $phMailer->send(['to' => 'a@b.test', 'subject' => 'x', 'template' => 'note', 'templates_dirs' => [$phRoot . '/tpl'], 'variables' => ['message' => 'try typing {{message}} literally']]);
ok($result['status'] === 'sent', 'brace text inside user content is not a missing variable');
file_put_contents($phRoot . '/tpl/raw-note.txt', 'html: {{{markup}}} end');
$result = $phMailer->send(['to' => 'a@b.test', 'subject' => 'x', 'template' => 'raw-note', 'templates_dirs' => [$phRoot . '/tpl'], 'variables' => ['markup' => '<b>x</b>']]);
ok($result['status'] === 'sent', 'resolved raw variables do not trip the gate');

// A non-scalar variable is a missing variable wearing a disguise: the key
// exists, but substitution silently skips it and broken mail ships.
$result = $phMailer->send(['to' => 'a@b.test', 'subject' => 'x', 'template' => 'password-reset', 'variables' => ['user_name' => ['array-not-string'], 'site_name' => 's', 'reset_url' => 'https://x', 'expires_hours' => '2']]);
ok($result['status'] === 'failed', 'non-scalar variables fail like missing ones');
// Stringable objects are legitimate values and must keep working.
$stringable = new class { public function __toString(): string { return 'Ada'; } };
$result = $phMailer->send(['to' => 'a@b.test', 'subject' => 'x', 'template' => 'password-reset', 'variables' => ['user_name' => $stringable, 'site_name' => 's', 'reset_url' => 'https://x', 'expires_hours' => '2']]);
ok($result['status'] === 'sent', 'stringable objects remain valid variables');

// A successful send opportunistically drains due entries — the mechanism
// that keeps low-traffic sites delivering even without cron.
$oppRoot = emailTestRoot();
$oppFail = Mailer::fromConfig($oppRoot, ['transport' => 'mail', 'spool_dir' => 'data/spool'], fn() => false);
$oppFail->send(['to' => 'a@b.test', 'subject' => 'x', 'template' => 'password-reset', 'variables' => ['user_name' => 'a', 'site_name' => 's', 'reset_url' => 'https://x', 'expires_hours' => '2']]);
foreach (glob($oppRoot . '/data/spool/*.json') as $file) {
    $e = json_decode((string)file_get_contents($file), true);
    $e['next_retry'] = 0;
    file_put_contents($file, json_encode($e));
}
$oppOk = Mailer::fromConfig($oppRoot, ['transport' => 'mail', 'spool_dir' => 'data/spool'], fn() => true);
$oppOk->send(['to' => 'c@d.test', 'subject' => 'y', 'template' => 'password-reset', 'variables' => ['user_name' => 'a', 'site_name' => 's', 'reset_url' => 'https://x', 'expires_hours' => '2']]);
ok(count(glob($oppRoot . '/data/spool/*.json') ?: []) === 0, 'successful sends drain due spool entries opportunistically');

// With the spool disabled a transport failure is an honest immediate failure.
$noSpool = Mailer::fromConfig(emailTestRoot(), ['transport' => 'mail', 'spool' => false], fn() => false);
$result = $noSpool->send(['to' => 'a@b.test', 'subject' => 'x', 'template' => 'password-reset', 'variables' => ['user_name' => 'a', 'site_name' => 's', 'reset_url' => 'https://x', 'expires_hours' => '2']]);
ok($result['status'] === 'failed', 'disabled spool reports immediate failure');

// Unknown transports fail every send rather than pretending a fallback.
$unknown = Mailer::fromConfig(emailTestRoot(), ['transport' => 'pigeon', 'spool' => false], fn() => true);
$result = $unknown->send(['to' => 'a@b.test', 'subject' => 'x', 'template' => 'password-reset', 'variables' => ['user_name' => 'a', 'site_name' => 's', 'reset_url' => 'https://x', 'expires_hours' => '2']]);
ok($result['sent'] === false, 'unknown transport fails rather than falling back');

// UTF-8 subjects survive as encoded-words.
$utfRoot = emailTestRoot();
$utfMailer = Mailer::fromConfig($utfRoot, ['transport' => 'file', 'from' => 'n@x.test']);
$utfMailer->send(['to' => 'a@b.test', 'subject' => 'Ihr Konto wurde geändert', 'template' => 'password-reset', 'variables' => ['user_name' => 'a', 'site_name' => 's', 'reset_url' => 'https://x', 'expires_hours' => '2']]);
$utfFile = glob($utfRoot . '/data/email-outbox/*.eml')[0];
ok(str_contains((string)file_get_contents($utfFile), '=?UTF-8?B?'), 'UTF-8 subjects encode as encoded-words');

// A long UTF-8 subject folds into several encoded words inside the RFC 2047
// length limit instead of one word no strict filter must read.
$longRoot = emailTestRoot();
$longMailer = Mailer::fromConfig($longRoot, ['transport' => 'file', 'from' => 'n@x.test']);
$longSubject = str_repeat('Wiederherstellungslink für Ihr Konto ', 4);
$longMailer->send(['to' => 'a@b.test', 'subject' => $longSubject, 'template' => 'password-reset', 'variables' => ['user_name' => 'a', 'site_name' => 's', 'reset_url' => 'https://x', 'expires_hours' => '2']]);
$longMessage = (string)file_get_contents(glob($longRoot . '/data/email-outbox/*.eml')[0]);
// The real invariant is per encoded word, not per line: RFC 2047 caps
// words at 75 characters, and a long subject must fold into several words
// with continuation lines rather than one word strict filters reject.
$headerBlock = substr($longMessage, 0, (int)strpos($longMessage, "\r\n\r\n"));
$lines = explode("\r\n", $headerBlock);
$subjectBlock = '';
$inSubject = false;
foreach ($lines as $line) {
    if (str_starts_with($line, 'Subject: ')) {
        $inSubject = true;
    } elseif ($inSubject && !str_starts_with($line, ' ') && !str_starts_with($line, "\t")) {
        break;
    }
    if ($inSubject) {
        $subjectBlock .= $line . "\n";
    }
}
preg_match_all('/=\?UTF-8\?B\?([A-Za-z0-9+\/=]+)\?=/', $subjectBlock, $words);
ok(count($words[0]) > 1, 'long UTF-8 subjects fold into several encoded words');
$tooLong = 0;
foreach ($words[0] as $word) {
    $tooLong += strlen($word) > 75 ? 1 : 0;
}
ok($tooLong === 0, 'every encoded word stays inside the RFC 2047 length cap');

// --- Path confinement --------------------------------------------------------

try {
    EmailPaths::dataDir($root, 'data/../outside');
    ok(false, 'storage outside data is refused');
} catch (EmailException) {
    ok(true, 'storage outside data is refused');
}
try {
    EmailPaths::dataDir($root, 'data/../../etc/passwd');
    ok(false, 'traversal escaping data is refused');
} catch (EmailException) {
    ok(true, 'traversal escaping data is refused');
}
mkdir($root . '/public_html/secret-target', 0777, true);
@symlink($root . '/public_html/secret-target', $root . '/data/escape-link');
if (is_link($root . '/data/escape-link')) {
    try {
        EmailPaths::dataDir($root, 'data/escape-link');
        ok(false, 'symlinks into the document root are refused');
    } catch (EmailException) {
        ok(true, 'symlinks into the document root are refused');
    }
}
ok(EmailPaths::dataDir($root, 'data/email-spool') === $root . '/data/email-spool', 'legitimate spool paths resolve');

// --- The kernel-level contract ------------------------------------------------

function makeEmailApp(bool $emailEnabled): string
{
    $root = sys_get_temp_dir() . '/pk-email-app-' . getmypid() . '-' . uniqid();
    pk_test_register_cleanup($root);
    mkdir($root . '/config/plugins', 0777, true);
    mkdir($root . '/content/pages', 0777, true);
    mkdir($root . '/app/Views/layouts', 0777, true);
    mkdir($root . '/app/Views/pages', 0777, true);
    mkdir($root . '/app/Views/errors', 0777, true);
    mkdir($root . '/plugins', 0777, true);
    symlink(dirname(__DIR__, 3) . '/plugins/email', $root . '/plugins/email');

    $enabled = $emailEnabled ? "['email']" : '[]';
    file_put_contents($root . '/config/pagekitchen.defaults.php', <<<PHP
<?php
return [
    'site' => ['name' => 'Fixture', 'slogan' => '', 'base_url' => 'http://localhost', 'language' => 'en'],
    'theme' => 'base',
    'routing' => ['mode' => 'query'],
    'navigation' => [],
    'database' => ['enabled' => false],
    'auth' => ['enabled' => false],
    'plugins' => ['enabled' => {$enabled}],
];
PHP);
    file_put_contents($root . '/config/plugins/email.conf.php', <<<'PHP'
<?php
return [
    'transport' => 'file',
    'from' => 'no-reply@fixture.test',
    'outbox_dir' => 'data/email-outbox',
];
PHP);
    file_put_contents($root . '/config/routes.php', <<<'PHP'
<?php
use PageKitchen\Controllers\PageController;
return [
    '/' => [PageController::class, 'home'],
    '/{slug}' => [PageController::class, 'show'],
];
PHP);
    file_put_contents($root . '/app/Views/layouts/base.php', 'layout[<?= $content ?>]');
    file_put_contents($root . '/app/Views/pages/page.php', 'page');
    file_put_contents($root . '/app/Views/errors/404.php', 'missing');
    file_put_contents($root . '/content/pages/home.md', "---\ntitle: Home\n---\n\nHome body.\n");
    return $root;
}

$_SERVER['SCRIPT_NAME'] = '/index.php';

// A consumer fires the filter with the documented default and reads results.
$appRoot = makeEmailApp(true);
$kernel = Kernel::boot($appRoot);
$kernel->loadPlugins();
$result = pk_apply_filter('email.send', [
    'sent' => false, 'status' => 'unavailable', 'message_id' => null, 'error' => 'No email provider is enabled',
], [
    'kernel' => $kernel,
    'message' => [
        'to' => 'someone@example.test',
        'subject' => 'Reset your password',
        'template' => 'password-reset',
        'variables' => ['user_name' => 'Ada', 'site_name' => 'Fixture', 'reset_url' => 'https://fixture.test/r', 'expires_hours' => '2'],
    ],
]);
ok($result['sent'] === true, 'contract delivers through the enabled plugin');
ok(count(glob($appRoot . '/data/email-outbox/*.eml') ?: []) === 1, 'contract delivery reaches the transport');

// Disabled plugin: the documented default passes through untouched.
$bareRoot = makeEmailApp(false);
$bareKernel = Kernel::boot($bareRoot);
$bareKernel->loadPlugins();
$result = pk_apply_filter('email.send', [
    'sent' => false, 'status' => 'unavailable', 'message_id' => null, 'error' => 'No email provider is enabled',
], [
    'kernel' => $bareKernel,
    'message' => ['to' => 'a@b.test', 'subject' => 'x', 'template' => 'password-reset', 'variables' => []],
]);
ok($result['status'] === 'unavailable', 'disabled plugin passes the unavailable default through');
ok(count(glob($bareRoot . '/data/email-outbox/*.eml') ?: []) === 0, 'disabled plugin delivers nothing');

// The observability contract end-to-end: before_send vetoes delivery before
// any work, after_send witnesses every terminal outcome. These are the seams
// bounce suppression and delivery audit hang on downstream.
$hookRoot = makeEmailApp(true);
$hookKernel = Kernel::boot($hookRoot);
$hookKernel->loadPlugins();
pk_register_filter('email.before_send', static function (array $decision, array $context): array {
    if (($context['to'] ?? '') === 'bounced@example.test') {
        $decision['send'] = false;
        $decision['suppression_reason'] = 'Address is on the bounce list';
    }
    return $decision;
});
$outcomes = [];
pk_register_hook('email.after_send', static function (array $payload) use (&$outcomes): void {
    $outcomes[] = $payload;
});
$fire = static function (string $to) use ($hookKernel): array {
    return pk_apply_filter('email.send', [
        'sent' => false, 'status' => 'unavailable', 'message_id' => null, 'error' => 'No email provider is enabled',
    ], [
        'kernel' => $hookKernel,
        'message' => [
            'to' => $to, 'subject' => 'x', 'template' => 'password-reset',
            'variables' => ['user_name' => 'a', 'site_name' => 's', 'reset_url' => 'https://x', 'expires_hours' => '2'],
        ],
    ]);
};
$before = count(glob($hookRoot . '/data/email-outbox/*.eml') ?: []);
$result = $fire('bounced@example.test');
ok($result['status'] === 'suppressed', 'before_send veto suppresses delivery');
ok($result['error'] === 'Address is on the bounce list', 'suppression carries the reason');
ok(count(glob($hookRoot . '/data/email-outbox/*.eml') ?: []) === $before, 'suppressed mail never reaches the transport');
$result = $fire('welcome@example.test');
ok($result['status'] === 'sent', 'unvetoed mail delivers normally');
ok(count($outcomes) === 2, 'after_send witnesses both outcomes');
ok(($outcomes[0]['status'] ?? '') === 'suppressed', 'the suppressed outcome is audited');
ok(($outcomes[1]['status'] ?? '') === 'sent', 'the sent outcome is audited');
ok(($outcomes[1]['message_id'] ?? null) !== null && ($outcomes[1]['message_id'] ?? '') !== '', 'delivered outcomes carry the message id');

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
