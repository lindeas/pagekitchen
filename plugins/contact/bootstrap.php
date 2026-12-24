<?php
// SPDX-License-Identifier: GPL-2.0-or-later

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Response;
use PageKitchen\Plugins\Contact\Controllers\ContactController;

/**
 * Contact plugin bootstrap.
 *
 * The plugin owns the contact feature's form: route, view, validation, and
 * delivery. Spam protection is not part of it — the controller fires the
 * `antispam.*` hook contract and honors the verdicts, so protection comes
 * from whatever implements that contract (the bundled antispam plugin) and
 * the form works unprotected when nothing does.
 */

// A reachable form needs a visible entry point, so the plugin appends its
// page to the main navigation by default. `contact.navigation_label` renames
// the entry and an empty label disables it for sites that place their own
// link. An entry already present in the configured navigation — anything
// pointing at the contact path — is never duplicated.
pk_register_filter('navigation.items', static function (array $items, array $context): array {
    $kernel = $context['kernel'] ?? null;
    if (!$kernel instanceof Kernel || $kernel->plugins()?->isLoaded('contact') !== true) {
        return $items;
    }
    $label = trim((string)$kernel->config()->get('contact.navigation_label', 'Contact'));
    if ($label === '') {
        return $items;
    }
    foreach ($items as $item) {
        if (is_array($item) && trim((string)($item['path'] ?? '')) === 'contact') {
            return $items;
        }
    }
    $items[] = ['label' => $label, 'path' => 'contact'];
    return $items;
});

pk_register_plugin_route('contact', 'contact', [
    'methods' => ['GET', 'POST'],
    'dispatcher' => static function (string $action, array $context): Response {
        $kernel = $context['kernel'] ?? null;
        if (!$kernel instanceof \PageKitchen\Core\Kernel) {
            return new Response('Contact plugin context is unavailable', 500);
        }
        return (new ContactController($kernel))->handle($action);
    },
]);
