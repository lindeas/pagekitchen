<?php
// SPDX-License-Identifier: GPL-2.0-or-later

use PageKitchen\Core\Hooks;
use PageKitchen\Core\PluginRouteRegistry;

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

if (!function_exists('pk_register_plugin_route')) {
    function pk_register_plugin_route(string $plugin, string $prefix, array $definition = []): void
    {
        PluginRouteRegistry::register($plugin, $prefix, $definition);
    }
}
