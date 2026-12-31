<?php
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Contact plugin configuration example.
 *
 * Copy this file to `config/plugins/contact.conf.php` in a deployment and
 * adjust. Spam protection is configured separately in the antispam plugin's
 * own configuration — see `plugins/antispam/config.example.php`. Delivery
 * transport, sender identity, spooling, and retry belong to the email
 * plugin — see `plugins/email/config.example.php`. This file owns only what
 * is genuinely contact-specific.
 */

return [
    // Where messages are delivered. Must be a valid email address; without
    // it the form reports that delivery is not configured.
    'recipient' => '',

    // Label of the automatic navigation entry. Empty string disables the
    // entry, for sites that place their own contact link in the navigation.
    'navigation_label' => 'Contact',
];
