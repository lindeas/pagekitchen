<?php
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Antispam plugin configuration example.
 *
 * Copy this file to `config/plugins/antispam.conf.php` in a deployment and
 * adjust. Every key has a secure code default: a deployment without this
 * file is already fully protected, and only tuning requires it.
 */

return [
    // Minimum seconds between the form's first render in a session and a
    // submission. Bots submit in milliseconds; humans typing a message take
    // longer. Zero disables the floor.
    'min_fill_seconds' => 4,

    // Maximum lifetime of a form nonce. A visitor who leaves the form open
    // past this age is asked to submit again. Minimum effective value is 60.
    'max_token_age_seconds' => 7200,

    // Sliding-window POST caps per hour. Every attempt counts, including
    // rejected ones, so a bot burns its own budget. Zero disables a cap.
    // The global cap is the circuit-breaker for distributed attacks.
    'rate_limit_per_ip' => 5,
    'rate_limit_global' => 30,

    // Storage paths, relative to the application root unless absolute. Both
    // hold private data and must never resolve inside the public document
    // root; paths that would are refused.
    'throttle_store' => 'data/antispam-throttle.json',
    'quarantine_store' => 'data/antispam-quarantine.log',

    // Case-insensitive keyword fragments. Each distinct hit costs scoring
    // points no matter how often it repeats. Language and formatting
    // heuristics are deliberately absent: legitimate mail varies too much.
    'spam_keywords' => ['crypto', 'bitcoin', 'casino', 'viagra', 'cialis', 'backlink'],

    // Scoring threshold at which a submission is rejected and quarantined.
    // Zero disables scoring entirely for forms whose genuine traffic would
    // trip the keyword list.
    'spam_score_threshold' => 4,

    // Exact IPs or CIDR ranges of trusted reverse proxies. Forwarded-for
    // headers are honored only when the direct peer is in this list —
    // anything else is client-supplied and spoofable. Behind a CDN or proxy
    // this list is required for the per-IP cap to mean anything.
    'trusted_proxies' => [],

    // Optional captcha, the escape hatch for persistent targeted spam.
    // Inactive unless provider and both keys are set. Enabling it loads
    // third-party JavaScript, so the form then requires JavaScript.
    // Providers: turnstile, hcaptcha, recaptcha.
    'captcha' => [
        'provider' => '',
        'site_key' => '',
        'secret_key' => '',
    ],
];
