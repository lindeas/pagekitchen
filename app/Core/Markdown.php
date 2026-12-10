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
    /** Convert a small Markdown subset to escaped HTML. */
    public static function toHtml(string $markdown): string
    {
        $html = [];
        $paragraph = [];
        $list = [];
        $inCode = false;
        $code = [];

        $flush = function () use (&$html, &$paragraph, &$list): void {
            if ($paragraph) {
                $html[] = '<p>' . self::inline(implode("\n", $paragraph)) . '</p>';
                $paragraph = [];
            }
            if ($list) {
                $html[] = '<ul><li>' . implode('</li><li>', array_map([self::class, 'inline'], $list)) . '</li></ul>';
                $list = [];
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
                $html[] = '<h' . $level . ' id="' . $id . '">' . self::inline($text) . '</h' . $level . '>';
                continue;
            }
            if (preg_match('/^\s*[-*+]\s+(.+)$/', $line, $m)) {
                $list[] = $m[1];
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

    private static function inline(string $text): string
    {
        $text = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $text = preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)\)/', fn($m) => self::safeUrl($m[2]) ? '<img src="' . $m[2] . '" alt="' . $m[1] . '">' : $m[1], $text);
        $text = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', fn($m) => self::safeUrl($m[2]) ? '<a href="' . $m[2] . '">' . $m[1] . '</a>' : $m[1], $text);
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
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        return in_array($scheme, ['http', 'https', 'mailto'], true);
    }
}
