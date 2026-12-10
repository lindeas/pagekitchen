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
    ],
    'theme' => 'base',
    'routing' => ['mode' => 'query'],
    'database' => ['enabled' => false],
    'auth' => ['enabled' => false],
    'plugins' => ['enabled' => []],
];
