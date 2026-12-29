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
        // Branding belongs to the active theme: empty strings use the theme's
        // conventional assets/favicon.* and assets/logo.* files (the favicon
        // falls back to the logo). Set explicit paths only to override the theme.
        'favicon' => '',
        // Icon-only brand mark shown next to the site name. Empty string uses the theme.
        'logo_icon' => '',
        // Optional Open Graph image. Accepts an absolute URL or app-relative path.
        'image' => '',
    ],
    'navigation' => [
        ['label' => 'About', 'path' => 'about'],
        ['label' => 'Features', 'path' => 'features'],
        ['label' => 'Docs', 'path' => 'docs'],
        ['label' => 'Resources', 'path' => 'resources'],
        // Points at the shipped contact content page; the contact plugin
        // never duplicates a navigation entry that already leads there.
        ['label' => 'Contact', 'path' => 'contact'],
    ],
    // Everything the footer renders. Each key has a matching footer.* hook.
    'footer' => [
        'text' => 'Powered by',
        'credit' => 'PageKitchen',
        'credit_url' => 'https://github.com/lindeas/pagekitchen',
        'navigation' => [
            ['label' => 'Docs', 'path' => 'docs'],
        ],
        // Optional license text/link shown beside the footer credit. Set to [] to hide it.
        'license' => ['label' => 'GPL-2.0-or-later', 'path' => 'license'],
        // Optional copyright notice. `to` may be null to use the current year.
        'copyright' => ['owner' => 'Lindeas', 'from' => 2026, 'to' => null],
    ],
    // Optional external profile links shown in the footer; each needs a label, an icon, or both.
    'social_links' => [],
    'theme' => 'base',
    'routing' => ['mode' => 'query'],
    // Exact IPs or CIDR ranges of reverse proxies allowed to speak for the
    // real client. Empty means no peer is trusted, so client-supplied
    // X-Forwarded-* headers are ignored everywhere — the safe default.
    'request' => ['trusted_proxies' => []],
    'database' => ['enabled' => false],
    'auth' => ['enabled' => false],
    'plugins' => ['enabled' => []],
];
