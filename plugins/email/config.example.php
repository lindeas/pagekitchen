<?php
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Email plugin configuration example.
 *
 * Copy to `config/plugins/email.conf.php` in a deployment and adjust. Every
 * key has a secure code default, so a deployment without this file still
 * sends through the host MTA with spooling enabled.
 *
 * Runtime state lives below `data/` and is never web-accessible:
 *   data/email-spool/   — rendered envelopes awaiting retry (private content)
 *   data/email-outbox/  — the file transport's development sink
 */
return [
    // Delivery transport: 'mail' hands messages to the host MTA through the
    // PHP mail function; 'file' writes them as .eml files into outbox_dir for
    // development and tests. Anything else fails every send rather than
    // pretending a fallback the operator never configured.
    'transport' => 'mail',

    // Sender identity for transactional mail. The default when empty is a
    // no-reply address on the request host. The address must align with the
    // sending domain for deliverability (SPF, DKIM, DMARC are MTA concerns
    // outside this plugin's reach).
    'from' => 'no-reply@example.com',

    // Site name rendered into the HTML layout header and footer.
    'site_name' => '',

    // Retry queue for failed deliveries. When enabled (default), a failed
    // send is spooled and retried with exponential backoff: base seconds,
    // doubling each attempt, capped at one hour, for at most retry_attempts
    // tries. Exhausted entries move to the spool's dead/ directory for the
    // operator — mail is never silently discarded. Disable only when the
    // deployment deliberately wants immediate failure.
    'spool' => true,
    'spool_dir' => 'data/email-spool',
    'retry_attempts' => 8,
    'retry_base_seconds' => 60,

    // The file transport's output directory.
    'outbox_dir' => 'data/email-outbox',
];
