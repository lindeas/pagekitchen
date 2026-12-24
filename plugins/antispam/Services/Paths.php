<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Antispam\Services;

/**
 * Shared path-safety helpers for the antispam plugin's runtime data.
 *
 * Throttle state and quarantine entries are private data. Their storage
 * paths come from configuration, so every writer must answer one question
 * the same way: does this path resolve inside the public document root?
 * The check lives in exactly one place so a future hardening cannot fix one
 * writer and forget the others.
 */
final class Paths
{
    /** Private runtime data must never be web-accessible files. */
    public static function isPublicPath(string $appRoot, string $path): bool
    {
        $appRoot = self::normalize(str_replace('\\', '/', $appRoot));
        $path = str_replace('\\', '/', $path);
        if (!str_starts_with($path, '/')) {
            $path = $appRoot . '/' . $path;
        }
        $path = self::normalize($path);
        $publicRoot = self::resolveNearest(self::normalize($appRoot . '/public_html'));
        $path = self::resolveNearest($path);
        // An unresolvable path is treated as unsafe: a broken symlink can be
        // a sign that the real target is being hidden from this check.
        if ($publicRoot === null || $path === null) {
            return true;
        }
        return $path === $publicRoot || str_starts_with($path, $publicRoot . '/');
    }

    /**
     * Resolve a path that may not exist yet through its nearest existing
     * ancestor. Missing trailing parts are re-appended after symlink resolution.
     */
    private static function resolveNearest(string $path): ?string
    {
        $current = self::normalize($path);
        $missing = [];
        while (!file_exists($current) && !is_link($current)) {
            $parent = dirname($current);
            if ($parent === $current) {
                break;
            }
            array_unshift($missing, basename($current));
            $current = $parent;
        }
        $real = realpath($current);
        if (!is_string($real) || $real === '') {
            return null;
        }
        $resolved = self::normalize($real);
        if ($missing !== []) {
            $resolved .= '/' . implode('/', $missing);
        }
        return self::normalize($resolved);
    }

    /** Resolve dot segments enough for a boundary check before the path exists. */
    public static function normalize(string $path): string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        return '/' . implode('/', $parts);
    }
}
