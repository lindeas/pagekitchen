<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Core;

final class View
{
    private array $shared = [];

    public function __construct(private string $appRoot, private string $theme)
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $theme)) {
            throw new \InvalidArgumentException('Invalid theme name');
        }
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

    public function renderPartial(string $template, array $data = []): string
    {
        $paths = [
            $this->appRoot . '/themes/' . $this->theme . '/views/' . $template . '.php',
            $this->appRoot . '/app/Views/' . $template . '.php',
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
        throw new \RuntimeException('Template not found: ' . $template);
    }
}
