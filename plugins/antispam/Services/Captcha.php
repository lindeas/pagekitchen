<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Antispam\Services;

use PageKitchen\Core\Session;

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
 *
 * A fourth provider, `challenge`, is self-hosted: it needs no keys and no
 * network, because the proof is a locally rendered distorted image (or an
 * arithmetic question on hosts without GD) verified against session state.
 * It exists for operators who cannot or will not load third-party
 * JavaScript — including no-JavaScript audiences — and it is deliberately
 * documented as the lighter proof.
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
        // Self-hosted proof: no endpoint, script, frame, or key — the
        // challenge state lives in the feature session and verification is
        // a local comparison. Only the input field name is shared shape.
        'challenge' => [
            'verify_url' => '',
            'field' => 'pk-challenge-response',
            'script' => '',
            'widget_class' => 'pk-as-challenge',
            'csp' => [],
        ],
    ];

    /**
     * The constructor takes the captcha configuration section itself, not
     * the whole plugin configuration: which section a caller passes decides
     * which surface this instance answers for. Forms and login configure
     * theirs independently.
     *
     * @param callable|null $transport Injectable HTTP POST transport for
     *   tests: receives URL and post fields, returns the raw response body.
     * @param Session|null $session Feature session for the self-hosted
     *   challenge provider; null only in unit tests that never use it.
     */
    public function __construct(
        private array $config,
        private $transport = null,
        private ?Session $session = null,
        // Which surface this instance serves. Only the self-hosted
        // challenge cares: its session state is independent per surface so
        // one surface never consumes the challenge another still displays.
        private string $surface = 'form',
    ) {}

    /**
     * Captcha is active for a known provider with both keys — except the
     * self-hosted challenge, which has no keys and is active by name alone.
     */
    public function enabled(): bool
    {
        if ($this->provider() === null) {
            return false;
        }
        if ($this->isChallenge()) {
            return true;
        }
        return $this->siteKey() !== '' && $this->secretKey() !== '';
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
     * Trusted widget markup: the provider script plus the div it enhances.
     * Escaped for HTML context; empty when captcha is not enabled, so a
     * consumer can concatenate the result unconditionally.
     */
    public function widgetHtml(): string
    {
        if (!$this->enabled()) {
            return '';
        }
        if ($this->isChallenge()) {
            // Plain HTML by design: no script tag exists to strip, so the
            // proof survives no-JavaScript clients and strict CSP alike.
            return '<div class="' . htmlspecialchars($this->widgetClass(), ENT_QUOTES, 'UTF-8') . '">'
                . '<label for="pk-challenge-response">'
                . $this->challenge()->questionHtml()
                . ' <input type="text" id="pk-challenge-response" name="' . htmlspecialchars($this->fieldName(), ENT_QUOTES, 'UTF-8')
                . '" value="" autocomplete="off" required maxlength="20"></label></div>';
        }
        return '<script src="' . htmlspecialchars($this->scriptUrl(), ENT_QUOTES, 'UTF-8') . '" async defer></script>'
            . '<div class="' . htmlspecialchars($this->widgetClass(), ENT_QUOTES, 'UTF-8')
            . '" data-sitekey="' . htmlspecialchars($this->siteKey(), ENT_QUOTES, 'UTF-8') . '"></div>';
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
        if ($this->isChallenge()) {
            return $this->challenge()->verify($response);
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

    private function isChallenge(): bool
    {
        return strtolower(trim((string)($this->captchaConfig()['provider'] ?? ''))) === 'challenge';
    }

    private function challenge(): Challenge
    {
        // The pipeline always passes the kernel feature session. The
        // fallback exists for unit tests only: a real deployment that
        // reaches it would mint challenge state into a divergent cookie.
        return new Challenge($this->session ?? new Session('pagekitchen_antispam'), $this->surface);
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
        return $this->config;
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
