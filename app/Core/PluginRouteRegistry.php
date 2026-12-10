<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Core;

/**
 * Registry for first-path-segment plugin route prefixes.
 *
 * Plugins own URLs below one conservative prefix, for example `/billing` or
 * `/register`. The registry stores no database state, which keeps plugin
 * routing available in a static deployment.
 */

final class PluginRouteRegistry
{
    /**
     * First path segments owned by core routes. Reserving them prevents a
     * plugin prefix from intercepting extension assets or core resources.
     */
    private const RESERVED_PREFIXES = [
        'assets',
        'resources',
    ];

    private static array $prefixes = [];

    public static function register(string $plugin, string $prefix, array $definition = []): void
    {
        $prefix = trim($prefix, '/');
        if ($prefix === '' || !preg_match('/^[a-z0-9][a-z0-9-]*$/', $prefix)) {
            throw new \InvalidArgumentException('Invalid plugin route prefix: ' . $prefix);
        }
        if (in_array($prefix, self::RESERVED_PREFIXES, true)) {
            throw new \InvalidArgumentException('Plugin route prefix is reserved: ' . $prefix);
        }
        self::$prefixes[$prefix] = $definition + [
            'plugin' => $plugin,
            'access' => 'public',
            'methods' => ['GET'],
        ];
    }

    /**
     * Split a path into prefix, action, and remaining parameters.
     * The first segment owns the plugin route; everything after it is opaque
     * plugin input and is validated by the plugin itself.
     */
    public static function match(string $path): ?array
    {
        $parts = explode('/', trim($path, '/'));
        $prefix = $parts[0] ?? '';
        if (!isset(self::$prefixes[$prefix])) {
            return null;
        }
        return [
            'definition' => self::$prefixes[$prefix],
            'action' => $parts[1] ?? '',
            'params' => array_slice($parts, 2),
        ];
    }

    public static function all(): array
    {
        return self::$prefixes;
    }

    public static function reset(): void
    {
        self::$prefixes = [];
    }
}
