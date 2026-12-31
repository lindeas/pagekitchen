<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Account\Services;

/**
 * Path boundary for account-plugin runtime state.
 *
 * Registration throttling writes private state. Configuration may choose the
 * file, but not outside `data/`: a mistaken path or a symlink below that
 * directory must never turn abuse counters into publicly downloadable files.
 * Same discipline as the authentication storage boundary: the check resolves
 * the nearest existing ancestor instead of relying only on textual prefixes.
 */
final class AccountPaths
{
    /** Resolve a configured file path and require its real target to stay private. */
    public static function dataFile(string $appRoot, string $configured): string
    {
        $configured = trim(str_replace('\\', '/', $configured));
        if ($configured === '') {
            throw new AccountException('Account storage path is empty');
        }
        $root = realpath($appRoot) ?: self::normalize($appRoot);
        $candidate = str_starts_with($configured, '/') ? $configured : $root . '/' . $configured;
        $candidate = self::normalize($candidate);
        $dataRoot = self::normalize($root . '/data');
        if ($candidate !== $dataRoot && !str_starts_with($candidate, $dataRoot . '/')) {
            throw new AccountException('Account storage must stay below the private data directory');
        }

        // Resolve both roots through their nearest existing ancestors. This
        // permits `data` itself to be a deployment symlink to private storage,
        // while rejecting a symlink further below `data` that escapes that
        // real destination or reaches the document root.
        $realDataRoot = self::resolveNearest($dataRoot);
        $realCandidate = self::resolveNearest($candidate);
        if ($realCandidate !== $realDataRoot && !str_starts_with($realCandidate, $realDataRoot . '/')) {
            throw new AccountException('Account storage cannot escape the private data directory through a symlink');
        }
        $realPublicRoot = self::resolveNearest(self::normalize($root . '/public_html'));
        if ($realCandidate === $realPublicRoot || str_starts_with($realCandidate, $realPublicRoot . '/')) {
            throw new AccountException('Account storage must not resolve inside the public document root');
        }
        return $candidate;
    }

    /**
     * Resolve a path that may not exist yet through its nearest existing
     * ancestor. Missing trailing parts are re-appended after symlink resolution.
     */
    private static function resolveNearest(string $path): string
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
            throw new AccountException('Account storage path cannot be resolved safely');
        }
        $resolved = self::normalize($real);
        if ($missing !== []) {
            $resolved .= '/' . implode('/', $missing);
        }
        return self::normalize($resolved);
    }

    /** Resolve dot segments enough for a boundary check before the path exists. */
    private static function normalize(string $path): string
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
