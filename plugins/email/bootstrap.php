<?php
// SPDX-License-Identifier: GPL-2.0-or-later

use PageKitchen\Core\Kernel;
use PageKitchen\Plugins\Email\Services\Mailer;

/**
 * Email plugin bootstrap.
 *
 * The plugin implements one documented contract any plugin can use without
 * coupling to its classes: fire the `email.send` filter, pass the kernel
 * and the message spec, and read the result. When this plugin is disabled
 * the filter passes its initial result through untouched — sent false,
 * status unavailable — and the consuming plugin decides what undelivered
 * mail means for its own flow. No plugin ever references these classes.
 *
 *   email.send — filter: deliver one templated message.
 *       value: result array, initially
 *              ['sent' => false, 'status' => 'unavailable', 'message_id' => null, 'error' => string]
 *       context: kernel, message — spec keys to, subject, template, variables;
 *                optional reply_to, templates_dirs, site_name, headers, source
 *
 *   email.before_send — filter: pre-delivery suppression (bounce lists,
 *       rate caps). value: ['send' => true]; return it with 'send' false
 *       and a suppression_reason to veto. context: to, template, spec
 *
 *   email.after_send — action: observability for every terminal outcome
 *       (sent, failed, spooled, suppressed). context keys: to, template,
 *       status, error, message_id
 *
 * The result statuses a consumer may see:
 *   sent        — the transport accepted the message
 *   spooled     — transport failed; the rendered envelope is queued for retry
 *   failed      — input invalid or transport failed with no spool configured
 *   suppressed  — a before_send listener vetoed delivery
 *   unavailable — no email provider is enabled (pass-through default)
 */

/** Build the mailer for the current request from kernel state. */
function email_mailer(Kernel $kernel): Mailer
{
    return Mailer::fromConfig(
        $kernel->root(),
        (array)$kernel->config()->get('email', []),
    );
}

pk_register_filter('email.send', static function (array $result, array $context): array {
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('email') !== true) {
        return $result;
    }
    // Once a provider has answered, later listeners observing the chain must
    // not re-send the message; the first answer stands.
    if (($result['status'] ?? 'unavailable') !== 'unavailable') {
        return $result;
    }
    $message = (array)($context['message'] ?? []);
    try {
        return email_mailer($kernel)->send($message);
    } catch (\Throwable $e) {
        // Provider failures surface as a result, never as an exception
        // escaping into the consumer's flow.
        return ['sent' => false, 'status' => 'failed', 'message_id' => null, 'error' => $e->getMessage()];
    }
});
