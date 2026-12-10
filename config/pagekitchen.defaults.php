<?php
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Safe static-first defaults.
 * Local deployments override selected keys in `pagekitchen.conf.php`, which
 * is intentionally not committed to the repository.
 */

return [
    'site' => [
        'name' => 'PageKitchen',
        'slogan' => 'A lightweight PHP web foundation',
        'base_url' => 'http://localhost:8000',
        'language' => 'en',
        // `favicon` and `logo_icon` are paths below the application base path, not full URLs.
        'favicon' => 'assets/favicon.svg',
        // Icon-only brand mark shown next to the site name. Empty string omits it.
        'logo_icon' => 'assets/icon.svg',
        // Optional Open Graph image. Accepts an absolute URL or app-relative path.
        'image' => '',
        // Plain-text footer line. Set to an empty string to omit it.
        'footer_text' => 'Powered by PageKitchen.',
    ],
    'navigation' => [
        ['label' => 'About', 'path' => 'about'],
        ['label' => 'Services', 'path' => 'services'],
        ['label' => 'Pricing', 'path' => 'pricing'],
        ['label' => 'Resources', 'path' => 'resources'],
        ['label' => 'Contact', 'path' => 'contact'],
    ],
    'theme' => 'base',
    'routing' => ['mode' => 'query'],
    'database' => ['enabled' => false],
    'auth' => ['enabled' => false],
    'plugins' => ['enabled' => []],
];
