<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Email\Services;

/**
 * Path boundary for email runtime state.
 *
 * The spool and the development outbox hold private message content, so a
 * configured directory must stay below `data/` and must never resolve into
 * the public document root through a symlink. Same discipline as the auth
 * plugin's storage boundary: resolve the nearest existing ancestor rather
 * than trusting textual prefixes.
 */
final class EmailPaths
{
    /** Resolve a configured directory path and require its real target to stay private. */
    public static function dataDir(string $appRoot, string $configured): string
    {
        $configured = trim(str_replace('\\', '/', $configured));
        if ($configured === '') {
            throw new EmailException('Email storage path is empty');
        }
        $root = realpath($appRoot) ?: self::normalize($appRoot);
        $candidate = str_starts_with($configured, '/') ? $configured : $root . '/' . $configured;
        $candidate = self::normalize($candidate);
        $dataRoot = self::normalize($root . '/data');
        if (!str_starts_with($candidate, $dataRoot . '/') && $candidate !== $dataRoot) {
            throw new EmailException('Email storage must stay below the private data directory');
        }

        $realDataRoot = self::resolveNearest($dataRoot);
        $realCandidate = self::resolveNearest($candidate);
        if ($realCandidate !== $realDataRoot && !str_starts_with($realCandidate, $realDataRoot . '/')) {
            throw new EmailException('Email storage cannot escape the private data directory through a symlink');
        }
        $realPublicRoot = self::resolveNearest(self::normalize($root . '/public_html'));
        if ($realCandidate === $realPublicRoot || str_starts_with($realCandidate, $realPublicRoot . '/')) {
            throw new EmailException('Email storage must not resolve inside the public document root');
        }
        return $candidate;
    }

    /** Resolve a path that may not exist yet through its nearest existing ancestor. */
    private static function resolveNearest(string $path): string
    {
        $missing = [];
        $probe = $path;
        while (!file_exists($probe)) {
            $parent = dirname($probe);
            if ($parent === $probe) {
                break;
            }
            array_unshift($missing, basename($probe));
            $probe = $parent;
        }
        $resolved = realpath($probe);
        $base = $resolved !== false ? $resolved : self::normalize($probe);
        foreach ($missing as $part) {
            $base .= '/' . $part;
        }
        return self::normalize($base);
    }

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
