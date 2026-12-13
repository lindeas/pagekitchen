<?php
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Breadcrumbs plugin.
 *
 * Builds a Home › … › page trail from the request path. Every rendered page
 * gets one — including top-level and plugin pages, so contact-like routes
 * still show "Home › Contact". Titles come from the content repository;
 * segments without a content item fall back to a humanized slug. Only the
 * homepage itself renders no trail, since it is the root of the hierarchy.
 * Core provides only the `layout.breadcrumbs` insertion point. The plugin
 * ships its own default presentation — a working feature must look complete
 * out of the box; themes only enhance it.
 */

// The default stylesheet is small and theme-neutral: colors inherit and
// emphasis comes from structure and weight, so it sits correctly on any theme.
pk_register_filter('assets.styles', static function (array $styles): array {
    $styles[] = pk_plugin_asset_path('breadcrumbs', 'assets/breadcrumbs.css');
    return $styles;
});

pk_register_filter('layout.breadcrumbs', static function (string $html, array $context): string {
    $kernel = $context['kernel'] ?? null;
    $request = $context['request'] ?? null;
    if (!$kernel instanceof \PageKitchen\Core\Kernel || !$request instanceof \PageKitchen\Core\Request) {
        return $html;
    }

    $path = trim($request->path, '/');
    // The homepage and plugin routes have no content hierarchy to show.
    if ($path === '') {
        return $html;
    }

    $segments = explode('/', $path);
    $items = [];
    $cumulative = '';
    foreach ($segments as $index => $segment) {
        $cumulative = $cumulative === '' ? $segment : $cumulative . '/' . $segment;
        $page = $kernel->content()->find($cumulative);
        $title = $page !== null
            ? trim((string)($page['meta']['title'] ?? ''))
            : '';
        if ($title === '') {
            // No content item here — humanize the slug segment instead.
            $title = ucfirst(str_replace('-', ' ', $segment));
        }
        $items[] = [
            'title' => $title,
            'path' => $cumulative,
            'current' => $index === count($segments) - 1,
        ];
    }

    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    $out = '<nav class="breadcrumbs" aria-label="Breadcrumb"><ol>';
    $out .= '<li><a href="' . $escape($kernel->urlFor('')) . '">Home</a></li>';
    foreach ($items as $item) {
        if ($item['current']) {
            $out .= '<li aria-current="page">' . $escape($item['title']) . '</li>';
        } else {
            $out .= '<li><a href="' . $escape($kernel->urlFor($item['path'])) . '">' . $escape($item['title']) . '</a></li>';
        }
    }
    return $html . $out . '</ol></nav>';
});
