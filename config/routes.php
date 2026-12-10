<?php
// SPDX-License-Identifier: GPL-2.0-or-later

use PageKitchen\Controllers\ContactController;
use PageKitchen\Controllers\PageController;
use PageKitchen\Controllers\ResourceController;
use PageKitchen\Controllers\SeoController;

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
