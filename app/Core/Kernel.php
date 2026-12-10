<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Core;

final class Kernel
{
    private Config $config;
    private View $view;
    private ContentRepository $content;
    private ?Request $request = null;

    public function __construct(private string $root)
    {
        $this->config = Config::load($root);
        $this->view = new View($root, (string)$this->config->get('theme', 'base'));
        $this->content = new ContentRepository($root . '/content');
    }

    public static function boot(string $root): self
    {
        return new self($root);
    }

    public function handle(Request $request): Response
    {
        $request = $request->withBasePath($this->detectBasePath($request->path));
        $this->request = $request;
        $this->view->share('base_path', $request->basePath);
        $routes = require $this->root . '/config/routes.php';
        $redirects = is_file($this->root . '/config/redirects.php') ? require $this->root . '/config/redirects.php' : [];
        $plugins = new PluginManager($this->root . '/plugins', $this->config);
        $plugins->loadEnabled();
        Hooks::dispatch('kernel.plugins_loaded', ['manager' => $plugins]);
        $router = new Router($routes, $redirects);
        Hooks::dispatch('kernel.request', ['request' => $request]);
        return $router->dispatch($request, $this);
    }

    public function config(): Config { return $this->config; }
    public function view(): View { return $this->view; }
    public function content(): ContentRepository { return $this->content; }
    public function root(): string { return $this->root; }
    public function request(): ?Request { return $this->request; }

    private function detectBasePath(string $requestPath): string
    {
        // Conventional Apache/FPM subdirectory deployment. The built-in-server
        // router lives outside the document root and intentionally falls back
        // to an empty base path.
        $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        $dir = str_replace('\\', '/', dirname($script));
        if ($dir !== '/' && $dir !== '.' && $dir !== '/scripts') {
            return $dir;
        }

        // Reverse proxies and rewrite configurations sometimes hide the mount
        // path in SCRIPT_NAME. In that case use the configured canonical URL
        // only when the incoming request actually carries that path.
        $configured = parse_url((string)$this->config->get('site.base_url', ''), PHP_URL_PATH) ?: '';
        if ($configured !== '' && $configured !== '/'
            && ($requestPath === $configured || str_starts_with($requestPath, rtrim($configured, '/') . '/'))) {
            return $configured;
        }
        return '';
    }

    public function securityHeaders(): array
    {
        return Hooks::apply('security.headers', [
            'Content-Security-Policy' => "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
        ]);
    }
}
