<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Core;

/**
 * Theme-aware PHP template renderer.
 *
 * A theme may override any core view by supplying the same template path.
 * Data is passed explicitly into templates; there is no legacy global-state
 * extraction. Template names are internal paths, while the theme name is
 * validated because it becomes part of a filesystem path.
 */

final class View
{
    private array $shared = [];

    public function __construct(private string $appRoot, private string $theme)
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $theme)) {
            throw new \InvalidArgumentException('Invalid theme name');
        }
        // Templates may need the theme name and filesystem root for
        // theme-owned assets such as conventional branding files.
        $this->share('theme', $theme);
        $this->share('app_root', $appRoot);
    }

    public function share(string $key, mixed $value): void
    {
        $this->shared[$key] = $value;
    }

    public function render(string $template, array $data = [], string $layout = 'layouts/base'): string
    {
        $content = $this->renderPartial($template, $data);
        $data['content'] = $content;
        return $this->renderPartial($layout, $data);
    }

    /**
     * Render a plugin-owned template with theme override support.
     * Plugin templates are namespaced below `plugins/<plugin>/` in theme
     * directories so one theme can override several independent plugins
     * without copying their PHP code.
     */
    public function renderPlugin(string $plugin, string $template, array $data = []): string
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $plugin)) {
            throw new \InvalidArgumentException('Invalid plugin name');
        }
        if (!preg_match('/^[a-z0-9][a-z0-9\/-]*$/', $template)) {
            throw new \InvalidArgumentException('Invalid plugin template name');
        }
        $paths = [
            $this->appRoot . '/themes/' . $this->theme . '/views/plugins/' . $plugin . '/' . $template . '.php',
            $this->appRoot . '/plugins/' . $plugin . '/Views/' . $template . '.php',
        ];
        $data = array_merge($this->shared, $data);
        foreach ($paths as $path) {
            if (is_file($path)) {
                extract($data, EXTR_SKIP);
                ob_start();
                require $path;
                return (string)ob_get_clean();
            }
        }
        throw new \RuntimeException('Plugin template not found: ' . $plugin . '/' . $template);
    }

    /**
     * Render a template without wrapping it in a layout.
     * The first existing file wins, so theme overrides beat core views.
     */
    public function renderPartial(string $template, array $data = []): string
    {
        // A template name is an internal path segment, but content frontmatter
        // selects it — and frontmatter is data, not code. Names carrying dots
        // or other characters are traversal input, never legitimate templates:
        // they take the missing-template path, which degrades pages/ templates
        // to the standard one instead of executing whatever PHP file the
        // traversal reaches.
        if (!preg_match('/^[a-z0-9][a-z0-9\/-]*$/', $template)) {
            // Content-selected templates degrade to the standard page one;
            // names outside the content flow are internal caller bugs and
            // take the loud missing-template failure instead.
            $template = str_starts_with($template, 'pages/') ? 'pages/zz-invalid' : 'zz-invalid';
        }
        $paths = [
            $this->appRoot . '/themes/' . $this->theme . '/views/' . $template . '.php',
            $this->appRoot . '/app/Views/' . $template . '.php',
        ];
        // Content-selected templates may live only in a product theme. When
        // the active theme does not provide one and core does not either, the
        // page degrades to the standard template instead of taking the site
        // down — a theme switch must never fatal a published page.
        if (str_starts_with($template, 'pages/') && $template !== 'pages/page') {
            $paths[] = $this->appRoot . '/themes/' . $this->theme . '/views/pages/page.php';
            $paths[] = $this->appRoot . '/app/Views/pages/page.php';
        }
        $data = array_merge($this->shared, $data);
        foreach ($paths as $path) {
            if (is_file($path)) {
                extract($data, EXTR_SKIP);
                ob_start();
                require $path;
                return (string)ob_get_clean();
            }
        }
        throw new \RuntimeException('Template not found: ' . $template);
    }
}
