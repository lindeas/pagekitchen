<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Antispam\Services;

use PageKitchen\Core\ClientConnection;
use PageKitchen\Core\Session;

/**
 * The anti-spam decision pipeline behind the plugin's hook contract.
 *
 * Integrating forms never touch the individual services. They render the
 * HTML `formFields` produces, hand every POST to `gate` before validation,
 * and hand validated submissions to `screen`. The pipeline owns the layer
 * ordering, because the ordering is the security design:
 *
 *   gate:   throttle → nonce → honeypot
 *   screen: captcha → content scoring
 *
 * Throttling is the outermost gate so every POST attempt costs budget before
 * anything else is even looked at. Captcha and scoring run after validation
 * because scoring input that fails validation anyway would be wasted work,
 * and a passing captcha is the stronger signal and so runs first.
 *
 * Verdict arrays are the contract:
 *   `['verdict' => 'pass']`                         — continue normally
 *   `['verdict' => 'drop']`                          — pretend success, deliver nothing
 *   `['verdict' => 'reject', 'status' => …, 'message' => …]` — honest refusal
 *   `['verdict' => 'throttle', 'status' => 429, 'message' => …]` — volume cap
 */

final class Pipeline
{
    // The honeypot is invisible to normal visitors through the plugin's
    // stylesheet; only bots that parse the form carelessly fill it.
    public const HONEYPOT_FIELD = 'website';
    public const TOKEN_FIELD = 'as_token';

    public function __construct(
        private string $appRoot,
        private array $config,
        private Session $session,
        // Core-owned trusted proxy list, wired by the bootstrap. Client
        // address resolution is shared infrastructure: every feature must
        // see the same client or throttles and audits stop agreeing.
        private array $trustedProxies = [],
    ) {}

    /** HTML the integrating form renders inside its <form>: protection fields. */
    public function formFields(): string
    {
        $html = '<input type="hidden" name="' . self::TOKEN_FIELD . '" value="'
            . htmlspecialchars($this->tokens()->token(), ENT_QUOTES, 'UTF-8') . '">';
        $html .= '<div class="pk-as-hp" aria-hidden="true">'
            . '<label>Website <input type="text" name="' . self::HONEYPOT_FIELD . '" value="" tabindex="-1" autocomplete="off"></label>'
            . '</div>';
        $html .= $this->captcha()->widgetHtml();
        return $html;
    }

    /**
     * Pre-validation screening of one POST. Every attempt costs throttle
     * budget whatever happens next, so a hammering bot caps itself even when
     * it never produces a valid submission.
     */
    public function gate(array $post, array $server): array
    {
        $ip = ClientConnection::ip($server, $this->trustedProxies);

        $verdict = (new Throttle($this->appRoot, $this->config))->checkAndRecord($ip);
        if (!$verdict['ok']) {
            return [
                'verdict' => 'throttle',
                'status' => 429,
                'message' => 'Too many messages have been sent recently. Please try again later.',
            ];
        }

        $verdict = $this->tokens()->consumeToken($post[self::TOKEN_FIELD] ?? null);
        if (!$verdict['ok']) {
            $message = match ($verdict['reason']) {
                'too_fast' => 'The form was submitted too quickly. Please try again.',
                'expired' => 'The form has expired. Please submit it again.',
                default => 'The form security token is invalid. Please try again.',
            };
            return ['verdict' => 'reject', 'status' => 403, 'message' => $message];
        }

        // A filled honeypot is a bot by construction: quarantine the payload
        // and report success so the bot learns nothing. The integrating form
        // turns the `drop` verdict into its own fake-success flow.
        if (trim((string)($post[self::HONEYPOT_FIELD] ?? '')) !== '') {
            $this->quarantine()->add($this->stringValues($post), ['honeypot'], 0, $ip);
            return ['verdict' => 'drop'];
        }

        return ['verdict' => 'pass', 'ip' => $ip];
    }

    /**
     * Post-validation screening of one submission. A rejection here is an
     * honest answer: a false positive is a real customer, and pretending
     * success would lose them silently.
     */
    public function screen(array $post, array $values, array $server, string $contentField = 'message'): array
    {
        $ip = ClientConnection::ip($server, $this->trustedProxies);

        // Captcha is the optional escape hatch: inactive unless fully
        // configured, and failing closed when it is.
        $captcha = $this->captcha();
        if ($captcha->enabled() && !$captcha->verify($post[$captcha->fieldName()] ?? null, $ip)) {
            return [
                'verdict' => 'reject',
                'status' => 403,
                'message' => 'The captcha verification failed. Please try again.',
            ];
        }

        // The keyword default lives in code, not only in the example config,
        // so a site that never tunes the antispam section is still protected.
        $keywords = (array)($this->config['spam_keywords'] ?? ['crypto', 'bitcoin', 'casino', 'viagra', 'cialis', 'backlink']);
        $assessment = (new Scorer($keywords, $contentField))->score($values);
        $threshold = max(0, (int)($this->config['spam_score_threshold'] ?? 4));
        if ($threshold > 0 && $assessment['score'] >= $threshold) {
            $this->quarantine()->add($values, $assessment['reasons'], $assessment['score'], $ip);
            return [
                'verdict' => 'reject',
                'status' => 422,
                'message' => 'Your message could not be sent because it looks like spam. If it is genuine, please remove links or reword it and try again.',
            ];
        }

        return ['verdict' => 'pass'];
    }

    /** Read-only operational state for diagnostics and future admin UI. */
    public function stats(): array
    {
        return [
            'throttle' => (new Throttle($this->appRoot, $this->config))->stats(),
            'quarantine_count' => $this->quarantine()->count(),
        ];
    }

    /** Captcha answering for protected forms — the `captcha` section. */
    public function captcha(): Captcha
    {
        // The session matters only to the self-hosted challenge provider;
        // the third-party providers verify against their own endpoints.
        return new Captcha(is_array($this->config['captcha'] ?? null) ? $this->config['captcha'] : [], null, $this->session, 'form');
    }

    /**
     * Captcha answering for the login hooks — the independent
     * `login_captcha` section. Surfaces configure separately on purpose:
     * an operator can protect forms, login, or both, with different
     * providers when that serves them — a third-party wall on the public
     * form and the self-hosted no-JavaScript challenge on login, say.
     */
    public function loginCaptcha(): Captcha
    {
        return new Captcha(is_array($this->config['login_captcha'] ?? null) ? $this->config['login_captcha'] : [], null, $this->session, 'login');
    }

    private function tokens(): Tokens
    {
        return new Tokens(
            $this->session,
            max(0, (int)($this->config['min_fill_seconds'] ?? 4)),
            max(60, (int)($this->config['max_token_age_seconds'] ?? 7200)),
        );
    }

    private function quarantine(): Quarantine
    {
        return new Quarantine($this->appRoot, $this->config);
    }

    /** Raw POST input reduced to plain strings for the quarantine log. */
    private function stringValues(array $post): array
    {
        $values = [];
        foreach ($post as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $values[$key] = $value;
            }
        }
        return $values;
    }
}
