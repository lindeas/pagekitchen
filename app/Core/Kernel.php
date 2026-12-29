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
    private ?PluginManager $plugins = null;
    private ?Request $request = null;
    private array $site = [];

    public function __construct(private string $root)
    {
        $this->config = Config::load($root);
        $this->view = new View($root, (string)$this->config->get('theme', 'base'));
        $this->content = new ContentRepository($root . '/content', fn(string $url): string => $this->resolveSiteUrl($url));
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
        $this->view->share('current_path', $request->path);
        $routes = require $this->root . '/config/routes.php';
        $redirects = is_file($this->root . '/config/redirects.php') ? require $this->root . '/config/redirects.php' : [];
        $this->loadPlugins();

        // Extension-facing values are shared only after plugins boot. That
        // ordering lets enabled plugins adjust navigation and select their
        // source-folder assets before any controller renders.
        $filteredSite = Hooks::apply('site.metadata', $this->config->get('site'), ['kernel' => $this, 'request' => $request]);
        $this->site = is_array($filteredSite) ? $filteredSite : (array)$this->config->get('site', []);
        $navigation = Hooks::apply('navigation.items', $this->config->get('navigation', []), ['kernel' => $this, 'request' => $request]);
        // All footer presentation lives in one `footer` config section whose
        // keys mirror the hook names: navigation, license, copyright, and the
        // powered-by meta line. Plugins adjust each through the matching
        // footer.* filter.
        $footerConfig = $this->config->get('footer', []);
        $footerConfig = is_array($footerConfig) ? $footerConfig : [];
        $footerNavigationConfig = is_array($footerConfig['navigation'] ?? null) ? $footerConfig['navigation'] : [];
        $footerNavigation = Hooks::apply('footer.navigation', $footerNavigationConfig, ['kernel' => $this, 'request' => $request]);
        $footerLicenseConfig = is_array($footerConfig['license'] ?? null) ? $footerConfig['license'] : [];
        $footerLicense = Hooks::apply('footer.license', $footerLicenseConfig, ['kernel' => $this, 'request' => $request]);
        $footerCopyrightConfig = is_array($footerConfig['copyright'] ?? null) ? $footerConfig['copyright'] : [];
        $footerCopyright = Hooks::apply('footer.copyright', $footerCopyrightConfig, ['kernel' => $this, 'request' => $request]);
        $footerMeta = [
            'text' => $footerConfig['text'] ?? '',
            'credit' => $footerConfig['credit'] ?? '',
            'credit_url' => $footerConfig['credit_url'] ?? '',
        ];
        $footerMeta = Hooks::apply('footer.meta', $footerMeta, ['kernel' => $this, 'request' => $request]);
        $socialLinksConfig = $this->config->get('social_links', []);
        $socialLinks = Hooks::apply('social.links', is_array($socialLinksConfig) ? $socialLinksConfig : [], ['kernel' => $this, 'request' => $request]);
        // A theme's conventional assets load automatically: assets/css/theme.css
        // and assets/js/theme.js are picked up when present, so most themes
        // need no layout override and no hook just to load their own files.
        $themeName = (string)$this->config->get('theme', 'base');
        $themeStyles = [];
        $themeScripts = [];
        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $themeName)) {
            if (is_file($this->root . "/themes/$themeName/assets/css/theme.css")) {
                $themeStyles[] = "assets/themes/$themeName/assets/css/theme.css";
            }
            if (is_file($this->root . "/themes/$themeName/assets/js/theme.js")) {
                $themeScripts[] = "assets/themes/$themeName/assets/js/theme.js";
            }
        }
        // Plugin assets load before theme assets so the theme is always the
        // final cascade layer: plugin-shipped defaults must lose to theme
        // enhancements at equal specificity, and plugin scripts must be
        // available to theme code. The filters therefore receive empty lists;
        // theme entries are appended after filtering.
        $pluginStyles = Hooks::apply('assets.styles', [], ['kernel' => $this, 'request' => $request]);
        $styles = array_merge(is_array($pluginStyles) ? $pluginStyles : [], $themeStyles);
        $pluginScripts = Hooks::apply('assets.scripts', [], ['kernel' => $this, 'request' => $request]);
        $scripts = array_merge(is_array($pluginScripts) ? $pluginScripts : [], $themeScripts);
        // Breadcrumb HTML is fully owned by whichever extension provides it;
        // core only offers the insertion point. Empty string renders nothing.
        $breadcrumbs = Hooks::apply('layout.breadcrumbs', '', ['kernel' => $this, 'request' => $request]);
        $this->view->share('breadcrumbs', is_string($breadcrumbs) ? $breadcrumbs : '');
        $this->view->share('site', $this->site);
        $this->view->share('navigation', $navigation);
        $this->view->share('footer_navigation', $footerNavigation);
        $this->view->share('footer_license', $footerLicense);
        $this->view->share('footer_copyright', $footerCopyright);
        $this->view->share('footer_meta', is_array($footerMeta) ? $footerMeta : []);
        $this->view->share('social_links', $socialLinks);
        $this->view->share('url_for', fn(string $path = ''): string => $this->urlFor($path));
        $this->view->share('extension_styles', $this->assetUrls(is_array($styles) ? $styles : []));
        $this->view->share('extension_scripts', $this->assetUrls(is_array($scripts) ? $scripts : []));

        $router = new Router($routes, $redirects);
        Hooks::dispatch('kernel.request', ['request' => $request]);
        return $router->dispatch($request, $this);
    }

    /**
     * Load this kernel's plugins once and return their manager.
     *
     * Web requests call this during `handle()`. CLI tooling — migration
     * runners, maintenance scripts — must call it explicitly before using
     * plugin-provided services, because plugin bootstrap files are what
     * register those services' hooks. Loading is memoized per kernel:
     * bootstrap files are registration-only by contract, so loading early
     * must not start sessions, open connections, or mutate state.
     * `kernel.plugins_loaded` therefore fires once per kernel, not per
     * request; per-request logic belongs to the `kernel.request` hook.
     */
    public function loadPlugins(): PluginManager
    {
        if ($this->plugins === null) {
            $plugins = new PluginManager($this->root . '/plugins', $this->config);
            $plugins->loadEnabled();
            $this->plugins = $plugins;
            Hooks::dispatch('kernel.plugins_loaded', ['manager' => $plugins]);
        }
        return $this->plugins;
    }

    public function config(): Config { return $this->config; }
    public function view(): View { return $this->view; }
    public function content(): ContentRepository { return $this->content; }
    /** The plugin manager once plugins have loaded, null before that. */
    public function plugins(): ?PluginManager { return $this->plugins; }
    public function root(): string { return $this->root; }
    public function request(): ?Request { return $this->request; }

    /**
     * Shared feature-session contract for optional modules.
     *
     * Calling this method only describes the session; nothing starts until a
     * feature calls `start()`. The cookie name is stable per installation and
     * canonical site URL so independently deployed copies cannot read each
     * other's feature state. Transport security resolves through the trusted
     * proxy boundary, so a forwarded-proto claim counts only when the direct
     * peer is a configured trusted proxy.
     */
    public function session(): Session
    {
        $baseUrl = rtrim((string)$this->config->get('site.base_url', ''), '/');
        $seed = $this->root . '|' . $baseUrl;
        $secure = $this->isSecureConnection();
        $basePath = $this->request?->basePath ?? '';
        return new Session(
            'pk_' . substr(hash('sha256', $seed), 0, 24),
            $basePath === '' ? '/' : $basePath,
            $secure,
        );
    }

    /**
     * The real client address of the active request, resolved through the
     * trusted proxy boundary. Throttling, audit metadata, and access lists
     * must use this rather than REMOTE_ADDR: behind a reverse proxy the direct
     * peer is identical for every visitor, while an ungated forwarded header
     * is attacker-controlled. Both failure modes disappear here.
     */
    public function clientIp(): string
    {
        $server = $this->request?->server ?? $_SERVER;
        return ClientConnection::ip(
            is_array($server) ? $server : [],
            $this->trustedProxies(),
        );
    }

    /**
     * Whether the active request arrived over a secure transport, as far as
     * the server can tell. The canonical HTTPS base URL is authoritative;
     * forwarded-proto claims count only through a trusted proxy.
     */
    public function isSecureConnection(): bool
    {
        $server = $this->request?->server ?? $_SERVER;
        return ClientConnection::isSecure(
            is_array($server) ? $server : [],
            $this->trustedProxies(),
            (string)$this->config->get('site.base_url', ''),
        );
    }

    /** The configured trusted reverse proxies, always a list. */
    public function trustedProxies(): array
    {
        $proxies = $this->config->get('request.trusted_proxies', []);
        return is_array($proxies) ? $proxies : [];
    }

    /** Filtered site metadata for the active request, with config as the pre-boot fallback. */
    public function site(): array
    {
        return $this->site !== [] ? $this->site : (array)$this->config->get('site', []);
    }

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

    /**
     * Resolve a site-relative Markdown destination to an href.
     *
     * Files that really exist below public_html are served directly, so they
     * only need the deployment base path. Every other `/` path goes through
     * the router, which makes page and controller links work in both query
     * and clean-path mode without authors knowing the routing mode.
     */
    private function resolveSiteUrl(string $url): string
    {
        $parts = parse_url($url) ?: [];
        $path = (string)($parts['path'] ?? '/');
        $rel = ltrim($path, '/');
        // `./` and `../` prefixes cannot express current-page-relative intent
        // portably, so they are normalized to the same site-relative target.
        $rel = (string)preg_replace('#^(\.\.?/)+#', '', $rel);
        if ($rel !== '' && !str_contains($rel, '..') && is_file($this->root . '/public_html/' . $rel)) {
            $href = rtrim($this->urlFor(''), '/') . $path;
        } else {
            $href = $this->urlFor($rel);
        }
        $query = (string)($parts['query'] ?? '');
        if ($query !== '') {
            $href .= (str_contains($href, '?') ? '&' : '?') . $query;
        }
        $fragment = (string)($parts['fragment'] ?? '');
        if ($fragment !== '') {
            $href .= '#' . $fragment;
        }
        return $href;
    }

    /**
     * Convert extension-supplied application paths into URLs. Asset routes
     * serve files from plugin/theme source folders, so no copy step exists.
     */
    private function assetUrls(array $paths): array
    {
        $urls = [];
        foreach ($paths as $path) {
            if (!is_string($path) || trim($path) === '') {
                continue;
            }
            $urls[] = $this->urlFor(ltrim($path, '/'));
        }
        return array_values(array_unique($urls));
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
        // The kernel context lets filters (for example a plugin embedding a
        // third-party widget) widen the policy where a feature requires it.
        return Hooks::apply('security.headers', [
            'Content-Security-Policy' => "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
        ], ['kernel' => $this]);
    }
}
