<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Antispam\Services;

/**
 * Optional captcha verification for the contact form.
 *
 * This is the escape hatch for persistent targeted spam, not a baseline
 * requirement: it is disabled unless a provider and both keys are configured,
 * because enabling it trades the no-JavaScript baseline and loads third-party
 * scripts on the contact page. All three supported providers use the same
 * server-side verification shape — POST a secret and the visitor's response
 * token to a siteverify endpoint, parse a JSON `success` flag — so one small
 * service covers all of them without any SDK dependency.
 *
 * Unlike the throttle, verification fails CLOSED: an unreachable provider
 * means no delivery. The operator explicitly chose captcha as the price of
 * submission; quietly bypassing it on network errors would defeat that
 * choice while appearing to keep it.
 */

final class Captcha
{
    // Provider metadata in one place: endpoint, POST field the widget emits,
    // widget script and CSS class, and the domains CSP must allow.
    private const PROVIDERS = [
        'turnstile' => [
            'verify_url' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
            'field' => 'cf-turnstile-response',
            'script' => 'https://challenges.cloudflare.com/turnstile/v0/api.js',
            'widget_class' => 'cf-turnstile',
            'csp' => ['challenges.cloudflare.com'],
        ],
        'hcaptcha' => [
            'verify_url' => 'https://api.hcaptcha.com/siteverify',
            'field' => 'h-captcha-response',
            'script' => 'https://js.hcaptcha.com/1/api.js',
            'widget_class' => 'h-captcha',
            'csp' => ['hcaptcha.com', '*.hcaptcha.com'],
        ],
        'recaptcha' => [
            'verify_url' => 'https://www.google.com/recaptcha/api/siteverify',
            'field' => 'g-recaptcha-response',
            'script' => 'https://www.google.com/recaptcha/api.js',
            'widget_class' => 'g-recaptcha',
            'csp' => ['www.google.com', 'www.gstatic.com'],
        ],
    ];

    /**
     * @param callable|null $transport Injectable HTTP POST transport for
     *   tests: receives URL and post fields, returns the raw response body.
     */
    public function __construct(
        private array $config,
        private $transport = null,
    ) {}

    /** Captcha is active only when a known provider and both keys exist. */
    public function enabled(): bool
    {
        return $this->provider() !== null
            && $this->siteKey() !== ''
            && $this->secretKey() !== '';
    }

    public function siteKey(): string
    {
        return trim((string)($this->captchaConfig()['site_key'] ?? ''));
    }

    public function fieldName(): string
    {
        return $this->provider()['field'] ?? '';
    }

    public function scriptUrl(): string
    {
        return $this->provider()['script'] ?? '';
    }

    public function widgetClass(): string
    {
        return $this->provider()['widget_class'] ?? '';
    }

    /** Domains the content security policy must allow for the widget. */
    public function cspDomains(): array
    {
        return $this->provider()['csp'] ?? [];
    }

    /**
     * Verify the visitor's response token against the provider.
     * Any anomaly — missing token, transport failure, malformed answer —
     * is a rejection; only a parseable `success: true` passes.
     */
    public function verify(mixed $response, string $ip = ''): bool
    {
        if (!$this->enabled() || !is_string($response) || $response === '') {
            return false;
        }
        $fields = [
            'secret' => $this->secretKey(),
            'response' => $response,
        ];
        if ($ip !== '') {
            $fields['remoteip'] = $ip;
        }
        $body = ($this->transport())($this->provider()['verify_url'], $fields);
        if (!is_string($body) || $body === '') {
            return false;
        }
        $decoded = json_decode($body, true);
        return is_array($decoded) && ($decoded['success'] ?? false) === true;
    }

    private function provider(): ?array
    {
        $name = strtolower(trim((string)($this->captchaConfig()['provider'] ?? '')));
        return self::PROVIDERS[$name] ?? null;
    }

    private function secretKey(): string
    {
        return trim((string)($this->captchaConfig()['secret_key'] ?? ''));
    }

    private function captchaConfig(): array
    {
        $captcha = $this->config['captcha'] ?? [];
        return is_array($captcha) ? $captcha : [];
    }

    /** Default transport: plain HTTPS POST with a hard timeout, no SDK. */
    private function transport(): callable
    {
        if ($this->transport !== null) {
            return $this->transport;
        }
        return static function (string $url, array $fields): ?string {
            $context = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => 'Content-Type: application/x-www-form-urlencoded',
                    'content' => http_build_query($fields),
                    'timeout' => 5,
                    'ignore_errors' => true,
                ],
            ]);
            $body = @file_get_contents($url, false, $context);
            return is_string($body) ? $body : null;
        };
    }
}
