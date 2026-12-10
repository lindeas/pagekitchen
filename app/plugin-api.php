<?php
// SPDX-License-Identifier: GPL-2.0-or-later

use PageKitchen\Core\Hooks;
use PageKitchen\Core\PluginRouteRegistry;

/**
 * Public procedural API exposed to plugin bootstrap files.
 *
 * The `pk_` prefix avoids collisions with legacy downstream helpers. Legacy
 * function names remain a compatibility-bridge concern rather than part of
 * the neutral core API.
 */

if (!function_exists('pk_register_hook')) {
    function pk_register_hook(string $hook, callable $callback): void
    {
        Hooks::on($hook, $callback);
    }
}

if (!function_exists('pk_do_hook')) {
    function pk_do_hook(string $hook, array $context = []): void
    {
        Hooks::dispatch($hook, $context);
    }
}

if (!function_exists('pk_register_filter')) {
    function pk_register_filter(string $hook, callable $callback): void
    {
        Hooks::filter($hook, $callback);
    }
}

if (!function_exists('pk_apply_filter')) {
    function pk_apply_filter(string $hook, mixed $value, array $context = []): mixed
    {
        return Hooks::apply($hook, $value, $context);
    }
}

if (!function_exists('pk_register_plugin_route')) {
    function pk_register_plugin_route(string $plugin, string $prefix, array $definition = []): void
    {
        PluginRouteRegistry::register($plugin, $prefix, $definition);
    }
}

if (!function_exists('pk_plugin_asset_path')) {
    /**
     * Build the internal route path for a file inside a plugin directory.
     * The returned value is passed to `assets.styles`, `assets.scripts`, or
     * the shared `url_for` view helper; it is not a filesystem path.
     */
    function pk_plugin_asset_path(string $plugin, string $path): string
    {
        return pk_extension_asset_path('plugins', $plugin, $path);
    }
}

if (!function_exists('pk_theme_asset_path')) {
    /** Build the internal route path for a file inside a theme directory. */
    function pk_theme_asset_path(string $theme, string $path): string
    {
        return pk_extension_asset_path('themes', $theme, $path);
    }
}

if (!function_exists('pk_extension_asset_path')) {
    /** Shared validator for plugin/theme asset route paths. */
    function pk_extension_asset_path(string $type, string $name, string $path): string
    {
        $path = ltrim($path, '/');
        if (!in_array($type, ['plugins', 'themes'], true)
            || !preg_match('/^[a-z0-9][a-z0-9-]*$/', $name)
            || $path === ''
            || str_contains($path, '..')
            || !preg_match('/^[A-Za-z0-9_.\/-]+$/', $path)) {
            throw new \InvalidArgumentException('Invalid extension asset path');
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || str_starts_with($segment, '.')) {
                throw new \InvalidArgumentException('Invalid extension asset path');
            }
        }
        return 'assets/' . $type . '/' . $name . '/' . $path;
    }
}
