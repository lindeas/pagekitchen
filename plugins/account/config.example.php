<?php
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Account plugin configuration example.
 *
 * Copy to config/plugins/account.conf.php in a deployment and adjust. Every
 * key has a secure code default, so the file is optional unless a value
 * needs changing.
 */
return [
    // Password policy shared by every self-service credential flow —
    // registration and reset enforce the same rules, because they protect
    // the same accounts. The minimum matches the operator provisioning tool
    // so all account creation paths enforce the same floor; the maximum is
    // a denial-of-service bound on the hashing cost, not a user-facing
    // restriction.
    'password_min_length' => 12,
    'password_max_length' => 1024,

    'register' => [
        // Master switch for public self-service registration. When false the
        // route renders a clean unavailable notice instead of the form.
        'enabled' => true,

        // Navigation entry label; empty disables the entry for sites that
        // place their own link.
        'navigation_label' => 'Register',

        // Verification tokens are single-use and expire after this many
        // seconds. 24 hours gives a slow mailbox time without keeping the
        // attack window open long.
        'token_ttl' => 86400,

        // How accounts get their username. 'auto' derives one from the email
        // address and the visitor never sees the question; 'choose' adds a
        // username field to the form and the visitor picks their own, with
        // the minimum length below. The provider's own rules always apply:
        // lowercase letters, digits, dot, dash, underscore, at most 64
        // characters, starting with a letter or digit.
        'username_mode' => 'auto',
        'username_min_length' => 3,

        // Roles every self-registered account starts with. Keep this empty
        // or minimal — anything powerful here is one form submission away
        // from any visitor.
        'default_roles' => [],

        // When someone registers with an address that already has an
        // established account, the owner receives a security notice by
        // email. The notice is the default because it alerts the owner to
        // probing and signposts forgetful owners to the sign-in page; the
        // account itself is never touched either way.
        'security_notice' => true,

        // URL of the site's terms page. When set, the form shows a required
        // acceptance checkbox linking to it; empty means no acceptance step.
        'terms_url' => '',

        // Registration attempts are throttled per source address and in
        // aggregate. Setting a limit to zero disables only that budget.
        'throttle_attempts' => 5,
        'throttle_global_attempts' => 100,
        'throttle_window' => 3600,
        'throttle_max_entries' => 1000,
        'throttle_file' => 'data/account/register-attempts.json',
    ],

    'reset' => [
        // Master switch for password reset. Independent of registration:
        // operator-provisioned accounts need recovery even on sites that
        // never open public registration. When false the routes render a
        // clean unavailable notice.
        'enabled' => true,

        // Reset tokens are single-use and expire after this many seconds.
        // One hour is short because the link is the whole proof of address
        // control — unlike verification, no account activation rides on it
        // arriving within a workday.
        'token_ttl' => 3600,

        // Reset requests are throttled per source address and in aggregate,
        // with a store separate from registration so the two flows never
        // share one budget. Setting a limit to zero disables only that
        // budget.
        'throttle_attempts' => 5,
        'throttle_global_attempts' => 100,
        'throttle_window' => 3600,
        'throttle_max_entries' => 1000,
        'throttle_file' => 'data/account/reset-attempts.json',
    ],

    'profile' => [
        // Master switch for authenticated profile and security management.
        // When false the routes render a clean unavailable notice.
        'enabled' => true,

        // Email-change verification tokens are single-use and expire after
        // this many seconds. 24 hours matches the registration verification
        // lifetime: the link travels to a mailbox the owner may not read
        // immediately, and the pending change is visible on the security
        // overview meanwhile.
        'email_token_ttl' => 86400,
    ],

    'lifecycle' => [
        // Master switch for self-service deactivation, reactivation, and
        // deletion. When false the routes render a clean unavailable notice
        // and a deactivated account's sign-in simply fails without any
        // reactivation offer.
        'enabled' => true,

        // Progressive deactivation cooldown in hours, indexed by completed
        // deactivate-reactivate cycles: the first deactivation is always
        // free, and every further cycle inside the reset window raises the
        // waiting period before the account may deactivate again. The last
        // value repeats once the list is exhausted. The progression prices
        // casual cycling — visibility dodging — without punishing a single
        // honest pause.
        'cooldown_hours' => [0, 24, 168, 720],

        // Completed cycles older than this many days no longer count toward
        // the progression. An account that stays active through the window
        // starts over.
        'reset_after_days' => 90,
    ],
];
