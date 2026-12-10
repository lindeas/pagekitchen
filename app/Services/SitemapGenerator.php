<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Services;

use Closure;
use PageKitchen\Core\ContentRepository;

/**
 * Build sitemap entries from published file-backed content.
 *
 * The service receives a URL builder instead of reading routing
 * configuration directly. That keeps sitemap generation testable and makes
 * query-mode versus path-mode URLs the kernel's responsibility.
 */

final class SitemapGenerator
{
    public function __construct(private ContentRepository $content, private Closure $urlBuilder) {}

    public function urls(): array
    {
        $urls = ['/'];
        foreach ($this->content->all() as $item) {
            if (($item['meta']['status'] ?? '') !== 'published') {
                continue;
            }
            $slug = trim((string)$item['meta']['slug'], '/');
            if ($slug === 'home') {
                $urls[] = '/';
            } elseif (($item['section'] ?? '') === 'resources') {
                $urls[] = '/resources/' . $slug;
            } else {
                $urls[] = '/' . $slug;
            }
        }
        $urls[] = '/resources';
        return array_values(array_unique($urls));
    }

    public function xml(): string
    {
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
        foreach ($this->urls() as $url) {
            $loc = ($this->urlBuilder)(trim($url, '/'));
            $xml .= '  <url><loc>' . htmlspecialchars($loc, ENT_XML1) . "</loc></url>\n";
        }
        return $xml . "</urlset>\n";
    }
}
