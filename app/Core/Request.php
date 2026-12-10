<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Core;

/**
 * Immutable snapshot of one HTTP request.
 *
 * Controllers read input from this object instead of touching PHP globals.
 * The object is copied with `with*()` methods when routing rewrites the path
 * or a subdirectory deployment supplies a base path.
 */

final class Request
{
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $post,
        public readonly array $server,
        public readonly string $basePath = ''
    ) {}

    /** Build a request object from the PHP web-server globals. */
    public static function capture(): self
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        $path = '/' . trim(rawurldecode($path), '/');
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }
        return new self(
            strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            $path,
            $_GET,
            $_POST,
            $_SERVER
        );
    }

    public function withBasePath(string $basePath): self
    {
        $basePath = '/' . trim($basePath, '/');
        if ($basePath === '/') {
            $basePath = '';
        }
        $path = $this->path;
        if ($basePath !== '') {
            if ($path === $basePath) {
                $path = '/';
            } elseif (str_starts_with($path, $basePath . '/')) {
                $path = substr($path, strlen($basePath)) ?: '/';
            }
        }
        return new self($this->method, $path, $this->query, $this->post, $this->server, $basePath);
    }

    public function withPath(string $path): self
    {
        return new self($this->method, $path, $this->query, $this->post, $this->server, $this->basePath);
    }
}
