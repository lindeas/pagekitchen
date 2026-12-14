<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Contact\Services;

/**
 * Shared path-safety helpers for the contact plugin's runtime data.
 *
 * Spooled messages, throttle state, and quarantine entries are private data.
 * Their storage paths come from configuration, so every writer must answer
 * one question the same way: is this path inside the public document root?
 * The check lives in exactly one place so a future hardening cannot fix one
 * writer and forget the others.
 */

final class ContactPaths
{
    /** Private runtime data must never be web-accessible files. */
    public static function isPublicPath(string $appRoot, string $path): bool
    {
        $publicRoot = self::normalize(str_replace('\\', '/', $appRoot . '/public_html'));
        $path = self::normalize(str_replace('\\', '/', $path));
        return $path === $publicRoot || str_starts_with($path, $publicRoot . '/');
    }

    /** Resolve dot segments enough for a boundary check before the path exists. */
    public static function normalize(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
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
