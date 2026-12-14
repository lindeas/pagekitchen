<?php
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Contact plugin configuration example.
 *
 * Copy this file to `config/plugins/contact.conf.php` in a deployment and
 * adjust. Spam protection is configured separately in the antispam plugin's
 * own configuration — see `plugins/antispam/config.example.php`.
 */

return [
    // Where messages are delivered. Must be a valid email address; without
    // it the form reports that delivery is not configured.
    'recipient' => '',

    // `mail` sends through PHP's configured mail() transport — production.
    // `file` writes complete messages below `spool` — development and tests.
    'transport' => 'mail',

    // Optional From address. Empty derives a no-reply address from
    // site.base_url. The visitor's address is only ever Reply-To.
    'from' => '',

    // Spool directory for the file transport, relative to the application
    // root unless absolute. The spool contains private messages and must
    // never resolve inside the public document root.
    'spool' => 'data/contact-mail',

    // Label of the automatic navigation entry. Empty string disables the
    // entry, for sites that place their own contact link in the navigation.
    'navigation_label' => 'Contact',
];
