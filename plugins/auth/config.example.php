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
        // Idle lifetime in seconds for a normal login. Default: 2 hours.
        'lifetime' => 7200,
        // Idle lifetime in seconds when "remember me" is checked. Default: 30 days.
        'remember_me_lifetime' => 2592000,
        // Periodic session-id rotation interval in seconds. Default: 30 minutes.
        'regenerate_interval' => 1800,
        // How often revocation state is checked against the account provider.
        'revalidate_interval' => 30,
    ],

    'login' => [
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
    ],
];
