<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Core;

/**
 * Minimal action and filter hook registry.
 *
 * Actions receive context and return nothing. Filters receive a value and may
 * replace it. This small contract is enough for the static core and keeps the
 * downstream legacy hook bridge possible without making hooks magical here.
 */

final class Hooks
{
    private static array $actions = [];
    private static array $filters = [];

    public static function on(string $hook, callable $callback): void
    {
        self::$actions[$hook][] = $callback;
    }

    public static function filter(string $hook, callable $callback): void
    {
        self::$filters[$hook][] = $callback;
    }

    public static function dispatch(string $hook, array $context = []): void
    {
        foreach (self::$actions[$hook] ?? [] as $callback) {
            $callback($context);
        }
    }

    public static function apply(string $hook, mixed $value, array $context = []): mixed
    {
        foreach (self::$filters[$hook] ?? [] as $callback) {
            $value = $callback($value, $context);
        }
        return $value;
    }
}
