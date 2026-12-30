<?php
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Authentication plugin configuration example.
 *
 * Copy this file to `config/plugins/auth.conf.php` in a deployment and adjust
 * it. The plugin is active only when the core capability is also enabled in
 * `config/pagekitchen.conf.php`:
 *
 *     'auth' => ['enabled' => true],
 *
 * Secure code defaults mean no accounts and therefore no possible logins.
 * Generate a password hash without putting the password in shell history:
 *
 *     read -s -p 'Password: ' password; printf '\n'; printf '%s' "$password" | php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT), PHP_EOL;'; unset password
 *
 * Store only the generated hash here, never the plain password. Larger
 * products normally provide accounts through the documented account filters
 * instead of this static list.
 */

return [
    // Owner-managed accounts. Entries may be keyed by username or written as
    // a list with an explicit `username` key. `id` is the stable opaque session
    // identity; it should not change when profile data changes.
    'users' => [
        // 'admin' => [
        //     'id' => 'admin',
        //     'password_hash' => '$2y$...',
        //     'display_name' => 'Site administrator',
        //     'roles' => ['admin'],
        //     'active' => true,
        //     'data' => [],
        // ],
    ],

    // The automatic main-navigation entry. An empty string disables it when
    // the site places its own login link.
    'navigation_label' => 'Log in',

    'session' => [
        // Idle lifetime in seconds for every authenticated session. Default:
        // 2 hours. Remember-me users hit the same timeout and resume
        // transparently through their token chain.
        'lifetime' => 7200,
        // Periodic session-id rotation interval in seconds. Default: 30 minutes.
        'regenerate_interval' => 1800,
        // How often revocation state is checked against the account provider.
        'revalidate_interval' => 30,
    ],

    'remember' => [
        // Persistent "remember me" login through rotating selector/validator
        // token chains. Default: enabled.
        'enabled' => true,
        // Chain lifetime in seconds, sliding forward at every rotation.
        // Default: 30 days.
        'lifetime' => 2592000,
        // Race window in seconds for concurrent consumers of one cookie jar —
        // a browser restoring many tabs at once must not read as cookie theft.
        'rotation_grace' => 30,
        // Private static-first token storage. The path must stay below data/
        // and must not resolve into public_html through a symlink. Database-
        // backed products replace the whole store through the documented
        // auth.remember.store filter instead of this file.
        'store_file' => 'data/auth/remember-tokens.json',
    ],

    'login' => [
        // Optional address policy for the login flow itself. Both lists take
        // exact addresses or CIDR ranges and default to empty — no policy at
        // all. Denied addresses never reach verification or the throttle
        // store, and the failure hook audits each attempt as 'denied'. The
        // deny list wins first; a non-empty allow list then bars every
        // address it does not contain. Entries behind reverse proxies match
        // the resolved client address, not the proxy.
        // A single address or range may be written as a plain string instead
        // of a one-element array; both forms mean the same.
        // 'ip_deny' => ['203.0.113.10', '198.51.100.0/24'],
        // 'ip_allow' => ['192.0.2.0/24'],
        // File-backed attempt budgets. Zero disables that individual budget;
        // the defaults are intentionally conservative.
        // username+IP attempts per window:
        'throttle_attempts' => 5,
        // all usernames from one IP per window (password-spraying budget):
        'throttle_ip_attempts' => 10,
        // all login attempts site-wide per window (circuit breaker):
        'throttle_global_attempts' => 100,
        'throttle_window' => 900,
        // Maximum pair/IP buckets kept at once. Values below 100 are raised to
        // 100 so attacker-chosen keys cannot make the store unbounded.
        'throttle_max_entries' => 1000,
        // Private runtime state. The path must stay below data/ and must not
        // resolve into public_html through a symlink.
        'throttle_file' => 'data/auth/login-attempts.json',
        // Optional humanity proof: after this many recent failures from one
        // address the login form renders a captcha widget and verification
        // must pass before credentials are even checked. Default: 0 — the
        // requirement is disabled, because captcha trades the no-JavaScript
        // baseline and loads third-party scripts. The proof stays inert
        // unless a providing plugin answers the documented captcha hooks —
        // the antispam plugin does when its own captcha keys are configured.
        // Counting shares the per-address failure history above, so the
        // threshold keeps working even with every throttle budget zeroed.
        'captcha_after_failures' => 0,
    ],
];
