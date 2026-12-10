<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Core;

/**
 * Application kernel — the small owner of request dispatch.
 *
 * The kernel wires together configuration, content, views, plugins, and the
 * router. It deliberately knows nothing about a database. Optional modules
 * can be layered on through configuration and plugins instead of becoming a
 * hard dependency of the static core.
 */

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

    /**
     * Dispatch one request and return its response.
     *
     * Query-style URLs are normalized before routing so the rest of the
     * application only sees one internal path representation.
     */
    public function handle(Request $request): Response
    {
        $request = $request->withBasePath($this->detectBasePath($request->path));
        $request = $this->normalizeQueryRoute($request);
        $this->request = $request;
        $this->view->share('base_path', $request->basePath);
        $this->view->share('site', $this->config->get('site'));
        $this->view->share('navigation', $this->config->get('navigation', []));
        $this->view->share('current_path', $request->path);
        $this->view->share('url_for', fn(string $path = ''): string => $this->urlFor($path));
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

    public function urlFor(string $path = ''): string
    {
        $basePath = rtrim((string)($this->request?->basePath ?? ''), '/');
        $path = trim($path, '/');
        if ($path === '') {
            return $basePath === '' ? '/' : $basePath;
        }
        if ($this->config->get('routing.mode', 'query') === 'path') {
            return $basePath . '/' . $path;
        }
        return $basePath . '/?page=' . $path;
    }

    public function absoluteUrlFor(string $path = ''): string
    {
        $baseUrl = rtrim((string)$this->config->get('site.base_url', ''), '/');
        $path = trim($path, '/');
        if ($path === '') {
            return $baseUrl . '/';
        }
        if ($this->config->get('routing.mode', 'query') === 'path') {
            return $baseUrl . '/' . $path;
        }
        return $baseUrl . '/?page=' . $path;
    }

    private function normalizeQueryRoute(Request $request): Request
    {
        if (!in_array($request->path, ['/', '/index.php'], true)) {
            return $request;
        }
        $page = trim((string)($request->query['page'] ?? ''), '/');
        if ($page === '') {
            return $request;
        }
        if (!preg_match('/^[a-z0-9][a-z0-9._\/-]*$/i', $page)) {
            return $request->withPath('/invalid-query-route');
        }
        $path = '/' . $page;
        $action = trim((string)($request->query['action'] ?? ''), '/');
        if ($action !== '') {
            if (!preg_match('/^[a-z0-9][a-z0-9._\/-]*$/i', $action)) {
                return $request->withPath('/invalid-query-route');
            }
            $path .= '/' . $action;
        }
        return $request->withPath($path);
    }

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

    /**
     * Render the shared 404 response.
     * Centralizing it keeps site metadata and noindex behavior consistent
     * across controllers and the router.
     */
    public function notFoundResponse(): Response
    {
        return new Response(
            $this->view->render('errors/404', [
                'title' => 'Page not found',
                'meta' => ['robots' => 'noindex,nofollow'],
            ]),
            404,
            $this->securityHeaders()
        );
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
