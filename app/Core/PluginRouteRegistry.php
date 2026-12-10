<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Core;

final class PluginRouteRegistry
{
    private static array $prefixes = [];

    public static function register(string $plugin, string $prefix, array $definition = []): void
    {
        $prefix = trim($prefix, '/');
        if ($prefix === '' || !preg_match('/^[a-z0-9][a-z0-9-]*$/', $prefix)) {
            throw new \InvalidArgumentException('Invalid plugin route prefix: ' . $prefix);
        }
        self::$prefixes[$prefix] = $definition + [
            'plugin' => $plugin,
            'access' => 'public',
            'methods' => ['GET'],
        ];
    }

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
