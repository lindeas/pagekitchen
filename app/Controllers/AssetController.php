<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Controllers;

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Response;

/**
 * Serve public files that live inside plugin and theme source folders.
 *
 * Files are not copied into `public_html`; the route
 * validates the owner, confines the path to that extension directory, and only
 * serves known browser asset types so PHP or metadata files are never exposed.
 */

final class AssetController
{
    private const CONTENT_TYPES = [
        'css' => 'text/css',
        'js' => 'application/javascript',
        'json' => 'application/json',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'svg' => 'image/svg+xml',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'eot' => 'application/vnd.ms-fontobject',
        'map' => 'application/json',
    ];

    public function __construct(private Kernel $kernel) {}

    /** Serve `plugins/<plugin>/<asset path>` only when the plugin is enabled. */
    public function plugin(string $path): Response
    {
        $parts = $this->splitPath($path);
        if ($parts === null) {
            return $this->error(400, 'Invalid plugin asset path');
        }
        [$plugin, $assetPath] = $parts;
        $loaded = $this->kernel->plugins()?->loaded() ?? [];
        if (!isset($loaded[$plugin])) {
            return $this->error(404, 'Plugin asset not found');
        }
        $base = (string)($loaded[$plugin]['path'] ?? '');
        return $this->serve($base, $assetPath, 'assets/plugins/' . $plugin);
    }

    /** Serve `themes/<theme>/<asset path>` after validating the theme directory. */
    public function theme(string $path): Response
    {
        $parts = $this->splitPath($path);
        if ($parts === null) {
            return $this->error(400, 'Invalid theme asset path');
        }
        [$theme, $assetPath] = $parts;
        return $this->serve($this->kernel->root() . '/themes/' . $theme, $assetPath, 'assets/themes/' . $theme);
    }

    /** Split `<owner>/<asset path>`; the asset path itself may be nested. */
    private function splitPath(string $path): ?array
    {
        $path = trim($path, '/');
        $separator = strpos($path, '/');
        if ($separator === false) {
            return null;
        }
        $owner = substr($path, 0, $separator);
        $assetPath = substr($path, $separator + 1);
        if (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $owner) || $assetPath === '') {
            return null;
        }
        return [$owner, $assetPath];
    }

    /**
     * Serve one validated file. `$routeBase` is the asset's own route prefix
     * (`assets/themes/<theme>` or `assets/plugins/<plugin>`), needed so CSS
     * relative URLs can be rewritten into working routed URLs.
     */
    private function serve(string $basePath, string $assetPath, string $routeBase = ''): Response
    {
        if (!$this->validAssetPath($assetPath)) {
            return $this->error(400, 'Invalid asset path');
        }
        $base = realpath($basePath);
        if ($base === false || !is_dir($base)) {
            return $this->error(404, 'Asset owner not found');
        }
        $base = str_replace('\\', '/', $base);
        $file = realpath($base . '/' . $assetPath);
        if ($file !== false) {
            $file = str_replace('\\', '/', $file);
        }
        if ($file === false || !str_starts_with($file, $base . '/')
            || !is_file($file) || !is_readable($file)) {
            return $this->error(404, 'Asset not found');
        }

        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $contentType = self::CONTENT_TYPES[$extension] ?? null;
        // Source folders contain code and metadata. Unknown types stay private,
        // and JSON is public only when it lives in the conventional assets/
        // subtree so `plugin.json` can never become a downloadable file.
        if ($contentType === null || ($extension === 'json' && !str_starts_with($assetPath, 'assets/'))) {
            return $this->error(404, 'Asset not found');
        }
        $body = file_get_contents($file);
        if ($body === false) {
            return $this->error(500, 'Asset could not be read');
        }

        // Relative url() references inside CSS break when the stylesheet is
        // served through the query-mode route, because the browser resolves
        // them against the route URL rather than the file's real location.
        // Rewriting them into routed URLs makes `url("../img/x.svg")` work
        // naturally in both routing modes. Without this, fonts and background
        // images referenced from extension CSS silently never load.
        if ($contentType === 'text/css' && $routeBase !== '') {
            $body = $this->rewriteCssUrls($body, $assetPath, $routeBase);
        }

        // `no-cache` lets browsers store the file but revalidate it on every
        // load, so a deploy or edit is never hidden behind a stale copy. The
        // conditional request then answers with a cheap empty 304.
        $mtime = (int)filemtime($file);
        $headers = [
            'Content-Type' => $contentType,
            'Cache-Control' => 'no-cache',
            'Last-Modified' => gmdate('D, d M Y H:i:s', $mtime) . ' GMT',
            'X-Content-Type-Options' => 'nosniff',
        ];
        $ifModifiedSince = strtotime((string)($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '')) ?: 0;
        if ($ifModifiedSince >= $mtime) {
            return new Response('', 304, $headers);
        }
        $headers['Content-Length'] = (string)strlen($body);
        return new Response($body, 200, $headers);
    }

    /**
     * Rewrite relative url() references in a stylesheet to routed asset URLs.
     *
     * References already usable as-is are left untouched: data: URIs, absolute
     * URLs, fragment-only references, and root-absolute paths. Everything else
     * is resolved against the stylesheet's own directory inside the extension
     * and rebuilt through the kernel so the result matches the routing mode.
     */
    private function rewriteCssUrls(string $css, string $assetPath, string $routeBase): string
    {
        $assetDir = dirname($assetPath);
        return (string)preg_replace_callback(
            '/url\(\s*([\'"]?)([^\'")\s]+)\1\s*\)/',
            function (array $match) use ($assetDir, $routeBase): string {
                $target = $match[2];
                if (preg_match('/^(data:|https?:|\/|#)/i', $target)) {
                    return $match[0];
                }
                // Normalize the relative reference against the stylesheet's
                // directory, resolving `.` and `..` segments manually.
                $segments = [];
                foreach (explode('/', $assetDir . '/' . $target) as $segment) {
                    if ($segment === '' || $segment === '.') {
                        continue;
                    }
                    if ($segment === '..') {
                        // A reference escaping the extension root cannot be
                        // routed; leave it as written rather than inventing one.
                        if ($segments === []) {
                            return $match[0];
                        }
                        array_pop($segments);
                        continue;
                    }
                    $segments[] = $segment;
                }
                $resolved = $routeBase . '/' . implode('/', $segments);
                return 'url("' . $this->kernel->urlFor($resolved) . '")';
            },
            $css
        );
    }

    /**
     * Asset paths are portable relative paths with no traversal or hidden
     * segments. The extension whitelist is applied later from the real file.
     */
    private function validAssetPath(string $path): bool
    {
        if ($path === '' || !preg_match('/^[A-Za-z0-9_.\/-]+$/', $path) || str_contains($path, '..')) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || str_starts_with($segment, '.')) {
                return false;
            }
        }
        return true;
    }

    private function error(int $status, string $message): Response
    {
        return new Response($message, $status, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
