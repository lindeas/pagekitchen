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
    // Optional captcha, the escape hatch for persistent targeted spam.
    // Inactive unless provider and both keys are set. Enabling it loads
    // third-party JavaScript, so the form then requires JavaScript.
    // Providers: turnstile, hcaptcha, recaptcha.
    //
    // The fourth provider, 'challenge', is self-hosted: a distorted
    // character image rendered locally (or an arithmetic question when the
    // GD extension is missing), so it needs no keys, no JavaScript, and no
    // third-party traffic. It is the lighter proof — a speed bump against
    // generic botnets, not a wall against targeted attackers with modern
    // OCR — and visual challenges are inherently inaccessible to blind
    // visitors. Choose a third-party provider when abuse is targeted and
    // persistent.
    'captcha' => [
        'provider' => '',
        'site_key' => '',
        'secret_key' => '',
    ],

    // The login surface configures independently on purpose: an operator
    // can protect forms, login, or both — with different providers when
    // that serves them, say a third-party wall on the public form and the
    // self-hosted no-JavaScript challenge on login. Same shape as above;
    // empty means the login captcha hooks go unanswered. The auth plugin
    // still decides WHEN login requires the proof — this section only
    // decides WHETHER this plugin provides it.
    'login_captcha' => [
        'provider' => '',
        'site_key' => '',
        'secret_key' => '',
    ],
];
