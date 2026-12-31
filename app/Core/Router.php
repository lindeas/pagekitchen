<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Core;

/**
 * Method-aware dispatcher for core, plugin, and content routes.
 *
 * Route lookup is deliberately ordered: redirects first, then exact core
 * routes, then plugin prefixes, and finally content placeholder routes. That
 * order keeps specific application routes from being swallowed by the broad
 * content slug matcher.
 */

final class Router
{
    public function __construct(private array $routes, private array $redirects = []) {}

    public function dispatch(Request $request, Kernel $kernel): Response
    {
        $path = $request->path;
        if (isset($this->redirects[$path])) {
            $location = $this->redirects[$path];
            // Root-relative redirect targets are internal application paths.
            // Send them through the kernel so query-mode deployments do not
            // accidentally redirect visitors to rewrite-dependent clean URLs.
            if (str_starts_with($location, '/') && !str_starts_with($location, '//')) {
                $location = $kernel->urlFor(ltrim($location, '/'));
            }
            return Response::redirect($location);
        }

        $target = $this->routes[$path] ?? null;
        if ($target) {
            [$handler, $params, $methods] = $this->normalizeTarget($target);
            if (!$this->methodAllowed($request->method, $methods)) {
                return new Response('Method Not Allowed', 405, ['Allow' => implode(', ', $methods)] + $kernel->securityHeaders());
            }
            return $this->call($handler, $kernel, $params);
        }

        // Plugin prefixes are more specific than the content catch-all. This
        // ordering matters because nested content slugs intentionally match
        // multiple path segments.
        $pluginMatch = PluginRouteRegistry::match($path);
        if ($pluginMatch) {
            $definition = $pluginMatch['definition'];
            // Hook and route registration is process-global in long-running
            // processes, but route ownership is not. A prefix registered by a
            // plugin that is not loaded for this kernel must never dispatch.
            $pluginName = (string)($definition['plugin'] ?? '');
            $pluginLoaded = $pluginName !== '' && $kernel->plugins()?->isLoaded($pluginName) === true;
            if ($pluginLoaded) {
                $methods = array_map('strtoupper', $definition['methods'] ?? ['GET']);
                if (!$this->methodAllowed($request->method, $methods)) {
                    return new Response('Method Not Allowed', 405, ['Allow' => implode(', ', $methods)] + $kernel->securityHeaders());
                }
                $access = $definition['access'] ?? 'public';
                if (!PluginRouteRegistry::accessIsValid($access)) {
                    return new Response('Forbidden', 403, $kernel->securityHeaders());
                }
                $accessResponse = $this->enforceAccess($access, $request, $kernel, $pluginMatch);
                if ($accessResponse instanceof Response) {
                    return $accessResponse;
                }
                $dispatcher = $definition['dispatcher'] ?? null;
                if (is_callable($dispatcher)) {
                    return $dispatcher($pluginMatch['action'], [
                        'kernel' => $kernel,
                        'request' => $request,
                        'params' => $pluginMatch['params'],
                        'plugin' => $definition['plugin'],
                    ]);
                }
            }
        }

        $target = $this->matchPlaceholder($path);
        if ($target) {
            [$handler, $params, $methods] = $this->normalizeTarget($target);
            if (!$this->methodAllowed($request->method, $methods)) {
                return new Response('Method Not Allowed', 405, ['Allow' => implode(', ', $methods)] + $kernel->securityHeaders());
            }
            return $this->call($handler, $kernel, $params);
        }

        return $kernel->notFoundResponse();
    }


    /**
     * Enforce non-public plugin route access through neutral auth filters.
     *
     * Core owns the decision point but no authentication mechanism. Without a
     * provider every non-public route denies cleanly; an enabled provider can
     * supply `auth.user` and refine the decision through `auth.access`.
     */
    private function enforceAccess(mixed $access, Request $request, Kernel $kernel, array $pluginMatch): ?Response
    {
        if ($access === 'public') {
            return null;
        }
        $user = Hooks::apply('auth.user', null, [
            'kernel' => $kernel,
            'request' => $request,
        ]);
        $validUser = is_array($user) && is_string($user['id'] ?? null) && trim($user['id']) !== '';
        $decision = [
            'allowed' => $validUser,
            'status' => 403,
            'message' => 'Forbidden',
            'redirect' => '',
            'user' => $validUser ? $user : null,
        ];
        $decision = Hooks::apply('auth.access', $decision, [
            'kernel' => $kernel,
            'request' => $request,
            'access' => $access,
            'plugin' => $pluginMatch['definition']['plugin'] ?? '',
            'prefix' => explode('/', trim($request->path, '/'))[0] ?? '',
        ]);
        if (is_array($decision) && ($decision['allowed'] ?? false) === true) {
            return null;
        }
        if (!is_array($decision)) {
            $decision = [];
        }
        $redirect = trim((string)($decision['redirect'] ?? ''));
        if ($redirect !== '') {
            return new Response('', 303, ['Location' => $redirect] + $kernel->securityHeaders());
        }
        $status = (int)($decision['status'] ?? 403);
        if ($status < 400 || $status > 599) {
            $status = 403;
        }
        $message = trim((string)($decision['message'] ?? ''));
        return new Response($message === '' ? 'Forbidden' : $message, $status, $kernel->securityHeaders());
    }

    /** HEAD is served by GET handlers because it differs only by body output. */
    private function methodAllowed(string $method, array $allowed): bool
    {
        if (in_array($method, $allowed, true)) {
            return true;
        }
        return $method === 'HEAD' && in_array('GET', $allowed, true);
    }

    private function matchPlaceholder(string $path): ?array
    {
        foreach ($this->routes as $pattern => $target) {
            if (!str_contains($pattern, '{slug}')) {
                continue;
            }
            $regex = '#^' . str_replace('\\{slug\\}', '(.+)', preg_quote($pattern, '#')) . '$#';
            if (preg_match($regex, $path, $matches)) {
                array_shift($matches);
                // Preserve the rich target form: a placeholder route that
                // declares methods or a handler key must survive wrapping
                // intact, or normalization below double-wraps it, drops the
                // declared methods, and corrupts the callable.
                if (is_array($target) && isset($target['handler'])) {
                    return ['params' => $matches] + $target;
                }
                return ['handler' => $target, 'params' => $matches];
            }
        }
        return null;
    }

    private function normalizeTarget(array $target): array
    {
        if (isset($target['handler'])) {
            return [
                $target['handler'],
                $target['params'] ?? [],
                array_map('strtoupper', $target['methods'] ?? ['GET']),
            ];
        }
        return [$target, [], ['GET']];
    }

    private function call(array $target, Kernel $kernel, array $args): Response
    {
        [$class, $method] = $target;
        $controller = new $class($kernel);
        return $controller->$method(...$args);
    }
}
