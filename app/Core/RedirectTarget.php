<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Core;

/**
 * Safe internal redirect targets.
 *
 * User-supplied redirect candidates are reduced to an application path plus
 * scalar query arguments and a fragment. Schemes, hosts, protocol-relative
 * URLs, backslashes, traversal, and control characters are rejected. The
 * result is encoded again when the URL is built, so this helper never
 * becomes an open redirect even when a caller pastes a full external
 * address into a form field. This is generic core machinery: any flow that
 * accepts a return target — post-login redirects, deferred verification
 * completions, administrative quick actions returning to a central index —
 * validates through here rather than hand-rolling its own rules, because
 * redirect validation is exactly the kind of security logic that diverges
 * when copied. Endpoints a flow must never land on, such as the
 * authentication endpoints in a login flow, are the caller's policy passed
 * as excluded paths rather than core's knowledge.
 */
final class RedirectTarget
{
    /** Capture the protected request target, preserving non-routing query arguments. */
    public static function capture(Request $request): string
    {
        $path = trim($request->path, '/');
        if ($path === '') {
            return '';
        }
        $query = [];
        foreach ($request->query as $key => $value) {
            // `page` and `action` are routing input in query-mode URLs and are
            // already represented in the normalized request path.
            if (in_array((string)$key, ['page', 'action'], true) || !is_scalar($value)) {
                continue;
            }
            $query[(string)$key] = (string)$value;
        }
        if ($query === []) {
            return $path;
        }
        return $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Parse and validate a caller-supplied target into path, query, and
     * fragment parts. `$excludedPaths` lists exact paths the result may
     * never be — the caller's own loop-prone endpoints.
     */
    public static function sanitize(mixed $candidate, array $excludedPaths = []): array
    {
        $empty = ['path' => '', 'query' => [], 'fragment' => ''];
        if (!is_string($candidate)) {
            return $empty;
        }
        $candidate = trim($candidate);
        if ($candidate === '' || str_contains($candidate, '\\') || preg_match('/[\x00-\x1f\x7f]/', $candidate)) {
            return $empty;
        }
        $parts = parse_url($candidate);
        if (!is_array($parts) || isset($parts['scheme']) || isset($parts['host']) || str_starts_with($candidate, '//')) {
            return $empty;
        }

        parse_str((string)($parts['query'] ?? ''), $parsedQuery);
        $page = is_scalar($parsedQuery['page'] ?? null) ? trim((string)$parsedQuery['page'], '/') : '';
        $action = is_scalar($parsedQuery['action'] ?? null) ? trim((string)$parsedQuery['action'], '/') : '';
        if ($page !== '') {
            $path = $page . ($action !== '' ? '/' . $action : '');
        } else {
            $path = trim((string)($parts['path'] ?? ''), '/');
        }
        $excluded = array_filter(array_map('strval', $excludedPaths));
        if ($path === '' || in_array($path, $excluded, true)) {
            return $empty;
        }
        if (str_contains($path, '..') || !preg_match('/^[a-z0-9][a-z0-9._\/-]*$/i', $path)) {
            return $empty;
        }

        $query = [];
        foreach ($parsedQuery as $key => $value) {
            if (in_array((string)$key, ['page', 'action'], true) || !is_scalar($value)) {
                continue;
            }
            $query[(string)$key] = (string)$value;
        }
        $fragment = is_string($parts['fragment'] ?? null) ? (string)$parts['fragment'] : '';
        return ['path' => $path, 'query' => $query, 'fragment' => $fragment];
    }

    /** Serialize a sanitized target for a hidden form field. */
    public static function toString(array $target): string
    {
        if (($target['path'] ?? '') === '') {
            return '';
        }
        $value = (string)$target['path'];
        $query = is_array($target['query'] ?? null) ? $target['query'] : [];
        if ($query !== []) {
            $value .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $fragment = (string)($target['fragment'] ?? '');
        if ($fragment !== '') {
            $value .= '#' . $fragment;
        }
        return $value;
    }

    /** Build the deployment-correct URL for a sanitized internal target. */
    public static function url(Kernel $kernel, array $target): string
    {
        $path = (string)($target['path'] ?? '');
        $location = $kernel->urlFor($path);
        $query = is_array($target['query'] ?? null) ? $target['query'] : [];
        if ($query !== []) {
            $location .= (str_contains($location, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $fragment = (string)($target['fragment'] ?? '');
        if ($fragment !== '') {
            $location .= '#' . rawurlencode($fragment);
        }
        return $location;
    }
}
