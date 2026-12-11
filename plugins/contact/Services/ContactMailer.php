<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Contact\Services;

/**
 * Contact-message delivery service.
 *
 * Delivery is deliberately small and explicit. Production deployments normally
 * use PHP's configured `mail()` transport. Development deployments may use the
 * file transport, which writes complete messages to a local spool directory
 * without pretending that email infrastructure exists when it does not.
 */

final class ContactMailer
{
    public function __construct(
        private string $appRoot,
        private array $contactConfig,
        private array $siteConfig
    ) {}

    public function isConfigured(): bool
    {
        return $this->recipient() !== ''
            && in_array($this->transport(), ['mail', 'file'], true);
    }

    /** Send one already validated contact submission. */
    public function send(array $submission): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }

        $recipient = $this->recipient();
        $subject = $this->encodeSubject('Contact form: ' . $this->headerLine((string)$submission['subject']));
        $body = $this->renderBody($submission);
        $headers = $this->headers((string)$submission['email']);

        if ($this->transport() === 'file') {
            return $this->spool($recipient, $subject, $headers, $body);
        }
        return $this->sendNativeMail($recipient, $subject, $body, $headers);
    }

    private function recipient(): string
    {
        $recipient = trim((string)($this->contactConfig['recipient'] ?? ''));
        return filter_var($recipient, FILTER_VALIDATE_EMAIL) ? $recipient : '';
    }

    private function transport(): string
    {
        return strtolower(trim((string)($this->contactConfig['transport'] ?? 'mail')));
    }

    private function headers(string $replyTo): array
    {
        $headers = [
            'Content-Type: text/plain; charset=UTF-8',
            'X-Mailer: PageKitchen Contact',
        ];
        $from = $this->headerLine(trim((string)($this->contactConfig['from'] ?? '')));
        if ($from === '') {
            $host = parse_url((string)($this->siteConfig['base_url'] ?? ''), PHP_URL_HOST) ?: 'localhost';
            $host = preg_replace('/[^A-Za-z0-9.-]/', '', $host) ?: 'localhost';
            $from = 'no-reply@' . $host;
        }
        $headers[] = 'From: ' . $from;
        $replyTo = $this->headerLine($replyTo);
        if (filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            $headers[] = 'Reply-To: ' . $replyTo;
        }
        return $headers;
    }

    private function renderBody(array $submission): string
    {
        $templateFile = dirname(__DIR__) . '/Views/emails/contact-notification.txt';
        $template = is_readable($templateFile) ? (string)file_get_contents($templateFile) : '';
        if ($template === '') {
            $template = "Name: {{name}}\nEmail: {{email}}\nSubject: {{subject}}\n\n{{message}}\n";
        }
        return strtr($template, [
            '{{site_name}}' => (string)($this->siteConfig['name'] ?? ''),
            '{{name}}' => (string)$submission['name'],
            '{{email}}' => (string)$submission['email'],
            '{{subject}}' => (string)$submission['subject'],
            '{{message}}' => (string)$submission['message'],
        ]);
    }

    /** Write a complete message for local development or integration tests. */
    private function spool(string $recipient, string $subject, array $headers, string $body): bool
    {
        $directory = $this->spoolDirectory();
        if ($this->isPublicPath($directory)) {
            return false;
        }
        // Use a group-writable runtime mode so the deployment user can inspect
        // and clean the development spool when the web server created it. The
        // directory still stays outside the public document root.
        $oldUmask = umask(0007);
        try {
            if (!is_dir($directory) && !mkdir($directory, 0770, true)) {
                return false;
            }
            $realDirectory = realpath($directory);
            if ($realDirectory === false || $this->isPublicPath($realDirectory)) {
                return false;
            }
            $filename = $realDirectory . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.txt';
            $content = 'To: ' . $recipient . "\n"
                . 'Subject: ' . $subject . "\n"
                . implode("\n", $headers) . "\n\n"
                . $body;
            return file_put_contents($filename, $content, LOCK_EX) !== false;
        } finally {
            umask($oldUmask);
        }
    }

    private function spoolDirectory(): string
    {
        $path = trim((string)($this->contactConfig['spool'] ?? ''));
        if ($path === '') {
            $path = 'data/contact-mail';
        }
        if (!str_starts_with($path, '/')) {
            $path = $this->appRoot . '/' . $path;
        }
        return rtrim($path, '/');
    }

    /** Spooled messages are private and must never be web-accessible files. */
    private function isPublicPath(string $path): bool
    {
        $publicRoot = $this->normalizePath(str_replace('\\', '/', $this->appRoot . '/public_html'));
        $path = $this->normalizePath(str_replace('\\', '/', $path));
        return $path === $publicRoot || str_starts_with($path, $publicRoot . '/');
    }

    /** Resolve dot segments enough for a boundary check before the path exists. */
    private function normalizePath(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        return '/' . implode('/', $parts);
    }

    /**
     * Native mail failure is environment-dependent. Convert warnings into a
     * boolean failure so controllers never expose transport details publicly.
     */
    private function sendNativeMail(string $recipient, string $subject, string $body, array $headers): bool
    {
        $warning = false;
        set_error_handler(static function () use (&$warning): bool {
            $warning = true;
            return true;
        });
        try {
            $sent = mail($recipient, $subject, $body, implode("\r\n", $headers));
        } finally {
            restore_error_handler();
        }
        return $sent && !$warning;
    }

    /** CR and LF are never valid inside one header value. */
    private function headerLine(string $value): string
    {
        return trim(str_replace(["\r", "\n"], ' ', $value));
    }

    private function encodeSubject(string $subject): string
    {
        if (function_exists('mb_encode_mimeheader') && preg_match('/[^\x20-\x7E]/', $subject)) {
            return mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n");
        }
        return $subject;
    }
}
