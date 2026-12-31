<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Email\Services;

/**
 * Template-driven mail delivery with transport abstraction.
 *
 * One send pipeline serves every transactional flow: fire the pre-send
 * suppression filter, render the template pair, build RFC-correct headers,
 * hand the envelope to the configured transport, and fire the post-send
 * observability hook. Transports are small interchangeable pieces — `mail`
 * hands the message to the host MTA, `file` drops it in a development
 * outbox — so a deployment with a real relay and a developer laptop run
 * the identical pipeline. The mail-transport callable is injectable for
 * exactly the same reason the rest of the engine exposes seams: tests and
 * offline development must never depend on a live MTA.
 *
 * Reliability is not the transport's problem: a failed attempt enqueues
 * the fully rendered envelope into the spool, and retry happens there with
 * backoff. The spool carries rendered content, so retrying never depends
 * on template state.
 */
final class Mailer
{
    public function __construct(
        private string $appRoot,
        private array $config,
        private Templates $templates,
        private ?Spool $spool,
        private $mailTransport = null,
    ) {}

    /** Build a mailer from plugin configuration. */
    public static function fromConfig(string $appRoot, array $config, $mailTransport = null): self
    {
        $spoolEnabled = ($config['spool'] ?? true) !== false;
        $spool = $spoolEnabled ? new Spool($appRoot, $config) : null;
        return new self($appRoot, $config, new Templates(), $spool, $mailTransport);
    }

    /**
     * Send one templated message. Spec keys: `to`, `subject`, `template`,
     * `variables`; optional `reply_to`, `templates_dirs` (priority-first),
     * `site_name` for the HTML layout. Returns a result array with `sent`,
     * `status` (sent|failed|spooled|suppressed), `message_id` and `error`.
     * The method never throws for transport failure — delivery trouble is
     * a result, not an exception — but invalid input and unsafe storage
     * still throw.
     */
    public function send(array $spec): array
    {
        $to = strtolower(trim((string)($spec['to'] ?? '')));
        $subject = trim((string)($spec['subject'] ?? ''));
        $template = (string)($spec['template'] ?? '');
        $variables = (array)($spec['variables'] ?? []);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['sent' => false, 'status' => 'failed', 'message_id' => null, 'error' => 'Recipient address is invalid'];
        }
        if ($subject === '' || preg_match('/[\r\n]/', $subject)) {
            return ['sent' => false, 'status' => 'failed', 'message_id' => null, 'error' => 'Subject is empty or contains line breaks'];
        }

        // Pre-send suppression filter: listeners may veto delivery (bounce
        // lists, rate caps) by returning a result-shaped array with
        // 'sent' false and 'status' suppressed. Default passes through.
        $pre = $this->applyHook('email.before_send', ['send' => true], ['to' => $to, 'template' => $template, 'spec' => $spec]);
        if (is_array($pre) && ($pre['send'] ?? true) === false) {
            $error = (string)($pre['suppression_reason'] ?? 'Sending suppressed');
            $this->fireHook('email.after_send', ['to' => $to, 'template' => $template, 'status' => 'suppressed', 'error' => $error, 'message_id' => null]);
            return ['sent' => false, 'status' => 'suppressed', 'message_id' => null, 'error' => $error];
        }

        try {
            $dirs = array_values(array_filter(array_map('strval', (array)($spec['templates_dirs'] ?? []))));
            $dirs[] = $this->defaultTemplateDir();
            $rendered = $this->templates->render($template, $variables, $dirs);
        } catch (EmailException $e) {
            // A missing template is a caller bug, not a delivery failure:
            // spooling it would retry the same bug forever.
            return ['sent' => false, 'status' => 'failed', 'message_id' => null, 'error' => $e->getMessage()];
        }

        $messageId = $this->messageId();
        // The name reaches the From display name and the layout alike, so it
        // is flattened once here rather than patched at every use.
        $siteName = trim((string)($spec['site_name'] ?? '')) !== '' ? (string)$spec['site_name'] : $this->siteName();
        $siteName = trim(str_replace(["\r", "\n"], ' ', $siteName));
        $envelope = $this->buildEnvelope($to, $subject, $template, $rendered, $spec, $messageId, $siteName);

        if ($this->transportSend($envelope)) {
            $result = ['sent' => true, 'status' => 'sent', 'message_id' => $messageId, 'error' => null];
            $this->fireHook('email.after_send', ['to' => $to, 'template' => $template, 'status' => 'sent', 'error' => null, 'message_id' => $messageId]);
            // Successful sends pay the cost of a small opportunistic drain:
            // entries that came due retry immediately instead of waiting for
            // cron, bounded so a web request never turns into a mail run.
            $this->drainOpportunistic();
            return $result;
        }

        $error = 'Transport failed to accept the message';
        if ($this->spool !== null) {
            $envelope['error'] = $error;
            $this->spool->enqueue($envelope);
            $result = ['sent' => false, 'status' => 'spooled', 'message_id' => $messageId, 'error' => $error];
        } else {
            $result = ['sent' => false, 'status' => 'failed', 'message_id' => $messageId, 'error' => $error];
        }
        $this->fireHook('email.after_send', ['to' => $to, 'template' => $template, 'status' => $result['status'], 'error' => $error, 'message_id' => $messageId]);
        return $result;
    }

    /**
     * Drain pending spool entries through the live transport. Used by the
     * CLI worker and the bounded opportunistic pass.
     */
    public function drainSpool(int $budget = 25): array
    {
        if ($this->spool === null) {
            return ['sent' => 0, 'deferred' => 0, 'dead' => 0, 'remaining' => 0];
        }
        return $this->spool->drain(function (array $entry): bool {
            $ok = $this->transportSend($entry);
            if ($ok) {
                $this->fireHook('email.after_send', ['to' => (string)$entry['to'], 'template' => (string)($entry['template'] ?? ''), 'status' => 'sent', 'error' => null, 'message_id' => null]);
            }
            return $ok;
        }, $budget);
    }

    /** Operational read-through for a future admin surface. */
    public function spoolStats(): array
    {
        return $this->spool !== null
            ? $this->spool->stats()
            : ['pending' => [], 'pending_count' => 0, 'dead' => [], 'dead_count' => 0];
    }

    /** The default transactional template inventory of this plugin. */
    public function defaultTemplateDir(): string
    {
        return dirname(__DIR__) . '/Views/emails';
    }

    private function drainOpportunistic(): void
    {
        if ($this->spool === null) {
            return;
        }
        try {
            $this->drainSpool(3);
        } catch (\Throwable) {
            // A draining failure must never lose the send that triggered it.
        }
    }

    /** Compose the fully rendered transport-ready envelope. */
    private function buildEnvelope(string $to, string $subject, string $template, array $rendered, array $spec, string $messageId, string $siteName): array
    {
        $boundary = null;
        if (is_string($rendered['html']) && trim($rendered['html']) !== '') {
            $boundary = '=_pk_' . bin2hex(random_bytes(12));
        }

        $from = $this->fromAddress();
        $fromName = $this->encodeHeader($siteName);
        $headers = [
            'From' => $fromName . ' <' . $from . '>',
            'Reply-To' => $this->replyTo($spec) ?? $from,
            'Date' => gmdate('r'),
            'Message-ID' => $messageId,
            'MIME-Version' => '1.0',
            'Auto-Submitted' => 'auto-generated',
            'X-Auto-Response-Suppress' => 'All',
        ];
        if ($boundary !== null) {
            $headers['Content-Type'] = 'multipart/alternative; boundary="' . $boundary . '"';
        } else {
            // The single-part plain body declares its encoding explicitly:
            // without the header the default is 7bit, which non-ASCII text
            // violates, and bare-LF lines are not valid MIME either. The
            // quoted-printable encoder normalizes line endings as it encodes,
            // so the one step covers both.
            $headers['Content-Type'] = 'text/plain; charset=UTF-8; format=flowed';
            $headers['Content-Transfer-Encoding'] = 'quoted-printable';
        }

        $structural = array_map('strtolower', array_keys($headers));
        foreach ((array)($spec['headers'] ?? []) as $name => $value) {
            // Sender-supplied headers extend, never override the structural
            // set: a caller must not be able to rewrite Message-ID or MIME
            // framing and produce mail that poisons threading or filtering.
            // Header names are case-insensitive on the wire, so the guard
            // must be too — a lowercase twin would otherwise slip through as
            // a duplicate.
            if (is_string($name) && preg_match('/^[A-Za-z0-9-]+$/', $name) && !in_array(strtolower($name), $structural, true) && !preg_match('/[\r\n]/', (string)$value)) {
                $headers[$name] = (string)$value;
            }
        }

        if ($boundary !== null) {
            $html = $this->templates->layout($rendered['html'], $siteName);
            $body = '--' . $boundary . "\r\n"
                . "Content-Type: text/plain; charset=UTF-8; format=flowed\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
                . self::encodeTextPart(trim($rendered['text'])) . "\r\n\r\n"
                . '--' . $boundary . "\r\n"
                . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
                . self::encodeTextPart(trim($html)) . "\r\n\r\n"
                . '--' . $boundary . "--\r\n";
        } else {
            $body = self::encodeTextPart(trim($rendered['text'])) . "\r\n";
        }

        return [
            'to' => $to,
            'subject' => $this->encodeHeader($subject),
            'template' => $template,
            'headers' => array_map(static fn(string $name, string $value): string => $name . ': ' . $value, array_keys($headers), $headers),
            'body' => $body,
            'envelope_sender' => $from,
        ];
    }

    /**
     * Quoted-printable one text part with valid MIME line endings. Template
     * content arrives with bare LF breaks, and the encoder hex-encodes those
     * as data bytes instead of emitting real line breaks, so the text is
     * normalized to CRLF first — which the encoder then passes through as
     * the genuine line delimiters a MIME body requires.
     */
    private static function encodeTextPart(string $text): string
    {
        $text = str_replace("\r\n", "\n", $text);
        return quoted_printable_encode(str_replace("\n", "\r\n", $text));
    }

    /** Deliver one envelope through the configured transport. */
    private function transportSend(array $envelope): bool
    {
        $transport = (string)($this->config['transport'] ?? 'mail');
        if ($transport === 'file') {
            return $this->fileTransport($envelope);
        }
        if ($transport !== 'mail') {
            // An unknown transport fails every send — silently falling back
            // to mail() would pretend delivery the operator never configured.
            return false;
        }
        $mail = $this->mailTransport ?? 'mail';
        $sender = trim((string)($envelope['envelope_sender'] ?? ''));
        if ($sender !== '' && filter_var($sender, FILTER_VALIDATE_EMAIL)) {
            if ((bool)$mail($envelope['to'], $envelope['subject'], $envelope['body'], implode("\r\n", $envelope['headers']), '-f ' . escapeshellarg($sender))) {
                return true;
            }
            // Some hosts reject the envelope-sender parameter entirely; the
            // message is still deliverable without it, just with weaker bounce
            // routing. One fallback attempt, never a silent failure.
        }
        return (bool)$mail($envelope['to'], $envelope['subject'], $envelope['body'], implode("\r\n", $envelope['headers']));
    }

    /** Development transport: drop the message in a local outbox directory. */
    private function fileTransport(array $envelope): bool
    {
        try {
            $dir = EmailPaths::dataDir($this->appRoot, (string)($this->config['outbox_dir'] ?? 'data/email-outbox'));
        } catch (EmailException) {
            return false;
        }
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            return false;
        }
        $file = $dir . '/' . gmdate('Ymd-His-') . bin2hex(random_bytes(6)) . '.eml';
        $message = 'To: ' . $envelope['to'] . "\r\nSubject: " . $envelope['subject'] . "\r\n" . implode("\r\n", $envelope['headers']) . "\r\n\r\n" . $envelope['body'];
        if (file_put_contents($file, $message) === false) {
            return false;
        }
        @chmod($file, 0660);
        return true;
    }

    private function replyTo(array $spec): ?string
    {
        $replyTo = trim((string)($spec['reply_to'] ?? ''));
        return filter_var($replyTo, FILTER_VALIDATE_EMAIL) ? $replyTo : null;
    }

    private function fromAddress(): string
    {
        $from = trim((string)($this->config['from'] ?? ''));
        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $host = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
            $from = 'no-reply@' . ($host !== '' ? $host : 'localhost');
        }
        // The address flows into headers and the envelope sender argument;
        // configuration is input like any other.
        return preg_replace('/[\r\n]/', '', $from);
    }

    private function siteName(): string
    {
        $name = trim((string)($this->config['site_name'] ?? ''));
        return $name !== '' ? $name : 'PageKitchen';
    }

    private function messageId(): string
    {
        $host = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
        $domain = $host !== '' ? $host : 'localhost';
        return '<' . gmdate('YmdHis') . '.' . bin2hex(random_bytes(8)) . '@' . $domain . '>';
    }

    /**
     * RFC 2047 encoding so a UTF-8 header value survives every relay. The
     * mbstring path folds long values into separate encoded words inside the
     * 75-character limit; the manual fallback emits one unbroken word, which
     * strict filters can penalize but every relay still reads.
     */
    private function encodeHeader(string $value): string
    {
        if (!preg_match('/[^\x20-\x7E]/', $value)) {
            return $value;
        }
        if (function_exists('mb_encode_mimeheader')) {
            $encoded = mb_encode_mimeheader($value, 'UTF-8', 'B', "\r\n");
            if (is_string($encoded) && $encoded !== '') {
                return $encoded;
            }
        }
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }

    private function applyHook(string $hook, $value, array $context = [])
    {
        return function_exists('pk_apply_filter') ? pk_apply_filter($hook, $value, $context) : $value;
    }

    private function fireHook(string $hook, array $payload): void
    {
        if (function_exists('pk_do_hook')) {
            pk_do_hook($hook, $payload);
        }
    }
}
