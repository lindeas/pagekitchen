<?php
// SPDX-License-Identifier: GPL-2.0-or-later

use PageKitchen\Controllers\ContactController;
use PageKitchen\Controllers\PageController;
use PageKitchen\Controllers\ResourceController;
use PageKitchen\Controllers\SeoController;

/**
 * Core route table.
 *
 * Exact routes are matched before plugin prefixes and `{slug}` content
 * placeholders. Routes may either be a controller callable pair or an array
 * with explicit `handler` and `methods` keys.
 */

return [
    '/' => [PageController::class, 'home'],
    '/sitemap.xml' => [SeoController::class, 'sitemap'],
    '/robots.txt' => [SeoController::class, 'robots'],
    '/resources' => [ResourceController::class, 'index'],
    '/contact' => [ContactController::class, 'show'],
    '/contact-submit' => [
        'handler' => [ContactController::class, 'submit'],
        'methods' => ['POST'],
    ],
    '/resources/{slug}' => [ResourceController::class, 'show'],
    '/{slug}' => [PageController::class, 'show'],
];
