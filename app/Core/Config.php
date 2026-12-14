<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Core;

/**
 * Small layered configuration reader.
 *
 * Defaults are merged with the optional local `pagekitchen.conf.php` file.
 * Associative arrays merge recursively, while list values replace the default
 * list outright so numeric indexes cannot produce surprising mixed arrays.
 *
 * Plugin configuration is layered on top from `config/plugins/<name>.conf.php`:
 * each file returns one plugin's section array and is merged under the
 * top-level key named after the file. The plugin file is the canonical home
 * of plugin configuration — it wins over a same-named section in the main
 * config file, which exists only as a backward-compatible override path.
 */

final class Config
{
    private array $values;

    private function __construct(array $values)
    {
        $this->values = $values;
    }

    public static function load(string $root): self
    {
        $defaults = require $root . '/config/pagekitchen.defaults.php';
        $localFile = $root . '/config/pagekitchen.conf.php';
        $local = is_file($localFile) ? require $localFile : [];
        $values = self::merge($defaults, is_array($local) ? $local : []);
        foreach (glob($root . '/config/plugins/*.conf.php') ?: [] as $pluginFile) {
            $name = basename($pluginFile, '.conf.php');
            // Only well-formed plugin names may claim a top-level section;
            // anything else would let a stray file overwrite core keys.
            if (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $name)) {
                continue;
            }
            $section = require $pluginFile;
            if (!is_array($section)) {
                continue;
            }
            $base = isset($values[$name]) && is_array($values[$name]) ? $values[$name] : [];
            $values[$name] = self::merge($base, $section);
        }
        return new self($values);
    }

    private static function merge(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key]) && self::isAssociative($value)) {
                $base[$key] = self::merge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }
        return $base;
    }

    private static function isAssociative(array $value): bool
    {
        return !array_is_list($value);
    }

    /** Read a nested value using dotted keys such as `site.base_url`. */
    public function get(string $key, mixed $default = null): mixed
    {
        $cursor = $this->values;
        foreach (explode('.', $key) as $part) {
            if (!is_array($cursor) || !array_key_exists($part, $cursor)) {
                return $default;
            }
            $cursor = $cursor[$part];
        }
        return $cursor;
    }

    public function all(): array
    {
        return $this->values;
    }
}
