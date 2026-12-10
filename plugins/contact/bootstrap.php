<?php
// SPDX-License-Identifier: GPL-2.0-or-later

use PageKitchen\Core\Response;
use PageKitchen\Plugins\Contact\Controllers\ContactController;

/**
 * Contact plugin bootstrap.
 *
 * The plugin owns the whole contact feature: route, form view, validation,
 * CSRF protection, and delivery. The static core only sees one registered
 * route prefix and does not need to know how contact delivery works.
 */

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
