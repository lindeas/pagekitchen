<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Core;

/**
 * Small safe Markdown renderer for the static core.
 *
 * This is intentionally not a full Markdown implementation. It supports the
 * formatting needed by bundled content and escapes all source text before
 * applying its small set of substitutions. Links and images are emitted only
 * for safe URL schemes; unsafe destinations degrade to plain text.
 */

final class Markdown
{
    /**
     * Convert a small Markdown subset to escaped HTML.
     *
     * An optional link resolver rewrites site-relative `/` destinations so the
     * caller can map them onto the active base path and routing mode.
     */
    public static function toHtml(string $markdown, ?callable $linkResolver = null): string
    {
        $html = [];
        $paragraph = [];
        $list = [];
        $listType = null;
        $inCode = false;
        $code = [];

        $flush = function () use (&$html, &$paragraph, &$list, &$listType, $linkResolver): void {
            if ($paragraph) {
                $html[] = '<p>' . self::inline(implode("\n", $paragraph), $linkResolver) . '</p>';
                $paragraph = [];
            }
            if ($list) {
                $tag = $listType === 'ol' ? 'ol' : 'ul';
                $html[] = '<' . $tag . '><li>' . implode('</li><li>', array_map(fn($item) => self::inline($item, $linkResolver), $list)) . '</li></' . $tag . '>';
                $list = [];
                $listType = null;
            }
        };

        foreach (preg_split('/\R/', $markdown) as $line) {
            if (preg_match('/^```/', trim($line))) {
                if ($inCode) {
                    $html[] = '<pre><code>' . htmlspecialchars(implode("\n", $code), ENT_QUOTES, 'UTF-8') . '</code></pre>';
                    $code = [];
                    $inCode = false;
                } else {
                    $flush();
                    $inCode = true;
                }
                continue;
            }
            if ($inCode) {
                $code[] = $line;
                continue;
            }
            if (preg_match('/^(#{1,4})\s+(.+)$/', $line, $m)) {
                $flush();
                $level = strlen($m[1]);
                $text = trim($m[2]);
                $id = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($text)), '-');
                $html[] = '<h' . $level . ' id="' . $id . '">' . self::inline($text, $linkResolver) . '</h' . $level . '>';
                continue;
            }
            $itemType = null;
            if (preg_match('/^\s*[-*+]\s+(.+)$/', $line, $m)) {
                $itemType = 'ul';
            } elseif (preg_match('/^\s*\d+[.)]\s+(.+)$/', $line, $m)) {
                $itemType = 'ol';
            }
            if ($itemType !== null) {
                // A type switch ends the current list so ul/ol never mix.
                if ($list && $listType !== $itemType) {
                    $flush();
                }
                $list[] = $m[1];
                $listType = $itemType;
                continue;
            }
            if (trim($line) === '') {
                $flush();
                continue;
            }
            $paragraph[] = trim($line);
        }
        if ($inCode && $code) {
            $html[] = '<pre><code>' . htmlspecialchars(implode("\n", $code), ENT_QUOTES, 'UTF-8') . '</code></pre>';
        }
        $flush();
        return implode("\n", $html);
    }

    private static function inline(string $text, ?callable $linkResolver = null): string
    {
        $text = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $resolve = static function (string $url) use ($linkResolver): string {
            // Internal destinations — `/` paths and schemeless relative paths —
            // go through the caller's resolver so they keep working from a
            // subdirectory and under either routing mode. Fragments, query
            // routes, protocol-relative URLs, and real schemes stay untouched.
            if ($linkResolver === null
                || str_starts_with($url, '//')
                || str_starts_with($url, '#')
                || str_starts_with($url, '?')
                || parse_url($url, PHP_URL_SCHEME) !== null) {
                return $url;
            }
            $resolved = $linkResolver($url);
            return is_string($resolved) && $resolved !== '' ? $resolved : $url;
        };
        $text = preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)\)/', fn($m) => self::safeUrl($m[2]) ? '<img src="' . $resolve($m[2]) . '" alt="' . $m[1] . '">' : $m[1], $text);
        $text = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', fn($m) => self::safeUrl($m[2]) ? '<a href="' . $resolve($m[2]) . '">' . $m[1] . '</a>' : $m[1], $text);
        $text = preg_replace('/`([^`]+)`/', '<code>$1</code>', $text);
        $text = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $text);
        return preg_replace('/\*([^*]+)\*/', '<em>$1</em>', $text);
    }

    /** Allow local fragments/paths, query routes, and safe external schemes. */
    private static function safeUrl(string $url): bool
    {
        if (str_starts_with($url, '/')
            || str_starts_with($url, '#')
            || str_starts_with($url, '?page=')
            || str_starts_with($url, 'index.php?page=')) {
            return true;
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        // Schemeless destinations are relative paths; they resolve
        // site-relative through the link resolver when one is configured.
        if ($scheme === null) {
            return true;
        }
        return in_array(strtolower($scheme), ['http', 'https', 'mailto'], true);
    }
}
