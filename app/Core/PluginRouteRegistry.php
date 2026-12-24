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
        $access = $definition['access'] ?? 'public';
        if (!self::accessIsValid($access)) {
            throw new \InvalidArgumentException('Invalid plugin route access declaration for: ' . $prefix);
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

    /**
     * Validate the supported access declaration schema.
     *
     * `public` means no authentication. `authenticated` means any valid user.
     * The array form may carry `role` or `roles` plus a boolean `redirect`
     * flag. Unknown strings and unknown array keys are invalid rather than
     * silently becoming “any authenticated user”.
     */
    public static function accessIsValid(mixed $access): bool
    {
        if (is_string($access)) {
            return in_array($access, ['public', 'authenticated'], true);
        }
        if (!is_array($access)) {
            return false;
        }
        foreach ($access as $key => $value) {
            if (!in_array($key, ['role', 'roles', 'redirect'], true)) {
                return false;
            }
        }
        if (array_key_exists('role', $access) && (!is_string($access['role']) || trim($access['role']) === '')) {
            return false;
        }
        if (array_key_exists('roles', $access)) {
            if (!is_array($access['roles'])) {
                return false;
            }
            foreach ($access['roles'] as $role) {
                if (!is_string($role) || trim($role) === '') {
                    return false;
                }
            }
        }
        return !array_key_exists('redirect', $access) || is_bool($access['redirect']);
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
