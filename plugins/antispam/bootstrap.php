<?php
// SPDX-License-Identifier: GPL-2.0-or-later

use PageKitchen\Core\Kernel;
use PageKitchen\Plugins\Antispam\Services\Pipeline;

/**
 * Antispam plugin bootstrap.
 *
 * The plugin owns no routes and renders no pages. It implements a hook
 * contract that any form plugin can use without coupling to this plugin's
 * classes: fire the filters, pass the documented context, and honor the
 * verdicts. When the plugin is disabled the same filters pass their default
 * values through untouched, so integrating forms keep working unprotected.
 *
 *   antispam.fields — filter: appends protection HTML for a form.
 *       value: HTML string, initially empty
 *       context: kernel, form (the form's identifier)
 *
 *   antispam.gate — filter: pre-validation screening of one POST.
 *       value: verdict array, initially ['verdict' => 'pass']
 *       context: kernel, form, post (raw POST input)
 *
 *   antispam.screen — filter: post-validation content screening.
 *       value: verdict array, initially ['verdict' => 'pass']
 *       context: kernel, form, post, values (validated fields),
 *                content_field (which key holds the long text)
 *
 * The plugin also answers the auth plugin's optional login-captcha hooks,
 * served from the independent `login_captcha` configuration section so the
 * two surfaces never switch each other on. No coupling exists either way:
 * auth fires documented filters and honors the pass-through defaults, and
 * this plugin never references auth classes.
 */

/** Build the pipeline for the current request from kernel state. */
function antispam_pipeline(Kernel $kernel): Pipeline
{
    return new Pipeline(
        $kernel->root(),
        (array)$kernel->config()->get('antispam', []),
        $kernel->session(),
        $kernel->trustedProxies(),
    );
}

pk_register_filter('antispam.fields', static function (string $html, array $context): string {
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('antispam') !== true) {
        return $html;
    }
    return $html . antispam_pipeline($kernel)->formFields();
});

pk_register_filter('antispam.gate', static function (array $verdict, array $context): array {
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('antispam') !== true || ($verdict['verdict'] ?? 'pass') !== 'pass') {
        return $verdict;
    }
    $post = (array)($context['post'] ?? []);
    $server = $kernel->request()?->server ?? [];
    return antispam_pipeline($kernel)->gate($post, $server);
});

pk_register_filter('antispam.screen', static function (array $verdict, array $context): array {
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('antispam') !== true || ($verdict['verdict'] ?? 'pass') !== 'pass') {
        return $verdict;
    }
    $post = (array)($context['post'] ?? []);
    $values = (array)($context['values'] ?? []);
    $contentField = (string)($context['content_field'] ?? 'message');
    $server = $kernel->request()?->server ?? [];
    return antispam_pipeline($kernel)->screen($post, $values, $server, $contentField);
});

// An enabled captcha loads third-party widget JavaScript, so the plugin
// widens the content security policy for exactly the configured provider's
// domains and nowhere else. When no captcha is configured the policy passes
// through untouched.
pk_register_filter('security.headers', static function (array $headers, array $context): array {
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('antispam') !== true) {
        return $headers;
    }
    $pipeline = antispam_pipeline($kernel);
    $domains = [];
    foreach ([$pipeline->captcha(), $pipeline->loginCaptcha()] as $surface) {
        if ($surface->enabled()) {
            $domains = array_merge($domains, $surface->cspDomains());
        }
    }
    $domains = array_unique($domains);
    if ($domains === [] || empty($headers['Content-Security-Policy'])) {
        return $headers;
    }
    $domains = implode(' ', $domains);
    $headers['Content-Security-Policy'] = preg_replace(
        '/script-src /',
        'script-src ' . $domains . ' ',
        (string)$headers['Content-Security-Policy'],
        1
    );
    // The widget renders inside a provider frame; frame-src needs the same
    // domains and does not exist in the default policy, so it is appended.
    $headers['Content-Security-Policy'] .= '; frame-src ' . $domains;
    return $headers;
});

// The honeypot field must be invisible without inline styles, which the
// content security policy forbids, so the hiding rules ship as a stylesheet.
pk_register_filter('assets.styles', static function (array $styles, array $context): array {
    $kernel = $context['kernel'] ?? null;
    if ($kernel instanceof Kernel && $kernel->plugins()?->isLoaded('antispam') === true) {
        $styles[] = pk_plugin_asset_path('antispam', 'assets/antispam.css');
    }
    return $styles;
});

/**
 * Login widget markup for the auth plugin's humanity-proof requirement.
 * The auth plugin decides WHEN the proof is required — only it knows the
 * address's failure count; this plugin owns only the provider markup.
 * Captcha disabled here means the filter passes its empty default through,
 * which leaves the login form exactly as if nobody listened.
 */
pk_register_filter('auth.login.captcha_widget', static function (string $html, array $context): string {
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('antispam') !== true) {
        return $html;
    }
    return $html . antispam_pipeline($kernel)->loginCaptcha()->widgetHtml();
});

/**
 * Login captcha verification. The contract the auth plugin documents: null
 * means no provider is present and the requirement stays inert, exactly
 * boolean true passes, anything else fails closed. A deployment with captcha
 * disabled here is not a provider, so the value passes through untouched —
 * including a boolean another listener may already have set.
 */
pk_register_filter('auth.login.captcha_verify', static function ($verdict, array $context) {
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('antispam') !== true) {
        return $verdict;
    }
    $captcha = antispam_pipeline($kernel)->loginCaptcha();
    if (!$captcha->enabled()) {
        return $verdict;
    }
    $post = is_array($context['post'] ?? null) ? $context['post'] : [];
    $ip = is_string($context['ip'] ?? null) ? $context['ip'] : '';
    return $captcha->verify($post[$captcha->fieldName()] ?? null, $ip);
});
