#!/usr/bin/env php
<?php
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Email spool worker.
 *
 * Retries queued deliveries through the configured transport and reports
 * the outcome. Static-first means no daemon: the reliable trigger is cron,
 * for example every five minutes:
 *
 *   every five minutes: php /path/to/plugins/email/scripts/spool-drain.php
 *
 * Successful web sends also run a small opportunistic drain, so cron is the
 * backstop rather than the only mechanism. Overlapping workers cannot
 * double-deliver because entries are claimed by atomic rename.
 *
 * Usage:
 *   php plugins/email/scripts/spool-drain.php [--budget=25] [--stats]
 */

// PAGEKITCHEN_ROOT overrides the default root for non-standard deployments
// and tests; the script otherwise lives three levels below the root.
$root = getenv('PAGEKITCHEN_ROOT') !== false ? rtrim((string)getenv('PAGEKITCHEN_ROOT'), '/') : dirname(__DIR__, 3);
require $root . '/app/bootstrap.php';

use PageKitchen\Core\Kernel;
use PageKitchen\Plugins\Email\Services\Mailer;

$options = getopt('', ['budget::', 'stats', 'help']);
if (isset($options['help'])) {
    echo "Usage:\n"
        . "  php plugins/email/scripts/spool-drain.php [--budget=25] [--stats]\n";
    exit(0);
}

$kernel = Kernel::boot($root);
$config = (array)$kernel->config()->get('email', []);
$mailer = Mailer::fromConfig($root, $config);

if (isset($options['stats'])) {
    $stats = $mailer->spoolStats();
    echo "pending: {$stats['pending_count']}, dead: {$stats['dead_count']}\n";
    foreach ($stats['dead'] as $entry) {
        if (($entry['corrupt'] ?? false) === true) {
            // Corrupt entries carry no recipient or error — nothing parseable
            // survived — so they report as what they are: evidence on disk.
            echo "  corrupt {$entry['id']}: unparseable entry, inspect the file in the dead directory\n";
            continue;
        }
        echo "  dead {$entry['id']} to {$entry['to']} after {$entry['attempts']} attempts: {$entry['last_error']}\n";
    }
    exit($stats['dead_count'] > 0 ? 1 : 0);
}

$budget = max(1, is_numeric($options['budget'] ?? null) ? (int)$options['budget'] : 25);
$result = $mailer->drainSpool($budget);
echo "sent: {$result['sent']}, deferred: {$result['deferred']}, dead: {$result['dead']}, remaining: {$result['remaining']}\n";
exit($result['dead'] > 0 ? 1 : 0);
