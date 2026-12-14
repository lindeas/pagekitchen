<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Core;

/**
 * Explicit opt-in plugin loader.
 *
 * Plugins are discovered through `plugin.json` manifests but load only when
 * named in configuration. A manifest may declare required capabilities such
 * as database or auth; missing capabilities skip the plugin instead of making
 * the static core depend on those services.
 *
 * `requires.plugins` names hard plugin dependencies. They load automatically
 * before the dependent — they do not need to be listed in `plugins.enabled` —
 * and the dependent is skipped when one of them cannot load. `suggests` is
 * informational only: optional integration happens through hooks at runtime,
 * never through the loader.
 */

final class PluginManager
{
    private array $loaded = [];

    /** Names currently being loaded, guarding against dependency cycles. */
    private array $loading = [];

    public function __construct(private string $pluginsRoot, private Config $config) {}

    public function loadEnabled(): void
    {
        $enabled = $this->config->get('plugins.enabled', []);
        if (!is_array($enabled)) {
            return;
        }
        foreach ($enabled as $name) {
            $this->load((string)$name);
        }
    }

    /**
     * Load one plugin if its manifest exists and its requirements are enabled.
     * Invalid manifests fail loudly because silent partial plugin state is worse.
     */
    public function load(string $name): bool
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $name)) {
            return false;
        }
        if (isset($this->loaded[$name])) {
            return true;
        }
        // A cycle in hard dependencies can never resolve, so every plugin in
        // the loop fails rather than recursing forever.
        if (isset($this->loading[$name])) {
            return false;
        }
        $dir = $this->pluginsRoot . '/' . $name;
        $manifestFile = $dir . '/plugin.json';
        if (!is_file($manifestFile)) {
            return false;
        }
        $manifest = json_decode((string)file_get_contents($manifestFile), true);
        if (!is_array($manifest)) {
            throw new \RuntimeException('Invalid plugin manifest: ' . $name);
        }
        if (!$this->capabilitiesSatisfied($manifest['requires'] ?? [])) {
            return false;
        }
        $this->loading[$name] = true;
        $dependenciesMet = true;
        foreach ((array)($manifest['requires']['plugins'] ?? []) as $dependency) {
            if (!$this->load((string)$dependency)) {
                $dependenciesMet = false;
                break;
            }
        }
        unset($this->loading[$name]);
        if (!$dependenciesMet) {
            return false;
        }
        $bootstrap = $dir . '/bootstrap.php';
        if (is_file($bootstrap)) {
            require_once $bootstrap;
        }
        $this->loaded[$name] = ['path' => $dir, 'manifest' => $manifest];
        return true;
    }

    /** Whether a plugin completed loading, for optional runtime integration. */
    public function isLoaded(string $name): bool
    {
        return isset($this->loaded[$name]);
    }

    private function capabilitiesSatisfied(array $requires): bool
    {
        foreach ($requires as $capability => $needed) {
            if (!$needed) {
                continue;
            }
            if ($capability === 'database' && !$this->config->get('database.enabled', false)) {
                return false;
            }
            if ($capability === 'auth' && !$this->config->get('auth.enabled', false)) {
                return false;
            }
        }
        return true;
    }

    public function loaded(): array
    {
        return $this->loaded;
    }
}
